<?php

declare(strict_types=1);

namespace Omnichannel\Addons\AgentRuntime\Http;

use Omnichannel\Addons\AgentRuntime\Catalog\AgentTestCatalogService;
use Omnichannel\Addons\AgentRuntime\Catalog\AgentTestArticleCatalogService;
use Omnichannel\Addons\Seo\Support\SeoAccessControl;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use InvalidArgumentException;
use Omnichannel\Addons\AgentRuntime\Domain\AgentProjectScope;
use Omnichannel\Addons\AgentRuntime\Projects\AgentSemanticSiteReadiness;
use Omnichannel\Addons\AgentRuntime\Projects\SiteDirectory;
use Omnichannel\Addons\AgentRuntime\Runtime\AgentTurnCoordinator;
use Omnichannel\Addons\AgentRuntime\Runtime\AgentTurnResult;
use Omnichannel\Addons\AgentRuntime\Persistence\AgentThreadRepository;
use Omnichannel\Addons\AgentRuntime\Persistence\AgentTurnPersistence;
use Omnichannel\Addons\AgentRuntime\Persistence\Models\AgentApp;
use Omnichannel\Addons\AgentRuntime\Persistence\Models\AgentRun;
use Omnichannel\Addons\AgentRuntime\Persistence\Models\AgentMessage;
use Omnichannel\Addons\AgentRuntime\Model\AssumedModelResolver;
use Omnichannel\Addons\AgentRuntime\Model\PreparedModelInput;
use Omnichannel\Addons\AgentRuntime\Decision\RoutingDecisionRejected;
use Omnichannel\Addons\AgentRuntime\Runtime\AgentTurnProgress;
use Omnichannel\Addons\AgentRuntime\Runtime\AgentConfirmedToolExecutor;
use Omnichannel\Addons\AgentRuntime\Runtime\AgentToolConfirmationProposal;
use Omnichannel\Addons\AgentRuntime\Response\AgentResponse;
use Omnichannel\Addons\AgentRuntime\Testing\AgentTestExecutionService;
use Omnichannel\Addons\AgentRuntime\Catalog\AgentCapabilityCatalog;
use Omnichannel\Addons\AgentRuntime\Retrieval\RetrievalBundle;
use Omnichannel\Addons\AgentRuntime\Retrieval\RetrievalSource;
use Omnichannel\Addons\ContentProjects\Services\ContentProject\ServiceApi\ServiceApiDraftIntakeService;
use Omnichannel\Addons\Seo\Services\GscContext\GscContextSource;
use Omnichannel\Addons\AgentRuntime\Welcome\AgentWelcomeQuestions;
use Omnichannel\Addons\AiPrompt\Support\AiRoutingPolicy;

final class AgentRuntimeController
{
    public function confirmRun(
        Request $request,
        string $runUlid,
        SiteDirectory $sites,
        AgentTurnPersistence $persistence,
        AgentThreadRepository $threads,
        AgentConfirmedToolExecutor $tools,
        AgentTurnCoordinator $coordinator,
        ?AssumedModelResolver $modelResolver = null,
    ): JsonResponse {
        $user = $request->user();
        if ($user === null || (int) $user->id <= 0) {
            return new JsonResponse(['message' => 'Unauthenticated.'], 401);
        }
        $userId = (int) $user->id;
        $run = $persistence->claimAwaitingConfirmation($runUlid, $userId);
        if (! $run instanceof AgentRun) {
            return new JsonResponse(['message' => 'Confirmation run not found or already finished.'], 409);
        }

        try {
            $summary = is_array($run->retrieval_summary) ? $run->retrieval_summary : [];
            $proposal = AgentToolConfirmationProposal::fromArray((array) ($summary['confirmation']['proposal'] ?? []));
            $scope = AgentProjectScope::fromArray($proposal->scope);
            if (! $scope->isSite() || ! $this->selectedSiteAllowed($sites, (int) $scope->siteId, $userId)) {
                $persistence->failRun($run, 'site_access_denied', 'Site is invalid or inaccessible.');

                return new JsonResponse(['message' => 'Site is invalid or inaccessible.'], 403);
            }
            if ($grouping = $this->semanticGroupingResponse($scope, $userId)) {
                $persistence->failRun($run, 'semantic_grouping_required', 'Semantic keyword grouping is required.');

                return $grouping;
            }

            $thread = $run->thread()->firstOrFail();
            $userMessage = $run->userMessage()->firstOrFail();
            $history = $this->historyBefore((int) $thread->id, (int) $userMessage->position);
            $bundle = $tools->execute($proposal, $userId);
            $factual = $coordinator->composeFactual($bundle, (string) $userMessage->content, $proposal->responseLanguage);
            if ($factual instanceof AgentResponse) {
                $assistant = $persistence->completeRun($run, $factual);
                $execution = [
                    'synthesis' => false,
                    'external_model' => null,
                    'external_model_calls' => 0,
                    'capabilities' => $proposal->capabilities,
                    'tools' => array_map(static fn ($source): string => $source->name, $bundle->sources),
                ];
                $persistence->storeModelDiagnostics($run, ['execution' => $execution]);
                $threads->touchLastMessage($thread);

                return new JsonResponse(['data' => [
                    ...$factual->toArray(),
                    'thread_ulid' => $thread->ulid,
                    'run_ulid' => $run->ulid,
                    'user_message_id' => $run->user_message_id,
                    'assistant_message_id' => $assistant->id,
                    'execution' => $this->clientExecution($execution, $factual->sources, false),
                ]]);
            }
            $confirmationState = (array) ($summary['confirmation']['runtime_state'] ?? []);
            if (($confirmationState['debug'] ?? false) === true) {
                $modelResolver ??= app()->bound(AssumedModelResolver::class) ? app(AssumedModelResolver::class) : null;
                if (! $modelResolver instanceof AssumedModelResolver) {
                    throw new \LogicException('Debug confirmation requires an assumed model resolver.');
                }
                $routingInput = $coordinator->buildRoutingInput($scope, (string) $userMessage->content, $history);
                $answerInput = $coordinator->buildAnswerInput(
                    $scope,
                    (string) $userMessage->content,
                    $history,
                    $bundle,
                    $proposal->responseTemplate,
                    $proposal->responseLanguage,
                );
                $persistence->pauseRun($run, 'answer', [
                    'routing_input' => ['stage' => $routingInput->stage, 'messages' => $routingInput->messages],
                    'bundle' => $bundle->toArray(),
                    'selected_response_template' => $proposal->responseTemplate,
                    'selected_response_language' => $proposal->responseLanguage,
                    'turn' => ['scope' => $scope->toArray(), 'message' => (string) $userMessage->content, 'history' => $history],
                ]);
                $input = $answerInput->exportText();
                $chatPrompt = $answerInput->exportForManualChat();

                return new JsonResponse(['data' => [
                    'status' => 'paused',
                    'run_ulid' => $run->ulid,
                    'thread_ulid' => $thread->ulid,
                    'user_message_id' => $run->user_message_id,
                    'model_call' => [
                        'key' => 'answer',
                        'full_prompt' => $input,
                        'chat_prompt' => $chatPrompt,
                        'prompt_size' => mb_strlen($input),
                        'assumed_model' => $modelResolver->resolveAnswerModel($userId)->toArray(),
                    ],
                ]]);
            }
            $tier = is_string($summary['tier'] ?? null) ? $summary['tier'] : null;
            $routingPolicy = $tier !== null ? match ($tier) {
                'free' => AiRoutingPolicy::FreeOnly,
                'pro' => AiRoutingPolicy::QuickFree,
                'master' => AiRoutingPolicy::Normal,
                default => null,
            } : null;
            $result = $coordinator->answerConfirmed(
                $userId,
                $scope,
                (string) $userMessage->content,
                $history,
                $bundle,
                $proposal->responseTemplate,
                $proposal->responseLanguage,
                $routingPolicy,
                $tier,
                (string) $run->ulid,
            );
            $meta = $result->answerModelCalled ? ['answer_model' => 'called'] : [];
            if ($result->failureCode !== null) {
                $meta['failure_code'] = $result->failureCode;
            }
            $assistant = $persistence->completeRun($run, $result->response, $meta);
            $threads->touchLastMessage($thread);
            $data = $result->response->toArray();
            $data['thread_ulid'] = $thread->ulid;
            $data['run_ulid'] = $run->ulid;
            $data['user_message_id'] = $run->user_message_id;
            $data['assistant_message_id'] = $assistant->id;
            $confirmedExecution = $this->rememberExecution($persistence, $run, $result->executionTrace, $result->response?->sources ?? [], $result->answerModelCalled);
            if ($confirmedExecution !== null) {
                $data['execution'] = $confirmedExecution;
            }

            return new JsonResponse(['data' => $data]);
        } catch (InvalidArgumentException $e) {
            $persistence->failRun($run, 'confirmed_tool_unavailable', $e->getMessage());

            return new JsonResponse(['message' => $e->getMessage()], 422);
        } catch (\Throwable $e) {
            $persistence->failRun($run, 'error', $e->getMessage());
            throw $e;
        }
    }

