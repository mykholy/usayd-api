import copy
import hashlib
import json
import sys
import tempfile
import unittest
from decimal import Decimal
from pathlib import Path

sys.path.insert(0, str(Path(__file__).resolve().parents[1]))
from publish_api_contract import compatible, publish, strict_json
from verify_consumer_contract import verify_bundle


class StrictContractJsonTest(unittest.TestCase):
    def test_duplicate_nested_members_and_nonfinite_values_rejected(self):
        for raw in (b'{"info":{"version":"0.1.0","version":"0.2.0"}}',
                    b'{"value":NaN}', b'{"value":Infinity}', b'{"value":-Infinity}',
                    b'{"value":1e999}', b'{"value":-1e999}'):
            with self.subTest(raw=raw), self.assertRaises(ValueError):
                strict_json(raw)

    def test_unique_members_and_valid_number_allowed(self):
        self.assertEqual(strict_json(b'{"a":{"x":1},"b":{"x":2},"n":1.25}'),
                         {"a": {"x": 1}, "b": {"x": 2}, "n": Decimal("1.25")})

    def test_publication_rejects_ambiguous_bytes_before_writing(self):
        with tempfile.TemporaryDirectory() as tmp:
            output = Path(tmp)
            with self.assertRaisesRegex(ValueError, "Duplicate JSON member"):
                publish(b'{"info":{"version":"0.1.0","version":"0.2.0"}}', "a"*40, output)
            self.assertEqual(list(output.iterdir()), [])


class ContractCompatibilityTest(unittest.TestCase):
    def setUp(self):
        self.old = {
            "openapi": "3.1.0", "info": {"title": "Fixture", "version": "0.1.0"},
            "paths": {"/api/v1/items": {"get": {
                "operationId": "listItems", "responses": {"200": {"description": "OK"}},
                "security": [{"bearer": []}],
            }}},
            "components": {
                "securitySchemes": {"bearer": {"type": "http", "scheme": "bearer"}},
                "schemas": {"Item": {"type": "object", "properties": {"id": {"type": "integer"}}}},
            },
        }
        self.new = copy.deepcopy(self.old)

    def test_unchanged_allowed(self):
        compatible(self.old, self.new)

    def test_new_endpoint_requires_minor_increase(self):
        self.new["paths"]["/api/v1/new"] = {"get": {"operationId": "new", "responses": {"200": {"description": "OK"}}}}
        self.new["info"]["version"] = "0.1.1"
        with self.assertRaisesRegex(ValueError, "minor"):
            compatible(self.old, self.new)
        self.new["info"]["version"] = "0.2.0"
        compatible(self.old, self.new)

    def test_new_method_and_component_allowed(self):
        self.new["paths"]["/api/v1/items"]["post"] = {"operationId": "create", "responses": {"201": {"description": "Created"}}}
        self.new["components"]["schemas"]["NewItem"] = {"type": "string"}
        self.new["info"]["version"] = "0.2.0"
        compatible(self.old, self.new)

    def test_removed_operation_rejected_even_with_version_bump(self):
        del self.new["paths"]["/api/v1/items"]["get"]
        self.new["info"]["version"] = "0.2.0"
        with self.assertRaisesRegex(ValueError, "changed existing path"):
            compatible(self.old, self.new)

    def test_existing_schema_change_rejected(self):
        self.new["components"]["schemas"]["Item"]["properties"]["id"]["type"] = "string"
        with self.assertRaisesRegex(ValueError, "changed existing component"):
            compatible(self.old, self.new)

    def test_existing_json_types_cannot_change_even_with_version_bump(self):
        for location in ("global", "info", "operation", "component"):
            with self.subTest(location=location):
                before = copy.deepcopy(self.old)
                if location == "global":
                    target = before
                elif location == "info":
                    target = before["info"]
                elif location == "operation":
                    target = before["paths"]["/api/v1/items"]["get"]
                else:
                    target = before["components"]["schemas"]["Item"]
                target["x-test"] = {"nested": [True]}
                after = copy.deepcopy(before)
                if location == "global":
                    changed = after
                elif location == "info":
                    changed = after["info"]
                elif location == "operation":
                    changed = after["paths"]["/api/v1/items"]["get"]
                else:
                    changed = after["components"]["schemas"]["Item"]
                changed["x-test"]["nested"][0] = 1
                after["info"]["version"] = "0.2.0"
                with self.assertRaises(ValueError):
                    compatible(before, after)

    def test_existing_decimal_constraint_cannot_change_below_float_precision(self):
        self.old["components"]["schemas"]["Item"]["properties"]["ratio"] = {
            "type": "number", "maximum": "EXACT_VALUE"}
        before = json.dumps(self.old).replace('"EXACT_VALUE"', "0.1000000000000000001")
        after = before.replace("0.1.0", "0.1.1").replace(
            "0.1000000000000000001", "0.1000000000000000002")
        self.assertEqual(float("0.1000000000000000001"), float("0.1000000000000000002"))
        with self.assertRaisesRegex(ValueError, "changed existing component"):
            compatible(strict_json(before), strict_json(after), bytes_changed=True)
        equivalent = before.replace("0.1.0", "0.1.1").replace(
            "0.1000000000000000001", "0.100000000000000000100")
        compatible(strict_json(before), strict_json(equivalent), bytes_changed=True)

    def test_version_rejects_non_ascii_digits(self):
        for value in ("0.1١.0", "0.1.1١"):
            with self.subTest(value=value), self.assertRaisesRegex(ValueError, "MAJOR.MINOR.PATCH"):
                self.new["info"]["version"] = value
                compatible(self.old, self.new)

    def test_security_relaxation_rejected(self):
        self.new["paths"]["/api/v1/items"]["get"]["security"] = []
        with self.assertRaisesRegex(ValueError, "changed existing path"):
            compatible(self.old, self.new)

    def test_global_security_and_path_metadata_frozen(self):
        self.new["security"] = []
        with self.assertRaisesRegex(ValueError, "global contract"):
            compatible(self.old, self.new)
        self.new = copy.deepcopy(self.old)
        self.new["paths"]["/api/v1/items"]["parameters"] = []
        with self.assertRaisesRegex(ValueError, "path-level"):
            compatible(self.old, self.new)

    def test_version_regression_or_major_rejected(self):
        for value in ("0.0.9", "1.0.0", "0.1.0-beta"):
            with self.subTest(value=value), self.assertRaises(ValueError):
                self.new["info"]["version"] = value
                compatible(self.old, self.new)

    def test_same_version_different_bytes_rejected(self):
        with self.assertRaisesRegex(ValueError, "increased version"):
            compatible(self.old, self.new, bytes_changed=True)
        self.new["info"]["version"] = "0.1.1"
        compatible(self.old, self.new, bytes_changed=True)

    def test_broken_reference_rejected(self):
        self.new["info"]["version"] = "0.2.0"
        self.new["components"]["schemas"]["Broken"] = {"$ref": "#/components/schemas/Missing"}
        with self.assertRaisesRegex(ValueError, "Unresolved reference"):
            compatible(self.old, self.new)

    def test_artifact_exact_bytes_hash_version_and_commit(self):
        raw = json.dumps(self.old).encode()
        with tempfile.TemporaryDirectory() as tmp:
            output = Path(tmp)
            publish(raw, "a" * 40, output)
            manifest = json.loads((output / "manifest.json").read_text())
            self.assertEqual(manifest["version"], "0.1.0")
            self.assertEqual(manifest["source_commit"], "a" * 40)
            self.assertEqual(manifest["sha256"], hashlib.sha256(raw).hexdigest())
            self.assertEqual((output / manifest["file"]).read_bytes(), raw)
            self.assertEqual((output / "SHA256SUMS").read_text(), manifest["sha256"] + "  implemented.openapi.json\n")
            with self.assertRaises(ValueError):
                publish(raw, "main", output)



