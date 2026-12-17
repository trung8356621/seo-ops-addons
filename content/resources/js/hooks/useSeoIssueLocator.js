import { useCallback, useEffect, useRef, useState } from 'react';
import { openPanel } from '../editor/runtime/editorRuntimeNavigation';
import { buildFailedViolationItems, sanitizeViolations } from '@seo-addon/utils/seoScoreCalculator.js';
import { buildGuidedReviewIssues, isSkippedInGuidedReview } from '../utils/seoGuidedReviewIssues';
import { INTRO_SECTION_ID } from '../utils/contentDocumentHelpers';

const HIGHLIGHT_CLASS = 'seo-error-locator-highlight';

function prefersReducedMotion() {
    try {
        return window.matchMedia?.('(prefers-reduced-motion: reduce)')?.matches === true;
    } catch {
        return false;
    }
}

function waitForElement(selectorFn, tokenRef, expectedToken, maxFrames = 24) {
    return new Promise((resolve) => {
        let frames = 0;
        const step = () => {
            if (tokenRef.current !== expectedToken) {
                resolve(null);
                return;
            }
            const el = selectorFn();
            if (el && el.isConnected) {
                const rect = el.getBoundingClientRect();
                if (rect.width > 0 || rect.height > 0) {
                    resolve(el);
                    return;
                }
            }
            frames += 1;
            if (frames >= maxFrames) {
                resolve(el && el.isConnected ? el : null);
                return;
            }
            window.requestAnimationFrame(step);
        };
        window.requestAnimationFrame(step);
    });
}

function issueNeedsGoogleSeoModal(issue) {
    return issue?.targetType === 'meta_description' || issue?.targetType === 'slug';
}

function queryAnchorForIssue(issue) {
    if (!issue) {
        return document.querySelector('.wp-title-input');
    }

    switch (issue.targetType) {
        case 'title':
            return document.querySelector('.wp-title-input');
        case 'meta_description':
            return document.querySelector('#seo-google-preview-description');
        case 'slug':
            return document.querySelector('#seo-google-preview-slug');
        case 'section_missing_image': {
            const section = document.querySelector(`[data-seo-section-id="${issue.sectionId}"]`);
            return section?.querySelector('.seo-section-header') || section;
        }
        case 'image_block':
            return document.querySelector(`[data-seo-block-id="${issue.blockId}"]`);
        case 'featured':
            return document.querySelector('.seo-assistant-widget--featured-image')
                || document.querySelector('[data-seo-panel="featured"]');
        case 'panel_images':
            return document.querySelector('.seo-article-images-tab')
                || document.querySelector('.seo-assistant-widget--images')
                || document.querySelector('.seo-assistant-sidebar');
        case 'panel_links':
            return document.querySelector('.wp-article-links-box')
                || document.querySelector('.seo-assistant-widget--links')
                || document.querySelector('.seo-assistant-sidebar');
        case 'panel_outline':
            return document.querySelector('.seo-outline-panel')
                || document.querySelector('.seo-assistant-sidebar');
        case 'panel_seo':
            return document.querySelector('.seo-score-panel')
                || document.querySelector('.seo-assistant-sidebar');
        case 'intro':
            return document.querySelector(`[data-seo-section-id="${INTRO_SECTION_ID}"]`)
                || document.querySelector('.seo-editor-sections')
                || document.querySelector('.wp-article-edit-main');
        case 'content_top':
        default:
            return document.querySelector('.seo-editor-sections')
                || document.querySelector('.wp-article-edit-main')
                || document.querySelector('.wp-title-input');
    }
}

