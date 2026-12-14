<?php

declare(strict_types=1);

namespace Survos\VoiceBundle\Model;

/**
 * A stored clip: where it is, how long it is, and what made it.
 *
 * $generated is true only when this call paid for synthesis (or stored new audio); a reused clip
 * reports false. Engine, voice and model are null for a clip found by key or URL whose sidecar
 * does not record them (sidecars written before the bundle, e.g. rph's).
 */
final readonly class VoiceClip
{
    public const int SIDECAR_VERSION = 1;

    public function __construct(
        public string $key,
        public string $path,
        public string $url,
        public string $mimeType,
        public ?int $bytes,
        public ?float $seconds,
        public ?float $speechStart = null,
        public ?float $speechDuration = null,
        public ?string $engine = null,
        public ?string $voice = null,
        public ?string $model = null,
        public ?string $variant = null,
        public bool $generated = false,
    ) {
    }

    /**
     * The {key}.json written beside the audio, so a reused clip needs no probe. seconds,
     * speechStart and speechDuration keep rph's field names, so rph's sidecars read unchanged.
     *
     * @return array<string, scalar|null>
     */
    public function sidecar(): array
    {
        return [
            'v' => self::SIDECAR_VERSION,
            'key' => $this->key,
            'variant' => $this->variant,
            'mimeType' => $this->mimeType,
            'bytes' => $this->bytes,
            'seconds' => $this->seconds,
            'speechStart' => $this->speechStart,
            'speechDuration' => $this->speechDuration,
            'engine' => $this->engine,
            'voice' => $this->voice,
            'model' => $this->model,
            'createdAt' => new \DateTimeImmutable()->format(\DATE_ATOM),
        ];
    }

    /**
     * The shape ZM records as a scene's meta.voice.
     *
     * @return array{src: string, seconds: float|null, voice: string|null, model: string|null}
     */
    public function toVoiceMeta(): array
    {
        return ['src' => $this->url, 'seconds' => $this->seconds, 'voice' => $this->voice, 'model' => $this->model];
    }
}
