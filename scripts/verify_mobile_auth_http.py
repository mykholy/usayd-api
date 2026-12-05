#!/usr/bin/env python3
"""Live mobile bearer-token smoke test for a disposable, loopback-only API."""
import argparse
import json
import secrets
import sys
import uuid
from urllib.error import HTTPError, URLError
from urllib.parse import urlsplit
from urllib.request import ProxyHandler, Request, build_opener

from verify_release_health import NoRedirect


def local_origin(value):
    parts = urlsplit(value)
    if (parts.scheme != "http" or parts.hostname != "127.0.0.1"
            or parts.username or parts.password or parts.path not in ("", "/")
            or parts.query or parts.fragment or not parts.port):
        raise ValueError("use a numeric loopback HTTP origin and explicit port")
    return f"http://127.0.0.1:{parts.port}"


class SmokeFailure(Exception):
    pass


def require(condition, message):
    if not condition:
        raise SmokeFailure(message)


class Client:
    def __init__(self, origin):
        self.origin = local_origin(origin)
        self.opener = build_opener(ProxyHandler({}), NoRedirect())

    def call(self, method, path, expected, body=None, token=None, language="en", idempotency_key=None):
        headers = {"Accept": "application/json", "Accept-Language": language}
        if token:
            headers["Authorization"] = "Bearer " + token
        if idempotency_key:
            headers["Idempotency-Key"] = idempotency_key
        data = None
        if body is not None:
            headers["Content-Type"] = "application/json"
            data = json.dumps(body).encode()
        request = Request(self.origin + path, data=data, headers=headers, method=method)
        try:
            response = self.opener.open(request, timeout=15)
        except HTTPError as error:
            response = error
        with response:
            code = response.code
            require(code == expected, f"{method} {path}: expected {expected}, got {code}")
            media = response.headers.get("Content-Type", "").split(";")[0].strip().lower()
            require(media == ("application/problem+json" if expected >= 400 else "application/json"),
                    f"{method} {path}: unexpected response media type")
            raw = response.read(65537)
            require(len(raw) <= 65536, f"{method} {path}: response exceeds limit")
        payload = json.loads(raw)
        require(isinstance(payload, dict), f"{method} {path}: expected JSON object")
        print(f"PASS {method} {path} {code}")
        return payload


def token_pair(payload):
    data = payload.get("data")
    require(isinstance(data, dict), "missing token envelope")
    require(all(isinstance(data.get(k), str) and data[k] for k in ("access_token", "refresh_token")),
            "missing mobile token pair")
    require(data.get("token_type") == "Bearer" and type(data.get("expires_in")) is int
            and data["expires_in"] > 0, "invalid token metadata")
    return data["access_token"], data["refresh_token"]


def check_profile(payload, email):
    data = payload.get("data")
    require(isinstance(data, dict) and data.get("email") == email, "unexpected account profile")
    require(isinstance(data.get("id"), str) and data["id"], "missing profile id")
    require(data.get("locale") == "ar" and isinstance(data.get("roles"), list), "invalid profile locale/roles")
    return data


def run(origin):
    client = Client(origin)
    email = f"mobile-smoke-{uuid.uuid4().hex}@example.invalid"
    password = secrets.token_urlsafe(32)
    device = "mobile-smoke"
    client.call("GET", "/api/v1/me", 401)
    first_access, _ = token_pair(client.call("POST", "/api/v1/auth/register", 201,
        {"name": "Synthetic Mobile Smoke", "email": email, "password": password,
         "locale": "ar", "device_name": device}))
    profile = check_profile(client.call("GET", "/api/v1/me", 200, token=first_access), email)
    alias = check_profile(client.call("GET", "/api/v1/auth/me", 200, token=first_access), email)
    require(profile == alias, "profile aliases disagree")
    access, refresh = token_pair(client.call("POST", "/api/v1/auth/login", 200,
        {"email": email, "password": password, "device_name": device}))
    new_access, new_refresh = token_pair(client.call("POST", "/api/v1/auth/refresh", 200,
        {"refresh_token": refresh, "device_name": device}))
    require(new_access != access and new_refresh != refresh, "refresh tokens were not rotated")
    check_profile(client.call("GET", "/api/v1/me", 200, token=new_access, language="ar"), email)
    before = client.call("GET", "/api/v1/me/preferences", 200, token=new_access)["data"]
    changed = client.call("PATCH", "/api/v1/me/preferences", 200,
                          {"locale": "en", "timezone_id": "Asia/Riyadh"}, token=new_access,
                          idempotency_key="mobile-preferences-" + uuid.uuid4().hex)["data"]
    after = client.call("GET", "/api/v1/me/preferences", 200, token=new_access)["data"]
    require(changed == after and after["locale"] == "en" and after["timezone_id"] == "Asia/Riyadh"
            and before["country_selected"] == after["country_selected"], "regional preferences not persisted independently")
    client.call("POST", "/api/v1/auth/logout", 200, {"all_devices": True}, token=new_access)
    client.call("GET", "/api/v1/me", 401, token=new_access)


def main():
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument("origin")
    parser.add_argument("--disposable-database", action="store_true",
                        help="explicitly confirm this loopback API uses an isolated disposable database")
    args = parser.parse_args()
    if not args.disposable_database:
        parser.error("refusing account creation without --disposable-database")
    try:
        run(args.origin)
    except SmokeFailure as error:
        print(f"Mobile HTTP smoke FAILED: {error}", file=sys.stderr)
        return 1
    except (ValueError, URLError, OSError, TypeError, KeyError):
        print("Mobile HTTP smoke FAILED: invalid origin, HTTP transport or JSON; inspect isolated server logs.", file=sys.stderr)
        return 1
    print("Mobile HTTP smoke PASSED; synthetic account remains only in disposable database.")
    return 0


if __name__ == "__main__":
    sys.exit(main())
