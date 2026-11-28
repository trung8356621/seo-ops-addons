@php
    $modeOptions = \Omnichannel\Addons\AiPrompt\Support\ArticleGenerationModePreference::modeOptions();
    $selectedMode = \Omnichannel\Addons\AiPrompt\Support\ArticleGenerationModePreference::normalizeMode($selectedMode ?? null);
    $selectedModeMeta = $modeOptions[$selectedMode] ?? $modeOptions['auto_cost'];
    $wireModel = $wireModel ?? 'aiCostPolicy';
    $inputId = $inputId ?? 'aiCostPolicy';
@endphp
<div wire:key="shared-generation-mode-{{ $inputId }}-{{ $selectedMode }}" class="flex flex-col gap-1 flex-1 sm:max-w-md">
    <div class="flex items-center gap-2">
        <label for="{{ $inputId }}" class="shrink-0 text-xs font-medium text-gray-700 dark:text-gray-300">Mode:</label>
        <select
            id="{{ $inputId }}"
            wire:model.live="{{ $wireModel }}"
            class="block w-full rounded-lg border-gray-300 py-1.5 px-2.5 text-xs sm:text-sm shadow-sm focus:border-primary-500 focus:ring-primary-500 dark:border-gray-700 dark:bg-gray-800 dark:text-white"
        >
            @foreach ($modeOptions as $modeKey => $modeMeta)
                <option value="{{ $modeKey }}">{{ $modeMeta['label'] }}</option>
            @endforeach
        </select>
    </div>
    <p class="text-[11px] text-gray-500 dark:text-gray-400">
        {{ $selectedModeMeta['description'] }}
    </p>
    @if ($selectedMode === \Omnichannel\Addons\AiPrompt\Support\ArticleGenerationModePreference::MODE_PAID_SINGLE)
        <p class="text-[11px] font-medium text-amber-700 dark:text-amber-300" data-gm-paid-warning="1">
            Cảnh báo: Chế độ Paid Single sử dụng model trả phí và không tự fallback sang Free.
        </p>
    @endif
</div>
