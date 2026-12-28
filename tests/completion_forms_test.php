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

use core_completion\manager;

defined('MOODLE_INTERNAL') || die();

global $CFG;
require_once($CFG->dirroot . '/mod/vimigallery/mod_form.php');
require_once($CFG->dirroot . '/course/modlib.php');
require_once($CFG->libdir . '/completionlib.php');

/**
 * The completion rules in every form that shows them: the settings of an activity, the defaults
 * of a course or the site, and the form for several activities at once.
 *
 * @package    mod_vimigallery
 * @copyright  2026 Ralf Erlebach
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers     \mod_vimigallery_mod_form
 */
final class completion_forms_test extends \advanced_testcase {
    /** @var \stdClass The course. */
    private \stdClass $course;

    protected function setUp(): void {
        global $PAGE;
        parent::setUp();
        $this->resetAfterTest();
        $this->setAdminUser();
        $this->course = $this->getDataGenerator()->create_course(['enablecompletion' => 1]);
        $PAGE->set_url('/course/modedit.php');
        $PAGE->set_course($this->course);
    }

    /**
     * An activity with automatic completion.
     *
     * @param array $settings Its settings.
     * @return \stdClass
     */
    private function activity(array $settings = []): \stdClass {
        return $this->getDataGenerator()->create_module('vimigallery', $settings + [
            'course' => $this->course->id, 'completion' => COMPLETION_TRACKING_AUTOMATIC,
        ]);
    }

    /**
     * How many comments the stored rule of a gallery asks for.
     *
     * @param int $id The gallery.
     * @return int
     */
    private function rule(int $id): int {
        global $DB;
        return (int) $DB->get_field('vimigallery', 'completioncommentsmin', ['id' => $id], MUST_EXIST);
    }

    /**
     * What a browser would send if nobody touched the form.
     *
     * @param \moodleform $form The form.
     * @return array
     */
    private static function untouched(\moodleform $form): array {
        $form->render();
        return (new \ReflectionProperty(\moodleform::class, '_form'))->getValue($form)->exportValues()
            + ['availabilityconditionsjson' => ''];
    }

    /**
     * Open the settings of an activity, change something and save.
     *
     * @param \stdClass $activity The activity.
     * @param array $changes The changed fields; null for one that is not sent.
     * @return array What was in the form.
     */
    private function edit(\stdClass $activity, array $changes): array {
        $cm = get_coursemodule_from_id('vimigallery', $activity->cmid, 0, true, MUST_EXIST);
        $open = function () use ($cm): \mod_vimigallery_mod_form {
            [$record, , , $data, $section] = get_moduleinfo_data($cm, $this->course);
            $form = new \mod_vimigallery_mod_form($data, $section->section, $record, $this->course);
            $form->set_data($data);
            return $form;
        };
        $values = self::untouched($open());
        \mod_vimigallery_mod_form::mock_submit(array_filter($changes + $values, fn($value): bool => $value !== null));
        $form = $open();
        $data = $form->get_data();
        $this->assertNotNull($data);
        update_moduleinfo($cm, $data, $this->course, $form);
        return $values;
    }

    /**
     * Saving the settings again without a change changes nothing.
     */
    public function test_settings_of_an_activity(): void {
        $gallery = $this->activity(['allowcomments' => 1, 'completioncommentsmin' => 5, 'completioncommentsenabled' => 1]);
        $values = $this->edit($gallery, ['name' => 'New']);
        $this->assertEquals([1, 5], [$values['completioncommentsenabled'], $values['completioncommentsmin']]);
        $this->assertSame(5, $this->rule($gallery->id));

        // The number still in the field does not count without the checkbox.
        $this->edit($gallery, ['completioncommentsenabled' => null, 'completionview' => 1]);
        $this->assertSame(0, $this->rule($gallery->id));
        $values = $this->edit($gallery, []);
        $this->assertTrue(empty($values['completioncommentsenabled']));
        $this->assertSame(0, $this->rule($gallery->id));
        $this->edit($gallery, ['completioncommentsenabled' => 1, 'completioncommentsmin' => 7]);
        $this->assertSame(7, $this->rule($gallery->id));
        $this->edit($gallery, ['completion' => COMPLETION_TRACKING_MANUAL]);
        $this->assertSame(0, $this->rule($gallery->id));
    }

