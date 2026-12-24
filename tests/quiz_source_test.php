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

use mod_quiz\question\display_options;
use mod_vimigallery\local\comment_service;
use mod_vimigallery\source\qtype_source;

defined('MOODLE_INTERNAL') || die();

global $CFG;
require_once($CFG->dirroot . '/mod/vimigallery/lib.php');
require_once($CFG->dirroot . '/mod/quiz/locallib.php');

/**
 * Which question a map from a quiz belongs to, also after the quiz has changed.
 *
 * @package    mod_vimigallery
 * @copyright  2026 Ralf Erlebach
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers     \mod_vimigallery\source\qtype_source
 * @covers     \vimigallery_write_items
 */
final class quiz_source_test extends \advanced_testcase {
    /** @var \stdClass The course. */
    private \stdClass $course;

    /** @var \stdClass The quiz. */
    private \stdClass $quiz;

    /** @var \stdClass The question category. */
    private \stdClass $category;

    protected function setUp(): void {
        parent::setUp();
        $this->resetAfterTest();
        $this->setAdminUser();
        $gen = $this->getDataGenerator();
        $this->course = $gen->create_course();
        $this->quiz = $gen->create_module('quiz', ['course' => $this->course->id, 'sumgrades' => 1, 'grade' => 100]);
        $this->category = $gen->get_plugin_generator('core_question')->create_question_category([
            'contextid' => \context_module::instance($this->quiz->cmid)->id,
        ]);
    }

    /**
     * A map with one concept.
     *
     * @param string $label Its label.
     * @return string
     */
    private static function map(string $label): string {
        return json_encode(['nodes' => [['stableid' => 'n1', 'label' => $label]], 'relations' => [], 'profile' => 'conceptmap']);
    }

    /**
     * A question whose model solution says which version it is.
     *
     * @param string $solution The label in the model solution.
     * @return \stdClass
     */
    private function question(string $solution): \stdClass {
        global $DB;
        $question = $this->getDataGenerator()->get_plugin_generator('core_question')
            ->create_question('vimipad', 'stub', ['category' => $this->category->id]);
        $DB->set_field('qtype_vimipad_options', 'referencemap', self::map($solution), ['questionid' => $question->id]);
        return $question;
    }

    /**
     * Make another version of a question.
     *
     * @param \stdClass $question The question.
     * @param string $solution The label in its model solution.
     * @param string $status Whether it is ready or a draft.
     * @return \stdClass The new version.
     */
    private function edit(\stdClass $question, string $solution, string $status = 'ready'): \stdClass {
        global $DB;
        $new = $this->getDataGenerator()->get_plugin_generator('core_question')
            ->update_question(\question_bank::load_question_data($question->id), null, ['status' => $status]);
        $this->assertNotEquals($question->id, $new->id);
        $DB->set_field('qtype_vimipad_options', 'referencemap', self::map($solution), ['questionid' => $new->id]);
        \question_bank::notify_question_edited($new->id);
        return $new;
    }

    /**
     * Make a place in the quiz use one version of its question, or always the latest.
     *
     * @param int $slot The place.
     * @param int|null $version The version, or null for the latest.
     */
    private function pin(int $slot, ?int $version): void {
        global $DB;
        $slotid = $DB->get_field('quiz_slots', 'id', ['quizid' => $this->quiz->id, 'slot' => $slot], MUST_EXIST);
        $DB->set_field('question_references', 'version', $version, [
            'itemid' => $slotid, 'component' => 'mod_quiz', 'questionarea' => 'slot',
        ]);
    }

    /**
     * Attempt the quiz and finish.
     *
     * @param int $userid Who.
     * @param array $answers The answer for each slot.
     * @return \mod_quiz\quiz_attempt
     */
    private function attempt(int $userid, array $answers): \mod_quiz\quiz_attempt {
        global $DB;
        \mod_quiz\quiz_settings::create($this->quiz->id)->get_grade_calculator()->recompute_quiz_sumgrades();
        $settings = \mod_quiz\quiz_settings::create($this->quiz->id, $userid);
        $quba = \question_engine::make_questions_usage_by_activity('mod_quiz', $settings->get_context());
        $quba->set_preferred_behaviour('deferredfeedback');
        $number = 1 + $DB->count_records('quiz_attempts', ['quiz' => $this->quiz->id, 'userid' => $userid]);
        $attempt = quiz_create_attempt($settings, $number, false, time(), false, $userid);
        quiz_start_new_attempt($settings, $quba, $attempt, $number, time());
        quiz_attempt_save_started($settings, $quba, $attempt);
        $attempt = \mod_quiz\quiz_attempt::create($attempt->id);
        $attempt->process_submitted_actions(time(), false, $answers);
        if (method_exists($attempt, 'process_submit')) {
            $attempt->process_submit(time(), false);
            $attempt->process_grade_submission(time());
        } else {
            $attempt->process_finish(time(), false);
        }
        return $attempt;
    }

