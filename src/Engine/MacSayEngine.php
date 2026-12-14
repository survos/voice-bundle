<?php

declare(strict_types=1);

namespace Survos\VoiceBundle\Engine;

use Survos\VoiceBundle\Model\SynthesizedAudio;
use Survos\VoiceBundle\Model\VoiceSpec;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\Process\ExecutableFinder;
use Symfony\Component\Process\Process;

/**
 * macOS `say`, converted to a 24 kHz mono mp3 with ffmpeg. Free, instant, offline: good for drafts
 * and tests. The voice is a `say -v` name (Samantha, Daniel, ...); spec model and options are ignored.
 */
final class MacSayEngine implements EngineInterface
{
    private ?string $say = null;
    private ?string $ffmpeg = null;

    public function __construct(
        private readonly string $name = 'say',
        private readonly int $rate = 165,
        private readonly Filesystem $files = new Filesystem(),
    ) {
    }

    public function name(): string
    {
        return $this->name;
    }

    public function unavailableReason(): ?string
    {
        $finder = new ExecutableFinder();
        $this->say ??= $finder->find('say');
        $this->ffmpeg ??= $finder->find('ffmpeg');

        return null !== $this->say && null !== $this->ffmpeg ? null : 'The say engine needs macOS say and ffmpeg.';
    }

    public function synthesize(string $text, VoiceSpec $spec): SynthesizedAudio
    {
        if (null !== ($reason = $this->unavailableReason())) {
            throw new \RuntimeException($reason);
        }
        if ('mp3' !== $spec->format) {
            throw new \InvalidArgumentException('The say engine writes mp3 only.');
        }
        \assert(null !== $this->say && null !== $this->ffmpeg);

        $aiff = $this->files->tempnam(\sys_get_temp_dir(), 'voice-say-', '.aiff');
        $mp3 = $this->files->tempnam(\sys_get_temp_dir(), 'voice-say-', '.mp3');
        try {
            $rate = null === $spec->speed ? $this->rate : (int) \round($this->rate * $spec->speed);
            // Text goes in on stdin: no shell, no interpolation of dialogue.
            new Process([$this->say, '-v', $spec->voice, '-r', (string) $rate, '-o', $aiff, '--file-format=AIFF', '-f', '-'], input: $text, timeout: 120)->mustRun();
            new Process([$this->ffmpeg, '-v', 'error', '-y', '-i', $aiff, '-ar', '24000', '-ac', '1', '-codec:a', 'libmp3lame', '-q:a', '5', $mp3], timeout: 120)->mustRun();

            return new SynthesizedAudio($this->files->readFile($mp3), 'audio/mpeg');
        } finally {
            $this->files->remove([$aiff, $mp3]);
        }
    }
}
