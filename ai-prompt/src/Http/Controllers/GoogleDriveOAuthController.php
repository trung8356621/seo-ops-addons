<?php

declare(strict_types=1);

namespace Omnichannel\Addons\AiPrompt\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Models\User;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Omnichannel\Addons\AiPrompt\Filament\Resources\AiConnectionResource;
use Omnichannel\Addons\AiPrompt\Services\GoogleDrive\GoogleDriveConnectionService;
use Omnichannel\Addons\AiPrompt\Services\GoogleDrive\GoogleDriveOAuthService;
use Omnichannel\Addons\Seo\Support\SeoAccessControl;
use Omnichannel\Addons\Seo\Support\SeoConnectionContext;

/**
 * Google Drive OAuth redirect + callback. Owner-scoped, state-checked, independent from GSC.
 */
final class GoogleDriveOAuthController extends Controller
{
    public function redirect(
        Request $request,
        string $connection_hash,
        int $record,
        GoogleDriveOAuthService $oauth,
        GoogleDriveConnectionService $connections,
    ): RedirectResponse {
        if (! SeoConnectionContext::isValidHashFormat($connection_hash)) {
            abort(404);
        }

        $user = $request->user();
        if (! $user instanceof User) {
            abort(403);
        }
        $this->authorizeManage();

        $ownerId = $connections->ownerIdForUser($user);
        $connection = $connections->resolveByIdForOwner($ownerId, $record);
        if ($connection === null) {
            abort(404);
        }

        if (! $oauth->hasOAuthApp($connection)) {
            return $this->back($connection_hash, $record, __('seo-content-ai::google_drive.oauth_app_not_configured'), false);
        }

        $forceConsent = $request->boolean('reconnect') || ! $connections->hasTokens($connection);
        $pending = $oauth->beginAuthorization($record, (int) $user->id, $ownerId, $connection_hash, $forceConsent);

        return redirect()->away($oauth->buildAuthorizationUrl($connection, $pending['state'], $forceConsent));
    }

    public function callback(
        Request $request,
        GoogleDriveOAuthService $oauth,
        GoogleDriveConnectionService $connections,
    ): RedirectResponse {
        $user = $request->user();
        if (! $user instanceof User) {
            return redirect('/seo');
        }

        $context = $oauth->consumePendingContext((string) $request->query('state', ''));
        if ($context === null) {
            return $this->toList(__('seo-content-ai::google_drive.oauth_invalid_state'));
        }

        $hash = (string) ($context['connection_hash'] ?? '');
        $connectionId = (int) ($context['connection_id'] ?? 0);
        if (SeoConnectionContext::isValidHashFormat($hash)) {
            SeoConnectionContext::rememberHash($hash);
        }

        if ($request->filled('error')) {
            return $this->back($hash, $connectionId, __('seo-content-ai::google_drive.oauth_denied'), false);
        }

        $code = (string) $request->query('code', '');
        if ($code === '' || $connectionId <= 0) {
            return $this->back($hash, $connectionId, __('seo-content-ai::google_drive.oauth_invalid_request'), false);
        }

        $ownerId = $connections->ownerIdForUser($user);
        if ((int) ($context['user_id'] ?? 0) !== (int) $user->id || (int) ($context['account_owner_id'] ?? 0) !== $ownerId) {
            return $this->back($hash, $connectionId, __('seo-content-ai::google_drive.oauth_context_mismatch'), false);
        }

        if (! $this->canManage()) {
            return $this->back($hash, $connectionId, __('seo-content-ai::filament.keyword.workspace_save_denied'), false);
        }

        $connection = $connections->resolveByIdForOwner($ownerId, $connectionId);
        if ($connection === null || ! $oauth->hasOAuthApp($connection)) {
            return $this->back($hash, $connectionId, __('seo-content-ai::google_drive.oauth_app_not_configured'), false);
        }

        try {
            $tokens = $oauth->exchangeAuthorizationCode($connection, $code);
            $email = $oauth->fetchAccountEmail((string) $tokens['access_token']);
            $connection = $connections->completeAuthorization($connection, $tokens, $email);

            if ($connection->status === 'reauthorization_required') {
                return $this->back($hash, $connectionId, __('seo-content-ai::google_drive.oauth_scope_missing'), false);
            }

            $test = $connections->testConnection($connection);
            if (! $test['ok'] && $test['message'] !== 'root_folder_unavailable') {
                return $this->back($hash, $connectionId, __('seo-content-ai::google_drive.test_failed').': '.$test['message'], false);
            }

            return $this->back($hash, $connectionId, __('seo-content-ai::google_drive.oauth_success'), true);
        } catch (\Throwable $e) {
            Log::warning('Google Drive OAuth callback failed', [
                'user_id' => $user->id,
                'connection_id' => $connectionId,
                'error' => class_basename($e),
            ]);

            return $this->back($hash, $connectionId, __('seo-content-ai::google_drive.oauth_failed'), false);
        }
    }

    private function canManage(): bool
    {
        return SeoAccessControl::canAccessManagerFeatures() && SeoAccessControl::canMutateInSeoPanel();
    }

    private function authorizeManage(): void
    {
        if (! $this->canManage()) {
            abort(403, __('seo-content-ai::filament.keyword.workspace_save_denied'));
        }
    }

    private function back(string $hash, int $connectionId, string $message, bool $success): RedirectResponse
    {
        session()->flash($success ? GoogleDriveOAuthService::FLASH_SUCCESS : GoogleDriveOAuthService::FLASH_ERROR, $message);

        if ($connectionId > 0) {
            return redirect()->to(AiConnectionResource::googleDriveEditUrl(
                $connectionId,
                SeoConnectionContext::isValidHashFormat($hash) ? $hash : null,
            ));
        }

        return redirect()->to(SeoConnectionContext::panelPath('settings/api'));
    }

    private function toList(string $message): RedirectResponse
    {
        session()->flash(GoogleDriveOAuthService::FLASH_ERROR, $message);

        return redirect()->to(SeoConnectionContext::panelPath('settings/api'));
    }
}
