<?php

declare(strict_types=1);

namespace Survos\VoiceBundle\Model;

/** Audio bytes as an engine returned them, before they are stored. */
final readonly class SynthesizedAudio
{
    public function __construct(
        public string $bytes,
        public ?string $mimeType = null,
    ) {
        if ('' === $bytes) {
            throw new \RuntimeException('The engine returned empty audio.');
        }
    }
}
