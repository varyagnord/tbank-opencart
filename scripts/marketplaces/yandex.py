"""Operate a dedicated window of the signed-in Yandex Browser on KDE Wayland."""

import json
import os
from pathlib import Path
import subprocess as sp
import tempfile
import time
from uuid import uuid4

EDIT = "https://prodelo.biz/index.php?route=developer/extension/edit&extension_id=3023"
GUARD = (
    "location.origin==='https://prodelo.biz' && "
    "new URL(location.href).searchParams.get('extension_id')==='3023' && "
    "document.querySelectorAll('#form-developer').length===1"
)


def wait(fn, timeout=30):
    end = time.monotonic() + timeout
    while time.monotonic() < end:
        value = fn()
        if value:
            return value
        time.sleep(0.35)
    raise RuntimeError("Timed out waiting for the ProDelo author window")


def quiet(*args):
    return sp.check_output(args, text=True, stderr=sp.DEVNULL).strip()


class Yandex:
    def __init__(self):
        self.temp = tempfile.TemporaryDirectory(prefix="tbank-publish-")
        self.directory = Path(self.temp.name)
        self.nonce = "tb" + uuid4().hex
        self.window = None
        self.layout = None
        self.input = None
        self.socket = os.environ.get("YDOTOOL_SOCKET") or str(self.directory / "input.sock")

    def kwin(self, expression):
        marker = "tbkw" + uuid4().hex
        script = self.directory / "window.js"
        script.write_text(f"console.info('{marker}' + JSON.stringify((()=>{{{expression}}})()))")
        service = ("qdbus-qt6", "org.kde.KWin")
        idx = quiet(
            *service,
            "/Scripting",
            "org.kde.kwin.Scripting.loadScript",
            str(script),
            marker,
        )
        try:
            quiet(*service, "/Scripting/Script" + idx, "org.kde.kwin.Script.run")

            def result():
                line = quiet("journalctl", "--user", "-n1", "-g", marker, "-o", "cat")
                return line.split(marker, 1)[1] if marker in line else None

            return json.loads(wait(result, 5))
        finally:
            quiet(*service, "/Scripting", "org.kde.kwin.Scripting.unloadScript", marker)

    def layout_call(self, method, *args):
        return quiet(
            "qdbus-qt6",
            "org.kde.keyboard",
            "/Layouts",
            "org.kde.KeyboardLayouts." + method,
            *args,
        )

    def start(self):
        if not Path(self.socket).is_socket():
            self.input = sp.Popen(
                ["ydotoold", "--socket-path", self.socket],
                stdout=sp.DEVNULL,
                stderr=sp.DEVNULL,
            )
            wait(lambda: Path(self.socket).is_socket(), 5)
            time.sleep(1)
        self.layout = self.layout_call("getLayout")
        self.layout_call("setLayout", "0")
        marker = "TBankPublish-" + self.nonce
        sp.Popen(
            [
                "yandex-browser-beta",
                "--new-window",
                "data:text/html,<title>" + marker + "</title>",
            ],
            stdout=sp.DEVNULL,
            stderr=sp.DEVNULL,
            start_new_session=True,
        )
        self.window = wait(
            lambda: self.kwin(
                "let w=workspace.windowList().find(w=>w.resourceClass.includes('yandex-browser') && "
                f"w.caption.includes('{marker}'));return w ? String(w.internalId) : null;"
            ),
            20,
        )
        self.set_visible(True)
        self.address(EDIT)
        self.active()
        self.key("29:1", "42:1", "36:1", "36:0", "42:0", "29:0")  # DevTools console
        time.sleep(1)
        self.read("true")

    def owned(self):
        return (
            "let w=workspace.windowList().find(w=>String(w.internalId)==="
            + json.dumps(self.window)
            + ");"
        )

    def set_visible(self, visible):
        code = "w.minimized=false;workspace.activeWindow=w;" if visible else "w.minimized=true;"
        if not self.kwin(self.owned() + "if(!w)return false;" + code + "return true;"):
            raise RuntimeError("Dedicated publisher window disappeared")
        time.sleep(0.2)

    def active(self):
        if not self.kwin(self.owned() + "return !!w && workspace.activeWindow===w;"):
            raise RuntimeError("Publisher window lost focus")

    def picker_ids(self):
        return self.kwin(
            "return workspace.windowList().filter(w=>"
            "(/Выберите файл|Open File|Открыть файл/i.test(w.caption)) && "
            "(/portal.desktop.kde|yandex-browser/.test(w.resourceClass)))"
            ".map(w=>String(w.internalId));"
        )

    def mouse(self, *args):
        sp.run(
            ["ydotool", *args],
            env=dict(os.environ, YDOTOOL_SOCKET=self.socket),
            stdout=sp.DEVNULL,
            check=True,
        )

    def key(self, *keys):
        sp.run(
            ["ydotool", "key", *keys],
            env=dict(os.environ, YDOTOOL_SOCKET=self.socket),
            stdout=sp.DEVNULL,
            check=True,
        )
        time.sleep(0.12)

    def paste(self, text):
        sp.run(
            ["wl-copy", "--type", "text/plain"],
            input=text.encode(),
            stdout=sp.DEVNULL,
            stderr=sp.DEVNULL,
            check=True,
        )
        time.sleep(0.12)
        self.key("29:1", "47:1", "47:0", "29:0")

    def address(self, url):
        self.active()
        self.key("29:1", "38:1", "38:0", "29:0")
        self.paste(url)
        self.key("28:1", "28:0")
        time.sleep(1.3)

    def console(self, js):
        self.active()
        self.paste(js)
        self.key("28:1", "28:0")
        time.sleep(0.4)

    def execute(self, js):
        self.console("if(" + GUARD + "){" + js + "}")

    def read(self, expr):
        prefix = self.nonce + ":"
        self.console(
            "if(" + GUARD + ")copy(" + json.dumps(prefix) + "+JSON.stringify(" + expr + "))"
        )
        data = sp.check_output(["wl-paste", "--no-newline"])
        if not data.startswith(prefix.encode()):
            raise RuntimeError("Expected the signed-in ProDelo editor for card 3023")
        return json.loads(data[len(prefix) :])

    def choose(self, path, previous):
        def new_picker():
            added = set(self.picker_ids()) - set(previous)
            if len(added) == 1:
                found = added.pop()
                if self.kwin(
                    "return String(workspace.activeWindow?.internalId)===" + json.dumps(found) + ";"
                ):
                    return found
            return None

        picker = wait(new_picker, 12)

        def focused():
            return self.kwin(
                "return String(workspace.activeWindow?.internalId)===" + json.dumps(picker) + ";"
            )

        try:
            # KDE's portal has a filename field in the lower part of its chooser.
            # Resolve the current geometry instead of assuming a fixed screen origin or DPI.
            def point_to_filename():
                geometry = self.kwin(
                    "const w=workspace.activeWindow;if(String(w?.internalId)!=="
                    + json.dumps(picker)
                    + ")return null;const g=w.frameGeometry,p=workspace.cursorPos;"
                    "return [g.x+g.width*.65-p.x,g.y+g.height*.8-p.y];"
                )
                if geometry is None:
                    raise RuntimeError("The ProDelo file picker lost focus")
                dx, dy = geometry
                if max(abs(dx), abs(dy)) < 5:
                    return True
                self.mouse("mousemove", "-x", str(round(dx * 0.5)), "-y", str(round(dy * 0.5)))
                return False

            wait(point_to_filename, 20)
            self.mouse("click", "0xC0")
            self.key("29:1", "30:1", "30:0", "29:0")
            self.paste(str(path))
            self.key("28:1", "28:0")
            time.sleep(1.0)
            if focused():
                self.key("28:1", "28:0")
            wait(lambda: self.kwin(self.owned() + "return !!w && workspace.activeWindow===w;"), 6)
        finally:
            if focused():
                self.key("1:1", "1:0")

    def background_result(self, js, timeout):
        marker = self.nonce + "-done"
        self.execute(
            "window.tbArchiveResult=null; (async()=>{"
            + js
            + "})().then(data=>window.tbArchiveResult={data},()=>window.tbArchiveResult={error:true})"
            ".finally(()=>document.title=" + json.dumps(marker) + ")"
        )
        self.set_visible(False)
        try:
            wait(
                lambda: self.kwin(
                    self.owned() + "return !!w && w.caption.includes(" + json.dumps(marker) + ");"
                ),
                timeout,
            )
        finally:
            self.set_visible(True)
        result = self.read("window.tbArchiveResult")
        if not result or "data" not in result:
            raise RuntimeError("Could not verify the ProDelo archive download")
        return result["data"]

    def close(self):
        try:
            if self.window:
                self.kwin(self.owned() + "if(w)w.closeWindow();return true;")
                sp.run(["wl-copy", "--clear"], stdout=sp.DEVNULL, stderr=sp.DEVNULL)
        finally:
            if self.layout is not None:
                self.layout_call("setLayout", self.layout)
            if self.input:
                self.input.terminate()
                self.input.wait(timeout=5)
            self.temp.cleanup()
