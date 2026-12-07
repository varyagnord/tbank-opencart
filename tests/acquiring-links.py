"""Reject bank onboarding links that omit or change the project's referral URL."""

from html import unescape
from pathlib import Path
import re
from subprocess import check_output
from urllib.parse import urlsplit


ROOT = Path(__file__).resolve().parents[1]
REFERRAL_URL = (
    "https://www.tbank-online.com/kassa/?utm_source=partners_sme&utm_medium=prt.utl"
    "&utm_campaign=business.int_acquiring.7-3KQ6ZJ4IA&partnerId=7-3KQ6ZJ4IA"
    "&agentId=5-8WRE96RR&agentSsoId=8ad9bff6-4286-4809-bd9e-529eb1c48401"
)
TEXT_SUFFIXES = {".bbcode", ".css", ".htm", ".html", ".js", ".json", ".md", ".php", ".py",
                 ".rst", ".sh", ".svg", ".tpl", ".twig", ".txt", ".xml", ".yaml", ".yml"}
BANK_DOMAINS = {"tbank.ru", "tbank-online.com", "tbank-online.ru", "tinkoff.ru", "tinkoff-online.ru"}
URL = re.compile(r'''(?<![\w./@])(?:https?://|//|www\.)[a-z0-9.-]+(?::\d+)?(?:[/#?][^\s<>"'\x60\[\](){}]*)?''', re.I)
PRODUCT_PATH = re.compile(r"^/(?:business/)?(?:kassa|internet-acquiring|acquiring)(?:/|$)"
                          r"|^/business/(?:online-payments|onlain-platezhi)(?:/|$)")


def onboarding_link(url):
    address = url if url.lower().startswith(("http://", "https://")) else (
        "https:" + url if url.startswith("//") else "https://" + url
    )
    parsed = urlsplit(address)
    host = parsed.hostname or ""
    if host.startswith("kassa.") and host.removeprefix("kassa.") in BANK_DOMAINS:
        return True
    if host.removeprefix("www.") not in BANK_DOMAINS:
        return False
    return bool(PRODUCT_PATH.match(parsed.path.casefold()))


def main():
    paths = check_output(["git", "ls-files", "--cached", "--others", "--exclude-standard", "-z"], cwd=ROOT)
    wrong = []
    checked = 0
    for name in sorted(set(paths.decode().split("\0"))):
        path = ROOT / name
        if not path.is_file() or path.suffix not in TEXT_SUFFIXES or path == Path(__file__).resolve():
            continue
        for line_no, line in enumerate(path.read_text(encoding="utf-8").splitlines(), 1):
            line = unescape(line.replace(r"\&", "&").replace(r"\/", "/"))
            for match in URL.finditer(line):
                link = match.group().rstrip(".,;")
                if onboarding_link(link):
                    checked += 1
                    if link != REFERRAL_URL:
                        wrong.append(f"{name}:{line_no}: {link}")
    if wrong:
        raise SystemExit("Use the configured T-Bank referral link:\n" + "\n".join(wrong))
    if not checked:
        raise SystemExit("No T-Bank acquiring links found")
    print(f"Verified {checked} T-Bank acquiring links")


if __name__ == "__main__":
    main()
