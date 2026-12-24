#!/usr/bin/env python3
"""Exercise first-party cookie/CSRF HTTP behavior on a disposable loopback API."""
import argparse
import json
import secrets
import sys
import uuid
from http.cookiejar import CookieJar
from urllib.error import HTTPError, URLError
from urllib.parse import unquote
from urllib.request import HTTPCookieProcessor, ProxyHandler, Request, build_opener

from verify_mobile_auth_http import Client as BearerClient, SmokeFailure, local_origin, require
from verify_release_health import NoRedirect

FRONTEND = "http://127.0.0.1:3000"
SESSION_COOKIE = "usayd_ci_session"


class SessionClient:
    def __init__(self, origin):
        self.origin = local_origin(origin)
        self.cookies = CookieJar()
        self.opener = build_opener(ProxyHandler({}), NoRedirect(), HTTPCookieProcessor(self.cookies))

    def csrf(self):
        values = [unquote(c.value) for c in self.cookies if c.name == "XSRF-TOKEN"]
        require(len(values) == 1 and bool(values[0]), "missing or ambiguous XSRF cookie")
        return values[0]

    def call(self, method, path, status, body=None, csrf=None, key=None, language="en"):
        headers = {"Accept": "application/json", "Accept-Language": language, "Origin": FRONTEND}
        if csrf is not None:
            headers["X-XSRF-TOKEN"] = csrf
        if key is not None:
            headers["Idempotency-Key"] = key
        data = None
        if body is not None:
            data = json.dumps(body).encode()
            headers["Content-Type"] = "application/json"
        req = Request(self.origin + path, data=data, headers=headers, method=method)
        try:
            response = self.opener.open(req, timeout=15)
        except HTTPError as error:
            response = error
        with response:
            require(response.code == status, f"{method} {path}: expected {status}, got {response.code}")
            require(response.headers.get("Access-Control-Allow-Origin") == FRONTEND,
                    "unexpected allowed origin")
            require(response.headers.get("Access-Control-Allow-Credentials") == "true",
                    "missing credentialed CORS")
            raw = response.read(65537)
            require(len(raw) <= 65536, "response exceeds limit")
            if status == 204:
                require(not raw, "unexpected CSRF response body")
                return None
            media = response.headers.get("Content-Type", "").split(";")[0].strip().lower()
            require(media == ("application/problem+json" if status >= 400 else "application/json"),
                    "unexpected media type")
            require(response.headers.get("Content-Language") == language, "unexpected response language")
        payload = json.loads(raw)
        require(isinstance(payload, dict), "expected JSON object")
        if status >= 400:
            require(payload.get("status") == status and isinstance(payload.get("code"), str)
                    and all(isinstance(payload.get(k), str) and payload[k]
                            for k in ("type", "title", "detail", "instance")),
                    "invalid error envelope")
        return payload


def verify_session_response(payload, email):
    data = payload.get("data")
    require(isinstance(data, dict) and data.get("session_authenticated") is True,
            "expected cookie-session authentication")
    require(not {"access_token", "refresh_token", "token_type", "expires_in"} & data.keys(),
            "unexpected bearer credentials in session response")
    user = data.get("user")
    require(isinstance(user, dict) and user.get("email") == email and
            isinstance(user.get("id"), str) and user["id"], "unexpected session user")
    return user["id"]


def is_http_only(cookie):
    return any(cookie.has_nonstandard_attr(name) for name in ("HttpOnly", "httponly", "HTTPOnly"))


def checkpoint(label):
    print(f"PASS {label}", flush=True)


