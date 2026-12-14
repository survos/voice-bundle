<?php

declare(strict_types=1);

namespace Survos\VoiceBundle\Tests;

use League\Flysystem\Filesystem;
use League\Flysystem\Local\LocalFilesystemAdapter;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Survos\VoiceBundle\Engine\PlatformEngine;
use Survos\VoiceBundle\Event\VoiceGeneratedEvent;
use Survos\VoiceBundle\Messenger\GenerateVoiceHandler;
use Survos\VoiceBundle\Messenger\GenerateVoiceMessage;
use Survos\VoiceBundle\Model\VoiceClip;
use Survos\VoiceBundle\Model\VoiceSpec;
use Survos\VoiceBundle\Tests\Fixtures\CountingEngine;
use Survos\VoiceBundle\Tests\Fixtures\FixedProbe;
use Survos\VoiceBundle\Tests\Fixtures\OldPathResolver;
use Survos\VoiceBundle\Tests\Fixtures\RecordingBus;
use Survos\VoiceBundle\Tests\Fixtures\ZmKey;
use Survos\VoiceBundle\VoiceLibrary;
use Symfony\AI\Platform\Exception\RateLimitExceededException;
use Symfony\AI\Platform\Result\BinaryResult;
use Symfony\AI\Platform\Result\TextResult;
use Symfony\AI\Platform\Test\MockPlatformFactory;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\EventDispatcher\EventDispatcher;
use Symfony\Component\Filesystem\Filesystem as LocalFiles;
use Symfony\Component\Messenger\Exception\RecoverableMessageHandlingException;

#[CoversClass(VoiceLibrary::class)]
#[CoversClass(VoiceClip::class)]
#[CoversClass(PlatformEngine::class)]
#[CoversClass(GenerateVoiceHandler::class)]
final class VoiceLibraryTest extends TestCase
{
    private const string PUBLIC_URL = 'https://bucket.example.org/rph/voices/';

    private string $dir;
    private Filesystem $storage;
    private CountingEngine $engine;
    private FixedProbe $probe;
    private ArrayAdapter $cache;
    private RecordingBus $bus;

    protected function setUp(): void
    {
        $this->dir = \sys_get_temp_dir().'/voice-test-'.\bin2hex(\random_bytes(6));
        $this->storage = new Filesystem(new LocalFilesystemAdapter($this->dir));
        $this->engine = new CountingEngine();
        $this->probe = new FixedProbe(3.25);
        $this->cache = new ArrayAdapter();
        $this->bus = new RecordingBus();
    }

    protected function tearDown(): void
    {
        new LocalFiles()->remove($this->dir);
    }

    /** @param list<\Survos\VoiceBundle\Engine\EngineInterface>|null $engines */
    private function library(?array $engines = null, string $prefix = '', ?\Survos\VoiceBundle\Key\VoiceKeyInterface $keys = null): VoiceLibrary
    {
        return new VoiceLibrary(
            storage: $this->storage,
            publicUrl: self::PUBLIC_URL,
            engines: $engines ?? [$this->engine],
            keys: $keys ?? new \Survos\VoiceBundle\Key\DefaultVoiceKey(),
            probe: $this->probe,
            cache: $this->cache,
            bus: $this->bus,
            prefix: $prefix,
            legacyResolvers: [new OldPathResolver()],
        );
    }

    private static function spec(string $voice = 'expr-voice-2-f'): VoiceSpec
    {
        return new VoiceSpec('fake', $voice, 'kittentts');
    }

    #[Test]
    public function generatesStoresAndDescribesAClip(): void
    {
        $library = $this->library();
        $key = $library->key(self::spec(), 'Main Street, 1910.');

        $clip = $library->generate(self::spec(), 'Main Street, 1910.');

        self::assertTrue($clip->generated);
        self::assertSame(\substr($key, 0, 2).'/'.$key.'.mp3', $clip->path);
        self::assertSame(self::PUBLIC_URL.$clip->path, $clip->url);
        self::assertSame($library->url(self::spec(), 'Main Street, 1910.'), $clip->url);
        self::assertSame('audio/mpeg', $clip->mimeType);
        self::assertSame(3.25, $clip->seconds);
        self::assertSame(0.12, $clip->speechStart);
        self::assertSame(2.9, $clip->speechDuration);
        self::assertSame("ID3\x04expr-voice-2-f:Main Street, 1910.", $this->storage->read($clip->path));

        $sidecar = \json_decode($this->storage->read(\substr($key, 0, 2).'/'.$key.'.json'), true);
        self::assertIsArray($sidecar);
        self::assertSame(1, $sidecar['v']);
        self::assertSame('fake', $sidecar['engine']);
        self::assertSame('kittentts', $sidecar['model']);
        self::assertSame(2.9, $sidecar['speechDuration']);
    }