class ConsumerArtifactTest(unittest.TestCase):
    def setUp(self):
        self.tmp = tempfile.TemporaryDirectory()
        self.addCleanup(self.tmp.cleanup)
        self.directory = Path(self.tmp.name)
        self.raw = (Path(__file__).resolve().parents[2] / "docs/api/implemented.openapi.json").read_bytes()
        self.document = json.loads(self.raw)
        self.commit = "a" * 40
        self.version = self.document["info"]["version"]
        self.digest = hashlib.sha256(self.raw).hexdigest()
        publish(self.raw, self.commit, self.directory)

    def verify(self, **pins):
        expected = {"expected_commit": self.commit, "expected_version": self.version,
                    "expected_sha256": self.digest}
        return verify_bundle(self.directory, **(expected | pins))

    def test_actual_implemented_contract_roundtrip(self):
        operations = self.verify()
        expected = {op["operationId"]: (method.upper(), path)
                    for path, item in self.document["paths"].items()
                    for method, op in item.items() if method in {"get", "post", "put", "patch", "delete", "head", "options", "trace"}}
        self.assertEqual(operations, expected)
        self.assertEqual(operations["health"], ("GET", "/api/v1/health"))

    def test_wrong_external_pin_rejected(self):
        for pins in ({"expected_commit": "b"*40}, {"expected_version": "999.0.0"},
                     {"expected_sha256": "0"*64}):
            with self.subTest(pins=pins), self.assertRaises(ValueError):
                self.verify(**pins)

    def test_self_consistent_tampered_bundle_rejected(self):
        changed = self.raw + b" "
        publish(changed, self.commit, self.directory)
        with self.assertRaisesRegex(ValueError, "trusted pin"):
            self.verify()

    def test_manifest_and_checksum_tampering_rejected(self):
        manifest_path = self.directory / "manifest.json"
        manifest = json.loads(manifest_path.read_text())
        manifest["file"] = "../outside.json"
        manifest_path.write_text(json.dumps(manifest))
        with self.assertRaisesRegex(ValueError, "Manifest mismatch"):
            self.verify()
        publish(self.raw, self.commit, self.directory)
        (self.directory / "SHA256SUMS").write_text(self.digest + "  other.json\n")
        with self.assertRaisesRegex(ValueError, "Checksum manifest"):
            self.verify()

    def test_duplicate_manifest_member_rejected(self):
        path = self.directory / "manifest.json"
        raw = path.read_text()
        path.write_text(raw.replace("{", '{"contract":"untrusted",', 1))
        with self.assertRaisesRegex(ValueError, "Duplicate JSON member"):
            self.verify()

    def test_pinned_ambiguous_document_rejected_even_with_matching_hash(self):
        raw = self.raw.replace(b"{", b'{"openapi":"3.0.0",', 1)
        digest = hashlib.sha256(raw).hexdigest()
        manifest_path = self.directory / "manifest.json"
        manifest = json.loads(manifest_path.read_text())
        manifest["sha256"] = digest
        manifest_path.write_text(json.dumps(manifest))
        (self.directory / "implemented.openapi.json").write_bytes(raw)
        (self.directory / "SHA256SUMS").write_text(digest + "  implemented.openapi.json\n")
        with self.assertRaisesRegex(ValueError, "Duplicate JSON member"):
            self.verify(expected_sha256=digest)

    def test_extra_file_or_symlink_rejected(self):
        extra = self.directory / "unexpected"
        extra.write_text("unexpected")
        with self.assertRaisesRegex(ValueError, "Unexpected artifact"):
            self.verify()
        extra.unlink()
        path = self.directory / "SHA256SUMS"
        with tempfile.TemporaryDirectory() as outside:
            target = Path(outside) / "sums"
            target.write_bytes(path.read_bytes())
            path.unlink()
            path.symlink_to(target)
            with self.assertRaisesRegex(ValueError, "Unexpected artifact"):
                self.verify()

    def test_duplicate_operation_id_rejected(self):
        document = copy.deepcopy(self.document)
        document["paths"]["/api/v1/duplicate"] = copy.deepcopy(document["paths"]["/api/v1/health"])
        raw = json.dumps(document).encode()
        publish(raw, self.commit, self.directory)
        with self.assertRaisesRegex(ValueError, "duplicate operation"):
            self.verify(expected_sha256=hashlib.sha256(raw).hexdigest())

    def test_test_harness_route_rejected(self):
        document = copy.deepcopy(self.document)
        document["paths"]["/api/v1/test/fixture"] = document["paths"].pop("/api/v1/health")
        raw = json.dumps(document).encode()
        publish(raw, self.commit, self.directory)
        with self.assertRaisesRegex(ValueError, "Unsupported consumer route"):
            self.verify(expected_sha256=hashlib.sha256(raw).hexdigest())



