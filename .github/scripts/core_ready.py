#!/usr/bin/env python3
"""Resolve mod_vimipad to one commit that is new enough for this plugin.

    core_ready.py --repo ralferlebach/moodle-mod_vimipad --ref development [--wait 600]

Prints the commit. Every job of a run checks out that commit.

The build this plugin needs is in its version.php. A branch may lag behind for a moment,
when both plugins are pushed one after the other in the wrong order, so a branch is asked
again until --wait seconds are over. Tags and commits do not change and are asked once.
If the commit is still too old, nothing is tested: Moodle would refuse the installation
anyway, only later and without saying which of the two is behind.
"""
import argparse
import os
import pathlib
import re
import subprocess
import sys
import tempfile
import time

ROOT = pathlib.Path(__file__).resolve().parents[2]
COMMIT = re.compile(r'[0-9a-f]{40}')


def needed(text):
    """The build of mod_vimipad a version.php asks for."""
    match = re.search(r"'mod_vimipad'\s*=>\s*(\d{10})", text)
    if not match:
        raise ValueError('version.php names no build of mod_vimipad.')
    return int(match[1])


def declared(text):
    """The build a version.php declares."""
    match = re.search(r'^\$plugin->version\s*=\s*(\d{10})', text, re.M)
    if not match:
        raise ValueError('The version.php of mod_vimipad declares no build.')
    return int(match[1])


def resolve(listing, ref):
    """Commit and kind of a ref, from the lines of git ls-remote."""
    found = {name: commit for commit, name in (row.split('\t') for row in listing.splitlines() if '\t' in row)}
    # An annotated tag lists its commit under the name with ^{}.
    for name, kind in ((f'refs/tags/{ref}^{{}}', 'tag'), (f'refs/tags/{ref}', 'tag'), (f'refs/heads/{ref}', 'branch')):
        if name in found:
            return found[name], kind
    return None, None


def ls_remote(repo, ref):
    names = [f'refs/tags/{ref}^{{}}', f'refs/tags/{ref}', f'refs/heads/{ref}']
    run = subprocess.run(['git', 'ls-remote', f'https://github.com/{repo}.git', *names],
                         capture_output=True, text=True, check=True)
    return run.stdout


def version_at(repo, commit):
    with tempfile.TemporaryDirectory() as folder:
        def git(*arguments):
            return subprocess.run(['git', '-C', folder, *arguments], capture_output=True, text=True, check=True).stdout
        git('init', '--quiet')
        git('fetch', '--quiet', '--depth=1', '--filter=blob:none', f'https://github.com/{repo}.git', commit)
        git('remote', 'add', 'origin', f'https://github.com/{repo}.git')
        git('config', 'extensions.partialClone', 'origin')
        return git('show', f'{commit}:version.php')


def ready(repo, ref, build, wait, listing=ls_remote, version=version_at, sleep=time.sleep, clock=time.monotonic):
    """Returns the commit, or raises LookupError."""
    end = clock() + wait
    while True:
        commit, kind = (ref, 'commit') if COMMIT.fullmatch(ref) else resolve(listing(repo, ref), ref)
        if not commit:
            raise LookupError(f"'{ref}' is neither a tag, a branch nor a commit of {repo}.")
        have = declared(version(repo, commit))
        if have >= build:
            return commit
        if kind != 'branch' or clock() >= end:
            raise LookupError(
                f'This plugin needs mod_vimipad {build}, but {ref} ({commit}) has {have}. Push mod_vimipad first, '
                'then choose "Re-run all jobs": "Re-run failed jobs" keeps the commit found here.')
        print(f'{ref} has {have}, waiting for {build}.', file=sys.stderr, flush=True)
        sleep(30)


def main():
    parser = argparse.ArgumentParser()
    parser.add_argument('--repo', required=True)
    parser.add_argument('--ref', required=True)
    parser.add_argument('--wait', type=int, default=600)
    args = parser.parse_args()
    try:
        commit = ready(args.repo, args.ref, needed((ROOT / 'version.php').read_text(encoding='utf-8')), args.wait)
    except (LookupError, ValueError, OSError, subprocess.CalledProcessError) as error:
        print(f'::error::{error}')
        return 1
    if args.ref == 'main':
        print('::warning::No mod_vimipad release is named (VIMIPAD_RELEASE_REF), so its branch main was taken. '
              'A release of this plugin needs a tagged one.')
    if args.ref == 'development' and os.environ.get('GITHUB_BASE_REF') == 'main':
        print('::notice::This pull request was tested with the development state of mod_vimipad. '
              'Merge mod_vimipad first: the push to main is checked against its main branch.')
    line = f'Qualified against mod_vimipad {args.ref} -> {commit}'
    print(line)
    for variable, text in (('GITHUB_STEP_SUMMARY', line), ('GITHUB_OUTPUT', f'sha={commit}')):
        if os.environ.get(variable):
            with open(os.environ[variable], 'a', encoding='utf-8') as handle:
                handle.write(text + '\n')
    return 0


if __name__ == '__main__':
    sys.exit(main())
