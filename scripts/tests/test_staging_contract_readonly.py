import sys
from contextlib import redirect_stderr, redirect_stdout
from io import StringIO
from http.client import BadStatusLine, IncompleteRead
import unittest
from unittest.mock import patch
from urllib.error import URLError
from pathlib import Path

sys.path.insert(0, str(Path(__file__).resolve().parents[1]))
from verify_staging_contract_readonly import Client, checkpoint, main, origin, run, validate_cairo, validate_problem


class ContractReadOnlyTest(unittest.TestCase):
    def test_origin_rejects_unsafe_targets(self):
        self.assertEqual(origin("https://example.invalid"), "https://example.invalid")
        self.assertEqual(origin("http://127.0.0.1:8000"), "http://127.0.0.1:8000")
        for value in ("http://example.invalid", "https://user:pass@example.invalid", "https://example.invalid/a", "https://example.invalid?q=x", "https://example.invalid:0"):
            with self.subTest(value=value), self.assertRaises(ValueError):
                origin(value)

    def test_problem_and_timezone_validation(self):
        problem = {"type": "urn:error", "title": "Error", "detail": "Error", "instance": "/api/v1/me", "status": 401, "code": "UNAUTHORIZED"}
        validate_problem(problem, 401, "UNAUTHORIZED")
        for bad in ({}, {**problem, "status": 200}, {**problem, "code": "FORBIDDEN"}, {**problem, "errorCode": "FORBIDDEN"}):
            with self.assertRaises(ValueError):
                validate_problem(bad, 401, "UNAUTHORIZED")
        cairo = {"id": "Africa/Cairo", "city_label_ar": "القاهرة", "city_label_en": "Cairo", "utc_offset_now": "+02:00"}
        validate_cairo({"data": [cairo]})
        for bad in ({"data": []}, {"data": [cairo, cairo]}, {"data": [{**cairo, "utc_offset_now": 2}]}):
            with self.assertRaises(ValueError):
                validate_cairo(bad)

    def test_readonly_matrix_checks_both_languages_and_fails_closed(self):
        class Fake:
            calls = []

            def get(self, path, language, status):
                self.calls.append((path, language, status))
                if path.endswith("/health"):
                    return {}
                if status == 200:
                    return {"data": [{"id": "Africa/Cairo", "city_label_ar": "القاهرة", "city_label_en": "Cairo", "utc_offset_now": "+02:00"}]}
                return {"type": "urn:error", "title": "Error", "detail": "Error", "instance": path, "status": status,
                        "code": "UNAUTHORIZED" if status == 401 else "VALIDATION_FAILED"}

        client = Fake()
        output = StringIO()
        with redirect_stdout(output):
            run(client)
        self.assertEqual(len(output.getvalue().splitlines()), 10)
        self.assertTrue(all(line.startswith('PASS GET ') for line in output.getvalue().splitlines()))
        self.assertEqual(len(client.calls), 10)
        self.assertEqual({call[1] for call in client.calls}, {"ar", "en"})
        self.assertEqual({call[2] for call in client.calls}, {200, 401, 422})

    def test_invalid_payload_never_emits_pass(self):
        class Bad:
            def get(self, path, language, status):
                return {"data": []}

        output = StringIO()
        with redirect_stdout(output), self.assertRaises(ValueError):
            checkpoint(Bad(), "/api/v1/public/timezones?country=EG", "en", 200, validate_cairo)
        self.assertEqual(output.getvalue(), "")

    def test_invalid_problem_never_emits_pass(self):
        class Bad:
            def get(self, path, language, status):
                return {"status": 401, "code": "FORBIDDEN"}

        output = StringIO()
        with redirect_stdout(output), self.assertRaises(ValueError):
            checkpoint(Bad(), "/api/v1/me", "ar", 401,
                       lambda body: validate_problem(body, 401, "UNAUTHORIZED"))
        self.assertEqual(output.getvalue(), "")

    def test_cli_reports_first_http_failure_without_reading_body(self):
        class BlockedResponse:
            code = 403

            def __enter__(self):
                return self

            def __exit__(self, *args):
                return False

            def read(self, *args):
                raise AssertionError("unexpected response body should not be read")

        client = Client("https://example.invalid", 1)
        with patch.object(client.opener, "open", return_value=BlockedResponse()) as request:
            with patch("verify_staging_contract_readonly.Client", return_value=client):
                with patch.object(sys, "argv", ["smoke", "https://example.invalid"]):
                    out, err = StringIO(), StringIO()
                    with redirect_stdout(out), redirect_stderr(err):
                        self.assertEqual(main(), 1)
        self.assertEqual(request.call_count, 1)
        self.assertEqual(out.getvalue(), "")
        self.assertEqual(err.getvalue(), "FAIL GET /api/v1/health ar: expected HTTP 200, got HTTP 403\n")

    def test_transport_and_validation_messages_do_not_echo_exceptions(self):
        for exception, reason in ((URLError("private-host"), "transport failed"),
                                  (BadStatusLine("private-status-line"), "transport failed"),
                                  (IncompleteRead(b"private-partial-body"), "transport failed"),
                                  (ValueError("private-payload"), "response failed contract validation")):
            with self.subTest(reason=reason):
                client = Client("https://example.invalid", 1)
                with patch.object(client, "get", side_effect=exception):
                    with self.assertRaisesRegex(ValueError, f"^FAIL GET /api/v1/health en: {reason}$") as failure:
                        checkpoint(client, "/api/v1/health", "en", 200)
                self.assertIsNone(failure.exception.__cause__)

    def test_cli_sanitizes_malformed_http_status_line(self):
        client = Client("https://example.invalid", 1)
        with patch.object(client.opener, "open", side_effect=BadStatusLine("private-status-line")) as request:
            with patch("verify_staging_contract_readonly.Client", return_value=client):
                with patch.object(sys, "argv", ["smoke", "https://example.invalid"]):
                    out, err = StringIO(), StringIO()
                    with redirect_stdout(out), redirect_stderr(err):
                        self.assertEqual(main(), 1)
        self.assertEqual(request.call_count, 1)
        self.assertEqual(out.getvalue(), "")
        self.assertEqual(err.getvalue(), "FAIL GET /api/v1/health ar: transport failed\n")
