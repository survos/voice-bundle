<?php

declare(strict_types=1);

namespace Survos\VoiceBundle\Engine;

use Survos\VoiceBundle\Model\SynthesizedAudio;
use Survos\VoiceBundle\Model\VoiceSpec;
use Symfony\AI\Platform\PlatformInterface;
use Symfony\AI\Platform\Result\BinaryResult;

/**
 * Any Symfony AI platform with a text-to-speech model: OpenAI's own bridge, or anything else that
 * returns a BinaryResult for a speech model. The model comes from each VoiceSpec.
 *
 * A RateLimitExceededException (a busy server's 429) is left to propagate: the queue handler turns
 * it into a delayed retry.
 */
final class PlatformEngine implements EngineInterface
{
    /** @var \Closure(): PlatformInterface */
    private \Closure $platform;

    /**
     * @param PlatformInterface|\Closure(): PlatformInterface $platform a closure is called once, on first use
     */
    public function __construct(
        private readonly string $name,
        PlatformInterface|\Closure $platform,
        private readonly ?string $defaultModel = null,
    ) {
        $this->platform = $platform instanceof PlatformInterface ? static fn (): PlatformInterface => $platform : $platform;
    }

    public function name(): string
    {
        return $this->name;
    }

    public function unavailableReason(): ?string
    {
        return null;
    }

    public function synthesize(string $text, VoiceSpec $spec): SynthesizedAudio
    {
        $model = $spec->model ?? $this->defaultModel;
        if (null === $model || '' === $model) {
            throw new \InvalidArgumentException(\sprintf('Engine "%s" needs a model: set it on the voice, or default_model on the engine.', $this->name));
        }

        $platform = ($this->platform)();
        $this->platform = static fn (): PlatformInterface => $platform;

        $result = $platform->invoke($model, $text, $spec->speechOptions())->getResult();
        if (!$result instanceof BinaryResult) {
            throw new \RuntimeException(\sprintf('Model "%s" on engine "%s" did not return audio (got %s). Is it a text-to-speech model?', $model, $this->name, \get_debug_type($result)));
        }

        return new SynthesizedAudio($result->getContent(), $result->getMimeType());
    }
}
