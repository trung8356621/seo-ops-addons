<?php

declare(strict_types=1);

namespace Omnichannel\Addons\ContentProjects\Tests\Unit;

use Omnichannel\Addons\ContentProjects\Support\WorkflowExecutionSnapshot;
use PHPUnit\Framework\TestCase;

final class SpecializedWorkflowRequestSnapshotTest extends TestCase
{
    public function test_only_explicit_workflow_nodes_become_feature_requests(): void
    {
        $snapshot = WorkflowExecutionSnapshot::tryFromArray([
            'workflow_id' => 9,
            'flow_data_hash' => str_repeat('a', 64),
            'nodes' => [
                ['node_id' => 'write', 'hook_key' => 'article.content.generate', 'type' => 'prompt'],
                ['node_id' => 'faq', 'hook_key' => 'article.faq.generate@0.1.0', 'type' => 'prompt'],
                ['node_id' => 'meta', 'hook_key' => 'article.meta_description_suggestion', 'type' => 'prompt'],
            ],
        ]);

        self::assertNotNull($snapshot);
        self::assertSame([
            'faq' => ['requested' => true, 'node_id' => 'faq', 'hook_key' => 'article.faq.generate'],
            'meta_description' => ['requested' => true, 'node_id' => 'meta', 'hook_key' => 'article.meta_description_suggestion'],
        ], $snapshot->specializedFeatureRequests());
        self::assertArrayNotHasKey('featured_snippet', $snapshot->specializedFeatureRequests());
    }

    public function test_legacy_snapshot_without_hook_keys_remains_readable(): void
    {
        $snapshot = WorkflowExecutionSnapshot::tryFromArray([
            'workflow_id' => 9,
            'flow_data_hash' => str_repeat('b', 64),
            'nodes' => [['node_id' => 'write', 'execution_role' => 'article.content.generate', 'prompt_id' => 5, 'type' => 'prompt']],
        ]);

        self::assertNotNull($snapshot);
        self::assertSame([], $snapshot->specializedFeatureRequests());
    }
}
