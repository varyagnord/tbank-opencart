"""Offline examples only. No API credentials, requests or real marking codes."""
import json
from copy import deepcopy
from decimal import Decimal
from pathlib import Path
import sys
from jsonschema import Draft7Validator, FormatChecker

spec = json.loads(Path(sys.argv[1]).read_bytes())
path = '/c_groups/{c_group_id}/receipts/{receipt_id}'
route = spec['paths'][path]
schema = route['post']['requestBody']['content']['application/json']['schema']
validator = Draft7Validator(dict(schema, components=spec['components']), format_checker=FormatChecker())
if 'get' not in route or '202' not in route['post']['responses']:
    raise RuntimeError('Review the status protocol')


def money(value):
    kop = Decimal(str(value)) * 100
    if kop != kop.to_integral_value() or kop < 0:
        raise ValueError('Invalid amount')
    return int(kop)


def verify(document):
    validator.validate(document)
    if not document['items'] or not (document['notify'].get('emails') or document['notify'].get('phone')):
        raise ValueError('No items or recipient')
    for item in document['items']:
        if money(item['price']) * Decimal(str(item['quantity'])) != money(item['amount']):
            raise ValueError('Unexpected item total')
    total = sum(money(row['amount']) for row in document['items'])
    if total != sum(money(v) for v in document['amount'].values()):
        raise ValueError('Unbalanced receipt')
    return total


def require(value):
    if not value:
        raise AssertionError('Check fiscal invariant')


first = dict(type=1, taxation=1, is_internet=1, timezone=2,
             notify=dict(emails=['buyer@example.org']), loc=dict(billing_place='https://shop.example.org'),
             amount=dict(cashless=1220), items=[dict(type=1, name='QA', price=610, quantity=2, amount=1220,
                                                   unit=0, payment_method=1, vat=12)])
final = deepcopy(first)
final['amount'] = dict(prepayment=1220)
final['items'][0].update(payment_method=4, vat=11)
require(verify(first) == verify(final) == 122000)
require(not final['amount'].get('cashless'))
# Separate scenario: transfer one item and refund the other before delivery.
part = deepcopy(final)
part['items'][0].update(quantity=1, amount=610)
part['amount'] = dict(prepayment=610)
refund = deepcopy(first)
refund['type'] = 2
refund['items'][0].update(quantity=1, amount=610)
refund['amount'] = dict(cashless=610)
require(verify(part) + verify(refund) == verify(first))
# Structure only. No scan, validation with GIS MT or permission to sell.
marked = deepcopy(part)
marked['items'][0].update(type=33, marking=dict(code='SYNTHETIC-NOT-FOR-SALE', item_status=1))
require(verify(marked) == 61000)
print('5 receipt bodies matched the published schema and example totals')
for field, value in [('amount', dict(prepayment=1220, cashless=1220)), ('notify', {}), ('items', [])]:
    invalid = deepcopy(final)
    invalid[field] = value
    try:
        verify(invalid)
    except ValueError:
        continue
    raise AssertionError('Missing business guard: ' + field)
print('3 invalid examples blocked by local business checks')
if '--export' in sys.argv:
    output = Path(sys.argv[sys.argv.index('--export') + 1])
    output.write_text(json.dumps({'prepayment':first,'full_offset':final,'alternative':{
        'partial_delivery':part,'refund_unused':refund},'structure_only':marked}, ensure_ascii=False, indent=2)+'\n')
