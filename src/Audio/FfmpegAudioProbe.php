<?php

declare(strict_types=1);

namespace Survos\VoiceBundle\Audio;

use Survos\VoiceBundle\Model\AudioMeasure;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\Process\Process;

/**
 * Length by ffprobe; speech range by ffmpeg silencedetect (rph's timeline drops each engine's own
 * leading and trailing padding). Pass a null ffmpeg to skip the speech range.
 */
final readonly class FfmpegAudioProbe implements AudioProbeInterface
{
    public function __construct(
        private string $ffprobe = 'ffprobe',
        private ?string $ffmpeg = 'ffmpeg',
        private Filesystem $files = new Filesystem(),
    ) {
    }

    public function measure(string $audio, string $extension): AudioMeasure
    {
        $file = $this->files->tempnam(\sys_get_temp_dir(), 'voice-probe-', '.'.$extension);
        try {
            $this->files->dumpFile($file, $audio);

            return $this->measureFile($file);
        } finally {
            $this->files->remove($file);
        }
    }

    public function measureFile(string $file): AudioMeasure
    {
        $seconds = $this->duration($file);
        if (null === $seconds || null === $this->ffmpeg) {
            return new AudioMeasure($seconds);
        }
        [$start, $duration] = $this->speechRange($file, $seconds);

        return new AudioMeasure($seconds, $start, $duration);
    }

    public function duration(string $file): ?float
    {
        $probe = new Process([$this->ffprobe, '-v', 'error', '-show_entries', 'format=duration', '-of', 'csv=p=0', $file]);
        $probe->mustRun();
        $output = \trim($probe->getOutput());

        return '' === $output || 'N/A' === $output || (float) $output <= 0 ? null : \round((float) $output, 3);
    }

    /**
     * Where the speech starts inside the clip and how long it lasts, keeping a few frames of air.
     *
     * @return array{float, float} start and duration in seconds
     */
    public function speechRange(string $file, float $total): array
    {
        \assert(null !== $this->ffmpeg);
        $process = new Process([$this->ffmpeg, '-hide_banner', '-i', $file, '-af', 'silencedetect=n=-40dB:d=0.08', '-f', 'null', '-']);
        $process->mustRun();
        $log = $process->getErrorOutput();
        \preg_match_all('/silence_start: (-?[\d.]+)/', $log, $starts);
        \preg_match_all('/silence_end: ([\d.]+)/', $log, $ends);

        // Leading silence: a silence that starts at the very beginning ends where speech starts.
        $start = isset($starts[1][0], $ends[1][0]) && (float) $starts[1][0] < 0.02 ? (float) $ends[1][0] : 0.0;
        // Trailing silence runs to the end of the file. Older ffmpeg leaves it without a silence_end;
        // newer ffmpeg closes it at the end of the stream, so an end at (or near) the total counts too.
        $end = $total;
        $last = \count($starts[1]) - 1;
        if ($last >= 0) {
            $lastStart = (float) $starts[1][$last];
            $lastEnd = isset($ends[1][$last]) ? (float) $ends[1][$last] : null;
            if ($lastStart > $start && (null === $lastEnd || $lastEnd >= $total - 0.05)) {
                $end = $lastStart;
            }
        }
        $start = \max(0.0, $start - 0.04);
        $end = \min($total, $end + 0.08);

        return [\round($start, 3), \round(\max(0.1, $end - $start), 3)];
    }
}
