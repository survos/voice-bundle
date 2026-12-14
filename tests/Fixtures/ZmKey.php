<?php

declare(strict_types=1);

namespace Survos\VoiceBundle\Tests\Fixtures;

use Survos\VoiceBundle\Key\VoiceKeyInterface;
use Survos\VoiceBundle\Model\VoiceSpec;

/** The 16-hex-character recipe ZM's StoryVoice uses, as an app would supply it. */
final class ZmKey implements VoiceKeyInterface
{
    public function key(VoiceSpec $spec, string $text): string
    {
        return \substr(\hash('sha256', \implode("\0", [$text, $spec->voice, (string) $spec->model, (string) $spec->instructions])), 0, 16);
    }
}
