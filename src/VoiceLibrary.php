<?php

declare(strict_types=1);

namespace Survos\VoiceBundle;

use League\Flysystem\FilesystemOperator;
use League\Flysystem\StorageAttributes;
use League\Flysystem\UnableToReadFile;
use Psr\Cache\CacheItemPoolInterface;
use Survos\VoiceBundle\Audio\AudioProbeInterface;
use Survos\VoiceBundle\Engine\EngineInterface;
use Survos\VoiceBundle\Key\DefaultVoiceKey;
use Survos\VoiceBundle\Key\VoiceKeyInterface;
use Survos\VoiceBundle\Legacy\LegacyUrlResolverInterface;
use Survos\VoiceBundle\Messenger\GenerateVoiceMessage;
use Survos\VoiceBundle\Model\AudioMeasure;
use Survos\VoiceBundle\Model\VoiceClip;
use Survos\VoiceBundle\Model\VoiceSpec;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Process\Process;

/**
 * The one way an app reaches generated speech: synthesis, storage, URLs, existence and timing.
 *
 * Clips live on a Flysystem storage (usually public S3) as [{prefix}/]{aa}/{key}.{ext}, with
 * a sidecar beside each ({key}.json for mp3, {key}.{ext}.json otherwise) holding its length and
 * speech range, so reusing a clip costs an existence check and one small read, and no probe. Derived audio (fx, a retimed take) is {key}-{variant}.{ext} beside its source.
 * Players get absolute URLs under $publicUrl; nothing is written to public/.
 *
 * Not locked: two workers given the same request at once both synthesise and both write identical
 * bytes. Wasteful, never wrong. Route GenerateVoiceMessage to one consumer if that matters.
 */
final class VoiceLibrary
{
    public const string INDEX_CACHE_KEY = 'survos_voice.index';
    private const string FILE = '/^(?<key>[0-9a-f]{16,64})(?:-(?<variant>[a-z0-9-]+))?\.(?<ext>[a-z0-9]+)$/';

    /** @var array<string, EngineInterface> */
    private array $engines = [];
    /** @var array<string, ?string> */
    private array $unavailable = [];

    /**
     * @param iterable<EngineInterface>            $engines
     * @param iterable<LegacyUrlResolverInterface> $legacyResolvers
     * @param array<string, mixed>                 $writeConfig     extra Flysystem write config, e.g. ['visibility' => 'public']
     */
    public function __construct(
        private readonly FilesystemOperator $storage,
        private readonly string $publicUrl,
        iterable $engines = [],
        private readonly VoiceKeyInterface $keys = new DefaultVoiceKey(),
        private readonly ?AudioProbeInterface $probe = null,
        private readonly ?CacheItemPoolInterface $cache = null,
        private readonly ?MessageBusInterface $bus = null,
        private readonly string $prefix = '',
        private readonly array $writeConfig = [],
        private readonly iterable $legacyResolvers = [],
        private readonly string $ffmpeg = 'ffmpeg',
        private readonly int $indexTtl = 600,
    ) {
        foreach ($engines as $engine) {
            $this->engines[$engine->name()] = $engine;
        }
    }

    public function key(VoiceSpec $spec, string $text): string
    {
        $key = $this->keys->key($spec, $text);
        if (1 !== \preg_match('/^[0-9a-f]{16,64}$/', $key)) {
            throw new \UnexpectedValueException(\sprintf('%s returned "%s"; a key is 16 to 64 lowercase hex characters.', $this->keys::class, $key));
        }

        return $key;
    }

    /** Where the clip for this line lives (or will). No I/O. */
    public function path(VoiceSpec $spec, string $text): string
    {
        return $this->pathFor($this->key($spec, $text), $spec->extension());
    }

    /** The URL a line has, or will have once generated. No I/O. */
    public function url(VoiceSpec $spec, string $text): string
    {
        return $this->publicUrl($this->path($spec, $text));
    }

    public function publicUrl(string $path): string
    {
        return \rtrim($this->publicUrl, '/').'/'.\ltrim($path, '/');
    }

