<?php

declare(strict_types=1);

namespace App\Support\Cms;

use Illuminate\Database\Eloquent\Model;
use LogicException;

/**
 * Base for every model that maps a CMS table. This app only reads the CMS:
 * any attempt to save or delete throws, before a query is ever sent.
 * (The database user and the read-only session refuse writes too.)
 */
abstract class CmsModel extends Model
{
    protected $connection = 'cms';

    public $incrementing = false;

    protected $keyType = 'string';

    protected $guarded = ['*'];

    protected static function booted(): void
    {
        $refuse = static function (): never {
            throw new LogicException('The CMS database is read-only for the public site backend.');
        };

        static::saving($refuse);
        static::deleting($refuse);
    }
}
