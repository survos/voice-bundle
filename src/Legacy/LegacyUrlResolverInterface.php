<?php

declare(strict_types=1);

namespace Survos\VoiceBundle\Legacy;

use Symfony\Component\DependencyInjection\Attribute\AutoconfigureTag;

/**
 * Maps a URL an app saved before it moved to the bundle (/media/voices/{key}.mp3, ...) to the
 * clip's storage path, so committed data keeps working. VoiceLibrary::resolve() asks each one.
 */
#[AutoconfigureTag(self::TAG)]
interface LegacyUrlResolverInterface
{
    public const string TAG = 'survos_voice.legacy_url_resolver';

    /** The storage path, relative to the voice storage root, or null when the URL is not one of yours. */
    public function resolve(string $url): ?string;
}
