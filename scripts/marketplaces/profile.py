"""Workstation paths, product identities and archive mappings for the T-Bank release."""

import hashlib
import json
import os
from pathlib import Path
import re

MODULE = Path(__file__).resolve().parents[2]
LOADER = Path(os.environ.get("OCPUBLISH_ROOT", MODULE.parents[1] / "liveopencart_module_loader"))
BIN = next(
    (
        p
        for p in (LOADER / ".local/release-python313/bin", LOADER / ".venv/bin")
        if (p / "ocpublish").is_file()
    ),
    None,
)
HELPER = MODULE.parent / "social_login_module/tools/liveopencart_preservation.py"
GROUPS = (
    "OpenCart 4.x",
    "OpenCart / ocStore 2.1",
    "OpenCart / ocStore 2.3 и OpenCart 3.x",
)
LIVE_NAME = "Т-Банк Эквайринг для OpenCart — карты, СБП, T-Pay и чеки 54-ФЗ"
PROD_NAME = "Эквайринг Т-Банка для OpenCart и ocStore — СБП, карты, T-Pay"
EDIT_PRODELO = "https://prodelo.biz/index.php?route=developer/extension/edit&extension_id=3023"


def require(condition, message):
    if not condition:
        raise RuntimeError(message)


def read(path):
    return json.loads(path.read_bytes())


def save(path, data):
    tmp = path.with_suffix(".writing")
    with tmp.open("w") as stream:
        json.dump(data, stream, ensure_ascii=False, indent=2)
        stream.flush()
        os.fsync(stream.fileno())
    tmp.replace(path)


def archive_names(version):
    return (
        "tbank.ocmod.zip",
        f"tbank_opencart21_v{version}.ocmod.zip",
        f"tbank_opencart23-3x_v{version}.ocmod.zip",
    )


def label(version, group):
    return f"Т-Банк {version} — {group}"


def version_of(name):
    match = re.fullmatch(r"Т-Банк (\d+\.\d+\.\d+) — .+", name)
    require(match, "Unknown marketplace file label")
    return match[1]


def number(version):
    return tuple(map(int, version.split(".")))


def sha(path):
    return hashlib.sha256(path.read_bytes()).hexdigest()
