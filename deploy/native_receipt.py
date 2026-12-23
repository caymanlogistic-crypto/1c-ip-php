"""Validate the native publisher's public completion receipt."""

import json
import re
import sys

MAX_RECEIPT_BYTES = 65536


def distinct_fields(pairs):
    result = dict(pairs)
    if len(result) != len(pairs):
        raise ValueError('NATIVE_RECEIPT_DUPLICATE_FIELD')
    return result


def validate_native_receipt(raw, sha, run_id, run_attempt):
    if len(raw) > MAX_RECEIPT_BYTES:
        raise ValueError('NATIVE_RECEIPT_TOO_LARGE')
    if (not re.fullmatch(r'[a-f0-9]{40}', sha) or type(run_id) is not int or run_id < 1
            or type(run_attempt) is not int or run_attempt < 1):
        raise ValueError('NATIVE_RELEASE_ID_INVALID')
    try:
        receipt = json.loads(raw, object_pairs_hook=distinct_fields)
    except (ValueError, RecursionError):
        raise ValueError('NATIVE_RECEIPT_INVALID') from None
    expected = {
        'schema': 1, 'target': 'native', 'project': 'ip', 'stand': 'ui',
        'commit': sha, 'run_id': run_id, 'run_attempt': run_attempt,
        'site_commit': sha,
        'site_ready': True, 'database_ready': True,
    }
    if (receipt != expected or any(type(receipt[key]) is not type(value) for key, value in expected.items())):
        raise ValueError('NATIVE_RECEIPT_MISMATCH')
    return receipt


if __name__ == '__main__':
    try:
        _, path, sha, run_id, run_attempt = sys.argv
        with open(path, 'rb') as stream:
            validate_native_receipt(stream.read(MAX_RECEIPT_BYTES + 1), sha, int(run_id), int(run_attempt))
    except (OSError, ValueError):
        print('Native deployment receipt rejected.', file=sys.stderr)
        raise SystemExit(1) from None
    print('Native working site and database verified for the requested commit and attempt.')
