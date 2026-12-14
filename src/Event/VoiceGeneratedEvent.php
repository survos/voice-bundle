<?php

declare(strict_types=1);

namespace Survos\VoiceBundle\Event;

use Survos\VoiceBundle\Messenger\GenerateVoiceMessage;
use Survos\VoiceBundle\Model\VoiceClip;

/**
 * A queued clip is stored (or was already). Apps listen for this to record the URL and length on
 * their own rows; $clip->generated tells a fresh synthesis from a reuse.
 */
final readonly class VoiceGeneratedEvent
{
    public function __construct(
        public VoiceClip $clip,
        public GenerateVoiceMessage $message,
    ) {
    }
}
