#!/usr/bin/env python3
"""Tests for the choice of mod_vimipad: only a commit that is new enough gets through."""
import pathlib
import sys
import unittest

sys.path.insert(0, str(pathlib.Path(__file__).parent))
import core_ready  # noqa: E402

OLD, NEW, TAG = 'a' * 40, 'b' * 40, 'c' * 40


class CoreReadyTest(unittest.TestCase):

    def setUp(self):
        self.now = 0
        self.asked = 0
        self.pushed = 0
        self.builds = {OLD: 2026010100, NEW: 2026020200, TAG: 2026010100}

    def listing(self, repo, ref):
        self.asked += 1
        if ref == 'v1':
            return f'{OLD}\trefs/tags/v1\n{TAG}\trefs/tags/v1^{{}}\n{NEW}\trefs/heads/v1\n'
        return f'{NEW if self.now >= self.pushed else OLD}\trefs/heads/development\n' if ref == 'development' else ''

    def sleep(self, seconds):
        self.now += seconds

    def ready(self, ref, build, wait=600):
        return core_ready.ready(
            'x/y', ref, build, wait, self.listing,
            lambda repo, commit: f'<?php\n$plugin->version      = {self.builds[commit]};\n', self.sleep, lambda: self.now)

    def test_new_enough(self):
        self.assertEqual(self.ready('development', 2026020200), NEW)
        self.assertEqual(self.asked, 1)

    def test_branch_that_catches_up(self):
        self.pushed = 100
        self.assertEqual(self.ready('development', 2026020200), NEW)
        self.assertGreaterEqual(self.now, 100)

    def test_branch_that_stays_behind(self):
        self.pushed = 10 ** 9
        with self.assertRaisesRegex(LookupError, 'needs mod_vimipad 2026020200, but development .* has 2026010100'):
            self.ready('development', 2026020200)
        self.assertGreaterEqual(self.now, 600)

    def test_tag_and_commit_are_asked_once(self):
        self.assertEqual(self.ready('v1', 2026010100), TAG)
        for ref in ('v1', OLD):
            with self.assertRaises(LookupError):
                self.ready(ref, 2026020200)
        self.assertEqual(self.now, 0)

    def test_unknown_ref(self):
        with self.assertRaisesRegex(LookupError, 'neither'):
            self.ready('nothing', 2026010100)

    def test_this_plugin_names_a_build(self):
        text = (core_ready.ROOT / 'version.php').read_text(encoding='utf-8')
        self.assertGreater(core_ready.needed(text), 2026010100)
        with self.assertRaises(ValueError):
            core_ready.needed('<?php')
        with self.assertRaises(ValueError):
            core_ready.declared('<?php')


if __name__ == '__main__':
    unittest.main()