    public function rejectRun(
        Request $request,
        string $runUlid,
        SiteDirectory $sites,
        AgentTurnPersistence $persistence,
        AgentThreadRepository $threads,
        AgentConfirmedToolExecutor $tools,
        AgentTurnCoordinator $coordinator,
        GscContextSource $gsc,
    ): JsonResponse {
        $user = $request->user();
        if ($user === null || (int) $user->id <= 0) {
            return new JsonResponse(['message' => 'Unauthenticated.'], 401);
        }
        $userId = (int) $user->id;
        $run = $persistence->claimAwaitingConfirmation($runUlid, $userId);
        if (! $run instanceof AgentRun) {
            return new JsonResponse(['message' => 'Confirmation run not found or already finished.'], 409);
        }

        try {
            $summary = is_array($run->retrieval_summary) ? $run->retrieval_summary : [];
            $proposal = AgentToolConfirmationProposal::fromArray((array) ($summary['confirmation']['proposal'] ?? []));
            $scope = AgentProjectScope::fromArray($proposal->scope);
            if (! $scope->isSite() || ! $this->selectedSiteAllowed($sites, (int) $scope->siteId, $userId)) {
                $persistence->failRun($run, 'site_access_denied', 'Site is invalid or inaccessible.');

                return new JsonResponse(['message' => 'Site is invalid or inaccessible.'], 403);
            }
            $tools->validateProposal($proposal);
            $thread = $run->thread()->firstOrFail();

            if ($proposal->toolCapabilities !== ['gsc.performance']) {
                return $this->completeDeterministicRun(
                    $run,
                    $thread,
                    $persistence,
                    $threads,
                    'Đã từ chối yêu cầu.',
                );
            }

            $latestPeriod = $gsc->latestSyncedPeriod((int) $scope->siteId);
            if ($latestPeriod === null) {
                return $this->completeDeterministicRun(
                    $run,
                    $thread,
                    $persistence,
                    $threads,
                    'Không có dữ liệu GSC đã đồng bộ để sử dụng thay thế.',
                );
            }

            $requestedPeriod = is_string($proposal->parameters['period'] ?? null)
                ? $proposal->parameters['period']
                : null;
            $fallbackProposal = new AgentToolConfirmationProposal(
                $proposal->intent,
                $proposal->primaryCapability,
                $proposal->capabilities,
                [...$proposal->parameters, 'period' => $latestPeriod],
                $proposal->responseTemplate,
                $proposal->responseLanguage,
                $proposal->toolCapabilities,
                $proposal->scope,
            );
            $bundle = $tools->execute($fallbackProposal, $userId);
            $bundle = new RetrievalBundle(
                $bundle->scope,
                [...$bundle->sources, new RetrievalSource('gsc_fallback_policy', 'ok', 'backend_policy', [
                    'requested_period' => $requestedPeriod,
                    'fallback_period' => $latestPeriod,
                    'reason' => 'requested_gsc_tool_rejected',
                ])],
                $bundle->warnings,
            );
            $userMessage = $run->userMessage()->firstOrFail();
            $history = $this->historyBefore((int) $thread->id, (int) $userMessage->position);
            $tier = is_string($summary['tier'] ?? null) ? $summary['tier'] : null;
            $routingPolicy = $tier !== null ? match ($tier) {
                'free' => AiRoutingPolicy::FreeOnly,
                'pro' => AiRoutingPolicy::QuickFree,
                'master' => AiRoutingPolicy::Normal,
                default => null,
            } : null;
            $result = $coordinator->answerConfirmed(
                $userId,
                $scope,
                (string) $userMessage->content,
                $history,
                $bundle,
                $proposal->responseTemplate,
                $proposal->responseLanguage,
                $routingPolicy,
                $tier,
                (string) $run->ulid,
            );
            $notice = 'Bạn đã từ chối dữ liệu GSC theo kỳ yêu cầu. Agent sử dụng dữ liệu đã đồng bộ gần nhất: '
                .$this->formatPeriod($latestPeriod).'.';
            $modelResponse = $result->response;
            $response = new AgentResponse(
                trim($notice.' '.($modelResponse?->message ?? '')),
                [['type' => 'markdown', 'text' => $notice], ...($modelResponse?->blocks ?? [])],
                $modelResponse?->actions ?? [],
                $modelResponse?->sources ?? [],
            );
            $assistant = $persistence->completeRun($run, $response, ['answer_model' => 'called']);
            $threads->touchLastMessage($thread);

            $fallbackExecution = $this->rememberExecution(
                $persistence,
                $run,
                $result->executionTrace,
                $response->sources,
                true,
            );

            return new JsonResponse(['data' => [
                ...$response->toArray(),
                'thread_ulid' => $thread->ulid,
                'run_ulid' => $run->ulid,
                'user_message_id' => $run->user_message_id,
                'assistant_message_id' => $assistant->id,
                'execution' => $fallbackExecution,
            ]]);
        } catch (InvalidArgumentException $e) {
            $persistence->failRun($run, 'confirmed_tool_unavailable', $e->getMessage());

            return new JsonResponse(['message' => $e->getMessage()], 422);
        } catch (\Throwable $e) {
            $persistence->failRun($run, 'error', $e->getMessage());
            throw $e;
        }
    }

    public function runStatus(
        Request $request,
        string $runUlid,
        SiteDirectory $sites,
    ): JsonResponse {
        $user = $request->user();
        if ($user === null || (int) $user->id <= 0) {
            return new JsonResponse(['message' => 'Unauthenticated.'], 401);
        }
        $userId = (int) $user->id;

        $run = AgentRun::where('ulid', $runUlid)->first();
        if (! $run instanceof AgentRun) {
            $cached = \Illuminate\Support\Facades\Cache::get('agent_run_status:' . $runUlid);
            if (is_array($cached)) {
                if (isset($cached['user_id']) && (int) $cached['user_id'] === $userId) {
                    return new JsonResponse(['data' => $cached]);
                }
                if (isset($cached['user_id']) && (int) $cached['user_id'] !== $userId) {
                    return new JsonResponse(['message' => 'Forbidden.'], 403);
                }
            }

            return new JsonResponse(['message' => 'Run not found.'], 404);
        }

        if ($run->user_id !== null && (int) $run->user_id !== $userId) {
            return new JsonResponse(['message' => 'Forbidden.'], 403);
        }

        $thread = $run->thread;
        if ($thread instanceof \Omnichannel\Addons\AgentRuntime\Persistence\Models\AgentThread) {
            if ($thread->principal_type === 'user' && (string) $thread->principal_ref !== (string) $userId) {
                return new JsonResponse(['message' => 'Forbidden.'], 403);
            }
        }

        if ($run->scope_type === 'site') {
            $siteId = (int) str_replace('site:', '', (string) $run->scope_ref);
            if ($siteId > 0 && ! $this->selectedSiteAllowed($sites, $siteId, $userId)) {
                return new JsonResponse(['message' => 'Site is invalid or inaccessible.'], 403);
            }
        }

        $status = \Omnichannel\Addons\AgentRuntime\Runtime\AgentRunExecutionTracker::statusFor($run);

        return new JsonResponse(['data' => $status]);
    }

    public function testArticles(Request $request, SiteDirectory $sites, AgentTestArticleCatalogService $articles): JsonResponse
    {
        $user = $request->user();
        if ($user === null || (int) $user->id <= 0) {
            return new JsonResponse(['message' => 'Unauthenticated.'], 401);
        }
        $userId = (int) $user->id;
        $siteId = (int) $request->query('site_id', 0);
        if ($siteId <= 0 || ! $this->selectedSiteAllowed($sites, $siteId, $userId)) {
            return new JsonResponse(['message' => 'Site is invalid or inaccessible.'], 403);
        }
        $ownerId = (method_exists($user, 'accountOwnerId') ? $user->accountOwnerId() : null) ?? $userId;

        return new JsonResponse(['data' => ['articles' => $articles->search(
            (int) $ownerId,
            $siteId,
            (string) $request->query('q', ''),
        )]]);
    }

    public function testRun(
        Request $request,
        AgentTestExecutionService $tests,
        SiteDirectory $sites,
        AgentThreadRepository $threads,
        AgentTurnPersistence $persistence,
    ): JsonResponse {
        $user = $request->user();
        if ($user === null || (int) $user->id <= 0) {
            return new JsonResponse(['message' => 'Unauthenticated.'], 401);
        }
        $userId = (int) $user->id;
        $siteId = (int) $request->input('site_id', 0);
        if ($siteId <= 0 || ! $this->selectedSiteAllowed($sites, $siteId, $userId)) {
            return new JsonResponse(['message' => 'Site is invalid or inaccessible.'], 403);
        }
        if ($grouping = $this->semanticGroupingResponse(AgentProjectScope::site($siteId), $userId)) {
            return $grouping;
        }
        $app = AgentApp::findByKey((string) $request->input('app_key', 'seo-ops')) ?? AgentApp::findByKey('seo-ops');
        if ($app === null) {
            return new JsonResponse(['message' => 'Agent app not found.'], 422);
        }

        $ownerId = (method_exists($user, 'accountOwnerId') ? $user->accountOwnerId() : null) ?? $userId;
        try {
            $result = $tests->run((int) $ownerId, $siteId, $request->all());
        } catch (InvalidArgumentException $exception) {
            return new JsonResponse(['message' => $exception->getMessage()], 422);
        } catch (ModelNotFoundException) {
            return new JsonResponse(['message' => 'Test target not found.'], 404);
        }

        $thread = $threads->createThread($app, 'user', (string) $userId, $userId, (int) $ownerId, 'site', 'site:'.$siteId, 'Test · '.$result['target_label']);
        $input = (string) ($result['context_summary'] ?? 'Agent Test');
        $userMessage = $persistence->persistUserMessage($thread, $input);
        $run = $persistence->startRun($thread, $userMessage, $app->app_key, 'site', 'site:'.$siteId, $userId);
        $assistant = $persistence->completeRun($run, new AgentResponse(
            message: (string) (($result['output'] ?? '') !== '' ? $result['output'] : ($result['error'] ?? $result['status'])),
            blocks: [['type' => 'test_result', 'data' => $result]],
            actions: [],
            sources: [],
        ));
        $threads->touchLastMessage($thread);
        $result['thread_ulid'] = $thread->ulid;
        $result['assistant_message_id'] = $assistant->id;

        return new JsonResponse(['data' => $result]);
    }

    public function testCatalog(Request $request, AgentTestCatalogService $catalog): JsonResponse
    {
        abort_unless($request->user() !== null, 401);

        return new JsonResponse([
            'data' => [
                'targets' => $catalog->forOwner(SeoAccessControl::accountSiteOwnerId()),
            ],
        ]);
    }

    public function welcomeQuestions(Request $request, AgentWelcomeQuestions $welcome): JsonResponse
    {
        $user = $request->user();
        if ($user === null) {
            return new JsonResponse(['message' => 'Unauthenticated.'], 401);
        }

        return new JsonResponse(['data' => ['modules' => $welcome->forUser($user)]]);
    }

