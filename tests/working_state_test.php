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

use mod_vimigallery\external\get_item;
use mod_vimigallery\output\gallery;
use mod_vimigallery\source\source_interface;
use mod_vimigallery\source\vimipad_source;
use stdClass;

/**
 * Tests for showing the current working state of a ViMi Pad activity.
 *
 * @package    mod_vimigallery
 * @copyright  2026 Ralf Erlebach
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers     \mod_vimigallery\source\vimipad_source
 * @covers     \mod_vimigallery\output\gallery
 * @covers     \mod_vimigallery\external\get_item
 */
final class working_state_test extends \advanced_testcase {
    /** @var stdClass The course. */
    private stdClass $course;

    /** @var stdClass The ViMi Pad activity. */
    private stdClass $pad;

    /** @var stdClass[] The groups A, B and C. */
    private array $groups = [];

    /**
     * Create a group activity where A and B have started and C has not.
     *
     * @param int $groupmode The Moodle group mode.
     */
    private function prepare_groups(int $groupmode = SEPARATEGROUPS): void {
        $this->resetAfterTest();
        $gen = $this->getDataGenerator();
        $this->course = $gen->create_course();
        $this->pad = $gen->create_module('vimipad', [
            'course' => $this->course->id, 'collaborationmode' => 1, 'groupmode' => $groupmode,
        ]);
        foreach (['A', 'B', 'C'] as $name) {
            $this->groups[$name] = $gen->create_group(['courseid' => $this->course->id, 'name' => 'Group ' . $name]);
        }
        $this->workspace(['groupid' => $this->groups['A']->id], 'Map of A');
        $this->workspace(['groupid' => $this->groups['B']->id], 'Map of B');
    }

    /**
     * Create a workspace with one node, as somebody working on it would.
     *
     * @param array $owner The userid or groupid; empty for a course map.
     * @param string $label The label of the node.
     * @param int $userid Who added the node.
     * @return stdClass The workspace.
     */
    private function workspace(array $owner, string $label, int $userid = 2): stdClass {
        global $DB;
        $now = time();
        $workspace = (object) ($owner + [
            'vimipadid' => $this->pad->id, 'userid' => null, 'groupid' => null, 'currentrevision' => 0,
            'locked' => 0, 'timecreated' => $now, 'timemodified' => $now,
        ]);
        $workspace->id = (int) $DB->insert_record('vimipad_workspace', $workspace);
        $this->add_node($workspace, $label, $userid);
        return $workspace;
    }

    /**
     * Add a node to a workspace and log it, moving the map to the next revision.
     *
     * @param stdClass $workspace The workspace.
     * @param string $label The label.
     * @param int $userid Who added it.
     */
    private function add_node(stdClass $workspace, string $label, int $userid = 2): void {
        global $DB;
        $now = time();
        $revision = 1 + (int) $DB->get_field('vimipad_workspace', 'currentrevision', ['id' => $workspace->id]);
        $stableid = 'node_' . substr(md5($workspace->id . $label), 0, 12);
        $DB->insert_record('vimipad_node', (object) [
            'workspaceid' => $workspace->id, 'stableid' => $stableid, 'type' => 'concept', 'label' => $label,
            'contentformat' => 1, 'createdby' => $userid, 'modifiedby' => $userid, 'deleted' => 0,
            'timecreated' => $now, 'timemodified' => $now,
        ]);
        $DB->insert_record('vimipad_operation', (object) [
            'workspaceid' => $workspace->id, 'revision' => $revision, 'operationtype' => 'node_create',
            'payloadjson' => json_encode(['stableid' => $stableid, 'type' => 'concept', 'label' => $label]),
            'userid' => $userid, 'timecreated' => $now,
        ]);
        $DB->update_record('vimipad_workspace', (object) ['id' => $workspace->id, 'currentrevision' => $revision]);
    }

    /**
     * The maps a user sees, as author => sorted node labels.
     *
     * @param stdClass $user The viewer.
     * @return array
     */
    private function seen(stdClass $user): array {
        $source = new vimipad_source((int) $this->pad->cmid, vimipad_source::MODE_WORKING);
        $seen = [];
        foreach ($source->get_items((int) $user->id) as $item) {
            $labels = array_column(json_decode($item->mapjson, true)['nodes'], 'label');
            sort($labels);
            $seen[$item->authorname] = $labels;
        }
        return $seen;
    }

