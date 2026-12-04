# Mobile API handoff — implemented contract 0.1.0

USYD-80 / USYD-T0037: development integration only. Source baseline: 75401e35ea2576693e37557f0d5d76e099d5926d. The exact [implemented OpenAPI](implemented.openapi.json) is authoritative; never generate clients from the planned/proposed spec. No staging URL or launch approval implied.

## Start now

1. Clone API repository at a verified main commit. Follow [local setup](../../README.md) with PHP 8.4.1+, MySQL 8.4 and Redis 7.4, using a dedicated disposable database. Run `php artisan serve --host=127.0.0.1 --port=8000`. Native Android emulator uses host address 10.0.2.2; do not expose a development server to the public internet.
2. Import [Postman collection](mobile-auth.postman_collection.json). Set local-only synthetic email and password, and local token variables; never sync credentials in the collection or send them to external tools. Run requests individually, transfer the returned data.access_token and data.refresh_token into local variables after register/login/refresh, and clear them after logout.
3. Automated HTTP smoke (writes one synthetic user; only for an isolated disposable database): `python3 scripts/verify_mobile_auth_http.py http://127.0.0.1:8000 --disposable-database`. CI runs this against production-mode code in disposable MySQL/Redis. No production account data, no deployed API test.

## Mobile endpoints

| Method | Path | Notes |
|---|---|---|
| GET | /api/v1/health | readiness |
| POST | /api/v1/auth/register | name, email, password required; phone/locale/device_name optional |
| POST | /api/v1/auth/login | email and password, optional device_name |
| GET | /api/v1/me | Bearer access token |
| GET | /api/v1/auth/me | profile alias |
| POST | /api/v1/auth/refresh | refresh_token, optional device_name; replace both tokens |
| POST | /api/v1/auth/logout | Bearer access token; optional all_devices |

For Flutter use bearer tokens (no first-party browser Origin/Referer/session cookie). Securely store tokens; do not log them; serialize refresh operations; handle failures using HTTP status and stable RFC7807 problem fields, not localized message text. Send Accept-Language ar or en; language is independent of market/currency/timezone. Use TLS for any non-local real environment. Account status in existing scaffold is not verified email/phone ownership. Phone login, email/phone OTP, forgot/reset password, guardian approval, teacher onboarding, regional preferences, bookings, lessons/classroom and payments are not delivered by this handoff. Never enable live enrollment for minors based on this scaffold.

The 16 implemented operations include internal/privileged routes that are NOT general learner-mobile endpoints. The seven requests here are health plus six identity routes. Learning-plan APIs require authorized scopes and existing records; no synthetic production success. Actual deployed staging, versioned approved release and consumer SDK parity remain pending USYD-77/80/743. Flutter implementation stays with the mobile developer.
