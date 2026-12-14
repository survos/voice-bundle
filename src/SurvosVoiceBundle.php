<?php

declare(strict_types=1);

namespace Survos\VoiceBundle;

use Survos\Kit\AbstractSurvosBundle;
use Survos\Kit\SurvosKitBundle;
use Survos\VoiceBundle\Audio\FfmpegAudioProbe;
use Survos\VoiceBundle\Engine\EngineInterface;
use Survos\VoiceBundle\Engine\MacSayEngine;
use Survos\VoiceBundle\Engine\OpenAiCompatibleEngine;
use Survos\VoiceBundle\Engine\PlatformEngine;
use Survos\VoiceBundle\Key\DefaultVoiceKey;
use Survos\VoiceBundle\Legacy\LegacyUrlResolverInterface;
use Survos\VoiceBundle\Messenger\GenerateVoiceHandler;
use Survos\VoiceBundle\Messenger\GenerateVoiceMessage;
use Symfony\Component\Config\Definition\Configurator\DefinitionConfigurator;
use Symfony\Component\DependencyInjection\Argument\TaggedIteratorArgument;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\DependencyInjection\Kernel\RequiredBundle;
use Symfony\Component\DependencyInjection\Loader\Configurator\ContainerConfigurator;
use Symfony\Component\DependencyInjection\Reference;
use Symfony\Component\Messenger\MessageBusInterface;

#[RequiredBundle(SurvosKitBundle::class)]
// Symfony\Component\HttpKernel\Bundle\Bundle <-- Flex auto-registration marker (see Survos\Kit\AbstractSurvosBundle)
final class SurvosVoiceBundle extends AbstractSurvosBundle
{
    public const string DEFAULT_TRANSPORT = 'voice';
    public const string DEFAULT_DSN = 'doctrine://default?queue_name=voice';

    public function configure(DefinitionConfigurator $definition): void
    {
        $definition->rootNode()
            ->children()
                ->scalarNode('storage')
                    ->info('Service id of the Flysystem operator that holds the clips (usually public S3, e.g. "voices.storage").')
                    ->isRequired()->cannotBeEmpty()
                ->end()
                ->scalarNode('public_url')
                    ->info('Public URL of the storage root, INCLUDING the Flysystem prefix if the storage has one: clip URLs are this plus the clip path. The bucket URL alone gives 404s.')
                    ->isRequired()->cannotBeEmpty()
                ->end()
                ->scalarNode('prefix')
                    ->info('Folder inside the storage for clips; empty when the storage is dedicated to voices.')
                    ->defaultValue('')
                ->end()
                ->scalarNode('key')
                    ->info('Service id of a VoiceKeyInterface. Default: DefaultVoiceKey (sha256). Apps with clips already stored keep their own recipe here so nothing is re-synthesised.')
                    ->defaultNull()
                ->end()
                ->scalarNode('visibility')
                    ->info('Flysystem visibility for written clips, e.g. "public"; null leaves it to the storage or bucket policy.')
                    ->defaultNull()
                ->end()
                ->scalarNode('ffprobe')
                    ->info('ffprobe binary for clip length; null skips measuring.')
                    ->defaultValue('ffprobe')
                ->end()
                ->scalarNode('ffmpeg')
                    ->info('ffmpeg binary, for the speech range (silencedetect) and VoiceLibrary::derive().')
                    ->defaultValue('ffmpeg')
                ->end()
                ->booleanNode('speech_range')
                    ->info('Record speechStart/speechDuration (the clip minus leading and trailing silence) in each sidecar.')
                    ->defaultTrue()
                ->end()
                ->scalarNode('cache')
                    ->info('Cache pool service id for the storage listing that has() answers from; null asks the storage each time.')
                    ->defaultValue('cache.app')
                ->end()
                ->integerNode('index_ttl')
                    ->info('Seconds the storage listing is cached.')
                    ->defaultValue(600)
                ->end()
                ->arrayNode('engines')
                    ->info('Engines by name; VoiceSpec::$engine picks one. Apps can also add services implementing EngineInterface.')
                    ->useAttributeAsKey('name')
                    ->normalizeKeys(false)
                    ->arrayPrototype()
                        ->children()
                            ->enumNode('type')
                                ->info('openai_compatible: a /v1/audio/speech server (VoiceStudio) via the Generic bridge. platform: an existing Symfony AI platform service (OpenAI). macos_say: the say command.')
                                ->values(['openai_compatible', 'platform', 'macos_say'])
                                ->isRequired()
                            ->end()
                            ->scalarNode('base_url')->info('openai_compatible: server URL, e.g. %env(VOICESTUDIO_URL)%')->defaultNull()->end()
                            ->scalarNode('api_key')->info('openai_compatible: bearer key; loopback servers need none')->defaultNull()->end()
                            ->integerNode('timeout')->info('openai_compatible: seconds per request; long lines on one GPU worker can take minutes')->defaultValue(300)->end()
                            ->scalarNode('health')->info('openai_compatible: path checked by unavailableReason(); null skips the check')->defaultValue('/health')->end()
                            ->scalarNode('speech_path')->info('openai_compatible: speech endpoint path')->defaultValue('/v1/audio/speech')->end()
                            ->scalarNode('platform')->info('platform: Symfony AI platform service id, e.g. ai.platform.openai')->defaultNull()->end()
                            ->scalarNode('default_model')->info('Model used when a VoiceSpec has none')->defaultNull()->end()
                            ->integerNode('rate')->info('macos_say: words per minute')->defaultValue(165)->end()
                        ->end()
                    ->end()
                    ->defaultValue([])
                ->end()
                ->arrayNode('queue')
                    ->addDefaultsIfNotSet()
                    ->children()
                        ->scalarNode('transport')
                            ->info('Messenger transport the bundle adds and routes GenerateVoiceMessage to. false: add nothing and route it yourself.')
                            ->defaultValue(self::DEFAULT_TRANSPORT)
                        ->end()
                        ->scalarNode('dsn')->defaultValue(self::DEFAULT_DSN)->end()
                    ->end()
                ->end()
            ->end();
    }

