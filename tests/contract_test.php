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

// This walks through all of the plugin, not through one class. Naming classes
// would leave the declarations of the others out of the coverage figures.
// phpcs:disable moodle.PHPUnit.TestCaseCovers

use core_external\external_api;

/**
 * What the plugin declares to Moodle holds: services, privacy, features, backup.
 *
 * Every web service function is called the way the browser does, by somebody who may
 * and by everybody who may not. A function added later fails here until it is in the
 * list, and so cannot ship without either.
 *
 * @package    mod_vimigallery
 * @copyright  2026 Ralf Erlebach
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class contract_test extends \advanced_testcase {
    /** @var \stdClass The gallery. */
    private \stdClass $gallery;

    /** @var \stdClass[] People by role in this test. */
    private array $people = [];

    /** @var int[] The two maps. */
    private array $items = [];

    /**
     * A gallery with two maps.
     */
    private function prepare(): void {
        global $DB;
        $this->resetAfterTest();
        $this->preventResetByRollback();
        $generator = $this->getDataGenerator();
        $course = $generator->create_course();
        $this->gallery = $generator->create_module('vimigallery', ['course' => $course->id, 'allowcomments' => 1]);
        foreach (['Cat', 'Dog'] as $i => $label) {
            $this->items[$i] = (int) $DB->insert_record('vimigallery_item', (object) [
                'galleryid' => $this->gallery->id, 'sortorder' => $i, 'visible' => 1, 'sourcetype' => 'upload',
                'profile' => 'conceptmap', 'authorname' => '', 'contenthash' => $label, 'timecreated' => 1,
                'mapjson' => json_encode(['nodes' => [['stableid' => 'n1', 'label' => $label]], 'relations' => []]),
            ]);
        }
        $this->people = [
            'learner' => $generator->create_and_enrol($course, 'student'),
            'teacher' => $generator->create_and_enrol($course, 'editingteacher'),
            'suspended' => $generator->create_and_enrol($course, 'student', null, 'manual', 0, 0, ENROL_USER_SUSPENDED),
            'stranger' => $generator->create_user(),
        ];
    }

    /**
     * All functions: who may, whether it only reads, and arguments besides the gallery.
     *
     * @return array[]
     */
    private function functions(): array {
        return [
            'get_item' => ['learner', true, ['itemid' => $this->items[1] ?? 0]],
            'post_comment' => ['learner', false, ['itemid' => $this->items[1] ?? 0, 'content' => 'Nice']],
            'reorder' => ['teacher', false, ['itemids' => array_reverse($this->items)]],
        ];
    }

    /**
     * Call a function the way the browser does.
     *
     * @param string $function The name without the component.
     * @param array $args Arguments besides the gallery.
     * @return array The data, or the exception as Moodle hands it out.
     */
    private function call(string $function, array $args): array {
        $_POST['sesskey'] = sesskey();
        return external_api::call_external_function(
            'mod_vimigallery_' . $function,
            $args + ['cmid' => $this->gallery->cmid],
            true
        );
    }

    /**
     * Everything the plugin has stored, to notice any change.
     *
     * @return string
     */
    private function stored(): string {
        global $DB;
        $state = [];
        foreach ($DB->get_tables(false) as $table) {
            if (str_starts_with($table, 'vimigallery')) {
                $state[$table] = $DB->get_records($table, null, 'id');
            }
        }
        return json_encode($state);
    }

    /**
     * Every declared function exists, does what it declares, and is in the list above.
     */
    public function test_every_service_is_declared_as_it_is(): void {
        global $CFG;
        $functions = [];
        include($CFG->dirroot . '/mod/vimigallery/db/services.php');
        $known = $this->functions();
        $this->assertCount(count($known), $functions);
        foreach ($functions as $name => $function) {
            [, $readonly] = $known[substr($name, strlen('mod_vimigallery_'))];
            $method = new \ReflectionMethod($function['classname'], $function['methodname']);
            $this->assertSame(
                array_keys($function['classname']::execute_parameters()->keys),
                array_map(static fn(\ReflectionParameter $p): string => $p->getName(), $method->getParameters()),
                $name
            );
            $this->assertTrue($function['ajax'], $name);
            $this->assertSame($readonly ? 'read' : 'write', $function['type'], $name);
            foreach (array_map('trim', explode(',', $function['capabilities'])) as $capability) {
                $this->assertNotNull(get_capability_info($capability), $name);
            }
        }
    }

    /**
     * Who may gets an answer that fits its declaration; what only reads changes nothing.
     */
    public function test_who_may_does(): void {
        $this->prepare();
        foreach ($this->functions() as $function => [$who, $readonly, $args]) {
            $this->setUser($this->people[$who]);
            $before = $this->stored();
            $reply = $this->call($function, $args);
            $this->assertFalse($reply['error'], $function . ': ' . json_encode($reply['exception'] ?? null));
            $this->assertSame($readonly, $before === $this->stored(), $function);
        }
    }

    /**
     * Nobody else gets an answer or changes anything, and a map answers to its own
     * gallery only.
     */
    public function test_nobody_else_gets_in(): void {
        $this->prepare();
        foreach (['learner', 'suspended', 'stranger', 'guest', 'nobody'] as $who) {
            match ($who) {
                'guest' => $this->setGuestUser(),
                'nobody' => $this->setUser(0),
                default => $this->setUser($this->people[$who]),
            };
            foreach ($this->functions() as $function => [$may, , $args]) {
                if ($may === $who) {
                    continue;
                }
                $before = $this->stored();
                $reply = $this->call($function, $args);
                $this->assertTrue($reply['error'], "$who: $function");
                $this->assertStringNotContainsString('Dog', json_encode($reply), "$who: $function");
                $this->assertSame($before, $this->stored(), "$who: $function");
            }
        }
        $calls = $this->functions();
        $this->prepare();
        foreach (['get_item', 'post_comment'] as $function) {
            $this->setUser($this->people['learner']);
            $before = $this->stored();
            $this->assertTrue($this->call($function, $calls[$function][2])['error'], $function);
            $this->assertSame($before, $this->stored(), $function);
        }
    }

    /**
     * The privacy declaration names what the tables hold, in words that exist.
     */
    public function test_privacy_declaration(): void {
        global $DB;
        $collection = privacy\provider::get_metadata(new \core_privacy\local\metadata\collection('mod_vimigallery'));
        $tables = [];
        foreach ($collection->get_collection() as $type) {
            $tables[] = $type->get_name();
            foreach ([$type->get_summary(), ...array_values($type->get_privacy_fields())] as $string) {
                $this->assertTrue(get_string_manager()->string_exists($string, 'mod_vimigallery'), $string);
            }
            $this->assertSame([], array_diff(
                array_keys($type->get_privacy_fields()),
                array_keys($DB->get_columns($type->get_name()))
            ));
        }
        // Every table that points at a person is among them.
        foreach ($DB->get_tables(false) as $table) {
            if (str_starts_with($table, 'vimigallery')) {
                $personal = array_intersect(['userid', 'sourceuserid'], array_keys($DB->get_columns($table)));
                $this->assertSame($personal !== [], in_array($table, $tables, true), $table);
            }
        }
    }

    /**
     * What the activity can do, and that deleting it twice does no harm.
     */
    public function test_features(): void {
        global $CFG;
        require_once($CFG->dirroot . '/mod/vimigallery/lib.php');
        $features = [
            FEATURE_MOD_INTRO => true, FEATURE_SHOW_DESCRIPTION => true, FEATURE_BACKUP_MOODLE2 => true,
            FEATURE_COMPLETION_HAS_RULES => true, FEATURE_GRADE_HAS_GRADE => false, FEATURE_COMPLETION_TRACKS_VIEWS => false,
            FEATURE_MOD_PURPOSE => MOD_PURPOSE_CONTENT, 'time travel' => null,
        ];
        foreach ($features as $feature => $expected) {
            $this->assertSame($expected, vimigallery_supports($feature), $feature);
        }
        $this->prepare();
        $this->assertTrue(vimigallery_delete_instance($this->gallery->id));
        $this->assertStringNotContainsString('Dog', $this->stored());
        $this->assertTrue(vimigallery_delete_instance($this->gallery->id));
        $this->assertFalse(vimigallery_source_selection_is_valid((object) ['sourcetype' => 'magic']));
    }

    /**
     * A backup without persons keeps what the teacher uploaded and leaves out copies of
     * learners' work.
     */
    public function test_backup_without_persons(): void {
        global $CFG, $DB, $USER;
        require_once($CFG->dirroot . '/backup/util/includes/backup_includes.php');
        require_once($CFG->dirroot . '/backup/util/includes/restore_includes.php');
        $this->prepare();
        $this->setAdminUser();
        $DB->update_record('vimigallery_item', (object) [
            'id' => $this->items[1], 'sourcetype' => 'vimipad', 'sourceuserid' => $this->people['learner']->id,
        ]);
        $CFG->backup_file_logger_level = \backup::LOG_NONE;
        $backup = new \backup_controller(
            \backup::TYPE_1ACTIVITY,
            $this->gallery->cmid,
            \backup::FORMAT_MOODLE,
            \backup::INTERACTIVE_NO,
            \backup::MODE_IMPORT,
            $USER->id
        );
        $backup->get_plan()->get_setting('users')->set_status(\backup_setting::NOT_LOCKED);
        $backup->get_plan()->get_setting('users')->set_value(false);
        $id = $backup->get_backupid();
        $backup->execute_plan();
        $backup->destroy();
        $restore = new \restore_controller(
            $id,
            $this->gallery->course,
            \backup::INTERACTIVE_NO,
            \backup::MODE_IMPORT,
            $USER->id,
            \backup::TARGET_CURRENT_ADDING
        );
        $this->assertTrue($restore->execute_precheck());
        $restore->execute_plan();
        $restore->destroy();
        $new = $DB->get_field_select('vimigallery', 'id', 'id <> ?', [$this->gallery->id], MUST_EXIST);
        $copies = $DB->get_records('vimigallery_item', ['galleryid' => $new]);
        $this->assertCount(1, $copies);
        $this->assertStringContainsString('Cat', reset($copies)->mapjson);
    }
}
