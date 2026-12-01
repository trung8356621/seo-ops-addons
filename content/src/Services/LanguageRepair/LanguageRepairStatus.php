<?php

declare(strict_types=1);

namespace Omnichannel\Addons\Content\Services\LanguageRepair;

/**
 * BLR lifecycle values stored in the existing `status` columns (no schema change).
 *
 * Issue:  pending → claimed → repair_ready → repaired
 *                     │           │
 *                     │           └→ stale (block changed before apply) | failed (verify failed)
 *                     ├→ stale (block changed before dispatch)
 *                     └→ pending (deferred / retryable AI or validation failure) | rejected (attempts exhausted)
 * BLR-A also uses: stale (no longer detected by a newer scan).
 *
 * Batch:  claimed → dispatched → outputs_ready → completed | partially_completed | failed
 *         claimed → skipped (nothing left after revalidation) | failed (model failure)
 */
final class LanguageRepairStatus
{
    public const ISSUE_PENDING = 'pending';

    public const ISSUE_CLAIMED = 'claimed';

    public const ISSUE_REPAIR_READY = 'repair_ready';

    public const ISSUE_REPAIRED = 'repaired';

    public const ISSUE_REJECTED = 'rejected';

    public const ISSUE_STALE = 'stale';

    public const ISSUE_FAILED = 'failed';

    public const BATCH_CLAIMED = 'claimed';

    public const BATCH_DISPATCHED = 'dispatched';

    public const BATCH_OUTPUTS_READY = 'outputs_ready';

    public const BATCH_COMPLETED = 'completed';

    public const BATCH_PARTIAL = 'partially_completed';

    public const BATCH_SKIPPED = 'skipped';

    public const BATCH_FAILED = 'failed';
}
