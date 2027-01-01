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

use mod_vimigallery\local\curation;
use mod_vimigallery\privacy\provider;
use mod_vimigallery\source\datafield_source;
use mod_vimigallery\source\qtype_source;
use mod_vimigallery\source\vimipad_source;

defined('MOODLE_INTERNAL') || die();

global $CFG;
require_once($CFG->dirroot . '/mod/vimigallery/lib.php');

/**
 * What access and stored data come to when something is missing, broken or not allowed.
 *
 * @package    mod_vimigallery
 * @copyright  2026 Ralf Erlebach
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers     \mod_vimigallery\source\vimipad_source
 * @covers     \mod_vimigallery\source\qtype_source
 * @covers     \mod_vimigallery\source\datafield_source
 * @covers     \mod_vimigallery\source\map_table
 * @covers     \mod_vimigallery\output\gallery
 * @covers     \mod_vimigallery\output\compare
 * @covers     \mod_vimigallery\local\curation
 * @covers     \mod_vimigallery\external\reorder
 * @covers     \mod_vimigallery\completion\custom_completion
 * @covers     \mod_vimigallery\privacy\provider
 * @covers     ::vimigallery_supports
 * @covers     ::vimigallery_save_source_files
 * @covers     ::vimigallery_upload_entries
 * @covers     ::vimigallery_collect_entries
 * @covers     ::vimigallery_get_coursemodule_info
 * @covers     ::vimigallery_cm_info_dynamic
 * @covers     ::vimigallery_display_mode
 */
final class edge_cases_test extends \advanced_testcase {
    /** @var string A map without anything in it. */
    private const EMPTY = '{"nodes":[],"relations":[]}';

    /** @var string[] What is no map: nothing, no JSON, and JSON of something else. */
    private const JUNK = ['', 'not json', '{"title":"x"}', '7'];

    /** @var \stdClass The course. */
    private \stdClass $course;

    protected function setUp(): void {
        parent::setUp();
        $this->resetAfterTest();
        $this->setAdminUser();
        $this->course = $this->getDataGenerator()->create_course(['enablecompletion' => 1]);
    }

    /**
     * A database with entries of nobody's group, of group A, and with things that are no map.
     *
     * @return array The course module id and the id of the field.
     */
    private function database(): array {
        global $DB;
        $gen = $this->getDataGenerator();
        $data = $gen->create_module('data', ['course' => $this->course->id, 'groupmode' => SEPARATEGROUPS]);
        $fieldid = $DB->insert_record('data_fields', (object) [
            'dataid' => $data->id, 'type' => 'vimipad', 'name' => 'Map', 'description' => '',
        ]);
        $group = $gen->create_group(['courseid' => $this->course->id]);
        $entries = [[self::EMPTY, 0], ['{"nodes":[],"profile":"mindmap"}', $group->id]];
        foreach (self::JUNK as $junk) {
            $entries[] = [$junk, 0];
        }
        foreach ($entries as [$content, $groupid]) {
            $record = $DB->insert_record('data_records', (object) [
                'dataid' => $data->id, 'userid' => 2, 'groupid' => $groupid, 'approved' => 1,
                'timecreated' => time(), 'timemodified' => time(),
            ]);
            $DB->insert_record('data_content', (object) ['fieldid' => $fieldid, 'recordid' => $record, 'content' => $content]);
        }
        return [(int) $data->cmid, (int) $fieldid];
    }

    /**
     * Entries that are no map are passed over, one that only looks like a map is marked, and groups,
     * the right to view and a hidden activity decide what is left.
     */
    public function test_database_source(): void {
        [$cmid, $fieldid] = $this->database();
        $source = new datafield_source($cmid, $fieldid);
        $profiles = fn(\stdClass $user): array => array_column(
            array_filter($source->get_items((int) $user->id), static fn(\stdClass $item): bool => !$item->damaged),
            'profile'
        );
        $this->assertSame([false, false, true], array_column($source->get_items(), 'damaged'));
        $loner = $this->getDataGenerator()->create_and_enrol($this->course, 'student');
        $this->assertSame(['conceptmap', 'mindmap'], $profiles(get_admin()));
        // Without a group only the entries that belong to none.
        $this->assertSame(['conceptmap'], $profiles($loner));

        $context = \context_module::instance($cmid);
        $studentrole = array_key_first(get_archetype_roles('student'));
        assign_capability('mod/data:viewentry', CAP_PROHIBIT, $studentrole, $context->id, true);
        $this->assertSame([], $profiles($loner));
        unassign_capability('mod/data:viewentry', $studentrole, $context->id);
        $this->assertSame(['conceptmap'], $profiles($loner));
        set_coursemodule_visible($cmid, 0);
        $this->assertSame([], $profiles($loner));
        $this->assertSame([], (new datafield_source($cmid, $fieldid + 1))->get_items());
    }

