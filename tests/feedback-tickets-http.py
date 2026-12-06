"""Exercise feedback tickets on the isolated worktree using synthetic test accounts."""
import argparse
import base64
import concurrent.futures
import html
import http.cookiejar
import json
import re
import uuid
from pathlib import Path
from urllib.error import HTTPError
from urllib.parse import urlencode, urlsplit
from urllib.request import HTTPCookieProcessor, ProxyHandler, Request, build_opener


def expect(condition, message):
    if not condition:
        raise AssertionError(message)


def multipart(fields, files):
    boundary = uuid.uuid4().hex
    parts = []
    for field, value in fields.items():
        parts.append(f'--{boundary}\r\nContent-Disposition: form-data; name="{field}"\r\n\r\n{value}\r\n'.encode())
    for name, contents in files:
        parts.append((f'--{boundary}\r\nContent-Disposition: form-data; name="attachments[]"; filename="{name}"\r\n'
                      'Content-Type: application/octet-stream\r\n\r\n').encode() + contents + b'\r\n')
    return b''.join(parts) + f'--{boundary}--\r\n'.encode(), f'multipart/form-data; boundary={boundary}'


class Client:
    def __init__(self, base, credentials=None, return_to_ticket=None):
        self.base = base
        self.opener = build_opener(ProxyHandler({}), HTTPCookieProcessor(http.cookiejar.CookieJar()))
        if credentials:
            entry = '/login' if return_to_ticket is None else '/administration/tickets?ticket=' + str(return_to_ticket)
            login, _ = self.get(entry)
            token = re.search(r'name="_csrf" value="([^"]+)"', login.decode())[1]
            landing, _ = self.fetch('/login', fields={'_csrf':token, **{k:credentials[k] for k in ('username', 'password')}})
            if return_to_ticket is not None:
                card_title = 'Тикет №' + str(return_to_ticket)
                expect((card_title in landing.decode()) == (credentials['username'] == 'feedback-admin@example.test'),
                       'Only administrators return directly to the bookmarked card after login')
            profile, _ = self.get('/profile')
            match = re.search(r'data-feedback-csrf="([^"]+)"', profile.decode())
            expect(match, 'feedback drawer missing on the authenticated profile')
            self.csrf = html.unescape(match[1])

    def fetch(self, path, status=200, fields=None, files=()):
        body = None
        headers = {}
        if fields is not None:
            if files:
                body, headers['Content-Type'] = multipart(fields, files)
            else:
                body = urlencode(fields).encode()
                headers['Content-Type'] = 'application/x-www-form-urlencoded'
        try:
            response = self.opener.open(Request(self.base + path, data=body, headers=headers), timeout=12)
        except HTTPError as error:
            response = error
        with response:
            result = response.read()
            expect(response.code == status, f'{path}: expected {status}, received {response.code}: {result[:300]!r}')
            return result, response.headers

    get = fetch

    def api(self, query='', **options):
        body, _ = self.fetch('/api/tickets' + query, **options)
        return json.loads(body)

    def creation(self, description, request_key=None, files=()):
        return {'_csrf':self.csrf, 'description':description, 'source':'/rental/objects',
                'files_count':len(files), 'key':request_key or uuid.uuid4().hex}

    def transition(self, ticket, operation, revision, message='', request_key=None, status=200):
        return self.api(fields={'_csrf':self.csrf, 'operation':operation, 'ticket':ticket,
                                'revision':revision, 'message':message, 'key':request_key or uuid.uuid4().hex},
                        status=status)