    /**
     * Create a gallery on the activity in working mode.
     *
     * @param string $freshness The freshness setting.
     * @return stdClass The gallery.
     */
    private function gallery(string $freshness): stdClass {
        return $this->getDataGenerator()->create_module('vimigallery', [
            'course' => $this->course->id, 'sourcetype' => 'vimipad', 'vimipadsource' => $this->pad->cmid,
            'sourcemode' => 'working', 'freshness' => $freshness, 'allowcomments' => 1,
        ]);
    }

    /**
     * Individual maps appear unsubmitted, for their owner and for graders.
     */
    public function test_individual_maps(): void {
        $this->resetAfterTest();
        $gen = $this->getDataGenerator();
        $this->course = $gen->create_course();
        $this->pad = $gen->create_module('vimipad', ['course' => $this->course->id]);
        $anna = $gen->create_and_enrol($this->course, 'student', ['firstname' => 'Anna', 'lastname' => 'A']);
        $ben = $gen->create_and_enrol($this->course, 'student', ['firstname' => 'Ben', 'lastname' => 'B']);
        $teacher = $gen->create_and_enrol($this->course, 'editingteacher');
        $this->workspace(['userid' => $anna->id], 'Draft', (int) $anna->id);
        $this->workspace(['userid' => $ben->id], 'Other', (int) $ben->id);
        $this->assertSame(['Anna A' => ['Draft']], $this->seen($anna));
        $this->assertSame(['Anna A' => ['Draft'], 'Ben B' => ['Other']], $this->seen($teacher));
        $this->assertSame([], $this->seen($gen->create_user()));
    }

    /**
     * A map edited after its submission shows the edit, while the submissions
     * mode keeps showing what was handed in.
     */
    public function test_edit_after_submission_is_shown(): void {
        global $DB;
        $this->resetAfterTest();
        $gen = $this->getDataGenerator();
        $this->course = $gen->create_course();
        $this->pad = $gen->create_module('vimipad', ['course' => $this->course->id]);
        $anna = $gen->create_and_enrol($this->course, 'student', ['firstname' => 'Anna', 'lastname' => 'A']);
        $workspace = $this->workspace(['userid' => $anna->id], 'Submitted', (int) $anna->id);
        $snapshotid = $DB->insert_record('vimipad_snapshot', (object) [
            'workspaceid' => $workspace->id, 'revision' => 1, 'submittedby' => $anna->id, 'status' => 1,
            'snapshotjson' => json_encode(\mod_vimipad\api\map::current_value($workspace->id, 'conceptmap')),
            'timecreated' => time(),
        ]);
        $DB->set_field('vimipad_workspace', 'submittedsnapshotid', $snapshotid, ['id' => $workspace->id]);
        $this->add_node($workspace, 'Added later', (int) $anna->id);

        $this->assertSame(['Anna A' => ['Added later', 'Submitted']], $this->seen($anna));
        $submitted = (new vimipad_source((int) $this->pad->cmid, 'submissions'))->get_items((int) $anna->id);
        $this->assertSame(['Submitted'], array_column(json_decode($submitted[0]->mapjson, true)['nodes'], 'label'));
    }

    /**
     * Every group that has started is one map, named after the group, and looking
     * creates none for the group that has not.
     */
    public function test_groups_become_items(): void {
        global $DB;
        $this->prepare_groups();
        $teacher = $this->getDataGenerator()->create_and_enrol($this->course, 'editingteacher');
        $before = $DB->count_records('vimipad_workspace');
        $this->assertSame(['Group A' => ['Map of A'], 'Group B' => ['Map of B']], $this->seen($teacher));
        $this->assertSame($before, $DB->count_records('vimipad_workspace'));
        $this->workspace(['groupid' => $this->groups['C']->id], 'Map of C');
        $this->assertArrayHasKey('Group C', $this->seen($teacher));
    }

