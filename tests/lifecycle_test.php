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
 * Tests for the next round of a course, settings from a backup, and what a course page costs.
 *
 * @package    mod_vimigallery
 * @copyright  2026 Ralf Erlebach
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers     \mod_vimigallery\local\course_reset
 * @covers     ::vimigallery_clean_settings
 * @covers     ::vimigallery_cm_info_dynamic
 */
final class lifecycle_test extends \advanced_testcase {
    /**
     * A gallery with a teacher's map, one of a learner and one of a group, and a comment on each.
     *
     * @param \stdClass $course The course.
     * @return \stdClass The gallery.
     */
    private function gallery(\stdClass $course): \stdClass {
        global $DB;
        $gallery = $this->getDataGenerator()->create_module('vimigallery', ['course' => $course->id, 'allowcomments' => 1]);
        $user = $this->getDataGenerator()->create_and_enrol($course, 'student');
        foreach (['Teacher' => null, 'Learner' => $user->id, 'Group' => null] as $author => $owner) {
            $itemid = $DB->insert_record('vimigallery_item', (object) [
                'galleryid' => $gallery->id, 'mapjson' => '{"nodes":[]}', 'authorname' => $author, 'sourceuserid' => $owner,
            ]);
            if ($author === 'Group') {
                $DB->insert_record('vimigallery_item_user', (object) ['itemid' => $itemid, 'userid' => $user->id]);
            }
            $DB->insert_record('vimigallery_comment', (object) [
                'galleryid' => $gallery->id, 'itemid' => $itemid, 'userid' => $user->id, 'content' => 'Nice', 'format' => 0,
            ]);
        }
        return $gallery;
    }

    /**
     * What learners have made goes, what the teacher has put there stays. Only this course is meant.
     */
    public function test_reset(): void {
        global $CFG, $DB;
        require_once($CFG->dirroot . '/course/lib.php');
        require_once($CFG->libdir . '/formslib.php');
        $this->resetAfterTest();
        $this->setAdminUser();
        $course = $this->getDataGenerator()->create_course();
        $gallery = $this->gallery($course);
        $other = $this->gallery($this->getDataGenerator()->create_course());
        $reset = function (array $choices) use ($course): array {
            $status = reset_course_userdata((object) ($choices + [
                'id' => $course->id, 'reset_end_date' => 0, 'reset_end_date_old' => 0,
            ]));
            $name = get_string('modulenameplural', 'mod_vimigallery');
            return array_values(array_column(array_filter($status, static fn($step) => $step['component'] === $name), 'item'));
        };
        $left = static fn(\stdClass $gallery): array => [
            $DB->get_fieldset_select('vimigallery_item', 'authorname', 'galleryid = ? ORDER BY id', [$gallery->id]),
            $DB->count_records('vimigallery_comment', ['galleryid' => $gallery->id]),
        ];
        $all = ['Teacher', 'Learner', 'Group'];

        $this->assertSame([], $reset([]));
        $this->assertSame([$all, 3], $left($gallery));
        $this->assertSame([get_string('reset:copies', 'mod_vimigallery')], $reset(['reset_vimigallery_copies' => 1]));
        $this->assertSame([['Teacher'], 1], $left($gallery));
        $this->assertSame(1, $DB->count_records('vimigallery_item_user'));

        $mform = new \MoodleQuickForm('x', 'post', '');
        vimigallery_reset_course_form_definition($mform);
        $defaults = vimigallery_reset_course_form_defaults($course);
        foreach (array_keys($defaults) as $name) {
            $this->assertTrue($mform->elementExists($name));
        }
        $this->assertCount(2, $reset($defaults));
        $this->assertSame([['Teacher'], 0], $left($gallery));
        $this->assertSame([$all, 3], $left($other));
    }

