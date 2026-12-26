<?php

declare(strict_types=1);

namespace Omnichannel\Addons\Content\Models;

use Illuminate\Database\Eloquent\Model;
use LogicException;

/** One milestone of an article. Written once, never changed. */
class SeoArticleRelease extends Model
{
    /** The text the AI handed over, after SEO-OPS put the article together. */
    public const AI_WRITE = 'ai_write';

    public const AI_AUDIT = 'ai_audit';

    public const AI_IMAGE = 'ai_image';

    /** A member of staff put an earlier AI result into the article. */
    public const AI_APPLY = 'ai_apply';

    public const STAFF_EDIT = 'staff_edit';

    public const SYSTEM_EDIT = 'system_edit';

    public const RESTORE = 'restore';

    /** The article was different from its last release and nobody recorded why. */
    public const UNTRACKED = 'untracked';

    public const UPDATED_AT = null;

    protected $connection = 'omi_seo_ai';

    protected $table = 'seo_article_releases';

    protected $guarded = [];

    protected $casts = [
        'article_id' => 'integer', 'number' => 'integer', 'site_id' => 'integer', 'project_id' => 'integer', 'task_id' => 'integer',
        'actor_id' => 'integer', 'document_version' => 'integer', 'snapshot' => 'array', 'provenance' => 'array', 'gaps' => 'array',
    ];

    protected static function booted(): void
    {
        $refuse = static function (): never {
            throw new LogicException('An article release cannot be changed or deleted.');
        };
        static::updating($refuse);
        static::deleting($refuse);
    }
}
