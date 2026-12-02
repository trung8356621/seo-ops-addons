/**
 * Links panel list primitives (moved verbatim from ArticleLinksSidebar.jsx in Task 2B so the sidebar no longer
 * grows; External Link rendering is unchanged).
 */
import React, { useEffect, useRef, useState } from 'react';
import { ChevronDown, ChevronRight, Copy, Link2, Loader2, OctagonAlert, Trash2 } from 'lucide-react';
import { t } from '../../utils/i18n';
import { hasExplicitEditorTextSelection } from '../../utils/editorExplicitSelection';

/**
 * @typedef {{ href?: string, text: string, offset?: number, is_nofollow?: boolean, is_suggestion?: boolean, target_url?: string|null, can_insert?: boolean, keyword_id?: number, occurrence_count?: number }} ExtractedLink
 * @typedef {{ text: string, index: number }} FaqLinkItem
 */

export function LinkAssistantSection({ title, count, collapsed, onToggle, children, sectionKey = '' }) {
    return (
        <div className="seo-link-assistant__section" data-assistant-link-section={sectionKey || undefined}>
            <button
                type="button"
                className="seo-link-assistant__section-toggle"
                aria-expanded={!collapsed}
                onClick={onToggle}
            >
                {collapsed ? <ChevronRight size={15} aria-hidden /> : <ChevronDown size={15} aria-hidden />}
                <span className="seo-link-assistant__section-title">{title}</span>
                {count != null && count !== '' ? (
                    <span className="seo-assistant-widget__badge">{count}</span>
                ) : null}
            </button>
            {!collapsed ? <div className="seo-link-assistant__section-body">{children}</div> : null}
        </div>
    );
}

function keywordLabel(item) {
    const text = String(item?.text ?? '').trim();
    if (text !== '') {
        return text;
    }
    if (item?.href) {
        try {
            const url = new URL(item.href, window.location.origin);
            const path = url.pathname || '/';
            return `Link: ${path}`;
        } catch {
            return `Link: ${item.href}`;
        }
    }
    return '—';
}

function suggestionMetaLabel(item) {
    const source = String(item?.source_label ?? item?.candidate_source ?? item?.source ?? '').trim();
    const relationship = String(item?.relationship ?? item?.bucket ?? '').trim();
    const bits = [];
    if (source) {
        bits.push(source);
    }
    if (relationship === 'cross_domain') {
        bits.push('Cross-domain');
    } else if (relationship === 'internal') {
        bits.push('Internal');
    }
    return bits.join(' · ');
}

function fullTitle(item, hint) {
    const label = keywordLabel(item);
    const parts = [hint, label];
    if (item?.href) {
        parts.push(item.href);
    }
    if (item?.target_url && item.target_url !== item.href) {
        parts.push(t('links_target_url_hint', { url: item.target_url }));
    }
    const meta = suggestionMetaLabel(item);
    if (meta) {
        parts.push(meta);
    }
    if (item?.keyword_type) {
        parts.push(t('links_source_hint', { type: item.keyword_type }));
    }
    return parts.filter(Boolean).join('\n');
}

function canInsertSuggestion(item) {
    if (item?.can_insert === false) {
        return false;
    }
    const href = String(item?.href ?? item?.target_url ?? '').trim();
    return href !== '';
}

function hasAnchorText(item) {
    return String(item?.text ?? '').trim() !== '';
}

export function occurrenceCount(item) {
    const value = Number(item?.occurrence_count ?? 1);
    return Number.isFinite(value) && value > 1 ? Math.floor(value) : 1;
}

/** Stable row key — suggestion keys must not depend on editable anchor text. */
function keywordRowKey(variant, target, item, index) {
    if (variant === 'suggestion') {
        const keywordId = Number(item?.keyword_id ?? 0);
        if (keywordId > 0) {
            return `${variant}-${target}-kw-${keywordId}`;
        }
        const href = String(item?.href ?? item?.target_url ?? '').trim();

        return `${variant}-${target}-s-${href || 'none'}-${index}`;
    }

    return `${variant}-${target}-${item.text}-${index}`;
}

