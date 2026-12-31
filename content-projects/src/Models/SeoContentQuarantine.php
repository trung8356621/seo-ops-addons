<?php

declare(strict_types=1);

namespace Omnichannel\Addons\ContentProjects\Models;

use Illuminate\Database\Eloquent\Model;

/** Persistent Content Planning exclusion: canonical identity = website + object (independent of Project / Plan). */
class SeoContentQuarantine extends Model
{
    public const TYPE_ARTICLE = 'article';

    public const TYPE_KEYWORD = 'keyword';

    public const SOURCE_SEO_AUDIT = 'seo_audit';

    public const SOURCE_CONTENT_PLAN = 'content_plan';

    public const SOURCE_MIGRATION = 'migration';

    /** V0.4: website-scoped exclusion approved in a Native Manager Plan V2 group (keyword.exclude / article.quarantine). */
    public const SOURCE_NATIVE_PLAN = 'native_plan';

    /** V0.6: keyword isolated by the Manager-approved Keyword Foundation (Initialization / Foundation Review). */
    public const SOURCE_FOUNDATION = 'foundation';

    /** The Manager forbids the keyword on this website: out of every plan until somebody reopens it. */
    public const SOURCE_MANAGER_BLOCK = 'manager_block';

    protected $connection = 'omi_seo_ai';

    protected $table = 'seo_content_quarantines';

    protected $guarded = [];

    protected $casts = [
        'site_id' => 'integer',
        'object_id' => 'integer',
        'content_plan_id' => 'integer',
        'created_by' => 'integer',
    ];
}
