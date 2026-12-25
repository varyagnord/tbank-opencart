"""Validate the marking help text and literal references used by the admin UI."""
import json
import re
from pathlib import Path

root = Path(__file__).resolve().parents[1]
topics = json.loads((root / "upload/system/library/tbank/marking-help.json").read_text())


def check_text(entry, fields, topic):
    for field in fields:
        if not isinstance(entry.get(field), str) or not entry[field].strip():
            raise SystemExit(f"{topic}: missing {field}")


for key, topic in topics.items():
    check_text(topic, ("title", "summary"), key)
    if not topic.get("cases"):
        raise SystemExit(f"{key}: missing use case")
    for case in topic["cases"]:
        check_text(case, ("title", "text"), key)
    for option in topic.get("options", []):
        check_text(option, ("value", "label", "description"), key)

used = set()
for base, pattern in ((root / "providers/tbank/admin", "*.twig"), (root / "providers/tbank/admin", "*.js"), (root / "shared/admin", "*.js"), (root / "upload/admin", "*.twig"), (root / "ports", "*.twig"),
                      (root / "upload/system/library/tbank", "*.js")):
    for path in base.rglob(pattern):
        source = path.read_text()
        references = re.findall(r"""data-mark-help=["']([^"']+)["']""", source)
        for call in re.findall(r"(?:TbankHelp|dialog\.help\(\))\.button\(([^)]*)\)", source):
            references.extend(re.findall(r"""["'](mark_\w+)["']""", call))
        for key in references:
            if key not in topics:
                raise SystemExit(f"{path.name}: unknown help topic {key}")
        used.update(references)

if topics.keys() - used:
    raise SystemExit(f"Unreferenced help topics: {sorted(topics.keys() - used)}")
print(f"Verified {len(used)} marking help topics")
