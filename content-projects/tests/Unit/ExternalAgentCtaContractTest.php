<?php

declare(strict_types=1);

namespace Omnichannel\Addons\ContentProjects\Tests\Unit;

use InvalidArgumentException;
use Omnichannel\Addons\ContentProjects\Services\ExternalAgent\ExternalAgentSpecializedFeatureService as S;
use PHPUnit\Framework\TestCase;
use Tests\Support\ProjectRoot;

/**
 * External Agent CTA contract: statuses, backward-compatible order / fingerprint, Single Final Submit
 * wiring (verify before write, plan committed with the body, terminal step, AI History, 8 tools).
 */
final class ExternalAgentCtaContractTest extends TestCase
{
    private static function service(): S
    {
        return (new \ReflectionClass(S::class))->newInstanceWithoutConstructor();
    }

    /** @return array<string, mixed> */
    private static function descriptor(bool $withCta): array
    {
        $off = ['required' => false, 'decision' => S::DECISION_NOT_REQUESTED, 'hook_key' => '', 'prompt_id' => null, 'prompt_content_sha256' => null, 'reason' => null];
        $order = $withCta ? [...S::ORDER, S::CTA] : S::ORDER;
        $features = array_fill_keys(S::ORDER, $off);
        if ($withCta) {
            $features[S::CTA] = ['required' => true, 'decision' => S::DECISION_GENERATE, 'hook_key' => S::HOOKS[S::CTA], 'prompt_id' => 36, 'prompt_content_sha256' => 'tpl', 'reason' => null];
        }

        return ['source' => 'workflow_graph', 'workflow_id' => 1, 'flow_data_hash' => 'h', 'order' => $order, 'features' => $features, 'any_required' => $withCta];
    }

    public function test_flag_off_descriptor_rejects_cta_like_today(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('SPECIALIZED_UNKNOWN_FEATURE: specialized.cta');
        self::service()->validatePayload(['cta' => ['status' => 'not_applicable']], self::descriptor(false));
    }

    public function test_flag_off_plan_and_fingerprint_inputs_are_unchanged(): void
    {
        $plan = self::service()->validatePayload(null, self::descriptor(false));
        self::assertSame(S::ORDER, array_keys($plan));

        $fp = new \ReflectionMethod(S::class, 'fingerprint');
        $d = self::descriptor(false);
        $legacy = hash('sha256', (string) json_encode([$d['source'], $d['workflow_id'], $d['flow_data_hash'], ['requests_enabled' => true], array_map(static fn (array $f): array => [$f['required'], $f['decision'], $f['prompt_id'], $f['prompt_content_sha256']], $d['features'])]));
        self::assertSame($legacy, $fp->invoke(self::service(), $d, ['requests_enabled' => true]));
        self::assertNotSame($legacy, $fp->invoke(self::service(), self::descriptor(true), ['requests_enabled' => true]));
    }

    public function test_required_cta_must_be_submitted(): void
    {
        $this->expectExceptionMessage('SPECIALIZED_FEATURE_MISSING: specialized.cta');
        self::service()->validatePayload([], self::descriptor(true));
    }

    public function test_cta_statuses(): void
    {
        $s = self::service();
        $na = $s->validatePayload(['cta' => ['status' => 'not_applicable']], self::descriptor(true))[S::CTA];
        self::assertSame(['executed' => false, 'outcome' => 'not_applicable'], ['executed' => $na['executed'], 'outcome' => $na['outcome']]);

        $failed = $s->validatePayload(['cta' => ['status' => 'failed', 'error' => 'model timeout']], self::descriptor(true))[S::CTA];
        self::assertSame('failed', $failed['outcome']);
        self::assertTrue($failed['executed']);

        $ok = $s->validatePayload(['cta' => ['status' => 'completed', 'plan_sha256' => 'abc', 'output' => "```json\n{\"ctas\":[{\"placement_id\":\"cta_001\",\"section_id\":\"section_2\",\"text\":\"Xem thêm [website].\"}]}\n```"]], self::descriptor(true))[S::CTA];
        self::assertSame('pending_plan', $ok['outcome'], 'plan-dependent validation happens in verifyCtaPlan()');
        self::assertSame('abc', $ok['plan_sha256']);
        self::assertSame('cta_001', $ok['ctas_raw'][0]['placement_id']);
    }

