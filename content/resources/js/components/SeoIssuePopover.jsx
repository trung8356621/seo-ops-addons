import React, { useCallback, useEffect, useLayoutEffect, useRef, useState } from 'react';
import { createPortal } from 'react-dom';
import { AlertCircle, AlertTriangle, CheckCircle2, ChevronLeft, ChevronRight, RefreshCw, X } from 'lucide-react';

const NOTE_MAX_LENGTH = 5000;

function formatHistoryTime(iso) {
    if (!iso) {
        return '';
    }
    const date = new Date(iso);
    return Number.isNaN(date.getTime()) ? '' : date.toLocaleString('vi-VN');
}

function computePopoverCoords(anchorEl, panelEl) {
    const padding = 12;
    const panelWidth = panelEl ? panelEl.offsetWidth || 360 : 360;
    const panelHeight = panelEl ? panelEl.offsetHeight || 280 : 280;
    const vw = window.innerWidth;
    const vh = window.innerHeight;

    if (vw < 640 || !anchorEl || !anchorEl.isConnected) {
        return {
            top: Math.max(padding, Math.min(vh - panelHeight - padding, vh - panelHeight - 16)),
            left: Math.max(padding, Math.round((vw - Math.min(panelWidth, vw - padding * 2)) / 2)),
            width: Math.min(380, vw - padding * 2),
        };
    }

    const rect = anchorEl.getBoundingClientRect();
    let left = rect.right + 12;
    let top = rect.top;

    // Prefer right; flip to left if insufficient space; fallback below/above.
    if (left + panelWidth > vw - padding) {
        const leftCandidate = rect.left - panelWidth - 12;
        if (leftCandidate >= padding) {
            left = leftCandidate;
        } else {
            left = Math.max(padding, Math.min(vw - panelWidth - padding, rect.left));
            const belowTop = rect.bottom + 10;
            const aboveTop = rect.top - panelHeight - 10;
            top = belowTop + panelHeight <= vh - padding
                ? belowTop
                : Math.max(padding, aboveTop);
        }
    }

    top = Math.max(padding, Math.min(vh - panelHeight - padding, top));

    return { top, left, width: 360 };
}

