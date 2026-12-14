<?php

declare(strict_types=1);

namespace Survos\VoiceBundle\Audio;

use Survos\VoiceBundle\Model\AudioMeasure;

interface AudioProbeInterface
{
    /** Measures audio held in memory; $extension tells the tools the container format. */
    public function measure(string $audio, string $extension): AudioMeasure;
}
