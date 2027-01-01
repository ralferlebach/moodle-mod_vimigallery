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

use core_external\external_api;
use mod_vimigallery\external\post_comment;
use mod_vimigallery\local\comment_service;

/**
 * Tests for commenting through the web service, and for the completion it drives.
 *
 * @package    mod_vimigallery
 * @copyright  2026 Ralf Erlebach
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers     \mod_vimigallery\external\post_comment
 * @covers     \mod_vimigallery\local\comment_service
 * @covers     \mod_vimigallery\completion\custom_completion
 */
final class post_comment_test extends \advanced_testcase {
    /**
     * A gallery with two uploaded maps.
     *
     * @param array $settings Activity settings.
     * @return array [course, cm, item ids]
     */
    private function prepare(array $settings = []): array {
        global $DB;
        $this->resetAfterTest();
        $gen = $this->getDataGenerator();
        $course = $gen->create_course(['enablecompletion' => 1]);
        $module = $gen->create_module('vimigallery', $settings + ['course' => $course->id, 'allowcomments' => 1]);
        $ids = [];
        foreach (['Cat', 'Dog'] as $i => $label) {
            $map = json_encode([
                'profile' => 'conceptmap', 'nodes' => [['stableid' => 'n1', 'label' => $label]], 'relations' => [],
            ]);
            $ids[] = (int) $DB->insert_record('vimigallery_item', (object) [
                'galleryid' => $module->id, 'sortorder' => $i, 'visible' => 1, 'sourcetype' => 'upload',
                'profile' => 'conceptmap', 'mapjson' => $map, 'authorname' => "Author <$label>",
                'contenthash' => sha1($map), 'timecreated' => time(),
            ]);
        }
        return [$course, get_coursemodule_from_instance('vimigallery', $module->id), $ids];
    }

    /**
     * A learner's comment is stored under their name and comes back clean.
     */
    public function test_comment_is_stored(): void {
        global $DB;
        [$course, $cm, $ids] = $this->prepare();
        $learner = $this->getDataGenerator()->create_and_enrol($course, 'student');
        $this->setUser($learner);
        $result = external_api::clean_returnvalue(
            post_comment::execute_returns(),
            post_comment::execute((int) $cm->id, $ids[1], '  Nice map, a<b, I <3 it <script>alert(1)</script>  ')
        );
        $stored = $DB->get_record('vimigallery_comment', ['id' => $result['id']], '*', MUST_EXIST);
        $this->assertEquals($learner->id, $stored->userid);
        $this->assertEquals($ids[1], $stored->itemid);
        $this->assertSame('Nice map, a<b, I <3 it <script>alert(1)</script>', $stored->content);
        $this->assertSame($stored->content, $result['content']);
        $this->assertSame(fullname($learner), $result['authorname']);

        // On the page it is text and nothing else.
        global $PAGE;
        $PAGE->set_url('/mod/vimigallery/view.php', ['id' => $cm->id]);
        $page = $PAGE->get_renderer('mod_vimigallery')->render(new \mod_vimigallery\output\gallery(\cm_info::create($cm)));
        $this->assertStringContainsString('a&lt;b, I &lt;3 it &lt;script&gt;', $page);
        $this->assertStringNotContainsString('<script>alert(1)', $page);
    }

    /**
     * Every refusal leaves no comment behind.
     *
     * @dataProvider refusals
     * @param string $case What is wrong.
     * @param string $errorcode The expected error.
     */
    public function test_refused(string $case, string $errorcode): void {
        global $DB;
        [$course, $cm, $ids] = $this->prepare($case === 'comments off' ? ['allowcomments' => 0] : []);
        $gen = $this->getDataGenerator();
        $user = $case === 'outsider' ? $gen->create_user() : $gen->create_and_enrol($course, 'student');
        $context = \context_module::instance($cm->id);
        $itemid = $ids[0];
        $content = 'Text';
        $studentrole = $DB->get_field('role', 'id', ['shortname' => 'student']);
        switch ($case) {
            case 'no right to comment':
                assign_capability('mod/vimigallery:comment', CAP_PROHIBIT, $studentrole, $context->id, true);
                break;
            case 'no right to view':
                assign_capability('mod/vimigallery:view', CAP_PROHIBIT, $studentrole, $context->id, true);
                break;
            case 'hidden map':
                $DB->set_field('vimigallery_item', 'visible', 0, ['id' => $itemid]);
                break;
            case 'map of another gallery':
                $other = $gen->create_module('vimigallery', ['course' => $course->id]);
                $DB->set_field('vimigallery_item', 'galleryid', $other->id, ['id' => $itemid]);
                break;
            case 'empty':
                $content = "  \n ";
                break;
            case 'null byte':
                $content = "Look\0";
                break;
        }
        $this->setUser($user);
        try {
            post_comment::execute((int) $cm->id, $itemid, $content);
            $this->fail('The comment went through.');
        } catch (\moodle_exception $e) {
            $this->assertSame($errorcode, $e->errorcode);
        }
        $this->assertSame(0, $DB->count_records('vimigallery_comment'));
    }

