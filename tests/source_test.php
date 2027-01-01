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

use mod_vimigallery\source\datafield_source;

/**
 * Tests for the datafield gallery source and its visibility rules.
 *
 * @package    mod_vimigallery
 * @copyright  2026 Ralf Erlebach
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers     \mod_vimigallery\source\datafield_source
 * @covers     \mod_vimigallery\source\map_table
 */
final class source_test extends \advanced_testcase {
    /** @var string A minimal valid map value. */
    private string $map;

    /**
     * A valid map JSON for entries.
     *
     * @return string
     */
    private function map(): string {
        return json_encode([
            'profile' => 'conceptmap',
            'nodes' => [['stableid' => 'a', 'label' => 'X']],
            'relations' => [],
        ]);
    }

    /**
     * Skip the test unless an optional peer plugin is installed.
     *
     * The datafield and qtype integrations are optional peers; in an environment
     * where only mod_vimipad is present as a dependency (as in this plugin's own
     * CI) their tests are skipped rather than failed.
     *
     * @param string $relpath A file that exists only when the peer is installed.
     * @param string $name The peer plugin name, for the skip message.
     * @return void
     */
    private function require_peer(string $relpath, string $name): void {
        global $CFG;
        if (!file_exists($CFG->dirroot . '/' . $relpath)) {
            $this->markTestSkipped($name . ' is not installed in this environment.');
        }
    }

    /**
     * Create a submitted individual workspace with the given map.
     *
     * @param int $vimipadid The activity instance id.
     * @param int $userid The submitting user.
     * @param int $groupid The group id, or 0 for an individual workspace.
     * @return void
     */
    private function submit(int $vimipadid, int $userid, int $groupid = 0): void {
        global $DB;
        $wsid = $DB->insert_record('vimipad_workspace', (object) [
            'vimipadid' => $vimipadid,
            'userid' => $groupid ? null : $userid,
            'groupid' => $groupid ?: null,
            'name' => '',
            'currentrevision' => 1,
            'submittedsnapshotid' => null,
            'locked' => 0,
            'timecreated' => time(),
            'timemodified' => time(),
        ]);
        $sid = $DB->insert_record('vimipad_snapshot', (object) [
            'workspaceid' => $wsid,
            'revision' => 1,
            'snapshotjson' => $this->map(),
            'submittedby' => $userid,
            'status' => 1,
            'cohortjson' => '',
            'timecreated' => time(),
        ]);
        $DB->set_field('vimipad_workspace', 'submittedsnapshotid', $sid, ['id' => $wsid]);
    }

    /**
     * Have a user complete a quiz attempt answering the first slot with a map.
     *
     * @param \stdClass $quiz The quiz instance.
     * @param int $userid The attempting user.
     * @param string $map The map JSON answer.
     * @return void
     */
    private function submit_attempt(\stdClass $quiz, int $userid, string $map): void {
        $quizobj = \mod_quiz\quiz_settings::create($quiz->id, $userid);
        $quba = \question_engine::make_questions_usage_by_activity('mod_quiz', $quizobj->get_context());
        $quba->set_preferred_behaviour($quizobj->get_quiz()->preferredbehaviour);
        $timenow = time();
        $attempt = quiz_create_attempt($quizobj, 1, false, $timenow, false, $userid);
        quiz_start_new_attempt($quizobj, $quba, $attempt, 1, $timenow);
        quiz_attempt_save_started($quizobj, $quba, $attempt);
        $attemptobj = \mod_quiz\quiz_attempt::create($attempt->id);
        $attemptobj->process_submitted_actions($timenow, false, [1 => ['answer' => $map]]);
        if (method_exists($attemptobj, 'process_submit')) {
            // Since Moodle 5.0, submitting and grading are two steps.
            $attemptobj->process_submit($timenow, false);
            $attemptobj->process_grade_submission($timenow);
        } else {
            $attemptobj->process_finish($timenow, false);
        }
    }

