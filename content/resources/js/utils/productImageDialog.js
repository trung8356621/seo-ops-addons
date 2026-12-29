/**
 * What the "Tạo ảnh album sản phẩm" dialog shows when it opens. Per field, first match wins:
 * asked for by the opener → typed by the user earlier on this page → the page itself (focus keyword, its categories, its
 * stored design description). A field the user emptied stays empty. What is missing is left to the user, never guessed.
 */
const text = (value) => String(value ?? '').trim();

export function productContextFromMeta(meta) {
    const ids = meta?.product_context?.category_ids;

    return {
        description: text(meta?.product_context?.description),
        categoryIds: Array.isArray(ids) ? ids.map(Number) : [],
    };
}

export function productDialogPrefill({ detail = {}, draft = {}, context = null, keyword = '' }) {
    const description = text(context?.description);

    return {
        custom: text(detail.loaiSanPhamCustom) || (draft.custom ?? text(keyword)),
        prompt: text(detail.prompt) || (draft.prompt ?? (description === text(keyword) ? '' : description)),
    };
}

/** Only the categories saved on the article. None is offered when it has none: the article gets one in its publishing section. */
export function productDialogCategories({ options = [], categoryIds = [], draft = {} }) {
    const own = options.filter((option) => categoryIds.includes(Number(option.id)));
    const typed = own.some((option) => String(option.id) === text(draft.category)) ? text(draft.category) : '';

    return { options: own, fromPage: own.length > 0, selected: typed || (own.length > 0 ? String(own[0].id) : '') };
}