    public function saveWelcomeQuestions(Request $request, AgentWelcomeQuestions $welcome): JsonResponse
    {
        $user = $request->user();
        if ($user === null) {
            return new JsonResponse(['message' => 'Unauthenticated.'], 401);
        }
        $modules = $request->input('modules', []);

        return new JsonResponse([
            'data' => ['modules' => $welcome->save($user, is_array($modules) ? $modules : [])],
        ]);
    }

    public function projects(Request $request, SiteDirectory $sites): JsonResponse
    {
        $user = $request->user();
        $userId = $user ? (int) $user->id : null;
        if ($user instanceof \App\Models\User && \Omnichannel\Addons\Seo\Support\SeoAccessControl::roleForUser($user) === \Omnichannel\Addons\Seo\Support\SeoAccessControl::ROLE_CONTENT_MANAGER) {
            return new JsonResponse([
                'data' => [
                    'projects' => [[
                        'type' => 'assigned',
                        'key' => 'assigned',
                        'label' => 'Công việc của tôi',
                        'retrieval' => 'supported',
                    ]],
                    'addWebsite' => false,
                ],
            ]);
        }
        $items = [[
            'type' => 'global',
            'key' => 'global',
            'label' => 'All Sites',
            'retrieval' => 'unsupported',
        ]];
        $catalog = $sites->listActiveSites($userId);
        $processingIds = [];
        if (app()->bound(AgentSemanticSiteReadiness::class)) {
            $readiness = app(AgentSemanticSiteReadiness::class);
            if ($readiness->enforcementAvailable()) {
                $processingIds = array_fill_keys(
                    $readiness->filterProcessingSiteIds(array_map(
                        static fn (array $site): int => (int) $site['id'],
                        $catalog,
                    )),
                    true,
                );
            }
        }
        foreach ($catalog as $site) {
            if (isset($processingIds[(int) $site['id']])) {
                continue;
            }
            $items[] = [
                'type' => 'site',
                'key' => 'site:'.$site['id'],
                'siteId' => $site['id'],
                'siteRef' => 'site:'.$site['id'],
                'label' => $site['domain'],
                'retrieval' => 'supported',
            ];
        }

        return new JsonResponse([
            'data' => [
                'projects' => $items,
                'addWebsite' => false,
            ],
        ]);
    }

    public function turn(
        Request $request,
        AgentTurnCoordinator $coordinator,
        SiteDirectory $sites,
        AgentThreadRepository $threads,
        AgentTurnPersistence $persistence,
        ?AssumedModelResolver $modelResolver = null,
    ): JsonResponse {
        $user = $request->user();
        if ($user === null || (int) $user->id <= 0) {
            return new JsonResponse(['message' => 'Unauthenticated.'], 401);
        }
        $userId = (int) $user->id;

        $payload = $request->all();
        if (! is_array($payload)) {
            return new JsonResponse(['message' => 'Invalid payload.'], 422);
        }
        $scopeRaw = $payload['scope'] ?? ($payload['hostContext']['scope'] ?? null);
        if (! is_array($scopeRaw)) {
            return new JsonResponse(['message' => 'Scope is required.'], 422);
        }

        $message = trim((string) ($payload['message'] ?? ''));
        if ($message === '') {
            return new JsonResponse(['message' => 'Message is required.'], 422);
        }

        $tierRaw = $payload['tier'] ?? null;
        $routingPolicy = null;
        $tier = null;
        if ($tierRaw !== null) {
            $tier = strtolower(trim((string) $tierRaw));
            $routingPolicy = match ($tier) {
                'free' => AiRoutingPolicy::FreeOnly,
                'pro' => AiRoutingPolicy::QuickFree,
                'master' => AiRoutingPolicy::Normal,
                default => null,
            };
            if ($routingPolicy === null) {
                return new JsonResponse(['message' => 'Invalid tier.'], 422);
            }
        }

        $paidConsent = filter_var($payload['paid_consent'] ?? ($payload['paid_confirmed'] ?? false), FILTER_VALIDATE_BOOLEAN);
        if (in_array($tier, ['pro', 'master'], true)) {
            if (SeoAccessControl::isSeoPanelReadOnly()) {
                return new JsonResponse(['message' => 'Tài khoản ở chế độ chỉ đọc, không thể sử dụng mô hình tính phí.'], 403);
            }
            if (! $paidConsent) {
                return new JsonResponse([
                    'message' => 'Yêu cầu xác nhận cho phép sử dụng mô hình có thể phát sinh chi phí trước khi thực hiện.',
                    'error_code' => 'paid_confirmation_required',
                ], 422);
            }
        }

        try {
            $scope = AgentProjectScope::fromArray($scopeRaw);
        } catch (InvalidArgumentException $e) {
            return new JsonResponse(['message' => $e->getMessage()], 422);
        }

        if ($user instanceof \App\Models\User && SeoAccessControl::roleForUser($user) === SeoAccessControl::ROLE_CONTENT_MANAGER) {
            $scope = AgentProjectScope::assigned();
        }

        if ($denied = $this->denyInaccessibleSite($sites, $scope, $userId)) {
            return $denied;
        }
        if ($grouping = $this->semanticGroupingResponse($scope, $userId)) {
            return $grouping;
        }

        $appKey = $payload['hostContext']['appKey'] ?? 'seo-ops';
        $app = AgentApp::findByKey($appKey) ?? AgentApp::findByKey('seo-ops');
        if (!$app) {
            return new JsonResponse(['message' => 'Agent app not found.'], 422);
        }

        $principalType = 'user';
        $principalRef = (string) $userId;
        $ownerId = (method_exists($user, 'accountOwnerId') ? $user->accountOwnerId() : null) ?? $userId;

        $threadUlid = $payload['thread_ulid'] ?? null;
        if ($threadUlid) {
            $thread = $threads->findForPrincipal($threadUlid, $principalType, $principalRef);
            if (!$thread) {
                return new JsonResponse(['message' => 'Thread not found.'], 404);
            }
            if ($thread->status === 'archived') {
                return new JsonResponse(['message' => 'Archived thread cannot receive new messages.'], 422);
            }
            // CORE-F1: a thread stays in the scope it was created for (same rule as the QA API).
            // The requested scope has already passed the site-access check above.
            if ((string) $thread->scope_type !== $scope->type || (string) $thread->scope_ref !== ($scope->siteRef ?? 'global')) {
                return new JsonResponse([
                    'message' => 'Thread scope does not match requested website scope.',
                    'error_code' => 'thread_scope_mismatch',
                ], 422);
            }
        } else {
            $title = $this->makeThreadTitle($message);
            $thread = $threads->createThread(
                $app,
                $principalType,
                $principalRef,
                $userId,
                $ownerId,
                $scope->type,
                $scope->siteRef ?? 'global',
                $title
            );
            $workspaceTag = \Omnichannel\Addons\AgentRuntime\Workspace\WorkspaceThreadTag::fromPayload(
                $payload,
                \Omnichannel\Addons\AgentRuntime\Workspace\WorkspaceThreadTag::registryWhenEnabled(),
            );
            if ($workspaceTag !== null) {
                $thread->metadata = [...(array) ($thread->metadata ?? []), 'workspace_agent' => $workspaceTag];
                $thread->save();
            }
        }

        $clientRunUlid = is_string($payload['run_ulid'] ?? ($payload['client_run_ulid'] ?? null))
            ? trim((string) ($payload['run_ulid'] ?? $payload['client_run_ulid']))
            : null;

        $userMessage = $persistence->persistUserMessage($thread, $message);
        $run = $persistence->startRun(
            $thread,
            $userMessage,
            $app->app_key,
            $scope->type,
            $scope->siteRef ?? 'global',
            $userId,
            $clientRunUlid,
        );

        $history = is_array($payload['history'] ?? null) ? $payload['history'] : [];

        $debugMode = ($payload['debug_mode'] ?? false) === true;

        return $this->executeRun(
            $coordinator,
            $run,
            $thread,
            $persistence,
            $threads,
            $debugMode ? ($modelResolver ?? (app()->bound(AssumedModelResolver::class) ? app(AssumedModelResolver::class) : null)) : null,
            $userId,
            $scope,
            $message,
            $history,
            $debugMode,
            ($payload['diagnostics'] ?? false) === true,
            $routingPolicy,
            $tier,
        );
    }

    public function modelInput(Request $request, AgentTurnCoordinator $coordinator, SiteDirectory $sites): JsonResponse
    {
        $user = $request->user();
        if ($user === null || (int) $user->id <= 0) {
            return new JsonResponse(['message' => 'Unauthenticated.'], 401);
        }
        $userId = (int) $user->id;

        $payload = $request->all();
        if (! is_array($payload)) {
            return new JsonResponse(['message' => 'Invalid payload.'], 422);
        }
        $scopeRaw = $payload['scope'] ?? ($payload['hostContext']['scope'] ?? null);
        if (! is_array($scopeRaw)) {
            return new JsonResponse(['message' => 'Scope is required.'], 422);
        }

        $message = trim((string) ($payload['message'] ?? ''));
        if ($message === '') {
            return new JsonResponse(['message' => 'Message is required.'], 422);
        }

        try {
            $scope = AgentProjectScope::fromArray($scopeRaw);
        } catch (InvalidArgumentException $e) {
            return new JsonResponse(['message' => $e->getMessage()], 422);
        }

        if ($denied = $this->denyInaccessibleSite($sites, $scope, $userId)) {
            return $denied;
        }
        if ($grouping = $this->semanticGroupingResponse($scope, $userId)) {
            return $grouping;
        }

        $history = is_array($payload['history'] ?? null) ? $payload['history'] : [];
        $result = $coordinator->copy($userId, $scope, $message, $history);

        if ($result->confirmationProposal !== null) {
            return new JsonResponse(['data' => [
                'status' => 'awaiting_confirmation',
                'confirmation' => $result->confirmationProposal->clientPayload(),
                'copy' => ['routing' => $result->routingInput->exportText(), 'answer' => null],
            ]]);
        }

        return new JsonResponse([
            'data' => [
                'copy' => [
                    'answer' => $result->answerInput->exportText(),
                    'routing' => $result->routingInput->exportText(),
                ],
                'response' => $result->response->toArray(),
            ],
        ]);
    }