    /**
     * Unapproved entries are hidden from ordinary viewers but visible to owners
     * and to users who may approve.
     *
     * @return void
     */
    public function test_approval_visibility(): void {
        $this->require_peer('mod/data/field/vimipad/field.class.php', 'datafield_vimipad');
        $this->resetAfterTest();
        $gen = $this->getDataGenerator();

        $course = $gen->create_course();
        $data = $gen->create_module('data', ['course' => $course->id, 'approval' => 1]);
        $cm = get_coursemodule_from_instance('data', $data->id);

        /** @var \mod_data_generator $dgen */
        $dgen = $gen->get_plugin_generator('mod_data');
        $field = $dgen->create_field(
            (object) ['type' => 'vimipad', 'name' => 'Map', 'dataid' => $data->id],
            $data
        );
        $fieldid = $field->field->id;

        $student1 = $gen->create_and_enrol($course, 'student');
        $student2 = $gen->create_and_enrol($course, 'student');
        $teacher = $gen->create_and_enrol($course, 'editingteacher');

        $dgen->create_entry($data, [$fieldid => $this->map()], 0, [], ['approved' => true], $student1->id);
        $dgen->create_entry($data, [$fieldid => $this->map()], 0, [], ['approved' => false], $student1->id);

        $source = new datafield_source($cm->id, $fieldid);

        // Another student sees only the approved entry.
        $this->assertCount(1, $source->get_items($student2->id));
        // The owner sees their own unapproved entry too.
        $this->assertCount(2, $source->get_items($student1->id));
        // A teacher who may approve sees both.
        $this->assertCount(2, $source->get_items($teacher->id));
    }

    /**
     * Separate groups hide entries from users who are not in the group.
     *
     * @return void
     */
    public function test_separate_groups_visibility(): void {
        $this->require_peer('mod/data/field/vimipad/field.class.php', 'datafield_vimipad');
        $this->resetAfterTest();
        $gen = $this->getDataGenerator();

        $course = $gen->create_course();
        // SEPARATEGROUPS = 1, forced.
        $data = $gen->create_module('data', [
            'course' => $course->id,
            'groupmode' => SEPARATEGROUPS,
            'groupmodeforce' => 1,
        ]);
        $cm = get_coursemodule_from_instance('data', $data->id);

        /** @var \mod_data_generator $dgen */
        $dgen = $gen->get_plugin_generator('mod_data');
        $field = $dgen->create_field(
            (object) ['type' => 'vimipad', 'name' => 'Map', 'dataid' => $data->id],
            $data
        );
        $fieldid = $field->field->id;

        $group1 = $gen->create_group(['courseid' => $course->id]);
        $group2 = $gen->create_group(['courseid' => $course->id]);

        $ingroup1 = $gen->create_and_enrol($course, 'student');
        $ingroup2 = $gen->create_and_enrol($course, 'student');
        $gen->create_group_member(['groupid' => $group1->id, 'userid' => $ingroup1->id]);
        $gen->create_group_member(['groupid' => $group2->id, 'userid' => $ingroup2->id]);

        $dgen->create_entry($data, [$fieldid => $this->map()], $group1->id, [], null, $ingroup1->id);

        $source = new datafield_source($cm->id, $fieldid);

        // The group-1 member sees the group-1 entry.
        $this->assertCount(1, $source->get_items($ingroup1->id));
        // The group-2 member does not.
        $this->assertCount(0, $source->get_items($ingroup2->id));
    }