export default function SeoIssuePopover({
    state,
    onClose,
    onPrev,
    onNext,
    onRetry,
}) {
    const panelRef = useRef(null);
    const [note, setNote] = useState('');
    const [submitting, setSubmitting] = useState(false);
    const [coords, setCoords] = useState({ top: 72, left: 24, width: 360 });
    const [reviewState, setReviewState] = useState(() => window.__seoReviewToolbarApi?.getState?.() ?? {});

    useEffect(() => {
        const syncReview = () => {
            setReviewState(window.__seoReviewToolbarApi?.getState?.() ?? {});
        };
        syncReview();
        window.addEventListener('seo-review-state-changed', syncReview);
        return () => window.removeEventListener('seo-review-state-changed', syncReview);
    }, [state?.open]);

    useEffect(() => {
        if (!state?.open) {
            return undefined;
        }

        const handleKeyDown = (event) => {
            if (event.key === 'Escape' && !submitting) {
                event.preventDefault();
                event.stopPropagation();
                onClose?.();
            }
        };

        document.addEventListener('keydown', handleKeyDown, true);
        return () => document.removeEventListener('keydown', handleKeyDown, true);
    }, [state?.open, submitting, onClose]);

    const updatePosition = useCallback(() => {
        if (!state?.open) {
            return;
        }
        setCoords(computePopoverCoords(state.anchorEl, panelRef.current));
    }, [state?.open, state?.anchorEl, state?.currentIndex, state?.issues?.length, state?.analysisFailed]);

    useLayoutEffect(() => {
        if (!state?.open) {
            return undefined;
        }
        updatePosition();
        window.addEventListener('resize', updatePosition);
        window.addEventListener('scroll', updatePosition, true);
        return () => {
            window.removeEventListener('resize', updatePosition);
            window.removeEventListener('scroll', updatePosition, true);
        };
    }, [state?.open, updatePosition]);

    if (!state?.open) {
        return null;
    }

    const issues = Array.isArray(state.issues) ? state.issues : [];
    const totalIssues = issues.length;
    const currentIndex = Math.max(0, Math.min(totalIssues - 1, Number(state.currentIndex) || 0));
    const currentIssue = totalIssues > 0 ? issues[currentIndex] : null;
    const isPassing = !state.analysisFailed && totalIssues === 0;
    const isSaveClose = state.sourceAction === 'save-close';
    const history = Array.isArray(reviewState.reviewHistory) ? reviewState.reviewHistory : [];
    const busy = submitting || Boolean(reviewState.reviewLoading);

    const handleApprove = async () => {
        if (busy) {
            return;
        }
        const api = window.__seoReviewToolbarApi;
        if (!api || typeof api.submitApprove !== 'function') {
            return;
        }
        setSubmitting(true);
        try {
            const result = await api.submitApprove(note);
            if (result?.ok) {
                setNote('');
                onClose?.();
                if (isSaveClose) {
                    await window.__seoCompleteSaveAndCloseExit?.(state.projectUrl);
                }
            }
        } finally {
            setSubmitting(false);
        }
    };

    const handleLeaveWithoutApprove = async () => {
        if (busy) {
            return;
        }
        onClose?.();
        await window.__seoCompleteSaveAndCloseExit?.(state.projectUrl);
    };

    const renderHeaderBadge = () => {
        if (state.analysisFailed) {
            return (
                <span className="seo-issue-popover__badge is-error">
                    <AlertCircle size={14} aria-hidden />
                    <span>Chưa kiểm tra được</span>
                </span>
            );
        }
        if (isPassing) {
            return (
                <span className="seo-issue-popover__badge is-pass">
                    <CheckCircle2 size={14} aria-hidden />
                    <span>Sẵn sàng duyệt</span>
                </span>
            );
        }
        const isError = currentIssue?.severity === 'error';
        return (
            <span className={`seo-issue-popover__badge ${isError ? 'is-error' : 'is-warning'}`}>
                {isError ? <AlertCircle size={14} aria-hidden /> : <AlertTriangle size={14} aria-hidden />}
                <span>{currentIssue?.severityLabel || (isError ? 'Lỗi' : 'Cảnh báo')}</span>
            </span>
        );
    };

    const content = (
        <div
            ref={panelRef}
            className="seo-issue-popover"
            role="dialog"
            aria-modal="false"
            aria-label="Kiểm tra SEO trước khi duyệt"
            data-seo-issue-popover
            style={{
                top: `${coords.top}px`,
                left: `${coords.left}px`,
                width: `${coords.width}px`,
            }}
        >
            <div className="seo-issue-popover__header">
                <div className="seo-issue-popover__header-left">
                    {renderHeaderBadge()}
                    {!state.analysisFailed && totalIssues > 0 ? (
                        <span className="seo-issue-popover__counter" data-seo-issue-counter>
                            {currentIndex + 1} / {totalIssues}
                        </span>
                    ) : null}
                </div>
                <button
                    type="button"
                    className="seo-issue-popover__close"
                    onClick={onClose}
                    disabled={busy}
                    aria-label="Đóng"
                    title="Đóng (Esc)"
                    data-seo-issue-close
                >
                    <X size={16} aria-hidden />
                </button>
            </div>

            <div className="seo-issue-popover__body">
                {state.analysisFailed ? (
                    <div className="seo-issue-popover__message-box">
                        <p className="seo-issue-popover__message">Chưa kiểm tra được SEO. Thử lại.</p>
                        <button
                            type="button"
                            className="seo-issue-popover__btn seo-issue-popover__btn--secondary mt-2"
                            onClick={onRetry}
                            disabled={busy}
                        >
                            <RefreshCw size={14} aria-hidden />
                            <span>Thử lại</span>
                        </button>
                    </div>
                ) : isPassing ? (
                    <div className="seo-issue-popover__message-box">
                        <p className="seo-issue-popover__title">Đạt kiểm tra trước khi duyệt</p>
                        <p className="seo-issue-popover__message">
                            Bài đạt các tiêu chí kiểm tra trước khi duyệt.
                        </p>
                    </div>
                ) : (
                    <div className="seo-issue-popover__message-box">
                        <p className="seo-issue-popover__title">{currentIssue?.title}</p>
                        <p className="seo-issue-popover__message">{currentIssue?.message}</p>
                    </div>
                )}

                {state.dirtySinceSave ? (
                    <p className="seo-issue-popover__dirty-hint">
                        Nội dung vừa được chỉnh sửa. Lưu bài viết để kiểm tra lại bản mới nhất.
                    </p>
                ) : null}

                {!state.analysisFailed && totalIssues > 1 ? (
                    <div className="seo-issue-popover__nav">
                        <button
                            type="button"
                            className="seo-issue-popover__btn seo-issue-popover__btn--ghost"
                            onClick={() => onPrev?.(currentIndex - 1)}
                            disabled={busy || currentIndex <= 0}
                            data-seo-issue-prev
                        >
                            <ChevronLeft size={15} aria-hidden />
                            <span>Trước</span>
                        </button>
                        <button
                            type="button"
                            className="seo-issue-popover__btn seo-issue-popover__btn--ghost"
                            onClick={() => onNext?.(currentIndex + 1)}
                            disabled={busy || currentIndex >= totalIssues - 1}
                            data-seo-issue-next
                        >
                            <span>Sau</span>
                            <ChevronRight size={15} aria-hidden />
                        </button>
                    </div>
                ) : null}

                {history.length > 0 ? (
                    <div className="seo-editor-review-history seo-issue-popover__history" data-seo-review-history>
                        <div className="seo-editor-review-history__title">Lịch sử duyệt</div>
                        <ul className="seo-editor-review-history__list">
                            {history.map((entry) => (
                                <li key={entry.id} className="seo-editor-review-history__item">
                                    <div className="seo-editor-review-history__meta">
                                        <span className="seo-editor-review-history__who">
                                            {entry.reviewer_name || `#${entry.reviewer_id}`}
                                        </span>
                                        <span className="seo-editor-review-history__action">
                                            {entry.action_label || entry.action_type}
                                        </span>
                                        <span className="seo-editor-review-history__time">
                                            {formatHistoryTime(entry.created_at)}
                                        </span>
                                    </div>
                                    {entry.note ? (
                                        <div className="seo-editor-review-history__note">{entry.note}</div>
                                    ) : null}
                                </li>
                            ))}
                        </ul>
                    </div>
                ) : null}

                {!state.analysisFailed ? (
                    <div className="seo-issue-popover__note-wrap">
                        <textarea
                            value={note}
                            onChange={(event) => setNote(event.target.value)}
                            maxLength={NOTE_MAX_LENGTH}
                            disabled={busy}
                            rows={3}
                            placeholder="Nhập góp ý duyệt bài (tùy chọn)..."
                            className="seo-issue-popover__textarea"
                            data-seo-issue-note
                        />
                        <div className="seo-issue-popover__counter-note">
                            {note.length} / {NOTE_MAX_LENGTH}
                        </div>
                    </div>
                ) : null}
            </div>

            <div className="seo-issue-popover__footer">
                <button
                    type="button"
                    className="seo-issue-popover__btn seo-issue-popover__btn--ghost"
                    onClick={onClose}
                    disabled={busy}
                >
                    Đóng
                </button>
                {isSaveClose ? (
                    <button
                        type="button"
                        className="seo-issue-popover__btn seo-issue-popover__btn--secondary"
                        onClick={handleLeaveWithoutApprove}
                        disabled={busy}
                        data-seo-issue-leave
                    >
                        Rời trang mà không duyệt
                    </button>
                ) : null}
                {!state.analysisFailed ? (
                    <button
                        type="button"
                        className={`seo-issue-popover__btn ${isPassing ? 'seo-issue-popover__btn--primary' : 'seo-issue-popover__btn--warning'}`}
                        onClick={handleApprove}
                        disabled={busy}
                        data-seo-issue-approve
                    >
                        {busy ? 'Đang duyệt…' : (isPassing ? 'Duyệt bài' : 'Vẫn duyệt bài')}
                    </button>
                ) : null}
            </div>
        </div>
    );

    return createPortal(content, document.body);
}
