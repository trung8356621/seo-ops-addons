<?php

declare(strict_types=1);

namespace Omnichannel\Addons\WordPress\Tests\Unit;

use Omnichannel\Addons\WordPress\Support\ObservedWordPressPostStatus;
use Omnichannel\Addons\WordPress\Support\WordPressIntakePolicy;
use Omnichannel\Addons\WordPress\Support\WordPressPublishDeliveryEvidence;
use PHPUnit\Framework\TestCase;

/**
 * Phase 2 — WP Sync Integrity: Publish Integrity evidence + WP Intake policy (pure rules).
 */
final class WpSyncIntegrityPolicyTest extends TestCase
{
    private function observeNever(): callable
    {
        return function (): array {
            self::fail('Observe must not be called.');
        };
    }

    private function observeReturns(array $result, int &$calls): callable
    {
        return static function () use ($result, &$calls): array {
            $calls++;

            return $result;
        };
    }

    // --- Publish Integrity ---------------------------------------------------------------

    public function test_real_wp_response_publish_confirms_without_observe(): void
    {
        $e = WordPressPublishDeliveryEvidence::evaluate(['success' => true, 'status' => 'publish'], false, $this->observeNever());

        self::assertTrue($e['confirmed']);
        self::assertSame(WordPressPublishDeliveryEvidence::SOURCE_WP_RESPONSE, $e['source']);
    }

    public function test_real_wp_response_draft_is_not_published(): void
    {
        $e = WordPressPublishDeliveryEvidence::evaluate(['success' => true, 'status' => 'draft'], true, $this->observeNever());

        self::assertFalse($e['confirmed']);
        self::assertSame(WordPressPublishDeliveryEvidence::REASON_NOT_PUBLISHED, $e['reason']);
        self::assertSame('draft', $e['wp_status']);
    }

    public function test_wp_scheduled_and_private_are_not_publish(): void
    {
        foreach (['future', 'private', 'pending', 'trash'] as $status) {
            $e = WordPressPublishDeliveryEvidence::evaluate(['success' => true, 'status' => $status], true, $this->observeNever());
            self::assertFalse($e['confirmed'], $status);
        }
    }

    public function test_synthetic_skip_without_local_body_and_no_delivered_content_is_rejected_without_status_push(): void
    {
        $synthetic = ['success' => true, 'synthetic' => true, 'skipped' => true, 'skip_reason' => 'no_local_unsynced_body'];

        $e = WordPressPublishDeliveryEvidence::evaluate($synthetic, false, $this->observeNever());

        self::assertFalse($e['confirmed']);
        self::assertSame(WordPressPublishDeliveryEvidence::REASON_CONTENT_MISSING, $e['reason']);
        self::assertSame('no_local_unsynced_body', $e['skip_reason']);
    }

    public function test_synthetic_success_true_is_never_evidence_on_its_own(): void
    {
        $calls = 0;
        $synthetic = ['success' => true, 'synthetic' => true, 'skip_reason' => 'no_local_unsynced_body'];

        $e = WordPressPublishDeliveryEvidence::evaluate(
            $synthetic,
            true,
            $this->observeReturns(['ok' => true, 'observed_post_status' => 'draft'], $calls),
        );

        self::assertSame(1, $calls, 'A skip with delivered content still needs WordPress to report publish.');
        self::assertFalse($e['confirmed']);
        self::assertSame(WordPressPublishDeliveryEvidence::REASON_NOT_PUBLISHED, $e['reason']);
    }

    public function test_content_match_skip_confirms_only_when_wp_observed_publish(): void
    {
        $calls = 0;
        $e = WordPressPublishDeliveryEvidence::evaluate(
            ['synthetic' => true, 'skip_reason' => 'fingerprint_match'],
            false,
            $this->observeReturns(['ok' => true, 'observed_post_status' => 'publish'], $calls),
        );

        self::assertTrue($e['confirmed']);
        self::assertSame(WordPressPublishDeliveryEvidence::SOURCE_WP_OBSERVE, $e['source']);
    }

    public function test_observe_failure_never_confirms(): void
    {
        $calls = 0;
        $e = WordPressPublishDeliveryEvidence::evaluate(null, true, $this->observeReturns(['ok' => false], $calls));

        self::assertFalse($e['confirmed']);
        self::assertSame(WordPressPublishDeliveryEvidence::REASON_OBSERVE_FAILED, $e['reason']);
    }

    public function test_response_without_status_falls_back_to_observe(): void
    {
        $calls = 0;
        $e = WordPressPublishDeliveryEvidence::evaluate(
            ['success' => true],
            false,
            $this->observeReturns(['ok' => true, 'observed_post_status' => 'publish'], $calls),
        );

        self::assertSame(1, $calls);
        self::assertTrue($e['confirmed']);
    }

    // --- WP Intake ----------------------------------------------------------------------

    public function test_intake_only_publish_creates_or_updates(): void
    {
        foreach (['draft', 'pending', 'future', 'private', 'auto-draft', 'trash'] as $raw) {
            $status = WordPressIntakePolicy::wpStatus(['status' => $raw], false);
            self::assertFalse(WordPressIntakePolicy::mayCreateArticle($status), $raw);
            self::assertFalse(WordPressIntakePolicy::mayApplyContent($status), $raw);
        }

        $publish = WordPressIntakePolicy::wpStatus(['status' => 'publish'], false);
        self::assertTrue(WordPressIntakePolicy::mayCreateArticle($publish));
    }

    public function test_missing_wp_status_is_unknown_never_inferred(): void
    {
        self::assertSame(ObservedWordPressPostStatus::UNKNOWN, WordPressIntakePolicy::wpStatus([], false));
        self::assertSame(ObservedWordPressPostStatus::UNKNOWN, WordPressIntakePolicy::wpStatus(['status' => ''], false));
        self::assertFalse(WordPressIntakePolicy::mayCreateArticle(ObservedWordPressPostStatus::UNKNOWN));
    }

    public function test_taxonomy_terms_are_always_eligible(): void
    {
        self::assertTrue(WordPressIntakePolicy::mayCreateArticle(WordPressIntakePolicy::wpStatus([], true)));
    }

    public function test_observed_status_normalize_does_not_turn_unknown_into_missing(): void
    {
        self::assertSame(ObservedWordPressPostStatus::UNKNOWN, ObservedWordPressPostStatus::normalize(''));
        self::assertSame(ObservedWordPressPostStatus::UNKNOWN, ObservedWordPressPostStatus::normalize('weird'));
        self::assertSame(ObservedWordPressPostStatus::DRAFT, ObservedWordPressPostStatus::normalize('auto-draft'));
        self::assertSame(ObservedWordPressPostStatus::MISSING, ObservedWordPressPostStatus::normalize('missing'));
        self::assertTrue(ObservedWordPressPostStatus::isPublished('publish'));
        self::assertFalse(ObservedWordPressPostStatus::isPublished('future'));
    }
}