    /**
     * What the database keeps from a learner the gallery keeps from them as well: before
     * it opens and after it closes, as long as entries of their own are missing, and
     * entries of groups outside its grouping.
     */
    public function test_database_rules(): void {
        global $DB;
        $this->require_peer('mod/data/field/vimipad/field.class.php', 'datafield_vimipad');
        $this->resetAfterTest();
        $gen = $this->getDataGenerator();
        $course = $gen->create_course();
        $data = $gen->create_module('data', ['course' => $course->id]);
        $dgen = $gen->get_plugin_generator('mod_data');
        $fieldid = $dgen->create_field((object) ['type' => 'vimipad', 'name' => 'Map', 'dataid' => $data->id], $data)->field->id;
        $learner = $gen->create_and_enrol($course, 'student');
        $other = $gen->create_and_enrol($course, 'student');
        $teacher = $gen->create_and_enrol($course, 'editingteacher');
        foreach ([$learner, $other, $other] as $owner) {
            $dgen->create_entry($data, [$fieldid => $this->map()], 0, [], null, $owner->id);
        }
        $source = new datafield_source((int) $data->cmid, (int) $fieldid);
        $seen = fn(\stdClass $user): array => array_column($source->get_items((int) $user->id), 'sourceuserid');
        $all = [(int) $learner->id, (int) $other->id, (int) $other->id];
        $set = fn(array $values) => $DB->update_record('data', (object) (['id' => $data->id] + $values));
        $this->assertSame($all, $seen($learner));

        foreach ([['timeavailablefrom', time() + 3600], ['timeavailableto', time() - 3600]] as [$field, $time]) {
            $set([$field => $time]);
            $this->assertSame([], $seen($learner), $field);
            $this->assertSame($all, $seen($teacher), $field);
            $set([$field => 0]);
        }

        // One entry is not enough for two, two are.
        $set(['requiredentriestoview' => 2]);
        $this->assertSame([(int) $learner->id], $seen($learner));
        $this->assertSame($all, $seen($other));
        $this->assertSame($all, $seen($teacher));
        $set(['requiredentriestoview' => 0]);

        // Two groups, one of them in the grouping of the database. The learner is in both.
        $grouping = $gen->create_grouping(['courseid' => $course->id]);
        $groups = [];
        foreach (['inside', 'outside'] as $name) {
            $groups[$name] = $gen->create_group(['courseid' => $course->id]);
            groups_add_member($groups[$name]->id, $learner->id);
        }
        groups_assign_grouping($grouping->id, $groups['inside']->id);
        [$first, $second, $third] = array_keys($DB->get_records('data_records', ['dataid' => $data->id], 'id'));
        $DB->set_field('data_records', 'groupid', $groups['inside']->id, ['id' => $first]);
        $DB->set_field('data_records', 'groupid', $groups['outside']->id, ['id' => $second]);
        $DB->update_record('course_modules', (object) [
            'id' => $data->cmid, 'groupmode' => SEPARATEGROUPS, 'groupingid' => $grouping->id,
        ]);
        rebuild_course_cache($course->id, true);
        $this->assertSame(['df' . $first, 'df' . $third], array_column($source->get_items((int) $learner->id), 'id'));
        $this->assertCount(3, $seen($teacher));
    }

    /**
     * A wrong or non-ViMi field id yields nothing rather than leaking content.
     *
     * @return void
     */
    public function test_invalid_field_returns_empty(): void {
        $this->require_peer('mod/data/field/vimipad/field.class.php', 'datafield_vimipad');
        $this->resetAfterTest();
        $gen = $this->getDataGenerator();

        $course = $gen->create_course();
        $data = $gen->create_module('data', ['course' => $course->id]);
        $cm = get_coursemodule_from_instance('data', $data->id);
        $teacher = $gen->create_and_enrol($course, 'editingteacher');

        // Field id 0 does not exist.
        $source = new datafield_source($cm->id, 0);
        $this->assertSame([], $source->get_items($teacher->id));
    }

    /**
     * Reference mode exposes model solutions only to users who may grade.
     *
     * @return void
     */
    public function test_qtype_reference_visibility(): void {
        global $DB, $CFG;
        $this->require_peer('question/type/vimipad/tests/helper.php', 'qtype_vimipad');
        require_once($CFG->dirroot . '/mod/quiz/locallib.php');
        $this->resetAfterTest();
        $gen = $this->getDataGenerator();

        $course = $gen->create_course();
        $quiz = $gen->create_module('quiz', ['course' => $course->id]);
        $cm = get_coursemodule_from_instance('quiz', $quiz->id);

        /** @var \core_question_generator $qgen */
        $qgen = $gen->get_plugin_generator('core_question');
        $cat = $qgen->create_question_category();
        $question = $qgen->create_question('vimipad', 'stub', ['category' => $cat->id]);

        // Give the question a model solution and place it in the quiz.
        $DB->set_field('qtype_vimipad_options', 'referencemap', $this->map(), ['questionid' => $question->id]);
        quiz_add_quiz_question($question->id, $quiz);

        $teacher = $gen->create_and_enrol($course, 'editingteacher');
        $student = $gen->create_and_enrol($course, 'student');

        $source = new \mod_vimigallery\source\qtype_source($cm->id, 'reference');

        // A grader sees the model solution.
        $this->assertCount(1, $source->get_items($teacher->id));
        // A student does not.
        $this->assertCount(0, $source->get_items($student->id));
    }
    /**
     * Submissions mode: learners see only their own; graders see all.
     *
     * @covers \mod_vimigallery\source\vimipad_source
     * @return void
     */
    public function test_vimipad_submissions_visibility(): void {
        $this->resetAfterTest();
        $gen = $this->getDataGenerator();

        $course = $gen->create_course();
        $vimipad = $gen->create_module('vimipad', ['course' => $course->id]);
        $cm = get_coursemodule_from_instance('vimipad', $vimipad->id);

        $student1 = $gen->create_and_enrol($course, 'student');
        $student2 = $gen->create_and_enrol($course, 'student');
        $teacher = $gen->create_and_enrol($course, 'editingteacher');

        $this->submit($vimipad->id, $student1->id);
        $this->submit($vimipad->id, $student2->id);

        $source = new \mod_vimigallery\source\vimipad_source($cm->id, 'submissions');

        $this->assertCount(2, $source->get_items($teacher->id));
        $this->assertCount(1, $source->get_items($student1->id));
        $this->assertCount(1, $source->get_items($student2->id));
    }

