<?php

declare(strict_types=1);

namespace Survos\VoiceBundle\Tests\Fixtures;

use Survos\VoiceBundle\Engine\EngineInterface;
use Survos\VoiceBundle\Model\SynthesizedAudio;
use Survos\VoiceBundle\Model\VoiceSpec;

final class CountingEngine implements EngineInterface
{
    public int $calls = 0;

    public function __construct(private readonly string $name = 'fake', private readonly ?string $unavailable = null)
    {
    }

    public function name(): string
    {
        return $this->name;
    }

    public function unavailableReason(): ?string
    {
        return $this->unavailable;
    }

    public function synthesize(string $text, VoiceSpec $spec): SynthesizedAudio
    {
        ++$this->calls;

        return new SynthesizedAudio("ID3\x04".$spec->voice.':'.$text, 'audio/mpeg');
    }
}