def run(origin):
    origin = local_origin(origin)
    email = f"web-session-smoke-{uuid.uuid4().hex}@example.invalid"
    password = secrets.token_urlsafe(32)
    # The existing stateless register scaffold is only used to provision an isolated fixture.
    BearerClient(origin).call("POST", "/api/v1/auth/register", 201,
        {"name": "Synthetic Web Session Smoke", "email": email, "password": password, "locale": "ar"})
    c = SessionClient(origin)
    credentials = {"email": email, "password": password}
    c.call("GET", "/api/v1/me", 401)
    checkpoint("anonymous session denied")
    c.call("GET", "/sanctum/csrf-cookie", 204)
    c.csrf()
    session = [cookie for cookie in c.cookies if cookie.name == SESSION_COOKIE]
    require(len(session) == 1 and is_http_only(session[0]),
            "expected HttpOnly CI session cookie")
    checkpoint("CSRF bootstrap and HttpOnly session cookie")
    c.call("POST", "/api/v1/auth/login", 419, credentials)
    c.call("POST", "/api/v1/auth/login", 419, credentials, csrf="invalid")
    c.call("GET", "/api/v1/me", 401)
    checkpoint("missing/wrong CSRF cannot authenticate")
    c.call("POST", "/api/v1/auth/login", 401, {"email": email, "password": "incorrect"}, csrf=c.csrf())
    checkpoint("incorrect credentials denied")
    user_id = verify_session_response(c.call("POST", "/api/v1/auth/login", 200,
                                             credentials, csrf=c.csrf(), language="ar"), email)
    checkpoint("cookie login returns session user without bearer tokens")
    profile = c.call("GET", "/api/v1/me", 200, language="ar").get("data")
    require(isinstance(profile, dict) and profile.get("id") == user_id and profile.get("email") == email,
            "unexpected authenticated profile")
    require(SessionClient(origin).call("GET", "/api/v1/me", 401).get("code") == "UNAUTHORIZED",
            "separate browser unexpectedly authenticated")
    checkpoint("own profile and independent anonymous session")
    # A second real account/browser must not share the first account's session or profile.
    other_email = f"web-session-smoke-{uuid.uuid4().hex}@example.invalid"
    other_password = secrets.token_urlsafe(32)
    BearerClient(origin).call("POST", "/api/v1/auth/register", 201,
        {"name": "Synthetic Independent Session", "email": other_email,
         "password": other_password, "locale": "en"})
    other = SessionClient(origin)
    other.call("GET", "/sanctum/csrf-cookie", 204)
    other_id = verify_session_response(other.call("POST", "/api/v1/auth/login", 200,
        {"email": other_email, "password": other_password}, csrf=other.csrf()), other_email)
    require(other_id != user_id, "independent account identity collision")
    require(other.call("GET", "/api/v1/me", 200)["data"]["id"] == other_id and
            c.call("GET", "/api/v1/me", 200)["data"]["id"] == user_id,
            "authenticated browser account isolation violated")
    checkpoint("two authenticated browser sessions remain account-scoped")
    before = c.call("GET", "/api/v1/me/preferences", 200)["data"]
    change = {"locale": "en", "timezone_id": "Asia/Riyadh"}
    key = "web-session-" + uuid.uuid4().hex
    c.call("PATCH", "/api/v1/me/preferences", 419, change, key=key)
    require(c.call("GET", "/api/v1/me/preferences", 200)["data"] == before,
            "CSRF-denied mutation changed preferences")
    checkpoint("CSRF-denied mutation leaves preferences unchanged")
    result = c.call("PATCH", "/api/v1/me/preferences", 200, change, csrf=c.csrf(), key=key)["data"]
    after = c.call("GET", "/api/v1/me/preferences", 200)["data"]
    require(result == after and after["locale"] == "en" and after["timezone_id"] == "Asia/Riyadh"
            and after["country_selected"] == before["country_selected"], "unexpected preferences roundtrip")
    checkpoint("session-authenticated regional update preserves country")
    c.call("POST", "/api/v1/auth/logout", 419, {})
    c.call("GET", "/api/v1/me", 200)
    checkpoint("CSRF-denied logout keeps session")
    logout = c.call("POST", "/api/v1/auth/logout", 200, {}, csrf=c.csrf())
    require(logout.get("status") == "success", "invalid logout response")
    c.call("GET", "/api/v1/me", 401)
    checkpoint("logout invalidates authenticated session")
    require(other.call("GET", "/api/v1/me", 200)["data"]["id"] == other_id,
            "current-session logout affected an independent account")
    other.call("POST", "/api/v1/auth/logout", 200, {}, csrf=other.csrf())
    other.call("GET", "/api/v1/me", 401)
    checkpoint("independent account survives first logout and can revoke its own session")


def main():
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument("origin")
    parser.add_argument("--disposable-database", action="store_true")
    args = parser.parse_args()
    if not args.disposable_database:
        parser.error("refusing session smoke without --disposable-database")
    try:
        run(args.origin)
    except SmokeFailure as error:
        # All SmokeFailure messages here are fixed labels or method/path/status, never response data.
        print(f"Web session HTTP smoke FAILED: {error}", file=sys.stderr)
        return 1
    except (ValueError, URLError, OSError, TypeError, KeyError):
        # Never output credentials, cookie values or response bodies.
        print("Web session HTTP smoke FAILED; inspect the last completed checkpoint and isolated server logs.", file=sys.stderr)
        return 1
    print("Web session HTTP smoke PASSED; isolated database only.")
    return 0


if __name__ == "__main__":
    sys.exit(main())