    #[Test]
    public function anUnchangedLineIsReusedWithoutSynthesisOrProbe(): void
    {
        $library = $this->library();
        $library->generate(self::spec(), 'Hello.');
        $again = $library->generate(self::spec(), 'Hello.');

        self::assertFalse($again->generated);
        self::assertSame(1, $this->engine->calls);
        self::assertSame(1, $this->probe->calls);
        self::assertSame(3.25, $again->seconds);
        self::assertSame('expr-voice-2-f', $again->voice);

        self::assertTrue($library->generate(self::spec(), 'Hello.', force: true)->generated);
        self::assertSame(2, $this->engine->calls);
    }

    #[Test]
    public function findNeverSynthesises(): void
    {
        $library = $this->library();

        self::assertNull($library->find(self::spec(), 'Not yet.'));
        self::assertSame(0, $this->engine->calls);
    }

    #[Test]
    public function hasAnswersFromOneCachedListingAndLearnsNewClips(): void
    {
        $library = $this->library(prefix: 'speech');
        $library->generate(self::spec(), 'One.');

        self::assertTrue($library->has(self::spec(), 'One.'));
        self::assertFalse($library->has(self::spec(), 'Two.'));

        // Written behind the library's back: the cached listing does not know it yet...
        $path = $library->path(self::spec(), 'Two.');
        $this->storage->write($path, 'ID3 elsewhere');
        self::assertFalse($library->has(self::spec(), 'Two.'));
        $library->clearIndex();
        self::assertTrue($library->has(self::spec(), 'Two.'));

        // ...but clips the library stores itself are added to it.
        $library->generate(self::spec(), 'Three.');
        self::assertTrue($library->has(self::spec(), 'Three.'));
        self::assertStringStartsWith('speech/', $path);
    }

    #[Test]
    public function audioWithoutASidecarIsMeasuredOnce(): void
    {
        $library = $this->library();
        $path = $library->path(self::spec(), 'Uploaded.');
        $this->storage->write($path, 'ID3 uploaded');

        $clip = $library->find(self::spec(), 'Uploaded.');

        self::assertNotNull($clip);
        self::assertFalse($clip->generated);
        self::assertSame(3.25, $clip->seconds);
        self::assertTrue($this->storage->fileExists(\substr($path, 0, -4).'.json'));
        self::assertSame(1, $this->probe->calls);
        $library->find(self::spec(), 'Uploaded.');
        self::assertSame(1, $this->probe->calls);
    }

    #[Test]
    public function readsAnRphSidecarThatPredatesTheBundle(): void
    {
        $key = \str_repeat('ab', 32);
        $this->storage->write('ab/'.$key.'.mp3', 'ID3 rph');
        $this->storage->write('ab/'.$key.'.json', '{"seconds":1.5,"speechStart":0.04,"speechDuration":1.3}');

        $clip = $this->library()->findKey($key);

        self::assertNotNull($clip);
        self::assertSame(1.5, $clip->seconds);
        self::assertSame(1.3, $clip->speechDuration);
        self::assertSame('audio/mpeg', $clip->mimeType);
        self::assertNull($clip->voice);
        self::assertSame(0, $this->probe->calls);
    }

    #[Test]
    public function twoFormatsUnderOneAppKeyKeepTheirOwnSidecars(): void
    {
        // ZM's key leaves the format out, so the mp3 and the wav of one line share {key}.
        $mp3 = self::spec();
        $wav = new VoiceSpec('fake', 'expr-voice-2-f', 'kittentts', format: 'wav');
        $this->library(keys: new ZmKey())->generate($mp3, 'Same line.');
        $this->probe = new FixedProbe(7.5);
        $wavClip = $this->library(keys: new ZmKey())->generate($wav, 'Same line.');

        $library = $this->library(keys: new ZmKey());
        self::assertSame(\substr($wavClip->path, 0, -4).'.wav.json', $library->sidecarPath($wavClip->path));
        self::assertSame(3.25, $library->find($mp3, 'Same line.')?->seconds);
        self::assertSame(7.5, $library->find($wav, 'Same line.')?->seconds);
    }

    #[Test]
    public function aSidecarWhoseAudioIsGoneIsNotAClip(): void
    {
        $library = $this->library();
        $clip = $library->generate(self::spec(), 'Deleted by hand.');
        $this->storage->delete($clip->path);

        self::assertNull($library->find(self::spec(), 'Deleted by hand.'));
        self::assertNull($library->findKey($clip->key));

        $again = $library->generate(self::spec(), 'Deleted by hand.');
        self::assertSame(2, $this->engine->calls);
        self::assertTrue($this->storage->fileExists($again->path));
    }

    #[Test]
    public function resolvesPublicAndLegacyUrls(): void
    {
        $library = $this->library();
        $clip = $library->generate(self::spec(), 'Resolve me.');

        self::assertSame($clip->path, $library->resolve($clip->url));
        self::assertSame($clip->path, $library->resolve('/media/voices/'.$clip->key.'.mp3'));
        self::assertSame($clip->key, $library->findUrl($clip->url)?->key);
        self::assertNull($library->resolve(self::PUBLIC_URL.'../secret.mp3'));
        self::assertNull($library->resolve('https://elsewhere.example.org/a.mp3'));
        self::assertNull($library->findKey('not-a-key'));
    }

