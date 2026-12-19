<?php

declare(strict_types=1);

namespace Omnichannel\Addons\ContentProjects\Services\ApiEvidence;

use App\Api\ExternalAgent\Contracts\ExternalAgentManagerActor;
use Illuminate\Support\Facades\Log;
use Omnichannel\Addons\ContentProjects\Services\MarketResearch\MarketResearchClusterResolver;
use Omnichannel\Addons\SearchIntelligence\ApiEvidence\ApiEvidenceException;
use Omnichannel\Addons\SearchIntelligence\ApiEvidence\ApiEvidenceRedactor;
use Omnichannel\Addons\SearchIntelligence\ApiEvidence\ApiEvidenceService;
use Omnichannel\Addons\SearchIntelligence\ApiEvidence\ApiEvidenceStore;
use Omnichannel\Addons\SearchIntelligence\ApiEvidence\ApiQuotaLedger;

/**
 * Native Manager API: /api/v1/external-agent/manager/workflows/api-evidence/{action}
 *
 * Shared API Capability and Evidence surface for every SEO-OPS consumer (Market Research is the first). Everything
 * is scoped to the account owner of the Desktop connection; credentials never leave the backend.
 * Every body carries api = api-evidence.api.v1. Errors: {error: {code, message, details?}}.
 */
final class ApiEvidenceWorkflow
{
    public const API = 'api-evidence.api.v1';

    /** action => write? */
    public const ACTIONS = [
        'capabilities' => false,
        'discovery-task' => false,
        'evidence' => false,
        'aggregate' => false,
        'quota' => false,
        'capability-propose' => true,
        'serp' => true,
        'engine' => true,
        'recover' => true,
    ];

    public function __construct(
        private readonly ApiEvidenceService $service,
        private readonly ApiEvidenceStore $store,
        private readonly ApiQuotaLedger $ledger,
        private readonly MarketResearchClusterResolver $clusters,
    ) {}

    /**
     * @param  array<string, mixed>  $input
     * @return array{status: int, body: array<string, mixed>}
     */
    public function handle(string $action, string $method, array $input, ExternalAgentManagerActor $actor): array
    {
        if (! array_key_exists($action, self::ACTIONS)) {
            return $this->error(404, 'unknown_action', 'Unknown api-evidence action.');
        }
        if (self::ACTIONS[$action] !== ($method !== 'GET')) {
            return $this->error(405, 'method_not_allowed', self::ACTIONS[$action] ? 'Use POST.' : 'Use GET.');
        }
        $ownerId = $this->ownerId($actor);
        if ($ownerId <= 0) {
            return $this->error(403, 'owner_unresolved', 'Không xác định được chủ sở hữu của kết nối.');
        }
        $ctx = ['consumer' => isset($input['consumer']) ? mb_substr((string) $input['consumer'], 0, 64) : 'desktop', 'consumer_ref' => isset($input['consumer_ref']) ? mb_substr((string) $input['consumer_ref'], 0, 64) : null, 'actor_user_id' => $actor->userId];

        try {
            $body = match ($action) {
                'capabilities' => $this->service->overview($ownerId),
                'discovery-task' => $this->service->discoveryTask($ownerId, (string) ($input['connection_ref'] ?? '')),
                'capability-propose' => $this->service->propose($ownerId, (string) ($input['connection_ref'] ?? ''), array_values(array_filter((array) ($input['proposals'] ?? []), 'is_array')), mb_substr((string) ($input['agent'] ?? 'agent'), 0, 80), isset($input['summary']) ? (string) $input['summary'] : null),
                'evidence' => isset($input['ref']) && (string) $input['ref'] !== ''
                    ? ['evidence' => $this->store->get($ownerId, (string) $input['ref']) ?? throw new ApiEvidenceException('evidence_not_found', 'Không có bằng chứng này.', 404)]
                    : ['evidence' => $this->store->list($ownerId, [
                        'capability' => $input['capability'] ?? null,
                        'provider' => $input['provider'] ?? null,
                        'query' => $input['query'] ?? null,
                        'refs' => $this->refs($input['refs'] ?? null),
                        'fresh_only' => in_array($input['fresh_only'] ?? null, [true, 1, '1', 'true'], true),
                        'limit' => (int) ($input['limit'] ?? 50),
                        'with_payload' => in_array($input['with_payload'] ?? null, [true, 1, '1', 'true'], true),
                    ])],
                'aggregate' => $this->store->aggregate($ownerId, $this->refs($input['refs'] ?? null) ?: null, (int) ($input['limit'] ?? 100)),
                'quota' => $this->ledger->summary($ownerId, isset($input['provider']) ? (string) $input['provider'] : null, (int) ($input['days'] ?? 30)),
                'serp' => $this->service->serpSearch($ownerId, $input, $ctx + ['created_via' => 'api-evidence.serp']),
                'engine' => $this->service->engineSearch($ownerId, $input, $ctx + ['created_via' => 'api-evidence.engine']),
                'recover' => $this->service->recoverSerp($ownerId, array_values((array) ($input['records'] ?? [])), [
                    'connection_ref' => isset($input['connection_ref']) ? (string) $input['connection_ref'] : null,
                    'created_via' => 'api-evidence.recover',
                    'actor_user_id' => $actor->userId,
                    'source_label' => isset($input['source_label']) ? (string) $input['source_label'] : 'desktop',
                    'dry_run' => in_array($input['dry_run'] ?? null, [true, 1, '1', 'true'], true),
                ]),
            };
        } catch (ApiEvidenceException $e) {
            return ['status' => $e->httpStatus(), 'body' => ['api' => self::API, 'error' => array_filter(['code' => $e->errorCode(), 'message' => $e->getMessage(), 'details' => $e->details() ?: null])]];
        } catch (\Throwable $e) {
            Log::error('api_evidence.workflow.failed', ['action' => $action, 'error' => ApiEvidenceRedactor::redact($e->getMessage())]);

            return $this->error(500, 'api_evidence_failed', 'API Evidence lỗi cục bộ.');
        }

        return ['status' => 200, 'body' => ['api' => self::API] + $body];
    }

    /** @return list<string> */
    private function refs(mixed $raw): array
    {
        $list = is_string($raw) ? explode(',', $raw) : (is_array($raw) ? $raw : []);

        return array_values(array_filter(array_map(static fn ($r): string => trim((string) $r), $list), static fn (string $r): bool => preg_match('/^[A-Z]{2,5}-[0-9a-f]{8}$/', $r) === 1));
    }

    private function ownerId(ExternalAgentManagerActor $actor): int
    {
        if ($actor->accountOwnerId !== null && $actor->accountOwnerId > 0) {
            return $actor->accountOwnerId;
        }
        foreach ($actor->siteIds as $sid) {
            $site = $this->clusters->site((int) $sid);
            if ($site !== null && $site['owner_id'] > 0) {
                return $site['owner_id'];
            }
        }

        return 0;
    }

    /** @return array{status: int, body: array<string, mixed>} */
    private function error(int $status, string $code, string $message): array
    {
        return ['status' => $status, 'body' => ['api' => self::API, 'error' => ['code' => $code, 'message' => $message]]];
    }
}
