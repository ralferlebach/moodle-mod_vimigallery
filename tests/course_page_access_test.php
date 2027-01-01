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
require_once($CFG->dirroot . '/course/externallib.php');

/**
 * Who gets to see what is in a gallery that is part of the course page.
 *
 * Moodle prints the course page and its web service hands out the contents of the course.
 * Both also list activities that somebody cannot open, with the reason why. The maps, names
 * and comments must not come along. All tests look at what Moodle itself delivers, as people
 * with the rights they have, and not at the callback.
 *
 * @package    mod_vimigallery
 * @copyright  2026 Ralf Erlebach
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers     ::vimigallery_cm_info_view
 * @covers     \mod_vimigallery\external\get_item
 * @covers     \mod_vimigallery\external\post_comment
 */
final class course_page_access_test extends \advanced_testcase {
    /** @var string Starts every text that is for those who may open the gallery only. */
    private const SECRET = 'SECRET';

    /** @var \stdClass The course. */
    private \stdClass $course;

    /** @var array<string,\stdClass> The galleries, by source, mode and freshness. */
    private array $galleries = [];

    /** @var \stdClass[] Two groups. */
    private array $groups = [];

    /**
     * A map that says it is secret.
     *
     * @param string $label The rest of its label.
     * @return string
     */
    private static function map(string $label): string {
        return json_encode([
            'nodes' => [['stableid' => 'n1', 'label' => self::SECRET . 'MAP' . $label]],
            'relations' => [],
            'profile' => 'conceptmap',
        ]);
    }

    /**
     * A course with a gallery for every source and mode, each with a comment.
     */
    protected function setUp(): void {
        global $DB;
        parent::setUp();
        $this->resetAfterTest();
        $this->setAdminUser();
        $gen = $this->getDataGenerator();
        $this->course = $gen->create_course(['enablecompletion' => 1]);
        $this->groups = [
            $gen->create_group(['courseid' => $this->course->id]), $gen->create_group(['courseid' => $this->course->id]),
        ];
        $author = $gen->create_user(['firstname' => self::SECRET . 'AUTHOR', 'lastname' => 'X']);
        $gen->enrol_user($author->id, $this->course->id, 'student');

        $sources = [
            'vimipad' => [['reference', 'submissions', 'working'], ['vimipadsource' => $this->make_pad($author)]],
            'qtype' => [['reference', 'submissions'], ['qtypesource' => $this->make_quiz($author)]],
            'datafield' => [['reference'], ['datafieldsource' => $this->make_database($author)]],
        ];
        foreach ($sources as $sourcetype => [$modes, $settings]) {
            foreach ($modes as $mode) {
                foreach (['live', 'static', 'snapshot'] as $freshness) {
                    $settings += ['sourcetype' => $sourcetype];
                    $settings = ['sourcemode' => $mode, 'freshness' => $freshness] + $settings;
                    $this->make_gallery("$sourcetype $mode $freshness", $settings);
                }
            }
        }
        $this->make_gallery('upload', []);
        foreach ($this->galleries as $name => $gallery) {
            if (!str_ends_with($name, 'live')) {
                $itemid = $DB->get_field('vimigallery_item', 'id', ['galleryid' => $gallery->id], MUST_EXIST);
                local\comment_service::post(
                    get_coursemodule_from_id('vimigallery', $gallery->cmid),
                    (int) $itemid,
                    (int) $author->id,
                    self::SECRET . 'COMMENT'
                );
            }
        }
        // By somebody else, to tell the names apart.
        $reader = $gen->create_user(['firstname' => self::SECRET . 'COMMENT', 'lastname' => 'X']);
        $DB->set_field('vimigallery_comment', 'userid', $reader->id);
    }

    /**
     * Add a gallery to the course page.
     *
     * @param string $name What it shows.
     * @param array $settings Its source.
     */
    private function make_gallery(string $name, array $settings): void {
        global $DB;
        $gallery = $this->getDataGenerator()->create_module('vimigallery', $settings + [
            'course' => $this->course->id, 'name' => "Gallery $name", 'displaymode' => 'course', 'showdescription' => 1,
            'intro' => 'Introduction', 'showauthors' => 1, 'allowcomments' => 1, 'enablecompare' => 1,
        ]);
        if ($settings === []) {
            $DB->insert_record('vimigallery_item', (object) [
                'galleryid' => $gallery->id, 'sortorder' => 0, 'visible' => 1, 'sourcetype' => 'upload', 'profile' => 'conceptmap',
                'mapjson' => self::map(''), 'authorname' => self::SECRET . 'AUTHOR', 'contenthash' => '', 'timecreated' => 1,
                'sourcekey' => 'upload:a',
            ]);
        }
        $this->galleries[$name] = $gallery;
    }

