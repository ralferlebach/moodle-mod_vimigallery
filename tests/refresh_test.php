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
namespace mod_vimigallery;

use mod_vimigallery\local\comment_service;
use mod_vimigallery\local\curation;
use mod_vimigallery\source\source_interface;
use mod_vimigallery\source\vimipad_source;

defined('MOODLE_INTERNAL') || die();

global $CFG;
require_once($CFG->dirroot . '/mod/vimigallery/lib.php');

/**
 * Tests for bringing the stored maps of a gallery up to date.
 *
 * @package    mod_vimigallery
 * @copyright  2026 Ralf Erlebach
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers     \vimigallery_rebuild_items
 * @covers     \vimigallery_update_instance
 * @covers     \mod_vimigallery\source\vimipad_source
 * @covers     \mod_vimigallery\source\qtype_source
 * @covers     \mod_vimigallery\source\datafield_source
 */
final class refresh_test extends \advanced_testcase {
    /** @var \stdClass The course. */
    private \stdClass $course;

    /** @var \stdClass The ViMi Pad activity. */
    private \stdClass $pad;

    /** @var \stdClass[] The groups, by name. */
    private array $groups = [];

    /** @var \stdClass[] The maps of the groups, by name. */
    private array $maps = [];

    /**
     * A group activity with the submitted maps of three groups.
     */
    private function prepare(): void {
        $this->resetAfterTest();
        $this->setAdminUser();
        $gen = $this->getDataGenerator();
        $this->course = $gen->create_course();
        $this->pad = $gen->create_module('vimipad', [
            'course' => $this->course->id, 'collaborationmode' => 1, 'groupmode' => SEPARATEGROUPS, 'allowcrossgroupview' => 0,
        ]);
        foreach (['A', 'B', 'C'] as $name) {
            $this->add_group($name);
        }
    }

    /**
     * Add a group with a member, a map and a submission.
     *
     * @param string $name The name.
     */
    private function add_group(string $name): void {
        global $DB;
        $gen = $this->getDataGenerator();
        $this->groups[$name] = $gen->create_group(['courseid' => $this->course->id, 'name' => 'Group ' . $name]);
        $member = $gen->create_and_enrol($this->course, 'student');
        $gen->create_group_member(['groupid' => $this->groups[$name]->id, 'userid' => $member->id]);
        $this->maps[$name] = $gen->get_plugin_generator('mod_vimipad')->create_workspace($this->pad, (int) $member->id, [
            ['stableid' => 'node_00000000000' . strtolower($name), 'label' => 'First of ' . $name],
        ]);
        $DB->update_record('vimipad_workspace', (object) [
            'id' => $this->maps[$name]->id, 'userid' => null, 'groupid' => $this->groups[$name]->id,
        ]);
        $DB->insert_record('vimipad_operation', (object) [
            'workspaceid' => $this->maps[$name]->id, 'revision' => 1, 'operationtype' => 'node_create',
            'payloadjson' => '{}', 'userid' => $member->id, 'timecreated' => time(),
        ]);
        $this->submit($name);
    }

    /**
     * Hand in the map of a group as it is now.
     *
     * @param string $name The group.
     */
    private function submit(string $name): void {
        global $DB;
        $id = (int) $this->maps[$name]->id;
        $snapshot = $DB->insert_record('vimipad_snapshot', (object) [
            'workspaceid' => $id, 'revision' => 1, 'submittedby' => 2, 'status' => 1, 'timecreated' => time(),
            'snapshotjson' => json_encode(\mod_vimipad\api\map::current_value($id, 'conceptmap')),
        ]);
        $DB->set_field('vimipad_workspace', 'submittedsnapshotid', $snapshot, ['id' => $id]);
    }

    /**
     * Change the maps of all groups.
     *
     * @param string $label The new label.
     */
    private function change(string $label): void {
        global $DB;
        foreach ($this->maps as $map) {
            $DB->set_field('vimipad_node', 'label', $label, ['workspaceid' => $map->id]);
        }
    }

