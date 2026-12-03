<?php

declare(strict_types=1);

namespace App\Modules\PublicApi\Support;

use App\Modules\PublicApi\MediaLibrary;

/**
 * Picture references from the CMS (content/committee `art`, homepage slide `art`, video cover,
 * person `portrait`, SEO `shareImage`). Since the CMS's v2 upgrade a reference is one of:
 *
 *   - a drawn placeholder name (ArtKind)         → art: the name,  image: null
 *   - an https:// URL                            → art: null,      image: { src, width: null, height: null }
 *   - a media library id ("m_…")                 → art: null,      image: { src, width, height } from the media view
 *
 * Media ids resolve through the public_site_media view (public files only, see MediaLibrary) with
 * their real width and height; null until that view and SITE_MEDIA_BASE_URL exist. URLs are
 * validated (https only, plain host, no other scheme, never YouTube) by Safe::httpsUrl.
 */
final class Media
{
    public const ART_KINDS = ['podium', 'meeting', 'river', 'arches', 'document', 'lattice'];

    /** @return array{art: ?string, image: ?array{src: string, width: ?int, height: ?int}} */
    public static function ref(mixed $value): array
    {
        if (is_string($value) && in_array($value, self::ART_KINDS, true)) {
            return ['art' => $value, 'image' => null];
        }
        if (is_string($value) && MediaLibrary::isId($value)) {
            // Through the public-media view only: null until it exists, and for any non-public file.
            return ['art' => null, 'image' => app(MediaLibrary::class)->image($value)];
        }

        $url = Safe::httpsUrl($value);

        return ['art' => null, 'image' => $url !== null ? ['src' => $url, 'width' => null, 'height' => null] : null];
    }
}