    /**
     * An activity with a model solution, a map and a submission.
     *
     * @param \stdClass $author Whose map.
     * @return int The course module id.
     */
    private function make_pad(\stdClass $author): int {
        global $DB;
        $gen = $this->getDataGenerator();
        $pad = $gen->create_module('vimipad', ['course' => $this->course->id]);
        $DB->set_field('vimipad', 'referencemapjson', self::map('REFERENCE'), ['id' => $pad->id]);
        $workspace = $gen->get_plugin_generator('mod_vimipad')->create_workspace($pad, (int) $author->id, [
            ['stableid' => 'node_aaaaaaaaaaa1', 'label' => self::SECRET . 'MAPWORKING'],
        ]);
        $snapshot = $DB->insert_record('vimipad_snapshot', (object) [
            'workspaceid' => $workspace->id, 'revision' => 1, 'submittedby' => $author->id, 'status' => 1,
            'timecreated' => time(), 'snapshotjson' => self::map('SUBMITTED'),
        ]);
        $DB->set_field('vimipad_workspace', 'submittedsnapshotid', $snapshot, ['id' => $workspace->id]);
        return (int) $pad->cmid;
    }

    /**
     * A quiz with a question and an answer.
     *
     * @param \stdClass $author Whose answer.
     * @return int The course module id.
     */
    private function make_quiz(\stdClass $author): int {
        global $DB;
        $gen = $this->getDataGenerator();
        $quiz = $gen->create_module('quiz', ['course' => $this->course->id, 'sumgrades' => 1, 'grade' => 100]);
        $questions = $gen->get_plugin_generator('core_question');
        $category = $questions->create_question_category(['contextid' => \context_module::instance($quiz->cmid)->id]);
        $question = $questions->create_question('vimipad', 'stub', ['category' => $category->id]);
        $DB->set_field('qtype_vimipad_options', 'referencemap', self::map('SOLUTION'), ['questionid' => $question->id]);
        quiz_add_quiz_question($question->id, $quiz);
        \mod_quiz\quiz_settings::create($quiz->id)->get_grade_calculator()->recompute_quiz_sumgrades();
        $settings = \mod_quiz\quiz_settings::create($quiz->id, $author->id);
        $quba = \question_engine::make_questions_usage_by_activity('mod_quiz', $settings->get_context());
        $quba->set_preferred_behaviour('deferredfeedback');
        $attempt = quiz_create_attempt($settings, 1, false, time(), false, $author->id);
        quiz_start_new_attempt($settings, $quba, $attempt, 1, time());
        quiz_attempt_save_started($settings, $quba, $attempt);
        \mod_quiz\quiz_attempt::create($attempt->id)
            ->process_submitted_actions(time(), false, [1 => ['answer' => self::map('ANSWER')]]);
        $DB->set_field('quiz_attempts', 'state', 'finished', ['id' => $attempt->id]);
        return (int) $quiz->cmid;
    }

    /**
     * A database with an entry.
     *
     * @param \stdClass $author Whose entry.
     * @return string The course module id and the id of the field.
     */
    private function make_database(\stdClass $author): string {
        global $DB;
        $data = $this->getDataGenerator()->create_module('data', ['course' => $this->course->id]);
        $fieldid = $DB->insert_record('data_fields', (object) [
            'dataid' => $data->id, 'type' => 'vimipad', 'name' => 'Map', 'description' => '',
        ]);
        $recordid = $DB->insert_record('data_records', (object) [
            'dataid' => $data->id, 'userid' => $author->id, 'groupid' => 0, 'approved' => 1,
            'timecreated' => time(), 'timemodified' => time(),
        ]);
        $DB->insert_record('data_content', (object) [
            'fieldid' => $fieldid, 'recordid' => $recordid, 'content' => self::map('ENTRY'),
        ]);
        return $data->cmid . ':' . $fieldid;
    }

    /**
     * Change the course modules of all galleries.
     *
     * @param array $values The new values.
     */
    private function change(array $values): void {
        global $DB;
        foreach ($this->galleries as $gallery) {
            $DB->update_record('course_modules', (object) (['id' => $gallery->cmid] + $values));
        }
        rebuild_course_cache($this->course->id, true);
        $this->course = get_course($this->course->id);
    }

