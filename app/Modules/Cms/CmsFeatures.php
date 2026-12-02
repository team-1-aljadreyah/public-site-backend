<?php

declare(strict_types=1);

namespace App\Modules\Cms;

use Illuminate\Support\Facades\Schema;
use Throwable;

/**
 * Which CMS schema we are reading. The app works with the original CMS schema ("v1") and the
 * 2026-12-01 upgrade ("v2"); each v2 feature switches on when its columns/tables are readable
 * by our user. Checked once per request (a few information_schema lookups).
 *
 * A feature also stays off when its grant is missing, so an incomplete grant degrades to v1
 * behaviour instead of failing; `site:check-cms-schema` reports which v2 features are off.
 */
final class CmsFeatures
{
    /** @var array<string, bool> */
    private array $memo = [];

    /** content_translations.live / live_snapshot_json: a re-edited translation keeps its last approved text public. */
    public function translationSnapshots(): bool
    {
        return $this->columns('content_translations', ['live', 'live_snapshot_json']);
    }

    /** content_items.noindex */
    public function noindex(): bool
    {
        return $this->columns('content_items', ['noindex']);
    }

    public function programme(): bool
    {
        return $this->table('programme_files') && $this->table('programme_file_versions');
    }

    /** info_documents: citizen page, FAQ, media kit, accessibility. */
    public function infoPages(): bool
    {
        return $this->table('info_documents');
    }

    public function seo(): bool
    {
        return $this->table('seo_settings') && $this->table('seo_redirects');
    }

    /** The public_site_settings view (created by `site:grants-sql`; only the groups we may read). */
    public function settings(): bool
    {
        return $this->table(CmsTables::SETTINGS_VIEW);
    }

    /** @return array<string, bool> feature => on */
    public function all(): array
    {
        return [
            'translation snapshots' => $this->translationSnapshots(),
            'noindex' => $this->noindex(),
            'programme' => $this->programme(),
            'info pages' => $this->infoPages(),
            'seo' => $this->seo(),
            'settings' => $this->settings(),
        ];
    }

    private function table(string $table): bool
    {
        return $this->memo["t:{$table}"] ??= $this->safely(static fn (): bool => Schema::connection('cms')->hasTable($table)
            || in_array($table, self::views(), true));
    }

    private function columns(string $table, array $columns): bool
    {
        return $this->memo['c:'.$table.':'.implode(',', $columns)] ??= $this->safely(static fn (): bool => Schema::connection('cms')->hasColumns($table, $columns));
    }

    /** @return list<string> */
    private static function views(): array
    {
        try {
            return array_column(Schema::connection('cms')->getViews(), 'name');
        } catch (Throwable) {
            return [];
        }
    }

    private function safely(callable $check): bool
    {
        try {
            return (bool) $check();
        } catch (Throwable) {
            return false;
        }
    }
}
