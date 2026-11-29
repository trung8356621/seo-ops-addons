<?php

declare(strict_types=1);

namespace Omnichannel\Addons\Content\Models;

use Illuminate\Database\Eloquent\Model;

final class SeoArticleLanguageRepairBatch extends Model
{
    protected $connection = 'omi_seo_ai';

    protected $table = 'seo_article_language_repair_batches';

    protected $guarded = [];

    protected $casts = [
        'routing_owner_id' => 'integer',
        'issue_count' => 'integer',
        'forced' => 'boolean',
        'prompt_result_id' => 'integer',
        'lock_version' => 'integer',
        'started_at' => 'datetime',
        'finished_at' => 'datetime',
    ];
}
