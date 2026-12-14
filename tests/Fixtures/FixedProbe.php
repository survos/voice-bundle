<?php

declare(strict_types=1);

namespace Survos\VoiceBundle\Tests\Fixtures;

use Survos\VoiceBundle\Audio\AudioProbeInterface;
use Survos\VoiceBundle\Model\AudioMeasure;

final class FixedProbe implements AudioProbeInterface
{
    public int $calls = 0;

    public function __construct(private readonly float $seconds, private readonly ?float $speechStart = 0.12, private readonly ?float $speechDuration = 2.9)
    {
    }

    public function measure(string $audio, string $extension): AudioMeasure
    {
        ++$this->calls;

        return new AudioMeasure($this->seconds, $this->speechStart, $this->speechDuration);
    }
}
