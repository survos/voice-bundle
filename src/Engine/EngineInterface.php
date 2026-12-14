<?php

declare(strict_types=1);

namespace Survos\VoiceBundle\Engine;

use Survos\VoiceBundle\Model\SynthesizedAudio;
use Survos\VoiceBundle\Model\VoiceSpec;
use Symfony\Component\DependencyInjection\Attribute\AutoconfigureTag;

/**
 * Something that turns text into audio. VoiceSpec::$engine picks one by name().
 *
 * The bundle builds engines from survos_voice.engines; an app adds its own by implementing this
 * interface (autoconfigured with the tag). Storing the audio is VoiceLibrary's job.
 */
#[AutoconfigureTag(self::TAG)]
interface EngineInterface
{
    public const string TAG = 'survos_voice.engine';

    public function name(): string;

    /** Null when the engine can synthesise here, otherwise why not (server down, binary missing). */
    public function unavailableReason(): ?string;

    public function synthesize(string $text, VoiceSpec $spec): SynthesizedAudio;
}
