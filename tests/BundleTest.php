<?php

declare(strict_types=1);

namespace Survos\VoiceBundle\Tests;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Survos\VoiceBundle\Engine\MacSayEngine;
use Survos\VoiceBundle\Engine\OpenAiCompatibleEngine;
use Survos\VoiceBundle\Messenger\GenerateVoiceMessage;
use Survos\VoiceBundle\SurvosVoiceBundle;
use Survos\VoiceBundle\Tests\Fixtures\VoiceTestKernel;
use Survos\VoiceBundle\VoiceLibrary;
use Symfony\Component\Filesystem\Filesystem;

#[CoversClass(SurvosVoiceBundle::class)]
final class BundleTest extends TestCase
{
    private string $dir;

    protected function setUp(): void
    {
        $this->dir = \sys_get_temp_dir().'/voice-kernel-'.\bin2hex(\random_bytes(6));
    }

    protected function tearDown(): void
    {
        new Filesystem()->remove($this->dir);
    }

    /** @param array<string, mixed> $config */
    private function boot(array $config): VoiceTestKernel
    {
        $kernel = new VoiceTestKernel($config, $this->dir);
        $kernel->boot();

        return $kernel;
    }

    #[Test]
    public function wiresTheLibraryEnginesAndQueue(): void
    {
        $kernel = $this->boot([
            'storage' => 'voices.storage',
            'public_url' => 'https://bucket.example.org/rph/voices',
            'engines' => [
                'voicestudio' => ['type' => 'openai_compatible', 'base_url' => 'http://127.0.0.1:1'],
                'say' => ['type' => 'macos_say'],
            ],
            'queue' => ['dsn' => 'in-memory://'],
        ]);
        try {
            $container = $kernel->getContainer();
            $library = $container->get(VoiceLibrary::class);
            self::assertInstanceOf(VoiceLibrary::class, $library);
            self::assertSame(['voicestudio', 'say'], $library->engines());
            self::assertInstanceOf(OpenAiCompatibleEngine::class, $container->get('test.service_container')->get('survos_voice.engine.voicestudio'));
            self::assertInstanceOf(MacSayEngine::class, $container->get('test.service_container')->get('survos_voice.engine.say'));
            self::assertNotNull($library->unavailableReason('voicestudio'), 'Nothing listens on port 1.');

            $routing = $container->get('test.service_container')->get('messenger.senders_locator');
            self::assertNotEmpty(\iterator_to_array($routing->getSenders(new \Symfony\Component\Messenger\Envelope(new GenerateVoiceMessage(new \Survos\VoiceBundle\Model\VoiceSpec('say', 'Samantha'), 'Hi.')))));
            self::assertTrue($container->get('test.service_container')->has('messenger.transport.voice'));
        } finally {
            $kernel->shutdown();
        }
    }

    #[Test]
    public function theQueueCanBeLeftToTheApp(): void
    {
        $kernel = $this->boot([
            'storage' => 'voices.storage',
            'public_url' => 'https://bucket.example.org/voices',
            'queue' => ['transport' => false],
        ]);
        try {
            self::assertFalse($kernel->getContainer()->get('test.service_container')->has('messenger.transport.voice'));
        } finally {
            $kernel->shutdown();
        }
    }

    #[Test]
    public function thePublicUrlIsRequired(): void
    {
        $this->expectExceptionMessage('public_url');
        $this->boot(['storage' => 'voices.storage']);
    }
}
