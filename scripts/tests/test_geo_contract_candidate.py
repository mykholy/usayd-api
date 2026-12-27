import json
import unittest
from pathlib import Path

ROOT = Path(__file__).resolve().parents[2]

class GeoCandidateTest(unittest.TestCase):
    def setUp(self):
        self.draft = json.loads((ROOT / "docs/api/proposals/geo-public-v0.1.0.json").read_text())
        self.register = json.loads((ROOT / "docs/api/proposals/geo-register.json").read_text())
        self.implemented = json.loads((ROOT / "docs/api/implemented.openapi.json").read_text())

    def test_candidate_separate_from_runtime_contract(self):
        self.assertEqual("PROPOSED_NOT_APPROVED", self.register["status"])
        self.assertTrue(self.register["no_runtime_activation"])
        self.assertEqual("0.1.0-proposal", self.draft["info"]["version"])
        for path, operations in self.draft["paths"].items():
            self.assertEqual({"get"}, set(operations))
            self.assertEqual([], operations["get"]["security"])
            self.assertEqual("PROPOSED", operations["get"]["x-status"])
            self.assertEqual("public", operations["get"]["x-data-classification"])

    def test_public_projection_and_money_boundaries(self):
        schemas = self.draft["components"]["schemas"]
        market = schemas["Market"]
        self.assertEqual(["active", "paused"], market["properties"]["status"]["enum"])
        self.assertFalse(market["allOf"][0]["then"]["properties"]["checkout_enabled"]["const"])
        money = schemas["CurrencyMoney"]
        self.assertEqual("integer", money["properties"]["amount_minor"]["type"])
        self.assertEqual(0, money["properties"]["amount_minor"]["minimum"])
        self.assertIn("fraction_digits", money["required"])
        expected_scales = {
            "KWD": 3, "BHD": 3, "OMR": 3,
            "EGP": 2, "SAR": 2, "AED": 2, "QAR": 2,
            "USD": 2, "EUR": 2, "GBP": 2,
        }
        admitted = set(money["properties"]["currency"]["enum"])
        scales = {}
        for rule in money["allOf"]:
            self.assertEqual({"if", "then"}, set(rule))
            self.assertEqual({"properties", "required"}, set(rule["if"]))
            self.assertEqual({"currency"}, set(rule["if"]["properties"]))
            self.assertEqual(["currency"], rule["if"]["required"])
            self.assertEqual({"enum"}, set(rule["if"]["properties"]["currency"]))
            self.assertEqual({"properties"}, set(rule["then"]))
            self.assertEqual({"fraction_digits"}, set(rule["then"]["properties"]))
            self.assertEqual({"const"}, set(rule["then"]["properties"]["fraction_digits"]))
            scale = rule["then"]["properties"]["fraction_digits"]["const"]
            for code in rule["if"]["properties"]["currency"]["enum"]:
                self.assertNotIn(code, scales, f"Duplicate currency rule: {code}")
                scales[code] = scale
        self.assertEqual(expected_scales, scales)
        self.assertEqual(admitted, set(scales))
        self.assertEqual(admitted, set(market["properties"]["default_currency"]["enum"]))
        for name in ["MarketListResponse", "PriceBookResponse"]:
            cursor = schemas[name]["properties"]["next_cursor"]
            self.assertEqual(1, cursor["minLength"])
            self.assertEqual(["string", "null"], cursor["type"])
        description = self.draft["paths"]["/api/v1/public/markets"]["get"]["description"]
        self.assertIn("A paused-only catalogue returns", description)
        self.assertIn("explicitly approved and published", description)
        self.assertIn("exclude unapproved records even if published", description)
        pricing = self.draft["paths"]["/api/v1/public/pricing"]["get"]["description"]
        self.assertIn("approved and published active market", pricing)

    def test_query_and_error_contract(self):
        for path, operations in self.draft["paths"].items():
            op = operations["get"]
            params = {p["name"]: p for p in op["parameters"] if "name" in p}
            self.assertEqual(100, params["limit"]["schema"]["maximum"])
            self.assertEqual(512, params["cursor"]["schema"]["maxLength"])
            self.assertEqual({"200", "422", "429", "500"}, set(op["responses"]))
            for code in ["422", "429", "500"]:
                self.assertIn("application/problem+json", op["responses"][code]["content"])
            if path.endswith("/pricing"):
                self.assertTrue(params["country"]["required"])
                self.assertEqual("^[A-Z]{2}$", params["country"]["schema"]["pattern"])

    def test_all_local_refs_resolve_and_no_implemented_overlap(self):
        def walk(node):
            if isinstance(node, dict):
                if "$ref" in node:
                    target = self.draft
                    self.assertTrue(node["$ref"].startswith("#/"))
                    for segment in node["$ref"][2:].split("/"):
                        target = target[segment]
                    self.assertIsInstance(target, dict)
                for value in node.values():
                    walk(value)
            elif isinstance(node, list):
                for value in node:
                    walk(value)
        walk(self.draft)
        keys = [(x["method"], x["path"]) for x in self.register["operations"]]
        self.assertEqual(len(keys), len(set(keys)))
        self.assertEqual(13, len(keys))
        self.assertEqual(1, sum(x["state"] == "implemented_v0.3.0" for x in self.register["operations"]))

if __name__ == "__main__":
    unittest.main()
