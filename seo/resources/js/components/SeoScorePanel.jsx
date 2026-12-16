import React, { useState } from 'react';
import { ChevronDown, ChevronRight, AlertCircle, CheckCircle2 } from 'lucide-react';
import { t } from '@content-addon/utils/i18n.js';
import {
    buildFailedViolationItems,
    buildPassedRuleItems,
    sanitizeViolations,
    scoreFromViolations,
    scoreQualityLabel,
} from '../utils/seoScoreCalculator';
import { resolveSeoViolationAction } from '../utils/seoViolationActions';
import ContextHelpButton from '@content-addon/components/ContextHelpButton.jsx';

const VIOLATION_HELP_CONTEXT = Object.freeze({
    image_ratio_missing: 'article_editor.widget.image_count',
    image_ratio_poor: 'article_editor.widget.image_count',
    image_ratio_low: 'article_editor.widget.image_count',
    image_ratio_suboptimal: 'article_editor.widget.image_count',
    wiki_trust_missing: 'article_editor.widget.external_links',
    'seo.wiki_trust': 'article_editor.widget.external_links',
    featured_snippet_missing: 'article_editor.widget.featured_snippet_table',
    featured_snippet_below_good: 'article_editor.widget.featured_snippet_table',
    featured_snippet_below_excellent: 'article_editor.widget.featured_snippet_table',
});

function helpContextForViolationKey(key) {
    const normalized = String(key || '').trim();
    return VIOLATION_HELP_CONTEXT[normalized] || null;
}

function scoreColor(score) {
    if (score >= 70) return 'text-emerald-600 dark:text-emerald-400';
    if (score >= 50) return 'text-amber-600 dark:text-amber-400';
    return 'text-rose-600 dark:text-rose-400';
}

function scoreBadgeClass(score) {
    if (score >= 70) return 'seo-assistant-score__badge--good';
    if (score >= 50) return 'seo-assistant-score__badge--fair';
    return 'seo-assistant-score__badge--poor';
}

function ViolationActionButton({ item, onViolationAction, canGenerateFaq = true, canGenerateFeaturedSnippet = true }) {
    const action = resolveSeoViolationAction(item.key);
    if (!action || typeof onViolationAction !== 'function') {
        return null;
    }
    if (action.action === 'open-faq-generator' && !canGenerateFaq) {
        return null;
    }
    if (action.action === 'open-featured-snippet-prompt' && !canGenerateFeaturedSnippet) {
        return null;
    }

    return (
        <button
            type="button"
            className="seo-assistant-score__issue-action"
            onClick={() => onViolationAction(action)}
        >
            {t(action.labelKey)}
        </button>
    );
}

