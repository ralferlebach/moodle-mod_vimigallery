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

use backup;
use backup_controller;
use backup_setting;
use restore_controller;
use restore_dbops;

/**
 * Backup and restore roundtrip for mod_vimigallery.
 *
 * @package    mod_vimigallery
 * @copyright  2026 Ralf Erlebach
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers     \backup_vimigallery_activity_structure_step
 * @covers     \restore_vimigallery_activity_structure_step
 * @covers     \backup_vimigallery_activity_task
 * @covers     \restore_vimigallery_activity_task
 */
final class backup_restore_test extends \advanced_testcase {
    /**
     * A gallery's settings, items and comments survive a course backup/restore.
     *
     * @return void
     */
    public function test_roundtrip_with_comments(): void {
        global $DB;
        $this->resetAfterTest();
        $this->setAdminUser();

        // Source course with a fully configured gallery.
        $course = $this->getDataGenerator()->create_course(['enablecompletion' => 1]);
        $module = $this->getDataGenerator()->create_module('vimigallery', [
            'course' => $course->id,
            'allowcomments' => 1,
            'enablecompare' => 1,
            'completioncommentsmin' => 2,
        ]);
        $cm = get_coursemodule_from_instance('vimigallery', $module->id);
        $mapjson = '{"profile":"conceptmap","nodes":[],"relations":[]}';
        $itemid = (int) $DB->insert_record('vimigallery_item', (object) [
            'galleryid' => $module->id,
            'sortorder' => 0,
            'visible' => 1,
            'sourcetype' => 'upload',
            'profile' => 'conceptmap',
            'mapjson' => $mapjson,
            'authorname' => 'Alice',
            'contenthash' => sha1($mapjson),
            'timecreated' => time(),
        ]);
        $student = $this->getDataGenerator()->create_and_enrol($course, 'student');
        local\comment_service::post($cm, $itemid, (int) $student->id, 'Great map');

        $newcourseid = $this->roundtrip($course);

        // The restored gallery keeps its settings.
        $restored = $DB->get_record('vimigallery', ['course' => $newcourseid], '*', MUST_EXIST);
        $this->assertEquals(1, $restored->allowcomments);
        $this->assertEquals(1, $restored->enablecompare);
        $this->assertEquals(2, $restored->completioncommentsmin);

        // The item is restored with its content hash.
        $items = $DB->get_records('vimigallery_item', ['galleryid' => $restored->id]);
        $this->assertCount(1, $items);
        $restoreditem = reset($items);
        $this->assertSame(sha1($mapjson), $restoreditem->contenthash);
        $this->assertSame('Alice', $restoreditem->authorname);

        // The comment is restored, linked to the new item and the same user.
        $comments = $DB->get_records('vimigallery_comment', ['galleryid' => $restored->id]);
        $this->assertCount(1, $comments);
        $restoredcomment = reset($comments);
        $this->assertSame('Great map', $restoredcomment->content);
        $this->assertEquals((int) $restoreditem->id, (int) $restoredcomment->itemid);
        $this->assertEquals((int) $student->id, (int) $restoredcomment->userid);
    }

    /**
     * Back up a course with user data and restore it as a new course.
     *
     * @param \stdClass $course The course.
     * @param string $without An activity to leave out, as name and course module id: data_12.
     * @return int The new course id.
     */
    private function roundtrip(\stdClass $course, string $without = ''): int {
        global $CFG, $USER;
        require_once($CFG->dirroot . '/backup/util/includes/backup_includes.php');
        require_once($CFG->dirroot . '/backup/util/includes/restore_includes.php');
        $CFG->backup_file_logger_level = backup::LOG_NONE;

        // Backup the course with user data.
        $bc = new backup_controller(
            backup::TYPE_1COURSE,
            $course->id,
            backup::FORMAT_MOODLE,
            backup::INTERACTIVE_NO,
            backup::MODE_IMPORT,
            $USER->id
        );
        $bc->get_plan()->get_setting('users')->set_status(backup_setting::NOT_LOCKED);
        $bc->get_plan()->get_setting('users')->set_value(true);
        if ($without !== '') {
            $setting = $bc->get_plan()->get_setting($without . '_included');
            $setting->set_status(backup_setting::NOT_LOCKED);
            $setting->set_value(false);
        }
        $backupid = $bc->get_backupid();
        $bc->execute_plan();
        $bc->destroy();

        // Restore into a fresh course.
        $newcourseid = restore_dbops::create_new_course(
            'Restored',
            'restored_' . uniqid(),
            $course->category
        );
        $rc = new restore_controller(
            $backupid,
            $newcourseid,
            backup::INTERACTIVE_NO,
            backup::MODE_GENERAL,
            $USER->id,
            backup::TARGET_NEW_COURSE
        );
        $rc->get_plan()->get_setting('users')->set_status(backup_setting::NOT_LOCKED);
        $rc->get_plan()->get_setting('users')->set_value(true);
        $this->assertTrue($rc->execute_precheck());
        $rc->execute_plan();
        $rc->destroy();
        return (int) $newcourseid;
    }