    /**
     * Cheap existence check for pages that list many lines: answered from a cached listing of the
     * storage (one listing per index TTL), not one request per line. Without a cache it asks the storage.
     */
    public function has(VoiceSpec $spec, string $text): bool
    {
        $path = $this->path($spec, $text);
        if (null === $this->cache) {
            return $this->storage->fileExists($path);
        }

        return isset($this->index()[$path]);
    }

    /** The stored clip, or null. Never synthesises. */
    public function find(VoiceSpec $spec, string $text): ?VoiceClip
    {
        return $this->clipAt($this->path($spec, $text), $spec);
    }

    /** The stored clip for a key, or null. */
    public function findKey(string $key, string $extension = 'mp3', ?string $variant = null): ?VoiceClip
    {
        if (1 !== \preg_match('/^[0-9a-f]{16,64}$/', $key)) {
            return null;
        }

        return $this->clipAt($this->pathFor($key, $extension, $variant));
    }

    /** The stored clip at a URL in any form resolve() accepts, or null. */
    public function findUrl(string $url): ?VoiceClip
    {
        $path = $this->resolve($url);

        return null === $path ? null : $this->clipAt($path);
    }

    /** The clip, synthesising and storing it first when it is missing (or always, with $force). */
    public function generate(VoiceSpec $spec, string $text, bool $force = false): VoiceClip
    {
        if ('' === \trim($text)) {
            throw new \InvalidArgumentException('There is no text to speak.');
        }
        $path = $this->path($spec, $text);
        if (!$force && null !== ($clip = $this->clipAt($path, $spec))) {
            return $clip;
        }

        $audio = $this->engine($spec->engine)->synthesize($text, $spec);

        return $this->store($path, $audio->bytes, $audio->mimeType ?? $spec->mimeType(), $spec);
    }

    /**
     * Queues the clip and returns the URL it will have. VoiceGeneratedEvent fires once it is stored.
     *
     * @param array<string, scalar|null> $context
     */
    public function request(VoiceSpec $spec, string $text, ?string $ownerType = null, ?string $ownerId = null, array $context = [], bool $force = false): string
    {
        if (null === $this->bus) {
            throw new \LogicException('Queued voices need symfony/messenger.');
        }
        $url = $this->url($spec, $text);
        $this->bus->dispatch(new GenerateVoiceMessage($spec, $text, $force, $ownerType, $ownerId, $context));

        return $url;
    }

    /**
     * A processed copy of a stored clip, kept beside it as {key}-{variant}.{ext} (fx, a retimed take).
     *
     * @param list<string> $ffmpegArguments arguments between input and output, e.g. ['-af', 'atempo=1.1']
     */
    public function derive(VoiceClip $source, string $variant, array $ffmpegArguments): VoiceClip
    {
        if (1 !== \preg_match('/^[a-z0-9-]+$/', $variant)) {
            throw new \InvalidArgumentException(\sprintf('Bad variant name "%s"; use lowercase letters, digits and dashes.', $variant));
        }
        $extension = \pathinfo($source->path, \PATHINFO_EXTENSION);
        $path = $this->pathFor($source->key, $extension, $variant);
        if (null !== ($clip = $this->clipAt($path))) {
            return $clip;
        }

        $files = new Filesystem();
        $in = $files->tempnam(\sys_get_temp_dir(), 'voice-in-', '.'.$extension);
        $out = $files->tempnam(\sys_get_temp_dir(), 'voice-out-', '.'.$extension);
        try {
            $files->dumpFile($in, $this->storage->read($source->path));
            new Process([$this->ffmpeg, '-y', '-v', 'error', '-i', $in, ...$ffmpegArguments, $out], timeout: 300)->mustRun();

            return $this->store($path, $files->readFile($out), $source->mimeType, engine: $source->engine, voice: $source->voice, model: $source->model);
        } finally {
            $files->remove([$in, $out]);
        }
    }

    public function read(VoiceClip $clip): string
    {
        return $this->storage->read($clip->path);
    }