    /**
     * Each viewer sees the groups the ViMi Pad activity would show them.
     */
    public function test_access_follows_the_activity(): void {
        global $DB;
        $this->prepare_groups();
        $gen = $this->getDataGenerator();
        $student = $gen->create_and_enrol($this->course, 'student');
        $gen->create_group_member(['groupid' => $this->groups['A']->id, 'userid' => $student->id]);
        $loner = $gen->create_and_enrol($this->course, 'student');
        $tutorrole = $gen->create_role();
        assign_capability('mod/vimipad:view', CAP_ALLOW, $tutorrole, \context_system::instance(), true);
        assign_capability('mod/vimipad:viewallgroups', CAP_ALLOW, $tutorrole, \context_system::instance(), true);
        $tutor = $gen->create_user();
        $gen->enrol_user($tutor->id, $this->course->id, $tutorrole);

        $this->assertSame(['Group A'], array_keys($this->seen($student)));
        $this->assertSame([], $this->seen($loner));
        // No grading right, and still every group: grading is not the yardstick.
        $this->assertSame(['Group A', 'Group B'], array_keys($this->seen($tutor)));
        $this->assertSame(['Group A', 'Group B'], array_keys($this->seen(get_admin())));

        // Switching cross-group viewing off in the activity reaches the gallery.
        $DB->set_field('vimipad', 'allowcrossgroupview', 0, ['id' => $this->pad->id]);
        $this->assertSame([], $this->seen($tutor));
        $this->assertSame(['Group A'], array_keys($this->seen($student)));
    }

    /**
     * Visible groups show every group to learners, a grouping narrows them.
     */
    public function test_visible_groups_and_grouping(): void {
        global $DB;
        $this->prepare_groups(VISIBLEGROUPS);
        $gen = $this->getDataGenerator();
        $student = $gen->create_and_enrol($this->course, 'student');
        $this->assertSame(['Group A', 'Group B'], array_keys($this->seen($student)));

        $grouping = $gen->create_grouping(['courseid' => $this->course->id]);
        $gen->create_grouping_group(['groupingid' => $grouping->id, 'groupid' => $this->groups['B']->id]);
        $DB->set_field('course_modules', 'groupingid', $grouping->id, ['id' => $this->pad->cmid]);
        rebuild_course_cache($this->course->id, true);
        $this->assertSame(['Group B'], array_keys($this->seen($student)));
    }

    /**
     * A course-wide activity contributes its one shared map, with everybody who
     * worked on it recorded.
     */
    public function test_course_map(): void {
        $this->resetAfterTest();
        $gen = $this->getDataGenerator();
        $this->course = $gen->create_course();
        $this->pad = $gen->create_module('vimipad', ['course' => $this->course->id, 'collaborationmode' => 2]);
        $anna = $gen->create_and_enrol($this->course, 'student');
        $ben = $gen->create_and_enrol($this->course, 'student');
        $workspace = $this->workspace([], 'Shared', (int) $anna->id);
        $this->add_node($workspace, 'By Ben', (int) $ben->id);
        $items = (new vimipad_source((int) $this->pad->cmid, 'working'))->get_items((int) $ben->id);
        $this->assertCount(1, $items);
        $this->assertSame('', $items[0]->authorname);
        $this->assertNull($items[0]->sourceuserid);
        $this->assertEqualsCanonicalizing([(int) $anna->id, (int) $ben->id], $items[0]->contributors);
    }

    /**
     * Live shows an edit at once and keeps the identity of the map; the web
     * service delivers the same map and refuses one the viewer may not see.
     */
    public function test_live_follows_edits_with_a_stable_identity(): void {
        global $DB;
        $this->prepare_groups();
        $gallery = $this->gallery('live');
        $student = $this->getDataGenerator()->create_and_enrol($this->course, 'student');
        $this->getDataGenerator()->create_group_member(['groupid' => $this->groups['A']->id, 'userid' => $student->id]);
        $this->setUser($student);
        $page = new gallery(get_fast_modinfo($this->course->id)->get_cm($gallery->cmid));
        $this->assertTrue($page->shows_working_state());

        $workspace = $DB->get_record('vimipad_workspace', ['groupid' => $this->groups['A']->id]);
        $foreign = $DB->get_record('vimipad_workspace', ['groupid' => $this->groups['B']->id]);
        $before = $page->get_items();
        $this->assertSame(['vpw' . $workspace->id], array_column($before, 'id'));
        $this->add_node($workspace, 'Fresh', (int) $student->id);
        $after = $page->get_items();
        $this->assertSame($before[0]->id, $after[0]->id);
        $this->assertStringNotContainsString('Fresh', $before[0]->mapjson);
        $this->assertStringContainsString('Fresh', $after[0]->mapjson);
        $this->assertSame(0, $DB->count_records('vimigallery_item'));

        $fetched = get_item::execute((int) $gallery->cmid, 'vpw' . $workspace->id);
        $this->assertSame($after[0]->mapjson, $fetched['mapjson']);
        $this->expectException(\moodle_exception::class);
        get_item::execute((int) $gallery->cmid, 'vpw' . $foreign->id);
    }

