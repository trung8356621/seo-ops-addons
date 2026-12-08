import React from 'react';
import ImageBlockEditor from '@media-addon/components/ImageBlockEditor.jsx';
import { isCanonicalLockedHeadingHtml, isFaqPlaceholderHtml } from '../utils/editorHtmlUtils';
import OutlineLockedHeadingBlock from './OutlineLockedHeadingBlock';
import { Copy, Merge, Trash2 } from 'lucide-react';
import { t } from '../utils/i18n';
import FaqAccordionPreview from './FaqAccordionPreview';
import ActiveBlockEditor from './ActiveBlockEditor';
import TableBlockEditor from './TableBlockEditor';

function managedCtaPresentation(html) {
    const source = String(html ?? '');
    if (!source.includes('seo-managed-cta')) {
        return null;
    }
    const doc = new DOMParser().parseFromString(source, 'text/html');
    const node = doc.querySelector('.seo-managed-cta');
    if (!node) {
        return null;
    }
    const text = String(node.textContent ?? '')
        .replace(/\[seo_ops_cta[^\]]*\]/gi, '')
        .replace(/\[\/seo_ops_cta\]/gi, '')
        .replace(/\s+/g, ' ')
        .trim();
    const style = node.getAttribute('data-cta-style') || 'soft';

    return { text, style };
}

/**
 * Block dispatcher (image / FAQ shortcode / outline-locked heading / text)
 * extracted from SeoArticleEditor.jsx (Task 7 frontend extraction).
 * Mechanical move - no behavior change.
 */