    /**
     * @param array{storage: string, public_url: string, prefix: string, key: ?string, visibility: ?string, ffprobe: ?string, ffmpeg: ?string, speech_range: bool, cache: ?string, index_ttl: int, engines: array<string, array<string, mixed>>} $config
     */
    public function loadExtension(array $config, ContainerConfigurator $container, ContainerBuilder $builder): void
    {
        parent::loadExtension($config, $container, $builder);

        $builder->setAlias('survos_voice.storage', $config['storage']);

        $builder->registerForAutoconfiguration(EngineInterface::class)->addTag(EngineInterface::TAG);
        $builder->registerForAutoconfiguration(LegacyUrlResolverInterface::class)->addTag(LegacyUrlResolverInterface::TAG);

        foreach ($config['engines'] as $name => $engine) {
            $this->registerEngine((string) $name, $engine, $builder);
        }

        $probe = null;
        if (null !== $config['ffprobe'] && '' !== $config['ffprobe']) {
            $builder->register(FfmpegAudioProbe::class)
                ->setArgument('$ffprobe', $config['ffprobe'])
                ->setArgument('$ffmpeg', $config['speech_range'] ? $config['ffmpeg'] : null);
            $probe = new Reference(FfmpegAudioProbe::class);
        }

        if (null === $config['key']) {
            $builder->register(DefaultVoiceKey::class);
        }

        $builder->register(VoiceLibrary::class)
            ->setPublic(true)
            ->setArguments([
                '$storage' => new Reference('survos_voice.storage'),
                '$publicUrl' => $config['public_url'],
                '$engines' => new TaggedIteratorArgument(EngineInterface::TAG),
                '$keys' => new Reference($config['key'] ?? DefaultVoiceKey::class),
                '$probe' => $probe,
                '$cache' => null === $config['cache'] ? null : new Reference($config['cache']),
                '$bus' => interface_exists(MessageBusInterface::class) ? new Reference(MessageBusInterface::class, ContainerInterface::NULL_ON_INVALID_REFERENCE) : null,
                '$prefix' => $config['prefix'],
                '$writeConfig' => null === $config['visibility'] ? [] : ['visibility' => $config['visibility']],
                '$legacyResolvers' => new TaggedIteratorArgument(LegacyUrlResolverInterface::TAG),
                '$ffmpeg' => $config['ffmpeg'] ?? 'ffmpeg',
                '$indexTtl' => $config['index_ttl'],
            ]);

        if (interface_exists(MessageBusInterface::class)) {
            $builder->register(GenerateVoiceHandler::class)->setAutowired(true)->setAutoconfigured(true);
        }
    }

    public function prependExtension(ContainerConfigurator $container, ContainerBuilder $builder): void
    {
        parent::prependExtension($container, $builder);

        if (!interface_exists(MessageBusInterface::class) || !$builder->hasExtension('framework')) {
            return;
        }

        // The app's queue settings, read before the config is processed: last one wins, as Symfony merges them.
        $transport = self::DEFAULT_TRANSPORT;
        $dsn = self::DEFAULT_DSN;
        foreach ($builder->getExtensionConfig('survos_voice') as $config) {
            $queue = \is_array($config['queue'] ?? null) ? $config['queue'] : [];
            if (\array_key_exists('transport', $queue)) {
                $transport = $queue['transport'];
            }
            if (\is_string($queue['dsn'] ?? null)) {
                $dsn = $queue['dsn'];
            }
        }
        if (!\is_string($transport) || '' === $transport) {
            return;
        }

        $builder->prependExtensionConfig('framework', [
            'messenger' => [
                'transports' => [$transport => $dsn],
                'routing' => [GenerateVoiceMessage::class => $transport],
            ],
        ]);
    }

    /** @param array<string, mixed> $engine */
    private function registerEngine(string $name, array $engine, ContainerBuilder $builder): void
    {
        $id = 'survos_voice.engine.'.$name;
        $definition = match ($engine['type']) {
            'openai_compatible' => $builder->register($id, OpenAiCompatibleEngine::class)->setArguments([
                '$name' => $name,
                '$httpClient' => new Reference('http_client'),
                '$baseUrl' => $engine['base_url'] ?? throw new \InvalidArgumentException(\sprintf('survos_voice.engines.%s.base_url is required for an openai_compatible engine.', $name)),
                '$apiKey' => $engine['api_key'],
                '$timeout' => $engine['timeout'],
                '$healthPath' => $engine['health'],
                '$speechPath' => $engine['speech_path'],
                '$defaultModel' => $engine['default_model'],
            ]),
            'platform' => $builder->register($id, PlatformEngine::class)->setArguments([
                '$name' => $name,
                '$platform' => new Reference(\is_string($engine['platform']) ? $engine['platform'] : throw new \InvalidArgumentException(\sprintf('survos_voice.engines.%s.platform (a Symfony AI platform service id) is required for a platform engine.', $name))),
                '$defaultModel' => $engine['default_model'],
            ]),
            'macos_say' => $builder->register($id, MacSayEngine::class)->setArguments([
                '$name' => $name,
                '$rate' => $engine['rate'],
            ]),
            default => throw new \InvalidArgumentException(\sprintf('Unknown voice engine type for "%s".', $name)),
        };
        $definition->addTag(EngineInterface::TAG);
    }
}