    /**
     * The freshness settings that store a copy.
     *
     * @return array[]
     */
    public static function frozen_provider(): array {
        return ['static' => ['static'], 'snapshot' => ['snapshot']];
    }

    /**
     * A stored copy stays as it is until the gallery is saved again. Then it
     * follows the map, and comments stay with their map.
     *
     * @dataProvider frozen_provider
     * @param string $freshness The freshness setting.
     */
    public function test_frozen_copy_until_refresh(string $freshness): void {
        global $DB;
        $this->prepare_groups();
        $this->setAdminUser();
        $member = $this->getDataGenerator()->create_and_enrol($this->course, 'student');
        $workspace = $DB->get_record('vimipad_workspace', ['groupid' => $this->groups['A']->id]);
        $this->add_node($workspace, 'By member', (int) $member->id);
        $gallery = $this->gallery($freshness);
        $context = \context_module::instance($gallery->cmid);

        $item = $DB->get_record('vimigallery_item', ['galleryid' => $gallery->id, 'sourcekey' => 'vpw' . $workspace->id]);
        $this->assertSame('Group A', $item->authorname);
        $contributors = $DB->get_fieldset_select('vimigallery_item_user', 'userid', 'itemid = ?', [$item->id]);
        $this->assertContains((int) $member->id, array_map('intval', $contributors));

        $cm = get_coursemodule_from_id('vimigallery', $gallery->cmid);
        local\comment_service::post($cm, (int) $item->id, 2, 'About group A');

        $this->add_node($workspace, 'Later');
        $page = new gallery(get_fast_modinfo($this->course->id)->get_cm($gallery->cmid));
        $this->assertStringNotContainsString('Later', implode('', array_column($page->get_items(), 'mapjson')));

        vimigallery_rebuild_items($gallery->id, $context);
        $fresh = $DB->get_record('vimigallery_item', ['galleryid' => $gallery->id, 'sourcekey' => 'vpw' . $workspace->id]);
        $this->assertStringContainsString('Later', $fresh->mapjson);
        $comments = $DB->get_records('vimigallery_comment', ['galleryid' => $gallery->id]);
        $this->assertCount(1, $comments);
        $this->assertSame($fresh->id, reset($comments)->itemid);

        // An unchanged map is stored unchanged.
        vimigallery_rebuild_items($gallery->id, $context);
        $again = $DB->get_record('vimigallery_item', ['galleryid' => $gallery->id, 'sourcekey' => 'vpw' . $workspace->id]);
        $this->assertSame($fresh->contenthash, $again->contenthash);
    }

    /**
     * The group names on the page of a gallery for a user, and whether every way
     * to a single stored map agrees with that.
     *
     * @param stdClass $gallery The gallery.
     * @param stdClass $user The viewer.
     * @return string[]
     */
    private function opened(stdClass $gallery, stdClass $user): array {
        global $DB, $PAGE;
        $this->setUser($user);
        $cminfo = get_fast_modinfo($this->course->id)->get_cm($gallery->cmid);
        $cm = get_coursemodule_from_id('vimigallery', $gallery->cmid);
        $listed = array_column((new gallery($cminfo))->get_items(), 'authorname', 'id');
        foreach ($DB->get_records('vimigallery_item', ['galleryid' => $gallery->id]) as $item) {
            $id = (string) $item->id;
            $expected = isset($listed[$item->id]);
            $works = function (callable $call): bool {
                try {
                    $call();
                    return true;
                } catch (\moodle_exception $e) {
                    $this->assertSame('invaliditem', $e->errorcode);
                    return false;
                }
            };
            $this->assertSame($expected, $works(fn() => get_item::execute((int) $gallery->cmid, $id)));
            $this->assertSame($expected, $works(fn() => external\post_comment::execute((int) $gallery->cmid, (int) $id, 'Hi')));
            $compare = new output\compare($cminfo, $id, $id);
            $this->assertSame($expected, $compare->get_left() !== null);
            $PAGE = new \moodle_page();
            $PAGE->set_url('/mod/vimigallery/view.php');
            $PAGE->set_context(\context_module::instance($cm->id));
            $html = $PAGE->get_renderer('mod_vimigallery')->render(new gallery($cminfo));
            $this->assertSame(count($listed), substr_count($html, 'class="vimigallery-slide"'));
            if (!$expected) {
                $this->assertStringNotContainsString($item->authorname, $html);
            }
        }
        return array_values($listed);
    }