    public function modelDebugApply(
        Request $request,
        AgentTurnCoordinator $coordinator,
        AgentThreadRepository $threads,
        AgentTurnPersistence $persistence,
        AssumedModelResolver $modelResolver,
    ): JsonResponse {
        $user = $request->user();
        if ($user === null || (int) $user->id <= 0) {
            return new JsonResponse(['message' => 'Unauthenticated.'], 401);
        }
        $userId = (int) $user->id;

        $payload = $request->all();
        $runUlid = trim((string) ($payload['run_ulid'] ?? ''));
        $manualResult = (string) ($payload['manual_result'] ?? '');
        $useVerified = ($payload['use_verified'] ?? false) === true;
        $recoverStranded = ($payload['recover_stranded'] ?? false) === true;
        if ($runUlid === '' || (! $useVerified && ! $recoverStranded && trim($manualResult) === '')) {
            return new JsonResponse(['message' => 'Run and manual result are required.'], 422);
        }

        $run = AgentRun::where('ulid', $runUlid)
            ->where('user_id', $userId)
            ->where('status', 'awaiting_model')
            ->first();
        if (! $run) {
            return new JsonResponse(['message' => 'Paused run not found.'], 404);
        }

        $checkpoint = (array) $run->retrieval_summary;
        $callKey = (string) ($checkpoint['model_call'] ?? '');
        $state = (array) ($checkpoint['runtime_state'] ?? []);
        $turn = (array) ($state['turn'] ?? []);
        if (! isset($turn['tier']) && isset($checkpoint['tier'])) {
            $turn['tier'] = $checkpoint['tier'];
        }
        if (! isset($turn['routing_policy']) && isset($checkpoint['routing_policy'])) {
            $turn['routing_policy'] = $checkpoint['routing_policy'];
        }

        if ($recoverStranded || $useVerified) {
            return $this->completeRecoveredAnswer(
                $run,
                $coordinator,
                $persistence,
                $threads,
                $modelResolver,
                $userId,
                $turn,
                $state,
                '',
                true,
            );
        }

        try {
            $scope = AgentProjectScope::fromArray((array) ($turn['scope'] ?? []));
            $persistence->resumeRun($run);
            $progress = $coordinator->resumeIntercepted(
                $scope,
                (string) ($turn['message'] ?? ''),
                (array) ($turn['history'] ?? []),
                $callKey,
                $manualResult,
                $state,
                $userId,
            );
            $thread = $run->thread()->firstOrFail();

            return $this->respondToProgress(
                $progress,
                $run,
                $thread,
                $persistence,
                $threads,
                $modelResolver,
                $userId,
                $turn,
            );
        } catch (RoutingDecisionRejected $e) {
            $persistence->pauseRun($run, 'decision', $state);
            $thread = $run->thread()->firstOrFail();
            $routingData = (array) ($state['routing_input'] ?? []);
            $routingInput = new PreparedModelInput(
                (string) ($routingData['stage'] ?? 'decision'),
                (array) ($routingData['messages'] ?? []),
            );
            $input = $routingInput->exportText();
            $chatPrompt = $routingInput->exportForManualChat();

            return new JsonResponse([
                'message' => 'Routing result rejected: '.$e->getMessage(),
                'validation_error' => $e->getMessage(),
                'data' => [
                    'status' => 'paused',
                    'run_ulid' => $run->ulid,
                    'thread_ulid' => $thread->ulid,
                    'user_message_id' => $run->user_message_id,
                    'model_call' => [
                        'key' => 'decision',
                        'full_prompt' => $input,
                        'chat_prompt' => $chatPrompt,
                        'prompt_size' => mb_strlen($input),
                        'assumed_model' => $modelResolver->resolveDecisionModel($userId)->toArray(),
                    ],
                    'error' => $e->getMessage(),
                ],
            ], 422);
        } catch (\Omnichannel\Addons\AgentRuntime\Response\AgentResponseRejected $e) {
            $persistence->pauseRun($run, 'answer', $state);
            $thread = $run->thread()->firstOrFail();
            $bundleData = is_array($state['bundle'] ?? null) ? $state['bundle'] : [];
            $bundle = RetrievalBundle::fromArray($bundleData);
            $lang = (string) ($state['selected_response_language'] ?? 'en');
            $isComposite = $coordinator->isImprovementComposite(null, (string) ($turn['message'] ?? ''), $bundle, $state);
            if ($isComposite) {
                $answerInput = $coordinator->buildTopicSuggestionsInput($scope, $bundle, $lang);
            } else {
                $answerInput = $coordinator->buildAnswerInput(
                    $scope,
                    (string) ($turn['message'] ?? ''),
                    (array) ($turn['history'] ?? []),
                    $bundle,
                    (string) ($state['selected_response_template'] ?? ''),
                    $lang,
                );
            }
            $input = $answerInput->exportText();
            $chatPrompt = $answerInput->exportForManualChat();

            return new JsonResponse([
                'message' => 'Answer result rejected: '.$e->getMessage(),
                'validation_error' => $e->getMessage(),
                'data' => [
                    'status' => 'paused',
                    'run_ulid' => $run->ulid,
                    'thread_ulid' => $thread->ulid,
                    'user_message_id' => $run->user_message_id,
                    'model_call' => [
                        'key' => 'answer',
                        'full_prompt' => $input,
                        'chat_prompt' => $chatPrompt,
                        'prompt_size' => mb_strlen($input),
                        'assumed_model' => $modelResolver->resolveAnswerModel(
                            $userId,
                            is_string($turn['routing_policy'] ?? ($checkpoint['routing_policy'] ?? null))
                                ? AiRoutingPolicy::tryFrom((string) ($turn['routing_policy'] ?? $checkpoint['routing_policy']))
                                : null
                        )->toArray(),
                        'execution' => $this->pausedExecution($state, 'awaiting'),
                    ],
                    'error' => $e->getMessage(),
                ],
            ], 422);
        } catch (\Throwable $e) {
            $persistence->failRun($run, 'error', $e->getMessage());
            throw $e;
        }
    }

    public function createThread(Request $request, AgentThreadRepository $threads): JsonResponse
    {
        $user = $request->user();
        if ($user === null || (int) $user->id <= 0) {
            return new JsonResponse(['message' => 'Unauthenticated.'], 401);
        }
        $userId = (int) $user->id;

        $payload = $request->all();
        $appKey = $payload['appKey'] ?? 'seo-ops';
        $app = AgentApp::findByKey($appKey) ?? AgentApp::findByKey('seo-ops');
        if (!$app) {
            return new JsonResponse(['message' => 'Agent app not found.'], 422);
        }

        $principalType = 'user';
        $principalRef = (string) $userId;
        $ownerId = (method_exists($user, 'accountOwnerId') ? $user->accountOwnerId() : null) ?? $userId;

        $scopeType = $payload['scope_type'] ?? 'global';
        $scopeRef = $payload['scope_ref'] ?? 'global';
        if ($user instanceof \App\Models\User && SeoAccessControl::roleForUser($user) === SeoAccessControl::ROLE_CONTENT_MANAGER) {
            $scopeType = 'assigned';
            $scopeRef = 'assigned';
        }
        $title = $payload['title'] ?? null;

        $thread = $threads->createThread(
            $app,
            $principalType,
            $principalRef,
            $userId,
            $ownerId,
            $scopeType,
            $scopeRef,
            $title
        );

        return new JsonResponse([
            'data' => [
                'thread_ulid' => $thread->ulid,
                'title' => $thread->title,
            ],
        ]);
    }

    public function listThreads(Request $request, AgentThreadRepository $threads): JsonResponse
    {
        $user = $request->user();
        if ($user === null || (int) $user->id <= 0) {
            return new JsonResponse(['message' => 'Unauthenticated.'], 401);
        }
        $userId = (int) $user->id;

        $principalType = 'user';
        $principalRef = (string) $userId;

        $appKey = $request->query('appKey');
        $scopeRef = $request->query('scope_ref');
        $scopeRefs = [];
        if ($user instanceof \App\Models\User && SeoAccessControl::roleForUser($user) === SeoAccessControl::ROLE_CONTENT_MANAGER) {
            $scopeRefs = ['assigned', 'global'];
            $scopeRef = null;
        }
        $perPage = (int) $request->query('per_page', 20);
        $status = $request->query('status', 'active');

        if ($status === 'archived') {
            $paginator = $threads->listArchivedForPrincipal($principalType, $principalRef, $appKey, is_string($scopeRef) ? $scopeRef : null, $perPage, $scopeRefs);
        } else {
            $paginator = $threads->listForPrincipal($principalType, $principalRef, $appKey, is_string($scopeRef) ? $scopeRef : null, $perPage, $scopeRefs);
        }

        return new JsonResponse($paginator);
    }

    public function archiveThread(Request $request, string $ulid, AgentThreadRepository $threads): JsonResponse
    {
        $user = $request->user();
        if ($user === null || (int) $user->id <= 0) {
            return new JsonResponse(['message' => 'Unauthenticated.'], 401);
        }
        $userId = (int) $user->id;

        $principalType = 'user';
        $principalRef = (string) $userId;

        $thread = $threads->findForPrincipal($ulid, $principalType, $principalRef);
        if (! $thread) {
            return new JsonResponse(['message' => 'Thread not found.'], 404);
        }

        $activeRunsCount = $thread->runs()
            ->whereIn('status', ['running', 'awaiting_model', 'awaiting_confirmation', 'awaiting_gsc_continuation'])
            ->count();
        if ($activeRunsCount > 0) {
            return new JsonResponse(['message' => 'Cannot archive thread with an active run.'], 422);
        }

        $threads->archiveThread($thread);

        return new JsonResponse([
            'data' => [
                'ulid' => $thread->ulid,
                'status' => 'archived',
            ],
        ]);
    }