    /**
     * The labels of the maps a source shows, by identity.
     *
     * @param string $mode The mode.
     * @param int|null $userid The viewer.
     * @return array
     */
    private function shown(string $mode, ?int $userid = null): array {
        $shown = [];
        foreach ((new qtype_source((int) $this->quiz->cmid, $mode))->get_items($userid) as $item) {
            $shown[$item->id] = json_decode($item->mapjson)->nodes[0]->label;
        }
        return $shown;
    }

    /**
     * A place with a fixed version shows the solution of that version. Any other shows
     * that of the latest version, except drafts, as the quiz itself does.
     */
    public function test_version_of_the_solution(): void {
        $fixed = $this->question('fixed 1');
        $latest = $this->question('latest 1');
        quiz_add_quiz_question($fixed->id, $this->quiz);
        quiz_add_quiz_question($latest->id, $this->quiz);
        $this->pin(1, 1);
        $before = $this->shown('reference');
        $this->assertSame(['fixed 1', 'latest 1'], array_values($before));

        $this->edit($fixed, 'fixed 2');
        $latest = $this->edit($latest, 'latest 2');
        $this->edit($latest, 'latest 3', 'draft');
        $after = $this->shown('reference');
        $this->assertSame(['fixed 1', 'latest 2'], array_values($after));
        $this->assertSame(array_keys($before), array_keys($after));

        $this->pin(1, 2);
        $this->assertSame(['fixed 2', 'latest 2'], array_values($this->shown('reference')));
        $this->pin(2, 1);
        $this->assertSame(['fixed 2', 'latest 1'], array_values($this->shown('reference')));
    }

    /**
     * An improved solution stays the same item, with its comments and hidden as it was.
     * It goes when the question is taken out of the quiz.
     */
    public function test_solution_keeps_its_comments(): void {
        global $DB;
        $question = $this->question('first');
        quiz_add_quiz_question($question->id, $this->quiz);
        quiz_add_quiz_question($this->question('other')->id, $this->quiz);
        $gallery = $this->getDataGenerator()->create_module('vimigallery', [
            'course' => $this->course->id, 'sourcetype' => 'qtype', 'qtypesource' => $this->quiz->cmid,
            'sourcemode' => 'reference', 'freshness' => 'static', 'allowcomments' => 1,
        ]);
        $context = \context_module::instance($gallery->cmid);
        $read = fn(): array => array_values($DB->get_records('vimigallery_item', ['galleryid' => $gallery->id], 'sortorder'));
        [$item, $other] = $read();
        comment_service::post(get_coursemodule_from_id('vimigallery', $gallery->cmid), (int) $item->id, 2, 'Good');
        $DB->set_field('vimigallery_item', 'visible', 0, ['id' => $item->id]);

        $this->edit($question, 'second');
        $this->assertSame(0, vimigallery_rebuild_items($gallery->id, $context));
        [$item2, $other2] = $read();
        $this->assertSame([$item->id, '0', $item->sourcekey], [$item2->id, $item2->visible, $item2->sourcekey]);
        $this->assertStringContainsString('second', $item2->mapjson);
        $this->assertEquals($other, $other2);
        $this->assertSame(1, $DB->count_records('vimigallery_comment', ['itemid' => $item->id]));

        // A solution that is unusable for the moment does not cost the copy.
        $DB->set_field('qtype_vimipad_options', 'referencemap', '', []);
        $this->assertSame(2, vimigallery_rebuild_items($gallery->id, $context));
        $this->assertEquals([$item2, $other2], $read());

        \mod_quiz\quiz_settings::create($this->quiz->id)->get_structure()->remove_slot(1);
        $this->assertSame(1, vimigallery_rebuild_items($gallery->id, $context));
        $this->assertEquals([$other2->id], array_column($read(), 'id'));
        $this->assertSame(0, $DB->count_records('vimigallery_comment', ['itemid' => $item->id]));
    }

    /**
     * Questions of other types, missing questions and places filled at random have no
     * model solution, and none of another question is shown in their place.
     */
    public function test_places_without_a_solution(): void {
        global $DB;
        $qgen = $this->getDataGenerator()->get_plugin_generator('core_question');
        $missing = $this->question('missing');
        $this->question('only by chance');
        quiz_add_quiz_question($qgen->create_question('truefalse', null, ['category' => $this->category->id])->id, $this->quiz);
        quiz_add_quiz_question($missing->id, $this->quiz);
        quiz_add_quiz_question($this->question('normal')->id, $this->quiz);
        $this->add_random();
        $DB->delete_records('question', ['id' => $missing->id]);
        $this->assertSame(['normal'], array_values($this->shown('reference')));
    }

    /**
     * Add a place that is filled at random from the category.
     */
    private function add_random(): void {
        $structure = \mod_quiz\quiz_settings::create($this->quiz->id)->get_structure();
        $structure->add_random_questions(0, 1, ['filter' => ['category' => [
            'jointype' => \core\output\datafilter::JOINTYPE_ANY,
            'values' => [$this->category->id],
            'filteroptions' => ['includesubcategories' => false],
        ]]]);
    }

