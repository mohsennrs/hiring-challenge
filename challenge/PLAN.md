# PLAN.md

> Stage A — written before reading CLARIFICATIONS.md or writing solution code.

## Architecture

**Goal:** Take a CSV of `company_name` + `mailing_address` and return, per row, the best available decision-maker contact with a confidence score and full provenance.

**Components:**

```
CSV Input
    │
    ▼
┌─────────────────────┐
│   Input Parser      │  Reads & validates companies.csv, normalises company names
└────────┬────────────┘
         │  (one company at a time, or batched)
         ▼
┌─────────────────────────────────────────────────────┐
│              Provider Fan-out (parallel)             │
│   ┌──────────────┐  ┌───────────┐  ┌─────────────┐  │
│   │   Registry   │  │  Listing  │  │ Enrichment  │  │
│   └──────┬───────┘  └─────┬─────┘  └──────┬──────┘  │
└──────────┼────────────────┼───────────────┼──────────┘
           └────────────────┴───────────────┘
                            │
                            ▼
              ┌─────────────────────────┐
              │   Signal Aggregator     │
              │  - Normalise names      │
              │  - Dedupe / cross-ref   │
              │  - Compute confidence   │
              │  - Attach provenance    │
              └────────────┬────────────┘
                           │
                           ▼
              ┌─────────────────────────┐
              │   Output Formatter      │
              │  contact_name           │
              │  contact_role           │
              │  contact_email_or_phone │
              │  confidence_score       │
              │  source (URLs)          │
              │  needs_human_review     │
              └─────────────────────────┘
                           │
                           ▼
                   CSV / JSON output
```

**Data flow notes:**
- Each provider is queried independently; a missing key = "not found" from that source.
- Aggregator sees up to three result objects; its job is to synthesise, never to invent.
- A row with zero provider hits emits an empty contact + `needs_human_review: true`.

---

## Sources & strategy

| Source | What it gives | Strength | Weakness |
|--------|--------------|----------|----------|
| **Registry** | Registered owner/agent + role | Legally authoritative name & role | Often missing for tiny businesses; "Registered Agent" may be a law firm, not a real decision-maker |
| **Listing** | Business phone; sometimes a name | Real operational phone number | Name is often generic or role-less ("Jeff (manager)"); low signal on role |
| **Enrichment** | Candidate email/phone with `provider_confidence` | Bridges name → email | Self-reported confidence can be inflated; generic inboxes (info@, office@) reach a desk, not necessarily the right person |

**Strategy:**
1. **Registry first** — if it returns a name + role that maps to a decision-maker, that is the anchor identity.
2. **Cross-reference** — if listing or enrichment independently return the same name, confidence rises significantly.
3. **Enrichment as supplement** — use its email/phone only when the identity is already established by registry or listing; use it standalone only if `provider_confidence` is high enough.
4. **Listing phone with no name** — keep the phone as a contact channel but flag role as unknown; score conservatively.

**Hierarchy of roles (most → least preferred as "decision-maker"):**
Owner > President / Director > CFO / AP Manager > Office Manager > Manager (role-less) > Registered Agent

---

## Quality

### Dedupe & name normalisation
- Normalise names: strip titles (Dr., Mr.), expand common abbreviations (`S. Murphy` ↔ `Sean Murphy`, `Bob` ↔ `Robert`), lowercase + trim.
- If two sources return normalised names that are an exact match or fuzzy-match above ~85%, treat as the same person (agreement signal).
- If sources return *different* names (e.g., registry = "Tina Alvarez", listing = "Marcus Webb"), flag as **conflicting** and penalise confidence; surface both names in `needs_human_review`.

### Confidence scoring logic (0–100)

| Condition | Points |
|-----------|--------|
| Registry returns a name | +30 |
| Registry role is a direct decision-maker (Owner/President/CFO) | +10 |
| Listing name agrees with registry name | +20 |
| Enrichment name agrees with registry/listing name | +10 |
| Email domain (domain name after @) has a high fuzzy-match score with the company name | +10 |
| Enrichment `provider_confidence` ≥ 70 | +15 |
| Enrichment `provider_confidence` 50–69 | +5 |
| Enrichment `provider_confidence` < 50 | 0 (no bonus, applied penalty below) |
| Only a generic email (info@, office@, sales@, contact@) | −10 |
| Conflicting names across sources | −20 |
| Registry name is a registered agent (possible legal proxy) | −10 |

