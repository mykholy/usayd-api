# TCHR review candidate — USYD-90 / USYD-T0044 (S05)

Not an approved or implemented HTTP contract. USYD-80 remains a hard prerequisite; independent review and consented teacher records remain pending. Owner delegated engineering decisions, not academic/legal verification. Sources: original FR-TCHR-001–007, FR-GEO-004, 07_api/openapi.yaml, openapi.proposed.yaml, API_RECONCILIATION_MATRIX.csv, 08_data_model/STATE_ALIGNMENT.md, STATE_MACHINES.md and DATA_MODEL.md; UX-PUBLIC-005/006. Existing implemented v0.3.0 contains no teacher catalogue routes.

## Reconciliation
| Operation | Classification and constraint |
|---|---|
| GET /api/v1/teachers (get__teachers) | Baseline needs correction C-05. Candidate public list only; active, verified, published, current publication consent, market eligible. No admin=1 privilege escalation. Cursor/limit, explicit market, specialty/language/gender/age-group vocabulary pending; public allowlist only. |
| GET /api/v1/teachers/{teacherId} (P-08 getPublicTeacher) | Proposed. Same gates and indistinguishable unknown/out-of-scope/unpublished 404. PublicTeacher has id, display_name, languages, program_ids, optional consented bio/photo and riwayat; no contact, contract, payroll, identity documents or safeguarding data. Slug/ID mapping and photo expiry policy unresolved. |
| GET /api/v1/teachers/{teacherId}/availability | Baseline needs correction; public profile references this route but original auth/classification is confidential. BOOK/GEO review must define public aggregate versus learner-scoped UTC slots, bounds and 404; no calendar details or internal exceptions exposed. |
| PUT /api/v1/teachers/me/availability | Baseline needs correction; own teacher only; IANA timezone, local recurrence, exceptions, buffers, DST and conflict semantics, idempotency and 422 pending. |
| GET /api/v1/teachers/me/shifts (getMyShifts) | Baseline; own scope, bounded pagination, no payroll data. |
| P-03 listTeacherApplications, P-04 submitTeacherApplication, P-05 decideTeacherApplication | Proposed; one open application, owned upload/consent references, market scope, separate reviewer and decider, safeguarding cleared before acceptance. No real document ingestion until approved. |
| P-06 getAdminTeacher, P-07 listAdminTeachers | Proposed; dedicated staff paths and market/role/field scope; finance gets contract fields only, no private fields through public path. |
| P-27 listMyLearners | Proposed; teacher assigned learners only; guardian/consent gate, no bulk private data. |
| P-44 assignTeacher, P-57 requestTeacherChange | Proposed; market/program/ownership, audited handover and preserved history; transactional transfer contract pending. |
| P-55 recordQualityObservation | Proposed correction; quality supervisor assigned scope, purpose, human review. |
| Pay statements, compensation preview, admin contracts, P-45 disputePayStatement | PAYROLL-owned, blocked by O-08/USYD-812 and payroll flag; no payment or wage activation. |

## Domain slice
FR-TCHR-005 states candidate, approved, active, suspended, offboarded. Qualification status pending, verified, revoked is separate. The source state-alignment table has no teacher-specific correction; do not conflate these with application states submitted/credentials_review/recitation_interview/safeguarding_check/accepted/rejected/withdrawn. Proposed conservative launch rule: only active + verified + published + current publication consent + eligible market. The pure policy receives authoritative booleans from a future adapter; it does not verify those records, authorize HTTP, prove academic qualifications, revoke sessions or persist a teacher. Unknown states deny by default. Unit cases cover every gate independently. Suspension and consent withdrawal must later invalidate caches and session access where applicable.

## Runtime acceptance remaining
Approved exact public schema/filters/market and durable release artifact; consented teacher records; MySQL query and database-backed policy, bounded cursor tied to filter scope, negative 404/403 and private-field leakage tests, cache invalidation, real HTTP and web integration. Recurrence, assignments, onboarding and payroll are independent later slices. No route, migration, seed, feature flag or fake teacher content added. Rollback: revert this candidate before use.