    /**
     * Somebody who may arrange the gallery but sees only group A in the activity.
     *
     * @param array $prohibit Further rights to take away.
     * @return \stdClass The user.
     */
    private function assistant(array $prohibit = []): \stdClass {
        $gen = $this->getDataGenerator();
        $roleid = $gen->create_role(['archetype' => 'editingteacher']);
        foreach (['moodle/site:accessallgroups', ...$prohibit] as $capability) {
            assign_capability($capability, CAP_PROHIBIT, $roleid, \context_system::instance(), true);
        }
        $user = $gen->create_user();
        $gen->enrol_user($user->id, $this->course->id, $roleid);
        if ($this->groups !== []) {
            $gen->create_group_member(['groupid' => $this->groups['A']->id, 'userid' => $user->id]);
        }
        return $user;
    }

    /**
     * A stored gallery with comments, a hidden map and an order of its own: C, A, B.
     *
     * @param array $settings Which source.
     * @return \stdClass The gallery.
     */
    private function gallery(array $settings): \stdClass {
        global $DB;
        $gallery = $this->getDataGenerator()->create_module('vimigallery', $settings + [
            'course' => $this->course->id, 'freshness' => 'static', 'allowcomments' => 1, 'showauthors' => 1,
        ]);
        $cm = get_coursemodule_from_id('vimigallery', $gallery->cmid);
        $ids = array_keys($DB->get_records('vimigallery_item', ['galleryid' => $gallery->id], 'sortorder'));
        foreach ($ids as $number => $id) {
            comment_service::post($cm, $id, 2, 'Comment ' . $number);
        }
        if (count($ids) === 3) {
            curation::set_order((int) $gallery->id, [$ids[2], $ids[0], $ids[1]]);
            curation::set_visible((int) $gallery->id, $ids[1], false);
        }
        return $gallery;
    }

    /**
     * Everything stored about the items of a gallery, by their name.
     *
     * @param \stdClass $gallery The gallery.
     * @return array
     */
    private function stored(\stdClass $gallery): array {
        global $DB;
        $stored = [];
        foreach ($DB->get_records('vimigallery_item', ['galleryid' => $gallery->id], 'sortorder') as $item) {
            $stored[$item->authorname] = [
                'item' => $item,
                'comments' => $DB->get_records('vimigallery_comment', ['itemid' => $item->id], 'id'),
                'contributors' => $DB->get_fieldset_select(
                    'vimigallery_item_user',
                    'userid',
                    'itemid = ? ORDER BY userid',
                    [$item->id]
                ),
            ];
        }
        $this->assertSame($DB->count_records('vimigallery_item', ['galleryid' => $gallery->id]), count($stored));
        return $stored;
    }

    /**
     * Refresh as somebody.
     *
     * @param \stdClass $gallery The gallery.
     * @param \stdClass $user The person who presses the button.
     * @return int The number of maps the refresh left alone.
     */
    private function refresh(\stdClass $gallery, \stdClass $user): int {
        $this->setUser($user);
        $kept = vimigallery_rebuild_items($gallery->id, \context_module::instance($gallery->cmid));
        $this->setAdminUser();
        return $kept;
    }

    /**
     * The ways to store the maps of an activity.
     *
     * @return array[]
     */
    public static function mode_provider(): array {
        return ['current maps' => ['working'], 'submissions' => ['submissions']];
    }

    /**
     * What the teacher arranged survives a refresh: order, hidden maps, comments.
     *
     * @dataProvider mode_provider
     * @param string $mode The source mode.
     */
    public function test_arrangement_survives(string $mode): void {
        $this->prepare();
        $gallery = $this->gallery(['sourcetype' => 'vimipad', 'vimipadsource' => $this->pad->cmid, 'sourcemode' => $mode]);
        $before = $this->stored($gallery);
        $this->assertSame(['Group C', 'Group A', 'Group B'], array_keys($before));
        $this->assertCount(1, $before['Group B']['comments']);
        $this->add_group('D');
        if ($mode === 'working') {
            $this->change('Changed');
        }

        $this->assertSame(0, $this->refresh($gallery, get_admin()));
        $after = $this->stored($gallery);
        $this->assertSame(['Group C', 'Group A', 'Group B', 'Group D'], array_keys($after));
        foreach ($before as $name => $was) {
            $this->assertEquals($was['comments'], $after[$name]['comments']);
            $this->assertSame($was['contributors'], $after[$name]['contributors']);
            $this->assertSame($was['item']->visible, $after[$name]['item']->visible);
            $this->assertSame($mode === 'working', str_contains($after[$name]['item']->mapjson, 'Changed'));
            $this->assertSame(sha1($after[$name]['item']->mapjson), $after[$name]['item']->contenthash);
        }
        $this->assertSame('1', $after['Group D']['item']->visible);
    }

