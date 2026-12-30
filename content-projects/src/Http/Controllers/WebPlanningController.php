<?php

declare(strict_types=1);

namespace Omnichannel\Addons\ContentProjects\Http\Controllers;

use App\Api\ExternalAgent\Contracts\ExternalAgentManagerActor;
use App\Api\ExternalAgent\Contracts\ExternalAgentManagerWorkflowProvider;
use App\Api\ExternalAgent\DesktopManagerAccess;
use App\Http\Controllers\Controller;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Omnichannel\Addons\Seo\Support\SeoAccessControl;
use Symfony\Component\HttpFoundation\Response;

/**
 * Planning on the Web: the browser calls the same workflow provider as Native Desktop, with the panel session
 * (login + CSRF) instead of a Desktop key. There is no second planning engine here.
 *
 * Only the actions below are open. Everything that belongs to an Agent run, costs money, writes articles or hands the
 * month over without a preview stays closed for the browser and is done in Native.
 */
final class WebPlanningController extends Controller
{
    /** @var array<string, list<string>> */
    public const ACTIONS = [
        'planning' => [
            'bootstrap', 'overview', 'settings', 'settings-save', 'schedule', 'prepare-readiness',
            'session-start', 'session-board', 'session-advance', 'session-retry', 'session-adjust', 'session-reanalyze',
            'session-approve-plan', 'session-cancel', 'session-work-plan', 'session-work-plan-decide',
            'session-handoff-preview', 'session-handoff', 'session-export',
            'plan-show', 'plan-approve-bulk', 'plan-save-proposal', 'history-sessions', 'history-compare',
        ],
        'content-plans' => ['edit', 'exclude', 'include'],
        'link-pool' => ['targets', 'needs', 'set-links'],
        'foundation' => ['status', 'overview', 'strategy', 'metrics', 'strategy-activate', 'orientation-confirm', 'orientation-dismiss-additions'],
        'industry' => ['overview', 'site-summaries', 'summary', 'direction-context', 'direction-history', 'direction-draft-save', 'direction-confirm', 'direction-keep'],
        'market-research' => [
            'status', 'overview', 'queue', 'session', 'history', 'snapshot', 'finding-history', 'notices',
            'review-decision', 'approve', 'request-changes', 'reopen', 'notice-dismiss',
        ],
    ];

    /** Manager or above of the account, and not looking at the panel as a lower role. */
    public static function allows(?User $user): bool
    {
        if (! $user instanceof User || ! SeoAccessControl::canAccessManagerFeatures()) {
            return false;
        }

        return app(DesktopManagerAccess::class)->evaluate($user, $user->accountOwnerId())['allowed'];
    }

    public function __invoke(Request $request, string $workflow, string $action): Response
    {
        /** @var User|null $user */
        $user = $request->user();
        if (! self::allows($user)) {
            return $this->error(403, 'manager_required', 'Lập kế hoạch dành cho Manager.');
        }
        if (! in_array($action, self::ACTIONS[$workflow] ?? [], true)) {
            return $this->error(404, 'unknown_action', 'Thao tác này không có trên Web.');
        }
        if (! app()->bound(ExternalAgentManagerWorkflowProvider::class)) {
            return $this->error(404, 'workflow_unavailable', 'Planning chưa được cài đặt.');
        }
        $method = strtoupper($request->getMethod());
        if ($method !== 'GET' && ! SeoAccessControl::canMutateInSeoPanel()) {
            return $this->error(403, 'read_only', 'Tài khoản đang ở chế độ chỉ xem.');
        }
        $input = $method === 'GET' ? $request->query() : $request->json()->all();
        $actor = new ExternalAgentManagerActor((int) $user->id, 0, SeoAccessControl::accessibleSiteIds(), SeoAccessControl::effectiveRole(), $user->accountOwnerId());

        try {
            $result = app(ExternalAgentManagerWorkflowProvider::class)->handle($workflow, $action, $method, is_array($input) ? $input : [], $actor);
        } catch (\Throwable $e) {
            Log::error('planning.web.failed', ['workflow' => $workflow, 'action' => $action, 'error' => $e->getMessage()]);
            $result = ['status' => 500, 'body' => []];
        }
        $status = (int) ($result['status'] ?? 200);
        $message = (string) ($result['body']['error']['message'] ?? '');
        if ($status < 500 && str_contains($message, 'SQLSTATE')) {
            Log::error('planning.web.failed', ['workflow' => $workflow, 'action' => $action, 'error' => $message]);
            $status = 500;
        }
        if ($status >= 500) {
            // The cause is in the server log; the browser never gets a raw database or system message.
            return $this->error($status, 'planning_failed', 'Máy chủ gặp lỗi khi xử lý. Tải lại trang để xem trạng thái thật trước khi làm lại.');
        }

        if ($workflow === 'planning' && $action === 'session-export' && $status === 200) {
            return $this->zip((array) $result['body']);
        }

        return response()->json($result['body'] ?: (object) [], $status)->header('Cache-Control', 'no-store');
    }

    /** The review export as one ZIP download. @param array<string, mixed> $export */
    private function zip(array $export): Response
    {
        $path = (string) tempnam(sys_get_temp_dir(), 'plan');
        $zip = new \ZipArchive;
        $zip->open($path, \ZipArchive::OVERWRITE);
        foreach ((array) ($export['files'] ?? []) as $file) {
            $zip->addFromString((string) preg_replace('/[^A-Za-z0-9._-]/', '_', (string) $file['name']), (string) ($file['content'] ?? ''));
        }
        $zip->close();

        return response()->download($path, (string) preg_replace('/[^A-Za-z0-9._-]/', '_', (string) ($export['filename'] ?? 'ke-hoach.zip')))->deleteFileAfterSend();
    }

    private function error(int $status, string $code, string $message): JsonResponse
    {
        return response()->json(['error' => ['code' => $code, 'message' => $message]], $status)->header('Cache-Control', 'no-store');
    }
}