export function patchSuggestionAnchorInList(list, item, nextText) {
    const keywordId = Number(item?.keyword_id ?? 0);
    const href = String(item?.href ?? item?.target_url ?? '').trim();
    const prevText = String(item?.text ?? '');

    return (Array.isArray(list) ? list : []).map((entry) => {
        const sameKeyword = keywordId > 0 && Number(entry?.keyword_id ?? 0) === keywordId;
        const sameHrefAnchor =
            href !== ''
            && String(entry?.href ?? entry?.target_url ?? '').trim() === href
            && String(entry?.text ?? '') === prevText;
        if (!sameKeyword && !sameHrefAnchor) {
            return entry;
        }

        return { ...entry, text: nextText };
    });
}

function renderSemanticBadges(item) {
    if (!item || typeof item !== 'object') {
        return null;
    }

    const meta = suggestionMetaLabel(item);
    const sourceBadge = meta ? (
        <span
            className="wp-article-links-semantic-badge wp-article-links-semantic-badge--type"
            title={meta}
        >
            {meta}
        </span>
    ) : null;

    const linkType = String(item?.link_type ?? '').trim();
    const semanticRisk = String(item?.semantic_risk ?? '').trim();

    // Internal, social, and contact CTA links never show semantic risk badges.
    if (linkType === 'internal' || linkType === 'social' || linkType === 'contact' || item?.is_cta) {
        return sourceBadge;
    }

    if (linkType === 'managed_cross_site') {
        const typeLabel = t('links_semantic_type_managed_cross_site');
        const riskLabel = t('links_semantic_risk_safe');
        return (
            <>
                <span
                    className="wp-article-links-semantic-badge wp-article-links-semantic-badge--type"
                    title={typeLabel}
                >
                    {typeLabel}
                </span>
                <span
                    className="wp-article-links-semantic-badge wp-article-links-semantic-badge--safe"
                    title={riskLabel}
                >
                    {riskLabel}
                </span>
            </>
        );
    }

    if (linkType === 'wiki_trust') {
        const typeLabel = t('links_semantic_type_wiki_trust');
        const riskLabel = t('links_semantic_risk_low');
        return (
            <>
                <span
                    className="wp-article-links-semantic-badge wp-article-links-semantic-badge--type"
                    title={typeLabel}
                >
                    {typeLabel}
                </span>
                <span
                    className="wp-article-links-semantic-badge wp-article-links-semantic-badge--low"
                    title={riskLabel}
                >
                    {riskLabel}
                </span>
            </>
        );
    }

    if (linkType === 'needs_review') {
        const typeLabel = t('links_semantic_type_needs_review');
        const riskLabel = t('links_semantic_risk_review');
        return (
            <>
                <span
                    className="wp-article-links-semantic-badge wp-article-links-semantic-badge--type"
                    title={typeLabel}
                >
                    {typeLabel}
                </span>
                <span
                    className="wp-article-links-semantic-badge wp-article-links-semantic-badge--review"
                    title={riskLabel}
                >
                    {riskLabel}
                </span>
            </>
        );
    }

    if (linkType === 'external' || semanticRisk === 'review') {
        const riskLabel = t('links_semantic_risk_review');
        return (
            <span
                className="wp-article-links-semantic-badge wp-article-links-semantic-badge--review"
                title={riskLabel}
            >
                {riskLabel}
            </span>
        );
    }

    if (item?.semantic_label) {
        return (
            <span
                className={`wp-article-links-semantic-badge wp-article-links-semantic-badge--${semanticRisk || 'review'}`}
                title={item.semantic_label}
            >
                {item.semantic_label}
            </span>
        );
    }

    return sourceBadge;
}

