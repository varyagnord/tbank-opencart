"""Reuse a ProDelo session the author explicitly opened in Yandex Browser Beta."""

import json
from pathlib import Path
import sqlite3
from tempfile import TemporaryDirectory

from platformdirs import user_config_path
from playwright.async_api import TimeoutError as BrowserTimeout
from playwright.async_api import async_playwright

from ocpublisher.browser import EncryptedSessionStateStore
from ocpublisher.domain.errors import PublisherError

from .profile import require
from .session import verified_state


def copy_prodelo_cookies(source, target):
    """Build a throwaway Chromium cookie store containing only ProDelo."""
    with sqlite3.connect(source.as_uri() + "?mode=ro", uri=True) as original:
        original.execute("BEGIN")
        with sqlite3.connect(target) as copy:
            schema = original.execute(
                "SELECT sql FROM sqlite_master WHERE tbl_name IN ('meta', 'cookies') "
                "AND sql IS NOT NULL AND type IN ('table', 'index') ORDER BY type DESC"
            )
            for (sql,) in schema:
                copy.execute(sql)
            for table, query in (
                ("meta", "SELECT * FROM meta"),
                ("cookies", "SELECT * FROM cookies WHERE host_key IN ('prodelo.biz', '.prodelo.biz')"),
            ):
                rows = original.execute(query)
                placeholders = ",".join("?" for _ in rows.description)
                copy.executemany(f"INSERT INTO {table} VALUES ({placeholders})", rows)
            # Chromium discards session-only rows when starting a clean profile.
            # Keep the PHP session in the temporary DB until Playwright reads it.
            copy.execute(
                "UPDATE cookies SET is_persistent=1, has_expires=1, "
                "expires_utc=strftime('%s','now','+15 minutes')*1000000+11644473600000000 "
                "WHERE host_key IN ('prodelo.biz', '.prodelo.biz') "
                "AND name='PHPSESSID' AND NOT is_persistent"
            )


async def import_yandex_session():
    source = user_config_path("yandex-browser-beta", appauthor=False)
    browser_path = Path("/opt/yandex/browser-beta/yandex-browser-beta")
    require(browser_path.is_file(), "Требуется Яндекс Браузер Бета.")
    require((source / "Default/Cookies").is_file(), "Сессия автора ProDelo в Яндекс Браузере Бета отсутствует.")
    store = EncryptedSessionStateStore.from_environment(marketplace="prodelo", account="main")
    require(store is not None, "Проверьте ключ шифрования сессии ProDelo.")
    try:
        with TemporaryDirectory(prefix="tbank-prodelo-session-") as directory:
            isolated = Path(directory)
            cookie_path = isolated / "Default/Cookies"
            cookie_path.parent.mkdir(mode=0o700)
            local_state = json.loads((source / "Local State").read_bytes())
            (isolated / "Local State").write_text(json.dumps({"os_crypt": local_state.get("os_crypt", {})}))
            copy_prodelo_cookies(source / "Default/Cookies", cookie_path)
            async with async_playwright() as runtime:
                context = await runtime.chromium.launch_persistent_context(
                    isolated,
                    executable_path=browser_path,
                    headless=True,
                    args=["--profile-directory=Default"],
                    ignore_default_args=["--password-store=basic", "--use-mock-keychain"],
                    locale="ru-RU",
                )
                try:
                    state = await verified_state(context.pages[0], context)
                    for cookie in state["cookies"]:
                        if cookie["name"] == "PHPSESSID":
                            cookie["expires"] = -1
                    store.save(state)
                finally:
                    await context.close()
    except (BrowserTimeout, PublisherError) as exc:
        raise RuntimeError("Сессия Яндекс Браузера Бета не открыла карточку ProDelo 3023.") from exc
    except (sqlite3.Error, ValueError) as exc:
        raise RuntimeError("Не удалось прочитать профиль Яндекс Браузера Бета.") from exc
    print("ProDelo — сессия Яндекс Браузера проверена и сохранена зашифрованной.", flush=True)
