<?php

declare(strict_types=1);

namespace Omnichannel\Addons\SearchIntelligence\Support\Topic;

use Omnichannel\Addons\SearchFoundation\Contracts\TopicTagProtection;

/**
 * QĐ-6 consumer gate: which website Topics carry Canonical Tags and so must survive delete / dissolve / merge /
 * recluster. Returns [] when no addon binds {@see TopicTagProtection} (behaviour then is exactly as before).
 */
final class TopicTagProtectionGate
{
    /**
     * @param  list<int>  $topicIds
     * @return array<int, true>
     */
    public static function protectedIds(int $siteId, array $topicIds): array
    {
        $topicIds = array_values(array_unique(array_filter(array_map('intval', $topicIds), static fn (int $v): bool => $v > 0)));
        if ($siteId <= 0 || $topicIds === [] || ! interface_exists(TopicTagProtection::class) || ! app()->bound(TopicTagProtection::class)) {
            return [];
        }

        return array_fill_keys(array_map('intval', app(TopicTagProtection::class)->protectedTopicIds($siteId, $topicIds)), true);
    }
}
