"""Append one release to card 3023, then independently read the archive bytes."""

import asyncio
import os
from pathlib import Path
import re
import time
from uuid import uuid4

from ocpublisher.adapters.prodelo.adapter import (
    ControlSnapshot,
    ProdeloAdapter,
)
from ocpublisher.adapters.prodelo.contract import assert_edit_action
from ocpublisher.adapters.prodelo.release import ProdeloReleaseDriver
from ocpublisher.adapters.prodelo.version_upload import ProdeloVersionDraft
from ocpublisher.application.locks import LocalPublicationLocks
from ocpublisher.domain.errors import PublisherError

from .profile import (
    GROUPS,
    LOADER,
    PROD_NAME,
    label,
    number,
    read,
    require,
    save,
    version_of,
)


def controls(snap):
    require(snap["method"].lower() == "post", "ProDelo form method changed")
    assert_edit_action(snap["action"], "3023")
    result = tuple(ControlSnapshot.model_validate(c) for c in snap["controls"])
    require(
        [c.value for c in result if c.name == "description[1][name]"] == [PROD_NAME],
        "Wrong ProDelo card",
    )
    return result


def rows(snap):
    groups = {}
    for c in controls(snap):
        match = re.fullmatch(r"files\[(\d+)\]\[description\]\[1\]\[(name|compatibility)\]", c.name)
        if match:
            group = groups.setdefault(match[1], {})
            require(match[2] not in group, "Duplicate ProDelo row field")
            group[match[2]] = c.value
    pairs = [(r["name"], r["compatibility"]) for r in groups.values()]
    require(
        pairs and len({n for n, _ in pairs}) == len(pairs),
        "Empty or duplicate ProDelo rows",
    )
    return pairs


def preserved(before, after):
    ProdeloAdapter.verify_preserved_controls(controls(before), controls(after))

    # No extra non-file controls or values in dynamically created groups either.
    def protected(snap):
        return [
            c.model_dump(
                include={
                    "name",
                    "tag",
                    "type",
                    "value",
                    "checked",
                    "disabled",
                    "options",
                    "multiple",
                }
            )
            for c in controls(snap)
            if not c.name.startswith("files[")
        ]

    require(protected(before) == protected(after), "ProDelo metadata changed")


class Native:
    def __init__(self, p):
        self.p = p

    def snapshot(self, key):
        receipt = self.p.backup("prodelo", "3023", "prod-native-" + key)
        path = Path(receipt["backup_path"])
        raw = read(path)
        return (
            dict(
                action=raw["form_action"],
                method=raw["form_method"],
                fingerprint=raw["state_fingerprint"],
                controls=raw["controls"],
            ),
            ProdeloReleaseDriver.backup_hashes(path),
        )

    async def publish(self, draft, before, mark):
        locks = LocalPublicationLocks(lock_root=LOADER / ".local/ocpublisher/locks")
        async with locks.acquire(marketplace="prodelo", account="main", extension_id="3023"):
            async with ProdeloAdapter(account="main", headless=True) as adapter:
                await adapter.authenticate()
                fresh = await adapter.inspect("3023")
                require(fresh.state_fingerprint == before["fingerprint"], "ProDelo listing changed before upload")
                if not self.p.apply:
                    return
                marker = mark()
                try:
                    await adapter.upload_version("3023", draft=draft)
                except PublisherError:
                    if not adapter.version_save_attempted:
                        marker.unlink()
                    raise
        save(self.p.run / "prod-native-publish.json", {"operation_id": uuid4().hex, "version": self.p.version})


def publish(p):
    transport = Native(p)
    return process(p, transport, transport.snapshot("initial"))


def process(p, transport, fresh):
    form, hashes = fresh
    pairs = rows(form)
    require(set(hashes) == {n for n, _ in pairs}, "Archive inventory does not match form")
    baseline = p.run / "prod-baseline.json"
    if not baseline.exists():
        require(
            all(number(version_of(n)) < number(p.version) for n, _ in pairs),
            "Target version already present or superseded without a saved baseline",
        )
        for n, g in pairs:
            v = version_of(n)
            require(g in GROUPS and n == label(v, g), "Unrecognized previous archive")
        save(baseline, dict(form=form, hashes=hashes))
    saved = read(baseline)
    old = rows(saved["form"])
    previous = max((version_of(n) for n, _ in old), key=number)
    previous_names = [n for n, g in old if version_of(n) == previous]
    require(
        previous_names == [label(previous, g) for g in GROUPS],
        "Unexpected previous release mapping",
    )
    draft = ProdeloVersionDraft(
        expected_name=PROD_NAME,
        expected_previous_version=previous,
        version=p.version,
        expected_files=previous_names,
        downloads=[
            dict(path=n, display_name=label(p.version, g), compatibility=g)
            for n, g in zip(p.names, GROUPS)
        ],
    )
    ProdeloAdapter._validate_version_archives(draft.resolve_artifacts(p.root))
    save(p.run / "prod-draft.json", draft.model_dump(mode="json", exclude_none=True))
    target = old + [(d.display_name, d.compatibility) for d in draft.downloads]
    expected = {
        **saved["hashes"],
        **{d.display_name: p.hashes[str(d.path)] for d in draft.downloads},
    }
    preserved(saved["form"], form)
    if pairs != target:
        require(pairs == old and hashes == saved["hashes"], "Existing ProDelo files changed")
        marker = p.run / "prod-submitted"
        require(
            not marker.exists(),
            "Previous ProDelo Save has an unknown outcome; inspect private evidence",
        )

        def mark():
            with marker.open("x") as file:
                file.write(str(time.time()))
                file.flush()
                os.fsync(file.fileno())
            return marker

        try:
            asyncio.run(transport.publish(draft.resolve_artifacts(p.root), form, mark))
        except PublisherError as exc:
            raise RuntimeError(f"ProDelo {exc.code}: {exc}") from exc
        if not p.apply:
            return "готов к публикации"
        form, hashes = transport.snapshot("after")
    preserved(saved["form"], form)
    require(
        rows(form) == target and hashes == expected,
        "ProDelo saved file set or download hash mismatch",
    )
    save(p.run / "prod-verified.json", dict(form=form, hashes=hashes))
    receipt = p.run / "prod-native-publish.json"
    operation = f", операция {read(receipt)['operation_id']}" if receipt.exists() else ""
    return f"проверено {len(hashes)} архивов по SHA-256, из них {len(draft.downloads)} новых{operation}"