    /**
     * What may be wrong with a comment.
     *
     * @return array
     */
    public static function refusals(): array {
        return [
            'comments off' => ['comments off', 'commentsdisabled'],
            'outsider' => ['outsider', 'requireloginerror'],
            'no right to comment' => ['no right to comment', 'nopermissions'],
            'no right to view' => ['no right to view', 'requireloginerror'],
            'hidden map' => ['hidden map', 'invaliditem'],
            'map of another gallery' => ['map of another gallery', 'invaliditem'],
            'empty' => ['empty', 'emptycomment'],
            'null byte' => ['null byte', 'invalidparameter'],
        ];
    }

    /**
     * The activity is complete once the required number of comments is written.
     */
    public function test_comments_complete_the_activity(): void {
        [$course, $cm, $ids] = $this->prepare([
            'completion' => COMPLETION_TRACKING_AUTOMATIC, 'completioncommentsmin' => 2,
        ]);
        $learner = $this->getDataGenerator()->create_and_enrol($course, 'student');
        $this->setUser($learner);
        $state = function () use ($course, $cm, $learner): int {
            $info = get_fast_modinfo($course, $learner->id)->get_cm($cm->id);
            return (int) (new \completion_info($course))->get_data($info, false, $learner->id)->completionstate;
        };
        post_comment::execute((int) $cm->id, $ids[0], 'One');
        $this->assertSame(COMPLETION_INCOMPLETE, $state());
        post_comment::execute((int) $cm->id, $ids[1], 'Two');
        $this->assertSame(COMPLETION_COMPLETE, $state());
    }

    /**
     * One person can write much, but not so much that the page becomes too large for everybody.
     */
    public function test_one_person_has_a_limit(): void {
        global $DB;
        [$course, $cm, $ids] = $this->prepare();
        $gen = $this->getDataGenerator();
        [$one, $other] = [$gen->create_and_enrol($course, 'student'), $gen->create_and_enrol($course, 'student')];
        $post = fn(string $text, int $map = 0): array => post_comment::execute((int) $cm->id, $ids[$map], $text);
        $refused = function (string $text) use ($post): void {
            try {
                $post($text, 1);
                $this->fail('The comment went through.');
            } catch (\moodle_exception $e) {
                $this->assertSame('error:commentlimit', $e->errorcode);
            }
        };

        // By length, counted in characters and over all maps of the gallery.
        $this->setUser($one);
        $long = str_repeat("\u{1F600}", comment_service::MAX_LENGTH);
        for ($i = 0; $i < comment_service::MAX_CHARACTERS / comment_service::MAX_LENGTH - 1; $i++) {
            $post($long);
        }
        $post(mb_substr($long, 1));
        $refused('ab');
        $post('a', 1);
        $refused('a');

        // By number. What others have written does not count.
        $this->setUser($other);
        $row = [
            'galleryid' => $cm->instance, 'itemid' => $ids[0], 'userid' => $other->id, 'content' => 'x', 'format' => FORMAT_PLAIN,
        ];
        $DB->insert_records('vimigallery_comment', array_fill(0, comment_service::MAX_COMMENTS - 1, (object) $row));
        $post('The last one');
        $refused('x');
        $DB->delete_records('vimigallery_comment', ['userid' => $one->id]);
        $this->setUser($one);
        $post('Again');
    }

    /**
     * Comments on a map that is not shown are not read for the page.
     */
    public function test_comments_on_hidden_maps_are_not_read(): void {
        global $DB, $PAGE;
        [$course, $cm, $ids] = $this->prepare();
        $this->setUser($this->getDataGenerator()->create_and_enrol($course, 'student'));
        post_comment::execute((int) $cm->id, $ids[0], 'About the cat');
        post_comment::execute((int) $cm->id, $ids[1], 'About the dog');
        $DB->set_field('vimigallery_item', 'visible', 0, ['id' => $ids[1]]);
        $this->assertSame([$ids[0]], array_keys(comment_service::get_for_items([$ids[0]])));
        $this->assertSame([], comment_service::get_for_items([]));
        $PAGE->set_url('/mod/vimigallery/view.php', ['id' => $cm->id]);
        $page = $PAGE->get_renderer('mod_vimigallery')->render(new \mod_vimigallery\output\gallery(\cm_info::create($cm)));
        $this->assertStringContainsString('About the cat', $page);
        $this->assertStringNotContainsString('About the dog', $page);
    }
}