    /**
     * Everything Moodle tells the current user about the course.
     *
     * @return string[] The course page with what it hands to JavaScript, and the answer of the web service.
     */
    private function delivered(): array {
        global $OUTPUT, $PAGE;
        // Another person, another request: nothing of the last one may be left.
        get_fast_modinfo(0, 0, true);
        \core_courseformat\base::reset_course_cache($this->course->id);
        $PAGE = new \moodle_page();
        $PAGE->set_url('/course/view.php', ['id' => $this->course->id]);
        $PAGE->set_course($this->course);
        $PAGE->set_pagelayout('course');
        $OUTPUT = $PAGE->get_renderer('core');
        $header = $OUTPUT->header();
        $format = course_get_format($this->course);
        $content = $format->get_output_classname('content');
        $page = $header . $format->get_renderer($PAGE)->render(new $content($format)) . $OUTPUT->footer();
        // The footer is filled in at the end of a request.
        $page .= $PAGE->requires->get_end_code();
        $answer = \core_external\external_api::clean_returnvalue(
            \core_course_external::get_course_contents_returns(),
            \core_course_external::get_course_contents($this->course->id)
        );
        return ['page' => $page, 'service' => json_encode($answer)];
    }

    /**
     * Nothing from any gallery reaches the current user, on no way.
     *
     * @param bool $announced Whether the course page still names the galleries.
     */
    private function assert_closed(bool $announced): void {
        global $DB, $USER;
        foreach ($this->delivered() as $where => $content) {
            $this->assertStringNotContainsString(self::SECRET, $content, $where);
            $this->assertStringNotContainsString('vimigallery-slide', $content, $where);
            $this->assertStringNotContainsString('mod_vimigallery/viewer', $content, $where);
            foreach (array_keys($this->galleries) as $name) {
                $this->assertSame($announced, str_contains($content, "Gallery $name"), "$where: $name");
            }
        }
        $comments = $DB->count_records('vimigallery_comment');
        foreach ($this->galleries as $name => $gallery) {
            $itemid = (int) $DB->get_field('vimigallery_item', 'id', ['galleryid' => $gallery->id]);
            $ways = [
                'map' => fn() => external\get_item::execute((int) $gallery->cmid, (string) $itemid),
                'comment' => fn() => external\post_comment::execute((int) $gallery->cmid, $itemid, 'Hi'),
            ];
            foreach ($ways as $way => $open) {
                try {
                    $open();
                    $this->fail("$name: $way is open for {$USER->username}.");
                } catch (\moodle_exception $e) {
                    $this->assertContains($e->errorcode, ['requireloginerror', 'nopermissions'], "$name: $way");
                }
            }
        }
        $this->assertSame($comments, $DB->count_records('vimigallery_comment'));
    }

    /**
     * The current user gets to see these galleries and no others.
     *
     * @param string $pattern Matches the names of the galleries with something to see.
     */
    private function assert_open(string $pattern = '//'): void {
        $delivered = $this->delivered();
        foreach ($this->galleries as $name => $gallery) {
            $open = preg_match($pattern, $name) === 1;
            $cm = get_fast_modinfo($this->course)->get_cm($gallery->cmid);
            foreach (['MAP', 'AUTHOR', 'COMMENT'] as $what) {
                $expected = $open && !($what === 'AUTHOR' && str_contains($name, 'reference') && !str_contains($name, 'datafield'))
                    && !($what === 'COMMENT' && str_ends_with($name, 'live'));
                $this->assertSame($expected, str_contains($cm->content, self::SECRET . $what), "$name: $what");
            }
            // A gallery with nothing to see for this person says so.
            $this->assertStringContainsString($cm->content, $delivered['page'], $name);
        }
        $this->assertStringContainsString(self::SECRET, $delivered['page']);
        $this->assertStringContainsString(self::SECRET, $delivered['service']);
        $this->assertStringContainsString('mod_vimigallery/viewer', $delivered['page']);
    }

    /** @var string The galleries that show learners something: copies on show, and what they may see at the source. */
    private const FOR_LEARNERS = '/^upload|^datafield|(reference|submissions) (static|snapshot)$/';

    /**
     * Those who may open the galleries find them on the course page.
     */
    public function test_open_for_those_who_may_view(): void {
        $gen = $this->getDataGenerator();
        $this->setUser($gen->create_and_enrol($this->course, 'editingteacher'));
        $this->assert_open();
        $this->setUser($gen->create_and_enrol($this->course, 'student'));
        $this->assert_open(self::FOR_LEARNERS);
    }

