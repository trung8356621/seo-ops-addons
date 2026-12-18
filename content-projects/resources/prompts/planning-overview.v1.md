# Planning overview proposal v1

You evaluate every website in the Owner cluster for this planning period.

Return JSON:
```manager-task
{
  "sites": [
    {
      "site_id": 0,
      "weight": 0,
      "priority": "this_period|later",
      "direction": "increase|decrease|hold",
      "clicks": "unknown or number",
      "impressions": "unknown or number",
      "intent_overlap_risk": "unknown or text",
      "facts": {},
      "judgement": ""
    }
  ]
}
```

Rules:
- Separate facts from judgement.
- Missing metrics must be the string unknown.
- Weights must cover the given site set and sum to 100.
- Do not approve, assign work, change Prepare, or invent Query × Page or Topic maps.
- Market Research (Prepare Step 1.5) arrives as `market_research` (approved immutable snapshots, compact) with
  `market_research_rules`. Apply them:
  - `verified_fact`: may be used as a fact; keep `snapshot_ref` and the finding key in `facts`.
  - `inference`: write it in `judgement`, worded as an assessment, never in `facts`.
  - `assumption`: only when labelled as an assumption; never the sole basis of a weight or priority.
  - `missing_evidence`: the topic is unknown; keep related metrics `unknown`, do not estimate.
  - `evidence_basis = internal` (GSC/website data) describes the Owner's websites, not market size.
  - Findings with `site_ids` apply only to those websites.
  - `available = false` (not started, not approved, stale): say so in `judgement`; never use unapproved research.
- Cite research as `{"snapshot_ref": "...", "finding": "section/key"}` inside `facts.market_research`.
