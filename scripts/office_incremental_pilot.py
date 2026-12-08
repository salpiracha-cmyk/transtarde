#!/usr/bin/env python3
"""Measure encrypted incrementals on an isolated Transtrade recovery tree."""

import argparse
import json
from pathlib import Path
import re
import subprocess
import time


def separate(first, second):
    return first != second and first not in second.parents and second not in first.parents


def main():
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument('--repository', required=True, type=Path,
                        help='Initialized private local restic pilot repository')
    parser.add_argument('--restic', default='restic', help='Path to the restic executable')
    commands = parser.add_subparsers(dest='command', required=True)
    capture = commands.add_parser('capture', help='Snapshot an isolated recovery tree')
    capture.add_argument('source', type=Path)
    restore = commands.add_parser('restore', help='Verify a snapshot into a new directory')
    restore.add_argument('snapshot')
    restore.add_argument('destination', type=Path)
    args = parser.parse_args()

    repository = args.repository.resolve()
    if not (repository / 'config').is_file():
        parser.error('Initialize the separate pilot repository with restic init first.')
    command = [args.restic, '--repo', str(repository), '--no-cache']
    if args.command == 'capture':
        source = args.source.resolve()
        if (not (source / 'System_Recovery' / 'private' / 'auth.json').is_file()
                or not separate(source, repository)):
            parser.error('Use a staged Transtrade recovery tree separate from the repository.')
        start = time.monotonic()
        result = subprocess.run(
            command + ['backup', '--json', '--host', 'transtrade-office-pilot',
                       '--tag', 'transtrade-office-pilot', str(source)],
            check=True, text=True, stdout=subprocess.PIPE,
        )
        messages = [json.loads(line) for line in result.stdout.splitlines() if line]
        summary = next(message for message in reversed(messages)
                       if message.get('message_type') == 'summary')
        keys = ('snapshot_id', 'total_files_processed', 'files_new', 'files_changed',
                'files_unmodified', 'total_bytes_processed', 'data_added', 'data_added_packed')
        metrics = {key: summary[key] for key in keys if key in summary}
        metrics['elapsed_seconds'] = round(time.monotonic() - start, 3)
        print(json.dumps(metrics))
    else:
        destination = args.destination.resolve()
        if not re.fullmatch(r'[a-f0-9]{8,64}', args.snapshot):
            parser.error('Supply the exact snapshot ID from the capture summary.')
        if destination.exists() or not separate(destination, repository):
            parser.error('Restore requires a new path outside the pilot repository.')
        destination.mkdir(mode=0o700)
        subprocess.run(
            command + ['restore', args.snapshot, '--target', str(destination), '--verify'],
            check=True,
        )


if __name__ == '__main__':
    main()