    public function deleteThread(Request $request, string $ulid, AgentThreadRepository $threads): JsonResponse
    {
        $user = $request->user();
        if ($user === null || (int) $user->id <= 0) {
            return new JsonResponse(['message' => 'Unauthenticated.'], 401);
        }
        $userId = (int) $user->id;

        $principalType = 'user';
        $principalRef = (string) $userId;

        $thread = $threads->findForPrincipal($ulid, $principalType, $principalRef);
        if (! $thread) {
            return new JsonResponse(['message' => 'Thread not found.'], 404);
        }

        $activeRunsCount = $thread->runs()
            ->where('status', 'running')
            ->count();
        if ($activeRunsCount > 0) {
            return new JsonResponse(['message' => 'Cannot delete thread with an active run.'], 422);
        }

        $threads->deleteThread($thread);

        return new JsonResponse([
            'data' => [
                'deleted' => true,
                'ulid' => $ulid,
            ],
        ]);
    }

    public function showThread(
        Request $request,
        string $ulid,
        AgentThreadRepository $threads,
        ?AgentTurnCoordinator $coordinator = null,
        ?AgentConfirmedToolExecutor $tools = null,
        ?AgentTurnPersistence $persistence = null,
        ?SiteDirectory $sites = null,
    ): JsonResponse
    {
        $user = $request->user();
        if ($user === null || (int) $user->id <= 0) {
            return new JsonResponse(['message' => 'Unauthenticated.'], 401);
        }
        $userId = (int) $user->id;

        $principalType = 'user';
        $principalRef = (string) $userId;

        $thread = $threads->findForPrincipal($ulid, $principalType, $principalRef);
        if (!$thread) {
            return new JsonResponse(['message' => 'Thread not found.'], 404);
        }

        if ($coordinator instanceof AgentTurnCoordinator && $tools instanceof AgentConfirmedToolExecutor && $persistence instanceof AgentTurnPersistence && $sites instanceof SiteDirectory) {
            $pendingConfirmations = AgentRun::query()
                ->where('thread_id', $thread->id)
                ->where('status', 'awaiting_confirmation')
                ->get();
            foreach ($pendingConfirmations as $pending) {
                $this->confirmRun($request, (string) $pending->ulid, $sites, $persistence, $threads, $tools, $coordinator);
            }
        }

        $thread->load(['messages' => function ($query) {
            $query->orderBy('position', 'asc')->take(50);
        }, 'messages.run:id,ulid,user_message_id,retrieval_summary']);

        $data = $thread->toArray();
        $pending = AgentRun::query()
            ->where('thread_id', $thread->id)
            ->where('status', 'awaiting_model')
            ->latest('id')
            ->first();
        if ($pending instanceof AgentRun) {
            $restored = $this->restoredPendingModelCall($pending, $coordinator);
            if ($restored !== null) {
                $data['pending_model_call'] = $restored;
            } else {
                $data['stranded_model_run'] = ['run_ulid' => $pending->ulid];
            }
        }

        return new JsonResponse(['data' => $data]);
    }

    public function threadTurn(
        Request $request,
        string $ulid,
        AgentTurnCoordinator $coordinator,
        SiteDirectory $sites,
        AgentThreadRepository $threads,
        AgentTurnPersistence $persistence,
        ?AssumedModelResolver $modelResolver = null,
    ): JsonResponse {
        $payload = $request->all();
        $payload['thread_ulid'] = $ulid;
        $request->merge($payload);

        return $this->turn($request, $coordinator, $sites, $threads, $persistence, $modelResolver);
    }

    public function rerun(
        Request $request,
        string $ulid,
        int $messageId,
        AgentTurnCoordinator $coordinator,
        SiteDirectory $sites,
        AgentThreadRepository $threads,
        AgentTurnPersistence $persistence,
        AssumedModelResolver $modelResolver,
    ): JsonResponse {
        $user = $request->user();
        if ($user === null || (int) $user->id <= 0) {
            return new JsonResponse(['message' => 'Unauthenticated.'], 401);
        }
        $userId = (int) $user->id;
        $thread = $threads->findForPrincipal($ulid, 'user', (string) $userId);
        if (! $thread) {
            return new JsonResponse(['message' => 'Thread not found.'], 404);
        }
        if ($thread->status === 'archived') {
            return new JsonResponse(['message' => 'Archived thread cannot receive new messages.'], 422);
        }
        $userMessage = AgentMessage::where('id', $messageId)
            ->where('thread_id', $thread->id)
            ->where('role', 'user')
            ->first();
        if (! $userMessage) {
            return new JsonResponse(['message' => 'User message not found.'], 404);
        }

        $scope = AgentProjectScope::fromArray([
            'type' => $thread->scope_type,
            'ref' => $thread->scope_ref,
        ]);
        if ($denied = $this->denyInaccessibleSite($sites, $scope, $userId)) {
            return $denied;
        }
        if ($grouping = $this->semanticGroupingResponse($scope, $userId)) {
            return $grouping;
        }

        $history = $this->historyBefore($thread->id, $userMessage->position);

        $priorRun = AgentRun::where('user_message_id', $userMessage->id)->latest('id')->first();
        $priorSummary = is_array($priorRun?->retrieval_summary) ? $priorRun->retrieval_summary : [];
        $priorTier = isset($priorSummary['tier']) && is_string($priorSummary['tier'])
            ? strtolower(trim($priorSummary['tier']))
            : null;

        $tierRaw = $request->input('tier');
        if ($tierRaw !== null) {
            $normalizedSupplied = strtolower(trim((string) $tierRaw));
            if (! in_array($normalizedSupplied, ['free', 'pro', 'master'], true)) {
                return new JsonResponse(['message' => 'Invalid tier.'], 422);
            }
        }

        $tier = $priorTier;
        $routingPolicy = null;
        if ($tier !== null) {
            $routingPolicy = match ($tier) {
                'free' => AiRoutingPolicy::FreeOnly,
                'pro' => AiRoutingPolicy::QuickFree,
                'master' => AiRoutingPolicy::Normal,
                default => null,
            };
        }

        $paidConsent = filter_var($request->input('paid_consent', $request->input('paid_confirmed', false)), FILTER_VALIDATE_BOOLEAN);
        $priorPaidApproved = $priorRun !== null && (
            filter_var($priorRun->retrieval_summary['paid_confirmed'] ?? false, FILTER_VALIDATE_BOOLEAN) ||
            in_array((string) ($priorRun->retrieval_summary['tier'] ?? ''), ['pro', 'master'], true)
        );
        $effectiveConsent = $paidConsent || $priorPaidApproved;
        if (in_array($tier, ['pro', 'master'], true)) {
            if (SeoAccessControl::isSeoPanelReadOnly()) {
                return new JsonResponse(['message' => 'Tài khoản ở chế độ chỉ đọc, không thể sử dụng mô hình tính phí.'], 403);
            }
            if (! $effectiveConsent) {
                return new JsonResponse([
                    'message' => 'Yêu cầu xác nhận cho phép sử dụng mô hình có thể phát sinh chi phí trước khi thực hiện.',
                    'error_code' => 'paid_confirmation_required',
                ], 422);
            }
        }

        $clientRunUlid = is_string($request->input('run_ulid', $request->input('client_run_ulid')))
            ? trim((string) $request->input('run_ulid', $request->input('client_run_ulid')))
            : null;

        $run = $persistence->startRerun(
            $thread,
            $userMessage,
            (string) $thread->agentApp->app_key,
            $thread->scope_type,
            $thread->scope_ref,
            $userId,
            $clientRunUlid,
        );

        return $this->executeRun(
            $coordinator,
            $run,
            $thread,
            $persistence,
            $threads,
            $modelResolver,
            $userId,
            $scope,
            $userMessage->content,
            $history,
            ($request->input('debug_mode', false)) === true,
            ($request->input('diagnostics', false)) === true,
            $routingPolicy,
            $tier,
        );
    }

    /** @param list<array{role: string, content: string}> $history */
    private function executeRun(
        AgentTurnCoordinator $coordinator,
        AgentRun $run,
        \Omnichannel\Addons\AgentRuntime\Persistence\Models\AgentThread $thread,
        AgentTurnPersistence $persistence,
        AgentThreadRepository $threads,
        ?AssumedModelResolver $modelResolver,
        int $userId,
        AgentProjectScope $scope,
        string $message,
        array $history,
        bool $debugMode,
        bool $diagnostics,
        ?AiRoutingPolicy $routingPolicy = null,
        ?string $tier = null,
    ): JsonResponse {
        try {
            if ($tier !== null) {
                $summary = is_array($run->retrieval_summary) ? $run->retrieval_summary : [];
                $summary['tier'] = $tier;
                if ($routingPolicy !== null) {
                    $summary['routing_policy'] = $routingPolicy->value;
                }
                $run->update(['retrieval_summary' => $summary]);
            }

            if ($debugMode) {
                if ($modelResolver === null) {
                    throw new \LogicException('Debug mode requires an assumed model resolver.');
                }
                return $this->respondToProgress(
                    $coordinator->startIntercepted($scope, $message, $history),
                    $run,
                    $thread,
                    $persistence,
                    $threads,
                    $modelResolver,
                    $userId,
                    [
                        'scope' => $scope->toArray(),
                        'message' => $message,
                        'history' => $history,
                        'tier' => $tier,
                        'routing_policy' => $routingPolicy?->value,
                    ],
                );
            }

            $result = $coordinator->send($userId, $scope, $message, $history, $diagnostics, $routingPolicy, $tier, (string) $run->ulid);
            if (is_array($result->gscContinuation)) {
                return $this->gscContinuationResponse($persistence, $threads, $run, $thread, $result);
            }
            if ($result->confirmationProposal !== null) {
                $persistence->pauseForConfirmation($run, $result->confirmationProposal);

                return new JsonResponse(['data' => [
                    ...$this->confirmationResponse($result->confirmationProposal, (string) $run->ulid)->toArray(),
                    'status' => 'awaiting_confirmation',
                    'run_ulid' => $run->ulid,
                    'thread_ulid' => $thread->ulid,
                    'user_message_id' => $run->user_message_id,
                    'confirmation' => $result->confirmationProposal->clientPayload(),
                ]]);
            }
            $meta = $result->answerModelCalled ? ['answer_model' => 'called'] : [];
            if ($result->failureCode !== null) {
                $meta['failure_code'] = $result->failureCode;
            }
            if ($result->answerDiagnostics !== null) {
                $persistence->storeAnswerDiagnostics($run, $result->answerDiagnostics);
            }
            $diagnosticsPayload = $result->modelDiagnostics ?? [];
            $publicExecution = $this->clientExecution(
                $result->executionTrace,
                $result->response?->sources ?? [],
                $result->answerModelCalled,
            );
            if (is_array($result->executionTrace)) {
                $diagnosticsPayload['execution'] = $result->executionTrace;
            } elseif ($publicExecution !== null) {
                $diagnosticsPayload['execution'] = $publicExecution;
            }
            if ($diagnosticsPayload !== []) {
                $persistence->storeModelDiagnostics($run, $diagnosticsPayload);
            }
            $assistant = $persistence->completeRun($run, $result->response, $meta);
            $threads->touchLastMessage($thread);
            $data = $result->response->toArray();
            $data['thread_ulid'] = $thread->ulid;
            $data['run_ulid'] = $run->ulid;
            $data['user_message_id'] = $run->user_message_id;
            $data['assistant_message_id'] = $assistant->id;
            if ($result->modelDiagnostics !== null) {
                $data['model_diagnostics'] = $result->modelDiagnostics;
            }
            if ($result->answerDiagnostics !== null) {
                $data['answer_diagnostics'] = $result->answerDiagnostics;
            }
            if ($publicExecution !== null) {
                $data['execution'] = $publicExecution;
            }

            return new JsonResponse(['data' => $data]);
        } catch (\Throwable $e) {
            $persistence->failRun($run, 'error', $e->getMessage());
            throw $e;
        }
    }