    /**
     * A restriction keeps the content back, whether the course page tells about it or not.
     * As soon as the condition is met, the content is there.
     */
    public function test_restricted_by_a_condition(): void {
        $gen = $this->getDataGenerator();
        $teacher = $gen->create_and_enrol($this->course, 'editingteacher');
        $student = $gen->create_and_enrol($this->course, 'student');
        foreach ([true, false] as $announced) {
            $restriction = fn(int $time): array => ['availability' => json_encode([
                'op' => '&', 'c' => [['type' => 'date', 'd' => '>=', 't' => $time]], 'showc' => [$announced],
            ])];
            $this->change($restriction(time() + DAYSECS));
            $this->setUser($student);
            $this->assert_closed($announced);
            if ($announced) {
                $this->assertStringContainsString('availabilityinfo', $this->delivered()['page']);
            }
            $this->setUser($teacher);
            $this->assert_open();
            $this->change($restriction(time() - DAYSECS));
            $this->setUser($student);
            $this->assert_open(self::FOR_LEARNERS);
        }
    }

    /**
     * Galleries of one group are closed for the members of another, also after somebody changes groups.
     */
    public function test_restricted_to_a_group(): void {
        $gen = $this->getDataGenerator();
        $student = $gen->create_and_enrol($this->course, 'student');
        $gen->create_group_member(['groupid' => $this->groups[1]->id, 'userid' => $student->id]);
        $grouping = $gen->create_grouping(['courseid' => $this->course->id]);
        groups_assign_grouping($grouping->id, $this->groups[0]->id);
        foreach (['group' => $this->groups[0]->id, 'grouping' => $grouping->id] as $type => $id) {
            $condition = ['op' => '&', 'c' => [['type' => $type, 'id' => (int) $id]], 'showc' => [true]];
            $this->change([
                'groupmode' => SEPARATEGROUPS,
                'availability' => json_encode($condition),
            ]);
            $this->setUser($student);
            $this->assert_closed(true);
            groups_add_member($this->groups[0], $student);
            $this->assert_open(self::FOR_LEARNERS);
            groups_remove_member($this->groups[0], $student);
            $this->assert_closed(true);
        }
    }

    /**
     * Without the right to view, or without the role that gives it, there is nothing to see.
     */
    public function test_without_the_right_to_view(): void {
        global $DB;
        $student = $this->getDataGenerator()->create_and_enrol($this->course, 'student');
        $roleid = (int) $DB->get_field('role', 'id', ['shortname' => 'student'], MUST_EXIST);
        $context = \context_course::instance($this->course->id);
        $this->setUser($student);
        $this->assert_open(self::FOR_LEARNERS);

        role_unassign($roleid, $student->id, $context->id);
        $this->assert_closed(false);

        role_assign($roleid, $student->id, $context->id);
        $this->assert_open(self::FOR_LEARNERS);
        assign_capability('mod/vimigallery:view', CAP_PROHIBIT, $roleid, $context, true);
        $this->assert_closed(false);
    }

    /**
     * A hidden gallery stays hidden from learners.
     */
    public function test_hidden(): void {
        $gen = $this->getDataGenerator();
        $this->change(['visible' => 0]);
        $this->setUser($gen->create_and_enrol($this->course, 'student'));
        $this->assert_closed(false);
        $this->setUser($gen->create_and_enrol($this->course, 'editingteacher'));
        $this->assert_open();
    }

    /**
     * Guests see what guests may see, and nothing behind a restriction.
     */
    public function test_guests(): void {
        global $DB;
        $DB->set_field('enrol', 'status', ENROL_INSTANCE_ENABLED, ['courseid' => $this->course->id, 'enrol' => 'guest']);
        $this->setGuestUser();
        $this->assert_open(self::FOR_LEARNERS);
        $this->change(['availability' => json_encode([
            'op' => '&', 'c' => [['type' => 'date', 'd' => '>=', 't' => time() + DAYSECS]], 'showc' => [true],
        ])]);
        $this->assert_closed(true);
    }

    /**
     * Content is only made for the current user. If Moodle or a plugin asks what another
     * person sees of the course, neither the rights nor the maps of the two get mixed up.
     */
    public function test_nobody_sees_with_the_eyes_of_another(): void {
        $student = $this->getDataGenerator()->create_and_enrol($this->course, 'student');
        $this->change(['availability' => json_encode([
            'op' => '&', 'c' => [['type' => 'date', 'd' => '>=', 't' => time() + DAYSECS]], 'showc' => [true],
        ])]);
        $admin = get_admin();
        foreach ([[$admin, $student], [$student, $admin]] as [$current, $other]) {
            $this->setUser($current);
            foreach ($this->galleries as $name => $gallery) {
                $cm = get_fast_modinfo($this->course, $other->id)->get_cm($gallery->cmid);
                $this->assertStringNotContainsString(self::SECRET, (string) $cm->content, $name);
            }
        }
    }
}
