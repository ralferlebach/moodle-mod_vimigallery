<?php
// This file is part of Moodle - http://moodle.org/
//
// Moodle is free software: you can redistribute it and/or modify
// it under the terms of the GNU General Public License as published by
// the Free Software Foundation, either version 3 of the License, or
// (at your option) any later version.
//
// Moodle is distributed in the hope that it will be useful,
// but WITHOUT ANY WARRANTY; without even the implied warranty of
// MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.  See the
// GNU General Public License for more details.
//
// You should have received a copy of the GNU General Public License
// along with Moodle.  If not, see <http://www.gnu.org/licenses/>.

namespace mod_vimigallery;

/**
 * The steps from older versions.
 *
 * @package    mod_vimigallery
 * @copyright  2026 Ralf Erlebach
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers     ::xmldb_vimigallery_upgrade
 * @covers     ::vimigallery_upgrade_learnerwork
 * @covers     ::vimigallery_is_learnerwork
 */
final class upgrade_test extends \advanced_testcase {
    /**
     * Upgrade as if an older version were installed.
     *
     * @param int $from That version.
     */
    private function upgrade(int $from): void {
        global $CFG;
        require_once($CFG->libdir . '/upgradelib.php');
        require_once($CFG->dirroot . '/mod/vimigallery/db/upgrade.php');
        set_config('version', $from, 'mod_vimigallery');
        $this->assertTrue(xmldb_vimigallery_upgrade($from));
    }

    /**
     * Every step can run on tables that have what it adds, and changes no stored map.
     */
    public function test_all_steps(): void {
        global $DB;
        $this->resetAfterTest();
        $gallery = $this->getDataGenerator()->create_module('vimigallery', [
            'course' => $this->getDataGenerator()->create_course()->id,
        ]);
        $DB->insert_record('vimigallery_item', (object) [
            'galleryid' => $gallery->id, 'sortorder' => 0, 'visible' => 1, 'sourcetype' => 'upload', 'profile' => 'mindmap',
            'mapjson' => '{}', 'authorname' => 'A', 'contenthash' => 'x', 'timecreated' => 1, 'sourcekey' => 'qt1',
        ]);
        $read = fn(): array => [$DB->get_records('vimigallery'), $DB->get_records('vimigallery_item')];
        $DB->set_field('vimigallery_item', 'learnerwork', 0);
        $before = $read();
        $this->upgrade(2026080100);
        $this->assertEquals($before, $read());
        $this->assertEmpty($DB->get_manager()->check_database_schema(
            $DB->get_manager()->get_install_xml_schema(),
            ['extratables' => false]
        ));
    }

    /**
     * Copies of model solutions belong to a question from now on, not to one version of
     * it. One whose question is unknown stays as it is.
     */
    public function test_identity_of_model_solutions(): void {
        global $DB;
        $this->resetAfterTest();
        $gallery = $DB->insert_record('vimigallery', (object) ['course' => 1, 'name' => 'X', 'sourcetype' => 'qtype']);
        $DB->insert_record('question_versions', (object) [
            'questionbankentryid' => 77, 'version' => 1, 'questionid' => 4711, 'status' => 'ready',
        ]);
        $ids = [];
        foreach (['qt4711', 'qt4712', 'qa4711_1'] as $key) {
            $ids[$key] = $DB->insert_record('vimigallery_item', (object) [
                'galleryid' => $gallery, 'sortorder' => 0, 'visible' => 1, 'sourcetype' => 'qtype', 'profile' => 'mindmap',
                'mapjson' => '{}', 'authorname' => '', 'contenthash' => 'x', 'timecreated' => 1, 'sourcekey' => $key,
            ]);
        }
        $this->upgrade(2026122400);
        $keys = $DB->get_records_menu('vimigallery_item', ['galleryid' => $gallery], '', 'id, sourcekey');
        $this->assertSame(['qe77', 'qt4712', 'qa4711_1'], array_map(fn(int $id): string => $keys[$id], array_values($ids)));
    }