    /** @return list<array{role: string, content: string}> */
    private function historyBefore(int $threadId, int $position): array
    {
        $history = [];
        $userMessages = AgentMessage::where('thread_id', $threadId)
            ->where('role', 'user')
            ->where('position', '<', $position)
            ->orderBy('position')
            ->get();

        foreach ($userMessages as $userMessage) {
            $history[] = ['role' => 'user', 'content' => $userMessage->content];
            $latestRun = AgentRun::where('user_message_id', $userMessage->id)
                ->where('status', 'done')
                ->whereNotNull('assistant_message_id')
                ->latest('id')
                ->first();
            if ($latestRun?->assistantMessage) {
                $history[] = ['role' => 'assistant', 'content' => $latestRun->assistantMessage->content];
            }
        }

        return $history;
    }

    /** @param array<string, mixed> $turnState */
    private function respondToProgress(
        AgentTurnProgress $progress,
        AgentRun $run,
        \Omnichannel\Addons\AgentRuntime\Persistence\Models\AgentThread $thread,
        AgentTurnPersistence $persistence,
        AgentThreadRepository $threads,
        AssumedModelResolver $modelResolver,
        int $userId,
        array $turnState,
    ): JsonResponse {
        if ($progress->confirmationProposal !== null) {
            $persistence->pauseForConfirmation($run, $progress->confirmationProposal, [
                'debug' => true,
                'turn' => $turnState,
            ]);

            return new JsonResponse(['data' => [
                ...$this->confirmationResponse($progress->confirmationProposal, (string) $run->ulid)->toArray(),
                'status' => 'awaiting_confirmation',
                'run_ulid' => $run->ulid,
                'thread_ulid' => $thread->ulid,
                'user_message_id' => $run->user_message_id,
                'confirmation' => $progress->confirmationProposal->clientPayload(),
            ]]);
        }

        if ($progress->modelCall !== null) {
            $call = $progress->modelCall;
            $state = $call->state;
            $state['turn'] = $turnState;
            $persistence->pauseRun($run, $call->key, $state);
            $input = $call->input->exportText();
            $chatPrompt = $call->input->exportForManualChat();
            $policyVal = $turnState['routing_policy'] ?? null;
            $routingPolicy = is_string($policyVal) ? AiRoutingPolicy::tryFrom($policyVal) : null;
            $model = $call->key === 'decision'
                ? $modelResolver->resolveDecisionModel($userId)
                : $modelResolver->resolveAnswerModel($userId, $routingPolicy);

            return new JsonResponse(['data' => [
                'status' => 'paused',
                'run_ulid' => $run->ulid,
                'thread_ulid' => $thread->ulid,
                'user_message_id' => $run->user_message_id,
                'model_call' => [
                    'key' => $call->key,
                    'full_prompt' => $input,
                    'chat_prompt' => $chatPrompt,
                    'prompt_size' => mb_strlen($input),
                    'assumed_model' => $model->toArray(),
                    'execution' => $this->pausedExecution($state, $call->key === 'answer' ? 'awaiting' : null),
                ],
            ]]);
        }

        $result = $progress->result;
        if ($result === null) {
            throw new \LogicException('Turn progress has neither a model call nor a result.');
        }
        if (is_array($result->gscContinuation)) {
            return $this->gscContinuationResponse($persistence, $threads, $run, $thread, $result);
        }

        $meta = $result->answerModelCalled ? ['answer_model' => 'manual'] : [];
        if ($result->failureCode !== null) {
            $meta['failure_code'] = $result->failureCode;
        }
        $assistant = $persistence->completeRun($run, $result->response, $meta);
        $threads->touchLastMessage($thread);

        $data = $result->response->toArray();
        $data['thread_ulid'] = $thread->ulid;
        $data['run_ulid'] = $run->ulid;
        $data['user_message_id'] = $run->user_message_id;
        $data['assistant_message_id'] = $assistant->id;
        $manualExecution = $this->rememberExecution($persistence, $run, $result->executionTrace, $result->response?->sources ?? [], $result->answerModelCalled);
        if ($manualExecution !== null) {
            $data['execution'] = $manualExecution;
        }

        return new JsonResponse(['data' => $data]);
    }

    /**
     * @param  array<string, mixed>  $turn
     * @param  array<string, mixed>  $state
     */
    private function completeRecoveredAnswer(
        AgentRun $run,
        AgentTurnCoordinator $coordinator,
        AgentTurnPersistence $persistence,
        AgentThreadRepository $threads,
        AssumedModelResolver $modelResolver,
        int $userId,
        array $turn,
        array $state,
        string $raw,
        bool $resume,
    ): JsonResponse {
        $trace = is_array($state['execution'] ?? null) ? $state['execution'] : [];
        $trace['answer_status'] = 'rejected';
        $trace['external_model_calls'] = 0;
        $trace['external_model'] = null;
        $response = null;
        if (is_array($state['bundle'] ?? null)) {
            try {
                $bundle = RetrievalBundle::fromArray($state['bundle']);
                $response = $coordinator->recoverRejectedAnswer(
                    $raw,
                    $bundle,
                    (string) ($turn['message'] ?? ''),
                    (string) ($state['selected_response_language'] ?? 'en'),
                );
            } catch (\Throwable) {
                $response = null;
            }
        }
        if (! $response instanceof AgentResponse) {
            $notice = 'The paused model call could not be restored. No new model request was made.';
            $response = new AgentResponse($notice, [['type' => 'warning', 'text' => $notice]], [], []);
        }
        if ($resume) {
            $persistence->resumeRun($run);
        }
        $thread = $run->thread()->firstOrFail();

        return $this->respondToProgress(
            AgentTurnProgress::completed(new AgentTurnResult(
                $response,
                new PreparedModelInput('answer', []),
                null,
                false,
                executionTrace: $trace,
            )),
            $run,
            $thread,
            $persistence,
            $threads,
            $modelResolver,
            $userId,
            $turn,
        );
    }

    /**
     * @return array<string, mixed>|null
     */
    private function restoredPendingModelCall(AgentRun $pending, ?AgentTurnCoordinator $coordinator): ?array
    {
        $summary = is_array($pending->retrieval_summary) ? $pending->retrieval_summary : [];
        $callKey = (string) ($summary['model_call'] ?? '');
        $state = is_array($summary['runtime_state'] ?? null) ? $summary['runtime_state'] : [];
        if (! in_array($callKey, ['decision', 'answer'], true) || $state === []) {
            return null;
        }

        try {
            $turn = is_array($state['turn'] ?? null) ? $state['turn'] : [];
            $message = trim((string) ($turn['message'] ?? ''));
            $history = is_array($turn['history'] ?? null) ? $turn['history'] : [];
            if ($callKey === 'decision') {
                $routingData = is_array($state['routing_input'] ?? null) ? $state['routing_input'] : [];
                $messages = $routingData['messages'] ?? null;
                if (! is_array($messages) || $messages === []) {
                    return null;
                }
                $inputObj = new PreparedModelInput((string) ($routingData['stage'] ?? 'decision'), $messages);
                $input = $inputObj->exportText();
                $chatPrompt = $inputObj->exportForManualChat();
            } else {
                if (! $coordinator instanceof AgentTurnCoordinator || ! is_array($state['bundle'] ?? null) || $message === '') {
                    return null;
                }
                $scope = AgentProjectScope::fromArray(is_array($turn['scope'] ?? null) ? $turn['scope'] : []);
                $inputObj = $coordinator->buildAnswerInput(
                    $scope,
                    $message,
                    $history,
                    RetrievalBundle::fromArray($state['bundle']),
                    (string) ($state['selected_response_template'] ?? ''),
                    (string) ($state['selected_response_language'] ?? 'en'),
                );
                $input = $inputObj->exportText();
                $chatPrompt = $inputObj->exportForManualChat();
            }
        } catch (\Throwable) {
            return null;
        }

        if (trim($input) === '') {
            return null;
        }

        return [
            'run_ulid' => $pending->ulid,
            'model_call' => [
                'key' => $callKey,
                'full_prompt' => $input,
                'chat_prompt' => $chatPrompt,
                'prompt_size' => mb_strlen($input),
                'execution' => $this->pausedExecution($state, 'awaiting'),
            ],
        ];
    }

