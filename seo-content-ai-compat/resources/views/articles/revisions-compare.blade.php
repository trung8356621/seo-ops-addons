<!DOCTYPE html>
<html lang="vi">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="csrf-token" content="{{ csrf_token() }}">
    <title>So sánh phiên bản — {{ $article->title }}</title>
    <style>
        * { box-sizing: border-box; }
        [x-cloak] { display: none !important; }
        body {
            margin: 0;
            font-family: system-ui, -apple-system, "Segoe UI", Roboto, sans-serif;
            font-size: 14px;
            line-height: 1.5;
            color: #111827;
            background: #f3f4f6;
        }
        .seo-rev-bar {
            position: sticky;
            top: 0;
            z-index: 20;
            display: flex;
            flex-wrap: wrap;
            align-items: center;
            justify-content: space-between;
            gap: 0.75rem;
            padding: 0.75rem 1.25rem;
            background: #111827;
            color: #f9fafb;
        }
        .seo-rev-bar a { color: #93c5fd; text-decoration: none; }
        .seo-rev-bar a:hover { text-decoration: underline; }
        .seo-rev-bar__actions { display: flex; flex-wrap: wrap; gap: 0.5rem; }
        .seo-rev-restore-btn {
            border: 0;
            border-radius: 6px;
            padding: 0.5rem 1rem;
            font-size: 0.875rem;
            font-weight: 600;
            cursor: pointer;
            background: #059669;
            color: #fff;
        }
        .seo-rev-restore-btn.is-secondary { background: #374151; }
        .seo-rev-restore-btn:disabled {
            opacity: 0.45;
            cursor: not-allowed;
        }
        .seo-rev-banner {
            margin: 1rem 1rem 0;
            padding: 0.75rem 1rem;
            border-radius: 8px;
            border: 1px solid #fcd34d;
            background: #fffbeb;
            color: #92400e;
        }
        .seo-rev-banner.is-error { border-color: #fca5a5; background: #fef2f2; color: #991b1b; }
        .seo-rev-banner.is-info { border-color: #93c5fd; background: #eff6ff; color: #1e40af; }
        .seo-rev-banner button {
            margin-left: 0.5rem;
            border: 1px solid currentColor;
            background: transparent;
            color: inherit;
            border-radius: 6px;
            padding: 0.2rem 0.6rem;
            cursor: pointer;
        }
        .seo-rev-grid {
            display: grid;
            grid-template-columns: 1fr 1fr;
            gap: 1rem;
            padding: 1rem;
            min-height: calc(100vh - 56px);
        }
        @media (max-width: 960px) {
            .seo-rev-grid { grid-template-columns: 1fr; }
        }
        .seo-rev-panel {
            background: #fff;
            border: 1px solid #e5e7eb;
            border-radius: 8px;
            display: flex;
            flex-direction: column;
            min-height: 420px;
            overflow: hidden;
        }
        .seo-rev-panel__head {
            padding: 0.75rem 1rem;
            border-bottom: 1px solid #e5e7eb;
            background: #f9fafb;
            font-weight: 600;
        }
        .seo-rev-panel__head.is-past { background: #eff6ff; color: #1d4ed8; }
        .seo-rev-panel__head.is-local { background: #fff7ed; color: #c2410c; }
        .seo-rev-panel__head.is-current { background: #ecfdf5; color: #047857; }
        .seo-rev-panel__tools {
            padding: 0.75rem 1rem;
            border-bottom: 1px solid #e5e7eb;
        }
        .seo-rev-facts {
            margin: 0;
            padding: 0.6rem 1rem;
            border-bottom: 1px solid #e5e7eb;
            font-size: 0.8125rem;
            color: #4b5563;
            display: flex;
            flex-wrap: wrap;
            gap: 0.25rem 1rem;
        }
        .seo-rev-facts span strong { color: #111827; font-weight: 600; }
        .seo-rev-select {
            width: 100%;
            border: 1px solid #d1d5db;
            border-radius: 6px;
            padding: 0.5rem 0.65rem;
            font-size: 0.875rem;
            background: #fff;
        }
        .seo-rev-panel__body {
            padding: 1rem 1.25rem 1.5rem;
            overflow: auto;
            flex: 1;
        }
        .seo-rev-empty {
            color: #6b7280;
            font-size: 0.875rem;
            padding: 1rem 0;
        }
        .seo-rev-title {
            font-size: 1.375rem;
            line-height: 1.3;
            font-weight: 700;
            margin: 0 0 1rem;
        }
        .seo-rev-seo {
            margin-bottom: 1rem;
            padding: 0.75rem;
            border-radius: 6px;
            background: #f9fafb;
            border: 1px solid #e5e7eb;
            font-size: 0.8125rem;
        }
        .seo-rev-seo dt {
            font-weight: 600;
            color: #374151;
            margin-top: 0.35rem;
        }
        .seo-rev-seo dt:first-child { margin-top: 0; }
        .seo-rev-seo dd {
            margin: 0.15rem 0 0;
            color: #4b5563;
            word-break: break-word;
        }
        .seo-rev-seo .is-inherited { color: #9ca3af; font-style: italic; }
        .is-diff { background: #fef9c3; border-radius: 3px; box-shadow: 0 0 0 2px #fef9c3; }
        .seo-rev-diff-summary { font-size: 0.8125rem; color: #92400e; margin: 0 0 0.75rem; }
        .seo-rev-content {
            font-size: 0.9375rem;
            line-height: 1.65;
            color: #1f2937;
        }
        .seo-rev-content > .seo-rev-diff-block {
            background: #fef9c3;
            outline: 2px solid #fde68a;
            outline-offset: 2px;
            border-radius: 2px;
        }
        .seo-rev-content img { max-width: 100%; height: auto; }
        .seo-rev-content table { width: 100%; border-collapse: collapse; }
        .seo-rev-content th,
        .seo-rev-content td { border: 1px solid #e5e7eb; padding: 0.4rem; }
        .seo-rev-loading { color: #6b7280; font-size: 0.875rem; }
        .seo-rev-modal {
            position: fixed;
            inset: 0;
            z-index: 50;
            display: flex;
            align-items: center;
            justify-content: center;
            background: rgba(17, 24, 39, 0.55);
            padding: 1rem;
        }
        .seo-rev-modal__box {
            width: min(100%, 460px);
            background: #fff;
            border-radius: 8px;
            padding: 1.25rem;
            box-shadow: 0 10px 25px rgba(0,0,0,.15);
        }
        .seo-rev-modal__actions {
            display: flex;
            justify-content: flex-end;
            gap: 0.5rem;
            margin-top: 1rem;
        }
        .seo-rev-modal__btn {
            border-radius: 6px;
            padding: 0.45rem 0.85rem;
            font-size: 0.875rem;
            cursor: pointer;
            border: 1px solid #d1d5db;
            background: #fff;
        }
        .seo-rev-modal__btn.is-primary {
            background: #059669;
            border-color: #059669;
            color: #fff;
        }
        .seo-rev-modal__btn:disabled { opacity: 0.5; cursor: not-allowed; }
    </style>
</head>
<body
    x-data="seoRevisionCompare({
        articleId: @js((int) $article->id),
        revisions: @js($revisions),
        current: @js($current),
        currentMeta: @js($currentMeta ?? []),
        restoreUrl: @js($restoreUrl),
        editUrl: @js($editUrl),
        detailUrlTemplate: @js(str_replace('__REVISION__', '{id}', $revisionDetailUrlTemplate)),
        conflictMode: @js((bool) ($conflictMode ?? false)),
        resolveConflictUrl: @js($resolveConflictUrl ?? ''),
        currentUserId: @js((int) ($currentUserId ?? 0)),
    })"
>
    <header class="seo-rev-bar">
        <a href="{{ $editUrl }}">← Quay lại trang sửa bài</a>
        <div class="seo-rev-bar__actions">
            <template x-if="isLocalSelected()">
                <div class="seo-rev-bar__actions">
                    <button
                        type="button"
                        class="seo-rev-restore-btn"
                        data-seo-conflict-choice="local"
                        x-bind:disabled="resolving"
                        x-on:click="confirmChoice = 'local'"
                    >
                        Sử dụng bản local
                    </button>
                    <button
                        type="button"
                        class="seo-rev-restore-btn is-secondary"
                        data-seo-conflict-choice="server"
                        x-bind:disabled="resolving"
                        x-on:click="confirmChoice = 'server'"
                    >
                        Giữ bản server
                    </button>
                </div>
            </template>
            <template x-if="!isLocalSelected()">
                <button
                    type="button"
                    class="seo-rev-restore-btn"
                    x-bind:disabled="!selectedRevisionId || restoring"
                    x-on:click="confirmOpen = true"
                >
                    ✅ Xác nhận khôi phục phiên bản
                </button>
            </template>
        </div>
    </header>

    <template x-if="conflictMode && localSnapshot">
        <div class="seo-rev-banner">
            Bài viết đã thay đổi trên server trong khi trình duyệt này còn bản chưa lưu.
            So sánh bản local (bên trái) với bản hiện tại trên server (bên phải), rồi chọn bản cần giữ.
            Bản không được chọn sẽ được lưu thành backup và vẫn khôi phục được từ trang này.
            Không có nội dung nào được tự động gộp hay đồng bộ lên website.
        </div>
    </template>
    <template x-if="conflictMode && !localSnapshot">
        <div class="seo-rev-banner is-info">
            Không tìm thấy bản nháp local cho bài viết này trên trình duyệt hiện tại (có thể đã được xử lý).
            Bạn vẫn có thể so sánh và khôi phục các phiên bản đã lưu.
        </div>
    </template>
    <template x-if="resolveMessage">
        <div class="seo-rev-banner" x-bind:class="resolveMessageKind === 'error' ? 'is-error' : 'is-info'">
            <span x-text="resolveMessage"></span>
            <template x-if="resolveNeedsReload">
                <button type="button" x-on:click="window.location.reload()">Tải lại để so sánh bản mới nhất</button>
            </template>
        </div>
    </template>

    <div class="seo-rev-grid">
        <section class="seo-rev-panel">
            <div
                class="seo-rev-panel__head"
                x-bind:class="isLocalSelected() ? 'is-local' : 'is-past'"
                x-text="isLocalSelected() ? 'Bản nháp local (chưa lưu lên server)' : 'Phiên bản cũ (Lịch sử)'"
            ></div>
            <div class="seo-rev-panel__tools">
                <x-select
                    class="seo-rev-select"
                    x-model="selectedRevisionId"
                    x-on:change="loadRevision()"
                >
                    <option value="">— Chọn phiên bản —</option>
                    <template x-for="item in options" x-bind:key="item.id">
                        <option x-bind:value="item.id" x-text="item.label" x-bind:selected="String(item.id) === String(selectedRevisionId)"></option>
                    </template>
                </x-select>
            </div>
            <template x-if="isLocalSelected() && localSnapshot">
                <p class="seo-rev-facts">
                    <span>Nguồn: <strong>Bản nháp local – trình duyệt này</strong></span>
                    <span x-show="localSnapshot.saved_at">Cập nhật: <strong x-text="formatDate(localSnapshot.saved_at)"></strong></span>
                    <span>Người lưu: <strong>Tài khoản hiện tại</strong></span>
                    <span x-show="localSnapshot.base_document_version">Soạn trên phiên bản: <strong x-text="'#' + localSnapshot.base_document_version"></strong></span>
                </p>
            </template>
            <div class="seo-rev-panel__body">
                <template x-if="loadingRevision">
                    <p class="seo-rev-loading">Đang tải phiên bản…</p>
                </template>
                <template x-if="!loadingRevision && !pastPreview">
                    <p class="seo-rev-empty">Chọn một phiên bản từ danh sách để xem nội dung cũ.</p>
                </template>
                <template x-if="!loadingRevision && pastPreview">
                    <div>
                        <p class="seo-rev-diff-summary" x-show="diff.blocks > 0 || diff.fields.length > 0"
                           x-text="diffSummary()"></p>
                        <h1 class="seo-rev-title" x-bind:class="{ 'is-diff': diff.fields.includes('title') }"
                            x-text="pastPreview.title || @js(__('(No title)'))"></h1>
                        <dl class="seo-rev-seo">
                            <template x-for="field in metaFields" x-bind:key="field.key">
                                <div>
                                    <dt x-text="field.label"></dt>
                                    <dd
                                        x-bind:class="{ 'is-diff': diff.fields.includes(field.key), 'is-inherited': (pastPreview.inherited || []).includes(field.key) }"
                                        x-text="displayMeta(pastPreview, field.key)"
                                    ></dd>
                                </div>
                            </template>
                        </dl>
                        <div class="seo-rev-content" x-html="diff.leftHtml"></div>
                    </div>
                </template>
            </div>
        </section>

        <section class="seo-rev-panel">
            <div class="seo-rev-panel__head is-current">Phiên bản hiện tại trên server</div>
            <p class="seo-rev-facts">
                <span x-show="currentMeta.document_version">Phiên bản: <strong x-text="'#' + currentMeta.document_version"></strong></span>
                <span x-show="currentMeta.updated_at">Cập nhật: <strong x-text="currentMeta.updated_at"></strong></span>
                <span x-show="currentMeta.saved_by">Người lưu: <strong x-text="currentMeta.saved_by"></strong></span>
                <span x-show="currentMeta.source">Nguồn: <strong x-text="currentMeta.source"></strong></span>
            </p>
            <div class="seo-rev-panel__body">
                <h1 class="seo-rev-title" x-bind:class="{ 'is-diff': pastPreview && diff.fields.includes('title') }"
                    x-text="current.title || @js(__('(No title)'))"></h1>
                <dl class="seo-rev-seo">
                    <template x-for="field in metaFields" x-bind:key="field.key">
                        <div>
                            <dt x-text="field.label"></dt>
                            <dd x-bind:class="{ 'is-diff': pastPreview && diff.fields.includes(field.key) }"
                                x-text="displayMeta(current, field.key)"></dd>
                        </div>
                    </template>
                </dl>
                <div class="seo-rev-content" x-html="pastPreview ? diff.rightHtml : (current.content || '')"></div>
            </div>
        </section>
    </div>

    <div class="seo-rev-modal" x-show="confirmOpen" x-cloak>
        <div class="seo-rev-modal__box" x-on:click.outside="confirmOpen = false">
            <h2 style="margin:0 0 .5rem;font-size:1rem;">Xác nhận khôi phục</h2>
            <p style="margin:0;color:#4b5563;">
                Bạn có chắc chắn muốn ghi đè nội dung hiện tại bằng phiên bản này không?
            </p>
            <div class="seo-rev-modal__actions">
                <button type="button" class="seo-rev-modal__btn" x-on:click="confirmOpen = false">Hủy</button>
                <button type="button" class="seo-rev-modal__btn is-primary" x-on:click="submitRestore()">Khôi phục</button>
            </div>
        </div>
    </div>

    <div class="seo-rev-modal" x-show="confirmChoice" x-cloak>
        <div class="seo-rev-modal__box" x-on:click.outside="if (!resolving) confirmChoice = null">
            <h2 style="margin:0 0 .5rem;font-size:1rem;"
                x-text="confirmChoice === 'local' ? 'Sử dụng bản local?' : 'Giữ bản server?'"></h2>
            <p style="margin:0;color:#4b5563;" x-show="confirmChoice === 'local'">
                Bản local sẽ thay thế nội dung hiện tại trong hệ thống SEO (không đồng bộ lên website).
                Bản server hiện tại được lưu thành backup và vẫn khôi phục được từ trang này.
            </p>
            <p style="margin:0;color:#4b5563;" x-show="confirmChoice === 'server'">
                Nội dung trên server được giữ nguyên. Bản local được lưu thành backup (chưa áp dụng)
                và vẫn khôi phục được từ trang này.
            </p>
            <div class="seo-rev-modal__actions">
                <button type="button" class="seo-rev-modal__btn" x-bind:disabled="resolving" x-on:click="confirmChoice = null">Hủy</button>
                <button type="button" class="seo-rev-modal__btn is-primary" x-bind:disabled="resolving"
                        x-on:click="submitConflictChoice()"
                        x-text="resolving ? 'Đang xử lý…' : 'Xác nhận'"></button>
            </div>
        </div>
    </div>

    <form x-ref="restoreForm" method="post" action="{{ $restoreUrl }}" style="display:none;">
        @csrf
        <input type="hidden" name="revision_id" x-bind:value="selectedRevisionId">
    </form>

    <script defer src="https://cdn.jsdelivr.net/npm/alpinejs@3.x.x/dist/cdn.min.js"></script>
    <script>
        const SEO_CONFLICT_SNAPSHOT_PREFIX = 'seo-article-conflict:';

        function seoRevisionBlocks(html) {
            const doc = new DOMParser().parseFromString(`<body>${html || ''}</body>`, 'text/html');
            return { doc, blocks: Array.from(doc.body.children) };
        }

        function seoRevisionBlockKey(el) {
            // Semantic signature: text + formatting tags + link/image targets. Ignores editor
            // re-serialization (whitespace next to tags, <figure> wrapper vs bare <img>, classes).
            const nodes = [el, ...el.querySelectorAll('*')];
            const tags = nodes
                .map((n) => n.tagName.toLowerCase())
                .filter((t) => !['figure', 'img', 'span', 'div', 'br'].includes(t));
            const refs = nodes
                .map((n) => n.getAttribute('src') || n.getAttribute('href') || '')
                .filter((v) => v !== '');
            const text = (el.textContent || '').replace(/ /g, ' ').replace(/\s+/g, '');

            return `${tags.join(',')}|${refs.join(',')}|${text}`;
        }

        /** Block-level diff: top-level blocks missing from the other side are highlighted. */
        function seoRevisionDiffHtml(leftHtml, rightHtml) {
            const left = seoRevisionBlocks(leftHtml);
            const right = seoRevisionBlocks(rightHtml);
            const count = (blocks) => {
                const map = new Map();
                blocks.forEach((el) => {
                    const key = seoRevisionBlockKey(el);
                    map.set(key, (map.get(key) || 0) + 1);
                });
                return map;
            };
            const mark = (blocks, otherCounts) => {
                const remaining = new Map(otherCounts);
                let changed = 0;
                blocks.forEach((el) => {
                    const key = seoRevisionBlockKey(el);
                    const n = remaining.get(key) || 0;
                    if (n > 0) {
                        remaining.set(key, n - 1);
                        return;
                    }
                    el.classList.add('seo-rev-diff-block');
                    changed += 1;
                });
                return changed;
            };
            const leftChanged = mark(left.blocks, count(right.blocks));
            const rightChanged = mark(right.blocks, count(left.blocks));

            return {
                leftHtml: left.doc.body.innerHTML,
                rightHtml: right.doc.body.innerHTML,
                blocks: Math.max(leftChanged, rightChanged),
            };
        }

        function seoRevisionCompare(config) {
            return {
                articleId: config.articleId,
                revisions: Array.isArray(config.revisions) ? config.revisions : [],
                current: config.current ?? {},
                currentMeta: config.currentMeta ?? {},
                restoreUrl: config.restoreUrl,
                editUrl: config.editUrl,
                detailUrlTemplate: config.detailUrlTemplate,
                conflictMode: config.conflictMode === true,
                resolveConflictUrl: config.resolveConflictUrl || '',
                currentUserId: Number(config.currentUserId || 0),
                metaFields: [
                    { key: 'seo_title', label: 'SEO Title' },
                    { key: 'slug', label: 'Slug' },
                    { key: 'meta_description', label: 'Meta Description' },
                    { key: 'focus_keyword', label: 'Focus Keyword' },
                    { key: 'seo_score', label: 'SEO Score' },
                ],
                options: [],
                localSnapshot: null,
                selectedRevisionId: '',
                pastPreview: null,
                diff: { leftHtml: '', rightHtml: '', blocks: 0, fields: [] },
                loadingRevision: false,
                restoring: false,
                confirmOpen: false,
                confirmChoice: null,
                resolving: false,
                resolveMessage: '',
                resolveMessageKind: 'info',
                resolveNeedsReload: false,

                init() {
                    this.options = [...this.revisions];
                    if (!this.conflictMode) {
                        return;
                    }
                    const snapshot = this.readLocalSnapshot();
                    if (!snapshot) {
                        return;
                    }
                    this.localSnapshot = snapshot;
                    // Local draft goes first so it is compared directly with the current server version.
                    this.options = [
                        { id: 'local', label: `★ Bản nháp local (chưa lưu) – ${this.formatDate(snapshot.saved_at) || 'trình duyệt này'}` },
                        ...this.revisions,
                    ];
                    this.selectedRevisionId = 'local';
                    this.setPreview(this.buildLocalPreview(snapshot));
                },

                readLocalSnapshot() {
                    try {
                        const raw = window.localStorage.getItem(SEO_CONFLICT_SNAPSHOT_PREFIX + this.articleId);
                        const data = raw ? JSON.parse(raw) : null;
                        if (!data || typeof data.content !== 'string' || data.content.trim() === '') {
                            return null;
                        }
                        if (Number(data.article_id) !== Number(this.articleId)) {
                            return null;
                        }
                        const owner = Number(data.user_id || 0);
                        if (owner > 0 && this.currentUserId > 0 && owner !== this.currentUserId) {
                            return null;
                        }
                        return data;
                    } catch (error) {
                        return null;
                    }
                },

                buildLocalPreview(snapshot) {
                    const serverMeta = this.current.seo_meta || {};
                    const inherited = ['meta_description', 'focus_keyword', 'seo_score'];
                    const title = typeof snapshot.title === 'string' && snapshot.title.trim() !== ''
                        ? snapshot.title.trim()
                        : null;
                    const slug = typeof snapshot.slug === 'string' && snapshot.slug.trim() !== ''
                        ? snapshot.slug.trim()
                        : null;
                    if (!title) inherited.push('seo_title');
                    if (!slug) inherited.push('slug');

                    return {
                        title: title || this.current.title || '',
                        content: snapshot.content,
                        seo_meta: {
                            ...serverMeta,
                            seo_title: title || serverMeta.seo_title || '',
                            slug: slug || serverMeta.slug || '',
                        },
                        inherited,
                    };
                },

                isLocalSelected() {
                    return this.conflictMode && this.localSnapshot !== null && this.selectedRevisionId === 'local';
                },

                formatDate(value) {
                    if (!value) return '';
                    const d = new Date(value);
                    if (Number.isNaN(d.getTime())) return '';
                    return d.toLocaleString('vi-VN', { hour12: false });
                },

                displayMeta(source, key) {
                    const value = source?.seo_meta?.[key];
                    const text = value === null || value === undefined || value === '' ? '—' : String(value);
                    if ((source?.inherited || []).includes(key)) {
                        return `${text} (giữ giá trị server – bản local không lưu trường này)`;
                    }
                    return text;
                },

                setPreview(preview) {
                    this.pastPreview = preview;
                    if (!preview) {
                        this.diff = { leftHtml: '', rightHtml: '', blocks: 0, fields: [] };
                        return;
                    }
                    const fields = [];
                    if (String(preview.title || '').trim() !== String(this.current.title || '').trim()) {
                        fields.push('title');
                    }
                    this.metaFields.forEach((field) => {
                        const left = preview.seo_meta?.[field.key] ?? '';
                        const right = this.current.seo_meta?.[field.key] ?? '';
                        if (String(left ?? '').trim() !== String(right ?? '').trim()) {
                            fields.push(field.key);
                        }
                    });
                    let result = { leftHtml: preview.content || '', rightHtml: this.current.content || '', blocks: 0 };
                    try {
                        result = seoRevisionDiffHtml(preview.content || '', this.current.content || '');
                    } catch (error) {
                        // Diff is a visual aid only.
                    }
                    this.diff = { ...result, fields };
                },

                diffSummary() {
                    const parts = [];
                    if (this.diff.fields.length > 0) parts.push(`${this.diff.fields.length} trường khác nhau`);
                    if (this.diff.blocks > 0) parts.push(`${this.diff.blocks} khối nội dung khác nhau`);
                    return `Khác biệt so với bản server: ${parts.join(', ')} (được tô vàng).`;
                },

                async loadRevision() {
                    if (this.selectedRevisionId === 'local' && this.localSnapshot) {
                        this.setPreview(this.buildLocalPreview(this.localSnapshot));
                        return;
                    }
                    const id = Number(this.selectedRevisionId || 0);
                    if (id <= 0) {
                        this.setPreview(null);
                        return;
                    }

                    this.loadingRevision = true;

                    try {
                        const url = this.detailUrlTemplate.replace('{id}', String(id));
                        const response = await fetch(url, {
                            headers: {
                                Accept: 'application/json',
                                'X-Requested-With': 'XMLHttpRequest',
                            },
                            credentials: 'same-origin',
                        });

                        if (!response.ok) {
                            this.setPreview(null);
                            return;
                        }

                        const data = await response.json();
                        this.setPreview(data?.revision ?? null);
                    } catch (error) {
                        console.warn(@js(__('Unable to download revision')), error);
                        this.setPreview(null);
                    } finally {
                        this.loadingRevision = false;
                    }
                },

                submitRestore() {
                    if (!this.selectedRevisionId || this.selectedRevisionId === 'local' || this.restoring) {
                        return;
                    }

                    this.restoring = true;
                    this.confirmOpen = false;
                    this.$refs.restoreForm.submit();
                },

                clearLocalDraft() {
                    const keys = Array.isArray(this.localSnapshot?.draft_keys) ? this.localSnapshot.draft_keys : [];
                    try {
                        keys.forEach((key) => {
                            if (typeof key === 'string' && key !== '') {
                                window.localStorage.removeItem(key);
                            }
                        });
                        window.localStorage.removeItem(SEO_CONFLICT_SNAPSHOT_PREFIX + this.articleId);
                    } catch (error) {
                        // ignore
                    }
                },

                async submitConflictChoice() {
                    const choice = this.confirmChoice;
                    if (!choice || this.resolving || !this.localSnapshot || !this.resolveConflictUrl) {
                        return;
                    }
                    this.resolving = true;
                    this.resolveMessage = '';
                    this.resolveNeedsReload = false;

                    let response = null;
                    let data = null;
                    try {
                        response = await fetch(this.resolveConflictUrl, {
                            method: 'POST',
                            credentials: 'same-origin',
                            headers: {
                                Accept: 'application/json',
                                'Content-Type': 'application/json',
                                'X-Requested-With': 'XMLHttpRequest',
                                'X-CSRF-TOKEN': document.querySelector('meta[name="csrf-token"]')?.content || '',
                            },
                            body: JSON.stringify({
                                choice,
                                // The version the user compared against: server re-checks it under lock.
                                expected_document_version: Number(this.currentMeta.document_version || 0),
                                local: {
                                    content: this.localSnapshot.content,
                                    title: this.localSnapshot.title || null,
                                    slug: this.localSnapshot.slug || null,
                                    saved_at: this.localSnapshot.saved_at || null,
                                    base_document_version: Number(this.localSnapshot.base_document_version || 0) || null,
                                },
                            }),
                        });
                        data = await response.json().catch(() => null);
                    } catch (error) {
                        response = null;
                    }

                    if (response && response.ok && data?.success === true) {
                        // Only now (resolution saved) is the local draft removed.
                        this.clearLocalDraft();
                        window.location.assign(data.edit_url || this.editUrl);
                        return;
                    }

                    this.resolving = false;
                    this.confirmChoice = null;
                    this.resolveMessageKind = 'error';
                    const code = String(data?.code || '');
                    if (response && response.status === 409 && code === 'article_document_version_conflict') {
                        const v = data?.actual_document_version ? ` (#${data.actual_document_version})` : '';
                        this.resolveMessage = `Bản trên server vừa thay đổi${v} trong lúc bạn so sánh. Chưa có gì bị ghi đè và bản local vẫn được giữ.`;
                        this.resolveNeedsReload = true;
                    } else if (response && (response.status === 423 || code.includes('locked'))) {
                        this.resolveMessage = 'Bài viết đang được người khác chỉnh sửa. Bản local vẫn được giữ, vui lòng thử lại sau.';
                    } else {
                        this.resolveMessage = 'Không lưu được lựa chọn. Bản local vẫn được giữ nguyên, vui lòng thử lại.'
                            + (data?.message ? ` (${data.message})` : '');
                    }
                },
            };
        }
    </script>
</body>
</html>