    /**
     * Whose work the maps are that were stored before that was recorded.
     */
    public function test_whose_work_old_copies_are(): void {
        global $DB;
        $this->resetAfterTest();
        $ids = [];
        $expected = [];
        foreach (
            [
                // The setting of the gallery, then kind and key of the map, owner, contributors, and if it is learners' work.
                ['reference', 'upload', 'upload:a.json', null, 0, 0], ['reference', 'upload', null, null, 0, 0],
                ['reference', 'vimipad', 'vp0', null, 0, 0], ['reference', 'vimipad', null, null, 0, 0],
                ['reference', 'qtype', 'qe5', null, 0, 0], ['submissions', 'qtype', 'qt5', null, 0, 0],
                ['submissions', 'vimipad', 'vp7', 3, 0, 1], ['submissions', 'vimipad', 'vp7', null, 2, 1],
                // Everybody linked to these has been forgotten.
                ['submissions', 'vimipad', 'vp7', null, 0, 1], ['working', 'vimipad', 'vpw7', null, 0, 1],
                ['submissions', 'qtype', 'qa7_1', null, 0, 1], ['reference', 'datafield', 'df7', null, 0, 1],
                // These were restored without their original, or are older than the keys.
                ['submissions', 'vimipad', 'vp0', null, 0, 1], ['submissions', 'vimipad', null, null, 0, 1],
                // The setting has changed since, but not the people.
                ['reference', 'vimipad', 'vp0', null, 2, 1], ['reference', 'vimipad', 'vp0', 3, 0, 1],
                ['reference', 'vimipad', 'vpw0', null, 0, 1],
            ] as [$mode, $type, $key, $owner, $contributors, $learnerwork]
        ) {
            $gallery = $DB->insert_record('vimigallery', (object) [
                'course' => 1, 'name' => 'X', 'sourcetype' => $type, 'sourcemode' => $mode,
            ]);
            $id = $DB->insert_record('vimigallery_item', (object) [
                'galleryid' => $gallery, 'sourcetype' => $type, 'sourcekey' => $key, 'sourceuserid' => $owner,
                'mapjson' => '{}', 'authorname' => '',
            ]);
            for ($i = 1; $i <= $contributors; $i++) {
                $DB->insert_record('vimigallery_item_user', (object) ['itemid' => $id, 'userid' => $i]);
            }
            $expected[$id] = $learnerwork;
        }
        $this->upgrade(2026122502);
        $this->assertEquals($expected, $DB->get_records_menu('vimigallery_item', null, 'id', 'id, learnerwork'));
    }

    /**
     * From the first version, which had neither sources nor comments: the tables end as
     * those of a new installation, and the maps are kept.
     */
    public function test_from_the_first_version(): void {
        global $CFG, $DB;
        require_once($CFG->libdir . '/upgradelib.php');
        require_once($CFG->dirroot . '/mod/vimigallery/db/upgrade.php');
        $this->resetAfterTest();
        // Some databases end a transaction with every change of a table.
        $this->preventResetByRollback();
        $manager = $DB->get_manager();
        $later = [
            'vimigallery' => ['sourcetype', 'sourcecmid', 'sourcefieldid', 'freshness', 'sourcemode', 'allowcomments',
                'completioncommentsmin', 'enablecompare'],
            'vimigallery_item' => ['contenthash', 'sourceuserid', 'sourcekey', 'questionslot', 'questionversion', 'learnerwork'],
        ];
        $ids = [];
        try {
            foreach ($later as $table => $fields) {
                foreach ($fields as $field) {
                    $manager->drop_field(new \xmldb_table($table), new \xmldb_field($field));
                }
            }
            foreach (['vimigallery_comment', 'vimigallery_item_user'] as $table) {
                $manager->drop_table(new \xmldb_table($table));
            }
            $DB->reset_caches();
            $ids['gallery'] = $DB->insert_record('vimigallery', (object) ['course' => 1, 'name' => 'Old', 'intro' => '']);
            $ids['map'] = $DB->insert_record('vimigallery_item', (object) [
                'galleryid' => $ids['gallery'], 'sortorder' => 0, 'visible' => 1, 'sourcetype' => 'upload',
                'profile' => 'mindmap', 'mapjson' => '{"nodes":[]}', 'authorname' => 'A', 'timecreated' => 1,
            ]);
        } finally {
            // Whatever goes wrong above, the tables have to be whole again afterwards.
            $this->upgrade(2026080100);
            $DB->reset_caches();
        }
        $this->assertEmpty($manager->check_database_schema($manager->get_install_xml_schema(), ['extratables' => false]));
        $gallery = $DB->get_record('vimigallery', ['id' => $ids['gallery']], '*', MUST_EXIST);
        $this->assertEquals(['upload', 'live', 0, 0], [
            $gallery->sourcetype, $gallery->freshness, $gallery->allowcomments, $gallery->enablecompare,
        ]);
        $map = $DB->get_record('vimigallery_item', ['id' => $ids['map']], '*', MUST_EXIST);
        $this->assertSame(['{"nodes":[]}', sha1('{"nodes":[]}'), null], [$map->mapjson, $map->contenthash, $map->sourcekey]);
    }
}
