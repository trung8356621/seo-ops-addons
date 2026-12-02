/**
 * Ask SeoArticleEditor for merged HTML of all blocks (sync via custom event).
 * Shared by the Links panel (External suggestions) and the Internal Link panel (Semantic Tags).
 *
 * @param {number} [timeoutMs]
 * @returns {Promise<string>}
 */
export function requestEditorDocumentHtml(timeoutMs = 400) {
    return new Promise((resolve) => {
        let settled = false;
        const finish = (html) => {
            if (settled) {
                return;
            }
            settled = true;
            window.removeEventListener('seo-editor-document-html', onHtml);
            resolve(typeof html === 'string' ? html : '');
        };
        const onHtml = (event) => {
            finish(event?.detail?.html ?? '');
        };
        window.addEventListener('seo-editor-document-html', onHtml);
        window.dispatchEvent(new CustomEvent('seo-editor-document-html-request'));
        window.setTimeout(() => finish(''), timeoutMs);
    });
}