/**
 * @param {{ items: Array<ExtractedLink|FaqLinkItem>, title: string, activeKey: string, target: 'editor'|'faq', variant?: 'default'|'suggestion', suggestionKind?: 'internal'|'external', hideTitle?: boolean, interactive?: boolean, hiddenRowKeys?: Set<string>, reviewLoadingKey?: string, errorKeywordIds?: Set<number>, onKeywordClick: Function, onInsertSuggestion?: Function, onUpdateSuggestionAnchor?: Function, onCopyKeyword?: Function, onRemoveInternalLink?: Function, onToggleError?: Function }} props
 */
export function KeywordList({
    items,
    title,
    activeKey,
    target,
    variant = 'default',
    suggestionKind = 'internal',
    hideTitle = false,
    interactive = true,
    hiddenRowKeys,
    reviewLoadingKey = '',
    errorKeywordIds,
    onKeywordClick,
    onInsertSuggestion,
    onUpdateSuggestionAnchor,
    onCopyKeyword,
    onRemoveInternalLink,
    onToggleError,
}) {
    const [editingKey, setEditingKey] = useState('');
    const [draftAnchor, setDraftAnchor] = useState('');
    const editOriginalRef = useRef('');
    const skipBlurCommitRef = useRef(false);
    const clickTimerRef = useRef(null);
    const suppressClickRef = useRef(false);
    const editInputRef = useRef(null);

    useEffect(() => () => {
        if (clickTimerRef.current) {
            window.clearTimeout(clickTimerRef.current);
        }
    }, []);

    useEffect(() => {
        if (!editingKey || !(editInputRef.current instanceof HTMLInputElement)) {
            return;
        }
        const input = editInputRef.current;
        input.focus();
        input.select();
    }, [editingKey]);

    const cancelAnchorEdit = () => {
        skipBlurCommitRef.current = true;
        setEditingKey('');
        setDraftAnchor('');
        editOriginalRef.current = '';
    };

    const commitAnchorEdit = (item, itemKey) => {
        if (skipBlurCommitRef.current) {
            skipBlurCommitRef.current = false;
            return;
        }
        if (editingKey !== itemKey) {
            return;
        }
        skipBlurCommitRef.current = true;
        const trimmed = String(draftAnchor ?? '').trim();
        const original = String(editOriginalRef.current ?? '');
        setEditingKey('');
        setDraftAnchor('');
        editOriginalRef.current = '';
        if (trimmed === '') {
            return;
        }
        if (trimmed === original.trim()) {
            return;
        }
        if (typeof onUpdateSuggestionAnchor === 'function') {
            onUpdateSuggestionAnchor(item, itemKey, trimmed);
        }
    };

    const startAnchorEdit = (item, itemKey, event) => {
        event.preventDefault();
        event.stopPropagation();
        suppressClickRef.current = true;
        skipBlurCommitRef.current = false;
        if (clickTimerRef.current) {
            window.clearTimeout(clickTimerRef.current);
            clickTimerRef.current = null;
        }
        const current = String(item?.text ?? '');
        editOriginalRef.current = current;
        setDraftAnchor(current);
        setEditingKey(itemKey);
    };

    if (!items.length) {
        return (
            <div className="wp-article-links-group">
                {!hideTitle ? <h3 className="wp-article-links-group__title">{title}</h3> : null}
                <p className="wp-article-links-empty">{t('links_none')}</p>
            </div>
        );
    }

    return (
        <div className={`wp-article-links-group${hideTitle ? ' wp-article-links-group--nested' : ''}`}>
            {!hideTitle ? <h3 className="wp-article-links-group__title">{title}</h3> : null}
            <ul className="wp-article-links-keywords">
                {items.map((item, index) => {
                    const itemKey = keywordRowKey(variant, target, item, index);
                    const isActive = activeKey === itemKey;
                    const label = keywordLabel(item);
                    const count = occurrenceCount(item);
                    const labelWithCount = count > 1 ? `${label} (${count})` : label;
                    const insertable = variant === 'suggestion' && canInsertSuggestion(item);
                    const anchorTextPresent = hasAnchorText(item);
                    const canEditAnchor =
                        variant === 'suggestion'
                        && interactive
                        && typeof onUpdateSuggestionAnchor === 'function'
                        && anchorTextPresent;
                    const isEditing = editingKey === itemKey;
                    const hint =
                        variant === 'suggestion'
                            ? insertable
                                ? t(
                                      suggestionKind === 'external'
                                          ? 'links_suggestion_insert_external_ready'
                                          : 'links_suggestion_insert_ready',
                                      { label },
                                  )
                                : t('links_suggestion_insert_missing', { label })
                            : target === 'faq'
                              ? t('links_find_in_faq', { label })
                              : anchorTextPresent
                                ? t('links_find_keyword', { label })
                                : t('links_find_link', { label });
                    const titleHint = canEditAnchor
                        ? `${hint}\n${t('links_suggestion_edit_anchor_hint')}`
                        : hint;

                    const isRowHiding = hiddenRowKeys?.has(itemKey) === true;
                    const isReviewLoading = reviewLoadingKey === itemKey;
                    const keywordId = Number(item?.keyword_id ?? 0);
                    const isErrorOn = keywordId > 0 && errorKeywordIds?.has(keywordId) === true;
                    const showReviewActions =
                        variant === 'suggestion'
                        && typeof onToggleError === 'function';

                    return (
                        <li
                            key={itemKey}
                            data-keyword-row-key={itemKey}
                            className={`wp-article-links-keyword-row${isRowHiding ? ' is-row-hiding' : ''}${isReviewLoading ? ' is-review-loading' : ''}${isErrorOn ? ' is-error-on' : ''}`}
                            aria-hidden={isRowHiding}
                        >
                            {interactive && isEditing ? (
                                <input
                                    ref={editInputRef}
                                    type="text"
                                    className="wp-article-links-keyword-edit"
                                    value={draftAnchor}
                                    aria-label={t('links_suggestion_edit_anchor_aria', { label })}
                                    title={t('links_suggestion_edit_anchor_hint')}
                                    onChange={(e) => setDraftAnchor(e.target.value)}
                                    onClick={(e) => e.stopPropagation()}
                                    onMouseDown={(e) => e.stopPropagation()}
                                    onKeyDown={(e) => {
                                        if (e.key === 'Enter') {
                                            e.preventDefault();
                                            e.stopPropagation();
                                            commitAnchorEdit(item, itemKey);
                                            return;
                                        }
                                        if (e.key === 'Escape') {
                                            e.preventDefault();
                                            e.stopPropagation();
                                            cancelAnchorEdit();
                                        }
                                    }}
                                    onBlur={() => commitAnchorEdit(item, itemKey)}
                                />
                            ) : interactive ? (
                                <button
                                    type="button"
                                    className={`wp-article-links-keyword${isActive ? ' is-active' : ''}${target === 'faq' ? ' is-faq' : ''}${variant === 'suggestion' ? ' is-suggestion' : ''}${canEditAnchor ? ' is-editable-anchor' : ''}`}
                                    title={fullTitle(item, titleHint)}
                                    onMouseDown={(e) => e.preventDefault()}
                                    onClick={() => {
                                        if (variant === 'suggestion' && canEditAnchor) {
                                            if (suppressClickRef.current) {
                                                suppressClickRef.current = false;
                                                return;
                                            }
                                            if (clickTimerRef.current) {
                                                window.clearTimeout(clickTimerRef.current);
                                            }
                                            clickTimerRef.current = window.setTimeout(() => {
                                                clickTimerRef.current = null;
                                                if (suppressClickRef.current) {
                                                    suppressClickRef.current = false;
                                                    return;
                                                }
                                                onKeywordClick(item, index, itemKey, target);
                                            }, 250);
                                            return;
                                        }
                                        onKeywordClick(item, index, itemKey, target);
                                    }}
                                    onDoubleClick={
                                        canEditAnchor
                                            ? (e) => startAnchorEdit(item, itemKey, e)
                                            : undefined
                                    }
                                >
                                    {labelWithCount}
                                    {renderSemanticBadges(item)}
                                </button>
                            ) : (
                                <span
                                    className={`wp-article-links-keyword is-readonly${target === 'faq' ? ' is-faq' : ''}`}
                                    title={label}
                                >
                                    {labelWithCount}
                                    {renderSemanticBadges(item)}
                                </span>
                            )}
                            {variant === 'suggestion' && onInsertSuggestion ? (
                                <button
                                    type="button"
                                    className="wp-article-links-insert-btn"
                                    aria-label={
                                        insertable
                                            ? (
                                                hasExplicitEditorTextSelection()
                                                    ? t('links_insert_into_selection')
                                                    : t('links_insert_into_suggestion')
                                            )
                                            : t('links_missing_target_url')
                                    }
                                    title={
                                        insertable
                                            ? (
                                                hasExplicitEditorTextSelection()
                                                    ? t('links_insert_into_selection')
                                                    : t('links_insert_into_suggestion')
                                            )
                                            : t('links_missing_target_mapping')
                                    }
                                    disabled={!insertable || isEditing}
                                    onMouseDown={(e) => e.preventDefault()}
                                    onClick={(e) => {
                                        e.stopPropagation();
                                        if (insertable) {
                                            onInsertSuggestion(item, index, itemKey);
                                        }
                                    }}
                                >
                                    <Link2 size={14} aria-hidden />
                                </button>
                            ) : null}
                            {onCopyKeyword ? (
                                <button
                                    type="button"
                                    className={`wp-article-links-copy-btn${target === 'faq' ? ' is-faq' : ''}${variant === 'suggestion' ? ' is-suggestion' : ''}`}
                                    aria-label={t('links_copy_keyword', { label })}
                                    title={t('links_copy_title', { label })}
                                    disabled={isEditing}
                                    onMouseDown={(e) => e.preventDefault()}
                                    onClick={(e) => {
                                        e.stopPropagation();
                                        onCopyKeyword(label);
                                    }}
                                >
                                    <Copy size={14} aria-hidden />
                                </button>
                            ) : null}
                            {showReviewActions ? (
                                <button
                                    type="button"
                                    className={`wp-article-links-review-btn is-danger${isErrorOn ? ' is-on' : ''}`}
                                    aria-label={t('keyword_review_error_button_label', { label })}
                                    title={t('keyword_review_error_button_title')}
                                    aria-pressed={isErrorOn}
                                    disabled={isReviewLoading || isEditing}
                                    onMouseDown={(e) => e.preventDefault()}
                                    onClick={(e) => {
                                        e.stopPropagation();
                                        onToggleError(item, index, itemKey);
                                    }}
                                >
                                    {isReviewLoading ? (
                                        <Loader2 size={13} className="is-spinning" aria-hidden />
                                    ) : (
                                        <OctagonAlert size={13} aria-hidden />
                                    )}
                                </button>
                            ) : null}
                            {variant === 'default' && target === 'editor' && onRemoveInternalLink ? (
                                <button
                                    type="button"
                                    className="wp-article-links-delete-btn"
                                    aria-label={t('links_remove_keyword', { label })}
                                    title={t('links_remove_title', { label })}
                                    onMouseDown={(e) => e.preventDefault()}
                                    onClick={(e) => {
                                        e.stopPropagation();
                                        onRemoveInternalLink(item, index, itemKey);
                                    }}
                                >
                                    <Trash2 size={14} aria-hidden />
                                </button>
                            ) : null}
                        </li>
                    );
                })}
            </ul>
        </div>
    );
}