    /**
     * With separate groups a teacher finds in the gallery exactly those submissions that the
     * activity itself shows them: of their own groups, and of the members of these.
     */
    public function test_vimipad_submissions_in_separate_groups(): void {
        global $DB;
        $this->resetAfterTest();
        $gen = $this->getDataGenerator();
        $course = $gen->create_course(['groupmode' => SEPARATEGROUPS, 'groupmodeforce' => 1]);
        $vimipad = $gen->create_module('vimipad', ['course' => $course->id]);
        $cm = get_coursemodule_from_instance('vimipad', $vimipad->id);
        $users = [];
        foreach (['A', 'B'] as $name) {
            $group = $gen->create_group(['courseid' => $course->id, 'name' => "Group $name"]);
            foreach (['student', 'teacher'] as $role) {
                $users[$name . $role] = $gen->create_and_enrol($course, $role, ['firstname' => $name . $role]);
                $gen->create_group_member(['groupid' => $group->id, 'userid' => $users[$name . $role]->id]);
            }
            $this->submit($vimipad->id, $users[$name . 'student']->id);
            $this->submit($vimipad->id, 0, $group->id);
        }
        $users['loner'] = $gen->create_and_enrol($course, 'teacher');
        $users['editor'] = $gen->create_and_enrol($course, 'editingteacher');

        $source = new \mod_vimigallery\source\vimipad_source($cm->id, 'submissions');
        $seen = function (string $name) use ($source, $users): array {
            $authors = array_column($source->get_items((int) $users[$name]->id), 'authorname');
            $this->assertSame($authors, array_column($source->get_outline((int) $users[$name]->id), 'authorname'));
            return $authors;
        };
        foreach (['A', 'B'] as $name) {
            $own = [fullname($users[$name . 'student']), "Group $name"];
            $this->assertEqualsCanonicalizing($own, $seen($name . 'teacher'));
            $this->assertEqualsCanonicalizing($own, $seen($name . 'student'));
        }
        $this->assertSame([], $seen('loner'));
        $this->assertCount(4, $seen('editor'));

        // The group is gone, its work is not.
        groups_delete_group($group);
        $this->assertContains(get_string('groupdeleted', 'mod_vimipad'), $seen('editor'));
        // A copy of a submission that somebody does not see is kept when they refresh.
        $keys = array_map(static fn(string $id): string => "vp$id", $DB->get_fieldset_select('vimipad_snapshot', 'id', '1 = 1'));
        $this->assertEqualsCanonicalizing($keys, $source->withheld($keys, (int) $users['Ateacher']->id));
    }