    /**
     * Somebody who sees only group A brings group A up to date. The other maps, their
     * comments, places and contributors stay exactly as they are, and nothing of them
     * is shown to that person.
     *
     * @dataProvider mode_provider
     * @param string $mode The source mode.
     */
    public function test_partial_view_keeps_the_rest(string $mode): void {
        global $DB;
        $this->prepare();
        $gallery = $this->gallery(['sourcetype' => 'vimipad', 'vimipadsource' => $this->pad->cmid, 'sourcemode' => $mode]);
        $assistant = $this->assistant();
        $before = $this->stored($gallery);
        $this->add_group('D');
        $this->change('Changed');
        if ($mode === 'submissions') {
            // Group B hands in again: only those who see group B can tell.
            $this->submit('B');
        }

        $this->assertSame(2, $this->refresh($gallery, $assistant));
        $after = $this->stored($gallery);
        $this->assertSame(['Group C', 'Group A', 'Group B'], array_keys($after));
        $this->assertEquals($before['Group B'], $after['Group B']);
        $this->assertEquals($before['Group C'], $after['Group C']);
        $this->assertEquals($before['Group A']['comments'], $after['Group A']['comments']);
        $this->assertSame($mode === 'working', str_contains($after['Group A']['item']->mapjson, 'Changed'));

        // Only what this person may not see counts as held back.
        $source = new vimipad_source((int) $this->pad->cmid, $mode);
        $keys = array_column(array_column($after, 'item'), 'sourcekey');
        $own = $after['Group A']['item']->sourcekey;
        $this->assertEqualsCanonicalizing(array_diff($keys, [$own]), $source->withheld($keys, (int) $assistant->id));
        $this->assertSame([], $source->withheld($keys, (int) get_admin()->id));

        // What is really gone goes, whoever refreshes.
        $DB->delete_records('vimipad_snapshot', ['workspaceid' => $this->maps['C']->id]);
        $DB->delete_records('vimipad_workspace', ['id' => $this->maps['C']->id]);
        $this->assertSame(1, $this->refresh($gallery, $assistant));
        $this->assertSame(['Group A', 'Group B'], array_keys($this->stored($gallery)));
        $this->assertSame(2, $DB->count_records('vimigallery_comment', ['galleryid' => $gallery->id]));

        // Somebody who sees every group gets every group.
        $this->assertSame(0, $this->refresh($gallery, get_admin()));
        $full = $this->stored($gallery);
        $this->assertStringContainsString('Changed', $full['Group B']['item']->mapjson);
        $this->assertArrayHasKey('Group D', $full);
    }

    /**
     * A hidden activity shows its maps to nobody below a teacher, which is no reason
     * to empty the gallery.
     *
     * @dataProvider mode_provider
     * @param string $mode The source mode.
     */
    public function test_unreachable_activity_keeps_everything(string $mode): void {
        $this->prepare();
        $gallery = $this->gallery(['sourcetype' => 'vimipad', 'vimipadsource' => $this->pad->cmid, 'sourcemode' => $mode]);
        $assistant = $this->assistant(['moodle/course:viewhiddenactivities']);
        $before = $this->stored($gallery);
        set_coursemodule_visible($this->pad->cmid, 0);
        $this->assertSame(3, $this->refresh($gallery, $assistant));
        $this->assertEquals($before, $this->stored($gallery));

        // A deleted activity has nothing left to keep.
        $this->assertSame([], (new vimipad_source(987654, $mode))->withheld(['vpw1', 'vp1'], (int) $assistant->id));
    }

