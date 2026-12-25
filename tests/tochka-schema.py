"""Validate the actual transport payloads emitted by tests/tochka-flow.php."""
import json
from pathlib import Path
import re
import sys
from jsonschema import Draft7Validator, Draft202012Validator, FormatChecker

bank, fiscal = [json.loads(Path(p).read_bytes()) for p in sys.argv[1:3]]

def validate(spec, path, body, validator):
    schema = spec['paths'][path]['post']['requestBody']['content']['application/json']['schema']
    validator(dict(schema, components=spec['components']), format_checker=FormatChecker()).validate(body)

for path in sys.argv[3:]:
    flow = json.loads(Path(path).read_bytes())
    for uri, request in flow['requests']:
        route = re.sub('/(op1|op2|op4|op5|subbank|submerchant)/', '/{operationId}/', uri)
        if route.endswith('/capture'):
            assert request is None and 'requestBody' not in bank['paths'][route]['post']
        else:
            validate(bank, route, request, Draft202012Validator)
    for receipt in flow['receipts']:
        validate(fiscal, '/c_groups/{c_group_id}/receipts/{receipt_id}', receipt, Draft7Validator)
    print(path, len(flow['requests']), 'bank requests,', len(flow['receipts']), 'fiscal documents passed')