    /**
     * Reference mode: model solution is shown to graders only.
     *
     * @covers \mod_vimigallery\source\vimipad_source
     * @return void
     */
    public function test_vimipad_reference_visibility(): void {
        global $DB;
        $this->resetAfterTest();
        $gen = $this->getDataGenerator();

        $course = $gen->create_course();
        $vimipad = $gen->create_module('vimipad', ['course' => $course->id]);
        $cm = get_coursemodule_from_instance('vimipad', $vimipad->id);
        $DB->set_field('vimipad', 'referencemapjson', $this->map(), ['id' => $vimipad->id]);

        $student = $gen->create_and_enrol($course, 'student');
        $teacher = $gen->create_and_enrol($course, 'editingteacher');

        $source = new \mod_vimigallery\source\vimipad_source($cm->id, 'reference');

        $this->assertCount(1, $source->get_items($teacher->id));
        $this->assertEquals($source->get_items($teacher->id)[0], $source->get_item('vp0', $teacher->id));
        $this->assertNull($source->get_item('vp0', $student->id));
        $this->assertNull($source->get_item('vp1', $teacher->id));
        $this->assertCount(0, $source->get_items($student->id));
    }
    /**
     * Qtype submissions: learners see only their own; graders see all.
     *
     * @covers \mod_vimigallery\source\qtype_source
     * @return void
     */
    public function test_qtype_submissions_visibility(): void {
        global $CFG;
        $this->require_peer('question/type/vimipad/tests/helper.php', 'qtype_vimipad');
        require_once($CFG->dirroot . '/mod/quiz/locallib.php');
        $this->resetAfterTest();
        $gen = $this->getDataGenerator();

        $course = $gen->create_course();
        $quizgen = $gen->get_plugin_generator('mod_quiz');
        $quiz = $quizgen->create_instance(['course' => $course->id, 'grade' => 100.0, 'sumgrades' => 1]);
        $cm = get_coursemodule_from_instance('quiz', $quiz->id);

        $qgen = $gen->get_plugin_generator('core_question');
        $cat = $qgen->create_question_category();
        $question = $qgen->create_question('vimipad', 'stub', ['category' => $cat->id]);
        quiz_add_quiz_question($question->id, $quiz);

        $student1 = $gen->create_and_enrol($course, 'student');
        $student2 = $gen->create_and_enrol($course, 'student');
        $teacher = $gen->create_and_enrol($course, 'editingteacher');

        $this->submit_attempt($quiz, (int) $student1->id, $this->map());

        $source = new \mod_vimigallery\source\qtype_source($cm->id, 'submissions');

        $this->assertCount(1, $source->get_items($teacher->id));
        $this->assertCount(1, $source->get_items($student1->id));
        $this->assertCount(0, $source->get_items($student2->id));
    }

    /**
     * Whoever grades one group sees the answers of that group, and somebody without
     * a group none but their own.
     */
    public function test_qtype_submissions_in_separate_groups(): void {
        global $CFG;
        $this->require_peer('question/type/vimipad/tests/helper.php', 'qtype_vimipad');
        require_once($CFG->dirroot . '/mod/quiz/locallib.php');
        $this->resetAfterTest();
        $gen = $this->getDataGenerator();
        $course = $gen->create_course();
        $quiz = $gen->get_plugin_generator('mod_quiz')->create_instance([
            'course' => $course->id, 'grade' => 100.0, 'sumgrades' => 1, 'groupmode' => SEPARATEGROUPS,
        ]);
        $cm = get_coursemodule_from_instance('quiz', $quiz->id);
        $questions = $gen->get_plugin_generator('core_question');
        $question = $questions->create_question('vimipad', 'stub', ['category' => $questions->create_question_category()->id]);
        quiz_add_quiz_question($question->id, $quiz);

        $users = [];
        foreach (['A', 'B'] as $name) {
            $group = $gen->create_group(['courseid' => $course->id]);
            foreach (['student', 'teacher'] as $role) {
                $users[$name . $role] = $gen->create_and_enrol($course, $role);
                $gen->create_group_member(['groupid' => $group->id, 'userid' => $users[$name . $role]->id]);
            }
            $this->submit_attempt($quiz, (int) $users[$name . 'student']->id, $this->map());
        }
        $loner = $gen->create_and_enrol($course, 'teacher');
        $editor = $gen->create_and_enrol($course, 'editingteacher');

        $source = new \mod_vimigallery\source\qtype_source($cm->id, 'submissions');
        $seen = fn(\stdClass $user): array => array_column($source->get_items((int) $user->id), 'sourceuserid');
        foreach (['A', 'B'] as $name) {
            $own = [(int) $users[$name . 'student']->id];
            $this->assertSame($own, $seen($users[$name . 'teacher']));
            $this->assertSame($own, $seen($users[$name . 'student']));
        }
        $this->assertSame([], $seen($loner));
        $this->assertCount(2, $seen($editor));

        // A hidden quiz shows nothing to students.
        set_coursemodule_visible($cm->id, 0);
        $this->assertSame([], $seen($users['Astudent']));
    }

    /**
     * A source that is gone is empty, not an error.
     */
    public function test_missing_activity(): void {
        $this->resetAfterTest();
        $this->setAdminUser();
        foreach (['qtype_source', 'vimipad_source'] as $class) {
            $class = '\\mod_vimigallery\\source\\' . $class;
            foreach (['reference', 'submissions', 'working'] as $mode) {
                $this->assertSame([], (new $class(987654, $mode))->get_items());
            }
        }
        $this->assertSame([], (new datafield_source(987654, 1))->get_items());
    }
}
