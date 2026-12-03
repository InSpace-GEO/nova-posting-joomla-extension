"""Extract the connector schemas the extension validates against from posting-service's
external OpenAPI file. The OpenAPI file itself is not in this public repository; only the
extract is, together with the posting-service commit it came from (contract/SOURCE_COMMIT).

    git -C <posting-service> show <commit>:service/openapi/external.openapi.yaml > /tmp/external.openapi.yaml
    docker run --rm -v "$PWD:/repo" -v /tmp/external.openapi.yaml:/spec.yaml:ro -w /repo python:3.12-alpine \
      sh -c 'pip -q install pyyaml && python -I scripts/extract-schemas.py /spec.yaml'

Writes src/com_novaposting/administrator/contract.json: the transitive closure of the schemas
named in ROOTS, kept under components/schemas so the validator resolves the same $ref strings.
"""

import json
import pathlib
import sys

import yaml

ROOT = pathlib.Path(__file__).resolve().parent.parent
SPEC = pathlib.Path(sys.argv[1]) if len(sys.argv) > 1 else pathlib.Path("/spec.yaml")
OUT = ROOT / "src" / "com_novaposting" / "administrator" / "contract.json"
ROOTS = [
    "DeliveryPage",
    "Delivery",
    "ConnectorEventInput",
    "ConnectorEventAccepted",
    "ErrorEnvelope",
    "ConflictEnvelope",
    "DeliverySupersededError",
    "DeliveryPayloadPurgedError",
    # V3 layout sync (templates and defaults)
    "PublishingTemplateInputV3",
    "PublishingTemplate",
    "PublishingTemplateDefaults",
    "PublishingTemplateDefaultsInput",
    "PublishingTemplatePreconditionError",
]
PREFIX = "#/components/schemas/"


def refs(node):
    if isinstance(node, dict):
        for key, value in node.items():
            if key == "$ref" and isinstance(value, str):
                yield value
            else:
                yield from refs(value)
    elif isinstance(node, list):
        for value in node:
            yield from refs(value)


def main() -> int:
    spec = yaml.safe_load(SPEC.read_text(encoding="utf-8"))
    schemas = spec["components"]["schemas"]
    wanted, queue = {}, list(ROOTS)
    while queue:
        name = queue.pop()
        if name in wanted:
            continue
        if name not in schemas:
            print(f"missing schema {name}", file=sys.stderr)
            return 1
        wanted[name] = schemas[name]
        for ref in refs(schemas[name]):
            if not ref.startswith(PREFIX):
                print(f"unsupported $ref {ref} in {name}", file=sys.stderr)
                return 1
            queue.append(ref[len(PREFIX):])
    document = {
        "openapi_version": spec["info"]["version"],
        "source": "posting-service service/openapi/external.openapi.yaml",
        "components": {"schemas": {name: wanted[name] for name in sorted(wanted)}},
    }
    OUT.write_text(json.dumps(document, indent=1, sort_keys=True) + "\n", encoding="utf-8")
    print(f"wrote {OUT.relative_to(ROOT)} with {len(wanted)} schemas")
    return 0


if __name__ == "__main__":
    sys.exit(main())
