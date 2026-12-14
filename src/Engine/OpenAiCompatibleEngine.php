<?php

declare(strict_types=1);

namespace Survos\VoiceBundle\Engine;

use Survos\VoiceBundle\Model\SynthesizedAudio;
use Survos\VoiceBundle\Model\VoiceSpec;
use Symfony\AI\Platform\Bridge\Generic\Factory;
use Symfony\AI\Platform\PlatformInterface;
use Symfony\Contracts\HttpClient\Exception\ExceptionInterface;
use Symfony\Contracts\HttpClient\HttpClientInterface;

/**
 * A server that speaks OpenAI's /v1/audio/speech (a local VoiceStudio, mlx-audio, ...), reached
 * through Symfony AI's Generic bridge with a catalog that treats every model name as a speech model.
 *
 * The platform is built on first use, so an app without the bridge's text to speech still boots
 * and unavailableReason() says what is missing.
 */
final class OpenAiCompatibleEngine implements EngineInterface
{
    public const string MISSING_TTS = 'Text to speech through the Generic bridge needs symfony/ai-generic-platform with symfony/ai#3058: until it is released, require the tacman/ai-generic-platform fork (branch generic-tts) as a VCS repository.';

    private ?PlatformEngine $engine = null;

    public function __construct(
        private readonly string $name,
        private readonly HttpClientInterface $httpClient,
        private readonly string $baseUrl,
        private readonly ?string $apiKey = null,
        private readonly int $timeout = 300,
        private readonly ?string $healthPath = '/health',
        private readonly string $speechPath = '/v1/audio/speech',
        private readonly ?string $defaultModel = null,
    ) {
    }

    public function name(): string
    {
        return $this->name;
    }

    public function unavailableReason(): ?string
    {
        if (!self::supportsTextToSpeech()) {
            return self::MISSING_TTS;
        }
        if (null === $this->healthPath || '' === $this->healthPath) {
            return null;
        }
        $url = \rtrim($this->baseUrl, '/').$this->healthPath;
        try {
            $status = $this->httpClient->request('GET', $url, ['timeout' => 3])->getStatusCode();

            return 200 === $status ? null : \sprintf('Engine "%s" answered %d at %s.', $this->name, $status, $url);
        } catch (ExceptionInterface $e) {
            return \sprintf('Engine "%s" is not reachable at %s: %s', $this->name, $this->baseUrl, $e->getMessage());
        }
    }

    public function synthesize(string $text, VoiceSpec $spec): SynthesizedAudio
    {
        $this->engine ??= new PlatformEngine($this->name, $this->platform(...), $this->defaultModel);

        return $this->engine->synthesize($text, $spec);
    }

    public static function supportsTextToSpeech(): bool
    {
        if (!\class_exists(Factory::class) || !\class_exists(AnyTextToSpeechModelCatalog::MODEL_CLASS)) {
            return false;
        }
        foreach (new \ReflectionMethod(Factory::class, 'createPlatform')->getParameters() as $parameter) {
            if ('supportsTextToSpeech' === $parameter->getName()) {
                return true;
            }
        }

        return false;
    }

    private function platform(): PlatformInterface
    {
        if (!self::supportsTextToSpeech()) {
            throw new \LogicException(self::MISSING_TTS);
        }
        $name = '' !== $this->name ? $this->name : 'voice';

        // supportsTextToSpeech and speechPath exist only in the bridge with symfony/ai#3058, so they
        // are passed by reflection: supportsTextToSpeech() above checked that this bridge has them.
        $arguments = [
            'baseUrl' => $this->baseUrl,
            'apiKey' => null === $this->apiKey || '' === $this->apiKey ? null : $this->apiKey,
            'httpClient' => $this->httpClient->withOptions(['timeout' => $this->timeout]),
            'modelCatalog' => new AnyTextToSpeechModelCatalog(),
            'supportsCompletions' => false,
            'supportsEmbeddings' => false,
            'name' => $name,
            'supportsTextToSpeech' => true,
            'speechPath' => $this->speechPath,
        ];

        $platform = new \ReflectionMethod(Factory::class, 'createPlatform')->invokeArgs(null, $arguments);
        if (!$platform instanceof PlatformInterface) {
            throw new \LogicException(\sprintf('%s::createPlatform() returned %s.', Factory::class, \get_debug_type($platform)));
        }

        return $platform;
    }
}
