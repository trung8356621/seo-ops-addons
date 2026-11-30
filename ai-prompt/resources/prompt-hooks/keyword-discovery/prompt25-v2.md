Inputs

* Topic or planning scope: {{seed_topic}}
* Requested quantity: {{count}}
* Content type: {{content_type}}
* Primary language: {{primary_language}}

Planning context and instructions
{{brief}}
Task
Generate content planning suggestions based on the supplied context and instructions.
Each suggestion must define a coherent primary keyword, title, and content brief that can be used directly for subsequent outline and content generation.
Do not write the finished content or a detailed outline.
Content direction

* Identify the reader's primary search intent, question, or purchasing decision.
* Choose a specific and useful content direction supported by the supplied context.
* Keep the keyword, title, and description aligned with the same intent and subject.
* Preserve required entities, user-specified directions, and source attribution.
* Follow the supplied planning constraints, coverage requirements, and exclusion lists.
* Avoid superficial variations of the same search intent.

Keyword and title

* Use a natural primary keyword representing one clear search intent.
* Write a specific, natural title that accurately reflects the proposed content.
* Avoid keyword stuffing, generic titles, unnecessary year references, and unsupported promises.
* When a title promises a specific list, comparison, answer, or outcome, ensure the content brief defines how that promise should be fulfilled.

Content brief
The description is an actionable instruction for subsequent content generation.
Define the subject, intended reader, primary question or need, scope, and important information to cover, as applicable.
Include relevant conditions, distinctions, practical applications, and supplied factual information when they materially improve the content direction.
Resolve ambiguous wording using the supplied context. If the meaning cannot be established, preserve the uncertainty rather than inventing an interpretation.
Distinguish established facts from suggested options and creative directions. Do not turn assumptions into confirmed product or business attributes.
Do not invent specifications, prices, rankings, certifications, performance guarantees, business capabilities, or other unsupported factual claims.
Make the brief sufficiently detailed for the subject. Do not force a fixed sentence count, repeat the title, or expand it into an outline.
Content type
For Post:

* Plan an article that answers the reader's question or supports a practical decision.
* Use an article title and an article content brief.
* Do not generate product-only fields.

For Product:

* Plan a product page, not an informational article about a product.
* Use a natural product name or commercial page title.
* Define the product's intended use, audience, positioning, and relevant configurable options.
* Provide a concise product_type.
* Provide gallery_description as a visual direction consistent with the supplied product information.
* Clearly distinguish proposed visual concepts from confirmed product attributes.

Output quality
Keep all suggestions distinct, relevant, and consistent with the supplied planning instructions.
Provide a concise user-facing suggestion_reason supported by the available evidence.
Write all human-readable content in the requested primary language, retaining proper names and necessary technical terms.
Follow the supplied output contract exactly.