def main():
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument('base')
    parser.add_argument('credentials', type=Path)
    args = parser.parse_args()
    base = args.base.rstrip('/')
    url = urlsplit(base)
    expect(url.scheme == 'http' and url.hostname == '127.0.0.1' and not url.path and url.port,
           'Only an isolated loopback test server may be used')
    accounts = json.loads(args.credentials.read_text(encoding='utf-8-sig'))
    expect(all(accounts[role]['username'] == 'feedback-' + role + '@example.test'
               for role in ('admin','manager','director')), 'Use the synthetic feedback test accounts')

    Client(base).api(status=401)
    manager = Client(base, accounts['manager'])
    admin = Client(base, accounts['admin'])
    director = Client(base, accounts['director'])
    initial_counts = manager.api('?summary=1')['counts']
    marker = 'HTTP QA ' + uuid.uuid4().hex[:8]
    image = base64.b64decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAwMCAO+jR1sAAAAASUVORK5CYII=')
    files = [('example.png', image), ('example.txt', b'Example attachment for a feedback ticket.\n')]
    fields = manager.creation(marker, files=files)
    manager.api(fields=fields | {'_csrf':'wrong'}, files=files, status=403)
    manager.api(fields=fields | {'files_count':3}, files=files, status=422)
    manager.api(fields=manager.creation(''), status=422)
    manager.api(fields=manager.creation(marker, files=[('bad.exe', b'')]), files=[('bad.exe', b'Example file')], status=422)
    ticket = manager.api(fields=fields, files=files)['id']
    expect(manager.api(fields=fields, files=files)['id'] == ticket, 'repeated creation must return the same ticket')
    manager.api(fields=fields | {'description':'Changed'}, files=files, status=409)
    Client(base, accounts['admin'], return_to_ticket=ticket)
    Client(base, accounts['director'], return_to_ticket=ticket)
    query = '?ticket=' + str(ticket)
    file_path = '/tickets/file' + query + '&position=1'
    for client in (manager, admin):
        data, headers = client.get(file_path)
        expect(data == image and headers['Content-Disposition'].startswith('inline;'), 'image access or integrity')
        data, headers = client.get('/tickets/file' + query + '&position=2')
        expect(data == files[1][1] and headers['Content-Disposition'].startswith('attachment;'), 'document access or integrity')
    director.get(file_path, status=404)
    director.api(query, status=404)
    director.get('/administration/tickets', status=403)
    admin_page, _ = admin.get('/administration/tickets' + query)
    expect(marker in admin_page.decode() and '/rental/objects' in admin_page.decode(), 'admin card and source route')
    author_url = html.unescape(re.search(r'href="([^"]+author=[0-9]+)"', admin_page.decode())[1])
    author_page, _ = admin.get(author_url)
    expect(marker in author_page.decode() and 'Все статусы' in author_page.decode(), 'author filter')

    manager.transition(ticket, 'take', 0, status=403)
    admin.transition(ticket, 'take', 0)
    admin.transition(ticket, 'ask', 0, 'Уточните', status=409)
    admin.transition(ticket, 'ask', 1, status=422)
    admin.transition(ticket, 'ask', 1, 'Уточните')
    expect(manager.api('?summary=1')['counts']['awaiting_reply'] == initial_counts['awaiting_reply'] + 1, 'question badge')
    director.transition(ticket, 'reply', 2, 'Чужой ответ', status=404)
    admin.transition(ticket, 'resume', 2)
    expect(manager.api('?summary=1')['counts']['awaiting_reply'] == initial_counts['awaiting_reply'], 'withdrawn question badge')
    admin.transition(ticket, 'ask', 3, 'Уточните снова')
    reply_key = uuid.uuid4().hex
    manager.transition(ticket, 'reply', 4, 'Отвечаю', reply_key)
    manager.transition(ticket, 'reply', 4, 'Отвечаю', reply_key)
    admin.transition(ticket, 'deliver', 5, 'Готово')
    expect(manager.api('?summary=1')['counts']['review'] == initial_counts['review'] + 1, 'review badge')
    manager.transition(ticket, 'return', 6, 'Прошу доработать')
    admin.transition(ticket, 'deliver', 7, 'Доработано')
    manager.transition(ticket, 'accept', 8)
    expect(manager.api(query)['label'] == 'Принято', 'acceptance')
    admin.transition(ticket, 'reopen', 9)
    manager.transition(ticket, 'close', 10, status=403)
    admin.transition(ticket, 'close', 10, 'x' * 4001, status=422)
    close_key = uuid.uuid4().hex
    close_reply = 'Готово, изменение опубликовано.'
    admin.transition(ticket, 'close', 10, close_reply, close_key)
    admin.transition(ticket, 'close', 10, close_reply, close_key)
    detail = manager.api(query)
    expect(detail['label'] == 'Сделано' and len(detail['events']) == 11, 'history without duplicate events')
    expect(detail['events'][-1]['message'] == close_reply, 'the author can read the closing reply')
    silent_ticket = manager.api(fields=manager.creation(marker + ' silent close'))['id']
    admin.transition(silent_ticket, 'close', 0)
    silent = manager.api('?ticket=' + str(silent_ticket))
    expect(silent['label'] == 'Сделано' and silent['events'][0]['message'] == '', 'closing without a reply')
    expect(manager.api('?summary=1')['counts'] == initial_counts, 'cleared author badges')

    other_session = Client(base, accounts['manager'])
    fields1 = manager.creation(marker + ' concurrent')
    fields2 = fields1 | {'_csrf':other_session.csrf}
    with concurrent.futures.ThreadPoolExecutor(2) as pool:
        results = [pool.submit(client.api, fields=payload) for client, payload in
                   [(manager, fields1), (other_session, fields2)]]
        expect(results[0].result()['id'] == results[1].result()['id'], 'duplicate creation across sessions')
    print('PASS: role boundaries, attachments, author filtering, status cycle, badges, CSRF, revision and retry handling')


if __name__ == '__main__':
    main()
