#!/usr/bin/env python3
"""Offline preflight for a pinned, externally approved producer artifact.

This checks identity and integrity, not release approval or server behavior.
Never send HTTP requests or invent a response fixture.
"""
import argparse
import hashlib
import re
from pathlib import Path

from publish_api_contract import strict_json, version
from verify_openapi_contract import HTTP_METHODS, check_references, path_item

FILES = {"implemented.openapi.json", "manifest.json", "SHA256SUMS"}


def verify_bundle(directory, *, expected_commit, expected_version, expected_sha256):
    if not re.fullmatch(r"[0-9a-f]{40}", expected_commit):
        raise ValueError("Expected full producer commit SHA")
    if not re.fullmatch(r"[0-9a-f]{64}", expected_sha256):
        raise ValueError("Expected full contract SHA256")
    if not re.fullmatch(r"(0|[1-9]\d*)\.(0|[1-9]\d*)\.(0|[1-9]\d*)", expected_version):
        raise ValueError("Expected stable pinned contract version")
    entries = {p.name: p for p in directory.iterdir()}
    if set(entries) != FILES or any(p.is_symlink() or not p.is_file() for p in entries.values()):
        raise ValueError("Unexpected artifact contents")
    raw = entries["implemented.openapi.json"].read_bytes()
    digest = hashlib.sha256(raw).hexdigest()
    if digest != expected_sha256:
        raise ValueError("Contract digest does not match trusted pin")
    manifest = strict_json(entries["manifest.json"].read_bytes())
    expected = {"contract": "usayd-api-implemented", "version": expected_version,
                "source_commit": expected_commit, "sha256": digest,
                "file": "implemented.openapi.json"}
    for key, value in expected.items():
        if manifest.get(key) != value:
            raise ValueError("Manifest mismatch: " + key)
    if entries["SHA256SUMS"].read_bytes() != (digest + "  implemented.openapi.json\n").encode():
        raise ValueError("Checksum manifest mismatch")
    document = strict_json(raw)
    version(document)
    if document["info"]["version"] != expected_version:
        raise ValueError("Document version mismatch")
    if not document["openapi"].startswith("3.1."):
        raise ValueError("Expected OpenAPI 3.1")
    check_references(document, document)
    operations = {}
    for path, item in document["paths"].items():
        if not path.startswith("/api/") or path.startswith("/api/v1/test/"):
            raise ValueError("Unsupported consumer route: " + path)
        for method, operation in path_item(document, item).items():
            if method not in HTTP_METHODS:
                continue
            operation_id = operation["operationId"]
            if not isinstance(operation_id, str) or not operation_id.strip() or operation_id in operations:
                raise ValueError("Missing or duplicate operation ID")
            operations[operation_id] = (method.upper(), path)
    if not operations:
        raise ValueError("Empty implemented operation catalog")
    return operations


def main():
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument("directory", type=Path)
    parser.add_argument("--commit", required=True)
    parser.add_argument("--version", required=True)
    parser.add_argument("--sha256", required=True)
    args = parser.parse_args()
    try:
        operations = verify_bundle(args.directory, expected_commit=args.commit,
                                   expected_version=args.version, expected_sha256=args.sha256)
    except (OSError, ValueError, KeyError, TypeError, AttributeError) as error:
        parser.exit(1, f"Consumer contract verification failed: {error}\n")
    print(f"Verified pinned artifact; {len(operations)} operations. Release approval and SDK tests remain separate.")


if __name__ == "__main__":
    main()
