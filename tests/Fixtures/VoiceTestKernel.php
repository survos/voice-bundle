<?php

declare(strict_types=1);

namespace Survos\VoiceBundle\Tests\Fixtures;

use League\Flysystem\Filesystem;
use League\Flysystem\InMemory\InMemoryFilesystemAdapter;
use League\Flysystem\Local\LocalFilesystemAdapter;
use Survos\Kit\SurvosKitBundle;
use Survos\VoiceBundle\SurvosVoiceBundle;
use Symfony\Bundle\FrameworkBundle\FrameworkBundle;
use Symfony\Bundle\FrameworkBundle\Kernel\MicroKernelTrait;
use Symfony\Component\DependencyInjection\Loader\Configurator\ContainerConfigurator;
use Symfony\Component\HttpKernel\Kernel;

use function Symfony\Component\DependencyInjection\Loader\Configurator\inline_service;

final class VoiceTestKernel extends Kernel
{
    use MicroKernelTrait;

    /** @param array<string, mixed> $voiceConfig */
    public function __construct(private readonly array $voiceConfig, private readonly string $dir)
    {
        parent::__construct('test', true);
    }

    public function registerBundles(): iterable
    {
        yield new FrameworkBundle();
        yield new SurvosKitBundle();
        yield new SurvosVoiceBundle();
    }

    public function getProjectDir(): string
    {
        return $this->dir;
    }

    public function getCacheDir(): string
    {
        return $this->dir.'/cache/'.\md5(\serialize($this->voiceConfig));
    }

    public function getLogDir(): string
    {
        return $this->dir.'/log';
    }

    protected function configureContainer(ContainerConfigurator $container): void
    {
        $container->extension('framework', ['secret' => 'test', 'test' => true, 'http_client' => [], 'messenger' => []]);
        $container->extension('survos_voice', $this->voiceConfig);
        $container->services()
            ->set('voices.storage', Filesystem::class)
                ->args([\class_exists(InMemoryFilesystemAdapter::class)
                    ? inline_service(InMemoryFilesystemAdapter::class)
                    : inline_service(LocalFilesystemAdapter::class)->args([$this->dir.'/storage'])])
                ->public();
    }
}
