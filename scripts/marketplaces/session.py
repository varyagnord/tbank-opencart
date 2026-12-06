"""Encrypted headless session and explicit, isolated ProDelo sign-in."""

import asyncio
import os
from urllib.parse import parse_qs, urlsplit

from cryptography.fernet import Fernet
import keyring
from keyring.errors import KeyringError
from playwright.async_api import TimeoutError as BrowserTimeout
from playwright.async_api import async_playwright

from ocpublisher.adapters.prodelo.contract import assert_edit_action, assert_prodelo_origin
from ocpublisher.adapters.prodelo.credentials import load_credentials
from ocpublisher.browser import EncryptedSessionStateStore
from ocpublisher.domain.errors import AuthenticationError, PublisherError

from .profile import EDIT_PRODELO, PROD_NAME, require

KEY_SERVICE = "ocpublisher/tbank"
KEY_ID = "session-encryption"


def enable_encrypted_sessions():
    if "OCPUBLISH_SESSION_KEY" in os.environ or "OCPUBLISH_SESSION_KEY_FILE" in os.environ:
        return
    try:
        key = keyring.get_password(KEY_SERVICE, KEY_ID)
        if key is None:
            key = Fernet.generate_key().decode("ascii")
            keyring.set_password(KEY_SERVICE, KEY_ID, key)
    except KeyringError as exc:
        raise RuntimeError("Не удалось открыть хранилище ключей OpenCart Publisher.") from exc
    os.environ["OCPUBLISH_SESSION_KEY"] = key


async def verified_state(page, context):
    await page.goto(EDIT_PRODELO, wait_until="domcontentloaded")
    assert_prodelo_origin(page.url)
    form = page.locator("#form-developer")
    action = await form.evaluate("(form) => form.action", timeout=15000)
    assert_edit_action(action, "3023")
    require(
        await form.locator('input[name="description[1][name]"]').input_value() == PROD_NAME,
        "Авторизованная сессия открыла другую карточку ProDelo.",
    )
    cookies = [
        cookie for cookie in await context.cookies("https://prodelo.biz")
        if cookie["domain"].lstrip(".") == "prodelo.biz"
    ]
    return {"cookies": cookies, "origins": []}


async def authorize_prodelo():
    store = EncryptedSessionStateStore.from_environment(marketplace="prodelo", account="main")
    require(store is not None, "Проверьте ключ шифрования сессии ProDelo.")
    async with async_playwright() as runtime:
        browser = await runtime.chromium.launch(headless=False)
        try:
            context = await browser.new_context(locale="ru-RU", timezone_id="Europe/Moscow")
            page = await context.new_page()
            await page.goto(EDIT_PRODELO, wait_until="domcontentloaded")
            assert_prodelo_origin(page.url)
            email = page.locator('form input[name="email"]')
            password = page.locator('form input[name="password"]')
            if await email.count() == await password.count() == 1:
                try:
                    credentials = load_credentials("main")
                except AuthenticationError:
                    pass  # The author can enter credentials in this isolated browser.
                else:
                    await email.fill(credentials.email)
                    await password.fill(credentials.password)
            print("ProDelo — войдите в открывшемся окне OpenCart Publisher.", flush=True)
            async with asyncio.timeout(300):
                while True:
                    if page.is_closed():
                        raise RuntimeError("Окно авторизации ProDelo закрыто.")
                    assert_prodelo_origin(page.url)
                    route = parse_qs(urlsplit(page.url).query).get("route")
                    author_links = page.locator('a[href*="route=developer/extension"]')
                    if route != ["account/login"] and await author_links.count():
                        break
                    await asyncio.sleep(0.5)
            store.save(await verified_state(page, context))
        except (TimeoutError, BrowserTimeout) as exc:
            raise RuntimeError("Авторизация ProDelo не завершилась за отведённое время.") from exc
        except PublisherError as exc:
            raise RuntimeError(f"ProDelo {exc.code}: {exc}") from exc
        finally:
            await browser.close()
    print("ProDelo — сессия автора сохранена для headless-публикации.", flush=True)