    /**
     * A group taken out of the grouping keeps its copy and comments, out of sight.
     */
    public function test_group_outside_the_grouping(): void {
        global $DB;
        $this->prepare();
        $gallery = $this->gallery(['sourcetype' => 'vimipad', 'vimipadsource' => $this->pad->cmid, 'sourcemode' => 'working']);
        $before = $this->stored($gallery);
        $gen = $this->getDataGenerator();
        $grouping = $gen->create_grouping(['courseid' => $this->course->id]);
        $gen->create_grouping_group(['groupingid' => $grouping->id, 'groupid' => $this->groups['A']->id]);
        $DB->set_field('course_modules', 'groupingid', $grouping->id, ['id' => $this->pad->cmid]);
        rebuild_course_cache($this->course->id, true);

        $this->assertSame(2, $this->refresh($gallery, get_admin()));
        $this->assertEquals($before, $this->stored($gallery));
        $page = new output\gallery(get_fast_modinfo($this->course->id)->get_cm($gallery->cmid));
        $this->assertSame(['Group A'], array_column($page->get_items(), 'authorname'));
    }

    /**
     * The model solution stays when somebody refreshes who may not see it.
     */
    public function test_model_solution_is_kept(): void {
        global $DB;
        $this->prepare();
        $map = json_encode(['nodes' => [['stableid' => 'n1', 'label' => 'Solution']], 'relations' => []]);
        $DB->set_field('vimipad', 'referencemapjson', $map, ['id' => $this->pad->id]);
        $gallery = $this->gallery(['sourcetype' => 'vimipad', 'vimipadsource' => $this->pad->cmid, 'sourcemode' => 'reference']);
        $before = $this->stored($gallery);
        $this->assertCount(1, $before);
        $assistant = $this->assistant(['mod/vimipad:grade']);
        $this->assertSame(1, $this->refresh($gallery, $assistant));
        $this->assertEquals($before, $this->stored($gallery));

        $DB->set_field('vimipad', 'referencemapjson', null, ['id' => $this->pad->id]);
        $this->assertSame(0, $this->refresh($gallery, $assistant));
        $this->assertSame([], $this->stored($gallery));
    }

    /**
     * Database entries of another group stay as they are.
     */
    public function test_database_entries_of_other_groups(): void {
        global $DB;
        $this->prepare();
        $gen = $this->getDataGenerator();
        $data = $gen->create_module('data', ['course' => $this->course->id, 'groupmode' => SEPARATEGROUPS]);
        $fieldid = $DB->insert_record('data_fields', (object) [
            'dataid' => $data->id, 'type' => 'vimipad', 'name' => 'Map', 'description' => '',
        ]);
        $records = [];
        foreach (['A', 'B', 'C'] as $name) {
            $user = $gen->create_user(['firstname' => $name, 'lastname' => 'X']);
            $records[$name] = $DB->insert_record('data_records', (object) [
                'dataid' => $data->id, 'userid' => $user->id, 'groupid' => $this->groups[$name]->id, 'approved' => 1,
                'timecreated' => time(), 'timemodified' => time(),
            ]);
            $DB->insert_record('data_content', (object) [
                'fieldid' => $fieldid, 'recordid' => $records[$name], 'content' => '{"nodes":[],"relations":[]}',
            ]);
        }
        $gallery = $this->gallery(['sourcetype' => 'datafield', 'datafieldsource' => $data->cmid . ':' . $fieldid]);
        $before = $this->stored($gallery);
        $this->assertSame(['C X', 'A X', 'B X'], array_keys($before));

        $DB->set_field('data_content', 'content', '{"nodes":[],"relations":[],"v":2}', ['fieldid' => $fieldid]);
        $assistant = $this->assistant();
        $this->assertSame(2, $this->refresh($gallery, $assistant));
        $after = $this->stored($gallery);
        $this->assertEquals($before['B X'], $after['B X']);
        $this->assertEquals($before['C X'], $after['C X']);
        $this->assertStringContainsString('"v":2', $after['A X']['item']->mapjson);

        $DB->delete_records('data_records', ['id' => $records['C']]);
        $this->assertSame(1, $this->refresh($gallery, $assistant));
        $this->assertSame(['A X', 'B X'], array_keys($this->stored($gallery)));
    }

