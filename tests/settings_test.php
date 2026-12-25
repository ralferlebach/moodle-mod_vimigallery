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
 * The settings of a gallery: what the form offers, what it refuses and what is kept.
 *
 * @package    mod_vimigallery
 * @copyright  2026 Ralf Erlebach
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers     \mod_vimigallery_mod_form
 * @covers     ::vimigallery_add_instance
 * @covers     ::vimigallery_update_instance
 * @covers     ::vimigallery_prepare_source_fields
 * @covers     ::vimigallery_decode_source_selection
 * @covers     ::vimigallery_validate_source_selection
 * @covers     ::vimigallery_source_selection_is_valid
 * @covers     ::vimigallery_make_source
 * @covers     ::vimigallery_list_datafield_sources
 * @covers     ::vimigallery_list_quiz_sources
 * @covers     ::vimigallery_list_vimipad_sources
 */
final class settings_test extends \advanced_testcase {
    /** @var \stdClass The course. */
    private \stdClass $course;

    /** @var array The possible sources: name of the type => value in its menu. */
    private array $sources = [];

    /**
     * A course with one activity of each kind that can be a source.
     */
    private function prepare(): void {
        global $CFG, $PAGE;
        if (!file_exists($CFG->dirroot . '/mod/data/field/vimipad/field.class.php')) {
            $this->markTestSkipped('datafield_vimipad is not installed in this environment.');
        }
        require_once($CFG->dirroot . '/mod/vimigallery/mod_form.php');
        require_once($CFG->dirroot . '/course/modlib.php');
        $this->resetAfterTest();
        $this->setAdminUser();
        $gen = $this->getDataGenerator();
        $this->course = $gen->create_course(['enablecompletion' => 1]);
        $PAGE->set_url('/course/modedit.php');
        $PAGE->set_course($this->course);
        $data = $gen->create_module('data', ['course' => $this->course->id, 'name' => 'Collection']);
        $field = $gen->get_plugin_generator('mod_data')
            ->create_field((object) ['type' => 'vimipad', 'name' => 'Drawing', 'dataid' => $data->id], $data);
        $quiz = $gen->create_module('quiz', ['course' => $this->course->id, 'name' => 'Test paper']);
        $pad = $gen->create_module('vimipad', ['course' => $this->course->id, 'name' => 'Group work']);
        $this->sources = [
            'datafield' => $data->cmid . ':' . $field->field->id, 'qtype' => $quiz->cmid, 'vimipad' => $pad->cmid,
        ];
    }

    /**
     * The form of a new gallery, or of an existing one.
     *
     * @param \stdClass|null $gallery The gallery.
     * @return \mod_vimigallery_mod_form
     */
    private function form(?\stdClass $gallery = null): \mod_vimigallery_mod_form {
        if ($gallery === null) {
            [, , , , $data] = prepare_new_moduleinfo_data($this->course, 'vimigallery', 0);
            $form = new \mod_vimigallery_mod_form($data, 0, null, $this->course);
        } else {
            $cm = get_coursemodule_from_instance('vimigallery', $gallery->id, 0, false, MUST_EXIST);
            [$cm, , , $data, $section] = get_moduleinfo_data($cm, $this->course);
            $form = new \mod_vimigallery_mod_form($data, $section->section, $cm, $this->course);
        }
        $form->set_data($data);
        return $form;
    }

    /**
     * Every source of the course is on offer under its name.
     */
    public function test_sources_on_offer(): void {
        $this->prepare();
        $html = $this->form()->render();
        foreach (['Collection: Drawing', 'Test paper', 'Group work'] as $name) {
            $this->assertStringContainsString($name, $html);
        }
        $this->course = $this->getDataGenerator()->create_course();
        global $COURSE;
        $COURSE = $this->course;
        $html = $this->form()->render();
        foreach (['nodatafields', 'noquizzes', 'novimipads'] as $string) {
            $this->assertStringContainsString(get_string($string, 'mod_vimigallery'), $html);
        }
    }

    /**
     * A choice is stored and shown again, and one from elsewhere falls back to files.
     */
    public function test_choice_of_the_source(): void {
        global $DB;
        $this->prepare();
        $fields = ['datafield' => 'datafieldsource', 'qtype' => 'qtypesource', 'vimipad' => 'vimipadsource'];
        $classes = ['datafield' => source\datafield_source::class, 'qtype' => source\qtype_source::class,
            'vimipad' => source\vimipad_source::class];
        foreach ($fields as $type => $field) {
            $gallery = $this->getDataGenerator()->create_module('vimigallery', [
                'course' => $this->course->id, 'sourcetype' => $type, $field => $this->sources[$type], 'freshness' => 'static',
                'sourcemode' => $type === 'vimipad' ? 'working' : 'reference',
            ]);
            $stored = $DB->get_record('vimigallery', ['id' => $gallery->id]);
            $this->assertSame($type, $stored->sourcetype);
            $this->assertSame(
                (string) $this->sources[$type],
                $stored->sourcecmid . ($type === 'datafield' ? ':' . $stored->sourcefieldid : '')
            );
            $this->assertInstanceOf($classes[$type], vimigallery_make_source($stored));
            $html = $this->form($gallery)->render();
            $this->assertMatchesRegularExpression('~<option value="' . $this->sources[$type] . '"\s+selected~', $html);

            // The same activity is no source for a gallery in another course, and a
            // number that belongs to no field is none either.
            $other = clone $stored;
            $other->course = $this->getDataGenerator()->create_course()->id;
            $other->$field = $this->sources[$type];
            vimigallery_prepare_source_fields($other);
            $this->assertSame(['upload', 0, 0], [$other->sourcetype, $other->sourcecmid, $other->sourcefieldid]);
        }
        $this->assertNull(vimigallery_make_source((object) ['sourcetype' => 'upload']));

        $forged = (object) ['course' => $this->course->id, 'sourcetype' => 'datafield',
            'datafieldsource' => explode(':', $this->sources['datafield'])[0] . ':987654'];
        vimigallery_prepare_source_fields($forged);
        $this->assertSame('upload', $forged->sourcetype);
        $unknown = (object) ['course' => $this->course->id, 'sourcetype' => 'user', 'sourcemode' => 'working'];
        vimigallery_prepare_source_fields($unknown);
        $this->assertSame(['reference', 0], [$unknown->sourcemode, $unknown->sourcecmid]);
    }

