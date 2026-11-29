<?php

declare(strict_types=1);

namespace Omnichannel\Addons\Content\Models;

use Illuminate\Database\Eloquent\Model;

final class SeoArticleLanguageIssue extends Model
{
    protected $connection = 'omi_seo_ai';

    protected $table = 'seo_article_language_issues';

    protected $guarded = [];

    protected $casts = [
        'article_id' => 'integer',
        'site_id' => 'integer',
        'routing_owner_id' => 'integer',
        'detected_scripts' => 'array',
        'foreign_tokens' => 'array',
        'generation_run_id' => 'integer',
        'prompt_result_id' => 'integer',
        'repair_batch_id' => 'integer',
        'attempt_count' => 'integer',
        'lock_version' => 'integer',
        'last_detected_at' => 'datetime',
        'resolved_at' => 'datetime',
    ];
}
