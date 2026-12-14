<?php

declare(strict_types=1);

namespace Survos\VoiceBundle\Tests;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Survos\VoiceBundle\Key\DefaultVoiceKey;
use Survos\VoiceBundle\Model\VoiceSpec;

#[CoversClass(VoiceSpec::class)]
#[CoversClass(DefaultVoiceKey::class)]
final class VoiceSpecTest extends TestCase
{
    #[Test]
    public function theDefaultKeyIsStableSha256(): void
    {
        $spec = new VoiceSpec('voicestudio', 'expr-voice-2-f', 'kittentts');
        $key = new DefaultVoiceKey()->key($spec, 'Walk north on Fourth Street.');

        self::assertMatchesRegularExpression('/^[0-9a-f]{64}$/', $key);
        self::assertSame(
            \hash('sha256', '["survos-voice/v1",{"engine":"voicestudio","voice":"expr-voice-2-f","model":"kittentts","format":"mp3"},"Walk north on Fourth Street."]'),
            $key,
            'The recipe is part of the storage contract: changing it orphans every stored clip.',
        );
    }

    #[Test]
    public function everythingThatChangesTheAudioChangesTheKey(): void
    {
        $keys = new DefaultVoiceKey();
        $base = new VoiceSpec('voicestudio', 'v', 'm');
        $variants = [
            new VoiceSpec('openai', 'v', 'm'),
            new VoiceSpec('voicestudio', 'w', 'm'),
            new VoiceSpec('voicestudio', 'v', 'n'),
            new VoiceSpec('voicestudio', 'v', 'm', 'warmly'),
            new VoiceSpec('voicestudio', 'v', 'm', speed: 1.1),
            new VoiceSpec('voicestudio', 'v', 'm', seed: 7),
            new VoiceSpec('voicestudio', 'v', 'm', format: 'wav'),
            new VoiceSpec('voicestudio', 'v', 'm', options: ['num_step' => 8]),
        ];
        $seen = [$keys->key($base, 'Hi.') => true, $keys->key($base, 'Hi!') => true];
        foreach ($variants as $variant) {
            $seen[$keys->key($variant, 'Hi.')] = true;
        }

        self::assertCount(\count($variants) + 2, $seen);
    }

    #[Test]
    public function optionOrderAndEmptyInstructionsDoNotChangeTheKey(): void
    {
        $keys = new DefaultVoiceKey();

        self::assertSame(
            $keys->key(new VoiceSpec('e', 'v', 'm', options: ['a' => 1, 'b' => 2]), 'x'),
            $keys->key(new VoiceSpec('e', 'v', 'm', options: ['b' => 2, 'a' => 1]), 'x'),
        );
        self::assertSame($keys->key(new VoiceSpec('e', 'v', 'm', ''), 'x'), $keys->key(new VoiceSpec('e', 'v', 'm'), 'x'));
    }

    #[Test]
    public function speechOptionsCarryEverySetValue(): void
    {
        $spec = new VoiceSpec('e', 'coral', 'gpt-4o-mini-tts', 'Calm.', 1.2, 42, 'opus', ['num_step' => 8]);

        self::assertSame(['num_step' => 8, 'voice' => 'coral', 'response_format' => 'opus', 'instructions' => 'Calm.', 'speed' => 1.2, 'seed' => 42], $spec->speechOptions());
        self::assertSame('audio/ogg', $spec->mimeType());
        self::assertSame('opus', $spec->extension());
    }

    #[Test]
    public function rejectsAnIncompleteSpec(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        new VoiceSpec('voicestudio', ' ');
    }

    #[Test]
    public function rejectsAnUnknownFormat(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        new VoiceSpec('voicestudio', 'v', format: 'ogg');
    }
}
