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

use mod_vimipad\local\service\snapshot_service;
use mod_vimipad\local\service\workspace_service;

/**
 * Hand in, open again, hand in again: what each kind of gallery shows, and to whom.
 *
 * @package    mod_vimigallery
 * @copyright  2026 Ralf Erlebach
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers     \mod_vimigallery\source\vimipad_source
 * @covers     \mod_vimigallery\output\gallery
 */
final class reopened_submission_test extends \advanced_testcase {
    /** @var \stdClass The course. */
    private \stdClass $course;

    /** @var \stdClass The activity the maps come from. */
    private \stdClass $pad;

    /** @var \stdClass[] The galleries, by freshness. */
    private array $galleries = [];

    /** @var \stdClass[] The people. */
    private array $people = [];

    /** @var \stdClass The map of the author. */
    private \stdClass $map;

    protected function setUp(): void {
        parent::setUp();
        $this->resetAfterTest();
        $gen = $this->getDataGenerator();
        $this->course = $gen->create_course();
        foreach (['teacher' => 'editingteacher', 'author' => 'student', 'other' => 'student'] as $name => $role) {
            $this->people[$name] = $gen->create_and_enrol($this->course, $role);
        }
        $this->pad = $gen->create_module('vimipad', ['course' => $this->course->id]);
        $this->map = $gen->get_plugin_generator('mod_vimipad')->create_workspace(
            $this->pad,
            (int) $this->people['author']->id,
            [['stableid' => 'node_aaaaaaaaaaa1', 'label' => 'FIRST']]
        );
        $this->submit();
        $this->setUser($this->people['teacher']);
        foreach (['live', 'static', 'snapshot'] as $freshness) {
            $this->galleries[$freshness] = $gen->create_module('vimigallery', [
                'course' => $this->course->id, 'sourcetype' => 'vimipad', 'vimipadsource' => $this->pad->cmid,
                'sourcemode' => 'submissions', 'freshness' => $freshness,
            ]);
        }
    }

    /**
     * The author hands in.
     *
     * @return void
     */
    private function submit(): void {
        $this->setUser($this->people['author']);
        (new snapshot_service())->create_submission(
            $this->pad,
            $this->map,
            \context_module::instance($this->pad->cmid),
            (int) $this->people['author']->id
        );
    }

    /**
     * Which of the two marked submissions somebody sees in each gallery.
     *
     * @param string $name The person.
     * @return string[] By freshness: the markers, separated by commas.
     */
    private function seen(string $name): array {
        $this->setUser($this->people[$name]);
        $seen = [];
        foreach ($this->galleries as $freshness => $gallery) {
            $cm = get_fast_modinfo($this->course, (int) $this->people[$name]->id)->get_cm($gallery->cmid);
            $content = json_encode((new output\gallery($cm))->get_items());
            $seen[$freshness] = implode(',', array_filter(['FIRST', 'SECOND'], fn($one) => str_contains($content, $one)));
        }
        return $seen;
    }

    /**
     * The teacher refreshes the galleries with stored copies.
     *
     * @return void
     */
    private function refresh(): void {
        $this->setUser($this->people['teacher']);
        foreach (['static', 'snapshot'] as $freshness) {
            $gallery = $this->galleries[$freshness];
            vimigallery_rebuild_items((int) $gallery->id, \context_module::instance($gallery->cmid));
        }
    }

    /**
     * A live gallery follows at once, one with stored copies when it is refreshed.
     */
    public function test_submit_reopen_submit(): void {
        global $DB;
        $first = ['live' => 'FIRST', 'static' => 'FIRST', 'snapshot' => 'FIRST'];
        $this->assertSame($first, $this->seen('teacher'));
        $this->assertSame($first, $this->seen('author'));
        // A stored copy is published, a live gallery is not.
        $published = ['live' => ''] + $first;
        $this->assertSame($published, $this->seen('other'));

        $this->setUser($this->people['teacher']);
        (new workspace_service())->reopen((int) $this->map->id);
        foreach (array_keys($this->people) as $name) {
            $this->assertSame($published, $this->seen($name), $name);
        }
        $this->refresh();
        foreach (array_keys($this->people) as $name) {
            $this->assertSame(['live' => '', 'static' => '', 'snapshot' => ''], $this->seen($name), $name);
        }

        // What is changed in the meantime is nobody's business before it is handed in.
        $DB->set_field('vimipad_node', 'label', 'SECOND', ['workspaceid' => $this->map->id]);
        $this->refresh();
        foreach (array_keys($this->people) as $name) {
            $this->assertSame(['live' => '', 'static' => '', 'snapshot' => ''], $this->seen($name), $name);
        }
        $this->submit();
        $live = ['live' => 'SECOND', 'static' => '', 'snapshot' => ''];
        $this->assertSame($live, $this->seen('teacher'));
        $this->assertSame($live, $this->seen('author'));
        $this->assertSame(['live' => ''] + $live, $this->seen('other'));
        $this->refresh();
        $second = ['live' => 'SECOND', 'static' => 'SECOND', 'snapshot' => 'SECOND'];
        $this->assertSame($second, $this->seen('author'));
        $this->assertSame(['live' => ''] + $second, $this->seen('other'));
        // The first submission is kept in the history of the map.
        $this->assertSame(2, $DB->count_records('vimipad_snapshot', ['workspaceid' => $this->map->id]));
    }
}
