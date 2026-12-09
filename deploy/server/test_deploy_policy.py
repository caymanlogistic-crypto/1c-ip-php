"""Exercise the actual receiver policy without root, Linux fcntl, Docker or network."""
import ast
import json
import pathlib
import subprocess
import tempfile
import unittest
from types import SimpleNamespace
from unittest.mock import patch


def load_policy():
    source = ast.parse(pathlib.Path(__file__).with_name('deploy.py').read_text(encoding='utf-8'))
    # Only the two constants and the pure function; importing deploy.py starts the receiver.
    nodes = [node for node in source.body if
             isinstance(node, ast.Assign) and any(isinstance(t, ast.Name) and t.id in ('REPO', 'WORKFLOW') for t in node.targets)
             or isinstance(node, ast.FunctionDef) and node.name == 'validate_claims']
    scope = {}
    exec(compile(ast.Module(body=nodes, type_ignores=[]), 'receiver-policy', 'exec'), scope)
    return scope['validate_claims']


class ReleasePolicyTest(unittest.TestCase):
    def setUp(self):
        self.validate = load_policy()
        self.sha = 'a' * 40
        self.run_id = '123'
        self.claims = {
            'repository': 'caymanlogistic-crypto/1c-ip-php',
            'repository_owner_id': '251781345', 'ref': 'refs/heads/main',
            'sha': self.sha, 'run_id': self.run_id, 'event_name': 'push',
            'workflow_ref': 'caymanlogistic-crypto/1c-ip-php/.github/workflows/staging.yml@refs/heads/main',
        }

    def test_exact_main_release(self):
        self.validate(self.claims, self.sha, self.run_id)

    def test_queue_can_dispatch_only_the_exact_main_release(self):
        self.validate({**self.claims, 'event_name': 'workflow_dispatch'}, self.sha, self.run_id)
        for ref in ('refs/heads/task/example', 'refs/pull/1/merge'):
            with self.assertRaisesRegex(RuntimeError, 'OIDC_SCOPE_REJECTED'):
                self.validate({**self.claims, 'event_name': 'workflow_dispatch', 'ref': ref}, self.sha, self.run_id)
        for event in ('pull_request', 'workflow_run', 'repository_dispatch', 'schedule'):
            with self.assertRaisesRegex(RuntimeError, 'OIDC_SCOPE_REJECTED'):
                self.validate({**self.claims, 'event_name': event}, self.sha, self.run_id)

    def test_other_branches_and_pr_cannot_deploy(self):
        for ref in ('refs/heads/staging-ui', 'refs/heads/staging-integrations',
                    'refs/heads/task/example', 'refs/pull/1/merge'):
            with self.subTest(ref=ref), self.assertRaisesRegex(RuntimeError, 'OIDC_SCOPE_REJECTED'):
                self.validate({**self.claims, 'ref': ref}, self.sha, self.run_id)

    def test_each_claim_is_required_and_bound(self):
        for key in self.claims:
            for value in (None, 'different'):
                altered = dict(self.claims)
                if value is None:
                    del altered[key]
                else:
                    altered[key] = value
                with self.subTest(claim=key, value=value), self.assertRaisesRegex(RuntimeError, 'OIDC_SCOPE_REJECTED'):
                    self.validate(altered, self.sha, self.run_id)


class ActivationNetworkTest(unittest.TestCase):
    def setUp(self):
        directory = tempfile.TemporaryDirectory()
        self.addCleanup(directory.cleanup)
        self.root = pathlib.Path(directory.name)
        (self.root/'data/local').mkdir(parents=True)
        (self.root/'state').mkdir()
        (self.root/'stack.env').write_text('APP_IP=127.0.0.1\nAPP_IMAGE=old\n')
        self.receipt = dict(commit='a'*40, image_id='sha256:'+'b'*64)
        self.hosts = ['identity.kontur.ru', 'diadoc-api.kontur.ru']
        self.calls = []
        tree = ast.parse(pathlib.Path(__file__).with_name('deploy.py').read_text(encoding='utf-8'))
        nodes = [node for node in tree.body if isinstance(node, ast.FunctionDef) and node.name == 'activate']
        scope = dict(json=json, subprocess=subprocess, write_json=lambda path,value: path.write_text(json.dumps(value)),
                     compose=self.compose, run=self.run_helper)
        exec(compile(ast.Module(body=nodes, type_ignores=[]), 'receiver-activation', 'exec'), scope)
        self.activate = scope['activate']

    def compose(self, root, *args):
        self.assertEqual(root, self.root)
        self.calls.append(args[0])
        return SimpleNamespace(stdout=json.dumps(self.receipt))

    def run_helper(self, command, **kwargs):
        self.calls.append(command)
        return SimpleNamespace(stdout=json.dumps({'cabinet_hosts': self.hosts}))

    def admit(self):
        (self.root/'data/local/yakovlev-diadoc-api-network.json').write_text('{"scope":"yakovlev-diadoc-api"}')

    def test_release_and_rollback_restore_routes_before_readiness(self):
        self.admit()
        with patch('urllib.request.urlopen') as urlopen:
            urlopen.return_value.__enter__.return_value.status = 200
            for operation in ('release', 'rollback-image-only'):
                self.activate(self.root, self.receipt | {'operation': operation})
        self.assertEqual(self.calls, ['up', '/usr/local/sbin/ipphp-cabinet-network', 'exec']*2)

    def test_without_admission_does_not_run_the_helper(self):
        with patch('urllib.request.urlopen') as urlopen:
            urlopen.return_value.__enter__.return_value.status = 200
            self.activate(self.root, self.receipt)
        self.assertEqual(self.calls, ['up', 'exec'])

    def test_missing_diadoc_route_blocks_readiness(self):
        self.admit()
        self.hosts = ['identity.kontur.ru']
        with self.assertRaisesRegex(RuntimeError, 'DIADOC_NETWORK_ROUTES_MISSING'):
            self.activate(self.root, self.receipt)
        self.assertEqual(self.calls, ['up', '/usr/local/sbin/ipphp-cabinet-network'])


if __name__ == '__main__':
    unittest.main()