    public function test_completed_requires_plan_sha_and_json(): void
    {
        try {
            self::service()->validatePayload(['cta' => ['status' => 'completed', 'output' => '{"ctas":[]}']], self::descriptor(true));
            self::fail('missing plan_sha256 accepted');
        } catch (InvalidArgumentException $e) {
            self::assertStringContainsString('requires plan_sha256', $e->getMessage());
        }
        $this->expectExceptionMessage('SPECIALIZED_OUTPUT_INVALID: specialized.cta.output');
        self::service()->validatePayload(['cta' => ['status' => 'completed', 'plan_sha256' => 'x', 'output' => 'Mua ngay!']], self::descriptor(true));
    }

    public function test_not_applicable_is_rejected_for_other_features(): void
    {
        $d = self::descriptor(true);
        $d['features'][S::FAQ] = ['required' => true, 'decision' => S::DECISION_GENERATE, 'hook_key' => S::HOOKS[S::FAQ], 'prompt_id' => 6, 'prompt_content_sha256' => 'x', 'reason' => null];
        $this->expectExceptionMessage("specialized.faq.status must be 'completed' or 'failed'.");
        self::service()->validatePayload(['faq' => ['status' => 'not_applicable'], 'cta' => ['status' => 'not_applicable']], $d);
    }

    public function test_unverified_cta_is_never_applied(): void
    {
        $apply = new \ReflectionMethod(S::class, 'applyCta');
        $this->expectExceptionMessage('was not verified against the CTA plan');
        $apply->invoke(self::service(), new \Omnichannel\Addons\Content\Models\SeoArticle, ['feature' => 'cta', 'decision' => 'generate', 'executed' => true, 'outcome' => 'pending_plan']);
    }

    public function test_single_final_submit_wiring(): void
    {
        $write = (string) file_get_contents(ProjectRoot::addonsPath().'/content-projects/src/Services/ExternalAgent/ExternalAgentResultWriteService.php');
        $svc = (string) file_get_contents(ProjectRoot::addonsPath().'/content-projects/src/Services/ExternalAgent/ExternalAgentSpecializedFeatureService.php');
        $mcp = (string) file_get_contents(ProjectRoot::addonsPath().'/../omnichannel-client/app/Api/ExternalAgent/ExternalAgentMcpController.php');

        // verify (409 / 422) happens before the Article is created / the body is written.
        self::assertLessThan(strpos($write, '// 5. Create new SeoArticle only after all validations pass'), strpos($write, '->verifyCtaPlan('));
        self::assertStringContainsString("'cta_plan' => \$ctaPlan,", $write, 'plan committed with the body (recovery)');
        self::assertStringContainsString("\$storedSteps['cta_plan']", $write);
        // terminal step order + task completed only after all specialized steps.
        self::assertStringContainsString('[...self::ORDER, self::CTA]', $svc);
        self::assertLessThan(strpos($write, '// 7c. Task completed ONLY after'), strpos($write, '$specializedOutcomes = $this->applySpecialized('));
        // AI History + CTA run link.
        self::assertStringContainsString("ExternalAgentSpecializedFeatureService::CTA => ['article_cta_generate', 'Generate CTA (AI)']", $write);
        self::assertStringContainsString('->linkRunHistory($article, $runId, (int) $history->id)', $write);
        // stale guard / not_applicable confirmation / no internal Model API.
        self::assertStringContainsString('CTA_PLAN_CHANGED', $svc);
        self::assertStringContainsString("['no_placement', 'already_applied']", $svc);
        self::assertStringNotContainsString('->generate(', substr($svc, (int) strpos($svc, 'private function compileCta('), 2500));
        // schema: still the same 8 Content Project tools, specialized.cta added. Read-only seo.* tools (seo.intent_route,
        // seo.site_list, seo.data_read, ...) are separate definitions behind the seo:analysis:read scope and not counted here.
        $contentProjectTools = substr($mcp, 0, (int) strpos($mcp, 'private function seoAnalysisToolDefinitions('));
        $named = substr_count($contentProjectTools, "'name' => '") - substr_count($contentProjectTools, "'name' => '$");
        self::assertSame(8, $named - substr_count($contentProjectTools, "'name' => 'seo."));
        foreach (['connection.ping', 'prompt.get', 'project.object_info', 'project.object_item', 'article.single', 'prompt.step_input', 'article.result_write', 'project.item_skip'] as $tool) {
            self::assertStringContainsString("'name' => '{$tool}'", $contentProjectTools);
        }
        self::assertStringContainsString("'enum' => ['completed', 'failed', 'not_applicable']", $mcp);
    }
}