    #[Test]
    public function anAppKeepsItsOwnKeyRecipe(): void
    {
        // ZM's stored file name for this line was its hash; the bundle finds the same key.
        $library = $this->library(keys: new ZmKey());
        $spec = new VoiceSpec('fake', 'coral', 'gpt-4o-mini-tts');

        self::assertSame(\substr(\hash('sha256', "Main Street, 1910.\0coral\0gpt-4o-mini-tts\0"), 0, 16), $library->key($spec, 'Main Street, 1910.'));
    }

    #[Test]
    public function requestQueuesAndReturnsTheFutureUrl(): void
    {
        $library = $this->library();

        $url = $library->request(self::spec(), 'Later.', 'scene', '42', ['story' => 'zm:guide']);

        self::assertSame($library->url(self::spec(), 'Later.'), $url);
        self::assertCount(1, $this->bus->messages);
        $message = $this->bus->messages[0];
        self::assertInstanceOf(GenerateVoiceMessage::class, $message);
        self::assertSame('42', $message->ownerId);
        self::assertSame(0, $this->engine->calls);
    }

    #[Test]
    public function aMissingOrUnavailableEngineSaysWhy(): void
    {
        $library = $this->library([new CountingEngine('voicestudio', 'VoiceStudio is not running.')]);

        self::assertSame('VoiceStudio is not running.', $library->unavailableReason('voicestudio'));
        self::assertStringContainsString('configured: voicestudio', (string) $library->unavailableReason('fake'));

        $this->expectExceptionMessage('VoiceStudio is not running.');
        $library->generate(new VoiceSpec('voicestudio', 'v', 'm'), 'Hi.');
    }

    #[Test]
    public function aPlatformEngineSendsTheModelAndSpeechOptions(): void
    {
        $seen = [];
        $platform = MockPlatformFactory::createPlatform(function (...$args) use (&$seen) {
            $seen[] = $args;

            return new BinaryResult('ID3 from platform', 'audio/mpeg');
        });
        $library = $this->library([new PlatformEngine('openai', $platform)]);

        $clip = $library->generate(new VoiceSpec('openai', 'coral', 'gpt-4o-mini-tts', 'Warm.', speed: 1.1), 'Platform line.');

        self::assertSame('ID3 from platform', $this->storage->read($clip->path));
        self::assertNotEmpty($seen);
        self::assertStringContainsString('coral', \json_encode($seen, \JSON_THROW_ON_ERROR));
    }

    #[Test]
    public function aPlatformEngineRefusesANonAudioResult(): void
    {
        $platform = MockPlatformFactory::createPlatform(fn () => new TextResult('not audio'));
        $library = $this->library([new PlatformEngine('openai', $platform)]);

        $this->expectExceptionMessage('did not return audio');
        $library->generate(new VoiceSpec('openai', 'coral', 'gpt-4o-mini-tts'), 'Hi.');
    }

    #[Test]
    public function aPlatformEngineNeedsAModel(): void
    {
        $library = $this->library([new PlatformEngine('openai', MockPlatformFactory::createPlatform(fn () => new BinaryResult('x')))]);

        $this->expectExceptionMessage('needs a model');
        $library->generate(new VoiceSpec('openai', 'coral'), 'Hi.');
    }

    #[Test]
    public function theHandlerStoresAndAnnounces(): void
    {
        $dispatcher = new EventDispatcher();
        $events = [];
        $dispatcher->addListener(VoiceGeneratedEvent::class, function (VoiceGeneratedEvent $event) use (&$events): void {
            $events[] = $event;
        });
        $handler = new GenerateVoiceHandler($this->library(), $dispatcher);

        $clip = $handler(new GenerateVoiceMessage(self::spec(), 'Queued line.', ownerType: 'scene', ownerId: '7'));

        self::assertTrue($clip->generated);
        self::assertCount(1, $events);
        self::assertSame('7', $events[0]->message->ownerId);
        self::assertSame($clip, $events[0]->clip);
    }

    #[Test]
    public function aBusyServerIsRetriedLater(): void
    {
        $platform = MockPlatformFactory::createPlatform(fn () => throw new RateLimitExceededException(12));
        $handler = new GenerateVoiceHandler($this->library([new PlatformEngine('voicestudio', $platform)]), new EventDispatcher());

        try {
            $handler(new GenerateVoiceMessage(new VoiceSpec('voicestudio', 'v', 'kittentts'), 'Busy.'));
            self::fail('Expected a recoverable exception.');
        } catch (RecoverableMessageHandlingException $e) {
            self::assertSame(12000, $e->getRetryDelay());
        }
    }

    #[Test]
    public function storeRejectsAPathOutsideTheLayout(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->library()->store('narration/story/intro.mp3', 'ID3');
    }
}
