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

use mod_vimigallery\output\compare;

/**
 * Tests for the side-by-side comparison renderable.
 *
 * @package    mod_vimigallery
 * @copyright  2026 Ralf Erlebach
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers     \mod_vimigallery\output\compare
 * @covers     \mod_vimigallery\output\renderer
 */
final class compare_test extends \advanced_testcase {
    /**
     * A small snapshot-shaped map with two linked concepts.
     *
     * @param string $second The label of the second concept.
     * @return string The map JSON.
     */
    private function map(string $second): string {
        return json_encode([
            'profile' => 'conceptmap',
            'nodes' => [
                ['stableid' => 'n1', 'label' => 'Cat'],
                ['stableid' => 'n2', 'label' => $second],
            ],
            'relations' => [
                ['sourceid' => 'n1', 'targetid' => 'n2', 'label' => 'is a'],
            ],
        ]);
    }

    /**
     * Create a gallery with two items and return [cminfo, id1, id2].
     *
     * @param string $secondlabel Label for the second map's second concept.
     * @return array [cm_info, string id1, string id2]
     */
    private function make(string $secondlabel = 'Animal'): array {
        global $DB;
        $course = $this->getDataGenerator()->create_course();
        $module = $this->getDataGenerator()->create_module(
            'vimigallery',
            ['course' => $course->id, 'enablecompare' => 1]
        );
        $mk = function (string $json) use ($DB, $module) {
            return (string) $DB->insert_record('vimigallery_item', (object) [
                'galleryid' => $module->id,
                'sortorder' => 0,
                'visible' => 1,
                'sourcetype' => 'upload',
                'profile' => 'conceptmap',
                'mapjson' => $json,
                'authorname' => '',
                'contenthash' => sha1($json),
                'timecreated' => time(),
            ]);
        };
        $id1 = $mk($this->map('Animal'));
        $id2 = $mk($this->map($secondlabel));
        $cm = get_coursemodule_from_instance('vimigallery', $module->id);
        $cminfo = get_fast_modinfo($course)->get_cm($cm->id);
        return [$cminfo, $id1, $id2];
    }

    /**
     * The renderable resolves the chosen items by id.
     *
     * @return void
     */
    public function test_resolves_items(): void {
        $this->resetAfterTest();
        [$cminfo, $id1, $id2] = $this->make();

        $compare = new compare($cminfo, $id1, $id2);
        $this->assertNotNull($compare->get_left());
        $this->assertNotNull($compare->get_right());
        $this->assertSame($id1, (string) $compare->get_left()->id);
        $this->assertSame($id2, (string) $compare->get_right()->id);
        $this->assertCount(2, $compare->get_items());
    }

    /**
     * Two identical maps score as fully similar.
     *
     * @return void
     */
    public function test_similarity_identical(): void {
        $this->resetAfterTest();
        [$cminfo, $id1, $id2] = $this->make('Animal');

        $compare = new compare($cminfo, $id1, $id2);
        $similarity = $compare->similarity();
        $this->assertNotNull($similarity);
        $this->assertEqualsWithDelta(1.0, $similarity, 0.001);
    }

    /**
     * A different second map scores below full similarity.
     *
     * @return void
     */
    public function test_similarity_differs(): void {
        $this->resetAfterTest();
        [$cminfo, $id1, $id2] = $this->make('Machine');

        $compare = new compare($cminfo, $id1, $id2);
        $similarity = $compare->similarity();
        $this->assertNotNull($similarity);
        $this->assertLessThan(1.0, $similarity);
    }

    /**
     * Which map is left and which is right makes no difference, even if only one of
     * them has relations.
     */
    public function test_similarity_has_no_direction(): void {
        global $DB;
        $this->resetAfterTest();
        [$cminfo, $id1, $id2] = $this->make('Animal');
        $map = json_decode($this->map('Animal'), true);
        $map['relations'] = [];
        $DB->set_field('vimigallery_item', 'mapjson', json_encode($map), ['id' => $id2]);
        $there = (new compare($cminfo, $id1, $id2))->similarity();
        $back = (new compare($cminfo, $id2, $id1))->similarity();
        $this->assertEqualsWithDelta(0.4, $there, 0.0001);
        $this->assertSame($there, $back);
    }

    /**
     * With only one side chosen, no similarity is produced.
     *
     * @return void
     */
    public function test_similarity_needs_both(): void {
        $this->resetAfterTest();
        [$cminfo, $id1] = $this->make();

        $compare = new compare($cminfo, $id1, '');
        $this->assertNull($compare->get_right());
        $this->assertNull($compare->similarity());
    }

    /**
     * Names in the menus are text, whatever an uploaded file gives as its author.
     */
    public function test_names_are_escaped(): void {
        global $DB, $PAGE;
        $this->resetAfterTest();
        $this->setAdminUser();
        [$cminfo, $id1, $id2] = $this->make();
        $DB->set_field('vimigallery', 'showauthors', 1, ['id' => $cminfo->instance]);
        $DB->set_field('vimigallery_item', 'authorname', '</select><script>alert(1)</script>', ['id' => $id1]);
        $PAGE->set_url('/mod/vimigallery/compare.php', ['id' => $cminfo->id]);
        foreach ([[$id1, $id2], ['', '']] as [$left, $right]) {
            $html = $PAGE->get_renderer('mod_vimigallery')->render(new compare($cminfo, $left, $right));
            $this->assertStringNotContainsString('<script>alert(1)', $html);
            $this->assertStringContainsString('&lt;/select&gt;', $html);
        }
    }

    /**
     * With author names switched off, neither the menus nor the maps nor the web
     * service give a name away.
     */
    public function test_names_stay_hidden(): void {
        global $DB, $PAGE;
        $this->resetAfterTest();
        $this->setAdminUser();
        [$cminfo, $id1, $id2] = $this->make();
        $map = json_decode($this->map('Animal'));
        $map->author = 'Ann Author';
        // The same name of the field, written in two ways.
        $plain = json_encode($map);
        $escaped = str_replace('"author"', '"\\u0061uth\\u006fr"', $plain);
        $this->assertEquals(json_decode($plain), json_decode($escaped));
        $this->assertStringNotContainsString('"author"', $escaped);
        foreach ([$id1 => $escaped, $id2 => $plain] as $id => $json) {
            $DB->update_record('vimigallery_item', (object) [
                'id' => $id, 'authorname' => 'Ann Author', 'mapjson' => $json,
            ]);
        }
        $PAGE->set_url('/mod/vimigallery/compare.php', ['id' => $cminfo->id]);
        $render = fn(): string => $PAGE->get_renderer('mod_vimigallery')->render(new compare($cminfo, $id1, $id2));

        $html = $render();
        $this->assertStringNotContainsString('Ann Author', $html);
        foreach ([1, 2] as $number) {
            // In both menus and above its map.
            $this->assertSame(3, substr_count($html, '>' . get_string('mapn', 'mod_vimigallery', $number) . '<'));
        }
        foreach ([$id1, $id2] as $id) {
            $answer = external\get_item::execute((int) $cminfo->id, $id);
            $this->assertStringNotContainsString('Ann Author', json_encode($answer));
            $this->assertStringContainsString('Animal', json_encode($answer));
        }
        $album = $PAGE->get_renderer('mod_vimigallery')->render(new output\gallery($cminfo));
        $this->assertStringContainsString('data-', $album);
        $this->assertStringNotContainsString('Ann Author', $album);

        $DB->set_field('vimigallery', 'showauthors', 1, ['id' => $cminfo->instance]);
        $this->assertSame(6, substr_count($render(), '>Ann Author<'));
    }
}