export default function SeoScorePanel({
    focusKeyword,
    analysis,
    seoScoringRules = [],
    seoRuleMessages = {},
    loading,
    analyzing,
    stale = false,
    ready = false,
    analyzeError = null,
    onAnalyzeClick,
    onViolationAction,
    onViolationClick,
    canGenerateFaq = true,
    canGenerateFeaturedSnippet = true,
    savedScore = null,
    scoreSource = 'live',
    syncRequired = false,
    unavailableMessage = null,
}) {
    const [passedOpen, setPassedOpen] = useState(true);
    const rules = Array.isArray(seoScoringRules) && seoScoringRules.length > 0
        ? seoScoringRules
        : (Array.isArray(window.__SEO_SCORING_RULES__) ? window.__SEO_SCORING_RULES__ : []);
    const isLoading = loading || analyzing;
    const isReady = ready === true && !isLoading && !syncRequired;

    if (syncRequired) {
        return (
            <div className="seo-score-panel seo-assistant-score seo-assistant-score--unanalyzed">
                <p className="seo-assistant-score__hint">
                    {unavailableMessage || t('content_wp_loading')}
                </p>
            </div>
        );
    }

    if (!isReady && !isLoading) {
        return (
            <div className="seo-score-panel seo-assistant-score seo-assistant-score--unanalyzed">
                <p className="seo-assistant-score__hint">
                    {analyzeError
                        ? t('editor_seo_analyze_failed')
                        : t('editor_seo_unanalyzed')}
                </p>
                <button
                    type="button"
                    className="seo-assistant-score__stale-hint"
                    onClick={onAnalyzeClick}
                >
                    {analyzeError ? t('editor_seo_analyze_retry') : t('editor_seo_update_score')}
                </button>
            </div>
        );
    }

    const metrics = analysis?.metrics ?? {};
    const violations = sanitizeViolations(
        Array.isArray(analysis?.violations) ? analysis.violations : [],
        rules,
        metrics,
    );
    const messages = Object.keys(seoRuleMessages).length > 0 ? seoRuleMessages : (analysis?.messages ?? {});

    const score = scoreFromViolations(violations, rules, metrics);
    const locale = String(document?.documentElement?.lang ?? 'vi').startsWith('en') ? 'en' : 'vi';
    const failedItems = buildFailedViolationItems(violations, rules, messages, metrics, locale);
    const passedItems = buildPassedRuleItems(violations, rules, messages, metrics);
    const quality = scoreQualityLabel(score);
    const saved = savedScore === null || savedScore === undefined ? null : Number(savedScore);
    const showSavedDiff = Number.isFinite(saved) && saved !== score;

    return (
        <div className="seo-score-panel seo-assistant-score">
            <div className="seo-assistant-score__hero">
                <div className={`seo-assistant-score__value ${scoreColor(score)}`}>
                    {isLoading ? '…' : (
                        <>
                            <span className="seo-assistant-score__number">{score}</span>
                            <span className="seo-assistant-score__max">/ 100</span>
                        </>
                    )}
                </div>
                <span className={`seo-assistant-score__badge ${scoreBadgeClass(score)}`}>
                    {isLoading ? t('seo_score_analyzing') : quality}
                </span>
                <ContextHelpButton contextKey="article_editor.widget.live_score" title="Live SEO Score Help" />
            </div>

            <p className="seo-assistant-score__hint">
                {analyzing
                    ? t('editor_seo_analyzing')
                    : analyzeError
                      ? t('editor_seo_analyze_failed')
                      : scoreSource === 'saved'
                        ? t('editor_seo_saved_score_hint')
                        : t('editor_seo_live_score_hint')}
            </p>

            {showSavedDiff && !analyzing ? (
                <p className="seo-assistant-score__saved-diff">
                    {t('editor_seo_saved_score_label')}: {saved}/100
                    {' · '}
                    {t('editor_seo_live_score_label')}: {score}/100
                </p>
            ) : null}

            {analyzeError && !analyzing ? (
                <button
                    type="button"
                    className="seo-assistant-score__stale-hint"
                    onClick={onAnalyzeClick}
                >
                    {t('editor_seo_analyze_retry')}
                </button>
            ) : null}

            {stale && !analyzing && !analyzeError ? (
                <button
                    type="button"
                    className="seo-assistant-score__stale-hint"
                    onClick={onAnalyzeClick}
                >
                    {t('editor_seo_stale')}
                </button>
            ) : null}

            {!analyzing ? (
                <button
                    type="button"
                    className="seo-assistant-score__stale-hint"
                    onClick={onAnalyzeClick}
                >
                    {t('editor_seo_update_score')}
                </button>
            ) : null}

            {focusKeyword ? (
                <p className="seo-assistant-score__keyword">
                    <span className="text-gray-500 dark:text-gray-400">Focus keyword:</span>{' '}
                    <strong className="text-gray-900 dark:text-white">{focusKeyword}</strong>
                    <ContextHelpButton contextKey="article_editor.widget.focus_keyword" title="Focus Keyword Help" />
                </p>
            ) : (
                <p className="seo-assistant-score__keyword seo-assistant-score__keyword--missing">
                    {t('seo_score_missing_focus_keyword')}
                    <ContextHelpButton contextKey="article_editor.widget.focus_keyword" title="Focus Keyword Help" />
                </p>
            )}

            {failedItems.length > 0 ? (
                <ul className="seo-assistant-score__issues">
                    {failedItems.map((item) => (
                        <li
                            key={item.key}
                            className={`seo-assistant-score__issue${typeof onViolationClick === 'function' ? ' is-clickable' : ''}`}
                            title={item.detail || item.label}
                            data-seo-violation-key={item.key}
                            onClick={(event) => {
                                if (typeof onViolationClick !== 'function') {
                                    return;
                                }
                                if (event.target instanceof Element && event.target.closest('button, a')) {
                                    return;
                                }
                                onViolationClick(item.key);
                            }}
                        >
                            <AlertCircle size={14} className="seo-assistant-score__issue-icon" aria-hidden />
                            <span className="seo-assistant-score__issue-label">
                                {item.summary || item.label}
                                {item.detail && item.detail !== item.summary ? (
                                    <span className="seo-assistant-score__issue-detail">{item.detail}</span>
                                ) : null}
                            </span>
                            {helpContextForViolationKey(item.key) ? (
                                <ContextHelpButton
                                    contextKey={helpContextForViolationKey(item.key)}
                                    title="Help"
                                    className="seo-assistant-score__issue-help"
                                />
                            ) : null}
                            <span className="seo-assistant-score__issue-deduction">(-{item.deduction})</span>
                            <ViolationActionButton
                                item={item}
                                onViolationAction={onViolationAction}
                                canGenerateFaq={canGenerateFaq}
                                canGenerateFeaturedSnippet={canGenerateFeaturedSnippet}
                            />
                        </li>
                    ))}
                </ul>
            ) : (
                <p className="seo-assistant-score__all-passed">{t('seo_score_all_passed')}</p>
            )}

            {passedItems.length > 0 ? (
                <div className="seo-assistant-score__passed">
                    <button
                        type="button"
                        className="seo-assistant-score__passed-toggle"
                        aria-expanded={passedOpen}
                        onClick={() => setPassedOpen((open) => !open)}
                    >
                        {passedOpen ? (
                            <ChevronDown size={15} aria-hidden />
                        ) : (
                            <ChevronRight size={15} aria-hidden />
                        )}
                        <span>Passed Checks</span>
                        <span className="seo-assistant-widget__badge">{passedItems.length}</span>
                    </button>
                    {passedOpen ? (
                        <ul className="seo-assistant-score__passed-list">
                            {passedItems.map((item) => (
                                <li key={item.key} className="seo-assistant-score__passed-item">
                                    <span className="seo-assistant-score__passed-icon-wrap" aria-hidden>
                                        <CheckCircle2 size={13} />
                                    </span>
                                    <span className="seo-assistant-score__passed-label">{item.label}</span>
                                </li>
                            ))}
                        </ul>
                    ) : null}
                </div>
            ) : null}
        </div>
    );
}