    /**
     * A stored copy is no way around the rules of the activity: whoever may not
     * open a group's map there cannot open the copy either, and a right that is
     * taken away later is gone in the gallery as well.
     *
     * @dataProvider frozen_provider
     * @param string $freshness The freshness setting.
     */
    public function test_stored_copies_follow_the_rules_of_the_activity(string $freshness): void {
        global $DB;
        $this->prepare_groups();
        $gen = $this->getDataGenerator();
        $student = $gen->create_and_enrol($this->course, 'student');
        $gen->create_group_member(['groupid' => $this->groups['A']->id, 'userid' => $student->id]);
        $loner = $gen->create_and_enrol($this->course, 'student');
        $grader = $gen->create_and_enrol($this->course, 'editingteacher');
        $tutorrole = $gen->create_role(['archetype' => 'student']);
        assign_capability('mod/vimipad:viewallgroups', CAP_ALLOW, $tutorrole, \context_system::instance(), true);
        $tutor = $gen->create_user();
        $gen->enrol_user($tutor->id, $this->course->id, $tutorrole);

        // Taken by somebody who sees every group.
        $this->setAdminUser();
        $gallery = $this->gallery($freshness);
        $DB->set_field('vimigallery', 'showauthors', 1, ['id' => $gallery->id]);
        $this->assertSame(2, $DB->count_records('vimigallery_item', ['galleryid' => $gallery->id]));
        $this->assertSame(['Group A', 'Group B'], $this->opened($gallery, get_admin()));
        $this->assertSame(['Group A'], $this->opened($gallery, $student));
        $this->assertSame([], $this->opened($gallery, $loner));
        $this->assertSame(['Group A', 'Group B'], $this->opened($gallery, $tutor));
        $this->assertSame(['Group A', 'Group B'], $this->opened($gallery, $grader));

        // Cross-group viewing is switched off after the copy was taken.
        $DB->set_field('vimipad', 'allowcrossgroupview', 0, ['id' => $this->pad->id]);
        $this->assertSame([], $this->opened($gallery, $tutor));
        $this->assertSame([], $this->opened($gallery, $grader));
        $this->assertSame(['Group A'], $this->opened($gallery, $student));

        // Leaving the group ends it too.
        groups_remove_member($this->groups['A']->id, $student->id);
        $this->assertSame([], $this->opened($gallery, $student));

        // Visible groups open every group, a grouping only its own.
        $DB->set_field('course_modules', 'groupmode', VISIBLEGROUPS, ['id' => $this->pad->cmid]);
        rebuild_course_cache($this->course->id, true);
        $this->assertSame(['Group A', 'Group B'], $this->opened($gallery, $loner));
        $grouping = $gen->create_grouping(['courseid' => $this->course->id]);
        $gen->create_grouping_group(['groupingid' => $grouping->id, 'groupid' => $this->groups['B']->id]);
        $DB->set_field('course_modules', 'groupingid', $grouping->id, ['id' => $this->pad->cmid]);
        rebuild_course_cache($this->course->id, true);
        $this->assertSame(['Group B'], $this->opened($gallery, $loner));

        // A hidden activity hides its maps, a deleted map its copy.
        $DB->set_field('course_modules', 'visible', 0, ['id' => $this->pad->cmid]);
        rebuild_course_cache($this->course->id, true);
        $this->assertSame([], $this->opened($gallery, $loner));
        $DB->set_field('course_modules', 'visible', 1, ['id' => $this->pad->cmid]);
        rebuild_course_cache($this->course->id, true);
        $DB->delete_records('vimipad_workspace', ['groupid' => $this->groups['B']->id]);
        $this->assertSame([], $this->opened($gallery, $loner));
        $this->assertSame([], $this->opened($gallery, get_admin()));

        // Without the activity there is nobody to ask.
        $this->delete_activity($this->course, (int) $this->pad->cmid);
        $this->assertSame([], $this->opened($gallery, get_admin()));
    }

