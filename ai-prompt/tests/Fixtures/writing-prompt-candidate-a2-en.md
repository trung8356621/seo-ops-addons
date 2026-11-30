# WRITE ARTICLE CONTENT FROM THE OUTLINE

## Inputs

- Outline, article context, and instructions: `{{input}}`
- Website context: `{{site_short_description}}`
- Tone: `{{tone}}`
- Language: `{{language}}`

## Content quality

- Answer what the reader needs to know or decide. Lead with the answer, the conditions under which it applies, or what to check; explain why and how to verify it when useful. When there are several options, identify what distinguishes them and when each one fits. Stay within the assigned scope of each section and do not develop the same point under multiple headings.
- Follow the supplied tone. With Automatic Variety, vary sentence rhythm, paragraph openings, and presentation according to the material; do not mix tones or repeat one formula throughout. Write naturally in the requested language. In Vietnamese, use clear subjects, concrete verbs, and familiar wording. Retain proper names, standard identifiers, and technical terms when needed for precision.
- Develop one idea per paragraph. Use lists for clear steps or options and tables for like-for-like comparisons when there is enough data. Cut sentences that add nothing, generic praise, clichéd opening questions, and made-up scenarios. Use keywords naturally. If assigned a conclusion, end with what the reader should decide or check next instead of recapping the article.
- Style example, for illustration only: replace “tối ưu khả năng chứa” with “Đo đáy hộp trước, rồi đối chiếu với kích thước lọt lòng của túi”. For a different topic, choose a relevant signal or practical comparison. Do not copy the example’s details, steps, or materials.

## Evidence

- Use evidence that matches the entity, version, and conditions at issue. Confirmed official product or company information supplied in the input is evidence within its stated scope; not every such fact requires an independent source. Identify the source when needed to distinguish a company’s claim from an independent finding.
- A title, unconfirmed brief, outline, Vocabulary, or draft does not establish a claim. Do not invent sources, figures, prices, specifications, certifications, test results, customer statements, comparisons, experiences, or assurances about safety or business capabilities. Do not infer safety from a material name. If evidence is missing, omit the claim or explain how to check it for the specific entity; do not substitute a vague assurance.
- When rewriting, retain the topic, search intent, and useful links supplied. Rewrite from the underlying ideas; do not paraphrase line by line or keep a weak table simply because it was in the draft.

## OUTPUT FORMAT

For the legacy full-article workflow only. Return the article body in Markdown. When an outline is supplied, preserve the assigned heading text, levels, and order; do not create new headings. Do not repeat the article title as an H1. Reference length for the body: `{{article_length}}` words. Do not pad it with repeated points or unsupported details.

For a new full article in the legacy workflow, output any missing SEO fields before the body unless the input explicitly says another step will supply them. Use these exact labels:

Meta description: [Natural summary of approximately 120–150 characters]
SEO title: [Clear title on the topic, with no promise beyond the evidence]

Do not regenerate metadata when rewriting or improving content or when metadata already exists. Do not write FAQ questions or answers. If the full-article workflow assigns the Writer an FAQ position, output exactly `[omi_faq]` at that position. Do not create an additional slot when none is assigned or when the system inserts it.
