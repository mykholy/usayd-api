#!/usr/bin/env python3
"""Credential-free, read-only smoke for the deployed implemented API contract."""
import argparse
import json
import re
import sys
from http.client import HTTPException
from urllib.error import HTTPError, URLError
from urllib.parse import urlsplit
from urllib.request import ProxyHandler, Request, build_opener

from verify_release_health import NoRedirect, probe_url, verify


class UnexpectedStatus(ValueError):
    def __init__(self, status):
        self.status = status


class CheckpointFailure(ValueError):
    pass


def require(condition, message):
    if not condition:
        raise ValueError(message)


def origin(value):
    # Reuse existing HTTPS/loopback validation; disallow invalid ports.
    result = probe_url(value)
    parts = urlsplit(value)
    require(parts.port is None or 0 < parts.port <= 65535, "invalid port")
    return result.removesuffix("/api/v1/health")


def validate_problem(body, status, code):
    require(isinstance(body, dict), "invalid problem object")
    require(body.get("status") == status and body.get("code") == code, "unexpected problem status/code")
    require(all(isinstance(body.get(key), str) and body[key] for key in ("type", "title", "detail", "instance")), "incomplete problem")
    require(body.get("errorCode", code) == code, "inconsistent problem code")


def validate_cairo(body):
    require(isinstance(body, dict) and isinstance(body.get("data"), list), "invalid timezone envelope")
    matches = [row for row in body["data"] if isinstance(row, dict) and row.get("id") == "Africa/Cairo"]
    require(len(matches) == 1, "Cairo timezone missing or duplicated")
    row = matches[0]
    require(row.get("city_label_ar") == "القاهرة" and isinstance(row.get("city_label_en"), str)
            and bool(row["city_label_en"]), "invalid timezone labels")
    require(isinstance(row.get("utc_offset_now"), str)
            and re.fullmatch(r"[+-][0-9]{2}:[0-9]{2}", row["utc_offset_now"]), "invalid timezone offset")


class Client:
    def __init__(self, base, timeout):
        self.base = origin(base)
        self.timeout = timeout
        self.opener = build_opener(ProxyHandler({}), NoRedirect())

    def get(self, path, language, expected):
        # No authentication, cookies, redirects, proxy or mutation methods.
        request = Request(self.base + path, headers={"Accept": "application/json", "Accept-Language": language}, method="GET")
        try:
            response = self.opener.open(request, timeout=self.timeout)
        except HTTPError as error:
            response = error
        with response:
            if response.code != expected:
                raise UnexpectedStatus(response.code)
            media = response.headers.get("Content-Type", "")
            wanted = "application/problem+json" if expected >= 400 else "application/json"
            require(media.split(";")[0].strip().lower() == wanted, "unexpected media type")
            require(response.headers.get("Content-Language") == language, "unexpected response language")
            raw = response.read(65537)
            require(len(raw) <= 65536, "response exceeds limit")
        body = json.loads(raw)
        if path == "/api/v1/health":
            verify(expected, media, raw)
        return body


def checkpoint(client, path, language, status, validator=None):
    try:
        body = client.get(path, language, status)
        if validator is not None:
            validator(body)
    except UnexpectedStatus as error:
        reason = f"expected HTTP {status}, got HTTP {error.status}"
    except (URLError, OSError, HTTPException):
        reason = "transport failed"
    except (ValueError, TypeError, KeyError):
        reason = "response failed contract validation"
    else:
        print(f"PASS GET {path} {language} {status}")
        return
    # Report only the fixed checkpoint and a known reason, never the response
    # body, origin, raw exception, or arbitrary response headers.
    raise CheckpointFailure(f"FAIL GET {path} {language}: {reason}") from None


def run(client):
    for language in ("ar", "en"):
        checkpoint(client, "/api/v1/health", language, 200)
        checkpoint(client, "/api/v1/public/timezones?country=EG", language, 200, validate_cairo)
        checkpoint(client, "/api/v1/public/timezones?country=egypt", language, 422,
                   lambda body: validate_problem(body, 422, "VALIDATION_FAILED"))
        for path in ("/api/v1/me", "/api/v1/me/preferences"):
            checkpoint(client, path, language, 401,
                       lambda body: validate_problem(body, 401, "UNAUTHORIZED"))


def main():
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument("origin")
    parser.add_argument("--timeout", type=float, default=10)
    args = parser.parse_args()
    try:
        require(0 < args.timeout <= 60, "invalid timeout")
        run(Client(args.origin, args.timeout))
    except CheckpointFailure as error:
        print(error, file=sys.stderr)
        return 1
    except (ValueError, URLError, OSError, HTTPException, TypeError, KeyError):
        # Never print server response bodies or raw transport details.
        print("Read-only smoke FAILED; inspect the last completed checkpoint and server logs.", file=sys.stderr)
        return 1
    print("Read-only API smoke PASSED; authenticated journeys and restore evidence remain separate.")
    return 0


if __name__ == "__main__":
    sys.exit(main())
