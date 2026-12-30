<?php

declare(strict_types=1);

namespace Omnichannel\Addons\Content\Models;

use Illuminate\Database\Eloquent\Model;

/** What happened to a release, or that one could not be recorded. */
class SeoArticleReleaseEvent extends Model
{
    public const SYNCED = 'synced';

    public const CAPTURE_FAILED = 'capture_failed';

    /** An archived article went back to work: its earlier decisions are in the closed review cycle. */
    public const REOPENED = 'reopened';

    public const UPDATED_AT = null;

    protected $connection = 'omi_seo_ai';

    protected $table = 'seo_article_release_events';

    protected $guarded = [];

    protected $casts = ['article_id' => 'integer', 'release_id' => 'integer', 'detail' => 'array'];
}
