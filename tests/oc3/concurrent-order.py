"""End-to-end race on a disposable OpenCart 3 install with the TLS bank fixture.

Use the default oc_ prefix, database qa3 and the isolated Docker network from tests/oc3/QA-316.md.
This creates synthetic orders and replaces the module settings in that disposable database.
"""

import json
import os
import secrets
import subprocess
import sys
import time
from concurrent.futures import ThreadPoolExecutor
from pathlib import Path
from urllib.parse import parse_qs, urlparse

import requests

sys.path.insert(0, str(Path(__file__).resolve().parents[1] / "oc21"))
from mock_gateway import signature

if not __debug__ or os.getenv("TBANK_DISPOSABLE") != "yes":
    raise SystemExit("Requires a disposable QA store and enabled assertions")
db, web, gateway = [os.environ["TBANK_QA_" + n] for n in ("DB", "WEB", "GATEWAY")]


def docker(*args):
    return subprocess.check_output(["docker", *args], text=True).strip()


def address(container):
    info = json.loads(
        docker("inspect", "--format", "{{json .NetworkSettings.Networks}}", container)
    )
    assert len(info) == 1
    net, props = next(iter(info.items()))
    assert docker("network", "inspect", "--format", "{{.Internal}}", net) == "true"
    return net, props["IPAddress"]


network, ip = address(web)
assert network == address(db)[0] == address(gateway)[0]
assert (
    docker("exec", web, "php", "-r", "require 'config.php';echo DB_DATABASE;") == "qa3"
)
assert (
    docker("exec", web, "php", "-r", "echo gethostbyname('rest-api-test.tinkoff.ru');")
    == address(gateway)[1]
)
os.environ["NO_PROXY"] = ip
url = "http://" + ip + "/index.php?route=extension/payment/tbank/"
admin = "http://" + ip + "/admin/index.php"


def sql(q):
    return subprocess.check_output(
        ["docker", "exec", db, "mysql", "-N", "qa3", "-e", "set sql_mode='';" + q],
        text=True,
    ).strip()


def setting(k, v):
    k = "payment_tbank_" + k
    sql(
        f"delete from oc_setting where code='payment_tbank' and `key`='{k}';insert into oc_setting (store_id,code,`key`,value,serialized) values(0,'payment_tbank','{k}','{v}',0)"
    )


def seed():
    for k, v in {
        "status": 1,
        "terminal_key": "fixture-terminal",
        "secret_key": "fixture-secret",
        "environment": "test",
        "ssl_mode": "custom_pem",
        "custom_pem_path": "/var/www/storage/qa.pem",
        "order_status_confirmed": 2,
        "order_status_refunded": 11,
        "order_status_authorized": 1,
        "success_text": "TEST SUCCESS",
        "logging_enabled": 1,
        "cron_token": "qatest316concurrent",
    }.items():
        setting(k, v)


def fixture(i):
    sql(f"""insert into oc_order (order_id,store_id,email,payment_code,payment_method,order_status_id,total,currency_code,currency_value,language_id,date_added,date_modified) values({i},0,'test@example.invalid','tbank','Tbank',1,10,'RUB',1,1,now(),now());
 insert into oc_tbank_transaction (order_id,tbank_order_id,payment_id,terminal_key,amount,status,sale_refund_receipt,date_added,date_modified) values({i},'{i}_qa','{i}','fixture-terminal',1000,'NEW','',now(),now()-interval 30 minute)""")


def state(i):
    return sql(
        f"select status,confirmed_amount,refunded_amount,order_sync_status,reconcile_required,order_status_id,(select count(*) from oc_order_history where order_id={i}) from oc_tbank_transaction join oc_order using(order_id) where order_id={i}"
    ).split()


def notify(i, status):
    data = {
        "PaymentId": str(i),
        "OrderId": str(i) + "_qa",
        "TerminalKey": "fixture-terminal",
        "Status": status,
        "Success": True,
        "Amount": 1000,
        "ErrorCode": "0",
    }
    data["Token"] = signature(data)
    r = requests.post(url + "webhook", json=data, timeout=20)
    return (r.status_code, r.text.strip()[:95])


def cli():
    r = subprocess.run(
        [
            "docker",
            "exec",
            web,
            "php",
            "system/library/tbank/cron_sync.php",
            "--config=/var/www/html/config.php",
        ],
        capture_output=True,
        check=False,
        text=True,
        timeout=25,
    )
    return r.returncode, (r.stdout + r.stderr)[-230:]