    /**
     * Changing a gallery takes the copies again.
     */
    public function test_update(): void {
        global $DB;
        $this->prepare();
        $gallery = $this->getDataGenerator()->create_module('vimigallery', [
            'course' => $this->course->id, 'sourcetype' => 'vimipad', 'vimipadsource' => $this->sources['vimipad'],
            'sourcemode' => 'working', 'freshness' => 'static',
        ]);
        $this->assertSame(0, $DB->count_records('vimigallery_item', ['galleryid' => $gallery->id]));
        $pad = get_coursemodule_from_id('vimipad', $this->sources['vimipad']);
        $this->getDataGenerator()->get_plugin_generator('mod_vimipad')->create_workspace(
            (object) ['id' => $pad->instance],
            2,
            [['stableid' => 'node_aaaaaaaaaaa1', 'label' => 'A']]
        );
        $change = (object) ((array) $DB->get_record('vimigallery', ['id' => $gallery->id]) + [
            'instance' => $gallery->id, 'coursemodule' => $gallery->cmid, 'vimipadsource' => $this->sources['vimipad'],
        ]);
        $change->showauthors = 1;
        $this->assertTrue(vimigallery_update_instance($change));
        $this->assertSame(1, $DB->count_records('vimigallery_item', ['galleryid' => $gallery->id]));
        $this->assertEquals(1, $DB->get_field('vimigallery', 'showauthors', ['id' => $gallery->id]));
        $this->assertTrue(vimigallery_delete_instance(987654));
    }

    /**
     * The form refuses a working state where there is none, and counts comments for
     * completion only when asked to.
     */
    public function test_rules(): void {
        $this->prepare();
        $form = $this->form();
        $base = ['modulename' => 'vimigallery', 'course' => $this->course->id, 'instance' => 0, 'coursemodule' => 0,
            'cmidnumber' => '', 'availabilityconditionsjson' => '', 'name' => 'x'];
        $errors = fn(array $data): array => array_keys($form->validation($data + $base, []));
        $this->assertSame([], $errors(['sourcetype' => 'vimipad', 'sourcemode' => 'working']));
        $this->assertSame(['sourcemode'], $errors(['sourcetype' => 'qtype', 'sourcemode' => 'working']));

        $this->assert_files_are_checked($form, $base);

        $this->assertTrue($form->completion_rule_enabled(['completioncommentsenabled' => 1, 'completioncommentsmin' => 2]));
        $this->assertFalse($form->completion_rule_enabled(['completioncommentsenabled' => 1, 'completioncommentsmin' => 0]));
        $this->assertFalse($form->completion_rule_enabled(['completioncommentsmin' => 2]));

        $sent = ['name' => 'Album', 'instance' => 0, 'course' => $this->course->id, 'modulename' => 'vimigallery',
            'sourcetype' => 'upload', 'completionunlocked' => 1, 'completioncommentsmin' => 3,
            'cmidnumber' => '', 'availabilityconditionsjson' => '',
            'introeditor' => ['text' => '', 'format' => FORMAT_HTML, 'itemid' => 0]];
        foreach (
            [
                [['completion' => COMPLETION_TRACKING_AUTOMATIC, 'completioncommentsenabled' => 1], 3],
                [['completion' => COMPLETION_TRACKING_MANUAL, 'completioncommentsenabled' => 1], 0],
            ] as [$completion, $stored]
        ) {
            \mod_vimigallery_mod_form::mock_submit($completion + $sent);
            $data = $this->form()->get_data();
            $this->assertNotNull($data);
            $this->assertEquals($stored, $data->completioncommentsmin);
        }
    }

    /**
     * Files without a map are refused by name, whatever they are called. Nothing is
     * left out in silence.
     *
     * @param \mod_vimigallery_mod_form $form The form.
     * @param array $base What every form sends.
     */
    private function assert_files_are_checked(\mod_vimigallery_mod_form $form, array $base): void {
        global $USER;
        $map = '{"profile":"mindmap","nodes":[{"stableid":"a","label":"X"}],"relations":[]}';
        $draft = file_get_unused_draft_itemid();
        $add = fn(string $name, string $content) => get_file_storage()->create_file_from_string([
            'contextid' => \context_user::instance($USER->id)->id, 'component' => 'user', 'filearea' => 'draft',
            'itemid' => $draft, 'filepath' => '/', 'filename' => $name,
        ], $content);
        $data = ['sourcetype' => 'upload', 'vimijson' => $draft] + $base;
        $this->assertSame([], $form->validation($data, []));
        $add('good.json', $map);
        $this->assertSame([], $form->validation($data, []));
        $add('empty.json', '');
        $add('list.json', '[1]');
        $add('huge.json', str_pad($map, \mod_vimipad\api\value::MAX_BYTES + 1));
        $error = $form->validation($data, [])['vimijson'];
        foreach (['empty.json', 'list.json', 'huge.json'] as $name) {
            $this->assertStringContainsString($name, $error);
        }
        $this->assertStringNotContainsString('good.json', $error);
        // Only what is about to be used counts.
        $this->assertSame([], $form->validation(['sourcetype' => 'vimipad'] + $data, []));
    }
}
