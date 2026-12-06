#!/usr/bin/env python3
"""Publish existing, GitHub-verified T-Bank archives to both author cabinets."""

import argparse
import asyncio
import fcntl
import json
import os
from pathlib import Path
import re
import subprocess
import sys

from marketplaces.profile import (
    BIN,
    GROUPS,
    HELPER,
    LIVE_NAME,
    LOADER,
    MODULE,
    PROD_NAME,
    archive_names,
    label,
    number,
    read,
    require,
    save,
    sha,
    version_of,
)


class Publisher:
    def __init__(self, args):
        self.version = args.version
        self.apply = args.apply
        self.root = (args.artifacts or MODULE.parent / "payments/T-Bank" / args.version).resolve()
        state = Path(os.environ.get("XDG_STATE_HOME", Path.home() / ".local/state"))
        self.run = state / "ocpublisher/tbank" / args.version
        self.run.mkdir(parents=True, mode=0o700, exist_ok=True)
        self.names = archive_names(args.version)

    def verify_artifacts(self):
        names = (*self.names, "SHA256SUMS")
        gh = subprocess.check_output(
            [
                "gh",
                "release",
                "view",
                "v" + self.version,
                "--repo",
                "varyagnord/tbank-opencart",
                "--json",
                "assets,isDraft,isPrerelease",
            ]
        )
        release = json.loads(gh)
        require(
            not release["isDraft"] and not release["isPrerelease"],
            "Expected published release",
        )
        digests = {a["name"]: a["digest"] for a in release["assets"]}
        self.hashes = {n: sha(self.root / n) for n in names}
        require(
            all(digests.get(n) == "sha256:" + self.hashes[n] for n in names),
            "GitHub digest mismatch",
        )
        checks = [line.split() for line in (self.root / "SHA256SUMS").read_text().splitlines()]
        require(
            sorted(checks) == sorted([self.hashes[n], n] for n in self.names),
            "SHA256SUMS mismatch",
        )

    def command(self, name, args):
        result = subprocess.run(args, cwd=LOADER, capture_output=True)
        if result.returncode:
            (self.run / (name + ".log")).write_bytes(result.stderr + result.stdout)
            try:
                code = json.loads(result.stderr or result.stdout).get("code", "")
            except ValueError:
                code = ""
            if code == "AUTH_REQUIRED" and name.startswith("prod-"):
                raise RuntimeError(
                    "ProDelo: требуется сессия автора. "
                    "Для действующей сессии Яндекс Браузера Бета используйте --import-prodelo-yandex, "
                    "для нового входа — --authorize-prodelo, "
                    "и повторите прежнюю команду релиза."
                )
            raise RuntimeError(f"{name} failed ({code or result.returncode}); see private run log")
        data = json.loads(result.stdout)
        require(data.get("ok") is True, f"{name} returned no success receipt")
        save(self.run / (name + ".json"), data)
        return data

    def backup(self, market, card, key):
        return self.command(
            key,
            [
                BIN / "ocpublish",
                "backup",
                market,
                card,
                "--account",
                "main",
                "--backup-root",
                self.run / key,
            ],
        )

    def live(self):
        from ocpublisher.adapters.liveopencart.files import parse_remote_file_cards
        from ocpublisher.domain.snapshot import ExtensionSnapshot

        before = self.run / "live-before.json"
        if not before.exists():
            self.backup("liveopencart", "3815", "live-before")
        record = read(before)
        snap = ExtensionSnapshot.model_validate(read(Path(record["backup_path"])))
        require(
            record["name"] == snap.name == LIVE_NAME and snap.extension_id == "3815",
            "Wrong Live card",
        )
        cards = sorted(parse_remote_file_cards(snap), key=lambda card: card.order)
        previous = version_of(cards[0].label)
        require(
            number(previous) < number(self.version)
            and [(c.label, c.mask, c.order) for c in cards]
            == [
                (label(previous, g), n, i)
                for i, (g, n) in enumerate(zip(GROUPS, archive_names(previous)), 1)
            ],
            "Unexpected Live baseline, check listing and saved run",
        )
        texts = self.run / "live-text"
        if not texts.exists():
            self.command(
                "live-export",
                [
                    BIN / "python",
                    HELPER,
                    "export",
                    "--snapshot",
                    before,
                    "--output-dir",
                    texts,
                ],
            )
        manifest = self.run / "live-manifest.json"
        data = dict(
            schema_version=1,
            marketplace="liveopencart",
            account="main",
            extension_id="3815",
            expected=dict(name_equals=LIVE_NAME, remote_fingerprint=snap.state_fingerprint),
            release=dict(version=self.version),
            files=dict(
                mode="replace",
                items=[
                    dict(
                        path=n,
                        label=label(self.version, g),
                        order=i,
                        sha256=self.hashes[n],
                    )
                    for i, (g, n) in enumerate(zip(GROUPS, self.names), 1)
                ],
            ),
            execution=dict(idempotency_key=f"tbank-{self.version}-live-3815", dry_run=False),
        )
        if manifest.exists():
            require(read(manifest) == data, "Saved Live payload changed")
        else:
            save(manifest, data)
        args = ["--input", manifest, "--artifacts-root", self.root]
        receipt = self.run / "live-publish.json"
        # After an interrupted Save replay the same payload through the publisher journal.
        attempted = self.run / "live-attempted"
        if not receipt.exists():
            if not attempted.exists():
                plan = self.command("live-plan", [BIN / "ocpublish", "plan", *args])
                require(
                    plan["readiness"]["ready"]
                    and plan["files_mode"] == "replace"
                    and not plan["fields"]
                    and plan["will_commit"],
                    "Unexpected Live plan",
                )
            if not self.apply:
                return (
                    "готов к публикации" if not attempted.exists() else "требуется сверка операции"
                )
            attempted.touch(mode=0o600)
            self.command(
                "live-publish",
                [
                    BIN / "ocpublish",
                    "publish",
                    *args,
                    "--journal",
                    ".local/ocpublisher/journal.sqlite3",
                    "--lock-root",
                    ".local/ocpublisher/locks",
                    "--audit-log",
                    ".local/ocpublisher/audit.jsonl",
                ],
            )
        self.backup("liveopencart", "3815", "live-after")
        v = self.command(
            "live-verified",
            [
                BIN / "python",
                HELPER,
                "verify",
                "--before",
                before,
                "--after",
                self.run / "live-after.json",
                "--manifest",
                manifest,
                "--receipt",
                receipt,
                "--artifacts-root",
                self.root,
                "--text-backup",
                texts,
            ],
        )
        return f"проверено {v['file_count']} архива, операция {v['operation_id']}"

    def buyer(self, host, query, title):
        from ocpublisher.adapters.release_support import buyer_check

        url = asyncio.run(buyer_check("https://" + host + "/index.php?" + query, title, host))
        save(self.run / (host + "-public.json"), {"ok": True, "url": url})

    def prodelo(self):
        from marketplaces.prodelo import publish

        return publish(self)