    /**
     * Once somebody has completed the activity, the rules are locked, and saving leaves them alone.
     */
    public function test_locked_settings(): void {
        $gallery = $this->activity(['completioncommentsmin' => 5, 'completioncommentsenabled' => 1]);
        $student = $this->getDataGenerator()->create_and_enrol($this->course, 'student');
        $cm = get_coursemodule_from_id('vimigallery', $gallery->cmid, 0, true, MUST_EXIST);
        $done = (object) ['id' => 0, 'userid' => $student->id, 'coursemoduleid' => $cm->id, 'completionstate' => 1,
            'timemodified' => 1, 'viewed' => 1, 'overrideby' => null];
        (new \completion_info($this->course))->internal_set_data($cm, $done);
        // A browser sends nothing for fields that are only shown.
        $this->edit($gallery, [
            'name' => 'New', 'completion' => null, 'completioncommentsmin' => null, 'completioncommentsenabled' => null,
        ]);
        $this->assertSame(5, $this->rule($gallery->id));

        $this->edit($gallery, ['unlockcompletion' => 1, 'completionunlocked' => 1, 'completionview' => 1,
            'completion' => COMPLETION_TRACKING_AUTOMATIC, 'completioncommentsenabled' => null]);
        $this->assertSame(0, $this->rule($gallery->id));
    }

    /**
     * The form for several activities shows the rules of one of them and stores them in all.
     */
    public function test_several_activities_at_once(): void {
        $first = $this->activity(['completioncommentsmin' => 4, 'completioncommentsenabled' => 1]);
        $second = $this->activity(['completionview' => 1]);
        $save = function (array $changes) use ($first, $second): array {
            $modinfo = get_fast_modinfo($this->course);
            // Moodle shows the last one.
            $cms = [$second->cmid => $modinfo->get_cm($second->cmid), $first->cmid => $modinfo->get_cm($first->cmid)];
            $values = self::untouched(new \core_completion_bulkedit_form(null, ['cms' => $cms]));
            \core_completion_bulkedit_form::mock_submit(array_filter($changes + $values, fn($value): bool => $value !== null));
            $form = new \core_completion_bulkedit_form(null, ['cms' => $cms]);
            $data = $form->get_data();
            $this->assertNotNull($data);
            (new manager($this->course->id))->apply_completion($data, $form->has_custom_completion_rules());
            return $values;
        };
        $values = $save([]);
        $this->assertEquals([1, 4], [$values['completioncommentsenabled'], $values['completioncommentsmin']]);
        $this->assertSame([4, 4], [$this->rule($first->id), $this->rule($second->id)]);
        $save(['completioncommentsenabled' => null, 'completionview' => 1]);
        $this->assertSame([0, 0], [$this->rule($first->id), $this->rule($second->id)]);
        $save(['completioncommentsenabled' => 1, 'completioncommentsmin' => 2]);
        $this->assertSame([2, 2], [$this->rule($first->id), $this->rule($second->id)]);
    }

    /**
     * Whose defaults are set.
     *
     * @return array[]
     */
    public static function default_provider(): array {
        return ['course' => [false], 'site' => [true]];
    }

    /**
     * Defaults are kept, shown again, and used for the next activity.
     *
     * @dataProvider default_provider
     * @param bool $site Whether the defaults are those of the site.
     */
    public function test_defaults(bool $site): void {
        global $DB;
        $module = $DB->get_record('modules', ['name' => 'vimigallery']);
        $module->formattedname = 'ViMi Gallery';
        $where = $site ? get_site() : $this->course;
        $open = fn(): \core_completion_defaultedit_form => new \core_completion_defaultedit_form(null, [
            'course' => $where, 'modules' => [$module->id => $module], 'displaycancel' => false, 'forceuniqueid' => true,
        ]);
        $save = function (array $changes) use ($open, $where, $module): void {
            $values = self::untouched($open());
            // Without the suffix the forms of several activity types would mix up their fields.
            $this->assertArrayNotHasKey('completioncommentsmin', $values);
            \core_completion_defaultedit_form::mock_submit(array_filter(
                $changes + ['modids' => [$module->id => $module->id]] + $values,
                fn($value): bool => $value !== null
            ));
            $form = $open();
            $data = $form->get_data();
            $this->assertNotNull($data);
            $data->modules = [$module];
            (new manager($where->id))
                ->apply_default_completion($data, $form->has_custom_completion_rules(), $form->get_suffix());
        };
        $new = function (): array {
            [, , , , $data] = prepare_new_moduleinfo_data($this->course, 'vimigallery', 0);
            $form = new \mod_vimigallery_mod_form($data, 0, null, $this->course);
            $form->set_data($data);
            $values = self::untouched($form);
            return [
                (int) $values['completion'],
                empty($values['completioncommentsenabled']) ? 0 : (int) $values['completioncommentsmin'],
            ];
        };
        $this->assertSame([0, 0], $new());

        $automatic = ['completion_vimigallery' => COMPLETION_TRACKING_AUTOMATIC];
        $save($automatic + ['completioncommentsenabled_vimigallery' => 1, 'completioncommentsmin_vimigallery' => 6]);
        $this->assertSame([2, 6], $new());
        $shown = self::untouched($open());
        $this->assertEquals(
            [1, 6],
            [$shown['completioncommentsenabled_vimigallery'], $shown['completioncommentsmin_vimigallery']]
        );

        $save($automatic + ['completioncommentsenabled_vimigallery' => null, 'completionview_vimigallery' => 1]);
        $this->assertSame([2, 0], $new());
        $this->assertDebuggingNotCalled();
    }
}
