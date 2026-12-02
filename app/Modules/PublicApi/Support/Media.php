<?php

declare(strict_types=1);

namespace App\Modules\PublicApi\Support;

/**
 * Picture references from the CMS (content/committee `art`, homepage slide `art`, video cover,
 * person `portrait`, SEO `shareImage`). Since the CMS's v2 upgrade a reference is one of:
 *
 *   - a drawn placeholder name (ArtKind)         → art: the name,  image: null
 *   - an https:// URL                            → art: null,      image: { src, width: null, height: null }
 *   - a media library id ("m_…")                 → art: null,      image: null
 *
 * Media ids stay null until the CMS owner creates the public-media view (README, DevOps checklist):
 * resolving them otherwise needs storage keys that would also expose private files. URLs are
 * validated (https only, plain host, no other scheme) by Safe::httpsUrl.
 */
final class Media
{
    public const ART_KINDS = ['podium', 'meeting', 'river', 'arches', 'document', 'lattice'];

    /** @return array{art: ?string, image: ?array{src: string, width: null, height: null}} */
    public static function ref(mixed $value): array
    {
        if (is_string($value) && in_array($value, self::ART_KINDS, true)) {
            return ['art' => $value, 'image' => null];
        }

        $url = Safe::httpsUrl($value);

        return ['art' => null, 'image' => $url !== null ? ['src' => $url, 'width' => null, 'height' => null] : null];
    }
}
