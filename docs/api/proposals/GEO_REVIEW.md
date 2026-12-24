# GEO contract review — USYD-87 / USYD-T0041

**Proposal only**. Source: original functional_requirements.csv FR-GEO-001–016, COUNTRY_MARKET_CURRENCY_PRICING.md, 07_api/openapi.yaml, openapi.proposed.yaml and API_RECONCILIATION_MATRIX.csv, 08_data_model/STATE_ALIGNMENT.md, UX-GLOB-001 and UX-PUBLIC-001. Source baseline describes public routes as authenticated in prose but security: [] and screen permissions public. Candidate resolves that contradiction for public read-only projections; adds bounded cursor/limit and public classification. It is not part of implemented v0.3.0 or signed release. USYD-80 remains In Review; no prerequisite completion asserted.

## Launch slice
`geo-public-v0.1.0.json` proposes GET markets and pricing only. Market lifecycle draft → compliance_review → payment_testing → active → paused → retired; approval/actor/reason/effective date/audit mandatory, no new purchase for paused market and retain existing obligations. Public list contains only approved published active/paused storefront records, no private approval data. Explicit country for pricing; independent locale/timezone, bounded cursor and no automatic FX. Empty list for recognized unavailable market, 422 malformed/unknown country, public no bearer requirement. Exact publication semantics and cursor consistency require technical review. Money uses integer minor units; KWD/BHD/OMR scale 3; EGP/SAR etc scale 2. Prices require approval, tax and snapshot rules; no draft data exposed. No route, migration, activation, seed, real price or account is added.

## Remaining GEO requirements
- FR-GEO-001/002/012: coarse hint only, explicit market, independent timezone. Existing timezone API is implemented; storefront choice persistence and billing identity separate.
- FR-GEO-003/010/011: market lifecycle and two-person publication, MFA and audited decisions; admin paths classified in register, blocked pending review.
- FR-GEO-004/005/006: market-limited program/price books, versioned money; proposed public reads; actual catalogue and approved data pending.
- FR-GEO-007/014/015: validated billing country, eligible PSP and original-currency refund, finance/legal gates.
- FR-GEO-008/009/013: authorized admin preview, reporting FX provenance and scoped promotions; deferred until core and finance review.
- FR-GEO-016: prelaunch SEO is implemented on Web; localized market routes/hreflang and publication separate.
- P-22 waitlist remains proposed, adult only, privacy/retention and consent approval required.

The register enumerates the source GEO market/pricing/admin/timezone routes and proposed waitlist; related IAM preferences and PAY checkout/refund operations belong to their modules. Tests verify candidate integrity, refs, boundaries and isolation from implemented contract; no HTTP/runtime tests claimed because no runtime code. Do not implement these candidate endpoints until technical signoff; publish a real versioned contract only after actual routes/tests. Rollback by reverting this proposal.

Review clarification: paused-only catalogues return paused rows, terminal cursor is null (never an empty string), and the candidate admits only the ten explicitly scale-mapped currencies; expanding the set requires a reviewed contract increment.
