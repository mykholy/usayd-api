# Implemented API — Web and Flutter quickstart

Snapshot: 2026-12-14; implemented OpenAPI version 0.3.0. This is a consumer guide, not a release or staging acceptance record. The authoritative machine-readable contract is [implemented.openapi.json](implemented.openapi.json); [publication policy](CONTRACT_PUBLICATION.md) describes versioning, exact artifact pinning and compatibility. Re-check the source whenever the version changes. Do not generate SDKs from the planning `openapi.yaml` or proposed operations.

## Environment and headers

Use an approved HTTPS origin from the deployment owner. The known staging candidate is `https://usayd-api-staging.mavvix.com`; no live test or deployment is certified by this guide. Use isolated test accounts and approved fixtures only. Never commit credentials, tokens, signed download URLs, real student information or production secrets.

All JSON calls use `Accept: application/json`, `Content-Type: application/json` for JSON bodies, and optionally `Accept-Language: ar` or `en`. Machine error codes are stable; present localized messages without branching on human-readable text. Paths below include the complete prefix.

Flutter: bearer access token on protected operations; secure platform storage, refresh-token handling and clear local credentials on logout. Do not embed operations tokens or admin credentials. Web: use approved first-party session cookie and CSRF bootstrap, not bearer credentials in localStorage. Browser transport is separately tracked in USYD-112; do not assume the deployment supports it until browser integration is verified.

## Implemented operation inventory

19 operations / 17 paths in v0.3.0. Authorization and business scope still apply.

| Method | Path | Request / access |
| --- | --- | --- |
| POST | /api/v1/auth/register | Public: name, email, password required; phone, locale, device_name optional |
| POST | /api/v1/auth/login | Public: email, password required; device_name optional |
| POST | /api/v1/auth/refresh | Public: refresh_token required; device_name optional |
| POST | /api/v1/auth/logout | Authenticated; optional all_devices boolean |
| GET | /api/v1/auth/me | Authenticated own identity |
| GET | /api/v1/me | Authenticated own identity |
| GET | /api/v1/me/preferences | Authenticated own preferences |
| PATCH | /api/v1/me/preferences | Authenticated; Idempotency-Key required; locale and/or timezone_id |
| GET | /api/v1/public/timezones | Public; search, q, country optional |
| GET | /api/v1/learning-plans/{learningPlan} | Authenticated; integer ID; policy scope |
| PUT | /api/v1/learning-plans/{learningPlan} | Authenticated; title and status (active/completed/draft); policy scope |
| POST | /api/v1/learning-plans/{learningPlan}/override | Academic/admin, audit reason required; policy scope |
| POST | /api/v1/storage/signed-url | Authenticated; path required; expires_in, owner_id, disk optional; policy scope |
| GET | /api/v1/storage/download | Signed URL with path, expires, signature, owner_id; optional disk; use URL as issued |
| GET | /api/v1/admin/feature-flags | Admin only |
| PUT | /api/v1/admin/feature-flags/{key} | Admin only; is_enabled boolean and audit reason required; optional rules, description, name |
| GET | /api/v1/queue/metrics | Authorized operations only; not learner-facing |
| GET | /api/v1/health | Public health probe; inspect body as well as HTTP status |
| GET | /api/health | Health alias |

For request/response schemas, exact status codes, security alternatives and constraints see the linked JSON contract. Use reason/purpose or X-Audit-Reason where documented. Never bypass role or ownership checks in clients.

## Request examples (illustrative, not captured live responses)

Set BASE to the approved isolated environment and use disposable credentials. Registration creates a record; do not run it against a shared environment without permission.

```http
POST /api/v1/auth/register
Accept: application/json
Content-Type: application/json
Accept-Language: en

{"name":"QA Learner","email":"qa-unique@example.test","password":"<disposable-password>","locale":"en","device_name":"Flutter QA"}
```

```http
POST /api/v1/auth/login
Accept: application/json
Content-Type: application/json

{"email":"qa-unique@example.test","password":"<disposable-password>","device_name":"Flutter QA"}
```

```http
GET /api/v1/me
Accept: application/json
Authorization: Bearer <access-token>
```

```http
POST /api/v1/auth/refresh
Accept: application/json
Content-Type: application/json

{"refresh_token":"<refresh-token>","device_name":"Flutter QA"}
```

```http
PATCH /api/v1/me/preferences
Accept: application/json
Content-Type: application/json
Authorization: Bearer <access-token>
Idempotency-Key: <unique-ascii-key-8-to-128-characters>

{"locale":"ar","timezone_id":"Africa/Cairo"}
```

Use the same idempotency key for a retry of the same logical request, not for a different payload. Handle 401, 403, 404, 409, 422, 429 and 5xx where documented. Never interpret an error or mock response as a successful purchase, booking or login. Do not log secrets.

## Not available for production integration in this snapshot

Public programmes/packages, market pricing, teacher catalogue, subscription and payment checkout, available slots, booking and schedules, meeting join, attendance, lesson reports, cancellation/reschedule and notification flows are not registered in the implemented v0.3.0 contract. Draft/application-layer candidates are not callable APIs. Track USYD-80 (contract), USYD-87 (markets), USYD-89 (curriculum), USYD-99 (subscription lifecycle), USYD-366 (own subscriptions), USYD-415 (slots), USYD-358 (booking), USYD-357 (schedule), USYD-362/363 (reports), USYD-112 (browser transport), USYD-743 (consumer parity).

## Consumer release checklist

- Pin the approved producer commit, OpenAPI version and SHA256; verify the published artifact with the intake procedure.
- Import the implemented JSON into Postman or an OpenAPI viewer for all 19 operations. The existing [mobile authentication Postman collection](mobile-auth.postman_collection.json) covers seven requests (health and six identity operations); follow the [mobile handoff](MOBILE_HANDOFF.md) for isolated test setup and `scripts/verify_mobile_auth_http.py` for the disposable-database HTTP smoke. The handoff is a historical v0.1.0 snapshot, not the full v0.3.0 inventory. No hosted Swagger UI or current deployed acceptance is certified here.
- Verify actual environment response schemas, positive/negative authentication, account scope, locale, token lifecycle, browser CSRF and idempotency behavior using disposable data.
- Generate TypeScript/Dart SDKs only after generator and release approval; preserve existing consumer compatibility.
- Add the contract change, HTTP feature tests, request/response examples and consumer status together with every newly implemented endpoint. No planned endpoint should appear as implemented before production route parity and required review.
