/**
 * What the "Tạo ảnh album sản phẩm" dialog shows when it opens. Per field, first match wins:
 * asked for by the opener → typed by the user earlier on this page → product context from the server → main keyword.
 * A field the user emptied stays empty.
 */
const text = (value) => String(value ?? '').trim();

export function productContextFromMeta(meta) {
    return {
        productType: text(meta?.product_context?.product_type),
        description: text(meta?.product_context?.description),
    };
}

export function productDialogPrefill({ detail = {}, draft = {}, context = null, keyword = '' }) {
    const description = text(context?.description);

    return {
        custom: text(detail.loaiSanPhamCustom) || (draft.custom ?? (text(context?.productType) || text(keyword))),
        prompt: text(detail.prompt) || (draft.prompt ?? (description === text(keyword) ? '' : description)),
    };
}
