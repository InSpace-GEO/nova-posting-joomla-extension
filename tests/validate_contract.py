"""Validate captured connector traffic against the pinned contract schemas, with an independent
OpenAPI 3.0 validator (not the extension's own SchemaValidator).

    docker run --rm -i -v "$PWD:/repo:ro" python:3.12-alpine \
      sh -c 'pip -q install openapi-schema-validator==0.6.3 >/dev/null && python -I /repo/tests/validate_contract.py' < items.json

stdin: a JSON list of {"schema": "<component name>", "body": <decoded JSON>, "label": "<text>"}.
Prints one line per failure and exits 1 if any item is invalid.
"""

import json
import sys

from openapi_schema_validator import OAS30Validator

CONTRACT = "/repo/src/com_novaposting/administrator/contract.json"


def main() -> int:
    with open(CONTRACT, encoding="utf-8") as handle:
        components = json.load(handle)["components"]
    items = json.load(sys.stdin)
    failures = 0
    for item in items:
        schema = {"$ref": "#/components/schemas/" + item["schema"], "components": components}
        errors = list(OAS30Validator(schema).iter_errors(item["body"]))
        for error in errors[:3]:
            failures += 1
            path = "/".join(str(p) for p in error.absolute_path)
            print(f"INVALID {item.get('label', '')} {item['schema']} at {path or '$'}: {error.message}")
    print(f"validated {len(items)} bodies, {failures} problems")
    return 1 if failures else 0


if __name__ == "__main__":
    sys.exit(main())
