<?php

declare(strict_types=1);

namespace Survos\VoiceBundle\Key;

use Survos\VoiceBundle\Model\VoiceSpec;

/**
 * sha256 over a canonical JSON of the spec's identity and the text. Unset settings are left out of
 * the identity, so adding a setting later does not change the keys of clips that never used it.
 */
final readonly class DefaultVoiceKey implements VoiceKeyInterface
{
    public const string VERSION = 'survos-voice/v1';

    public function key(VoiceSpec $spec, string $text): string
    {
        return \hash('sha256', \json_encode([self::VERSION, $spec->identity(), $text], \JSON_THROW_ON_ERROR | \JSON_UNESCAPED_UNICODE | \JSON_UNESCAPED_SLASHES));
    }
}
