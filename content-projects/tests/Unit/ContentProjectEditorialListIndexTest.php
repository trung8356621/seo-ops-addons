<?php

declare(strict_types=1);

namespace Omnichannel\Addons\ContentProjects\Tests\Unit;

use Omnichannel\Addons\ContentProjects\Support\ContentProject\ContentProjectEditorialListIndex;
use PHPUnit\Framework\TestCase;
use ReflectionClass;

final class ContentProjectEditorialListIndexTest extends TestCase
{
    public function test_empty_project_ids_return_empty_map(): void
    {
        self::assertSame([], ContentProjectEditorialListIndex::countsByProject([], 0, false));
        self::assertSame([], ContentProjectEditorialListIndex::countsByProject([0, -1], 1, true));
    }

    public function test_index_uses_the_single_editorial_resolver(): void
    {
        $src = (string) file_get_contents(
            (string) (new ReflectionClass(ContentProjectEditorialListIndex::class))->getFileName(),
        );

        self::assertStringContainsString('ContentProjectEditorialEvidenceLoader::forTaskIds', $src);
        self::assertStringContainsString('ContentProjectEditorialStatus::EDITED', $src);
        self::assertStringContainsString('ContentProjectEditorialStatus::NEEDS_EDITING', $src);
        self::assertStringContainsString('isUngeneratedPlanStatus', $src);
        // No per-viewer read state, no CM stamp, no queue shortcut.
        self::assertStringNotContainsString('viewed_generation_completed_at', $src);
        self::assertStringNotContainsString('content_manager_reviewed_at', $src);
        self::assertStringNotContainsString('publishing_queued_at', $src);
    }
}