    /**
     * Submissions stay what they were: put on show for every reader of a stored
     * gallery by whoever set it up.
     */
    public function test_other_stored_sources_are_unchanged(): void {
        global $DB;
        $this->prepare_groups();
        $loner = $this->getDataGenerator()->create_and_enrol($this->course, 'student');
        $workspace = $DB->get_record('vimipad_workspace', ['groupid' => $this->groups['A']->id]);
        $snapshotid = $DB->insert_record('vimipad_snapshot', (object) [
            'workspaceid' => $workspace->id, 'revision' => 1, 'submittedby' => 2, 'status' => 1,
            'snapshotjson' => json_encode(\mod_vimipad\api\map::current_value((int) $workspace->id, 'conceptmap')),
            'timecreated' => time(),
        ]);
        $DB->set_field('vimipad_workspace', 'submittedsnapshotid', $snapshotid, ['id' => $workspace->id]);
        $this->setAdminUser();
        $gallery = $this->getDataGenerator()->create_module('vimigallery', [
            'course' => $this->course->id, 'sourcetype' => 'vimipad', 'vimipadsource' => $this->pad->cmid,
            'sourcemode' => 'submissions', 'freshness' => 'static', 'allowcomments' => 1, 'showauthors' => 1,
        ]);
        $this->assertSame(['Group A'], $this->opened($gallery, $loner));
    }

    /**
     * The bound holds and keeps the maps worked on last.
     */
    public function test_number_of_items_is_bounded(): void {
        global $DB;
        $this->resetAfterTest();
        $gen = $this->getDataGenerator();
        $this->course = $gen->create_course();
        $this->pad = $gen->create_module('vimipad', ['course' => $this->course->id]);
        $records = [];
        for ($i = 1; $i <= source_interface::MAX_ITEMS + 3; $i++) {
            $records[] = (object) [
                'vimipadid' => $this->pad->id, 'userid' => 100000 + $i, 'currentrevision' => 0, 'locked' => 0,
                'timecreated' => 1000, 'timemodified' => $i === 1 ? 999999 : 1000 + $i,
            ];
        }
        $DB->insert_records('vimipad_workspace', $records);
        $ids = array_column((new vimipad_source((int) $this->pad->cmid, 'working'))->get_items(2), 'id');
        $this->assertCount(source_interface::MAX_ITEMS, $ids);
        // The first one was changed last, so it stays; the next three are the oldest.
        $all = $DB->get_fieldset_select('vimipad_workspace', 'id', 'vimipadid = ? ORDER BY id', [$this->pad->id]);
        $this->assertSame('vpw' . $all[0], $ids[0]);
        $this->assertSame('vpw' . $all[4], $ids[1]);
    }

    /**
     * A source without a working state does not keep the setting.
     */
    public function test_only_vimipad_has_a_working_state(): void {
        global $DB;
        $this->resetAfterTest();
        $gen = $this->getDataGenerator();
        $course = $gen->create_course();
        $quiz = $gen->create_module('quiz', ['course' => $course->id]);
        $gallery = $gen->create_module('vimigallery', [
            'course' => $course->id, 'sourcetype' => 'qtype', 'qtypesource' => $quiz->cmid, 'sourcemode' => 'working',
        ]);
        $this->assertSame('reference', $DB->get_field('vimigallery', 'sourcemode', ['id' => $gallery->id]));
    }

    /**
     * The gallery reaches the maps through the public API, not through internals.
     */
    public function test_no_dependency_on_internals(): void {
        global $CFG;
        $files = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($CFG->dirroot . '/mod/vimigallery/classes'));
        foreach ($files as $file) {
            if ($file->getExtension() === 'php') {
                $this->assertStringNotContainsString('mod_vimipad\\local', file_get_contents($file->getPathname()));
            }
        }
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

    /**
     * An interim state that somebody has kept shows up nowhere, neither as a submission nor instead of the present map.
     */
    public function test_an_interim_state_is_not_shown(): void {
        global $DB;
        $this->prepare_groups();
        $member = $this->getDataGenerator()->create_and_enrol($this->course, 'student');
        groups_add_member($this->groups['A'], $member);
        $map = $DB->get_record('vimipad_workspace', ['groupid' => $this->groups['A']->id], '*', MUST_EXIST);
        $states = new \mod_vimipad\local\service\savepoint_service();
        $seen = $states::position($map, 'conceptmap');
        $states->keep($map, 'conceptmap', (int) $member->id, $seen, 'request');
        $this->add_node($map, 'Later');

        $this->assertSame([], (new vimipad_source((int) $this->pad->cmid, vimipad_source::MODE_SUBMISSIONS))->get_items());
        $this->assertSame(['Group A' => ['Later', 'Map of A']], $this->seen($member));
    }
}