export default function useSeoIssueLocator({
    analysis,
    blockById,
    blocksRef,
    editorSections,
    featuredImage,
    focusKeyword,
    runLocalSeoAnalysis,
    scoringMessages,
    sectionByBlockId,
    seoMetaRef,
    seoScoringRules,
    setCollapsedSectionIds,
}) {
    const [popoverState, setPopoverState] = useState({
        open: false,
        mode: 'review', // 'review' | 'navigate'
        sourceAction: 'save',
        projectUrl: '',
        issues: [],
        currentIndex: 0,
        anchorEl: null,
        analysisFailed: false,
        dirtySinceSave: false,
    });

    const locatorTokenRef = useRef(0);
    const highlightedElRef = useRef(null);
    const openRef = useRef(false);

    useEffect(() => {
        openRef.current = popoverState.open;
    }, [popoverState.open]);

    const clearHighlight = useCallback(() => {
        if (highlightedElRef.current) {
            highlightedElRef.current.classList.remove(HIGHLIGHT_CLASS);
            highlightedElRef.current = null;
        }
    }, []);

    const closePopover = useCallback(() => {
        locatorTokenRef.current += 1;
        clearHighlight();
        setPopoverState((prev) => ({
            ...prev,
            open: false,
            anchorEl: null,
        }));
    }, [clearHighlight]);

    const focusTargetForIssue = useCallback(async (issue) => {
        const token = ++locatorTokenRef.current;
        clearHighlight();

        if (!issueNeedsGoogleSeoModal(issue)) {
            window.dispatchEvent(new CustomEvent('google-serp-preview-close-edit', {
                detail: { source: 'seo_error_locator' },
            }));
            await waitForElement(
                () => (document.querySelector('.seo-google-preview-modal') ? null : document.body),
                locatorTokenRef,
                token,
                16,
            );
            if (token !== locatorTokenRef.current) {
                return null;
            }
        }

        if (!issue) {
            const titleEl = await waitForElement(
                () => document.querySelector('.wp-title-input'),
                locatorTokenRef,
                token,
            );
            if (token !== locatorTokenRef.current || !titleEl) {
                return null;
            }
            titleEl.scrollIntoView({
                behavior: prefersReducedMotion() ? 'auto' : 'smooth',
                block: 'center',
            });
            try {
                titleEl.focus({ preventScroll: true });
            } catch {
                // ignore
            }
            titleEl.classList.add(HIGHLIGHT_CLASS);
            highlightedElRef.current = titleEl;
            return titleEl;
        }

        if (issue.openPanel) {
            openPanel(issue.openPanel, { source: 'seo_error_locator' });
        }

        if (issueNeedsGoogleSeoModal(issue)) {
            window.dispatchEvent(new CustomEvent('google-serp-preview-open-edit', {
                detail: { source: 'seo_error_locator' },
            }));
        }

        if (issue.targetType === 'section_missing_image' && issue.sectionId) {
            setCollapsedSectionIds?.((prev) => (
                prev?.[issue.sectionId] === false
                    ? prev
                    : { ...prev, [issue.sectionId]: false }
            ));
        } else if (issue.targetType === 'image_block' && issue.blockId) {
            const secId = sectionByBlockId?.get?.(issue.blockId);
            if (secId) {
                setCollapsedSectionIds?.((prev) => (
                    prev?.[secId] === false
                        ? prev
                        : { ...prev, [secId]: false }
                ));
            }
        } else if (issue.targetType === 'intro') {
            setCollapsedSectionIds?.((prev) => (
                prev?.[INTRO_SECTION_ID] === false
                    ? prev
                    : { ...prev, [INTRO_SECTION_ID]: false }
            ));
        }

        const el = await waitForElement(
            () => queryAnchorForIssue(issue),
            locatorTokenRef,
            token,
        );
        if (token !== locatorTokenRef.current) {
            return null;
        }

        const resolvedEl = el || document.querySelector('.wp-article-edit-main') || document.querySelector('.wp-title-input');
        if (!resolvedEl) {
            return null;
        }

        resolvedEl.scrollIntoView({
            behavior: prefersReducedMotion() ? 'auto' : 'smooth',
            block: 'center',
        });

        if (
            issue.targetType === 'title'
            || issue.targetType === 'meta_description'
            || issue.targetType === 'slug'
        ) {
            try {
                resolvedEl.focus({ preventScroll: true });
            } catch {
                // ignore
            }
        }

        resolvedEl.classList.add(HIGHLIGHT_CLASS);
        highlightedElRef.current = resolvedEl;
        return resolvedEl;
    }, [clearHighlight, sectionByBlockId, setCollapsedSectionIds]);

    const buildIssuesFromAnalysis = useCallback((analysisResult) => {
        const rules = Array.isArray(seoScoringRules) && seoScoringRules.length > 0
            ? seoScoringRules
            : (Array.isArray(window.__SEO_SCORING_RULES__) ? window.__SEO_SCORING_RULES__ : []);
        const metrics = analysisResult?.metrics ?? {};
        const violations = sanitizeViolations(
            Array.isArray(analysisResult?.violations) ? analysisResult.violations : [],
            rules,
            metrics,
        );
        const messages = Object.keys(scoringMessages ?? {}).length > 0
            ? scoringMessages
            : (analysisResult?.messages ?? {});
        const locale = String(document?.documentElement?.lang ?? 'vi').startsWith('en') ? 'en' : 'vi';
        const failedItems = buildFailedViolationItems(violations, rules, messages, metrics, locale);
        const liveDescriptionEl = typeof document !== 'undefined'
            ? document.querySelector('#seo-google-preview-description')
            : null;
        const metaDescription = liveDescriptionEl
            ? String(liveDescriptionEl.value ?? '')
            : (seoMetaRef.current?.metaDescription ?? '');

        return buildGuidedReviewIssues({
            failedItems,
            violations,
            extractedLinks: analysisResult?.extracted_links ?? null,
            featuredImage,
            featuredLoaded: true,
            blocks: blocksRef.current ?? [],
            editorSections,
            blockById,
            metaDescription,
            focusKeyword,
            imageMetrics: metrics?.image_ratio ?? metrics?.imageRatio ?? null,
        });
    }, [blockById, blocksRef, editorSections, featuredImage, focusKeyword, scoringMessages, seoMetaRef, seoScoringRules]);

    const runGuidedReviewCheck = useCallback(async ({ sourceAction = 'save', projectUrl = '' } = {}) => {
        let freshAnalysis = null;
        let failed = false;
        try {
            freshAnalysis = runLocalSeoAnalysis({ force: true });
        } catch {
            failed = true;
        }

        if (!freshAnalysis || typeof freshAnalysis !== 'object' || !Array.isArray(freshAnalysis.violations)) {
            failed = true;
        }

        if (failed) {
            const titleEl = await focusTargetForIssue(null);
            setPopoverState({
                open: true,
                mode: 'review',
                sourceAction,
                projectUrl,
                issues: [],
                currentIndex: 0,
                anchorEl: titleEl,
                analysisFailed: true,
                dirtySinceSave: false,
            });
            return;
        }

        const issues = buildIssuesFromAnalysis(freshAnalysis);
        const firstIssue = issues[0] ?? null;
        const anchorEl = await focusTargetForIssue(firstIssue);

        setPopoverState({
            open: true,
            mode: 'review',
            sourceAction,
            projectUrl,
            issues,
            currentIndex: 0,
            anchorEl,
            analysisFailed: false,
            dirtySinceSave: false,
        });
    }, [buildIssuesFromAnalysis, focusTargetForIssue, runLocalSeoAnalysis]);

    useEffect(() => {
        const onStart = (event) => {
            const detail = event?.detail ?? {};
            void runGuidedReviewCheck({
                sourceAction: detail.sourceAction ?? 'save',
                projectUrl: detail.projectUrl ?? '',
            });
        };

        window.addEventListener('seo-guided-review-start', onStart);
        return () => window.removeEventListener('seo-guided-review-start', onStart);
    }, [runGuidedReviewCheck]);

    const goToIssueIndex = useCallback(async (nextIndex) => {
        setPopoverState((prev) => {
            if (!prev.open || prev.issues.length === 0) {
                return prev;
            }
            const clamped = Math.max(0, Math.min(prev.issues.length - 1, nextIndex));
            return {
                ...prev,
                currentIndex: clamped,
            };
        });

        const currentIssues = popoverState.issues;
        if (!Array.isArray(currentIssues) || currentIssues.length === 0) {
            return;
        }
        const clamped = Math.max(0, Math.min(currentIssues.length - 1, nextIndex));
        const issue = currentIssues[clamped];
        const anchorEl = await focusTargetForIssue(issue);
        setPopoverState((prev) => (prev.open ? { ...prev, anchorEl } : prev));
    }, [focusTargetForIssue, popoverState.issues]);

    const focusViolationByKey = useCallback(async (violationKey) => {
        if (!violationKey || isSkippedInGuidedReview(violationKey)) {
            return;
        }
        const issues = buildIssuesFromAnalysis(analysis);
        const idx = issues.findIndex((item) => item.key === violationKey);
        const targetIssue = idx >= 0 ? issues[idx] : null;
        if (!targetIssue) {
            return;
        }
        await focusTargetForIssue(targetIssue);
    }, [analysis, buildIssuesFromAnalysis, focusTargetForIssue]);

    // Passive update while popup is open if user edits content — never auto-scroll!
    const markDirtyWhileReviewOpen = useCallback(() => {
        if (!openRef.current) {
            return;
        }
        setPopoverState((prev) => (prev.open ? { ...prev, dirtySinceSave: true } : prev));
    }, []);

    useEffect(() => () => clearHighlight(), [clearHighlight]);

    return {
        popoverState,
        closePopover,
        goToIssueIndex,
        focusViolationByKey,
        retryGuidedReview: () => runGuidedReviewCheck({
            sourceAction: popoverState.sourceAction,
            projectUrl: popoverState.projectUrl,
        }),
        markDirtyWhileReviewOpen,
    };
}
