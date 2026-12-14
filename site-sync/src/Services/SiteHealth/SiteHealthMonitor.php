<?php

declare(strict_types=1);

namespace Omnichannel\Addons\SiteSync\Services\SiteHealth;

use App\Models\Site;
use Illuminate\Support\Facades\Schema;
use Omnichannel\Addons\SiteSync\Models\SiteHealthIncident;
use Omnichannel\Addons\SiteSync\Models\SiteHealthState;
use Omnichannel\Addons\SiteSync\Services\Inbound\WordPressSiteSyncClient;

final class SiteHealthMonitor
{
    public function __construct(
        private readonly SiteHealthCheckService $checks,
        private readonly SiteHealthStateService $states,
        private readonly ?WordPressSiteSyncClient $wordpress = null,
    ) {}

    public function check(Site $site): SiteHealthState
    {
        $result = $this->runIncidentAwareProbe($site);

        return $this->states->record($site, $result);
    }

    private function runIncidentAwareProbe(Site $site): SiteHealthResult
    {
        $state = Schema::connection('omi_seo_ai')->hasTable('seo_site_health_states')
            ? SiteHealthState::query()->where('site_id', (int) $site->id)->first()
            : null;

        if (! $state instanceof SiteHealthState || $state->active_incident_id === null) {
            return $this->checks->check($site);
        }

        $incident = SiteHealthIncident::query()->find($state->active_incident_id);
        $source = (string) ($state->source ?? $incident?->source ?? 'hosting_probe');
        if ($source !== 'publishing_queue') {
            return $this->checks->check($site);
        }

        $category = (string) ($state->incident_category ?? $incident?->incident_category ?? '');
        $fingerprint = $state->fingerprint ?? $incident?->fingerprint;
        $wp = $this->wordpress ?? app(WordPressSiteSyncClient::class);

        if ($category === 'request_body_lost') {
            $probe = $wp->probeRequestBodyLimit($site);
            if ($probe['ok']) {
                return SiteHealthResult::ok(
                    ['body_size_probe' => ['status' => 'ok', 'detail' => $probe['message']]],
                    source: 'publishing_queue',
                    fingerprint: $fingerprint,
                    incidentCategory: $category,
                );
            }

            return SiteHealthResult::failed(
                status: 'degraded',
                severity: 'warning',
                code: 'WP_REQUEST_BODY_LOST',
                reason: 'Máy chủ website vẫn cắt bớt dữ liệu request lớn (> 16 KB).',
                stages: ['body_size_probe' => ['status' => 'failed', 'detail' => $probe['message']]],
                technical: $probe['message'],
                source: 'publishing_queue',
                fingerprint: $fingerprint,
                incidentCategory: $category,
                confirmThreshold: 2,
            );
        }

        if ($category === 'wp_auth') {
            $probe = $wp->healthProbe($site, '/omi-seo-ai/v1/capabilities');
            if ($probe['ok']) {
                return SiteHealthResult::ok(
                    ['wordpress_bridge' => ['status' => 'ok', 'detail' => 'HTTP '.$probe['status']]],
                    source: 'publishing_queue',
                    fingerprint: $fingerprint,
                    incidentCategory: $category,
                );
            }

            return SiteHealthResult::failed(
                status: 'action_required',
                severity: 'critical',
                code: $probe['status'] === 404 ? 'WP_BRIDGE_ROUTE_MISSING' : 'WP_BRIDGE_AUTH_ERROR',
                reason: 'WordPress Bridge vẫn trả lỗi xác thực/endpoint ('.$probe['message'].').',
                stages: ['wordpress_bridge' => ['status' => 'failed', 'detail' => $probe['message']]],
                technical: $probe['message'],
                source: 'publishing_queue',
                fingerprint: $fingerprint,
                incidentCategory: $category,
                confirmThreshold: 2,
            );
        }

        if (in_array($category, ['http_5xx', 'http_429', 'hosting_overload'], true)) {
            $connectivity = $this->checks->check($site);
            if (! $connectivity->healthy) {
                return $connectivity;
            }

            $probe = $wp->healthProbe($site, '/omi-seo-ai/v1/heartbeat');
            if ($probe['ok']) {
                return SiteHealthResult::ok(
                    $connectivity->stages + ['wordpress_bridge' => ['status' => 'ok', 'detail' => 'HTTP '.$probe['status']]],
                    source: 'publishing_queue',
                    fingerprint: $fingerprint,
                    incidentCategory: $category,
                );
            }

            return SiteHealthResult::failed(
                status: 'degraded',
                severity: $probe['status'] >= 502 ? 'critical' : 'warning',
                code: (string) ($incident?->error_code ?: 'HTTP_5XX'),
                reason: 'WordPress Bridge vẫn trả lỗi ('.$probe['message'].').',
                stages: $connectivity->stages + ['wordpress_bridge' => ['status' => 'failed', 'detail' => $probe['message']]],
                technical: $probe['message'],
                source: 'publishing_queue',
                fingerprint: $fingerprint,
                incidentCategory: $category,
                confirmThreshold: 3,
            );
        }

        return $this->checks->check($site);
    }
}