    /**
     * A backup is a file that anybody can have written. What the form does not offer becomes
     * its first choice, and what it does offer stays.
     */
    public function test_restored_settings(): void {
        global $CFG, $DB;
        require_once($CFG->dirroot . '/course/lib.php');
        $this->resetAfterTest();
        $this->setAdminUser();
        $course = $this->getDataGenerator()->create_course();
        $gallery = $this->getDataGenerator()->create_module('vimigallery', ['course' => $course->id]);
        $cm = get_coursemodule_from_id('vimigallery', $gallery->cmid);
        $good = [
            'sourcetype' => 'upload', 'sourcemode' => 'submissions', 'freshness' => 'snapshot', 'displaymode' => 'course',
            'showtabs' => 1, 'showauthors' => 1, 'allowcomments' => 1, 'enablecompare' => 1, 'completioncommentsmin' => 2,
        ];
        $bad = [
            'sourcetype' => 'x', 'sourcemode' => 'x', 'freshness' => 'x', 'displaymode' => 'x',
            'showtabs' => 7, 'showauthors' => 7, 'allowcomments' => 7, 'enablecompare' => 7, 'completioncommentsmin' => -2,
        ];
        $clean = [
            'sourcetype' => 'upload', 'sourcemode' => 'reference', 'freshness' => 'live', 'displaymode' => 'page',
            'showtabs' => 0, 'showauthors' => 0, 'allowcomments' => 0, 'enablecompare' => 0, 'completioncommentsmin' => 0,
        ];
        foreach ([[$good, $good], [$bad, $clean]] as [$stored, $expected]) {
            $DB->update_record('vimigallery', (object) ($stored + ['id' => $gallery->id]));
            $copy = duplicate_module($course, $cm);
            $restored = (array) $DB->get_record('vimigallery', ['id' => $copy->instance]);
            $this->assertEquals($expected, array_intersect_key($restored, $expected));
        }
    }

    /**
     * Ten galleries on a course page ask the database no more than one.
     */
    public function test_queries_on_the_course_page(): void {
        global $DB;
        $this->resetAfterTest();
        $this->setAdminUser();
        $reads = [];
        foreach ([1, 10] as $number) {
            $course = $this->getDataGenerator()->create_course();
            foreach (range(1, $number) as $i) {
                $mode = $i % 2 ? 'page' : 'course';
                $this->getDataGenerator()->create_module('vimigallery', ['course' => $course->id, 'displaymode' => $mode]);
            }
            $cms = get_fast_modinfo($course->id)->get_cms();
            $before = $DB->perf_get_reads();
            $links = array_filter(array_map(static fn(\cm_info $cm): bool => $cm->uservisible && $cm->has_view(), $cms));
            $reads[] = $DB->perf_get_reads() - $before;
            $this->assertCount((int) ceil($number / 2), $links);
        }
        $this->assertSame($reads[0], $reads[1]);
    }

    /**
     * In the course page there is nothing to open, so opening cannot complete the activity.
     */
    public function test_no_completion_by_viewing_in_the_course_page(): void {
        global $CFG, $PAGE;
        require_once($CFG->libdir . '/completionlib.php');
        require_once($CFG->dirroot . '/mod/vimigallery/mod_form.php');
        $this->resetAfterTest();
        $this->setAdminUser();
        $course = $this->getDataGenerator()->create_course(['enablecompletion' => 1]);
        $gallery = $this->getDataGenerator()->create_module('vimigallery', [
            'course' => $course->id, 'completion' => COMPLETION_TRACKING_AUTOMATIC, 'completionview' => 1,
        ]);
        require_once($CFG->dirroot . '/course/modlib.php');
        $cm = get_coursemodule_from_id('vimigallery', $gallery->cmid);
        [$cm, , , $data, $section] = get_moduleinfo_data($cm, $course);
        $PAGE->set_course($course);
        $form = new \mod_vimigallery_mod_form($data, $section->section, $cm, $course);
        foreach (['page' => false, 'course' => true] as $mode => $refused) {
            $errors = $form->validation([
                'displaymode' => $mode, 'completion' => COMPLETION_TRACKING_AUTOMATIC, 'completionview' => 1,
                'availabilityconditionsjson' => '',
            ] + (array) $data, []);
            $this->assertSame($refused, isset($errors['displaymode']));
        }
    }
}
