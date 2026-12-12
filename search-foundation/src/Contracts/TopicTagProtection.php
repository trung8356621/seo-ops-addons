<?php

declare(strict_types=1);

namespace Omnichannel\Addons\SearchFoundation\Contracts;

/**
 * KF Architecture Revision QĐ-6 — Topic lifecycle after Generate Tags (bound by the addon that owns Canonical Tags).
 *
 * A website Topic that carries Canonical Tags may not be deleted, dissolved, merged away or dropped by a recluster;
 * adding Topics is always allowed and display renames are not affected. When nothing is bound, nothing is protected.
 */
interface TopicTagProtection
{
    /**
     * @param  list<int>  $topicIds
     * @return list<int> the subset of $topicIds that carry Canonical Tags on this website
     */
    public function protectedTopicIds(int $siteId, array $topicIds): array;
}
