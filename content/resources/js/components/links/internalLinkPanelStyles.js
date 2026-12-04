/**
 * Internal Link panel styles. Injected once at runtime so the locked regions of article-editor.css are
 * never touched (widget lock guard fingerprints that file).
 */
const STYLE_ID = 'seo-internal-link-panel-style';

const CSS = `
.seo-il { display: flex; flex-direction: column; gap: 8px; min-width: 0; }
.seo-il__toolbar { display: flex; gap: 6px; align-items: center; }
.seo-il__search { flex: 1 1 auto; min-width: 0; height: 28px; padding: 2px 8px; font-size: 12px; border: 1px solid #d1d5db; border-radius: 6px; background: #fff; color: inherit; }
.seo-il__icon-btn { display: inline-flex; align-items: center; justify-content: center; gap: 4px; height: 28px; padding: 0 8px; font-size: 12px; border: 1px solid #d1d5db; border-radius: 6px; background: #fff; color: #374151; cursor: pointer; white-space: nowrap; }
.seo-il__icon-btn:disabled { opacity: .55; cursor: default; }
.seo-il__icon-btn.is-primary { background: #2563eb; border-color: #2563eb; color: #fff; }
.seo-il__chips { display: flex; flex-wrap: wrap; gap: 4px; max-height: 148px; overflow-y: auto; padding: 1px; }
.seo-il__chip { display: inline-flex; align-items: center; gap: 4px; max-width: 100%; padding: 2px 8px; font-size: 12px; line-height: 20px; border: 1px solid #d1d5db; border-radius: 999px; background: #f9fafb; color: #111827; cursor: pointer; }
.seo-il__chip > span:first-child { overflow: hidden; text-overflow: ellipsis; white-space: nowrap; max-width: 170px; }
.seo-il__chip.is-active { border-color: #2563eb; background: #eff6ff; color: #1d4ed8; }
.seo-il__chip.is-edited { border-style: dashed; }
.seo-il__chip-count { font-size: 11px; color: #6b7280; }
.seo-il__chip { padding: 0 2px 0 0; gap: 0; }
.seo-il__chip-main { display: inline-flex; align-items: center; gap: 4px; min-width: 0; padding: 2px 4px 2px 8px; font: inherit; color: inherit; background: none; border: 0; border-radius: 999px; cursor: pointer; }
.seo-il__chip-main > span:first-child { overflow: hidden; text-overflow: ellipsis; white-space: nowrap; max-width: 170px; }
.seo-il__chip-x { display: inline-flex; align-items: center; justify-content: center; width: 18px; height: 18px; padding: 0; color: #9ca3af; background: none; border: 0; border-radius: 999px; cursor: pointer; }
.seo-il__chip-x:hover { color: #b91c1c; background: #fee2e2; }
.seo-il__chip.is-custom { border-color: #c4b5fd; background: #faf5ff; }
.seo-il__chip.is-custom.is-active { border-color: #7c3aed; background: #ede9fe; color: #5b21b6; }
.seo-il__chip.is-hidden { opacity: .75; }
.seo-il__chip.is-priority-high { border-color: #86efac; background: #f0fdf4; }
.seo-il__chip.is-priority-medium { border-color: #fde68a; background: #fefce8; }
.seo-il__chip.is-priority-high.is-active, .seo-il__chip.is-priority-medium.is-active { border-color: #2563eb; }
.seo-il__target-title.is-priority-high { box-shadow: inset 3px 0 0 #86efac; padding-left: 6px; }
.seo-il__target-title.is-priority-medium { box-shadow: inset 3px 0 0 #fde68a; padding-left: 6px; }
.seo-il__new-tag { display: flex; gap: 4px; align-items: center; }
.seo-il__new-tag input { flex: 1; min-width: 0; font-size: 12px; padding: 3px 6px; border: 1px solid #d1d5db; border-radius: 6px; }
.seo-il__more { align-self: flex-start; display: inline-flex; align-items: center; gap: 2px; font-size: 12px; color: #2563eb; background: none; border: 0; padding: 0; cursor: pointer; }
.seo-il__note { margin: 0; font-size: 12px; color: #6b7280; }
.seo-il__note.is-error { color: #b91c1c; }
.seo-il__tag { border: 1px solid #e5e7eb; border-radius: 8px; padding: 8px; display: flex; flex-direction: column; gap: 6px; }
.seo-il__tag-head { display: flex; align-items: center; justify-content: space-between; gap: 6px; font-size: 12px; font-weight: 600; }
.seo-il__members { display: flex; flex-direction: column; gap: 2px; max-height: 220px; overflow-y: auto; margin: 0; padding: 0; list-style: none; }
.seo-il__member { display: flex; align-items: center; gap: 4px; min-width: 0; }
.seo-il__member-text { flex: 1 1 auto; min-width: 0; text-align: left; font-size: 12px; padding: 2px 6px; border-radius: 4px; border: 0; background: none; color: inherit; cursor: pointer; overflow: hidden; text-overflow: ellipsis; white-space: nowrap; }
.seo-il__member-text:hover { background: #f3f4f6; }
.seo-il__member-text.is-active { background: #fef9c3; }
.seo-il__member-text.is-zero { color: #9ca3af; }
.seo-il__member-count { font-size: 11px; color: #6b7280; white-space: nowrap; }
.seo-il__member-input { flex: 1 1 auto; min-width: 0; height: 24px; font-size: 12px; padding: 1px 6px; border: 1px solid #2563eb; border-radius: 4px; }
.seo-il__x { border: 0; background: none; color: #9ca3af; cursor: pointer; padding: 0 2px; line-height: 1; }
.seo-il__x:hover { color: #b91c1c; }
.seo-il__targets { display: flex; flex-direction: column; gap: 6px; margin: 0; padding: 0; list-style: none; }
.seo-il__target { border-top: 1px solid #f3f4f6; padding-top: 6px; display: flex; flex-direction: column; gap: 3px; min-width: 0; }
.seo-il__target-title { font-size: 12px; font-weight: 600; color: #111827; overflow-wrap: anywhere; }
.seo-il__target-url { font-size: 11px; color: #6b7280; overflow: hidden; text-overflow: ellipsis; white-space: nowrap; }
.seo-il__anchor { display: flex; flex-direction: column; gap: 2px; padding: 4px 6px; border-radius: 6px; background: #f9fafb; }
.seo-il__anchor-row { display: flex; align-items: center; gap: 4px; justify-content: space-between; }
.seo-il__anchor-phrase { font-size: 12px; font-weight: 600; overflow: hidden; text-overflow: ellipsis; white-space: nowrap; }
.seo-il__anchor-context { font-size: 11px; color: #6b7280; overflow-wrap: anywhere; }
.seo-il__anchor-actions { display: inline-flex; gap: 4px; flex: 0 0 auto; }
.seo-il__feedback { font-size: 11px; color: #6b7280; display: flex; align-items: center; gap: 4px; flex-wrap: wrap; }
.seo-il__feedback.is-ok { color: #047857; }
.seo-il__feedback.is-error { color: #b91c1c; }
.dark .seo-il__search, .dark .seo-il__icon-btn { background: #111827; border-color: #374151; color: #e5e7eb; }
.dark .seo-il__icon-btn.is-primary { background: #2563eb; border-color: #2563eb; color: #fff; }
.dark .seo-il__chip { background: #1f2937; border-color: #374151; color: #e5e7eb; }
.dark .seo-il__chip.is-active { background: #1e3a8a; border-color: #3b82f6; color: #dbeafe; }
.dark .seo-il__chip.is-custom { background: #2e1065; border-color: #6d28d9; }
.dark .seo-il__chip.is-priority-high { background: #052e16; border-color: #166534; }
.dark .seo-il__chip.is-priority-medium { background: #422006; border-color: #854d0e; }
.dark .seo-il__chip.is-priority-high.is-active, .dark .seo-il__chip.is-priority-medium.is-active { border-color: #3b82f6; }
.dark .seo-il__chip-x:hover { background: #450a0a; color: #fca5a5; }
.dark .seo-il__new-tag input { background: #111827; border-color: #374151; color: #e5e7eb; }
.dark .seo-il__tag { border-color: #374151; }
.dark .seo-il__member-text:hover { background: #1f2937; }
.dark .seo-il__member-text.is-active { background: #713f12; }
.dark .seo-il__target { border-color: #1f2937; }
.dark .seo-il__target-title { color: #f3f4f6; }
.dark .seo-il__anchor { background: #1f2937; }
`;

export function ensureInternalLinkPanelStyles() {
    if (typeof document === 'undefined' || document.getElementById(STYLE_ID)) {
        return;
    }
    const style = document.createElement('style');
    style.id = STYLE_ID;
    style.textContent = CSS;
    document.head.appendChild(style);
}
