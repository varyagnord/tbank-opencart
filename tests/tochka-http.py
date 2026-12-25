"""Check the real storefront response including status headers in an isolated shop."""
import ipaddress
import sys
import requests

routes = {'21': 'payment/tochka/', '23': 'extension/payment/tochka/',
          '3': 'extension/payment/tochka/', '4': 'extension/tochka/payment/tochka.'}

for address in sys.argv[1:]:
    version, host = address.split('=')
    ip = ipaddress.IPv4Address(host)
    if not ip.is_private or ip.is_link_local:
        raise ValueError('Expected a local QA shop')
    url = f'http://{ip}/index.php?route={routes[version]}'
    with requests.Session() as session:
        session.trust_env = False
        for verb, action, expected in [('GET', 'webhook', 200), ('POST', 'webhook', 403),
                                       ('POST', 'reconcile', 403), ('POST', 'pay', 403)]:
            response = session.request(verb, url + action, data='invalid' if verb == 'POST' else None,
                                       timeout=15, allow_redirects=False)
            if response.status_code != expected or (verb == 'GET' and response.text != 'OK'):
                raise AssertionError((address, verb, action, response.status_code))
            print(version, verb, action, expected)
