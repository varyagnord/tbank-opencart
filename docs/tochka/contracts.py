"""Offline check of the public OpenAPI snapshot. No credentials or HTTP calls."""
import csv
import hashlib
import io
import json
from pathlib import Path
import sys

ROOT = Path(__file__).resolve().parent
HTTP = {'get', 'put', 'post', 'delete', 'patch', 'options', 'head', 'trace'}


def digest(obj):
    return hashlib.sha256(json.dumps(obj, sort_keys=True, separators=(',', ':')).encode()).hexdigest()


def dependencies(doc, node):
    refs = {}

    def visit(value):
        if isinstance(value, list):
            for part in value:
                visit(part)
        if isinstance(value, dict):
            key = value.get('$ref')
            if key and key not in refs:
                if not key.startswith('#/'):
                    raise ValueError('Check external reference manually')
                target = doc
                for part in key[2:].split('/'):
                    target = target[part.replace('~1', '/').replace('~0', '~')]
                refs[key] = target
                visit(target)
            for part in value.values():
                visit(part)

    visit(node)
    return refs


def matrix(doc, sandbox):
    stream = io.StringIO()
    writer = csv.writer(stream, lineterminator='\n')
    writer.writerow(['method', 'path', 'scope_openapi', 'required_parameters', 'request', 'response_200',
                     'stage', 'sandbox_2026_12_25', 'sha256_operation_and_dependencies'])
    rows = {}
    for path, group in sorted(doc['paths'].items()):
        for verb in sorted(HTTP.intersection(group)):
            op = group[verb]
            key = verb.upper()+' '+path
            domain = path.split('/')[1]
            stage = {'webhook':'P4', 'consent':'OAuth', 'invoice':'outside',
                     'payment':'outside', 'sbp':'separate-QR', 'open-banking':'outside'}.get(domain, 'review')
            if '/customers' in path:
                stage = 'P2'
            if domain == 'acquiring':
                stage = 'P3'
                if 'subscriptions' in path:
                    stage = 'P8'
                elif path.endswith('/retailers'):
                    stage = 'P2'
                elif path.endswith(('/refund', '/capture')):
                    stage = 'P5'
                elif path.endswith('/registry'):
                    stage = 'P7'
                elif path.endswith('_with_receipt'):
                    stage = 'P6'
            if verb == 'delete' and domain == 'webhook':
                stage = 'outside'
            scopes = sorted({x for auth in op.get('security', doc.get('security', []))
                             for values in auth.values() for x in values})
            params = [p['name'] for p in group.get('parameters', [])+op.get('parameters', []) if p.get('required')]

            def model(body):
                schema = body.get('content', {}).get('application/json', {}).get('schema', {})
                return schema.get('$ref', schema.get('type', '-')).split('/')[-1]

            context = [op, group.get('parameters', []), doc.get('security'), doc.get('servers')]
            rows[key] = [verb.upper(), path, '|'.join(scopes) or '-', '|'.join(params) or '-',
                         model(op.get('requestBody', {})), model(op['responses'].get('200', {})),
                         stage, sandbox.get(key, '-'), digest([context, dependencies(doc, context)])]
            writer.writerow(rows[key])
    return stream.getvalue(), rows


def main():
    raw = Path(sys.argv[1]).read_bytes()
    doc = json.loads(raw)
    sandbox = json.loads((ROOT/'sandbox.json').read_text())['results']
    output, rows = matrix(doc, sandbox)
    print(doc['info']['version'], len(doc['paths']), len(rows), len(doc['components']['schemas']),
          hashlib.sha256(raw).hexdigest())
    if '--print' in sys.argv:
        print(output, end='')
        return
    with (ROOT/'api.csv').open() as source:
        reader = csv.reader(source)
        next(reader)
        baseline = {r[0]+' '+r[1]: r for r in reader}
    delta = sorted(k for k in set(rows)|set(baseline) if baseline.get(k) != rows.get(k))
    for k in delta:
        print('removed' if k not in rows else 'added' if k not in baseline else 'changed', k)
    if delta or not set(sandbox).issubset(rows):
        raise SystemExit(1)
    print('Operation inventory matches. Sandbox column is historical.')


if __name__ == '__main__':
    main()