    /**
     * Stores audio made anywhere (an engine, an upload, a derive), measuring it and writing its sidecar.
     * $path is relative to the storage root, as path() returns it.
     */
    public function store(string $path, string $audio, ?string $mimeType = null, ?VoiceSpec $spec = null, ?string $engine = null, ?string $voice = null, ?string $model = null): VoiceClip
    {
        if ('' === $audio) {
            throw new \RuntimeException('Refusing to store empty audio.');
        }
        $file = $this->parse($path) ?? throw new \InvalidArgumentException(\sprintf('"%s" is not a voice clip path ({aa}/{key}[-variant].{ext}).', $path));
        $mimeType ??= $this->mimeFor($file['ext']);
        $measure = $this->probe?->measure($audio, $file['ext']) ?? new AudioMeasure(null);

        $clip = new VoiceClip(
            key: $file['key'],
            path: $path,
            url: $this->publicUrl($path),
            mimeType: $mimeType,
            bytes: \strlen($audio),
            seconds: $measure->seconds,
            speechStart: $measure->speechStart,
            speechDuration: $measure->speechDuration,
            engine: $spec->engine ?? $engine,
            voice: $spec->voice ?? $voice,
            model: $spec->model ?? $model,
            variant: $file['variant'],
            generated: true,
        );

        $this->storage->write($path, $audio, [...$this->writeConfig, 'ContentType' => $mimeType, 'mimetype' => $mimeType]);
        $this->writeSidecar($clip);
        $this->remember($path);

        return $clip;
    }

    /**
     * Storage path for a voice URL: a public URL under $publicUrl, or an app's legacy URL that one of
     * its LegacyUrlResolverInterface services recognises. Null for anything else.
     */
    public function resolve(string $url): ?string
    {
        $base = \rtrim($this->publicUrl, '/').'/';
        if (\str_starts_with($url, $base)) {
            $path = \substr($url, \strlen($base));

            return \str_contains($path, '..') || null === $this->parse($path) ? null : $path;
        }
        foreach ($this->legacyResolvers as $resolver) {
            $path = $resolver->resolve($url);
            if (null !== $path && !\str_contains($path, '..')) {
                return $path;
            }
        }

        return null;
    }

    /** @return list<string> configured engine names */
    public function engines(): array
    {
        return \array_keys($this->engines);
    }

    /** Null when the engine can synthesise here, otherwise why not. Checked once per engine. */
    public function unavailableReason(string $engine): ?string
    {
        if (!\array_key_exists($engine, $this->unavailable)) {
            $this->unavailable[$engine] = isset($this->engines[$engine])
                ? $this->engines[$engine]->unavailableReason()
                : \sprintf('No voice engine "%s"; configured: %s.', $engine, [] === $this->engines ? 'none' : \implode(', ', $this->engines()));
        }

        return $this->unavailable[$engine];
    }

    /** Forgets the cached storage listing, e.g. after files were added outside the library. */
    public function clearIndex(): void
    {
        $this->cache?->deleteItem(self::INDEX_CACHE_KEY);
    }

    /** Storage path for a key: [{prefix}/]{aa}/{key}[-{variant}].{ext}. */
    public function pathFor(string $key, string $extension = 'mp3', ?string $variant = null): string
    {
        $prefix = \trim($this->prefix, '/');

        return ('' === $prefix ? '' : $prefix.'/').\substr($key, 0, 2).'/'.$key.(null === $variant ? '' : '-'.$variant).'.'.$extension;
    }

    private function engine(string $name): EngineInterface
    {
        if (null !== ($reason = $this->unavailableReason($name))) {
            throw new \RuntimeException($reason);
        }

        return $this->engines[$name];
    }

