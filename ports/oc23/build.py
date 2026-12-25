"""Generate one extension for OpenCart 2.3 and 3.x from the canonical OpenCart 3 sources."""
from pathlib import Path
import re
import shutil
import subprocess

HERE = Path(__file__).resolve().parent


def change(source, old, new, count=1):
    if source.count(old) != count:
        raise ValueError(f"OpenCart 2.3 adaptation expected {count} occurrence(s) of {old!r}")
    return source.replace(old, new)


def strings(source, affiliate=False):
    args = ["php", str(HERE / "strings.php")]
    if affiliate:
        args.append("affiliate")
    return subprocess.run(args, input=source, text=True, capture_output=True, check=True).stdout


def affiliate_recovery(source, end):
    start = source.index("        if ($affiliateId > 0 && $commission > 0) {")
    stop = source.index(end, start)
    body = source[start:stop]
    body = strings("<?php\n" + body, affiliate=True)[6:]
    if "$custModel" in body:
        body = change(body, "$this->load->model('account/customer');",
                      "$this->load->model(TBANK_OC2 ? 'affiliate/affiliate' : 'account/customer');")
        body = change(body, "$this->registry->get('model_account_customer')",
                      "$this->registry->get(TBANK_OC2 ? 'model_affiliate_affiliate' : 'model_account_customer')")
        # The OC2 affiliate model omits the description argument and sends mail after writing.
        call = re.compile(
            r"(?m)^([ \t]*)\$custModel->addTransaction\(\s*\$affiliateId,\s*"
            r"'Order ID: #' \. \$orderId,\s*\$commission,\s*\$orderId\s*\);"
        )

        def adapt_call(match):
            indent = match.group(1)
            return "\n".join(indent + line for line in (
                "if (TBANK_OC2) {",
                "    $custModel->addTransaction($affiliateId, $commission, $orderId);",
                "} else {",
                "    $custModel->addTransaction($affiliateId, 'Order ID: #' . $orderId, $commission, $orderId);",
                "}",
            ))

        body, replacements = call.subn(adapt_call, body)
        if replacements != 1:
            raise ValueError("The native affiliate call changed; review its OpenCart 2.3 arguments")
    return source[:start] + body + source[stop:]


def apply(stage: Path):
    upload = Path(stage) / "upload"
    library = upload / "system/library/tbank"
    shutil.copyfile(HERE / "platform.php", library / "platform.php")
    for area in ("admin", "catalog"):
        for layer in ("controller", "model"):
            file = upload / area / layer / "extension/payment/tbank.php"
            source = strings(file.read_text())
            source = change(source, "<?php\n", "<?php\nrequire_once DIR_SYSTEM . 'library/tbank/platform.php';\n", 1)
            if layer == "controller":
                source = change(source, "$mail = new \\Mail($engine);",
                                "$mail = TBANK_OC2 ? new \\Mail() : new \\Mail($engine);\n"
                                "            if (TBANK_OC2) {\n                $mail->protocol = $engine;\n            }")
            if area == "admin" and layer == "model":
                for view in ("account/account", "account/order_info"):
                    name = f"catalog/view/{view}/after"
                    source = change(source, f"'{name}'", f"(TBANK_OC2 ? 'catalog/view/*/template/{view}/after' : '{name}')")
            if area == "catalog" and layer == "controller":
                source = affiliate_recovery(source, "\n    }\n")
            file.write_text(source)
    api = library / "TbankApi.php"
    sync = library / "Platform/TbankOrderSync.php"
    sync.write_text(affiliate_recovery(strings(sync.read_text()), "\n        return "))
    settlement = library / "Provider/TbankSettlement.php"
    settlement.write_text(strings(settlement.read_text()))
    source = strings(api.read_text())
    source = source.replace("DIR_STORAGE", "TBANK_STORAGE_ROOT")
    source = change(source, "<?php\n", "<?php\nrequire_once __DIR__ . '/platform.php';\n")
    api.write_text(source)
    cron = library / "cron_sync.php"
    cron.write_text(strings(cron.read_text()))
    # .tpl is the native OpenCart 2 template, and shares the same controller data as .twig.
    for tpl in upload.rglob("tbank*.tpl"):
        source = re.sub(r"(?<![A-Za-z0-9_])payment_tbank(?!_db_version\b|_meta\b)", "tbank", tpl.read_text())
        source = source.replace("user_token", "token").replace("события OpenCart 3", "события OpenCart")
        tpl.write_text(source)
