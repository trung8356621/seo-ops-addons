/**
 * Is an image of the text a real one? The server decides (ArticleBodyImageInspector: files, media library, WordPress)
 * and sends its answer with the media snapshot; the Image Assistant and the SEO score both read it here.
 * An image that was put in after the last snapshot is not known yet and counts, until the server says otherwise.
 */
import { getMediaSnapshot } from './articleEditorMediaSnapshot.js';

/** Same words as ArticleBodyImageInspector::isPlaceholder(). */
const PLACEHOLDER_SRC = /placeholder|^data:image\/svg|^blob:/i;

export function isPlaceholderSrc(src) {
    const value = String(src ?? '').trim();

    return value === '' || value === '#' || PLACEHOLDER_SRC.test(value);
}

/** The same file under every address it can have: with or without domain, with or without a query. */
export function bodyImageKey(src) {
    const value = String(src ?? '').trim();
    const file = value.match(/uploads\/seo_media\/[^?#]+/i)?.[0] ?? '';
    if (file === '') {
        return value;
    }
    try {
        return decodeURIComponent(file);
    } catch {
        return file;
    }
}

/**
 * @returns {{ state: string, usable: boolean, mediaId: number|null, wpAttachmentId: number|null, reason: string }}
 */
export function describeBodyImage(articleId, src) {
    if (isPlaceholderSrc(src)) {
        return { state: 'placeholder', usable: false, mediaId: null, wpAttachmentId: null, reason: 'chỉ là khung giữ chỗ, chưa có ảnh thật' };
    }
    const key = bodyImageKey(src);
    const items = Number(articleId) > 0 ? getMediaSnapshot(articleId)?.content_images?.items : null;
    const known = (Array.isArray(items) ? items : []).find((item) => bodyImageKey(item?.url) === key);

    return {
        state: String(known?.state || 'ok'),
        usable: known?.exists !== false,
        mediaId: Number(known?.media_id) || null,
        wpAttachmentId: Number(known?.wp_attachment_id) || null,
        reason: String(known?.reason || ''),
    };
}

/** "Ảnh 2 (#1551)": the place in the text and the number in the media library. */
export function bodyImageLabel(image) {
    const name = image.mediaId ? `#${image.mediaId}` : decodeFileName(image.src);

    return `Ảnh ${image.number}${name ? ` (${name})` : ''}`;
}

function decodeFileName(src) {
    const value = String(src ?? '');

    return /^(data|blob):/i.test(value) ? '' : bodyImageKey(value).split(/[?#]/)[0].split('/').pop();
}
