import React, { useCallback, useEffect, useMemo, useState } from 'react';
import { Loader2, RotateCcw, Sparkles, X } from 'lucide-react';
import { t } from '@content-addon/utils/i18n.js';

/**
 * Featured snippet prompt flow:
 *  1. idle      — context + [Hủy] [Chạy prompt]
 *  2. generating — loading, no duplicate run, error shown on failure/timeout
 *  3. preview   — preview + [Hủy] [Chạy lại] [Chèn vào bài viết]
 * Generate / re-run only replace the preview. Only "Chèn vào bài viết" mutates the article.
 * Buttons use editor-owned CSS classes (Filament app.css does not ship arbitrary Tailwind colours).
 */
export default function FeaturedSnippetPromptModal({
    open = false,
    canGenerate = false,
    generating = false,
    previewHtml = '',
    context = null,
    onClose,
    onGenerate,
    onConfirmInsert,
}) {
    const [localError, setLocalError] = useState(null);

    useEffect(() => {
        if (!open) {
            setLocalError(null);
            return undefined;
        }
        const onFailed = (event) => {
            const detail = event?.detail != null && typeof event.detail === 'object' ? event.detail : {};
            setLocalError(String(detail.message ?? '').trim() || t('editor_featured_snippet_failed'));
        };
        window.addEventListener('article-featured-snippet-failed', onFailed);

        return () => window.removeEventListener('article-featured-snippet-failed', onFailed);
    }, [open]);

    const outlinePreview = useMemo(() => {
        const raw = String(context?.outline ?? '').trim();
        if (raw === '') {
            return t('featured_snippet_prompt_no_outline');
        }
        return raw.length > 400 ? `${raw.slice(0, 400)}…` : raw;
    }, [context?.outline]);

    const hasPreview = String(previewHtml || '').trim() !== '';

    const handleGenerate = useCallback(() => {
        if (generating) {
            return;
        }
        setLocalError(null);
        if (!canGenerate) {
            setLocalError(t('editor_featured_snippet_no_prompt'));
            return;
        }
        onGenerate?.();
    }, [canGenerate, generating, onGenerate]);

    const handleInsert = useCallback(() => {
        if (!hasPreview || generating) {
            return;
        }
        onConfirmInsert?.();
    }, [generating, hasPreview, onConfirmInsert]);

    if (!open) {
        return null;
    }

    return (
        <div className="seo-fs-prompt-modal" role="dialog" aria-modal="true" aria-labelledby="seo-fs-prompt-title">
            <div className="seo-fs-prompt-modal__backdrop" onClick={onClose} />
            <div className="seo-fs-prompt-modal__panel" data-seo-fs-state={generating ? 'generating' : hasPreview ? 'preview' : 'idle'}>
                <div className="seo-fs-prompt-modal__head">
                    <h2 id="seo-fs-prompt-title">{t('featured_snippet_prompt_title')}</h2>
                    <button type="button" className="seo-fs-prompt-modal__close" onClick={onClose} aria-label={t('close')}>
                        <X size={16} />
                    </button>
                </div>

                <div className="seo-fs-prompt-modal__body space-y-3 text-sm">
                    <p className="text-gray-600 dark:text-gray-300">{t('featured_snippet_prompt_hint')}</p>
                    <dl className="seo-fs-prompt-modal__meta grid gap-2">
                        <div>
                            <dt className="text-xs text-gray-500">{t('featured_snippet_prompt_title_label')}</dt>
                            <dd>{String(context?.title ?? '').trim() || '—'}</dd>
                        </div>
                        <div>
                            <dt className="text-xs text-gray-500">{t('featured_snippet_prompt_keyword_label')}</dt>
                            <dd>{String(context?.focusKeyword ?? '').trim() || '—'}</dd>
                        </div>
                        <div>
                            <dt className="text-xs text-gray-500">{t('featured_snippet_prompt_outline_label')}</dt>
                            <dd className="whitespace-pre-wrap">{outlinePreview}</dd>
                        </div>
                    </dl>

                    {generating ? (
                        <p className="seo-fs-prompt-modal__status" role="status">
                            <Loader2 size={14} className="animate-spin" />
                            {t('featured_snippet_prompt_generating_body')}
                        </p>
                    ) : null}

                    {localError && !generating ? (
                        <p className="seo-fs-prompt-modal__error" role="alert">{localError}</p>
                    ) : null}

                    {hasPreview ? (
                        <div className="seo-fs-prompt-modal__preview rounded border border-gray-200 p-3 dark:border-white/15">
                            <p className="mb-2 text-xs font-medium text-gray-500">{t('featured_snippet_prompt_preview')}</p>
                            <div
                                className="prose prose-sm max-w-none dark:prose-invert"
                                dangerouslySetInnerHTML={{ __html: previewHtml }}
                            />
                        </div>
                    ) : null}
                </div>

                <div className="seo-fs-prompt-modal__actions">
                    <button type="button" className="seo-fs-prompt-modal__btn" onClick={onClose}>
                        {t('cancel')}
                    </button>
                    <button
                        type="button"
                        className={`seo-fs-prompt-modal__btn ${hasPreview ? 'seo-fs-prompt-modal__btn--secondary' : 'seo-fs-prompt-modal__btn--primary'}`}
                        disabled={generating || !canGenerate}
                        onClick={handleGenerate}
                        data-seo-fs-run="1"
                    >
                        {generating
                            ? <Loader2 size={14} className="animate-spin" />
                            : hasPreview ? <RotateCcw size={14} /> : <Sparkles size={14} />}
                        {generating
                            ? t('editor_featured_snippet_generating')
                            : hasPreview ? t('featured_snippet_prompt_rerun') : t('featured_snippet_prompt_run')}
                    </button>
                    {hasPreview ? (
                        <button
                            type="button"
                            className="seo-fs-prompt-modal__btn seo-fs-prompt-modal__btn--primary"
                            disabled={generating}
                            onClick={handleInsert}
                            data-seo-fs-insert="1"
                        >
                            {t('featured_snippet_prompt_insert')}
                        </button>
                    ) : null}
                </div>
            </div>
        </div>
    );
}
