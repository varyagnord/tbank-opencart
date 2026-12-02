"""On the disposable ocStore 2.1 QA clone, exercise two additional stores through HTTP."""
import os
import subprocess
import uuid

import requests
from bs4 import BeautifulSoup
from stand import Stand, signature, sql


def add_store(host):
    store = int(sql(f"INSERT INTO oc_store (name,url,`ssl`) VALUES ('T-Bank QA','http://{host}/','http://{host}/'); SELECT LAST_INSERT_ID();"))
    for entity in ('product', 'category', 'information', 'manufacturer'):
        sql(f'INSERT INTO oc_{entity}_to_store SELECT {entity}_id,{store} FROM oc_{entity}_to_store WHERE store_id=0;')
    sql(f'INSERT INTO oc_layout_route (layout_id,store_id,route) SELECT layout_id,{store},route FROM oc_layout_route WHERE store_id=0;')
    return store


def run():
    s = Stand()
    s.configure()
    unique = uuid.uuid4().hex[:8]
    ah = f'tbank-{unique}-a.test'
    bh = f'tbank-{unique}-b.test'
    a, b = add_store(ah), add_store(bh)

    # SQL seeds the catalog in one operation. Invalidate the store list the same way as native addStore().
    invalidate = """require '/var/www/html/config.php'; require DIR_SYSTEM . 'library/cache.php';
        require DIR_SYSTEM . 'library/cache/file.php'; (new Cache('file'))->delete('store');"""
    subprocess.run(['docker', 'exec', os.getenv('TBANK_QA_WEB_CONTAINER', 'tbank-oc21-qa-web-1'),
                    'php', '-r', invalidate], check=True)

    def form(store_id, post=None):
        return s.admin('payment/tbank', post, store_id=store_id)

    for store_id in (a, b):
        doc = BeautifulSoup(form(store_id).content, 'html.parser')
        assert doc.select_one('[name=tbank_terminal_key]')['value'] == 'fixture-terminal'

    values = dict(tbank_status='1', tbank_terminal_key='different-b', tbank_environment='test',
                  tbank_ssl_mode='system', apply='1')
    assert not form(b, values).history
    assert sql(f"SELECT COUNT(*) FROM oc_setting WHERE code='tbank' AND store_id={b}") == '0'
    assert form(b, dict(values, tbank_secret_key='other&secret')).history

    payment, order, bank_order, amount, _ = s.checkout('card', host=ah)
    assert sql(f'SELECT store_id FROM oc_order WHERE order_id={order}') == str(a)
    payload = dict(TerminalKey='fixture-terminal', PaymentId=str(payment), OrderId=bank_order, Amount=amount,
                   Status='CONFIRMED', Success=True, ErrorCode='0')

    def webhook(fields, password):
        return requests.post(s.home + '/index.php?route=payment/tbank/webhook', headers={'Host': bh},
                             json=dict(fields, Token=signature(fields, password)), timeout=30)

    denied = webhook(dict(payload, TerminalKey='different-b'), 'other&secret')
    assert denied.status_code == 403
    accepted = webhook(payload, 'fixture-secret')
    assert accepted.status_code == 200 and accepted.text == 'OK'
    assert sql(f'SELECT status,reconcile_required FROM oc_tbank_transaction WHERE payment_id={payment}') == 'CONFIRMED\t0'

    assert form(a, dict(values, tbank_terminal_key='fixture-terminal', tbank_secret_key='')).history
    assert sql(f"SELECT COUNT(*) FROM oc_setting WHERE store_id={a} AND `key` IN ('tbank_terminal_key','tbank_secret_key')") == '0'
    assert form(b, dict(values, tbank_status='0', tbank_terminal_key='new-terminal', tbank_secret_key='')).history
    assert sql(f"SELECT value FROM oc_setting WHERE store_id={b} AND `key`='tbank_status'") == '0'
    for missing in ('98765', 'invalid', '-1'):
        response = s.admin_session.post(s.admin_url, params={'route': 'payment/tbank', 'token': s.token, 'store_id': missing},
                                        data={'tbank_status': 0, 'tbank_terminal_key': 'wrong', 'apply': 1}, timeout=30)
        assert response.status_code == 400
    assert sql("SELECT value FROM oc_setting WHERE store_id=0 AND `key`='tbank_terminal_key'") == 'fixture-terminal'
    print('Cross-host webhook, inherited checkout, terminal change, disabled and unknown stores passed.')


if __name__ == '__main__':
    run()