export default
function BlockEditor({
    block,
    sectionId = null,
    isActive,
    isHiddenInMerge,
    canShiftMerge,
    onActivate,
    onShiftMerge,
    onConfirmParagraphMerge = null,
    mergeParagraphDisabled = false,
    mergeParagraphDisabledReason = '',
    onCopyAllArticle = null,
    displayContent,
    suppressBlockUpdate,
    onUpdate,
    onRegisterFlush,
    onRegisterEditor,
    setGlobalEditor,
    onDelete,
    canDeleteBlock,
    articleId,
    siteId,
    editable = true,
    supportsProductGallery = false,
    panelFaqs,
    faqCount = null,
    canGenerateFaq = false,
    onEditFaq,
    onCreateFaq,
    introImagesLocked = false,
    outlineHeadingsLocked = false,
    isSectionHeadingBlock = false,
    onOutlineHeadingCommand,
    onArmOutsideClickGuard,
    focusHeadingIndex = null,
    focusHeadingToken = 0,
    onSetTablePrimary = null,
    canOptimizeTable = false,
    featuredSnippetThresholds = null,
    onMarkSeoStale = null,
}) {
    const blockHtml = displayContent ?? block.content;
    const isFaqShortcodeBlock = block.type === 'text' && isFaqPlaceholderHtml(blockHtml);

    if (block.type === 'image') {
        return (
            <ImageBlockEditor
                block={block}
                isActive={isActive}
                isHiddenInMerge={isHiddenInMerge}
                canShiftMerge={canShiftMerge}
                onActivate={onActivate}
                onShiftMerge={onShiftMerge}
                onUpdate={onUpdate}
                onDelete={onDelete}
                canDeleteBlock={canDeleteBlock}
                articleId={articleId}
                siteId={siteId}
                supportsProductGallery={supportsProductGallery}
                imagesLocked={introImagesLocked}
                onArmOutsideClickGuard={onArmOutsideClickGuard}
            />
        );
    }

    if (block.type === 'table') {
        return (
            <TableBlockEditor
                block={block}
                sectionId={sectionId}
                isActive={isActive}
                isHiddenInMerge={isHiddenInMerge}
                canShiftMerge={canShiftMerge}
                onActivate={onActivate}
                onShiftMerge={onShiftMerge}
                onUpdate={onUpdate}
                onDelete={onDelete}
                canDeleteBlock={canDeleteBlock}
                onArmOutsideClickGuard={onArmOutsideClickGuard}
                onSetPrimary={onSetTablePrimary}
                canOptimize={canOptimizeTable}
                featuredSnippetThresholds={featuredSnippetThresholds}
                onMarkSeoStale={onMarkSeoStale}
                onRegisterEditor={onRegisterEditor}
                onRegisterFlush={onRegisterFlush}
                articleId={articleId}
                siteId={siteId}
                editable={editable}
            />
        );
    }

    const handlePreviewClick = (e) => {
        if (e.target.closest('a')) {
            e.preventDefault();
        }
        if (e.target.closest('figure, img, .wp-block-image')) {
            e.preventDefault();
        }
        if (e.shiftKey && canShiftMerge) {
            e.preventDefault();
            e.stopPropagation();
            onShiftMerge(block.id);
            return;
        }
        onActivate();
    };

    if (isHiddenInMerge) {
        return null;
    }

    if (isCanonicalLockedHeadingHtml(blockHtml)) {
        return (
            <OutlineLockedHeadingBlock
                block={{ ...block, content: blockHtml }}
                isSectionHeading={false}
                onActivate={onActivate}
                onOutlineHeadingCommand={onOutlineHeadingCommand}
            />
        );
    }

    const managedCta = block.type === 'text' ? managedCtaPresentation(blockHtml) : null;
    if (managedCta) {
        return (
            <div
                className={`seo-managed-cta-view is-${managedCta.style}`}
                onClick={handlePreviewClick}
                role="group"
                aria-label={t('cta_managed_label')}
            >
                <span className="seo-managed-cta-view__label">{t('cta_managed_label')}</span>
                <p>{managedCta.text}</p>
            </div>
        );
    }

    if (isFaqShortcodeBlock) {
        return (
            <div className={`seo-faq-shortcode-block${isActive ? ' is-active' : ''}`}>
                {isActive ? (
                    <div className="seo-block-toolbar seo-faq-shortcode-toolbar">
                        <span className="block-editor-badge">FAQ Shortcode</span>
                        <button
                            type="button"
                            className={`seo-toolbar-btn seo-toolbar-delete${!canDeleteBlock ? ' is-disabled' : ''}`}
                            disabled={!canDeleteBlock}
                            onMouseDown={(e) => e.preventDefault()}
                            onClick={(e) => {
                                e.stopPropagation();
                                if (canDeleteBlock) {
                                    onDelete?.();
                                }
                            }}
                            title={
                                canDeleteBlock
                                    ? t('toolbar_delete_paragraph')
                                    : t('toolbar_cannot_delete_last')
                            }
                        >
                            <Trash2 size={16} />
                        </button>
                    </div>
                ) : null}
                <div
                    className="seo-faq-shortcode-block__body"
                    onClick={() => {
                        onActivate();
                        onEditFaq?.();
                    }}
                    onKeyDown={(e) => {
                        if (e.key === 'Enter' || e.key === ' ') {
                            onActivate();
                            onEditFaq?.();
                        }
                    }}
                    role="button"
                    tabIndex={0}
                    title={t('editor_faq_shortcode_hint')}
                >
                    <FaqAccordionPreview
                        faqs={panelFaqs}
                        faqCount={faqCount}
                        canGenerateFaq={canGenerateFaq}
                        onEditFaq={onEditFaq}
                        onCreateFaq={onCreateFaq}
                    />
                </div>
            </div>
        );
    }

    // Plan B: multi-select (temp merge) is read-only — never mount TipTap with discarded updates.
    if (isActive && suppressBlockUpdate) {
        const mergeTitle = mergeParagraphDisabled
            ? (mergeParagraphDisabledReason || t('editor_merge_special_blocks'))
            : t('editor_merge_paragraphs');

        return (
            <div
                className="seo-block-preview seo-block-preview--temp-merge seo-wp-content p-3 -mx-1 rounded border border-amber-300 dark:border-amber-700 bg-amber-50/60 dark:bg-amber-950/30 cursor-pointer prose prose-slate max-w-none dark:prose-invert"
                onClick={handlePreviewClick}
                onKeyDown={(e) => {
                    if (e.key === 'Enter' || e.key === ' ') {
                        e.preventDefault();
                        onActivate();
                    }
                }}
                onCopy={(e) => {
                    // Native selection can drag across the chrome banner ("Sao chép hết" / hint).
                    // Rewrite clipboard with selected-blocks plain text — never UI labels.
                    if (typeof onCopyAllArticle !== 'function') {
                        return;
                    }
                    const selection = typeof window.getSelection === 'function' ? window.getSelection() : null;
                    const selectedText = String(selection?.toString() ?? '');
                    const nodeInBanner = (node) => {
                        if (!(node instanceof Node)) {
                            return false;
                        }
                        const el = node.nodeType === Node.ELEMENT_NODE
                            ? /** @type {Element} */ (node)
                            : node.parentElement;
                        return Boolean(el?.closest?.('.seo-temp-merge-banner'));
                    };
                    const chromeInClipboard = [
                        t('editor_temp_merge_readonly'),
                        t('editor_copy_all_action'),
                        t('editor_merge_paragraphs'),
                    ].some((label) => label && selectedText.includes(label));
                    if (
                        !nodeInBanner(selection?.anchorNode)
                        && !nodeInBanner(selection?.focusNode)
                        && !chromeInClipboard
                    ) {
                        // Selection stayed inside content — keep native partial copy.
                        return;
                    }
                    e.preventDefault();
                    e.stopPropagation();
                    onCopyAllArticle();
                }}
                role="button"
                tabIndex={0}
                title={t('editor_temp_merge_readonly')}
            >
                <div
                    className="seo-temp-merge-banner not-prose mb-2 flex items-start justify-between gap-2 select-none"
                    contentEditable={false}
                    aria-hidden="false"
                >
                    <div className="text-xs font-medium text-amber-900 dark:text-amber-100">
                        {t('editor_temp_merge_readonly')}
                    </div>
                    <div className="flex items-center gap-1.5 shrink-0">
                        <button
                            type="button"
                            className="seo-toolbar-btn seo-temp-merge-action"
                            title={t('editor_copy_all')}
                            aria-label={t('editor_copy_all')}
                            onMouseDown={(e) => {
                                e.preventDefault();
                                e.stopPropagation();
                            }}
                            onClick={(e) => {
                                e.preventDefault();
                                e.stopPropagation();
                                onCopyAllArticle?.();
                            }}
                        >
                            <Copy size={16} aria-hidden="true" />
                            <span className="seo-toolbar-btn__label">{t('editor_copy_all_action')}</span>
                        </button>
                        <button
                            type="button"
                            className={`seo-toolbar-btn seo-temp-merge-action${mergeParagraphDisabled ? ' is-disabled' : ''}`}
                            disabled={mergeParagraphDisabled || typeof onConfirmParagraphMerge !== 'function'}
                            title={mergeTitle}
                            aria-label={mergeTitle}
                            onMouseDown={(e) => {
                                e.preventDefault();
                                e.stopPropagation();
                            }}
                            onClick={(e) => {
                                e.preventDefault();
                                e.stopPropagation();
                                if (!mergeParagraphDisabled) {
                                    onConfirmParagraphMerge?.();
                                }
                            }}
                        >
                            <Merge size={16} aria-hidden="true" />
                            <span className="seo-toolbar-btn__label">{t('editor_merge_paragraphs')}</span>
                        </button>
                    </div>
                </div>
                <div
                    className="seo-temp-merge-content"
                    dangerouslySetInnerHTML={{
                        __html: displayContent || block.content || `<p class="text-gray-400 italic">${t('editor_click_to_edit')}</p>`,
                    }}
                />
            </div>
        );
    }

    if (!isActive) {
        return (
            <div
                className="seo-block-preview seo-wp-content p-3 -mx-1 rounded border border-transparent hover:border-gray-200 dark:hover:border-slate-600 hover:bg-gray-50/80 dark:hover:bg-slate-800/40 transition-all cursor-text prose prose-slate max-w-none dark:prose-invert"
                dangerouslySetInnerHTML={{
                    __html: block.content || `<p class="text-gray-400 italic">${t('editor_click_to_edit')}</p>`,
                }}
                onClick={handlePreviewClick}
                onKeyDown={(e) => {
                    if (e.key === 'Enter' || e.key === ' ') {
                        if (e.shiftKey && canShiftMerge) {
                            e.preventDefault();
                            onShiftMerge(block.id);
                        } else {
                            onActivate();
                        }
                    }
                }}
                role="button"
                tabIndex={0}
                title={
                    canShiftMerge
                        ? t('editor_click_to_edit_shift_merge')
                        : t('editor_click_to_edit_paragraph')
                }
            />
        );
    }

    return (
        <ActiveBlockEditor
            key={`${block.id}-${block.editorEpoch ?? '0'}-edit`}
            block={block}
            sectionId={sectionId}
            displayContent={displayContent}
            suppressBlockUpdate={false}
            onUpdate={onUpdate}
            onRegisterFlush={onRegisterFlush}
            onRegisterEditor={onRegisterEditor}
            setGlobalEditor={setGlobalEditor}
            onDelete={onDelete}
            canDeleteBlock={canDeleteBlock}
            articleId={articleId}
            siteId={siteId}
            editable={editable}
            focusHeadingIndex={focusHeadingIndex}
            focusHeadingToken={focusHeadingToken}
        />
    );
}