    /**
     * An answer belongs to the question that was attempted, also if it was drawn at
     * random and has changed since.
     */
    public function test_answers_of_the_past(): void {
        $learner = $this->getDataGenerator()->create_and_enrol($this->course, 'student');
        $qgen = $this->getDataGenerator()->get_plugin_generator('core_question');
        $question = $this->question('solution');
        $this->add_random();
        quiz_add_quiz_question($qgen->create_question('truefalse', null, ['category' => $this->category->id])->id, $this->quiz);
        // The true or false question must not be drawn.
        $attempt = $this->attempt((int) $learner->id, [1 => ['answer' => self::map('answer')], 2 => ['answer' => 1]]);
        $before = $this->shown('submissions');
        $this->assertSame(['qa' . $attempt->get_attemptid() . '_1' => 'answer'], $before);

        // The question gets a new version. Another one is drawn next time.
        $this->edit($question, 'another solution');
        $this->assertSame($before, $this->shown('submissions'));
        $this->assertSame($before, $this->shown('submissions', (int) $learner->id));

        // The attempt is what counts, for the copies too.
        $source = new qtype_source((int) $this->quiz->cmid, 'submissions');
        $key = array_key_first($before);
        $foreign = ['qa' . $attempt->get_attemptid() . '_7', 'qa999999_1', 'qe1', ''];
        $this->assertSame([$key], $source->withheld([$key, ...$foreign], 2));
        quiz_delete_attempt($attempt->get_attemptid(), $this->quiz);
        $this->assertSame([], $source->withheld([$key], 2));
        $this->assertSame([], $this->shown('submissions'));
    }

    /**
     * Learners see their own answers here only while the quiz shows them too.
     */
    public function test_own_answers_follow_the_review_options(): void {
        global $DB;
        $gen = $this->getDataGenerator();
        $learner = (int) $gen->create_and_enrol($this->course, 'student')->id;
        $teacher = (int) $gen->create_and_enrol($this->course, 'teacher')->id;
        quiz_add_quiz_question($this->question('solution')->id, $this->quiz);
        $this->attempt($learner, [1 => ['answer' => self::map('answer')]]);
        $review = fn(int $when): bool => $DB->set_field('quiz', 'reviewattempt', $when, ['id' => $this->quiz->id]);

        $review(display_options::IMMEDIATELY_AFTER);
        $this->assertCount(1, $this->shown('submissions', $learner));
        $review(display_options::LATER_WHILE_OPEN | display_options::AFTER_CLOSE);
        $this->assertCount(0, $this->shown('submissions', $learner));
        $this->assertCount(1, $this->shown('submissions', $teacher));

        // Somebody with more time is not done when the others are.
        $review(display_options::AFTER_CLOSE);
        $DB->set_field('quiz', 'timeclose', time() - 60, ['id' => $this->quiz->id]);
        $this->assertCount(1, $this->shown('submissions', $learner));
        \mod_quiz\quiz_settings::create($this->quiz->id)->get_override_manager()->save_override([
            'userid' => $learner, 'timeclose' => time() + 3600,
        ]);
        $this->assertCount(0, $this->shown('submissions', $learner));

        // Later on it takes the right to look back.
        $review(display_options::LATER_WHILE_OPEN);
        $DB->set_field('quiz_attempts', 'timefinish', time() - 3600, ['quiz' => $this->quiz->id]);
        $this->assertCount(1, $this->shown('submissions', $learner));
        $role = $DB->get_field('role', 'id', ['shortname' => 'student']);
        assign_capability(
            'mod/quiz:reviewmyattempts',
            CAP_PROHIBIT,
            $role,
            \context_module::instance($this->quiz->cmid)->id,
            true
        );
        $this->assertCount(0, $this->shown('submissions', $learner));
    }

    /**
     * Separate groups count within the grouping of the quiz, as in its reports.
     */
    public function test_groups_outside_the_grouping(): void {
        global $DB;
        $gen = $this->getDataGenerator();
        quiz_add_quiz_question($this->question('solution')->id, $this->quiz);
        $grouping = $gen->create_grouping(['courseid' => $this->course->id]);
        $tutor = $gen->create_and_enrol($this->course, 'teacher');
        $learners = [];
        foreach (['inside', 'outside'] as $name) {
            $group = $gen->create_group(['courseid' => $this->course->id]);
            $learners[$name] = $gen->create_and_enrol($this->course, 'student');
            groups_add_member($group->id, $learners[$name]->id);
            groups_add_member($group->id, $tutor->id);
            if ($name === 'inside') {
                groups_assign_grouping($grouping->id, $group->id);
            }
            $this->attempt((int) $learners[$name]->id, [1 => ['answer' => self::map($name)]]);
        }
        $DB->update_record('course_modules', (object) [
            'id' => $this->quiz->cmid, 'groupmode' => SEPARATEGROUPS, 'groupingid' => $grouping->id,
        ]);
        rebuild_course_cache($this->course->id, true);
        $this->assertSame(['inside'], array_values($this->shown('submissions', (int) $tutor->id)));
        $this->assertCount(2, $this->shown('submissions'));
    }
}