    /**
     * The model solutions of a quiz stay when somebody refreshes who may not grade.
     */
    public function test_model_solutions_of_a_quiz(): void {
        global $CFG, $DB;
        require_once($CFG->dirroot . '/mod/quiz/locallib.php');
        $this->prepare();
        $gen = $this->getDataGenerator();
        $quiz = $gen->create_module('quiz', ['course' => $this->course->id]);
        $qgen = $gen->get_plugin_generator('core_question');
        $question = $qgen->create_question('vimipad', 'stub', ['category' => $qgen->create_question_category()->id]);
        $DB->set_field('qtype_vimipad_options', 'referencemap', '{"nodes":[],"relations":[]}', ['questionid' => $question->id]);
        quiz_add_quiz_question($question->id, $quiz);
        $gallery = $this->gallery(['sourcetype' => 'qtype', 'qtypesource' => $quiz->cmid, 'sourcemode' => 'reference']);
        $before = $this->stored($gallery);
        $this->assertCount(1, $before);
        $this->assertSame(1, $this->refresh($gallery, $this->assistant(['mod/quiz:grade'])));
        $this->assertEquals($before, $this->stored($gallery));
    }

    /**
     * A gallery pointed at another activity starts afresh, even if its new maps go by
     * the same name as the old ones, as model solutions do.
     */
    public function test_another_source_starts_afresh(): void {
        global $DB;
        $this->prepare();
        $other = $this->getDataGenerator()->create_module('vimipad', ['course' => $this->course->id]);
        foreach ([$this->pad->id => 'Old', $other->id => 'New'] as $id => $label) {
            $map = json_encode(['nodes' => [['stableid' => 'n1', 'label' => $label]], 'relations' => []]);
            $DB->set_field('vimipad', 'referencemapjson', $map, ['id' => $id]);
        }
        $gallery = $this->gallery(['sourcetype' => 'vimipad', 'vimipadsource' => $this->pad->cmid, 'sourcemode' => 'reference']);
        $change = (object) ((array) $DB->get_record('vimigallery', ['id' => $gallery->id]) + [
            'instance' => $gallery->id, 'coursemodule' => $gallery->cmid, 'vimipadsource' => $this->pad->cmid,
        ]);

        // Saving other settings changes nothing.
        $before = $this->stored($gallery);
        $change->showtabs = 1;
        vimigallery_update_instance(clone $change);
        $this->assertEquals($before, $this->stored($gallery));

        $change->vimipadsource = $other->cmid;
        vimigallery_update_instance(clone $change);
        $after = $this->stored($gallery);
        $this->assertStringContainsString('New', $after['']['item']->mapjson);
        $this->assertSame([], $after['']['comments']);
        $this->assertSame(0, $DB->count_records('vimigallery_comment', ['galleryid' => $gallery->id]));
    }

    /**
     * A failure half way through leaves the gallery as it was.
     */
    public function test_a_failure_changes_nothing(): void {
        global $DB;
        $this->preventResetByRollback();
        $this->prepare();
        $gallery = $this->gallery(['sourcetype' => 'vimipad', 'vimipadsource' => $this->pad->cmid, 'sourcemode' => 'working']);
        $before = $this->stored($gallery);
        $this->change('Changed');
        $DB->delete_records('vimipad_workspace', ['id' => $this->maps['B']->id]);
        $this->add_group('D');

        $real = $DB;
        $DB = new class ($real) {
            /**
             * Constructor.
             *
             * @param \moodle_database $real The database.
             */
            public function __construct(
                /** @var \moodle_database The database. */
                private \moodle_database $real
            ) {
            }

            /**
             * Passes everything on, except the new item, which comes last.
             *
             * @param string $name The method.
             * @param array $arguments The arguments.
             * @return mixed
             */
            public function __call(string $name, array $arguments): mixed {
                if ($name === 'insert_record' && $arguments[0] === 'vimigallery_item') {
                    throw new \dml_write_exception('disk full');
                }
                return $this->real->$name(...$arguments);
            }
        };
        try {
            vimigallery_rebuild_items($gallery->id, \context_module::instance($gallery->cmid));
            $this->fail('The refresh must not report success.');
        } catch (\dml_write_exception $e) {
            $this->assertFalse($real->is_transaction_started());
        } finally {
            $DB = $real;
        }
        $this->assertEquals($before, $this->stored($gallery));
    }
}