    /**
     * @param  array<string, mixed>|null  $trace
     * @param  list<array<string, mixed>>  $sources
     * @return array<string, mixed>|null
     */
    private function clientExecution(?array $trace, array $sources, bool $answerModelCalled): ?array
    {
        $tools = [];
        foreach ($sources as $source) {
            if (! is_array($source)) {
                continue;
            }
            $name = trim((string) ($source['name'] ?? ''));
            if ($name === '' || $name === 'gsc_fallback_policy') {
                continue;
            }
            $tools[] = $name;
        }
        if ($tools === [] && is_array($trace)) {
            foreach ((array) ($trace['tools'] ?? []) as $tool) {
                if (is_string($tool) && $tool !== '' && $tool !== 'gsc_fallback_policy') {
                    $tools[] = $tool;
                }
            }
        }
        $tools = array_values(array_unique($tools));
        $calls = (int) (is_array($trace) ? ($trace['external_model_calls'] ?? 0) : 0);
        if ($answerModelCalled) {
            $calls = max(1, $calls);
        }
        $routingReview = is_array($trace) && is_array($trace['routing_review'] ?? null)
            ? $trace['routing_review']
            : null;
        $hasReview = is_array($routingReview) && (array) ($routingReview['candidates'] ?? []) !== [];
        $isInternalOnly = (bool) (is_array($trace) && (($trace['internal_only'] ?? false) === true || (! $answerModelCalled && $calls === 0)));

        if ($tools === [] && $calls < 1 && ! $hasReview && ! $isInternalOnly) {
            return null;
        }

        return [
            'router' => is_array($trace) ? ($trace['router'] ?? null) : null,
            'outcome' => is_array($trace) ? ($trace['outcome'] ?? null) : null,
            'capabilities' => is_array($trace)
                ? array_values(array_filter((array) ($trace['capabilities'] ?? []), 'is_string'))
                : [],
            'tools' => $tools,
            'external_model_calls' => $calls,
            'external_model' => $calls > 0 && is_array($trace) ? ($trace['external_model'] ?? null) : null,
            'successful_model' => is_array($trace) ? ($trace['successful_model'] ?? null) : null,
            'successful_provider' => is_array($trace) ? ($trace['successful_provider'] ?? null) : null,
            'successful_cost_class' => is_array($trace) ? ($trace['successful_cost_class'] ?? null) : null,
            'attempted_models' => is_array($trace) ? ($trace['attempted_models'] ?? []) : [],
            'attempts' => is_array($trace) ? ($trace['attempts'] ?? []) : [],
            'internal_only' => $isInternalOnly,
            'usage' => is_array($trace) ? ($trace['usage'] ?? null) : null,
            'cost' => is_array($trace) ? ($trace['cost'] ?? null) : null,
            'assumed_model' => is_array($trace) ? ($trace['assumed_model'] ?? null) : null,
            'answer_status' => is_array($trace) ? ($trace['answer_status'] ?? null) : null,
            'jev_scores' => is_array($trace) && is_array($trace['jev_scores'] ?? null)
                ? $trace['jev_scores']
                : null,
            'routing_review' => $routingReview,
            'tier' => is_array($trace) ? ($trace['tier'] ?? null) : null,
            'routing_policy' => is_array($trace) ? ($trace['routing_policy'] ?? null) : null,
        ];
    }

    /**
     * @param  array<string, mixed>  $state
     * @return array<string, mixed>|null
     */
    private function pausedExecution(array $state, ?string $answerStatus): ?array
    {
        $execution = is_array($state['execution'] ?? null) ? $state['execution'] : null;
        if ($execution === null) {
            return null;
        }
        if ($answerStatus !== null) {
            $execution['answer_status'] = $answerStatus;
        }

        return $execution;
    }

    /**
     * @param  array<string, mixed>|null  $trace
     * @param  list<array<string, mixed>>  $sources
     * @return array<string, mixed>|null
     */
    private function rememberExecution(AgentTurnPersistence $persistence, AgentRun $run, ?array $trace, array $sources, bool $answerModelCalled): ?array
    {
        $public = $this->clientExecution($trace, $sources, $answerModelCalled);
        if ($public === null) {
            return null;
        }
        $summary = is_array($run->retrieval_summary) ? $run->retrieval_summary : [];
        $existing = is_array($summary['model_diagnostics'] ?? null) ? $summary['model_diagnostics'] : [];
        if (! isset($existing['execution'])) {
            $existing['execution'] = $public;
            $persistence->storeModelDiagnostics($run, $existing);
        }

        return $public;
    }

    private function makeThreadTitle(string $message): string {
        $title = trim(preg_replace('/\s+/', ' ', $message));
        return mb_substr($title, 0, 80);
    }

    public function draftIntake(Request $request, SiteDirectory $sites, ServiceApiDraftIntakeService $intake): JsonResponse
    {
        $user = $request->user();
        if ($user === null || (int) $user->id <= 0) {
            return new JsonResponse(['message' => 'Unauthenticated.'], 401);
        }
        $userId = (int) $user->id;
        $siteId = (int) $request->input('site_id', 0);
        if ($siteId <= 0 || ! $sites->isSiteVisible($siteId, $userId)) {
            return new JsonResponse(['message' => 'Site is invalid or inaccessible.'], 403);
        }

        $rawItems = $request->input('items', []);
        if (! is_array($rawItems) || $rawItems === [] || count($rawItems) > ServiceApiDraftIntakeService::MAX_BATCH) {
            return new JsonResponse(['message' => 'Select between 1 and 100 recommendations.'], 422);
        }

        $items = [];
        foreach (array_values($rawItems) as $row) {
            if (! is_array($row)) {
                return new JsonResponse(['message' => 'Recommendation item is malformed.'], 422);
            }
            $type = trim((string) ($row['type'] ?? ''));
            $articleRef = trim((string) ($row['article_ref'] ?? ''));
            $title = trim((string) ($row['title'] ?? ''));
            $keyword = trim((string) ($row['keyword'] ?? ''));
            $source = is_array($row['source'] ?? null) ? $row['source'] : [];
            if (! in_array($type, ServiceApiDraftIntakeService::ALLOWED_TYPES, true)) {
                return new JsonResponse(['message' => 'Recommendation type is invalid.'], 422);
            }
            if (in_array($type, ['rewrite', 'improve'], true) && preg_match('/^article:\d+$/', $articleRef) !== 1) {
                return new JsonResponse(['message' => 'Existing articles require article_ref.'], 422);
            }
            if ($type === 'new' && $title === '' && $keyword === '') {
                return new JsonResponse(['message' => 'New ideas require a title or keyword.'], 422);
            }
            $sourceType = trim((string) ($source['type'] ?? ''));
            if (! in_array($sourceType, ServiceApiDraftIntakeService::ALLOWED_SOURCE_TYPES, true)) {
                return new JsonResponse(['message' => 'Recommendation source is invalid.'], 422);
            }
            $items[] = [
                'type' => $type,
                'title' => $title,
                'keyword' => $keyword,
                'article_ref' => $articleRef !== '' ? $articleRef : null,
                'source' => [
                    'type' => $sourceType,
                    'ref' => trim((string) ($source['ref'] ?? '')) ?: null,
                    'reason' => trim((string) ($source['reason'] ?? '')) ?: null,
                ],
            ];
        }

        $identity = array_map(static fn (array $item): string => $item['type'].'|'.($item['article_ref'] ?? '').'|'.$item['title'].'|'.$item['keyword'], $items);
        sort($identity);
        $idempotencyKey = 'agent-draft:'.$userId.':'.hash('sha256', implode("\n", $identity));

        try {
            $result = $intake->intake([
                'site_id' => $siteId,
                'items' => $items,
            ], $idempotencyKey);
        } catch (InvalidArgumentException $e) {
            return new JsonResponse(['message' => $e->getMessage()], 422);
        }

        $payload = $result->toArray();
        $draftId = preg_match('/^project:(\d+)$/', (string) ($payload['draft_ref'] ?? ''), $match) === 1 ? $match[1] : null;
        $payload['draft_url'] = $draftId !== null ? '/seo/content-projects/'.$draftId : null;
        $payload['complete'] = ((int) ($payload['failed'] ?? 0)) === 0;

        return new JsonResponse(['data' => $payload]);
    }

