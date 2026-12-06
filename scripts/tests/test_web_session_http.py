import sys
import unittest
from pathlib import Path

sys.path.insert(0, str(Path(__file__).resolve().parents[1]))
from verify_web_session_http import SessionClient, SmokeFailure, verify_session_response


class WebSessionSmokeTest(unittest.TestCase):
    def test_only_numeric_loopback_origin(self):
        for value in ("https://example.invalid", "http://localhost:8000",
                      "http://127.0.0.1:8000/path", "http://127.0.0.1:8000?q=1"):
            with self.subTest(value=value), self.assertRaises(ValueError):
                SessionClient(value)

    def test_missing_csrf_cookie_fails_closed(self):
        with self.assertRaises(SmokeFailure):
            SessionClient("http://127.0.0.1:8000").csrf()

    def test_session_response_rejects_token_pair_and_wrong_account(self):
        valid = {"data": {"session_authenticated": True, "user": {"id": "1", "email": "fixture@example.invalid"}}}
        self.assertEqual(verify_session_response(valid, "fixture@example.invalid"), "1")
        for bad in ({"data": {"access_token": "test"}},
                    {"data": {**valid["data"], "refresh_token": "test"}},
                    {"data": {**valid["data"], "session_authenticated": False}},
                    {"data": {**valid["data"], "user": {"id": "1", "email": "other@example.invalid"}}}):
            with self.assertRaises(SmokeFailure):
                verify_session_response(bad, "fixture@example.invalid")
