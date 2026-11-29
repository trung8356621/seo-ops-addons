<x-filament-panels::page>
    @once
        @vite(['resources/js/admin/code-editor/index.js'], 'build-code-editor')
    @endonce
    @vite([
        'addons/content-projects/resources/css/project-run-step.css',
        'addons/content/resources/js/article-execution-history.jsx',
    ], 'build-projects')

    @php
        $groups = $this->getAiCallGroups();
        $executionRuns = $activeTab === 'workflow' ? $this->getExecutionRuns() : [];
        $promptsForCanvas = $activeTab === 'workflow' ? $this->getPromptsForWorkflowCanvas() : [];
        $articleId = $this->getArticleId();
        $articleEditUrl = $this->getArticleEditUrl();
        $articleTitle = trim((string) ($this->articleRecord?->title ?? ''));
        $selectedCount = count($this->selectedRefs);
        $hasPendingConfirm = filled($this->pendingConfirmAction);
        $executionHistoryProps = [
            'runs' => $executionRuns,
            'prompts' => $promptsForCanvas,
            'labels' => [
                'emptyWorkflow' => __('seo-content-ai::filament.article_ai_history.empty_workflow'),
                'legacyUnmapped' => __('seo-content-ai::filament.article_ai_history.legacy_unmapped'),
                'legacyDefinition' => __('seo-content-ai::filament.article_ai_history.legacy_workflow_definition'),
                'selectNode' => __('seo-content-ai::filament.article_ai_history.select_node'),
                'inspectorHeading' => __('seo-content-ai::filament.article_ai_history.inspector_heading'),
                'prompt' => __('seo-content-ai::filament.article_ai_history.inspector_type_prompt'),
                'action' => __('seo-content-ai::filament.article_ai_history.inspector_type_action'),
                'filter' => __('seo-content-ai::filament.article_ai_history.inspector_type_filter'),
                'aiCalls' => __('seo-content-ai::filament.article_ai_history.ai_calls_count'),
                'currentArticle' => __('seo-content-ai::filament.article_ai_history.current_article'),
                'articleContext' => __('seo-content-ai::filament.article_ai_history.context_inspector_heading'),
                'showFullWorkflow' => __('seo-content-ai::filament.article_ai_history.show_full_workflow'),
                'simplifiedWorkflow' => __('seo-content-ai::filament.article_ai_history.simplified_workflow'),
                'contextInspectorHeading' => __('seo-content-ai::filament.article_ai_history.context_inspector_heading'),
                'noContext' => __('seo-content-ai::filament.article_ai_history.no_context'),
                'context_articleId' => __('seo-content-ai::filament.article_ai_history.context_articleId'),
                'context_title' => __('seo-content-ai::filament.article_ai_history.context_title'),
                'context_postType' => __('seo-content-ai::filament.article_ai_history.context_postType'),
                'context_generationMode' => __('seo-content-ai::filament.article_ai_history.context_generationMode'),
                'context_keyword' => __('seo-content-ai::filament.article_ai_history.context_keyword'),
                'context_domain' => __('seo-content-ai::filament.article_ai_history.context_domain'),
                'contextRouting' => __('seo-content-ai::filament.article_ai_history.context_routing'),
                'nodeHistoryHeading' => __('seo-content-ai::filament.article_ai_history.node_history_heading'),
                'effectiveSuccess' => __('seo-content-ai::filament.article_ai_history.effective_success'),
                'emptyNodeHistory' => __('seo-content-ai::filament.article_ai_history.empty_node_history'),
            ],
        ];
    @endphp

    <script>
        window.__SEO_PROMPTS__ = @json($promptsForCanvas);
    </script>

    <div
        class="seo-run-history-page {{ $activeTab === 'workflow' ? 'seo-run-history-page--workflow-tool' : '' }}"
        x-data="{
            drawerOpen: false,
            drawerTitle: '',
            drawerPrompt: '',
            drawerResult: '',
            drawerMeta: '',
            drawerPromptResultId: null,
            drawerExactPrompt: false,
            drawerReplayAvailable: false,
            drawerReplayWarning: '',
            drawerReplayPrompt: '',
            replayOpen: false,
            replayPrompt: '',
            replayModelId: '',
            replayBusy: false,
            replayResult: null,
            replayHistory: [],
            replayModels: [],
            replayModelMessage: '',
            replayEnvelopeMode: 'source',
            replaySourceEnvelopeExact: false,
            replaySourceEnvelopeWarning: '',
            replaySourceEnvelope: {},
            replayOutputTokens: '',
            replayTemperature: '',
            replayReasoningEffort: '',
            replayReasoningBudget: '',
            promptViewer: null,
            resultViewer: null,
            openTwoCol(title, prompt, result, meta) {
                this.drawerTitle = title || '';
                this.drawerPrompt = prompt || '';
                this.drawerResult = result || '';
                this.drawerMeta = meta || '';
                this.drawerOpen = true;
                this.$nextTick(() => {
                    this.renderViewers();
                });
            },
            async openRawAiCall(ref) {
                if (!ref) {
                    return;
                }
                const payload = await $wire.loadRawAiCallDetail(ref);
                if (payload?.success) {
                    this.drawerPromptResultId = payload.prompt_result_id ?? null;
                    this.drawerExactPrompt = payload.exact_execution_prompt === true;
                    this.drawerReplayAvailable = payload.replay_prompt_available === true;
                    this.drawerReplayWarning = payload.replay_prompt_warning ?? '';
                    this.drawerReplayPrompt = payload.replay_prompt ?? '';
                    this.openTwoCol(payload.title, payload.prompt, payload.output, payload.meta ?? '');
                } else {
                    this.openTwoCol('AI Call', payload?.message ?? @js(__('AI call not found.')), '', '');
                }
            },
            async openReplay() {
                if (!this.drawerPromptResultId || !this.drawerReplayAvailable) return;
                this.replayPrompt = this.drawerReplayPrompt;
                this.replayResult = null;
                this.replayOpen = true;
                const [bootstrap, history] = await Promise.all([
                    $wire.loadPromptReplayBootstrap(Number(this.drawerPromptResultId)),
                    $wire.loadPromptReplayHistory(Number(this.drawerPromptResultId)),
                ]);
                this.replayModels = bootstrap?.models ?? [];
                this.replayModelMessage = bootstrap?.message ?? '';
                this.replayEnvelopeMode = 'source';
                this.replaySourceEnvelopeExact = bootstrap?.source_envelope_exact === true;
                this.replaySourceEnvelopeWarning = bootstrap?.source_envelope_warning ?? '';
                this.replaySourceEnvelope = bootstrap?.source_envelope ?? {};
                this.drawerReplayWarning = bootstrap?.source_prompt_warning ?? this.drawerReplayWarning;
                this.replayHistory = history ?? [];
            },
            replayModelSupports(parameter) {
                const selected = this.replayModels.find((model) => Number(model.id) === Number(this.replayModelId));
                return (selected?.supported_parameters ?? []).includes(parameter);
            },
            replayEnvelopeWarnings() {
                const selected = this.replayModels.find((model) => Number(model.id) === Number(this.replayModelId));
                if (!selected) return [];
                const warnings = [];
                const sourceProvider = this.replaySourceEnvelope?.provider || '';
                if (sourceProvider && selected.provider && sourceProvider !== selected.provider) {
                    warnings.push(`Provider thay đổi ${sourceProvider} → ${selected.provider}; không thể exact replay.`);
                }
                if (this.replaySourceEnvelope?.transport && this.replaySourceEnvelope.transport !== 'interactive') {
                    warnings.push(`Source transport ${this.replaySourceEnvelope.transport}; Replay thực thi interactive.`);
                }
                const supported = selected.supported_parameters || [];
                Object.entries(this.replaySourceEnvelope?.parameters || {}).forEach(([key, parameter]) => {
                    if (parameter?.sent === true && !supported.includes(key)) warnings.push(`Model đích không hỗ trợ ${key}.`);
                });
                return warnings;
            },
            async runReplay() {
                if (this.replayBusy || !this.replayModelId || !this.replayPrompt) return;
                if (!window.confirm(@js(__('Lượt test này sẽ gọi AI thật với đúng model đã chọn. Tiếp tục?')))) return;
                this.replayBusy = true;
                try {
                    this.replayResult = await $wire.executePromptReplay(
                        Number(this.drawerPromptResultId),
                        this.replayPrompt,
                        Number(this.replayModelId),
                        {
                            mode: this.replayEnvelopeMode,
                            output_tokens: this.replayOutputTokens === '' ? null : Number(this.replayOutputTokens),
                            temperature: this.replayTemperature === '' ? null : Number(this.replayTemperature),
                            reasoning_effort: this.replayReasoningEffort || null,
                            reasoning_budget: this.replayReasoningBudget === '' ? null : Number(this.replayReasoningBudget),
                        },
                    );
                    this.replayHistory = await $wire.loadPromptReplayHistory(Number(this.drawerPromptResultId));
                } catch (error) {
                    this.replayResult = { success: false, message: error?.message ?? @js(__('Không thể chạy Prompt Replay.')) };
                } finally {
                    this.replayBusy = false;
                }
            },
            closeDrawer() {
                this.drawerOpen = false;
                this.destroyViewers();
            },
            renderViewers() {
                if (typeof window.createCodeViewer !== 'function') {
                    setTimeout(() => {
                        if (this.drawerOpen) {
                            this.renderViewers();
                        }
                    }, 50);
                    return;
                }
                const promptVal = this.drawerPrompt || @js(__('No more prompt data.'));
                const resultVal = this.drawerResult || @js(__('No results saved.'));

                if (this.promptViewer) {
                    this.promptViewer.setValue(promptVal);
                } else if (this.$refs.promptSurface) {
                    this.promptViewer = window.createCodeViewer({
                        parent: this.$refs.promptSurface,
                        value: promptVal,
                        language: 'markdown',
                        wrap: true,
                    });
                }

                if (this.resultViewer) {
                    this.resultViewer.setValue(resultVal, 'auto');
                } else if (this.$refs.resultSurface) {
                    this.resultViewer = window.createCodeViewer({
                        parent: this.$refs.resultSurface,
                        value: resultVal,
                        language: 'auto',
                        wrap: true,
                    });
                }
            },
            destroyViewers() {
                if (this.promptViewer) {
                    this.promptViewer.destroy();
                    this.promptViewer = null;
                }
                if (this.resultViewer) {
                    this.resultViewer.destroy();
                    this.resultViewer = null;
                }
                if (this.$refs.promptSurface) this.$refs.promptSurface.innerHTML = '';
                if (this.$refs.resultSurface) this.$refs.resultSurface.innerHTML = '';
            },
            openPromptSearch() {
                this.promptViewer?.openSearch?.();
            },
            openResultSearch() {
                this.resultViewer?.openSearch?.();
            },
            init() {
                this.$cleanup(() => {
                    this.destroyViewers();
                });
            },
            async copyText(text) {
                if (!text) return;
                try {
                    await navigator.clipboard.writeText(text);
                } catch (_e) {
                    const input = document.createElement('textarea');
                    input.value = text;
                    input.style.position = 'fixed';
                    input.style.opacity = '0';
                    document.body.appendChild(input);
                    input.select();
                    document.execCommand('copy');
                    input.remove();
                }
            }
        }"
        x-on:close-ai-history-drawer.window="closeDrawer()"
        x-on:execution-history-preview.window="openRawAiCall($event.detail?.ref)"
        x-on:keydown.escape.window="if (replayOpen) replayOpen = false; else if (drawerOpen) closeDrawer()"
    >
        <nav class="mb-4 flex gap-2 border-b border-gray-200 dark:border-gray-700">
            <button
                type="button"
                class="px-4 py-2 text-sm font-medium {{ $activeTab === 'ai_calls' ? 'border-b-2 border-primary-600 text-primary-600' : 'text-gray-500' }}"
                wire:click="setActiveTab('ai_calls')"
            >
                {{ __('seo-content-ai::filament.article_ai_history.tab_ai_calls') }}
            </button>
            <button
                type="button"
                class="px-4 py-2 text-sm font-medium {{ $activeTab === 'workflow' ? 'border-b-2 border-primary-600 text-primary-600' : 'text-gray-500' }}"
                wire:click="setActiveTab('workflow')"
            >
                {{ __('seo-content-ai::filament.article_ai_history.tab_workflow') }}
            </button>
        </nav>

        @if ($activeTab === 'workflow')
            <section class="seo-execution-history-workspace">
                <div
                    id="article-execution-history-root"
                    class="seo-execution-history-workflow-shell"
                    data-props='@json($executionHistoryProps)'
                    wire:ignore
                    x-data
                    x-init="$nextTick(() => { if (typeof window.mountArticleExecutionHistory === 'function') window.mountArticleExecutionHistory($el); })"
                ></div>
            </section>
        @else
        <section class="seo-run-history-summary">
            <div>
                <p class="seo-run-history-summary__eyebrow">ARTICLE #{{ $articleId }}</p>
                <h2 class="seo-run-history-summary__title">
                    {{ $articleTitle !== '' ? $articleTitle : __('Article') }}
                </h2>
                <p class="seo-run-history-summary__description">
                    {{ __('seo-content-ai::filament.article_ai_history.page_description') }}
                </p>
            </div>

            @if ($articleEditUrl !== null)
                <x-filament::button
                    tag="a"
                    :href="$articleEditUrl"
                    icon="heroicon-o-pencil-square"
                    target="_blank"
                >
                    {{ __('seo-content-ai::filament.article_ai_history.back_to_article') }}
                </x-filament::button>
            @endif
        </section>

        <section class="seo-run-history-filters mb-4 flex flex-wrap items-end gap-3 rounded-xl border border-gray-200 bg-white p-4 dark:border-gray-700 dark:bg-gray-900">
            <div class="min-w-[10rem]">
                <label class="mb-1 block text-xs font-medium text-gray-500">{{ __('seo-content-ai::filament.article_ai_history.filter_type') }}</label>
                <x-select wire:model.live="filterType" class="w-full">
                    <option value="all">{{ __('seo-content-ai::filament.article_ai_history.type_all') }}</option>
                    <option value="outline">{{ __('seo-content-ai::filament.article_ai_history.type_outline') }}</option>
                    <option value="content">{{ __('seo-content-ai::filament.article_ai_history.type_content') }}</option>
                    <option value="invalid">{{ __('seo-content-ai::filament.article_ai_history.type_invalid') }}</option>
                    <option value="other">{{ __('seo-content-ai::filament.article_ai_history.type_other') }}</option>
                </x-select>
            </div>
            <div class="min-w-[10rem]">
                <label class="mb-1 block text-xs font-medium text-gray-500">{{ __('seo-content-ai::filament.article_ai_history.filter_status') }}</label>
                <x-select wire:model.live="filterStatus" class="w-full">
                    <option value="all">{{ __('seo-content-ai::filament.article_ai_history.status_all') }}</option>
                    <option value="success">{{ __('seo-content-ai::filament.article_ai_history.status_success') }}</option>
                    <option value="error">{{ __('seo-content-ai::filament.article_ai_history.status_error') }}</option>
                    <option value="skipped">{{ __('seo-content-ai::filament.article_ai_history.status_skipped') }}</option>
                    <option value="applied">{{ __('seo-content-ai::filament.article_ai_history.status_applied') }}</option>
                    <option value="unapplied">{{ __('seo-content-ai::filament.article_ai_history.status_unapplied') }}</option>
                    <option value="deleted">{{ __('seo-content-ai::filament.article_ai_history.status_deleted') }}</option>
                </x-select>
            </div>
            <button
                type="button"
                class="fi-btn fi-btn-color-gray fi-btn-size-sm rounded-lg px-3 py-2 text-sm"
                wire:click="clearFilters"
                wire:loading.attr="disabled"
                wire:target="clearFilters"
            >
                {{ __('seo-content-ai::filament.article_ai_history.clear_filters') }}
            </button>

            <button
                type="button"
                class="fi-btn fi-btn-color-gray fi-btn-size-sm rounded-lg px-3 py-2 text-sm {{ $this->latestOnly ? 'ring-2 ring-primary-500' : '' }}"
                wire:click="toggleLatestOnly"
            >
                Latest only
            </button>

            @if ($selectedCount > 0)
                <div class="ml-auto flex flex-wrap items-center gap-2">
                    <span class="text-sm text-gray-500">{{ $selectedCount }} {{ __('seo-content-ai::filament.article_ai_history.selected') }}</span>
                    <button
                        type="button"
                        class="fi-btn fi-btn-color-danger fi-btn-size-sm rounded-lg px-3 py-2 text-sm"
                        wire:click="bulkDeleteSelected(false)"
                        wire:confirm="{{ __('seo-content-ai::filament.article_ai_history.bulk_delete_confirm') }}"
                        wire:loading.attr="disabled"
                        wire:target="bulkDeleteSelected"
                    >
                        <span wire:loading.remove wire:target="bulkDeleteSelected">{{ __('seo-content-ai::filament.article_ai_history.bulk_delete') }}</span>
                        <span wire:loading wire:target="bulkDeleteSelected" class="inline-flex items-center gap-1">
                            <svg class="h-4 w-4 animate-spin" viewBox="0 0 24 24" fill="none"><circle class="opacity-25" cx="12" cy="12" r="10" stroke="currentColor" stroke-width="4"/><path class="opacity-75" fill="currentColor" d="M4 12a8 8 0 018-8v4a4 4 0 00-4 4H4z"/></svg>
                        </span>
                    </button>
                    <button type="button" class="text-sm text-gray-500 underline" wire:click="clearSelection">
                        {{ __('seo-content-ai::filament.article_ai_history.clear_selection') }}
                    </button>
                </div>
            @endif
        </section>

        @if ($hasPendingConfirm)
            <section class="mb-4 rounded-xl border border-amber-300 bg-amber-50 p-4 dark:border-amber-700 dark:bg-amber-950/40">
                <p class="mb-3 text-sm text-amber-900 dark:text-amber-100">
                    {{ __('seo-content-ai::filament.article_ai_history.pending_confirm_banner') }}
                </p>
                <div class="flex flex-wrap gap-2">
                    <button
                        type="button"
                        class="fi-btn fi-btn-color-warning fi-btn-size-sm rounded-lg px-3 py-2 text-sm"
                        wire:click="confirmPendingAction"
                        wire:loading.attr="disabled"
                        wire:target="confirmPendingAction"
                    >
                        {{ __('seo-content-ai::filament.article_ai_history.continue') }}
                    </button>
                    <button
                        type="button"
                        class="fi-btn fi-btn-color-gray fi-btn-size-sm rounded-lg px-3 py-2 text-sm"
                        wire:click="cancelPendingConfirm"
                    >
                        {{ __('seo-content-ai::filament.article_ai_history.cancel') }}
                    </button>
                </div>
            </section>
        @endif

        @forelse ($groups as $group)
            @php
                $promptKey = trim((string) ($group['prompt_key'] ?? ''));
                $groupTitle = trim((string) ($group['title'] ?? $promptKey));
                $groupStage = trim((string) ($group['stage'] ?? ''));
                $ranAt = $group['ran_at'] ?? $group['latest_ran_at'] ?? null;
                $prompts = is_array($group['prompts'] ?? null) ? $group['prompts'] : [];
                $latestModel = trim((string) ($group['latest_model'] ?? ''));
                $latestCategory = strtoupper(trim((string) ($group['latest_failure_category'] ?? '')));
                $latestStatus = strtoupper(trim((string) ($group['latest_status'] ?? '')));
            @endphp

            <section class="seo-run-history-group" x-data="{ groupOpen: true }">
                <header class="seo-run-history-group__header cursor-pointer" x-on:click="groupOpen = ! groupOpen">
                    <div>
                        <p class="seo-run-history-group__eyebrow">
                            @if ($promptKey !== '')
                                {{ $promptKey }}
                            @else
                                {{ __('seo-content-ai::filament.article_ai_history.orphan_group') }}
                            @endif
                            @if ($groupStage !== '' && $groupStage !== $promptKey)
                                · Stage: {{ $groupStage }}
                            @endif
                        </p>
                        <h2 class="seo-run-history-group__title">
                            {{ $groupTitle !== '' ? $groupTitle : $promptKey }}
                            <span class="text-sm font-normal text-gray-500">
                                · {{ count($prompts) }} {{ __('seo-content-ai::filament.article_ai_history.step_count_label') }}
                            </span>
                        </h2>
                        @if ($latestModel !== '')
                            <p class="mt-1 text-xs text-gray-500">Latest: {{ $latestModel }}
                                @if ($latestCategory !== '')
                                    · {{ $latestCategory }}
                                @elseif ($latestStatus !== '')
                                    · {{ $latestStatus }}
                                @endif
                            </p>
                        @endif
                    </div>

                    <div class="seo-run-history-group__meta">
                        @php
                            $groupDateLabel = \Omnichannel\Addons\Content\Support\ArticleAiHistoryCardPresenter::groupDateLabel($ranAt);
                            $groupTime = null;
                            if ($ranAt instanceof \DateTimeInterface) {
                                $groupTime = $ranAt->format('H:i');
                            } elseif (is_string($ranAt) && trim($ranAt) !== '') {
                                try { $groupTime = (new \DateTimeImmutable(trim($ranAt)))->format('H:i'); } catch (\Throwable) {}
                            }
                        @endphp
                        @if ($groupTime)
                            <span>{{ $groupTime }}</span>
                        @endif
                        @if ($groupDateLabel)
                            <span>{{ $groupDateLabel }}</span>
                        @endif
                    </div>
                </header>

                <div class="seo-run-history-items" x-show="groupOpen" x-cloak>
                    @foreach ($prompts as $index => $promptItem)
                        @php
                            $artifactRef = trim((string) ($promptItem['artifact_ref'] ?? ''));
                            $promptType = trim((string) ($promptItem['type'] ?? 'Prompt AI'));
                            $status = trim((string) ($promptItem['status'] ?? ''));
                            $hookKey = trim((string) ($promptItem['canonical_prompt_key'] ?? $promptItem['hook_key'] ?? $promptItem['execution_role'] ?? ''));
                            $stageLabel = trim((string) ($promptItem['stage'] ?? $hookKey));
                            $artifactType = trim((string) ($promptItem['artifact_type'] ?? ''));
                            $promptText = '';
                            $resultText = '';
                            $normalized = trim((string) ($promptItem['normalized_artifact'] ?? ''));
                            $canApplyOutline = (bool) ($promptItem['can_apply_outline'] ?? false);
                            $canApplyContent = (bool) ($promptItem['can_apply_content'] ?? false);
                            $isDeleted = (bool) ($promptItem['is_deleted'] ?? false);
                            $applyCount = (int) ($promptItem['apply_count'] ?? 0);
                            $appliedLabel = trim((string) ($promptItem['applied_label'] ?? ''));
                            $executionType = trim((string) ($promptItem['execution_type'] ?? ''));
                            $model = trim((string) ($promptItem['model_display'] ?? $promptItem['model'] ?? $promptItem['render_model'] ?? ''));
                            $isFreeCandidate = array_key_exists('is_free_candidate', $promptItem)
                                ? (is_bool($promptItem['is_free_candidate']) ? $promptItem['is_free_candidate'] : null)
                                : null;
                            $modelCompact = \Omnichannel\Addons\Content\Support\ArticleAiHistoryCardPresenter::compactModel(
                                $model,
                                $isFreeCandidate,
                            );
                            $strategyResolved = strtolower(trim((string) (
                                $promptItem['pass_mode']
                                ?? $promptItem['generation_shape']
                                ?? $promptItem['strategy_resolved']
                                ?? $promptItem['generation_strategy']
                                ?? ''
                            )));
                            if ($strategyResolved === 'sectioned_free' || $strategyResolved === 'sectioned') {
                                $strategyResolved = 'multiple_pass';
                            }
                            $showStrategyTag = in_array($strategyResolved, ['single_pass', 'multiple_pass', 'sectioned'], true);
                            $tierTag = null;
                            $providerCostFlag = $promptItem['primary_is_free'] ?? $promptItem['is_free_candidate'] ?? null;
                            if (is_bool($providerCostFlag)) {
                                $isFree = $providerCostFlag;
                                $tierTag = $isFree ? 'free' : 'paid';
                            }
                            $strategySource = trim((string) ($promptItem['strategy_source'] ?? ''));
                            $strategyOverrideLabel = trim((string) ($promptItem['strategy_override_label'] ?? ''));
                            $ranAtItem = $promptItem['ran_at'] ?? null;
                            $attempt = $promptItem['attempt'] ?? null;
                            $attemptMeta = \Omnichannel\Addons\Content\Support\ArticleAiHistoryCardPresenter::attemptMeta(
                                $attempt,
                                $ranAtItem,
                                $executionType !== '' ? $executionType : null,
                            );
                            $wordCountLabel = \Omnichannel\Addons\Content\Support\ArticleAiHistoryCardPresenter::wordCountLabel(
                                $promptItem['actual_word_count'] ?? null,
                            );
                            $isFailed = in_array($status, ['failed', 'error'], true);
                            $failureCategory = strtoupper(trim((string) ($promptItem['failure_category'] ?? '')));
                            $errorMessage = $isFailed
                                ? \Omnichannel\Addons\Content\Support\PromptAiCallErrorNormalizer::display(
                                    $promptItem['failure_summary'] ?? $promptItem['message'] ?? null
                                )
                                : null;
                            $lengthValidation = strtolower(trim((string) ($promptItem['length_validation_result'] ?? '')));
                            $errorCode = ($isFailed && $lengthValidation === 'truncated') ? 'OUTPUT_TRUNCATED' : null;
                            if ($errorCode !== null && is_string($errorMessage) && str_contains(strtoupper($errorMessage), 'OUTPUT_TRUNCATED')) {
                                $errorCode = null;
                            }
                            $selected = in_array($artifactRef, $this->selectedRefs, true);
                            $metaParts = array_values(array_filter([
                                $attemptMeta['attempt_label'],
                                $attemptMeta['time_label'],
                            ]));
                            $metaLine = implode(' · ', $metaParts);
                            $routingAttempts = is_array($promptItem['routing_attempts'] ?? null) ? $promptItem['routing_attempts'] : [];
                            $versionLabel = trim((string) ($promptItem['prompt_version_label'] ?? ''));
                            $apiAttemptCount = (int) ($promptItem['api_attempt_count'] ?? 0);
                            $minWords = $promptItem['minimum_acceptable_words'] ?? null;
                            $actualWords = $promptItem['actual_word_count'] ?? null;
                            $validationContract = trim((string) ($promptItem['validation_contract'] ?? ''));
                            $validatorsApplied = is_array($promptItem['validators_applied'] ?? null) ? $promptItem['validators_applied'] : [];
                            $runId = (int) ($promptItem['run_id'] ?? 0);
                            $runMeta = implode(' · ', array_values(array_filter([
                                trim((string) ($promptItem['project_name'] ?? '')),
                                $runId > 0 ? 'Run #'.$runId : null,
                            ])));
                        @endphp

                        <div class="seo-run-history-item">
                            <div class="seo-run-history-item__row">
                                @if ($artifactRef !== '' && ! $isDeleted)
                                    <input
                                        type="checkbox"
                                        class="seo-run-history-item__check"
                                        @checked($selected)
                                        wire:click="toggleSelect({{ \Illuminate\Support\Js::from($artifactRef) }})"
                                    />
                                @endif
                                <div class="seo-run-history-item__toggle flex-1 pointer-events-none">
                                    <div class="seo-run-history-item__identity">
                                        <span class="seo-run-history-item__index">{{ $index + 1 }}</span>
                                        <div class="seo-run-history-item__copy min-w-0 flex-1">
                                            <div class="seo-run-history-item__title-row">
                                                <span class="seo-run-history-item__type">{{ $promptType }}</span>
                                                @if ($versionLabel !== '')
                                                    <span class="seo-run-history-item__tag ml-2">Version {{ $versionLabel }}</span>
                                                @endif
                                            </div>
                                            @if ($hookKey !== '')
                                                <p class="text-xs text-gray-500">{{ $hookKey }}
                                                    @if ($stageLabel !== '' && $stageLabel !== $hookKey)
                                                        · Stage: {{ $stageLabel }}
                                                    @endif
                                                    @if ($runMeta !== '')
                                                        · {{ $runMeta }}
                                                    @endif
                                                </p>
                                            @endif

                                            @if ($attemptMeta['time_label'] || $failureCategory !== '')
                                                <p class="seo-run-history-item__meta">
                                                    @if ($attemptMeta['time_label'])
                                                        <span>{{ $attemptMeta['time_label'] }}</span>
                                                    @endif
                                                    @if ($failureCategory !== '')
                                                        <span class="font-semibold">· {{ $failureCategory }}</span>
                                                    @endif
                                                </p>
                                            @endif

                                            @if ($attemptMeta['is_retry'] || $metaLine !== '')
                                                <p class="seo-run-history-item__meta">
                                                    @if ($attemptMeta['is_retry'])
                                                        <span class="seo-run-history-item__tag">Retry</span>
                                                    @endif
                                                    @if ($metaLine !== '')
                                                        <span>{{ $metaLine }}</span>
                                                    @endif
                                                </p>
                                            @endif

                                            @if ($showStrategyTag)
                                                @php
                                                    $shapeDecisionProvider = trim((string) ($promptItem['shape_decision_provider'] ?? ''));
                                                    $shapeDecisionModel = trim((string) ($promptItem['shape_decision_logical_model'] ?? $promptItem['primary_model'] ?? ''));
                                                    $shapeDecisionConn = trim((string) ($promptItem['shape_decision_connection_name'] ?? ''));
                                                    $shapeDecisionCost = strtoupper(trim((string) ($promptItem['shape_decision_cost_class'] ?? '')));
                                                    $shapeLabel = $strategyResolved === 'multiple_pass' ? 'SPLIT' : (
                                                        $strategyResolved === 'single_pass' ? 'SINGLE' : strtoupper($strategyResolved)
                                                    );
                                                    $shapeSource = trim((string) ($promptItem['generation_shape_source'] ?? $strategySource));
                                                    $requestedMode = trim((string) ($promptItem['requested_generation_mode'] ?? ''));
                                                    $effectivePolicy = trim((string) ($promptItem['effective_cost_policy'] ?? ''));
                                                    $decisionRoute = trim(implode(' / ', array_values(array_filter([
                                                        $shapeDecisionConn !== '' ? $shapeDecisionConn : $shapeDecisionProvider,
                                                        $shapeDecisionModel,
                                                    ]))));
                                                @endphp
                                                <p class="seo-run-history-item__meta">
                                                    <span class="seo-run-history-item__tag">{{ $strategyResolved }}</span>
                                                    @if ($tierTag !== null)
                                                        <span class="seo-run-history-item__tag">{{ $tierTag }}</span>
                                                    @endif
                                                </p>
                                                <p class="seo-run-history-item__meta" title="Execution shape provenance">
                                                    Shape: {{ $shapeLabel }}
                                                    · Source: {{ $shapeSource }}
                                                    @if ($decisionRoute !== '')
                                                        · Decision route: {{ $decisionRoute }}
                                                    @endif
                                                    @if ($shapeDecisionCost !== '')
                                                        · Cost: {{ $shapeDecisionCost }}
                                                    @endif
                                                </p>
                                                @if ($requestedMode !== '' || $effectivePolicy !== '' || $tierTag !== null)
                                                    <p class="seo-run-history-item__meta">
                                                        @if ($requestedMode !== '')
                                                            Requested mode: {{ strtoupper($requestedMode) }}
                                                        @endif
                                                        @if ($effectivePolicy !== '')
                                                            · Effective policy: {{ strtoupper($effectivePolicy) }}
                                                        @endif
                                                        @if ($tierTag !== null)
                                                            · Provider cost: {{ strtoupper($tierTag) }}
                                                        @endif
                                                    </p>
                                                @endif
                                            @endif

                                            @if ($modelCompact !== '')
                                                <p class="seo-run-history-item__model" title="{{ $model }}">{{ $modelCompact }}</p>
                                            @endif

                                            @if (! $isFailed && $wordCountLabel !== null)
                                                <p class="seo-run-history-item__meta">{{ $wordCountLabel }}</p>
                                            @endif
                                            @if (! $isFailed && in_array($lengthValidation, ['accepted_with_warning', 'success_with_warning'], true))
                                                <p class="seo-run-history-item__meta text-amber-700">
                                                    {{ \Omnichannel\Addons\Content\Support\ArticleGenerationLengthValidator::UI_WARNING }}
                                                    @if (is_numeric($actualWords) && is_numeric($promptItem['target_words'] ?? $promptItem['target_article_length'] ?? null))
                                                        ({{ (int) $actualWords }}/{{ (int) ($promptItem['target_words'] ?? $promptItem['target_article_length']) }} words)
                                                    @endif
                                                </p>
                                            @endif

                                            @if ($applyCount > 0)
                                                <p class="seo-run-history-item__meta">APPLIED · {{ $appliedLabel !== '' ? $appliedLabel : $applyCount }}</p>
                                            @endif

                                            @if ($isDeleted)
                                                <p class="seo-run-history-item__meta">DELETED</p>
                                            @endif
                                        </div>
                                    </div>
                                    @if ($status !== '')
                                        <span class="seo-run-history-item__actions flex flex-col items-end gap-1">
                                            @if ($failureCategory !== '')
                                                <span class="rounded px-1.5 py-0.5 text-[0.65rem] font-bold tracking-wide
                                                    {{ $failureCategory === 'VALIDATION' ? 'bg-amber-100 text-amber-800' : '' }}
                                                    {{ $failureCategory === 'PROVIDER' ? 'bg-orange-100 text-orange-800' : '' }}
                                                    {{ $failureCategory === 'ROUTING' ? 'bg-slate-100 text-slate-700' : '' }}
                                                    {{ $failureCategory === 'SYSTEM' ? 'bg-purple-100 text-purple-800' : '' }}
                                                ">{{ $failureCategory }}</span>
                                            @endif
                                            <span class="seo-run-history-status {{ $isFailed ? 'is-failed' : '' }}">
                                                {{ strtoupper($status) }}
                                            </span>
                                        </span>
                                    @endif
                                </div>
                            </div>

                            @php
                                $previewResult = $normalized !== '' ? $normalized : $resultText;
                                $previewMeta = trim(implode(' · ', array_filter([
                                    filled($promptItem['message'] ?? null) ? (string) $promptItem['message'] : null,
                                    ($promptItem['has_raw_prompt'] ?? false) ? 'RENDERED PROMPT' : null,
                                    ($promptItem['has_raw_output'] ?? false) ? 'RAW OUTPUT' : null,
                                    ($promptItem['has_normalized_artifact'] ?? false) ? 'NORMALIZED ARTIFACT' : null,
                                ])));
                                $drawerTitle = $promptType.($artifactType !== '' ? ' · '.$artifactType : '');
                            @endphp

                            <div class="seo-run-history-item__actions-row">
                                @if (! $isDeleted)
                                    @if ($artifactRef !== '')
                                        <button
                                            type="button"
                                            class="fi-btn fi-btn-color-gray fi-btn-size-sm rounded-lg px-2 py-1 text-xs"
                                            x-on:click="openRawAiCall({{ \Illuminate\Support\Js::from($artifactRef) }})"
                                        >
                                            {{ __('seo-content-ai::filament.article_ai_history.view_prompt') }}
                                        </button>
                                    @endif

                                    @if ($canApplyOutline)
                                        <button
                                            type="button"
                                            class="fi-btn fi-btn-color-primary fi-btn-size-sm rounded-lg px-2 py-1 text-xs"
                                            wire:click="applyOutline({{ \Illuminate\Support\Js::from($artifactRef) }}, false)"
                                            wire:confirm="{{ __('seo-content-ai::filament.article_ai_history.apply_outline_confirm') }}"
                                            wire:loading.attr="disabled"
                                            wire:target="applyOutline"
                                        >
                                            {{ __('seo-content-ai::filament.article_ai_history.apply_outline') }}
                                        </button>
                                    @endif

                                    @if ($canApplyContent)
                                        <button
                                            type="button"
                                            class="fi-btn fi-btn-color-primary fi-btn-size-sm rounded-lg px-2 py-1 text-xs"
                                            wire:click="applyContent({{ \Illuminate\Support\Js::from($artifactRef) }}, false)"
                                            wire:confirm="{{ __('seo-content-ai::filament.article_ai_history.apply_content_confirm') }}"
                                            wire:loading.attr="disabled"
                                            wire:target="applyContent"
                                        >
                                            {{ __('seo-content-ai::filament.article_ai_history.apply_content') }}
                                        </button>
                                    @elseif (filled($promptItem['apply_block_reason'] ?? null) && str_contains($hookKey, 'article.content'))
                                        <button
                                            type="button"
                                            class="fi-btn fi-btn-color-gray fi-btn-size-sm rounded-lg px-2 py-1 text-xs opacity-60 cursor-not-allowed"
                                            disabled
                                            title="{{ $promptItem['apply_block_reason'] }}"
                                        >
                                            {{ __('seo-content-ai::filament.article_ai_history.apply_content') }}
                                        </button>
                                    @endif

                                    <button
                                        type="button"
                                        class="fi-btn fi-btn-color-danger fi-btn-size-sm rounded-lg px-2 py-1 text-xs"
                                        wire:click="deleteArtifact({{ \Illuminate\Support\Js::from($artifactRef) }}, false)"
                                        wire:confirm="{{ __('seo-content-ai::filament.article_ai_history.delete_confirm_q') }}"
                                        wire:loading.attr="disabled"
                                        wire:target="deleteArtifact"
                                    >
                                        {{ __('seo-content-ai::filament.article_ai_history.delete') }}
                                    </button>
                                @endif
                            </div>

                            @php
                                $applyBlockReason = trim((string) ($promptItem['apply_block_reason'] ?? ''));
                                $showApplyBlock = $applyBlockReason !== '' && str_contains($hookKey, 'article.content');
                                $showErrorBanner = $isFailed && ($wordCountLabel !== null || $errorCode !== null || filled($errorMessage) || $failureCategory !== '');
                                $showRouting = $routingAttempts !== [] || $failureCategory === 'ROUTING' || $failureCategory === 'VALIDATION';
                                $showDebug = $validationContract !== '' || filled($promptItem['correlation_id'] ?? null);
                                $physicalAttempts = [];
                                $skippedOnly = true;
                                foreach ($routingAttempts as $attemptRow) {
                                    if (! is_array($attemptRow)) {
                                        continue;
                                    }
                                    $aResult = strtolower((string) ($attemptRow['result'] ?? ''));
                                    $attempted = (bool) ($attemptRow['attempted'] ?? in_array($aResult, ['success', 'failed'], true));
                                    if ($attempted) {
                                        $skippedOnly = false;
                                        $physicalAttempts[] = $attemptRow;
                                    }
                                }
                                $validationFailed = $failureCategory === 'VALIDATION';
                                $lastSuccess = null;
                                foreach (array_reverse($physicalAttempts) as $attemptRow) {
                                    if (strtolower((string) ($attemptRow['result'] ?? '')) === 'success') {
                                        $lastSuccess = $attemptRow;
                                        break;
                                    }
                                }
                            @endphp

                            @if ($showApplyBlock || $showErrorBanner || $showRouting || $showDebug)
                                <div class="seo-run-history-item__notices mx-3 mb-2.5 space-y-1.5">
                                    @if ($showApplyBlock)
                                        <div class="seo-run-history-item__apply-block rounded-lg border border-amber-200 bg-amber-50 px-3 py-2 text-xs leading-snug text-amber-800 dark:border-amber-800 dark:bg-amber-950/50 dark:text-amber-200">
                                            {{ $applyBlockReason }}
                                        </div>
                                    @endif

                                    @if ($showRouting)
                                        <div class="rounded-lg border border-gray-200 bg-white px-3 py-2 text-xs dark:border-gray-700 dark:bg-gray-900/40">
                                            @if ($validationFailed && is_array($lastSuccess))
                                                <p class="font-medium">
                                                    {{ \Omnichannel\Addons\Content\Support\ArticleAiHistoryPromptCentricPresenter::formatAttemptRoute($lastSuccess) }}
                                                </p>
                                                <p class="text-emerald-700 dark:text-emerald-300">PROVIDER SUCCESS</p>
                                                <p class="mt-1 text-gray-500">↓ Validation</p>
                                                @if ($actualWords !== null && $minWords !== null)
                                                    <p class="font-semibold">{{ (int) $actualWords }} / {{ (int) $minWords }} words</p>
                                                @elseif ($wordCountLabel)
                                                    <p class="font-semibold">{{ $wordCountLabel }}</p>
                                                @endif
                                                <p class="font-extrabold tracking-wide text-amber-800">VALIDATION FAILED</p>
                                                @if (filled($errorMessage))
                                                    <p class="mt-1 text-rose-800">{{ $errorMessage }}</p>
                                                @endif
                                            @elseif ($physicalAttempts !== [])
                                                <ol class="space-y-1 pl-0">
                                                    @foreach ($physicalAttempts as $seq => $attemptRow)
                                                        @php
                                                            $ar = is_array($attemptRow) ? $attemptRow : [];
                                                            $aResult = strtolower((string) ($ar['result'] ?? ''));
                                                            $aModel = \Omnichannel\Addons\Content\Support\ArticleAiHistoryPromptCentricPresenter::formatAttemptRoute($ar);
                                                            $aHttp = $ar['http_status'] ?? null;
                                                            $aFail = $ar['failure_code'] ?? $ar['failure_class'] ?? $ar['failure_category'] ?? null;
                                                        @endphp
                                                        <li class="list-none">
                                                            #{{ $seq + 1 }} {{ $aModel }}
                                                            @if ($aHttp) · {{ $aHttp }} @endif
                                                            @if ($aFail) · {{ strtoupper((string) $aFail) }} @endif
                                                            @if ($aResult === 'success') · PROVIDER SUCCESS @endif
                                                        </li>
                                                    @endforeach
                                                </ol>
                                            @else
                                                <p class="font-medium">No model attempted</p>
                                                @php
                                                    $skipReason = '';
                                                    foreach ($routingAttempts as $attemptRow) {
                                                        if (is_array($attemptRow) && trim((string) ($attemptRow['skip_reason'] ?? '')) !== '') {
                                                            $skipReason = trim((string) $attemptRow['skip_reason']);
                                                            break;
                                                        }
                                                    }
                                                @endphp
                                                @if ($skipReason !== '')
                                                    <p class="mt-1 text-gray-600">Reason: {{ $skipReason }}</p>
                                                @else
                                                    <p class="mt-1 text-gray-600">Reason: All eligible candidates blocked by policy/health</p>
                                                @endif
                                            @endif
                                            <p class="mt-2 text-gray-500">{{ $apiAttemptCount }} API attempt{{ $apiAttemptCount === 1 ? '' : 's' }}</p>
                                        </div>
                                    @endif

                                    @if ($showErrorBanner && ! $validationFailed)
                                        <div class="seo-run-history-item__error-banner rounded-lg border border-red-200 bg-red-50 px-3 py-2.5 dark:border-red-900 dark:bg-red-950/60">
                                            @if ($failureCategory !== '')
                                                <p class="m-0 mb-1 text-[0.6875rem] font-extrabold tracking-wide text-red-700 dark:text-red-300">{{ $failureCategory }}</p>
                                            @endif
                                            @if ($errorCode !== null && $failureCategory !== 'VALIDATION')
                                                <p class="seo-run-history-item__error-code m-0 text-[0.6875rem] font-extrabold tracking-wide text-red-700 dark:text-red-300">{{ $errorCode }}</p>
                                            @endif
                                            @if (filled($errorMessage))
                                                <p class="seo-run-history-item__error-msg mt-1 break-words text-xs leading-snug text-rose-800 dark:text-red-200">{{ $errorMessage }}</p>
                                            @endif
                                        </div>
                                    @endif

                                    @if ($showDebug)
                                        <details class="rounded-lg border border-gray-200 bg-gray-50 px-3 py-2 text-xs dark:border-gray-700 dark:bg-gray-900/40">
                                            <summary class="cursor-pointer font-semibold text-gray-700 dark:text-gray-200">Debug details</summary>
                                            @if ($promptItem['routing_mode'] ?? null)
                                                <p class="mt-2 text-gray-600">Routing mode: {{ $promptItem['routing_mode'] }}</p>
                                            @endif
                                            @if ($promptItem['correlation_id'] ?? null)
                                                <p class="text-gray-600">Correlation: {{ $promptItem['correlation_id'] }}</p>
                                            @endif
                                            @if ($validationContract !== '')
                                                <p class="mt-2 font-medium">Validation contract: {{ $validationContract }}</p>
                                                @if ($validatorsApplied !== [])
                                                    <ul class="mt-1 list-disc pl-4 text-gray-600">
                                                        @foreach ($validatorsApplied as $validator)
                                                            <li>{{ $validator }}</li>
                                                        @endforeach
                                                    </ul>
                                                @endif
                                            @endif
                                        </details>
                                    @endif
                                </div>
                            @endif

                            @php
                                $historyChildren = is_array($promptItem['children'] ?? null) ? $promptItem['children'] : [];
                            @endphp
                            @if ($historyChildren !== [])
                                <ul class="seo-run-history-children ml-6 border-l border-gray-200 pl-3 dark:border-gray-700">
                                    @foreach ($historyChildren as $childItem)
                                        @php
                                            $childRef = trim((string) ($childItem['artifact_ref'] ?? ''));
                                            $childName = trim((string) ($childItem['prompt_name'] ?? $childItem['type'] ?? 'Child'));
                                            $childStatus = trim((string) ($childItem['status'] ?? ''));
                                            $childRole = trim((string) ($childItem['history_role'] ?? ''));
                                            $childAiCall = array_key_exists('ai_call', $childItem)
                                                ? (bool) $childItem['ai_call']
                                                : $childRole === 'provider_call';
                                            $childType = trim((string) ($childItem['type'] ?? ($childAiCall ? 'Prompt AI' : 'Step')));
                                            $childAttempts = is_array($childItem['attempts'] ?? null) ? $childItem['attempts'] : [];
                                        @endphp
                                        <li class="seo-run-history-item seo-run-history-item--child py-2">
                                            <div class="seo-run-history-item__row">
                                                <div class="seo-run-history-item__copy min-w-0 flex-1">
                                                    <div class="seo-run-history-item__title-row">
                                                        <span class="seo-run-history-item__type">{{ $childType }}</span>
                                                        @if ($childRole !== '')
                                                            <span class="seo-run-history-item__tag ml-2">{{ $childRole }}</span>
                                                        @endif
                                                        @if (! $childAiCall)
                                                            <span class="seo-run-history-item__tag ml-2">not AI call</span>
                                                        @endif
                                                    </div>
                                                    <p class="text-sm font-medium text-gray-800 dark:text-gray-100">{{ $childName }}</p>
                                                </div>
                                                @if ($childStatus !== '')
                                                    <span class="seo-run-history-status text-[0.65rem]">{{ strtoupper($childStatus) }}</span>
                                                @endif
                                            </div>
                                            @if ($childAttempts !== [])
                                                <ul class="mt-1 space-y-1 border-l border-dashed border-gray-300 pl-3 text-xs dark:border-gray-600 p-4">
                                                    @foreach ($childAttempts as $attemptItem)
                                                        @php
                                                            $attemptRef = trim((string) ($attemptItem['artifact_ref'] ?? ''));
                                                            $attemptName = trim((string) ($attemptItem['prompt_name'] ?? 'Attempt'));
                                                            $attemptStatus = trim((string) ($attemptItem['status'] ?? ''));
                                                            $attemptModel = trim((string) ($attemptItem['model'] ?? $attemptItem['actual_provider_model'] ?? ''));
                                                        @endphp
                                                        <li class="flex flex-wrap items-center gap-2">
                                                            <span class="font-medium">{{ $attemptName }}</span>
                                                            @if ($attemptStatus !== '')
                                                                <span class="uppercase tracking-wide text-gray-500">{{ $attemptStatus }}</span>
                                                            @endif
                                                            @if ($attemptModel !== '')
                                                                <span class="text-gray-500">{{ $attemptModel }}</span>
                                                            @endif
                                                            @if ($attemptRef !== '')
                                                                <button
                                                                    type="button"
                                                                    class="text-indigo-600 hover:underline dark:text-indigo-400"
                                                                    x-on:click="openRawAiCall({{ \Illuminate\Support\Js::from($attemptRef) }})"
                                                                >View</button>
                                                            @endif
                                                        </li>
                                                    @endforeach
                                                </ul>
                                            @endif
                                            @if ($childRef !== '' && $childAiCall)
                                                <div class="seo-run-history-item__actions-row mt-1">
                                                    <button
                                                        type="button"
                                                        class="fi-btn fi-btn-color-gray fi-btn-size-sm rounded-lg px-2 py-1 text-xs"
                                                        x-on:click="openRawAiCall({{ \Illuminate\Support\Js::from($childRef) }})"
                                                    >
                                                        {{ __('seo-content-ai::filament.article_ai_history.view_prompt') }}
                                                    </button>
                                                </div>
                                            @endif
                                        </li>
                                    @endforeach
                                </ul>
                            @endif
                        </div>
                    @endforeach
                </div>
            </section>
        @empty
            <section class="seo-run-step-empty">
                {{ __('seo-content-ai::filament.article_ai_history.empty') }}
            </section>
        @endforelse
        @endif

        {{-- Drawer 2 cột: Alpine mở ngay; Prompt | Kết quả như layout cũ --}}
        <div
            x-show="drawerOpen"
            x-cloak
            class="fixed inset-0 z-50 flex justify-end"
            style="display: none;"
        >
            <div class="absolute inset-0 bg-black/40" x-on:click="closeDrawer()"></div>
            <aside class="relative z-10 flex h-full w-full max-w-5xl flex-col bg-white shadow-xl dark:bg-gray-900">
                <header class="flex items-center justify-between gap-3 border-b border-gray-200 px-4 py-3 dark:border-gray-700">
                    <div class="min-w-0">
                        <h3 class="truncate text-sm font-semibold" x-text="drawerTitle"></h3>
                        <p class="truncate text-xs text-gray-500" x-show="drawerMeta" x-text="drawerMeta"></p>
                    </div>
                    <div class="flex shrink-0 items-center gap-2">
                        <button
                            type="button"
                            class="fi-btn fi-btn-color-primary fi-btn-size-sm rounded-lg px-3 py-1.5 text-xs"
                            x-show="drawerPromptResultId && drawerReplayAvailable"
                            x-on:click="openReplay()"
                        >Test lại Prompt</button>
                        <button type="button" class="text-sm px-2" x-on:click="closeDrawer()">✕</button>
                    </div>
                </header>
                <div class="seo-run-history-columns grid flex-1 grid-cols-1 gap-3 overflow-hidden p-4 md:grid-cols-2">
                    <div class="flex min-h-0 flex-col overflow-hidden rounded-lg border border-gray-200 dark:border-gray-700">
                        <div class="flex items-center justify-between border-b border-gray-200 px-3 py-2 text-xs font-semibold dark:border-gray-700">
                            <span>Prompt</span>
                            <div class="flex items-center gap-2">
                                <button type="button" class="underline" x-on:click="openPromptSearch()">Search</button>
                                <button type="button" class="underline" x-on:click="copyText(drawerPrompt)">Copy</button>
                            </div>
                        </div>
                        <div x-ref="promptSurface" class="code-viewer-surface min-h-0 flex-1"></div>
                    </div>
                    <div class="flex min-h-0 flex-col overflow-hidden rounded-lg border border-gray-200 dark:border-gray-700">
                        <div class="flex items-center justify-between border-b border-gray-200 px-3 py-2 text-xs font-semibold dark:border-gray-700">
                            <span>Kết quả</span>
                            <div class="flex items-center gap-2">
                                <button type="button" class="underline" x-on:click="openResultSearch()">Search</button>
                                <button type="button" class="underline" x-on:click="copyText(drawerResult)">Copy</button>
                            </div>
                        </div>
                        <div x-ref="resultSurface" class="code-viewer-surface min-h-0 flex-1"></div>
                    </div>
                </div>
            </aside>
        </div>

        {{-- Prompt Replay is intentionally isolated: no apply/persist-to-article action. --}}
        <div x-show="replayOpen" x-cloak class="fixed inset-0 z-[60] flex items-center justify-center p-4" style="display: none;">
            <div class="absolute inset-0 bg-black/50" x-on:click="if (!replayBusy) replayOpen = false"></div>
            <section class="relative z-10 flex max-h-[92vh] w-full max-w-6xl flex-col overflow-hidden rounded-xl bg-white shadow-2xl dark:bg-gray-900">
                <header class="flex items-center justify-between border-b border-gray-200 px-4 py-3 dark:border-gray-700">
                    <div>
                        <h3 class="text-sm font-semibold">Test lại Prompt</h3>
                        <p class="text-xs text-gray-500">Bản test độc lập; không thay đổi bài viết, Prompt Definition hoặc routing.</p>
                    </div>
                    <button type="button" x-on:click="if (!replayBusy) replayOpen = false">✕</button>
                </header>
                <div class="grid min-h-0 flex-1 grid-cols-1 gap-4 overflow-auto p-4 lg:grid-cols-2">
                    <div class="space-y-3">
                        <label class="block text-xs font-semibold">Provider / model (strict, không fallback)</label>
                        <select x-model="replayModelId" class="w-full rounded-lg border-gray-300 text-sm dark:border-gray-700 dark:bg-gray-950">
                            <option value="">Chọn model</option>
                            <template x-for="modelOption in replayModels" x-bind:key="modelOption.id">
                                <option x-bind:value="modelOption.id" x-text="modelOption.label"></option>
                            </template>
                        </select>
                        <p x-show="replayModelMessage" class="text-xs text-warning-600" x-text="replayModelMessage"></p>
                        <fieldset class="rounded-lg border border-gray-200 p-3 dark:border-gray-700">
                            <legend class="px-1 text-xs font-semibold">Execution Envelope</legend>
                            <div class="flex gap-4 text-xs">
                                <label><input type="radio" x-model="replayEnvelopeMode" value="source"> Source Envelope</label>
                                <label><input type="radio" x-model="replayEnvelopeMode" value="custom"> Custom Envelope</label>
                            </div>
                            <p x-show="replaySourceEnvelopeWarning" class="mt-2 text-xs text-warning-600" x-text="replaySourceEnvelopeWarning"></p>
                            <p x-show="drawerReplayWarning" class="mt-2 text-xs text-warning-600" x-text="drawerReplayWarning"></p>
                            <p x-show="replaySourceEnvelopeExact" class="mt-2 text-xs text-success-600">Source có provider envelope đầy đủ.</p>
                            <template x-for="warning in replayEnvelopeWarnings()"><p class="mt-1 text-xs text-warning-600" x-text="warning"></p></template>
                            <div x-show="replayEnvelopeMode === 'custom'" class="mt-3 grid grid-cols-2 gap-2">
                                <label class="text-xs">Output tokens
                                    <input type="number" min="1" x-model="replayOutputTokens" x-bind:disabled="!replayModelSupports('max_tokens') && !replayModelSupports('max_completion_tokens')" class="mt-1 w-full rounded border-gray-300 text-xs dark:bg-gray-950">
                                </label>
                                <label class="text-xs">Temperature
                                    <input type="number" step="0.1" x-model="replayTemperature" x-bind:disabled="!replayModelSupports('temperature')" class="mt-1 w-full rounded border-gray-300 text-xs dark:bg-gray-950">
                                </label>
                                <label class="text-xs">Reasoning effort
                                    <select x-model="replayReasoningEffort" x-bind:disabled="!replayModelSupports('reasoning_effort') && !replayModelSupports('reasoning')" class="mt-1 w-full rounded border-gray-300 text-xs dark:bg-gray-950">
                                        <option value="">Giữ theo source</option><option value="low">low</option><option value="medium">medium</option><option value="high">high</option>
                                    </select>
                                </label>
                                <label class="text-xs">Reasoning budget
                                    <input type="number" min="0" x-model="replayReasoningBudget" x-bind:disabled="!replayModelSupports('reasoning')" class="mt-1 w-full rounded border-gray-300 text-xs dark:bg-gray-950">
                                </label>
                            </div>
                        </fieldset>
                        <label class="block text-xs font-semibold">Bản sao compiled prompt</label>
                        <textarea x-model="replayPrompt" rows="22" class="w-full rounded-lg border-gray-300 font-mono text-xs dark:border-gray-700 dark:bg-gray-950"></textarea>
                    </div>
                    <div class="space-y-3">
                        <div class="rounded-lg border border-gray-200 p-3 dark:border-gray-700">
                            <p class="mb-2 text-xs font-semibold">Output gốc</p>
                            <pre class="max-h-56 overflow-auto whitespace-pre-wrap text-xs" x-text="drawerResult"></pre>
                        </div>
                        <div class="rounded-lg border border-gray-200 p-3 dark:border-gray-700">
                            <p class="mb-2 text-xs font-semibold">Output test</p>
                            <template x-if="replayResult?.success">
                                <div>
                                    <p class="mb-2 text-xs text-gray-500">
                                        <span x-text="`${replayResult.provider || ''} · ${replayResult.model || ''}`"></span>
                                        · <span x-text="`${replayResult.latency_ms || 0} ms`"></span>
                                        · tokens: <span x-text="JSON.stringify(replayResult.token_usage || {})"></span>
                                    </p>
                                    <pre class="max-h-72 overflow-auto whitespace-pre-wrap text-xs" x-text="replayResult.output"></pre>
                                </div>
                            </template>
                            <template x-if="replayResult && !replayResult.success">
                                <div class="space-y-2 text-xs">
                                    <p class="text-danger-600" x-text="replayResult.message || replayResult.error"></p>
                                    <dl class="grid grid-cols-1 gap-1 text-gray-600 dark:text-gray-300">
                                        <div><dt class="inline font-semibold">Đã chọn:</dt> <dd class="inline" x-text="`${replayResult.selected_model || '—'}${replayResult.selected_connection ? ' · ' + replayResult.selected_connection : ''}`"></dd></div>
                                        <div><dt class="inline font-semibold">Đã thử:</dt> <dd class="inline" x-text="`${replayResult.provider || '—'} · ${replayResult.model || '—'}${replayResult.connection ? ' · ' + replayResult.connection : ''}`"></dd></div>
                                        <div><dt class="inline font-semibold">Lỗi:</dt> <dd class="inline" x-text="`${replayResult.failure_stage || '—'} · ${replayResult.error_code || '—'}${replayResult.http_status ? ' · HTTP ' + replayResult.http_status : ''}`"></dd></div>
                                        <div><dt class="inline font-semibold">Thời gian:</dt> <dd class="inline" x-text="`${replayResult.latency_ms || 0} ms · tokens: ${JSON.stringify(replayResult.token_usage || {})}`"></dd></div>
                                        <div x-show="replayResult.incomplete"><dt class="inline font-semibold">Completeness:</dt> <dd class="inline" x-text="`${replayResult.finish_reason || 'length'} · completion ${replayResult.completion_tokens || replayResult.token_usage?.completion_tokens || 0} · reasoning ${replayResult.reasoning_tokens || replayResult.token_usage?.completion_tokens_details?.reasoning_tokens || 0}`"></dd></div>
                                    </dl>
                                    <pre x-show="replayResult.incomplete && replayResult.output" class="max-h-72 overflow-auto whitespace-pre-wrap text-xs" x-text="replayResult.output"></pre>
                                    <pre x-show="replayResult.raw_output" class="max-h-48 overflow-auto whitespace-pre-wrap text-xs" x-text="replayResult.raw_output"></pre>
                                    <template x-for="difference in (replayResult.envelope?.differences || [])"><p class="text-warning-600" x-text="difference"></p></template>
                                </div>
                            </template>
                            <p x-show="!replayResult" class="text-xs text-gray-500">Chưa thực hiện lượt test.</p>
                        </div>
                        <div class="rounded-lg border border-gray-200 p-3 dark:border-gray-700" x-show="replayHistory.length">
                            <p class="mb-2 text-xs font-semibold">Lịch sử test độc lập</p>
                            <template x-for="item in replayHistory" x-bind:key="item.id">
                                <button type="button" class="mb-1 block w-full rounded border border-gray-100 p-2 text-left text-xs dark:border-gray-800" x-on:click="replayResult = { ...item, success: item.status === 'completed', message: item.error }">
                                    <span x-text="`#${item.id} · ${item.created_at} · ${item.status} · ${item.provider} ${item.model}`"></span>
                                </button>
                            </template>
                        </div>
                    </div>
                </div>
                <footer class="flex justify-end gap-2 border-t border-gray-200 px-4 py-3 dark:border-gray-700">
                    <button type="button" class="fi-btn fi-btn-color-gray rounded-lg px-3 py-2 text-sm" x-on:click="if (!replayBusy) replayOpen = false">Đóng</button>
                    <button type="button" class="fi-btn fi-btn-color-primary rounded-lg px-3 py-2 text-sm" x-bind:disabled="replayBusy || !replayModelId || !replayPrompt" x-on:click="runReplay()">
                        <span x-text="replayBusy ? 'Đang chạy…' : 'Chạy test'"></span>
                    </button>
                </footer>
            </section>
        </div>
    </div>
</x-filament-panels::page>
