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
use mod_vimigallery\output\gallery;

/**
 * Tests for what a reader is shown on the album and the comparison page.
 *
 * @package    mod_vimigallery
 * @copyright  2026 Ralf Erlebach
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers     \mod_vimigallery\output\renderer
 * @covers     \mod_vimigallery\output\gallery
 * @covers     \mod_vimigallery\output\compare
 */
final class renderer_test extends \advanced_testcase {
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
     * Render the album as a given user.
     *
     * @param \stdClass $cm The course module.
     * @param \stdClass $user The reader.
     * @return string
     */
    private function album(\stdClass $cm, \stdClass $user): string {
        global $PAGE;
        $this->setUser($user);
        $PAGE = new \moodle_page();
        $PAGE->set_url('/mod/vimigallery/view.php', ['id' => $cm->id]);
        $PAGE->set_context(\context_module::instance($cm->id));
        $info = \cm_info::create($cm, $user->id);
        return $PAGE->get_renderer('mod_vimigallery')->render(new gallery($info));
    }

    /**
     * Only the first map travels with the page, names are escaped, and the
     * comment box appears for those who may write.
     */
    public function test_album(): void {
        global $DB;
        [$course, $cm, $ids] = $this->prepare(['showauthors' => 1]);
        $learner = $this->getDataGenerator()->create_and_enrol($course, 'student');
        $html = $this->album($cm, $learner);
        $this->assertSame(2, substr_count($html, 'class="vimigallery-slide"'));
        $this->assertStringContainsString('Cat', $html);
        $this->assertStringNotContainsString('&quot;Dog&quot;', $html);
        $this->assertStringContainsString('data-itemid="' . $ids[1] . '"', $html);
        $this->assertStringContainsString('Author &lt;Cat&gt;', $html);
        $this->assertStringNotContainsString('<Cat>', $html);
        $this->assertStringContainsString('data-comment-submit', $html);

        $role = $DB->get_field('role', 'id', ['shortname' => 'student']);
        assign_capability('mod/vimigallery:comment', CAP_PROHIBIT, $role, \context_module::instance($cm->id)->id, true);
        $this->assertStringNotContainsString('data-comment-submit', $this->album($cm, $learner));
    }

    /**
     * With author names off, no name reaches the page; an empty album says so.
     */
    public function test_names_off_and_empty_album(): void {
        global $DB;
        [$course, $cm] = $this->prepare(['showauthors' => 0]);
        $learner = $this->getDataGenerator()->create_and_enrol($course, 'student');
        $this->assertStringNotContainsString('Author', $this->album($cm, $learner));
        $DB->set_field('vimigallery_item', 'visible', 0, ['galleryid' => $cm->instance]);
        $this->assertStringContainsString(get_string('nomaps', 'mod_vimigallery'), $this->album($cm, $learner));
    }

    /**
     * The comparison shows the two maps asked for and their similarity, and does
     * not follow an id that is no map of this gallery.
     */
    public function test_comparison(): void {
        global $PAGE;
        [$course, $cm, $ids] = $this->prepare(['showauthors' => 1]);
        $learner = $this->getDataGenerator()->create_and_enrol($course, 'student');
        $this->setUser($learner);
        $PAGE->set_url('/mod/vimigallery/compare.php', ['id' => $cm->id]);
        $PAGE->set_context(\context_module::instance($cm->id));
        $info = \cm_info::create($cm, $learner->id);
        $render = fn(string $left, string $right): string
            => $PAGE->get_renderer('mod_vimigallery')->render(new compare($info, $left, $right));
        $both = $render((string) $ids[0], (string) $ids[1]);
        $this->assertStringContainsString('Cat', $both);
        $this->assertStringContainsString('Dog', $both);
        $this->assertStringContainsString('vimigallery-similarity', $both);
        $foreign = $render((string) $ids[0], '999999');
        $this->assertStringContainsString('Cat', $foreign);
        $this->assertStringNotContainsString('vimigallery-similarity', $foreign);
    }

    /**
     * The reference maps of ViMi Pad, one for every form and some special ones.
     *
     * @return array[] The stored maps as JSON.
     */
    public static function reference_maps(): array {
        global $CFG;
        $maps = json_decode(file_get_contents($CFG->dirroot . '/mod/vimipad/tests/fixtures/representation/maps.json'));
        return array_column(array_map(static fn(\stdClass $map): array => [$map->id, [json_encode($map->stored)]], $maps), 1, 0);
    }

    /**
     * A map is handed out as it is stored, with the rules of the form that it has itself, and not of
     * the one that was noted down when it was copied.
     *
     * @dataProvider reference_maps
     * @param string $map The map as JSON.
     */
    public function test_a_map_stays_what_it_is(string $map): void {
        global $DB, $PAGE;
        [$course, $cm, $ids] = $this->prepare();
        $DB->set_field('vimigallery_item', 'mapjson', $map, ['id' => $ids[0]]);
        $DB->set_field('vimigallery_item', 'mapjson', $map, ['id' => $ids[1]]);
        $profile = json_decode($map)->profile;
        $learner = $this->getDataGenerator()->create_and_enrol($course, 'student');
        $album = $this->album($cm, $learner);
        $comparison = $PAGE->get_renderer('mod_vimigallery')
            ->render(new compare(\cm_info::create($cm, $learner->id), (string) $ids[0], (string) $ids[1]));
        foreach ([[$album, 1], [$comparison, 2]] as [$html, $count]) {
            $page = new \DOMDocument();
            $page->loadHTML('<?xml encoding="utf-8"?>' . $html, LIBXML_NOERROR);
            $values = [];
            foreach ($page->getElementsByTagName('input') as $input) {
                $values[] = $input->getAttribute('value');
            }
            $this->assertCount($count, array_keys($values, $map, true));
            $this->assertSame(1, preg_match('~_formconfigs">(.*?)</script>~s', $html, $found));
            $configs = json_decode($found[1], true);
            $this->assertSame($profile, $configs[$profile]['profile']);
        }
        $answer = \core_external\external_api::clean_returnvalue(
            \mod_vimigallery\external\get_item::execute_returns(),
            \mod_vimigallery\external\get_item::execute((int) $cm->id, (string) $ids[1])
        );
        $this->assertSame($map, $answer['mapjson']);
        $this->assertSame($profile, json_decode($answer['formconfigs'], true)[$profile]['profile']);
    }
}
