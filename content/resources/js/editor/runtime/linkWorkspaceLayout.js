/**
 * Link Assistant workspace layout — follows the existing active widget state (editorRuntimeNavigation).
 *
 * Active widget "links"  -> body.seo-link-workspace: Article Editor | Link Assistant 50/50, Outline and the
 *                           other main-column content widgets hidden (CSS only), widget dock kept.
 * Any other widget/close -> class removed, default layout back.
 *
 * Pure CSS toggle: nothing is unmounted/remounted, so unsaved content, selection, cursor, Semantic Tag
 * groups and target results survive switching back and forth. No extra mode, button or modal.
 */
export const LINK_WORKSPACE_CLASS = 'seo-link-workspace';
export const LINK_WORKSPACE_PANELS = Object.freeze(['links']);

/**
 * @param {string|null|undefined} panelId
 * @returns {boolean}
 */
export function isLinkWorkspacePanel(panelId) {
    return LINK_WORKSPACE_PANELS.includes(String(panelId ?? '').trim().toLowerCase());
}

/**
 * @param {{ body?: { classList: DOMTokenList } }|null} doc
 * @param {(listener: (panelId: string|null) => void) => () => void} subscribe  subscribeEditorNavigation
 * @param {() => string|null} getPanel  getActivePanel
 * @returns {() => void} uninstall (restores the default layout)
 */
export function installLinkWorkspaceLayout(doc, subscribe, getPanel) {
    const body = doc?.body;
    if (!body?.classList || typeof subscribe !== 'function') {
        return () => {};
    }
    const apply = (panelId) => {
        body.classList.toggle(LINK_WORKSPACE_CLASS, isLinkWorkspacePanel(panelId));
    };
    apply(typeof getPanel === 'function' ? getPanel() : null);
    const unsubscribe = subscribe((panelId) => apply(panelId));

    return () => {
        unsubscribe();
        body.classList.remove(LINK_WORKSPACE_CLASS);
    };
}