class MobileHandoffTest(unittest.TestCase):
    def test_loopback_origin_and_reject_nonlocal_or_ambiguous(self):
        from verify_mobile_auth_http import local_origin
        self.assertEqual(local_origin("http://127.0.0.1:8000/"), "http://127.0.0.1:8000")
        for origin in ("https://example.com:443", "http://localhost:8000",
                       "http://127.0.0.1:8000/api", "http://127.0.0.1:8000/?x=1",
                       "http://user@127.0.0.1:8000", "http://127.0.0.1"):
            with self.subTest(origin=origin), self.assertRaises(ValueError):
                local_origin(origin)

    def test_collection_only_implemented_mobile_routes(self):
        root = Path(__file__).resolve().parents[2]
        spec = json.loads((root / "docs/api/implemented.openapi.json").read_text())
        collection = json.loads((root / "docs/api/mobile-auth.postman_collection.json").read_text())
        expected = {("GET", "/api/v1/health"), ("POST", "/api/v1/auth/register"),
                    ("POST", "/api/v1/auth/login"), ("POST", "/api/v1/auth/refresh"),
                    ("POST", "/api/v1/auth/logout"), ("GET", "/api/v1/auth/me"),
                    ("GET", "/api/v1/me")}
        actual = set()
        for item in collection["item"]:
            req = item["request"]
            url = req["url"]
            self.assertTrue(url.startswith("{{base_url}}/"))
            path = url.removeprefix("{{base_url}}")
            method = req["method"]
            self.assertIn(method.lower(), spec["paths"][path])
            actual.add((method, path))
            if "body" in req:
                body = json.loads(req["body"]["raw"])
                schema = spec["paths"][path][method.lower()]["requestBody"]["content"]["application/json"]["schema"]
                self.assertTrue(set(schema.get("required", [])) <= body.keys() <= schema["properties"].keys())
        self.assertEqual(actual, expected)
        self.assertEqual(len(collection["item"]), len(expected))
        variables = {v["key"]: v["value"] for v in collection["variable"]}
        self.assertEqual(variables["base_url"], "http://127.0.0.1:8000")
        for key in ("email", "password", "access_token", "refresh_token"):
            self.assertEqual(variables[key], "")



