<?php

declare(strict_types=1);

namespace Survos\VoiceBundle\Messenger;

use Survos\VoiceBundle\Model\VoiceSpec;

/**
 * Asks for a clip in the background. The owner fields are opaque to the bundle and come back on
 * VoiceGeneratedEvent, so the app's listener knows which row (scene, line, episode) to update.
 */
final readonly class GenerateVoiceMessage
{
    /**
     * @param array<string, scalar|null> $context anything else the app's listener needs
     */
    public function __construct(
        public VoiceSpec $spec,
        public string $text,
        public bool $force = false,
        public ?string $ownerType = null,
        public ?string $ownerId = null,
        public array $context = [],
    ) {
    }
}
