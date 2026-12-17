<?php

declare(strict_types=1);

namespace Omnichannel\Addons\WordPress\Services;

use RuntimeException;

/**
 * Outbound write to a WordPress post excluded in WP Bridge Settings. Permanent (not retryable):
 * no override flag exists — removing the exclusion in WP Bridge Settings is the only way back.
 */
final class WordPressSyncExcludedException extends RuntimeException
{
    public const ERROR_CODE = 'wordpress_sync_excluded';

    public const MESSAGE = 'Bài WordPress này đang bị loại trừ đồng bộ trong WP Bridge Settings — SEO-OPS không ghi lên bài gốc. Bỏ loại trừ trong plugin để đồng bộ lại.';

    /**
     * @param  array<string, mixed>  $context
     */
    public function __construct(
        public readonly array $context = [],
    ) {
        parent::__construct(self::MESSAGE);
    }
}