def login():
    s = requests.Session()
    r = s.post(
        admin + "?route=common/login",
        data={
            "username": os.environ["TBANK_QA_USER"],
            "password": os.environ["TBANK_QA_PASSWORD"],
        },
        allow_redirects=False,
    )
    return s, parse_qs(urlparse(r.headers["Location"]).query)["user_token"][0]


def refund(i, auth):
    s, token = auth
    r = s.post(
        admin + "?route=extension/payment/tbank/transactionAction&user_token=" + token,
        data={"action": "cancel", "mode": "full", "payment_id": str(i)},
        timeout=30,
    )
    try:
        j = r.json()
        return r.status_code, j.get("Success"), j.get("Status"), j.get("error", "")[:90]
    except ValueError:
        return r.status_code, r.text[:100]


def success(i):
    sid = secrets.token_hex(16)
    sql(
        f"""insert into oc_session values('{sid}','{{"order_id":{i}}}',now()+interval 30 minute)"""
    )
    s = requests.Session()
    s.cookies.set("OCSESSID", sid)
    return [
        (
            "TEST SUCCESS"
            in s.get(url + "success", allow_redirects=False, timeout=25).text
        )
        for _ in range(2)
    ]


def calls(i):
    return int(
        docker(
            "exec",
            gateway,
            "sh",
            "-c",
            f"cat /tmp/tmp*/started-{i} 2>/dev/null | wc -l",
        )
    )


def race(i):
    fixture(i)
    assert notify(i, "CONFIRMED") == (200, "OK")
    paid = state(i)
    assert paid[:6] == ["CONFIRMED", "1000", "0", "CONFIRMED", "0", "2"]
    for status in ["AUTHORIZED", "CONFIRMED"]:
        assert notify(i, status) == (200, "OK") and state(i) == paid
    assert success(i) == [True, True]
    auth = login()
    session, token = auth
    for invalid in ({}, {"mode": "other"}, {"mode": "custom", "amount_rub": "1.009"},
                    {"mode": "full", "amount_rub": "1"}, {"mode": "full", "selected_items": "{}"}):
        result = session.post(
            admin + "?route=extension/payment/tbank/transactionAction&user_token=" + token,
            data={"action": "cancel", "payment_id": str(i), **invalid},
            timeout=15,
        ).json()
        assert result.get("Success") is False and result.get("error")
        assert state(i) == paid and calls(i) == 0, "Invalid form changed the payment"
    print("PASS invalid refund forms left the paid order unchanged without contacting Cancel")
    with ThreadPoolExecutor(5) as pool:
        task = pool.submit(refund, i, auth)
        for _ in range(50):
            if calls(i):
                break
            time.sleep(0.04)
        assert not task.done() and state(i)[4] == "1", (
            "Cancel started without pending marker"
        )
        workers = [
            pool.submit(notify, i, "REFUNDED"),
            pool.submit(cli),
            pool.submit(notify, i, "CONFIRMED"),
            pool.submit(
                requests.get, url + "cronSync&key=qatest316concurrent", timeout=30
            ),
        ]
        assert task.result()[:3] == (200, True, "REFUNDED"), task.result()
        assert workers[0].result() == workers[2].result() == (200, "OK")
        rc, result = workers[1].result()
        report = workers[3].result().json()
        assert (
            rc == 0
            and json.loads(result)["errors"] == 0
            and report["ok"]
            and report["updated"] == 0
        ), (result, report)
    final = state(i)
    assert (
        final[:6] == ["REFUNDED", "1000", "1000", "REFUNDED", "0", "11"]
        and int(final[-1]) == int(paid[-1]) + 1
    ), final
    assert notify(i, "REFUNDED") == (200, "OK") and state(i) == final
    assert refund(i, auth)[1] is False and calls(i) == 1 and state(i) == final
    print(
        "PASS signed replays, late authorization, browser refresh, one refund during concurrent callbacks and both cron workers"
    )


if __name__ == "__main__":
    seed()
    assert "не платите повторно" in requests.get(url + "success", timeout=15).text
    i = 1000000 + secrets.randbelow(9000000)
    fixture(i)
    code, result = cli()
    assert (
        code == 0
        and json.loads(result)["errors"] == 0
        and state(i)[:6] == ["CONFIRMED", "1000", "0", "CONFIRMED", "0", "2"]
    ), result
    print("PASS missing customer session and native CLI settlement")
    race(i + 1)