    /**
     * A gallery that reads a database at every view: page, single map and unknown map.
     */
    public function test_live_database_gallery(): void {
        [$cmid, $fieldid] = $this->database();
        $gallery = $this->getDataGenerator()->create_module('vimigallery', [
            'course' => $this->course->id, 'sourcetype' => 'datafield', 'datafieldsource' => "$cmid:$fieldid",
            'freshness' => 'live', 'enablecompare' => 1,
        ]);
        $loner = $this->getDataGenerator()->create_and_enrol($this->course, 'student');
        $page = new output\gallery(get_fast_modinfo($this->course)->get_cm($gallery->cmid));
        $this->assertTrue($page->enable_compare());
        $outline = $page->get_outline();
        // The third one only looks like a map, which shows when it is opened.
        $this->assertCount(3, $outline);
        $this->assertSame('mindmap', $page->get_item((string) $outline[1]->id)->profile);
        $this->assertNull($page->get_item('df0'));

        $this->setUser($loner);
        $this->assertSame([$outline[0]->id, $outline[2]->id], array_column($page->get_outline(), 'id'));
        $this->assertNull($page->get_item((string) $outline[1]->id));
        $this->assertNotNull($page->get_item((string) $outline[0]->id));
    }

    /**
     * A quiz without a map question, and one whose question has no usable model solution
     * and whose attempts hold no usable answer.
     */
    public function test_quiz_source(): void {
        global $CFG, $DB;
        require_once($CFG->dirroot . '/mod/quiz/locallib.php');
        $gen = $this->getDataGenerator();
        $quiz = $gen->create_module('quiz', ['course' => $this->course->id, 'groupmode' => SEPARATEGROUPS, 'grade' => 10]);
        $items = fn(string $mode, ?\stdClass $user = null): array => (new qtype_source((int) $quiz->cmid, $mode))
            ->get_items($user === null ? null : (int) $user->id);
        $this->assertSame([], $items('reference'));
        $this->assertSame([], $items('submissions'));

        $qgen = $gen->get_plugin_generator('core_question');
        $question = $qgen->create_question('vimipad', 'stub', ['category' => $qgen->create_question_category()->id]);
        quiz_add_quiz_question($question->id, $quiz);
        \mod_quiz\quiz_settings::create($quiz->id)->get_grade_calculator()->recompute_quiz_sumgrades();
        foreach (self::JUNK as $junk) {
            $DB->set_field('qtype_vimipad_options', 'referencemap', $junk, ['questionid' => $question->id]);
            // An object could be a damaged map. It is listed, so that whoever opens it is told, but has no content.
            $this->assertSame($junk === '{"title":"x"}' ? [true] : [], array_column($items('reference'), 'damaged'), $junk);
        }

        // Attempts: one never answered, one with a map without a profile, one with junk
        // written behind the back of the question.
        $learners = [];
        foreach ([null, self::EMPTY, self::EMPTY] as $number => $answer) {
            $learners[$number] = $gen->create_and_enrol($this->course, 'student');
            $this->attempt($quiz, (int) $learners[$number]->id, $answer);
        }
        $this->assertCount(2, $items('submissions'));
        $this->assertSame('conceptmap', $items('submissions')[0]->profile);
        $DB->execute("UPDATE {question_attempt_step_data} SET value = '7' WHERE name = 'answer' AND attemptstepid IN (
            SELECT id FROM {question_attempt_steps} WHERE userid = ?)", [$learners[2]->id]);
        $this->assertCount(1, $items('submissions'));
        $this->assertCount(1, $items('submissions', $learners[1]));
        $this->assertCount(0, $items('submissions', $learners[2]));

        // An attempt whose answers are gone does not take the others with it.
        $usage = $DB->get_field('quiz_attempts', 'uniqueid', ['userid' => $learners[0]->id]);
        $DB->delete_records('question_attempts', ['questionusageid' => $usage]);
        $DB->delete_records('question_usages', ['id' => $usage]);
        $this->assertCount(1, $items('submissions'));
    }

    /**
     * Have somebody finish the quiz.
     *
     * @param \stdClass $quiz The quiz.
     * @param int $userid The learner.
     * @param string|null $answer The map, or null for no answer.
     */
    private function attempt(\stdClass $quiz, int $userid, ?string $answer): void {
        $quizobj = \mod_quiz\quiz_settings::create($quiz->id, $userid);
        $usage = \question_engine::make_questions_usage_by_activity('mod_quiz', $quizobj->get_context());
        $usage->set_preferred_behaviour($quizobj->get_quiz()->preferredbehaviour);
        $now = time();
        $this->setUser($userid);
        $attempt = quiz_create_attempt($quizobj, 1, false, $now, false, $userid);
        quiz_start_new_attempt($quizobj, $usage, $attempt, 1, $now);
        quiz_attempt_save_started($quizobj, $usage, $attempt);
        $attemptobj = \mod_quiz\quiz_attempt::create($attempt->id);
        if ($answer !== null) {
            $attemptobj->process_submitted_actions($now, false, [1 => ['answer' => $answer]]);
        }
        if (method_exists($attemptobj, 'process_submit')) {
            // Since Moodle 5.0, submitting and grading are two steps.
            $attemptobj->process_submit($now, false);
            $attemptobj->process_grade_submission($now);
        } else {
            $attemptobj->process_finish($now, false);
        }
        $this->setAdminUser();
    }