Cap at 100; floor at 0.

**`needs_human_review = true` when:**
- Final `confidence_score` < threshold (default: 60, see Q1 below)
- Zero sources returned data
- Conflicting names with no majority
- Only a listing phone, no name at all

### Provenance
- Every output field carries `source_url` array from whichever provider(s) contributed it.
- No field is emitted without at least one `mock://...` URL attached.
- Stored as: `"source": ["mock://registry/ne/...", "mock://enrichment/..."]`

### "Cannot-verify" states
Represented explicitly — the row is emitted with empty contact fields, `confidence_score: 0`, `needs_human_review: true`, and a `reason` field (e.g., `"no_sources_found"` or `"enrichment_only_low_confidence"`). We never fabricate a contact to fill a gap.

### False-positive risk
- **Registered agents** are legal proxies, not operators — flagged separately.
- **Generic inboxes** reach the business, not the person — lower score.
- **Partial names** (first initial only) in listings — reduce name-match confidence.
- **Enrichment self-confidence** is not our confidence — we apply our own formula on top.

---

## Privacy / compliance

**Will do:**
- Use only publicly registered business data (registry, public listings).
- Use enrichment data only for the explicit purpose of collecting payment from a business account — not for marketing or resale.
- Carry `source_url` provenance on every record so data lineage is auditable.
- Emit business emails/phones only (no personal home numbers or personal email domains).

**Will NOT do:**
- Scrape personal social media profiles (LinkedIn personal pages, Facebook, etc.) to find individuals.
- Store or log raw provider responses beyond what is needed to produce the output.
- Attempt to "guess" contacts not returned by any source (no hallucinated names, no domain-guessing email construction without an enrichment hit).
- Bypass rate limits or terms of service of any real provider.
- Share the dataset with any third party or use it for any purpose beyond the stated collections task.

---

## Clarifying questions

**1. What is the minimum confidence threshold that triggers `needs_human_review`?**

- **Why it matters:** The threshold determines the split between "send automated outreach" and "queue for a human agent." Setting it too low floods the human queue; too high sends risky contacts automatically. It is the single most consequential tuneable parameter in the whole system.
- **Default assumption:** 60 out of 100. Below 60, the row is flagged; 60+ goes to automated outreach.
- **What changes if answered:** If the threshold is lower (e.g., 40), many enrichment-only rows with generic emails will go to automated outreach — more coverage, more risk. If higher (e.g., 75), only registry + corroborating-enrichment rows auto-proceed — less coverage, higher precision. The scoring weights above may need re-calibration to match the desired precision/recall trade-off.

---

**2. Is a "Registered Agent" from the business registry an acceptable decision-maker contact, or must the contact be a direct operator of the business?**

- **Why it matters:** Registry hits often return a "Registered Agent" — commonly a law firm or a professional agent service, not the owner. Emitting this as a payment contact would be useless or harmful. However, for some small businesses the registered agent *is* the owner. This distinction materially affects whether registry-only rows are "found" or "cannot-verify."
- **Default assumption:** Treat "Registered Agent" as a lower-quality contact (−10 points in scoring) but still emit it rather than discarding. Flag as `needs_human_review: true` unless corroborated by a second source.
- **What changes if answered:** If registered agents are explicitly excluded, any row where the only registry result is role=`"Registered Agent"` and no other source fires becomes a `cannot-verify` row. This could affect ~10–20% of registry hits based on the mock data patterns.

---

**3. Are generic business inboxes (info@, office@, sales@, contact@) acceptable as the output contact, or do we need a named individual's direct contact?**

- **Why it matters:** Many enrichment responses return role-account emails rather than personal ones. These emails reach *a* desk but not necessarily the AP manager or owner who can authorise payment. Accepting them inflates apparent coverage; rejecting them shrinks it and forces more `needs_human_review` rows.
- **Default assumption:** Accept generic inboxes as a contact channel, but apply a −10 confidence penalty and always set `contact_role` to `"Unknown (generic inbox)"`. They remain eligible for automated outreach if overall score still clears the threshold.
- **What changes if answered:** If named-individual contact is required, every row where the only email is a role-account and no name was resolved becomes `cannot-verify`. This would materially reduce the "found" count and increase the human-review queue.
