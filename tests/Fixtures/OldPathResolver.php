<?php

declare(strict_types=1);

namespace Survos\VoiceBundle\Tests\Fixtures;

use Survos\VoiceBundle\Legacy\LegacyUrlResolverInterface;

final class OldPathResolver implements LegacyUrlResolverInterface
{
    public function resolve(string $url): ?string
    {
        return 1 === \preg_match('#^/media/voices/(?<key>[0-9a-f]{64})\.mp3$#', $url, $m) ? \substr($m['key'], 0, 2).'/'.$m['key'].'.mp3' : null;
    }
}
