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


def progress_events(response):
    assert response.headers['Content-Type'].startswith('text/event-stream')
    return [json.loads(line[6:]) for line in response.iter_lines() if line.startswith(b'data: ')]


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
    assert 'Локальная проверка в ERP.' in page.text and '/assets/yakovlev-testing-progress.js' in page.text
    assert 'id="yakovlev-progress"' in page.text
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
    new_run = fragment(cleaned)
    session.headers['Accept'] = 'text/event-stream'
    with session.post(url, data=new_run | {'test_action': 'add:party'}, timeout=15, stream=True) as tracked:
        events = progress_events(tracked)
        assert [event['type'] for event in events] == ['start', 'step', 'step-end', 'finish']
        assert events[2]['durationMs'] >= 0 and events[-1]['status'] == 200 and not events[-1]['failed']
    with session.post(url, data=new_run | {'test_action': 'cleanup'}, timeout=15, stream=True) as stale:
        events = progress_events(stale)
        assert events[-1]['status'] == 409 and events[-1]['failed']
    current = fragment(session.get(url, timeout=15))
    assert int(current['revision']) == int(new_run['revision']) + 1
    session.headers.pop('Accept')
    no_contract = session.post(url, data=current | {'test_action': 'add:invoice'}, timeout=15)
    assert no_contract.status_code == 409
    with_contract = session.post(url, data=current | {'test_action': 'add:contract'}, timeout=15)
    contract_form = fragment(with_contract)
    assert 'value="add:invoice"' in with_contract.text and 'value="undo:invoice"' not in with_contract.text
    invoice = session.post(url, data=contract_form | {'test_action': 'add:invoice'}, timeout=15)
    with_invoice = fragment(invoice)
    assert 'value="undo:invoice"' in invoice.text and 'value="add:invoice"' not in invoice.text
    assert 'value="undo:contract"' not in invoice.text
    with session.post(url, data=with_invoice | {'test_action': 'cleanup'},
                      headers={'Accept': 'text/event-stream'}, timeout=15, stream=True) as tracked:
        events = progress_events(tracked)
        assert [event['label'] for event in events if event['type'] == 'step'] == [
            'Очистка — Счёт покупателю', 'Очистка — Договор с контрагентом', 'Очистка — Контрагент 1С',
        ]
        assert sum(event['type'] == 'step-end' for event in events) == 3
        assert not events[-1]['failed']

print('Yakovlev testing: fragment, stale revision, sandbox boundary, cleanup and timed progress OK')
