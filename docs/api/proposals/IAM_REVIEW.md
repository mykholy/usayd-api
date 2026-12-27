# IAM contract reconciliation — review candidate

USYD-T0038 / USYD-84; API; candidate S04. Owner delegated engineering decisions on 2026-12-15. This is a technical review candidate, not independent IAM approval, a signed consumer release or legal clearance. USYD-80 and independent review still required.

## Implemented baseline (v0.3.0)
Use implemented.openapi.json, not the original planned YAML, to generate SDKs. The implemented paths are registered in routes/api.php.
| Method/path | Original operation | Implemented operation | Decision |
|---|---|---|---|
| POST /api/v1/auth/register | post__auth_register | register | Implemented email/password only; no OTP or age/guardian proof |
| POST /api/v1/auth/login | post__auth_login | login | Implemented session/token variants; rate limit; MFA pending |
| POST /api/v1/auth/refresh | post__auth_refresh | refresh | Implemented single-use rotation; consumed token returns 401, not proposed C-03 409; preserve current published behavior until versioned approval |
| GET /api/v1/me | get__me | me | Own profile; no collection pagination needed |
| GET /api/v1/auth/me | alias | authMe | Existing own-profile alias |
| POST /api/v1/auth/logout | P-39 logout | logout | Already implemented; mobile device-family revocation, browser session invalidation; do not add duplicate route |
| GET /api/v1/me/preferences | additive implemented | get__api_v1_me_preferences | Own account |
| PATCH /api/v1/me/preferences | patch__api_v1_me_preferences | patch__api_v1_me_preferences | Locale/timezone only; C-04 age/display mode unresolved |
| GET /api/v1/public/timezones | get__api_v1_public_timezones | get__api_v1_public_timezones | Implemented public list |

## Unimplemented original/proposed operations
- POST /api/v1/learners (post__learners): pending learner profile/age model, identity binding and ownership.
- POST /api/v1/consents and POST /api/v1/consents/{consentId}/withdraw: pending immutable consent ledger and approved purpose/legal text; C-12 proposed mapping (approved/granted, revoked/withdrawn, declined unresolved).
- P-01 listAdminLearners, P-02 listAdminConsents, P-27 listMyLearners, P-49 revealLearnerPii: pending market/assignment/scope and field authorization.
- P-20 requestPasswordReset and P-21 confirmPasswordReset: proposed; non-enumerating 202, rate limits, single-use token and session revocation required.
- P-26 getLegalDocument: proposed, owner/legal versioned copy pending.
- P-32 createGuardianInvitation, P-33 getGuardianInvitation, P-34 decideGuardianConsent, P-50 resendGuardianInvitation: blocked on verified guardian method, consent and safeguarding; no minor activation.
- P-38 unregisterDevice: proposed; own device scope and revocation semantics.
- P-59 createDataRequest: proposed; legal deadlines and retention rules pending.
- P-41 postBreakGlassGrant: blocked on MFA and named safeguarding/security policy.

## FR-IAM-001–010
001 email/password registration exists, verification workflow missing. 002 age/market proof missing; default country is not legal eligibility. 003 login/rotation/logout implemented; OTP/reset/contact change pending. 004 basic roles and own resource scope exist; complete ABAC/guardian/market policy pending. 005 staff MFA/recovery not accepted. 006 consent ledger absent. 007 guardian workflow absent. 008 token-family revoke exists; browser/device inventory and account-wide session revocation not accepted. 009 data request flow missing. 010 AR/EN basic errors and locale preferences exist; policy content and notifications pending.

## Verification regression
Previously active account was serialized as verified even when email_verified_at was null. This candidate returns pending until the existing email verification timestamp is present. Account status remains independent; do not treat this timestamp as guardian, phone, age, KYC or market proof. No contract shape, route, schema or token policy changes. Existing consumers must tolerate pending; verify semantic compatibility with mobile/web and independent security before merge. Tests assert unverified active account and registration privilege/verification-field injection denial. No OTP implementation or real account verification claimed.

Sources: original 07_api/openapi.yaml, openapi.proposed.yaml, API_RECONCILIATION_MATRIX.csv; 08_data_model/STATE_ALIGNMENT.md and STATE_MACHINES.md; 05_requirements/functional_requirements.csv FR-IAM-001–010; existing AUTH_SECURITY_SCAFFOLDING.md, implemented OpenAPI and code. Preserve original sources. No production activation.
