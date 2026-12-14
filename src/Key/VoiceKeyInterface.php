<?php

declare(strict_types=1);

namespace Survos\VoiceBundle\Key;

use Survos\VoiceBundle\Model\VoiceSpec;

/**
 * Turns a voice and a text into the clip's key: lowercase hex, 16 to 64 characters, used as the
 * file name. Two requests that would sound the same must get the same key.
 *
 * An app that already has stored clips keeps its own recipe by implementing this and setting
 * survos_voice.key to the service id, so moving to the bundle re-synthesises nothing.
 */
interface VoiceKeyInterface
{
    public function key(VoiceSpec $spec, string $text): string;
}
