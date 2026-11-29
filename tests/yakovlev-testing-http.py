"""Check in-place updates and stale revisions against an isolated local ERP."""
import argparse
import json
from html.parser import HTMLParser
from urllib.parse import urlparse

import requests


class Fields(HTMLParser):
    def __init__(self, html):
        super().__init__()
        self.values = {}
        self.feed(html)

    def handle_starttag(self, tag, attrs):
        attrs = dict(attrs)
        if tag == 'input' and attrs.get('name') in ('_csrf', 'run', 'revision', 'environment'):
            self.values[attrs['name']] = attrs.get('value', '')


def fragment(response):
    assert response.status_code == 200, response.status_code
    assert 'data-yakovlev-content' in response.text
    assert '<!doctype html>' not in response.text.lower()
    return Fields(response.text).values


parser = argparse.ArgumentParser(description=__doc__)
parser.add_argument('--base', required=True)
parser.add_argument('--accounts', required=True, help='Private file of disposable local accounts')
args = parser.parse_args()
base = args.base.rstrip('/')
assert urlparse(base).hostname in ('127.0.0.1', 'localhost'), 'The test requires an isolated loopback URL'
with open(args.accounts, encoding='utf-8') as file:
    admin = next(account for account in json.load(file)['accounts'] if account['role'] == 'admin')

url = base + '/connections/onec-yakovlev?tab=testing'
with requests.Session() as session:
    session.trust_env = False
    login = session.get(base+'/login', timeout=15)
    login = session.post(base+'/login', data=Fields(login.text).values | {
        'username': admin['username'], 'password': admin['password'],
    }, timeout=15)
    assert login.ok and urlparse(login.url).path != '/login'
    page = session.get(url, timeout=15)
    assert 'Локальная проверка в ERP.' in page.text and '/assets/yakovlev-testing.js' in page.text
    session.headers['X-Requested-With'] = 'ERP-Fetch'
    initial = fragment(session.get(url, timeout=15))

    created = session.post(url, data=initial | {'test_action': 'add:party'}, timeout=15)
    assert created.history[0].status_code == 303
    latest = fragment(created)
    assert latest['run'] == initial['run'] and int(latest['revision']) == int(initial['revision']) + 1
    replay = session.post(url, data=initial | {'test_action': 'cleanup'}, timeout=15)
    assert replay.status_code == 409
    assert fragment(session.get(url, timeout=15)) == latest, 'A stale action changed the run'

    production = url + '&environment=production'
    fragment(session.get(production, timeout=15))
    denied = session.post(production, data=latest | {'test_action': 'cleanup'}, timeout=15)
    assert denied.status_code == 403
    assert fragment(session.get(url, timeout=15)) == latest

    cleaned = session.post(url, data=latest | {'test_action': 'cleanup'}, timeout=15)
    assert fragment(cleaned)['run'] != latest['run']
    assert 'Прогон очищен.' in cleaned.text

print('Yakovlev testing: fragment, stale revision, sandbox boundary and cleanup OK')
