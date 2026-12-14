<?php

declare(strict_types=1);

namespace Survos\VoiceBundle\Command;

use League\Flysystem\FilesystemOperator;
use League\Flysystem\StorageAttributes;
use Survos\VoiceBundle\Model\VoiceSpec;
use Survos\VoiceBundle\VoiceLibrary;
use Symfony\Component\Console\Attribute\Argument;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Attribute\Option;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Style\SymfonyStyle;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

final readonly class VoiceCommands
{
    public function __construct(
        private VoiceLibrary $library,
        #[Autowire(service: 'survos_voice.storage')]
        private FilesystemOperator $storage,
    ) {
    }

    #[AsCommand('voice:say', 'Speak a text with a configured engine and print the clip URL')]
    public function say(
        SymfonyStyle $io,
        #[Argument('What to say')] string $text,
        #[Option('Engine name from survos_voice.engines')] string $engine = 'voicestudio',
        #[Option('Voice id as the engine knows it')] string $voice = 'alloy',
        #[Option('Speech model (kittentts, omnivoice, gpt-4o-mini-tts, ...)')] ?string $model = null,
        #[Option('Delivery instructions, for models that take them')] ?string $instructions = null,
        #[Option('Audio format: mp3, wav, opus, aac or flac')] string $format = 'mp3',
        #[Option('Queue it instead of waiting')] bool $async = false,
        #[Option('Synthesise again even when the clip is stored')] bool $force = false,
    ): int {
        $spec = new VoiceSpec($engine, $voice, $model, $instructions, format: $format);
        if ($async) {
            $io->success('Queued: '.$this->library->request($spec, $text, force: $force));

            return Command::SUCCESS;
        }

        $started = \microtime(true);
        $clip = $this->library->generate($spec, $text, $force);
        $io->definitionList(
            ['url' => $clip->url],
            ['key' => $clip->key],
            ['seconds' => null === $clip->seconds ? '?' : \sprintf('%.2f', $clip->seconds)],
            ['speech' => null === $clip->speechStart ? '?' : \sprintf('%.2f + %.2f', $clip->speechStart, $clip->speechDuration)],
            ['generated' => $clip->generated ? \sprintf('yes, in %.1f s', \microtime(true) - $started) : 'no, reused'],
        );

        return Command::SUCCESS;
    }

    #[AsCommand('voice:engines', 'List the configured voice engines and whether each can synthesise here')]
    public function engines(SymfonyStyle $io): int
    {
        $rows = [];
        foreach ($this->library->engines() as $name) {
            $rows[] = [$name, $this->library->unavailableReason($name) ?? '<info>ready</info>'];
        }
        $io->table(['engine', 'status'], $rows);

        return Command::SUCCESS;
    }

    #[AsCommand('voice:index:clear', 'Forget the cached storage listing that VoiceLibrary::has() answers from')]
    public function clearIndex(SymfonyStyle $io): int
    {
        $this->library->clearIndex();
        $io->success('Voice index cleared.');

        return Command::SUCCESS;
    }

    #[AsCommand('voice:upload', 'Store an audio file made elsewhere under a key, with its sidecar')]
    public function upload(
        SymfonyStyle $io,
        #[Argument('Local audio file')] string $file,
        #[Argument('Clip key (16 to 64 lowercase hex)')] string $key,
        #[Option('Variant name, e.g. fx or a retimed take')] ?string $variant = null,
    ): int {
        if (!\is_file($file)) {
            $io->error('No such file: '.$file);

            return Command::FAILURE;
        }
        $bytes = \file_get_contents($file);
        if (false === $bytes) {
            $io->error('Cannot read '.$file);

            return Command::FAILURE;
        }
        $clip = $this->library->store($this->library->pathFor($key, \strtolower(\pathinfo($file, \PATHINFO_EXTENSION)), $variant), $bytes);
        $io->success(\sprintf('%s (%.2f s)', $clip->url, $clip->seconds ?? 0.0));

        return Command::SUCCESS;
    }

    #[AsCommand('voice:adopt', 'Copy clips stored elsewhere on the voice storage into the library layout, keeping their keys')]
    public function adopt(
        SymfonyStyle $io,
        #[Argument('Directory on the voice storage to scan, e.g. a story folder')] string $directory,
        #[Option('Regex with a (?<key>...) group, matched against each file name')] string $pattern = '/(?<key>[0-9a-f]{16,64})\.mp3$/',
        #[Option('Show what would be copied without copying')] bool $dryRun = false,
    ): int {
        $copied = $existing = 0;
        foreach ($this->storage->listContents($directory, true) as $entry) {
            /** @var StorageAttributes $entry */
            if (!$entry->isFile() || 1 !== \preg_match($pattern, \basename($entry->path()), $match) || !isset($match['key'])) {
                continue;
            }
            $target = $this->library->pathFor($match['key'], \pathinfo($entry->path(), \PATHINFO_EXTENSION));
            if ($target === $entry->path() || $this->storage->fileExists($target)) {
                ++$existing;
                continue;
            }
            $io->writeln(\sprintf('%s → %s', $entry->path(), $target));
            if (!$dryRun) {
                // Original is left in place: apps may still point at it.
                $this->library->store($target, $this->storage->read($entry->path()));
            }
            ++$copied;
        }
        $io->success(\sprintf('%s %d clip(s); %d already in place.', $dryRun ? 'Would copy' : 'Copied', $copied, $existing));

        return Command::SUCCESS;
    }
}