class CurriculumReviewCandidateTest(unittest.TestCase):
    def setUp(self):
        root = Path(__file__).resolve().parents[2]
        self.draft = json.loads((root / "docs/api/proposals/curr-public-v0.1.0.json").read_text())
        self.register = json.loads((root / "docs/api/proposals/curr-register.json").read_text())
        self.implemented = json.loads((root / "docs/api/implemented.openapi.json").read_text())

    def test_candidate_isolation(self):
        self.assertEqual("PROPOSED_NOT_APPROVED", self.register["status"])
        self.assertTrue(self.register["no_runtime_activation"])
        self.assertEqual("0.1.0-proposal", self.draft["info"]["version"])
        self.assertEqual({"/api/v1/programs", "/api/v1/programs/{programId}"}, set(self.draft["paths"]))
        for path, methods in self.draft["paths"].items():
            self.assertEqual({"get"}, set(methods))
            op = methods["get"]
            self.assertEqual([], op["security"])
            self.assertEqual("PROPOSED", op["x-status"])
            self.assertEqual("public", op["x-data-classification"])
            params = {p["name"]: p for p in op["parameters"]}
            self.assertTrue(params["country"]["required"])
            self.assertEqual("^[A-Z]{2}$", params["country"]["schema"]["pattern"])
            self.assertIn("application/problem+json", op["responses"]["422"]["content"])

    def test_public_projection_and_pagination(self):
        schemas = self.draft["components"]["schemas"]
        self.assertFalse(schemas["Program"]["additionalProperties"])
        self.assertEqual({"id", "slug", "title_ar", "title_en", "level", "description_ar", "description_en"}, set(schemas["Program"]["properties"]))
        self.assertIn("title_en", schemas["Program"]["required"])
        self.assertEqual({"description_ar": ["description_en"], "description_en": ["description_ar"]}, schemas["Program"]["dependentRequired"])
        id_ref = schemas["Program"]["properties"]["id"]
        self.assertEqual(id_ref, next(p["schema"] for p in self.draft["paths"]["/api/v1/programs/{programId}"]["get"]["parameters"] if p["name"] == "programId"))
        import re
        pattern = schemas["PublicProgramId"]["pattern"]
        for value in [".", "..", "a/b", "%2e", "a?b", ""]:
            self.assertIsNone(re.fullmatch(pattern, value))
        self.assertIsNotNone(re.fullmatch(pattern, "prog-123"))
        for methods in self.draft["paths"].values():
            for response in methods["get"]["responses"].values():
                self.assertTrue(response["headers"]["Content-Language"]["required"])
                self.assertTrue(response["headers"]["Vary"]["required"])
                self.assertIsNotNone(re.search(response["headers"]["Vary"]["schema"]["pattern"], "Origin, Accept-Language"))
        cursor = schemas["ProgramListResponse"]["properties"]["next_cursor"]
        self.assertEqual(["string", "null"], cursor["type"])
        self.assertEqual(1, cursor["minLength"])
        listing = self.draft["paths"]["/api/v1/programs"]["get"]
        limit = next(p["schema"] for p in listing["parameters"] if p["name"] == "limit")
        self.assertEqual((1, 100), (limit["minimum"], limit["maximum"]))
        detail = self.draft["paths"]["/api/v1/programs/{programId}"]["get"]
        self.assertIn("identical 404", detail["description"])
        self.assertIn("application/problem+json", detail["responses"]["404"]["content"])

    def test_register_and_local_refs(self):
        def walk(node):
            if isinstance(node, dict):
                if "$ref" in node:
                    target = self.draft
                    self.assertTrue(node["$ref"].startswith("#/"))
                    for part in node["$ref"][2:].split("/"):
                        target = target[part]
                    self.assertIsInstance(target, dict)
                for value in node.values():
                    walk(value)
            elif isinstance(node, list):
                for value in node:
                    walk(value)
        walk(self.draft)
        ops = self.register["operations"]
        keys = [(op["method"], op["path"]) for op in ops]
        self.assertEqual(9, len(keys))
        self.assertEqual(len(keys), len(set(keys)))
        self.assertTrue(all(op["state"] != "APPROVED" for op in ops))

if __name__ == "__main__":
    unittest.main()