    private function clipAt(string $path, ?VoiceSpec $spec = null): ?VoiceClip
    {
        $file = $this->parse($path);
        if (null === $file) {
            return null;
        }
        // The audio decides whether the clip exists: a sidecar left behind by deleted audio is ignored,
        // so generate() makes the clip again instead of returning a URL that 404s.
        if (!$this->storage->fileExists($path)) {
            return null;
        }
        try {
            $json = $this->storage->read($this->sidecarPath($path));
        } catch (UnableToReadFile) {
            $json = null;
        }
        if (null !== $json) {
            $meta = \json_decode($json, true, 512, \JSON_THROW_ON_ERROR);
            if (\is_array($meta)) {
                return new VoiceClip(
                    key: $file['key'],
                    path: $path,
                    url: $this->publicUrl($path),
                    mimeType: self::string($meta, 'mimeType') ?? $this->mimeFor($file['ext']),
                    bytes: \is_int($meta['bytes'] ?? null) ? $meta['bytes'] : null,
                    seconds: self::float($meta, 'seconds'),
                    speechStart: self::float($meta, 'speechStart'),
                    speechDuration: self::float($meta, 'speechDuration'),
                    engine: self::string($meta, 'engine') ?? $spec?->engine,
                    voice: self::string($meta, 'voice') ?? $spec?->voice,
                    model: self::string($meta, 'model') ?? $spec?->model,
                    variant: $file['variant'],
                );
            }
        }

        // Audio without a sidecar (uploaded by hand, adopted, an interrupted run): measure it once.
        $clip = $this->store($path, $this->storage->read($path), null, $spec);

        return new VoiceClip($clip->key, $clip->path, $clip->url, $clip->mimeType, $clip->bytes, $clip->seconds, $clip->speechStart, $clip->speechDuration, $clip->engine, $clip->voice, $clip->model, $clip->variant);
    }

    private function writeSidecar(VoiceClip $clip): void
    {
        $this->storage->write(
            $this->sidecarPath($clip->path),
            \json_encode($clip->sidecar(), \JSON_THROW_ON_ERROR | \JSON_UNESCAPED_SLASHES | \JSON_UNESCAPED_UNICODE),
            [...$this->writeConfig, 'ContentType' => 'application/json', 'mimetype' => 'application/json'],
        );
    }

    /** @return array<string, true> every stored audio path */
    private function index(): array
    {
        \assert(null !== $this->cache);
        $item = $this->cache->getItem(self::INDEX_CACHE_KEY);
        $cached = $item->isHit() ? $item->get() : null;
        if (\is_array($cached)) {
            $paths = [];
            foreach (\array_keys($cached) as $path) {
                $paths[(string) $path] = true;
            }

            return $paths;
        }

        $paths = [];
        $root = \trim($this->prefix, '/');
        foreach ($this->storage->listContents($root, true) as $entry) {
            /** @var StorageAttributes $entry */
            if ($entry->isFile() && null !== $this->parse($entry->path()) && !\str_ends_with($entry->path(), '.json')) {
                $paths[$entry->path()] = true;
            }
        }
        $this->cache->save($item->set($paths)->expiresAfter($this->indexTtl));

        return $paths;
    }

    private function remember(string $path): void
    {
        if (null === $this->cache) {
            return;
        }
        $item = $this->cache->getItem(self::INDEX_CACHE_KEY);
        if ($item->isHit() && \is_array($paths = $item->get())) {
            $this->cache->save($item->set([$path => true] + $paths)->expiresAfter($this->indexTtl));
        }
    }

    /** @return array{key: string, variant: ?string, ext: string}|null */
    private function parse(string $path): ?array
    {
        if (1 !== \preg_match(self::FILE, \basename($path), $match)) {
            return null;
        }

        return ['key' => $match['key'], 'variant' => '' === $match['variant'] ? null : $match['variant'], 'ext' => $match['ext']];
    }

    /**
     * {key}[-variant].json beside an mp3, the layout rph and ZM already read and write;
     * {key}[-variant].{ext}.json beside any other format, so two formats under one key (an app key
     * that leaves the format out) never share a sidecar.
     */
    public function sidecarPath(string $path): string
    {
        $dot = \strrpos($path, '.');
        if (false === $dot) {
            return $path.'.json';
        }
        $extension = \substr($path, $dot + 1);

        return \substr($path, 0, $dot).('mp3' === $extension ? '' : '.'.$extension).'.json';
    }

    private function mimeFor(string $extension): string
    {
        foreach (VoiceSpec::FORMATS as [$mime, $ext]) {
            if ($ext === $extension) {
                return $mime;
            }
        }

        return 'application/octet-stream';
    }

    /** @param array<mixed> $meta */
    private static function string(array $meta, string $field): ?string
    {
        return \is_string($meta[$field] ?? null) && '' !== $meta[$field] ? $meta[$field] : null;
    }

    /** @param array<mixed> $meta */
    private static function float(array $meta, string $field): ?float
    {
        $value = $meta[$field] ?? null;

        return \is_int($value) || \is_float($value) ? (float) $value : null;
    }
}
