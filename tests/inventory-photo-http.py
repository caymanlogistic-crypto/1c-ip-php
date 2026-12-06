"""Check photo ownership and exact retries on a local test contract via HTTP."""

import argparse
import base64
import html
import json
import re
from pathlib import Path
from urllib.parse import urlsplit
from uuid import uuid4

import requests


def route(page, label):
    match = re.search(r'data-rental-open="([^"]+)">' + re.escape(label) + r'</button>', page)
    assert match, f'Action missing: {label}'
    return html.unescape(match[1])


def hidden_fields(form):
    return {name: html.unescape(value) for name, value in
            re.findall(r'<input type="hidden" name="([^"]+)" value="([^"]*)"', form)}


def main():
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument('base')
    parser.add_argument('contract', type=int, help='ID of the synthetic contract numbered ПРОВЕРКА-…')
    parser.add_argument('account', type=Path, help='Private JSON with username and password for raisa-photo-fixture')
    args = parser.parse_args()
    base = args.base.rstrip('/')
    assert re.fullmatch(r'http://127\.0\.0\.1:[0-9]+', base) and urlsplit(base).port, 'Use an isolated loopback server'
    account = json.loads(args.account.read_text(encoding='utf-8-sig'))
    assert account['username'] == 'raisa-photo-fixture', 'Use the synthetic manager account'

    with requests.Session() as session:
        session.trust_env = False
        def get(path):
            assert path.startswith('/') and not path.startswith('//'), path
            response = session.get(base + path, timeout=10, allow_redirects=False)
            assert response.status_code == 200, (path, response.status_code)
            return response

        login = hidden_fields(get('/login').text) | account
        response = session.post(base + '/login', data=login, timeout=10, allow_redirects=False)
        assert response.status_code == 303, 'Fixture login failed'
        acts = get(f'/rental/acts?id={args.contract}').text
        assert 'ПРОВЕРКА-' in acts, 'Use a synthetic test contract'
        inventory = route(acts, 'Текущая опись')
        editor = route(get(inventory).text, 'Добавить позицию')
        markup = get(editor).text
        form = re.search(r'<form [^>]+action="/rental/action"[^>]+enctype="multipart/form-data".*?</form>', markup, re.S)
        assert form and 'type="file" name="inventory_photo"' in form[0], 'The row form must accept the photo'
        fields = hidden_fields(form[0])
        date = re.search(r'name="valued_on" value="([^"]+)"', form[0])[1]
        marker = uuid4().hex[:8]
        first = 'Стол с фото ' + marker
        second = 'Стул без фото ' + marker
        fields.update(item_name=first, condition='Исправен', quantity='1', unit_value='1250.25', valued_on=date)
        png = base64.b64decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAwMCAO+jR1sAAAAASUVORK5CYII=')
        upload = {'inventory_photo': ('photo.png', png, 'image/png')}

        def save(data, files):
            result = session.post(base + '/rental/action', data=data, files=files,
                                  headers={'X-Requested-With': 'ERP-Fetch'}, timeout=10, allow_redirects=False)
            assert result.status_code == 303 and result.headers['Location'] == inventory, result.status_code

        save(fields, upload)
        save(fields, upload)
        save(fields | {'command_key': uuid4().hex, 'item_name': second},
             {'inventory_photo': ('', b'', 'application/octet-stream')})
        rows = re.findall(r'<tr\b[^>]*>.*?</tr>', get(inventory).text, re.S)
        first_row, = [row for row in rows if first in row]
        second_row, = [row for row in rows if second in row]
        files = re.findall(r'href="(/rental/download\?id=[a-f0-9]{32})"', first_row)
        assert len(files) == 1 and '/rental/download?' not in second_row, 'Photo linked to the wrong row or duplicated'
        assert get(files[0]).content == png, 'Stored photo differs from the original'
        print('PASS: exact inventory row, unchanged photo bytes, neighbor without attachment, no replay duplicate.')


if __name__ == '__main__':
    main()
