<?php

declare(strict_types=1);

namespace Survos\VoiceBundle\Tests;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Survos\VoiceBundle\Audio\FfmpegAudioProbe;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\Process\ExecutableFinder;
use Symfony\Component\Process\Process;

#[CoversClass(FfmpegAudioProbe::class)]
final class FfmpegAudioProbeTest extends TestCase
{
    #[Test]
    public function measuresLengthAndTheSpeechInsideTheSilence(): void
    {
        $finder = new ExecutableFinder();
        if (null === $finder->find('ffmpeg') || null === $finder->find('ffprobe')) {
            self::markTestSkipped('ffmpeg and ffprobe are needed.');
        }

        // 0.5 s silence, 1 s tone, 0.5 s silence: what a TTS engine's padding looks like.
        $files = new Filesystem();
        $mp3 = $files->tempnam(\sys_get_temp_dir(), 'voice-probe-test-', '.mp3');
        try {
            new Process(['ffmpeg', '-v', 'error', '-y',
                '-f', 'lavfi', '-i', 'anullsrc=r=24000:cl=mono:d=0.5',
                '-f', 'lavfi', '-i', 'sine=frequency=440:sample_rate=24000:duration=1',
                '-f', 'lavfi', '-i', 'anullsrc=r=24000:cl=mono:d=0.5',
                '-filter_complex', '[0:a][1:a][2:a]concat=n=3:v=0:a=1', '-codec:a', 'libmp3lame', $mp3,
            ])->mustRun();

            $measure = new FfmpegAudioProbe()->measure($files->readFile($mp3), 'mp3');
        } finally {
            $files->remove($mp3);
        }

        self::assertEqualsWithDelta(2.0, $measure->seconds, 0.1);
        self::assertEqualsWithDelta(0.46, $measure->speechStart, 0.06);
        self::assertEqualsWithDelta(1.12, $measure->speechDuration, 0.1);
    }

    #[Test]
    public function skipsTheSpeechRangeWithoutFfmpeg(): void
    {
        if (null === new ExecutableFinder()->find('ffprobe')) {
            self::markTestSkipped('ffprobe is needed.');
        }
        $files = new Filesystem();
        $wav = $files->tempnam(\sys_get_temp_dir(), 'voice-probe-test-', '.wav');
        try {
            new Process(['ffmpeg', '-v', 'error', '-y', '-f', 'lavfi', '-i', 'sine=duration=0.75', $wav])->mustRun();
            $measure = new FfmpegAudioProbe(ffmpeg: null)->measureFile($wav);
        } finally {
            $files->remove($wav);
        }

        self::assertEqualsWithDelta(0.75, $measure->seconds, 0.02);
        self::assertNull($measure->speechStart);
    }
}