    /**
     * Submissions of groups: members see their own, a grader without a group sees none
     * of a group, and a damaged one is passed over.
     */
    public function test_vimipad_submissions(): void {
        global $DB;
        $gen = $this->getDataGenerator();
        $pad = $gen->create_module('vimipad', [
            'course' => $this->course->id, 'collaborationmode' => 1, 'groupmode' => SEPARATEGROUPS,
        ]);
        $member = $gen->create_and_enrol($this->course, 'student');
        $grader = $gen->create_and_enrol($this->course, 'teacher');
        $snapshots = [];
        foreach (['A', 'B'] as $name) {
            $group = $gen->create_group(['courseid' => $this->course->id, 'name' => $name]);
            if ($name === 'A') {
                $gen->create_group_member(['groupid' => $group->id, 'userid' => $member->id]);
            }
            $workspace = $DB->insert_record('vimipad_workspace', (object) [
                'vimipadid' => $pad->id, 'groupid' => $group->id, 'timecreated' => 1, 'timemodified' => 1,
            ]);
            $snapshots[$name] = $DB->insert_record('vimipad_snapshot', (object) [
                'workspaceid' => $workspace, 'revision' => 1, 'submittedby' => $member->id, 'status' => 1,
                'snapshotjson' => self::EMPTY, 'timecreated' => 1,
            ]);
            $DB->set_field('vimipad_workspace', 'submittedsnapshotid', $snapshots[$name], ['id' => $workspace]);
        }
        $source = new vimipad_source((int) $pad->cmid, 'submissions');
        $seen = fn(\stdClass $user): array => array_column($source->get_items((int) $user->id), 'authorname');
        $this->assertSame(['A', 'B'], $seen(get_admin()));
        $this->assertSame(['A'], $seen($member));
        $this->assertSame([], $seen($grader));
        $this->assertSame('A', $source->get_item('vp' . $snapshots['A'], (int) $member->id)->authorname);
        $this->assertNull($source->get_item('vp' . $snapshots['B'], (int) $member->id));
        $DB->set_field('vimipad_snapshot', 'snapshotjson', '7', ['id' => $snapshots['A']]);
        $this->assertSame(['A', 'B'], $seen(get_admin()));
        $this->assertSame([true, false], array_column($source->get_items(), 'damaged'));
    }

    /**
     * Files reach the gallery through the form. What is no map or too large stays out.
     */
    public function test_uploaded_files(): void {
        global $DB, $USER;
        $draft = file_get_unused_draft_itemid();
        $large = '{"nodes":[],"relations":[],"profile":"mindmap","x":"' . str_repeat('x', \mod_vimipad\api\value::MAX_BYTES) . '"}';
        $files = [
            'b.json' => '{"nodes":[],"relations":[],"profile":"conceptmap"}',
            'a.json' => '{"nodes":[],"relations":[],"profile":"mindmap"}',
            'junk.json' => self::JUNK[1], 'bare.json' => self::EMPTY, 'large.json' => $large,
        ];
        foreach ($files as $name => $content) {
            get_file_storage()->create_file_from_string([
                'contextid' => \context_user::instance($USER->id)->id, 'component' => 'user', 'filearea' => 'draft',
                'itemid' => $draft, 'filepath' => '/', 'filename' => $name,
            ], $content);
        }
        $gallery = $this->getDataGenerator()->create_module('vimigallery', [
            'course' => $this->course->id, 'vimijson' => $draft, 'intro' => 'Look here', 'showdescription' => 1,
            'displaymode' => 'course',
        ]);
        $this->assertSame(
            ['upload:a.json' => 'mindmap', 'upload:b.json' => 'conceptmap'],
            $DB->get_records_menu('vimigallery_item', ['galleryid' => $gallery->id], 'sortorder', 'sourcekey, profile')
        );
        $cm = get_fast_modinfo($this->course)->get_cm($gallery->cmid);
        $this->assertSame('course', vimigallery_display_mode($cm));
        $info = vimigallery_get_coursemodule_info($DB->get_record('course_modules', ['id' => $gallery->cmid]));
        $this->assertStringContainsString('Look here', $info->content);
    }

