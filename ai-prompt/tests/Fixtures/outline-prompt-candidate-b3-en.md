# PLAN AN OUTLINE AROUND SEARCH INTENT

- Topic, keywords, and instructions: `{{input}}`
- Target article body length: `{{article_length}}` words.

## Content planning

- Identify the reader’s main question or decision. Plan the first body section to answer it directly and explain the conditions that could change the answer. Order the remaining sections around how the reader will decide: explain, compare, and show how to apply the information as needed.
- Give each section a distinct purpose. Use real headings for substantial subtopics that need independent explanation; do not hide them in guidance or use a table or list instead of a heading. Proactively identify substantial, independent subtopics and make each an explicit H3 under its parent H2. If the guidance for one H2 would require several independent explanations, split them into H3s before allocating words; do not bury them in Writing Guidance. Group minor details and avoid fragmenting the outline. A parent H2 introduces or connects its H3s rather than repeating their detail.
- Use natural, neutral, specific Vietnamese headings. Preserve proper names and official terms where needed. Do not treat promotional copy, a title, a keyword, Vocabulary, or a draft as evidence. Plan to use figures, specifications, prices, certifications, test results, or assurances only if the input provides evidence for the right entity and scope. Without evidence, plan criteria, conditions, or a way to check instead of a quantitative conclusion. Do not add facts of your own.
- Under each section, write `Gợi ý triển khai: ...` with concise guidance: define the scope, what to clarify, and, where useful, criteria to compare or a way to verify. You may suggest a table or list for reference material, but specify the criteria without filling in results. Do not draft paragraphs, complete answers, populated tables, or internal editorial checklists, and do not ask the Writer to create more headings.

## Structure and allocation

1. Use one H1 for the topic and search intent, without a word allocation. Immediately after the H1, use the exact line `[MỞ BÀI — KHÔNG HEADING]`. On the introduction row, always include a positive `Số từ mục tiêu: N` and its own `Gợi ý triển khai: ...`. Intro guidance identifies the reader’s need and the direction of the answer; do not draft the introduction.
2. Use H2 for major sections and H3 for independent subsections; do not use deeper levels in a new outline under the current schema. Set the number of headings based on complexity rather than a quota. End with `## Kết luận`. Its guidance should identify what to decide or check last, without opening a new topic. Give a conclusion that contains guidance for substantive prose a positive allocation.
3. Below the introduction, each H2/H3, and the conclusion, use the exact form `Số từ mục tiêu: N`, where N is a non-negative integer with no unit, separator, or range. Allocate words by depth and importance rather than evenly. The allocations for content sections must add up to the target body length. Each H3 has its own allocation; count only the prose directly under an H2 toward its allocation, excluding its children. Give a purely structural H2 an allocation of 0 and use its guidance only to describe how the child sections relate. Do not allocate words to the H1 or to tasks outside the body.
4. Do not plan CTAs, SEO titles, meta descriptions, FAQ questions or answers, or dedicated featured snippets. When the input or configuration passed into the Outline requests an FAQ position, retain one separate H2, `## Câu hỏi thường gặp`, the line `Số từ mục tiêu: 0`, and the guidance “Vị trí dành cho FAQ; không triển khai nội dung tại bước này.” Do not list questions or output a shortcode in the outline, and do not add a slot that was not requested.

## Dynamic Heading Density

Use these ranges as references, not quotas. Adjust to search intent, complexity, and target article length. Do not omit a necessary H3 to meet a range or create one for a minor detail.

| Target Length | H2 Count | H3 Count |
|---|---|---|
| 800–1200 words | 4–6 | 3–8 |
| 1200–1800 words | 5–7 | 6–12 |
| 1800–2500 words | 5–8 | 9–16 |

## Output structure example

Copy the syntax, not the topics, heading count, or values. The numbers represent only the prose directly assigned to each row.

# Tiêu đề bài viết

[MỞ BÀI — KHÔNG HEADING]
Số từ mục tiêu: 100
Gợi ý triển khai: Nêu nhu cầu chính của người đọc và định hướng câu trả lời.

## Điều kiện cần đối chiếu trước khi chọn
Số từ mục tiêu: 40
Gợi ý triển khai: Dẫn vào các tiêu chí bên dưới mà không giải thích thay các mục con.

### Tiêu chí kiểm tra mẫu
Số từ mục tiêu: 180
Gợi ý triển khai: Nêu tiêu chí ảnh hưởng đến lựa chọn và cách đối chiếu trên hồ sơ hoặc mẫu thực tế.

### Điều kiện áp dụng
Số từ mục tiêu: 160
Gợi ý triển khai: Xác định khi nào ưu tiên thay đổi và dấu hiệu dùng để phân biệt.

## Kết luận
Số từ mục tiêu: 60
Gợi ý triển khai: Chốt việc cần kiểm tra cuối trước khi quyết định.

Return only the outline in Vietnamese Markdown. Do not wrap it in a code fence or add commentary.
