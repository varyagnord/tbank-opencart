"""Append one release to card 3023, then independently read the archive bytes."""

import asyncio
from contextlib import contextmanager
import json
import os
from pathlib import Path
import re
import shutil
import time

from ocpublisher.adapters.prodelo.adapter import (
    _CONTROL_READER,
    ControlSnapshot,
    ProdeloAdapter,
)
from ocpublisher.adapters.prodelo.contract import assert_edit_action
from ocpublisher.adapters.prodelo.release import ProdeloReleaseDriver
from ocpublisher.adapters.prodelo.version_upload import ProdeloVersionDraft
from ocpublisher.application.locks import LocalPublicationLocks

from .profile import (
    BIN,
    GROUPS,
    LOADER,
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
from .yandex import Yandex, wait

ROWS = """[...document.querySelectorAll('#block-files tbody tr')].map(tr=>[
  tr.querySelector('input[type=text]').value, tr.querySelector('textarea').value,
  !!tr.querySelector('input[name$="[code]"]').value])"""
HASHES = """
const files = {};
for (const row of document.querySelectorAll('#block-files tbody tr')) {
  const links = row.querySelectorAll('a[href*="route=developer/extension/download"]');
  const name = row.querySelector('input[type=text]').value;
  if (links.length!==1 || links[0].origin!==location.origin || name in files) throw Error();
  const response = await fetch(links[0].href,{credentials:'same-origin',cache:'no-store'});
  const url = new URL(response.url);
  if(!response.ok || url.protocol!=='https:' || !['prodelo.biz','files.opencarter.ru'].includes(url.host)) throw Error();
  const bytes = new Uint8Array(await response.arrayBuffer());
  if(bytes[0]!==80 || bytes[1]!==75) throw Error();
  const digest = new Uint8Array(await crypto.subtle.digest('SHA-256',bytes));
  files[name] = Array.from(digest,x=>x.toString(16).padStart(2,'0')).join('');
}
return files;
"""
# Match the seller's native editor policy, including the existing RuTube iframe.
PRESERVE_EDITOR = """
const element=document.querySelector('textarea[name="description[1][description]"]');
const original=element.value;
const editor=Object.values(CKEDITOR.instances).find(e=>e.element.$===element);
window.tbEditorReady=false;
if(editor && editor.status==='ready'){
  editor.filter.allow('div[style]; iframe[src,title,loading,allow,allowfullscreen,referrerpolicy,style,width,height]; img[src,alt,title,width,height,style]');
  editor.setData(original,()=>{editor.updateElement();
    window.tbEditorReady=editor.getData()===original && element.value===original;});
}
"""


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

    def snapshot(self, key, *, probe=False):
        receipt = self.p.backup("prodelo", "3023", "prod-native-" + key, auth_fallback=probe)
        if receipt is None:
            return None
        path = Path(receipt["backup_path"])
        raw = read(path)
        return (
            dict(
                action=raw["form_action"],
                method=raw["form_method"],
                controls=raw["controls"],
            ),
            ProdeloReleaseDriver.backup_hashes(path),
        )

    def publish(self, draft, before, mark):
        path = self.p.run / "prod-draft.json"
        args = ["prodelo", "3023", "--input", path, "--artifacts-root", self.p.root]
        self.p.command("prod-native-plan", [BIN / "ocpublish", "plan-version", *args])
        if self.p.apply:
            mark()
            self.p.command(
                "prod-native-publish",
                [BIN / "ocpublish", "upload-version", *args, "--apply"],
            )


class Desktop:
    def __init__(self, p):
        self.p = p

    @contextmanager
    def window(self):
        browser = Yandex()
        try:
            browser.start()
            yield browser
        finally:
            browser.close()

    def snapshot(self, key, expected=None):
        deadline = time.monotonic() + 60
        while True:
            with self.window() as browser:
                form = browser.read("(" + _CONTROL_READER + ")()")
                inventory = rows(form)
                if expected is None or inventory == expected:
                    hashes = browser.background_result(
                        HASHES, timeout=max(220, 25 * len(inventory))
                    )
                    return form, hashes
            require(time.monotonic() < deadline, "ProDelo Save not yet confirmed on a fresh page")
            time.sleep(2)

    def publish(self, draft, before, mark):
        with self.window() as browser:

            def capture():
                return browser.read("(" + _CONTROL_READER + ")()")

            current = capture()
            preserved(before, current)
            old = rows(before)
            require(
                rows(current) == old
                and browser.read(
                    "document.querySelectorAll('#button-file').length===1 && "
                    "document.querySelectorAll('#btn-action').length===1 && !document.querySelector('#btn-action').disabled"
                ),
                "ProDelo author form changed",
            )
            if not self.p.apply:
                return
            browser.execute("""document.querySelector('a[href="#tab-upload"]').click()""")
            expected = old.copy()
            for item in draft.downloads:
                index = len(expected)
                previous_pickers = browser.picker_ids()
                browser.execute(
                    f"if(document.querySelectorAll('#block-files tbody tr').length==={index})"
                    "document.querySelector('#button-file').click()"
                )
                browser.choose(self.p.root / item.path, previous_pickers)
                wait(lambda: len(browser.read(ROWS)) == index + 1, 100)
                pair = (item.display_name, item.compatibility)
                browser.execute(
                    "const row=document.querySelectorAll('#block-files tbody tr')["
                    + str(index)
                    + "];const fields=[row.querySelector('input[type=text]'),row.querySelector('textarea')];"
                    "const values="
                    + json.dumps(pair, ensure_ascii=False)
                    + ";fields.forEach((f,i)=>{f.value=values[i];f.dispatchEvent(new Event('change',{bubbles:true}))});"
                )
                expected.append(pair)
                require(
                    browser.read(ROWS) == [[n, c, True] for n, c in expected],
                    "Unexpected staged rows",
                )
            browser.execute("""document.querySelector('a[href="#tab-general"]').click()""")
            browser.execute(PRESERVE_EDITOR)
            wait(lambda: browser.read("window.tbEditorReady"), 20)
            staged = capture()
            preserved(before, staged)
            require(rows(staged) == expected, "ProDelo staged inventory mismatch")
            require(
                browser.read(
                    "document.querySelectorAll('#btn-action').length===1 && "
                    "!document.querySelector('#btn-action').disabled && "
                    "!!document.querySelector('#btn-action').getClientRects().length"
                ),
                "ProDelo Save unavailable",
            )
            save(self.p.run / "prod-staged.json", staged)
            mark()
            browser.execute("document.querySelector('#btn-action').click()")
            # Keep the submitting page alive until another window verifies the server copy.
            browser.set_visible(False)
            return self.snapshot("after", expected)


def publish(p):
    # The desktop and headless workflows share the publisher's account/card lock on writes.
    native = Native(p)
    fresh = native.snapshot("read", probe=True)
    desktop = fresh is None
    transport = Desktop(p) if desktop else native
    if desktop:
        print(
            "ProDelo — использую отдельное окно авторизованного Яндекс Браузера",
            flush=True,
        )
    lock = LocalPublicationLocks(lock_root=LOADER / ".local/ocpublisher/locks")

    async def workflow():
        if desktop:
            async with lock.acquire(marketplace="prodelo", account="main", extension_id="3023"):
                return process(p, transport, transport.snapshot("initial"))
        return process(p, transport, fresh)

    return asyncio.run(workflow())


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
            source = p.root.parent / v / archive_names(v)[GROUPS.index(g)]
            require(
                sha(source) == hashes[n],
                "Existing ProDelo download differs from local archive",
            )
            dest = p.run / "prod-backup" / v
            dest.mkdir(mode=0o700, parents=True, exist_ok=True)
            shutil.copyfile(source, dest / source.name)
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

        verified = transport.publish(draft, saved["form"], mark)
        if not p.apply:
            return "готов к публикации"
        form, hashes = verified if verified is not None else transport.snapshot("after")
    preserved(saved["form"], form)
    require(
        rows(form) == target and hashes == expected,
        "ProDelo saved file set or download hash mismatch",
    )
    save(p.run / "prod-verified.json", dict(form=form, hashes=hashes))
    return f"проверено {len(hashes)} скачиваемых архивов по SHA-256, из них {len(draft.downloads)} новых"