    /**
     * Arranging: numbers that are no map of the gallery change nothing, gaps are closed,
     * and the answer of the web service fits its description.
     */
    public function test_arranging(): void {
        global $DB;
        $gallery = $this->getDataGenerator()->create_module('vimigallery', ['course' => $this->course->id]);
        $ids = [];
        foreach ([3, 9, 9] as $place) {
            $ids[] = (int) $DB->insert_record('vimigallery_item', (object) [
                'galleryid' => $gallery->id, 'sortorder' => $place, 'visible' => 1, 'sourcetype' => 'upload',
                'profile' => 'conceptmap', 'mapjson' => self::EMPTY, 'authorname' => '', 'contenthash' => '', 'timecreated' => 1,
            ]);
        }
        $order = fn(): array => $DB->get_records_menu(
            'vimigallery_item',
            ['galleryid' => $gallery->id],
            'sortorder',
            'id, sortorder'
        );
        curation::normalise((int) $gallery->id);
        $this->assertEquals([$ids[0] => 0, $ids[1] => 1, $ids[2] => 2], $order());
        curation::move((int) $gallery->id, 987654, curation::UP);
        $this->assertEquals([$ids[0] => 0, $ids[1] => 1, $ids[2] => 2], $order());
        $answer = external\reorder::execute((int) $gallery->cmid, [987654, $ids[2]]);
        $answer = \core_external\external_api::clean_returnvalue(external\reorder::execute_returns(), $answer);
        $this->assertSame(['status' => true], $answer);
        $this->assertSame([$ids[2], $ids[0], $ids[1]], array_map('intval', array_keys($order())));
    }

    /**
     * Without a number of comments to reach, the rule is never met.
     */
    public function test_completion_without_a_goal(): void {
        global $DB, $USER;
        $gallery = $this->getDataGenerator()->create_module('vimigallery', [
            'course' => $this->course->id, 'completion' => COMPLETION_TRACKING_AUTOMATIC, 'completioncommentsmin' => 2,
        ]);
        $rule = new completion\custom_completion(get_fast_modinfo($this->course)->get_cm($gallery->cmid), (int) $USER->id);
        $this->assertSame(['completioncommentsmin'], $rule->get_sort_order());
        $this->assertSame(
            ['completioncommentsmin' => get_string('completiondetail:comments', 'mod_vimigallery', 2)],
            $rule->get_custom_rule_descriptions()
        );
        $DB->set_field('vimigallery', 'completioncommentsmin', 0, ['id' => $gallery->id]);
        $this->assertSame(COMPLETION_INCOMPLETE, $rule->get_state('completioncommentsmin'));
    }

    /**
     * Requests about personal data touch the galleries they name and nothing else.
     */
    public function test_privacy_requests_that_do_not_apply(): void {
        global $DB;
        $gen = $this->getDataGenerator();
        $user = $gen->create_user();
        $gallery = $gen->create_module('vimigallery', ['course' => $this->course->id]);
        $page = $gen->create_module('page', ['course' => $this->course->id]);
        $DB->insert_record('vimigallery_item', (object) [
            'galleryid' => $gallery->id, 'sortorder' => 0, 'visible' => 1, 'sourcetype' => 'vimipad', 'profile' => 'conceptmap',
            'mapjson' => self::EMPTY, 'authorname' => 'X', 'contenthash' => '', 'timecreated' => 1, 'sourceuserid' => $user->id,
        ]);
        $contexts = [
            \context_system::instance(), \context_course::instance($this->course->id), \context_module::instance($page->cmid),
        ];
        foreach ($contexts as $context) {
            $userlist = new \core_privacy\local\request\userlist($context, 'mod_vimigallery');
            provider::get_users_in_context($userlist);
            $this->assertSame([], $userlist->get_userids());
            provider::delete_data_for_all_users_in_context($context);
            provider::delete_data_for_users(
                new \core_privacy\local\request\approved_userlist($context, 'mod_vimigallery', [$user->id])
            );
        }
        $list = new \core_privacy\local\request\approved_contextlist($user, 'mod_vimigallery', array_column($contexts, 'id'));
        provider::export_user_data($list);
        provider::delete_data_for_user($list);
        foreach ($contexts as $context) {
            $this->assertFalse(\core_privacy\local\request\writer::with_context($context)->has_any_data());
        }
        $context = \context_module::instance($gallery->cmid);
        provider::delete_data_for_users(new \core_privacy\local\request\approved_userlist($context, 'mod_vimigallery', []));
        $this->assertSame(1, $DB->count_records('vimigallery_item'));

        // The one that does apply.
        provider::delete_data_for_users(
            new \core_privacy\local\request\approved_userlist($context, 'mod_vimigallery', [$user->id])
        );
        $this->assertSame(0, $DB->count_records('vimigallery_item'));
    }
}