    /**
     * A stored working state follows its map into the new course, with everybody
     * who worked on it, and stays closed to other groups there. Without the
     * activity nobody can open it.
     */
    public function test_working_copies_after_a_restore(): void {
        global $DB;
        $this->resetAfterTest();
        $this->setAdminUser();
        $gen = $this->getDataGenerator();
        $course = $gen->create_course();
        $pad = $gen->create_module('vimipad', [
            'course' => $course->id, 'collaborationmode' => 1, 'groupmode' => SEPARATEGROUPS,
        ]);
        $students = [];
        foreach (['A', 'B'] as $name) {
            $students[$name] = $gen->create_and_enrol($course, 'student');
            $group = $gen->create_group(['courseid' => $course->id, 'name' => 'Group ' . $name]);
            $gen->create_group_member(['groupid' => $group->id, 'userid' => $students[$name]->id]);
            $wsid = $DB->insert_record('vimipad_workspace', (object) [
                'vimipadid' => $pad->id, 'groupid' => $group->id, 'currentrevision' => 1, 'locked' => 0,
                'timecreated' => time(), 'timemodified' => time(),
            ]);
            $DB->insert_record('vimipad_node', (object) [
                'workspaceid' => $wsid, 'stableid' => 'node_' . $name, 'type' => 'concept', 'label' => 'Of ' . $name,
                'contentformat' => 1, 'createdby' => $students[$name]->id, 'modifiedby' => $students[$name]->id,
                'deleted' => 0, 'timecreated' => time(), 'timemodified' => time(),
            ]);
            $DB->insert_record('vimipad_operation', (object) [
                'workspaceid' => $wsid, 'revision' => 1, 'operationtype' => 'node_create', 'userid' => $students[$name]->id,
                'payloadjson' => json_encode(['stableid' => 'node_' . $name, 'type' => 'concept', 'label' => 'Of ' . $name]),
                'timecreated' => time(),
            ]);
        }
        $gen->create_module('vimigallery', [
            'course' => $course->id, 'sourcetype' => 'vimipad', 'vimipadsource' => $pad->cmid,
            'sourcemode' => 'working', 'freshness' => 'static', 'showauthors' => 1,
        ]);

        $newcourseid = $this->roundtrip($course);

        $gallery = $DB->get_record('vimigallery', ['course' => $newcourseid], '*', MUST_EXIST);
        $newpad = $DB->get_record('vimipad', ['course' => $newcourseid], '*', MUST_EXIST);
        $items = $DB->get_records('vimigallery_item', ['galleryid' => $gallery->id], 'sortorder');
        $this->assertCount(2, $items);
        $keys = array_map(fn($id) => 'vpw' . $id, $DB->get_fieldset_select('vimipad_workspace', 'id', 'vimipadid = ?', [
            $newpad->id,
        ]));
        $this->assertEqualsCanonicalizing($keys, array_column($items, 'sourcekey'));
        foreach (array_values($items) as $i => $item) {
            $this->assertEquals(
                [array_values($students)[$i]->id],
                $DB->get_fieldset_select('vimigallery_item_user', 'userid', 'itemid = ?', [$item->id])
            );
        }

        // Who takes part in the new course is that course's business.
        enrol_get_plugin('manual')->add_instance(get_course($newcourseid));
        foreach ($students as $name => $student) {
            $gen->enrol_user($student->id, $newcourseid, 'student');
            $groupid = groups_get_group_by_name($newcourseid, 'Group ' . $name);
            $this->assertTrue(groups_add_member($groupid, $student->id));
        }
        $cm = get_coursemodule_from_instance('vimigallery', $gallery->id);
        $seen = function (\stdClass $user) use ($newcourseid, $cm): array {
            $this->setUser($user);
            $page = new output\gallery(get_fast_modinfo($newcourseid)->get_cm($cm->id));
            return array_column($page->get_items(), 'authorname');
        };
        $this->assertSame(['Group A'], $seen($students['A']));
        $this->assertSame(['Group B'], $seen($students['B']));

        $this->delete_activity(get_course($newpad->course), (int) get_coursemodule_from_instance('vimipad', $newpad->id)->id);
        $this->assertSame([], $seen(get_admin()));
    }

    /**
     * A gallery whose source did not travel becomes one without a source. It must not
     * read whatever activity has the old number in the new place.
     */
    public function test_source_left_behind(): void {
        global $DB;
        $this->resetAfterTest();
        $this->setAdminUser();
        $gen = $this->getDataGenerator();
        $course = $gen->create_course();
        $data = $gen->create_module('data', ['course' => $course->id]);
        $fieldid = $DB->insert_record('data_fields', (object) [
            'dataid' => $data->id, 'type' => 'vimipad', 'name' => 'Map', 'description' => '',
        ]);
        $gen->create_module('vimigallery', [
            'course' => $course->id, 'sourcetype' => 'datafield', 'datafieldsource' => $data->cmid . ':' . $fieldid,
        ]);
        $read = fn(int $courseid): array => (array) $DB->get_record(
            'vimigallery',
            ['course' => $courseid],
            'sourcetype, sourcecmid, sourcefieldid',
            MUST_EXIST
        );

        $newcourseid = $this->roundtrip($course);
        $copy = $DB->get_record('data', ['course' => $newcourseid], '*', MUST_EXIST);
        $this->assertEquals([
            'sourcetype' => 'datafield',
            'sourcecmid' => get_coursemodule_from_instance('data', $copy->id)->id,
            'sourcefieldid' => $DB->get_field('data_fields', 'id', ['dataid' => $copy->id]),
        ], $read($newcourseid));

        $nothing = ['sourcetype' => 'upload', 'sourcecmid' => 0, 'sourcefieldid' => 0];
        $this->assertEquals($nothing, $read($this->roundtrip($course, 'data_' . $data->cmid)));

        // The activity is there, the field is not.
        $DB->delete_records('data_fields', ['id' => $fieldid]);
        $this->assertEquals($nothing, $read($this->roundtrip($course)));
    }

    /**
     * Deletes an activity the way the running Moodle version wants it.
     *
     * @param \stdClass $course The course.
     * @param int $cmid The course module.
     */
    private function delete_activity(\stdClass $course, int $cmid): void {
        if (method_exists(\core_courseformat\local\cmactions::class, 'delete')) {
            // Since Moodle 5.2.
            \core_courseformat\formatactions::cm($course)->delete($cmid);
        } else {
            course_delete_module($cmid);
        }
    }
}
