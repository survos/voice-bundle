<?php

declare(strict_types=1);

namespace Survos\VoiceBundle\Model;

/**
 * What a probe measured: the length, and where the speech starts and how long it lasts once the
 * engine's leading and trailing silence is dropped (a timeline lays lines out by speech, not file).
 */
final readonly class AudioMeasure
{
    public function __construct(
        public ?float $seconds,
        public ?float $speechStart = null,
        public ?float $speechDuration = null,
    ) {
    }
}
