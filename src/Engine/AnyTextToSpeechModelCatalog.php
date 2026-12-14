<?php

declare(strict_types=1);

namespace Survos\VoiceBundle\Engine;

use Symfony\AI\Platform\Capability;
use Symfony\AI\Platform\Model;
use Symfony\AI\Platform\ModelCatalog\AbstractModelCatalog;

/**
 * Every model name is a speech model. Voice profiles pick the model per voice (kittentts,
 * omnivoice, mlx-audio, ...), so the catalog cannot list them up front.
 */
final class AnyTextToSpeechModelCatalog extends AbstractModelCatalog
{
    /** Generic bridge text to speech: symfony/ai#3058, from the tacman/ai-generic-platform fork until released. */
    public const string MODEL_CLASS = 'Symfony\AI\Platform\Bridge\Generic\TextToSpeechModel';

    public function __construct()
    {
        $this->models = [];
    }

    public function getModel(string $modelName): Model
    {
        if (!\class_exists(self::MODEL_CLASS)) {
            throw new \LogicException(OpenAiCompatibleEngine::MISSING_TTS);
        }
        $parsed = $this->parseModelName($modelName);
        $class = self::MODEL_CLASS;
        $model = new $class($parsed['name'], [Capability::INPUT_TEXT, Capability::OUTPUT_AUDIO, Capability::TEXT_TO_SPEECH], $parsed['options']);
        \assert($model instanceof Model);

        return $model;
    }
}
