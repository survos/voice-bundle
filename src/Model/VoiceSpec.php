<?php

declare(strict_types=1);

namespace Survos\VoiceBundle\Model;

/**
 * Everything that decides how a text sounds: the engine, the voice and its settings. Together with
 * the text it decides the clip's key, so an unchanged line reuses its stored file.
 *
 * The text is not part of the spec, because one voice speaks many lines. Normalise text (strip
 * tags, trim) before passing it, or two spellings of a line become two files.
 */
final readonly class VoiceSpec
{
    /** response_format => [mime type, file extension] */
    public const array FORMATS = [
        'mp3' => ['audio/mpeg', 'mp3'],
        'wav' => ['audio/wav', 'wav'],
        'opus' => ['audio/ogg', 'opus'],
        'aac' => ['audio/aac', 'aac'],
        'flac' => ['audio/flac', 'flac'],
    ];

    /**
     * @param string                $engine  engine name from survos_voice.engines (voicestudio, openai, say, ...)
     * @param string                $voice   voice id as the engine knows it
     * @param string|null           $model   speech model (kittentts, omnivoice, gpt-4o-mini-tts); engines without models ignore it
     * @param float|null            $speed   0.25 to 4.0 on OpenAI-compatible servers; null leaves the engine default
     * @param int|null              $seed    pins sampling, so a designed voice stays the same voice from line to line
     * @param array<string, scalar> $options extra server options passed through as-is (num_step, ...); they change the audio, so they are part of the key
     */
    public function __construct(
        public string $engine,
        public string $voice,
        public ?string $model = null,
        public ?string $instructions = null,
        public ?float $speed = null,
        public ?int $seed = null,
        public string $format = 'mp3',
        public array $options = [],
    ) {
        if ('' === \trim($engine) || '' === \trim($voice)) {
            throw new \InvalidArgumentException('A voice needs an engine and a voice id.');
        }
        if (!\array_key_exists($format, self::FORMATS)) {
            throw new \InvalidArgumentException(\sprintf('Unsupported audio format "%s"; use one of %s.', $format, \implode(', ', \array_keys(self::FORMATS))));
        }
    }

    public function mimeType(): string
    {
        return self::FORMATS[$this->format][0];
    }

    public function extension(): string
    {
        return self::FORMATS[$this->format][1];
    }

    /**
     * The fields that change the audio, in a fixed order, without unset values. Key recipes hash this.
     *
     * @return array<string, scalar|array<string, scalar>>
     */
    public function identity(): array
    {
        $options = $this->options;
        \ksort($options);

        return \array_filter([
            'engine' => $this->engine,
            'voice' => $this->voice,
            'model' => $this->model,
            'instructions' => '' === $this->instructions ? null : $this->instructions,
            'speed' => $this->speed,
            'seed' => $this->seed,
            'format' => $this->format,
            'options' => [] === $options ? null : $options,
        ], static fn (mixed $value): bool => null !== $value);
    }

    /**
     * Options for an OpenAI-compatible /v1/audio/speech body, minus model and input.
     *
     * @return array<string, scalar>
     */
    public function speechOptions(): array
    {
        $options = [...$this->options, 'voice' => $this->voice, 'response_format' => $this->format];
        if (null !== $this->instructions && '' !== $this->instructions) {
            $options['instructions'] = $this->instructions;
        }
        if (null !== $this->speed) {
            $options['speed'] = $this->speed;
        }
        if (null !== $this->seed) {
            $options['seed'] = $this->seed;
        }

        return $options;
    }
}