def main():
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument("version", nargs="?")
    parser.add_argument(
        "--apply", action="store_true", help="Upload and save; default is read-only"
    )
    parser.add_argument("--artifacts", type=Path)
    parser.add_argument("--only", choices=["liveopencart", "prodelo"])
    auth = parser.add_mutually_exclusive_group()
    auth.add_argument(
        "--authorize-prodelo", action="store_true", help="Sign in once in an isolated browser"
    )
    auth.add_argument(
        "--import-prodelo-yandex", action="store_true", help="Reuse an authorized Yandex Browser Beta session"
    )
    args = parser.parse_args()
    if args.authorize_prodelo or args.import_prodelo_yandex:
        require(not (args.version or args.apply or args.artifacts or args.only), "Run authorization separately")
    else:
        require(args.version and re.fullmatch(r"\d+\.\d+\.\d+", args.version), "Version must be X.Y.Z")
    require(BIN is not None, "Install ocpublish or set OCPUBLISH_ROOT")
    if Path(sys.prefix) != BIN.parent:
        os.execv(BIN / "python", [str(BIN / "python"), *sys.argv])
    os.umask(0o077)
    if args.authorize_prodelo or args.import_prodelo_yandex or args.only != "liveopencart":
        from marketplaces.session import authorize_prodelo, enable_encrypted_sessions

        enable_encrypted_sessions()
        if args.authorize_prodelo:
            asyncio.run(authorize_prodelo())
            return
        if args.import_prodelo_yandex:
            from marketplaces.yandex_session import import_yandex_session

            asyncio.run(import_yandex_session())
            return
    publisher = Publisher(args)
    with (publisher.run / "lock").open("a") as lock:
        fcntl.flock(lock, fcntl.LOCK_EX | fcntl.LOCK_NB)
        publisher.verify_artifacts()
        if args.only != "prodelo":
            result = publisher.live()
            publisher.buyer("liveopencart.ru", "route=product/product&product_id=3815", LIVE_NAME)
            print("LiveOpenCart 3815 —", result, flush=True)
        if args.only != "liveopencart":
            result = publisher.prodelo()
            publisher.buyer("prodelo.biz", "route=product/product&product_id=3023", PROD_NAME)
            print("ProDelo 3023 —", result, flush=True)


if __name__ == "__main__":
    try:
        main()
    except (RuntimeError, OSError, subprocess.SubprocessError) as error:
        sys.exit(str(error))
