<?php

declare(strict_types=1);

namespace Survos\VoiceBundle\Messenger;

use Survos\VoiceBundle\Event\VoiceGeneratedEvent;
use Survos\VoiceBundle\Model\VoiceClip;
use Survos\VoiceBundle\VoiceLibrary;
use Symfony\AI\Platform\Exception\RateLimitExceededException;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;
use Symfony\Component\Messenger\Exception\RecoverableMessageHandlingException;
use Symfony\Contracts\EventDispatcher\EventDispatcherInterface;

/**
 * A busy speech server (VoiceStudio answers 429 beyond one queued request) is a reason to wait,
 * not to fail: the message goes back on the queue after Retry-After (default 5 s), bounded by the
 * transport's max_retries. Run one consumer per engine with a single worker.
 */
#[AsMessageHandler]
final readonly class GenerateVoiceHandler
{
    public function __construct(
        private VoiceLibrary $library,
        private EventDispatcherInterface $dispatcher,
    ) {
    }

    public function __invoke(GenerateVoiceMessage $message): VoiceClip
    {
        try {
            $clip = $this->library->generate($message->spec, $message->text, $message->force);
        } catch (RateLimitExceededException $e) {
            throw new RecoverableMessageHandlingException($e->getMessage(), previous: $e, retryDelay: 1000 * ($e->getRetryAfter() ?? 5), forceRetry: false);
        }

        $this->dispatcher->dispatch(new VoiceGeneratedEvent($clip, $message));

        return $clip;
    }
}
