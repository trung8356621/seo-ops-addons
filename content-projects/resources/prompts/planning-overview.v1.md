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
- Market Research 1.5 is optional.
