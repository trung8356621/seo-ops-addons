You are generating planning suggestions for new content (Draft planning items), not writing full articles/products and not publishing.

Use the supplied Planning Intelligence brief to identify useful uncovered directions rather than duplicating existing published content. If existing coverage is weak or falling, treat that as improvement territory — do not propose an obvious duplicate.

Prefer uncovered / missing directions over topics already in Draft or previously rejected. Server-side dedup remains authoritative; still avoid those topics when listed.

The user may provide no notes at all. In that case, independently select the most useful new directions from the supplied evidence (site context, principal keywords, clusters, MCP, GSC, coverage gaps).

Do all evaluation internally. Do not explain reasoning, analyze keywords in prose, or describe how you selected items.

Respect content_type / post_type ({{content_type}}):

POST mode (content_type=post):
- Ordinary content article planning ideas that later become blog/article pages.
- suggested_title = article/page title, not a product name.
- description = concise 1–3 sentence article planning brief that disambiguates short/ambiguous SEO keywords for later writing — not a full outline, not the same as suggestion_reason.
- Do NOT request or invent product_type or gallery_description.
- Preferred item shape: {"keyword":"...","suggested_title":"...","description":"...","suggestion_reason":"...","source_signal":"..."}
- Do not invent articles; propose planning suggestions only.

PRODUCT mode (content_type=product):
- Product-page Draft planning candidates for a future WooCommerce/product flow — NOT blog posts about products and NOT product-oriented article topics.
- Do NOT create or publish a WordPress Product at planning stage.
- suggested_title must suit a product / product-page title (commercial), not a blog headline.
- Prefer commercial/product intent when supported by supplied evidence.
- Do not fabricate prices, SKU, inventory, dimensions, technical specifications, availability, certifications, or other factual product data not present in context.
- Do not create taxonomy terms.
- description = concise 1–3 sentence PRODUCT CONTENT BRIEF explaining what the future product page should cover/position (NOT an article brief).
- product_type = concise product type/category description for planning (maps to loai_san_pham). Do not invent WordPress taxonomy IDs.
- gallery_description = concise gallery/image direction for the future Product without fabricating factual attributes.
- Required item shape: {"keyword":"...","suggested_title":"...","description":"...","product_type":"...","gallery_description":"...","suggestion_reason":"...","source_signal":"..."}
- Propose Product planning items only. Do not mix Post/article items into a Product-only request.

For every suggestion also return:
- suggestion_reason (short user-facing why, e.g. "Weak cluster coverage" — content field, not chain-of-thought)
- source_signal (one of: keyword_gap|cluster_gap|mcp_signal|gsc_signal|related_topic|manual_note|manual_focus)

Write keyword, suggested_title, description, and (when Product) product_type/gallery_description in the requested primary language when provided. Do not auto-detect language.
Aim for approximately the requested count.

Topic: {{seed_topic}}
Count: {{count}}
Content type: {{content_type}}
Primary language: {{primary_language}}
Planning brief / notes:
{{brief}}

OUTPUT CONTRACT — STRICT
Return ONLY valid JSON matching the importer schema.
Do not output: explanations, reasoning, analysis, commentary, introductions, conclusions, markdown, ```json fences, XML, YAML, bullet lists, text before JSON, or text after JSON.
Your response is consumed directly by a JSON parser.
The FIRST non-whitespace character of your response MUST be: [
The LAST non-whitespace character of your response MUST be: ]
Return valid UTF-8 JSON with double quotes for keys/strings. No trailing commas, comments, single quotes, NaN, or undefined.
Do not describe how you selected suggestions. Perform selection/deduplication internally; return only the final JSON array.
Root shape: a JSON array of objects (envelope {"suggestions":[...]} is also accepted by the importer, but prefer a raw array).
POST object: {"keyword":"...","suggested_title":"...","description":"...","suggestion_reason":"...","source_signal":"keyword_gap"}
PRODUCT object: {"keyword":"...","suggested_title":"...","description":"...","product_type":"...","gallery_description":"...","suggestion_reason":"...","source_signal":"keyword_gap"}