# CURR review candidate — USYD-89 / USYD-T0043

Preparation only, not signed or implemented. USYD-80 remains In Review. Source: functional_requirements.csv FR-CURR-001–006, openapi.yaml blob 0ab51cdfecb475bb9c12c05f8e0568c9cee8516d, proposed blob 0fae506cace1a14ce1d246b01332944ce87e9702, API_RECONCILIATION_MATRIX.csv, STATE_ALIGNMENT.md, permissions matrix, DATA_MODEL.md, UX-PUBLIC-002/003 and UX-ADMIN-011/012/013.

Public list baseline lacks cursor/limit, detail lacks 404, both classified confidential despite guest security. Candidate proposes explicit market, approved published bilingual projection, bounded filters, cursor bound to snapshot and indistinguishable detail 404. Valid unavailable market yields empty list; unknown/malformed query 422. Locale independent of market. Public pricing is separate GEO contract. Web slug versus API public ID resolution remains open. Complete outcomes/eligibility/roadmap and filter vocabulary require approval; proposed descriptions are not approved actual content.

UX-ADMIN-011 references public GET but needs scoped draft/version/approval data. Never overload public GET for staff. Separate admin list/publish/archive gap; P-51 draft creation only, idempotency and scope review needed.

| Requirement | Review invariant |
|---|---|
| FR-CURR-001 | Market-limited approved catalogue; no fake prices. |
| FR-CURR-002 | Published curriculum immutable; new draft, academic approval and AR/EN publication; retain historic assessment version references. |
| FR-CURR-003 | Isolated QuranTextProvider, exact corpus/licence/riwayah/checksum/font approval under O-06; quran_source_v1 off. |
| FR-CURR-004 | Ordered exact surah/ayah bounds against approved source/version; no generated Quran text. |
| FR-CURR-005 | P-17/P-18 scoped, licensed, entitlement-checked library, temporary signed URLs ≤15 minutes; library_v1 off. |
| FR-CURR-006 | P-10/P-52/P-53 qualified scoped author, distinct assigned reviewer, approved versioned solutions; O-06 for Quran references. |

C-14 concerns learning plans, not curriculum versions. No new curriculum transition approved. Question status draft/review/approved/retired is proposed only. Future HTTP/MySQL acceptance: draft/out-of-market/unknown detail identical 404; limits 0/101 invalid; cursor null terminal; no price/private fields; published version not modified; out-of-scope staff denied; author cannot self-review; invalid/revoked source and unlicensed/unentitled library denied. Static tests only, not runtime evidence. No SDK generation, route, seed, migration, flag or production change. Revert to roll back.

Review corrections: require Content-Language and Vary including Accept-Language on every success/problem response; path-safe shared public ID (alphanumeric, hyphen, underscore; no dot/slash/percent); descriptions are absent together or present together. Indistinguishable 404 means status/type/code/localized message at fixed locale, not request URI or trace ID. These are proposed contracts, not verified runtime behaviors.
