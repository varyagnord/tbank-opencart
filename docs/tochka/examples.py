"""Offline API examples, including requests that need checks beyond JSON Schema."""
import json
from pathlib import Path
import sys
from jsonschema import Draft202012Validator, FormatChecker

doc = json.loads(Path(sys.argv[1]).read_bytes())
acq = '/acquiring/v1.0/'
hook = '/webhook/v1.0/{client_id}'
base = dict(customerCode='1234567ab', merchantId='200000000001097', amount=10,
            purpose='QA', paymentLinkId='fixture_1')
pay = dict(base, paymentMode=['card'])
item = dict(name='QA', quantity=2, amount=5, vatType='vat22', paymentObject='goods',
            paymentMethod='full_payment', measure='шт.')
receipt = dict(Client={'email':'qa@example.org'}, Items=[item], taxSystemCode='osn')
callback = dict(webhooksList=['acquiringInternetPayment'], url='https://example.invalid/callback')
counts = {'valid':0, 'invalid':0, 'business':0}
for schema in doc['components']['schemas'].values():
    Draft202012Validator.check_schema(schema)


def check(name, path, body, kind='valid', verb='post'):
    if not path.startswith('/'):
        path, body = acq + path, {'Data':body}
    schema = doc['paths'][path][verb]['requestBody']['content']['application/json']['schema']
    validator = Draft202012Validator(dict(schema, components=doc['components']), format_checker=FormatChecker())
    if validator.is_valid(body) != (kind != 'invalid'):
        raise AssertionError(name)
    counts[kind] += 1


check('payment', 'payments', pay)
check('receipt', 'payments_with_receipt', dict(pay, **receipt))
check('refund', 'payments/{operationId}/refund', {'amount':0.01})
check('scheduled', 'subscriptions', dict(base, Options={'period':'Month','trancheCount':12}))
check('manual', 'subscriptions_with_receipt', dict(base, recurring=True, **receipt))
check('charge', 'subscriptions/{operationId}/charge', {'amount':10})
check('cancel', 'subscriptions/{operationId}/status', {'status':'Cancelled'})
check('hook.create', hook, callback, verb='put')
check('hook.edit', hook, callback)
check('hook.test', hook+'/test_send', {'webhookType':'acquiringInternetPayment'})
if 'requestBody' in doc['paths'][acq+'payments/{operationId}/capture']['post']:
    raise AssertionError('Check new capture body')
for field, value in [('paymentMode',[]), ('paymentMode',['digitalRuble']), ('ttl',0), ('ttl',44641),
                     ('amount',0), ('purpose','x'*141), ('paymentLinkId','x'*46),
                     ('merchantId','123'), ('customerCode','123')]:
    check(field, 'payments', dict(pay, **{field:value}), 'invalid')
for field, value in [('vatType','vat20'), ('vatType','vat120'), ('paymentMethod','advance'),
                     ('paymentObject','commodity'), ('quantity',0), ('amount',0), ('name','x'*257)]:
    check(field, 'payments_with_receipt', dict(pay, Client=receipt['Client'], Items=[dict(item, **{field:value})]), 'invalid')
check('phone-only', 'payments_with_receipt', dict(pay, Items=[item], Client={'phone':'+79999999999'}), 'invalid')
check('zero refund', 'payments/{operationId}/refund', {'amount':0}, 'invalid')
check('unsupported status', 'subscriptions/{operationId}/status', {'status':'Suspended'}, 'invalid')
check('unknown webhook', hook+'/test_send', {'webhookType':'invalid'}, 'invalid')
# These pass the bank's structural schema. The planned module must reject them.
check('sbp hold', 'payments', dict(pay, paymentMode=['sbp'], preAuthorization=True), 'business')
check('wrong total', 'payments_with_receipt', dict(pay, amount=11, **receipt), 'business')
check('mixed schedule', 'subscriptions', dict(base, recurring=True, Options={'period':'Day'}), 'business')
check('manual plus saveCard', 'subscriptions', dict(base, recurring=True, saveCard=True), 'business')
check('over 84 months', 'subscriptions', dict(base, Options={'period':'Month','trancheCount':85}), 'business')
print('Schemas:', len(doc['components']['schemas']), 'Examples:', counts)