    public function gscCachedRun(
        Request $request,
        string $runUlid,
        SiteDirectory $sites,
        AgentTurnPersistence $persistence,
        AgentThreadRepository $threads,
        AgentConfirmedToolExecutor $tools,
        AgentTurnCoordinator $coordinator,
    ): JsonResponse {
        $user = $request->user();
        if ($user === null || (int) $user->id <= 0) {
            return new JsonResponse(['message' => 'Unauthenticated.'], 401);
        }
        $userId = (int) $user->id;
        $run = $persistence->claimAwaitingGscContinuation($runUlid, $userId);
        if (! $run instanceof AgentRun) {
            return new JsonResponse(['message' => 'GSC continuation was not found or already finished.'], 409);
        }

        try {
            $summary = is_array($run->retrieval_summary) ? $run->retrieval_summary : [];
            $state = (array) ($summary['gsc_continuation'] ?? []);
            $proposal = AgentToolConfirmationProposal::fromArray((array) ($state['proposal'] ?? []));
            $scope = AgentProjectScope::fromArray($proposal->scope);
            if (! $scope->isSite() || ! $this->selectedSiteAllowed($sites, (int) $scope->siteId, $userId)) {
                $persistence->failRun($run, 'site_access_denied', 'Site is invalid or inaccessible.');

                return new JsonResponse(['message' => 'Site is invalid or inaccessible.'], 403);
            }
            if ($grouping = $this->semanticGroupingResponse($scope, $userId)) {
                $persistence->failRun($run, 'semantic_grouping_required', 'Semantic keyword grouping is required.');

                return $grouping;
            }
            $cached = trim((string) ($state['cached_period'] ?? ''));
            $requested = is_string($state['requested_period'] ?? null) ? $state['requested_period'] : null;
            if (preg_match('/^\d{4}-\d{2}$/', $cached) !== 1) {
                return $this->completeDeterministicRun($run, $run->thread()->firstOrFail(), $persistence, $threads, 'Không có dữ liệu GSC đã đồng bộ để tiếp tục.');
            }
            $continued = new AgentToolConfirmationProposal(
                $proposal->intent,
                $proposal->primaryCapability,
                $proposal->capabilities,
                [...$proposal->parameters, 'period' => $cached],
                $proposal->responseTemplate,
                $proposal->responseLanguage,
                $proposal->toolCapabilities,
                $proposal->scope,
            );
            $bundle = $tools->execute($continued, $userId);
            if ($requested !== null && $requested !== $cached) {
                $notice = $proposal->responseLanguage === 'vi'
                    ? 'Đang dùng dữ liệu GSC đã đồng bộ kỳ '.$cached.'. Kỳ đã yêu cầu là '.$requested.'.'
                    : 'Using synchronized GSC data for '.$cached.'. The requested period was '.$requested.'.';
                $bundle = new RetrievalBundle($bundle->scope, [
                    ...$bundle->sources,
                    new RetrievalSource('gsc_period_notice', 'ok', 'cached-gsc-period', [
                        'requested_period' => $requested,
                        'cached_period' => $cached,
                        'message' => $notice,
                    ]),
                ], $bundle->warnings);
            }
            $thread = $run->thread()->firstOrFail();
            $userMessage = $run->userMessage()->firstOrFail();
            $history = $this->historyBefore((int) $thread->id, (int) $userMessage->position);
            $result = $coordinator->answerConfirmed(
                $userId,
                $scope,
                (string) $userMessage->content,
                $history,
                $bundle,
                $proposal->responseTemplate,
                $proposal->responseLanguage,
            );
            $assistant = $persistence->completeRun($run, $result->response, $result->answerModelCalled ? ['answer_model' => 'called'] : []);
            $threads->touchLastMessage($thread);
            $data = $result->response->toArray();
            if ($requested !== null && $requested !== $cached) {
                $warning = $proposal->responseLanguage === 'vi'
                    ? 'Kỳ đồng bộ '.$cached.' khác kỳ đã yêu cầu '.$requested.'.'
                    : 'Synchronized period '.$cached.' differs from requested period '.$requested.'.';
                array_unshift($data['blocks'], ['type' => 'warning', 'text' => $warning]);
                $data['message'] = $warning.' '.$data['message'];
            }
            $data['thread_ulid'] = $thread->ulid;
            $data['run_ulid'] = $run->ulid;
            $data['user_message_id'] = $run->user_message_id;
            $data['assistant_message_id'] = $assistant->id;
            $execution = $this->rememberExecution($persistence, $run, $result->executionTrace, $result->response?->sources ?? [], $result->answerModelCalled);
            if ($execution !== null) {
                $data['execution'] = $execution;
            }

            return new JsonResponse(['data' => $data]);
        } catch (\Throwable $e) {
            $persistence->failRun($run, 'error', $e->getMessage());

            return new JsonResponse(['message' => $e->getMessage()], 422);
        }
    }

    private function gscContinuationResponse(
        AgentTurnPersistence $persistence,
        AgentThreadRepository $threads,
        AgentRun $run,
        \Omnichannel\Addons\AgentRuntime\Persistence\Models\AgentThread $thread,
        AgentTurnResult $result,
    ): JsonResponse {
        $response = $result->response ?? new AgentResponse('Google connection is required.', [], [], []);
        $actions = array_map(static function (array $action) use ($run): array {
            if (($action['type'] ?? '') === 'gsc_continuation') {
                $action['run_ulid'] = (string) $run->ulid;
            }

            return $action;
        }, $response->actions);
        $stamped = new AgentResponse($response->message, $response->blocks, $actions, $response->sources, $response->data);
        $assistant = $persistence->rememberContinuation($run, $stamped, (array) $result->gscContinuation);
        $threads->touchLastMessage($thread);
        $data = $stamped->toArray();
        $data['status'] = 'awaiting_gsc_continuation';
        $data['thread_ulid'] = $thread->ulid;
        $data['run_ulid'] = $run->ulid;
        $data['user_message_id'] = $run->user_message_id;
        $data['assistant_message_id'] = $assistant->id;
        $execution = $result->executionTrace;
        if (is_array($execution)) {
            $data['execution'] = $this->clientExecution($execution, $stamped->sources, false);
        }

        return new JsonResponse(['data' => $data]);
    }

    private function confirmationResponse(AgentToolConfirmationProposal $proposal, string $runUlid): AgentResponse
    {
        $labels = [];
        foreach ($proposal->toolCapabilities as $capability) {
            $label = trim((string) (AgentCapabilityCatalog::get($capability)['label'] ?? ''));
            if ($label !== '') {
                $labels[] = $label;
            }
        }
        $toolLabel = implode(', ', array_values(array_unique($labels)));
        $message = 'Yêu cầu này cần xác nhận trước khi sử dụng '.$toolLabel.'.';

        return new AgentResponse(
            $message,
            [['type' => 'markdown', 'text' => $message]],
            [
                ['type' => 'confirmation', 'action' => 'confirm', 'label' => 'Xác nhận', 'run_ulid' => $runUlid],
                ['type' => 'confirmation', 'action' => 'reject', 'label' => 'Từ chối', 'run_ulid' => $runUlid],
            ],
            [],
        );
    }

    private function completeDeterministicRun(
        AgentRun $run,
        \Omnichannel\Addons\AgentRuntime\Persistence\Models\AgentThread $thread,
        AgentTurnPersistence $persistence,
        AgentThreadRepository $threads,
        string $message,
    ): JsonResponse {
        $response = new AgentResponse($message, [['type' => 'markdown', 'text' => $message]], [], []);
        $assistant = $persistence->completeRun($run, $response);
        $threads->touchLastMessage($thread);

        return new JsonResponse(['data' => [
            ...$response->toArray(),
            'thread_ulid' => $thread->ulid,
            'run_ulid' => $run->ulid,
            'user_message_id' => $run->user_message_id,
            'assistant_message_id' => $assistant->id,
        ]]);
    }

    public function prepareSemanticGrouping(Request $request, int $siteId, SiteDirectory $sites): JsonResponse
    {
        $user = $request->user();
        if ($user === null || (int) $user->id <= 0) {
            return new JsonResponse(['message' => 'Unauthenticated.'], 401);
        }
        $userId = (int) $user->id;
        if ($user instanceof \App\Models\User && SeoAccessControl::roleForUser($user) === SeoAccessControl::ROLE_CONTENT_MANAGER) {
            return new JsonResponse(['message' => 'Site is invalid or inaccessible.'], 403);
        }
        if (! $this->selectedSiteAllowed($sites, $siteId, $userId)) {
            return new JsonResponse(['message' => 'Site is invalid or inaccessible.'], 403);
        }
        if (! app()->bound(AgentSemanticSiteReadiness::class)) {
            return new JsonResponse(['message' => 'Semantic grouping is unavailable.'], 422);
        }

        $status = app(AgentSemanticSiteReadiness::class)->requestRefresh($siteId);
        if ($status === 'unavailable') {
            return new JsonResponse(['message' => 'Semantic grouping is unavailable.'], 422);
        }

        return new JsonResponse(['data' => [
            'status' => $status,
            'site_id' => $siteId,
        ]]);
    }

    public function modelDebugCancel(
        Request $request,
        AgentTurnPersistence $persistence,
    ): JsonResponse {
        $user = $request->user();
        if ($user === null || (int) $user->id <= 0) {
            return new JsonResponse(['message' => 'Unauthenticated.'], 401);
        }
        $userId = (int) $user->id;
        $runUlid = trim((string) $request->input('run_ulid', ''));
        if ($runUlid === '') {
            return new JsonResponse(['message' => 'Run is required.'], 422);
        }

        $run = AgentRun::query()
            ->where('ulid', $runUlid)
            ->where('user_id', $userId)
            ->first();
        if (! $run instanceof AgentRun) {
            return new JsonResponse(['message' => 'Paused run not found.'], 404);
        }
        if ($run->status === 'awaiting_model') {
            $persistence->failRun($run, 'debug_cancelled', 'Manual model completion cancelled.');
        }

        return new JsonResponse(['data' => [
            'status' => 'cancelled',
            'run_ulid' => $run->ulid,
            'run_status' => (string) $run->fresh()?->status,
        ]]);
    }

    private function denyInaccessibleSite(SiteDirectory $sites, AgentProjectScope $scope, int $userId): ?JsonResponse
    {
        if ($scope->isSite() && ! $this->selectedSiteAllowed($sites, (int) $scope->siteId, $userId)) {
            return new JsonResponse(['message' => 'Site is invalid or inaccessible.'], 403);
        }

        return null;
    }

    private function semanticGroupingResponse(AgentProjectScope $scope, int $userId): ?JsonResponse
    {
        if ($userId <= 0 || ! $scope->isSite() || ! app()->bound(AgentSemanticSiteReadiness::class)) {
            return null;
        }

        $readiness = app(AgentSemanticSiteReadiness::class);
        if (! $readiness->enforcementAvailable()) {
            return null;
        }

        $siteId = (int) $scope->siteId;
        if ($readiness->isReady($siteId)) {
            return null;
        }

        $processing = $readiness->isProcessing($siteId);
        $message = $processing
            ? 'Website này đang được phân nhóm từ khóa ngữ nghĩa. Hãy chờ hoàn tất rồi gửi lại câu hỏi.'
            : 'Website này chưa hoàn tất phân nhóm từ khóa ngữ nghĩa. Bạn có muốn đồng bộ ngay để sử dụng AI Agent không?';

        return new JsonResponse(['data' => [
            'status' => $processing ? 'semantic_grouping_processing' : 'semantic_grouping_required',
            'message' => $message,
            'blocks' => [['type' => 'markdown', 'text' => $message]],
            'actions' => $processing ? [] : [
                ['type' => 'semantic_grouping', 'action' => 'sync', 'label' => 'Đồng bộ ngay', 'site_id' => $siteId],
                ['type' => 'semantic_grouping', 'action' => 'later', 'label' => 'Để sau', 'site_id' => $siteId],
            ],
            'site_id' => $siteId,
        ]]);
    }

    private function selectedSiteAllowed(SiteDirectory $sites, int $siteId, int $userId): bool
    {
        return $siteId > 0 && $sites->isSiteVisible($siteId, $userId);
    }

    private function formatPeriod(string $period): string
    {
        return preg_match('/^(\d{4})-(\d{2})$/', $period, $matches) === 1
            ? $matches[2].'/'.$matches[1]
            : $period;
    }
}
