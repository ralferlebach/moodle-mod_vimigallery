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

use mod_vimigallery\local\comment_service;
use mod_vimigallery\local\curation;
use mod_vimigallery\source\source_interface;

defined('MOODLE_INTERNAL') || die();

global $CFG;
require_once($CFG->dirroot . '/mod/vimigallery/lib.php');
require_once($CFG->dirroot . '/mod/quiz/locallib.php');

/**
 * A map that a source does not list is not a map that is gone.
 *
 * @package    mod_vimigallery
 * @copyright  2026 Ralf Erlebach
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers     \vimigallery_rebuild_items
 * @covers     \vimigallery_write_items
 * @covers     \vimigallery_exclusively
 * @covers     \vimigallery_update_instance
 * @covers     \mod_vimigallery\output\gallery
 * @covers     \mod_vimigallery\output\renderer
 * @covers     \mod_vimigallery\output\compare
 * @covers     \mod_vimigallery\source\vimipad_source
 * @covers     \mod_vimigallery\source\qtype_source
 * @covers     \mod_vimigallery\source\datafield_source
 */
final class source_limit_test extends \advanced_testcase {
    /** @var string A map. */
    private const MAP = '{"nodes":[],"relations":[]}';

    /** @var \stdClass The course. */
    private \stdClass $course;

    /** @var \stdClass The source activity. */
    private \stdClass $origin;

    /** @var int The field, if the source is a database. */
    private int $fieldid = 0;

    /** @var int The question, if the source is a quiz. */
    private int $questionid = 0;

    /**
     * An activity of each kind and how a gallery refers to it.
     *
     * @param string $kind The source: working, submissions, datafield or qtype.
     * @return array The settings of a gallery that shows it.
     */
    private function prepare(string $kind): array {
        global $DB;
        $this->resetAfterTest();
        $this->setAdminUser();
        $gen = $this->getDataGenerator();
        $this->course = $gen->create_course();
        if ($kind === 'datafield') {
            $this->origin = $gen->create_module('data', ['course' => $this->course->id]);
            $this->fieldid = $DB->insert_record('data_fields', (object) [
                'dataid' => $this->origin->id, 'type' => 'vimipad', 'name' => 'Map', 'description' => '',
            ]);
            return ['sourcetype' => 'datafield', 'datafieldsource' => $this->origin->cmid . ':' . $this->fieldid];
        }
        if ($kind === 'qtype') {
            $this->origin = $gen->create_module('quiz', ['course' => $this->course->id, 'sumgrades' => 1]);
            $questions = $gen->get_plugin_generator('core_question');
            $this->questionid = (int) $questions
                ->create_question('vimipad', 'stub', ['category' => $questions->create_question_category()->id])->id;
            quiz_add_quiz_question($this->questionid, $this->origin);
            return ['sourcetype' => 'qtype', 'qtypesource' => $this->origin->cmid, 'sourcemode' => 'submissions'];
        }
        $this->origin = $gen->create_module('vimipad', ['course' => $this->course->id]);
        return ['sourcetype' => 'vimipad', 'vimipadsource' => $this->origin->cmid, 'sourcemode' => $kind];
    }

    /**
     * Add maps to the source, each newer than all before.
     *
     * @param string $kind The source.
     * @param int $count How many.
     * @param int $time When the first one was made.
     * @return int[] The ids of what a map belongs to: workspace, entry or attempt.
     */
    private function add(string $kind, int $count, int $time): array {
        global $DB;
        $ids = [];
        for ($i = 0; $i < $count; $i++) {
            $user = $this->getDataGenerator()->create_user(['firstname' => 'P' . ($time + $i), 'lastname' => 'X']);
            $times = ['timecreated' => $time + $i, 'timemodified' => $time + $i];
            if ($kind === 'datafield') {
                $ids[] = $id = $DB->insert_record('data_records', (object) ([
                    'dataid' => $this->origin->id, 'userid' => $user->id, 'groupid' => 0, 'approved' => 1,
                ] + $times));
                $DB->insert_record('data_content', (object) [
                    'fieldid' => $this->fieldid, 'recordid' => $id, 'content' => self::MAP,
                ]);
            } else if ($kind === 'qtype') {
                $ids[] = $this->attempt((int) $user->id, $time + $i);
            } else {
                $ids[] = $id = $DB->insert_record('vimipad_workspace', (object) ([
                    'vimipadid' => $this->origin->id, 'userid' => $user->id, 'name' => '', 'currentrevision' => 1, 'locked' => 0,
                ] + $times));
                $snapshot = $DB->insert_record('vimipad_snapshot', (object) ([
                    'workspaceid' => $id, 'revision' => 1, 'snapshotjson' => self::MAP, 'submittedby' => $user->id,
                    'status' => 1, 'cohortjson' => '',
                ] + $times));
                $DB->set_field('vimipad_workspace', 'submittedsnapshotid', $snapshot, ['id' => $id]);
            }
        }
        return $ids;
    }

    /**
     * A finished attempt.
     *
     * @param int $userid Whose.
     * @param int $time When it was finished.
     * @return int The attempt.
     */
    private function attempt(int $userid, int $time): int {
        global $DB;
        $quba = \question_engine::make_questions_usage_by_activity('mod_quiz', \context_module::instance($this->origin->cmid));
        $quba->set_preferred_behaviour('deferredfeedback');
        $slot = $quba->add_question(\question_bank::load_question($this->questionid), 1);
        $quba->start_all_questions();
        $quba->process_action($slot, ['answer' => self::MAP]);
        $quba->finish_all_questions();
        \question_engine::save_questions_usage_by_activity($quba);
        return $DB->insert_record('quiz_attempts', (object) [
            'quiz' => $this->origin->id, 'userid' => $userid, 'attempt' => 1, 'uniqueid' => $quba->get_id(), 'layout' => '1,0',
            'currentpage' => 0, 'preview' => 0, 'state' => 'finished', 'timestart' => $time, 'timefinish' => $time,
            'timemodified' => $time, 'sumgrades' => 0,
        ]);
    }

    /**
     * What a gallery stores, by the identity of the maps and in order, without the content.
     *
     * @param int $galleryid The gallery.
     * @return array
     */
    private function stored(int $galleryid): array {
        global $DB;
        $stored = [];
        foreach ($DB->get_records('vimigallery_item', ['galleryid' => $galleryid], 'sortorder, id') as $item) {
            $this->assertArrayNotHasKey($item->sourcekey, $stored);
            $stored[$item->sourcekey] = [
                (int) $item->id, (int) $item->visible, $item->authorname, $item->sourceuserid,
                array_column($DB->get_records('vimigallery_comment', ['itemid' => $item->id], 'id'), 'content'),
            ];
        }
        return $stored;
    }

    /**
     * The sources whose lists can be too long.
     *
     * @return array
     */
    public static function source_provider(): array {
        return [
            'current maps' => ['working', 'vimipad_workspace'], 'submissions' => ['submissions', 'vimipad_workspace'],
            'database' => ['datafield', 'data_records'], 'quiz' => ['qtype', 'quiz_attempts'],
        ];
    }

    /**
     * Newer maps push the first ones out of the list. They stay in the gallery, with
     * their comments, their place and whether they are shown, until their origin is gone.
     *
     * @dataProvider source_provider
     * @param string $kind The source.
     * @param string $table Where the origins of the maps are.
     */
    public function test_pushed_out_is_not_gone(string $kind, string $table): void {
        global $DB, $PAGE;
        $settings = $this->prepare($kind);
        $first = $this->add($kind, 3, 1000);
        $gallery = $this->getDataGenerator()->create_module('vimigallery', $settings + [
            'course' => $this->course->id, 'freshness' => 'static', 'allowcomments' => 1, 'enablecompare' => 1,
        ]);
        $id = (int) $gallery->id;
        $context = \context_module::instance($gallery->cmid);
        $cm = get_coursemodule_from_id('vimigallery', $gallery->cmid);
        $itemids = array_column($this->stored($id), 0);
        $this->assertCount(3, $itemids);
        foreach ($itemids as $number => $itemid) {
            comment_service::post($cm, $itemid, 2, "Comment $number");
        }
        curation::set_order($id, array_reverse($itemids));
        curation::set_visible($id, $itemids[1], false);
        $before = $this->stored($id);

        $this->add($kind, source_interface::MAX_ITEMS - 1, 2000);
        $this->assertSame(2, vimigallery_rebuild_items($id, $context));
        $after = $this->stored($id);
        $this->assertCount(source_interface::MAX_ITEMS + 2, $after);
        $this->assertSame($before, array_slice($after, 0, 3));

        // The page keeps its bound and says so. One map is hidden, one too many is left.
        $page = new output\gallery(\cm_info::create($cm));
        $this->assertCount(source_interface::MAX_ITEMS, $page->get_outline());
        $this->assertTrue($page->is_limited());
        $notice = get_string('itemslimited', 'mod_vimigallery', source_interface::MAX_ITEMS);
        $renderer = $PAGE->get_renderer('mod_vimigallery');
        $this->assertStringContainsString(s($notice), s($renderer->render($page)));
        $this->assertStringContainsString(s($notice), s($renderer->render(new output\compare(\cm_info::create($cm)))));

        // Another refresh changes nothing.
        $this->assertSame(2, vimigallery_rebuild_items($id, $context));
        $this->assertSame($after, $this->stored($id));

        // Back in the list, a map is still the same one. Without its origin it goes.
        $newer = $DB->get_fieldset_sql("SELECT id FROM {{$table}} ORDER BY id DESC", null);
        $DB->delete_records_list($table, 'id', array_slice($newer, 0, 100));
        $DB->delete_records($table, ['id' => $first[2]]);
        $this->assertSame(0, vimigallery_rebuild_items($id, $context));
        $left = $this->stored($id);
        $this->assertCount(source_interface::MAX_ITEMS + 2 - 101, $left);
        $this->assertSame(array_slice($before, 1), array_slice($left, 0, 2));
        $page = new output\gallery(\cm_info::create($cm));
        $page->get_outline();
        $this->assertFalse($page->is_limited());
        $this->assertStringNotContainsString(s($notice), s($renderer->render($page)));
    }

    /**
     * Without the plugin that a source needs nobody can say whether a map is gone.
     */
    public function test_unreadable_source(): void {
        foreach (['datafield' => 'df1', 'qtype' => 'qa1_1'] as $kind => $key) {
            $settings = $this->prepare($kind);
            $this->add($kind, 1, 1000);
            $gallery = $this->getDataGenerator()->create_module('vimigallery', $settings + [
                'course' => $this->course->id, 'freshness' => 'static',
            ]);
            $before = $this->stored((int) $gallery->id);
            $this->assertCount(1, $before);

            $this->remove_plugin($kind, 'vimipad');
            $context = \context_module::instance($gallery->cmid);
            try {
                $this->assertSame(1, vimigallery_rebuild_items($gallery->id, $context));
                $this->assertSame([], vimigallery_make_source($gallery)->withheld(['something else'], 2));
            } finally {
                \core_component::reset();
            }
            $this->assertSame($before, $this->stored((int) $gallery->id));
            $this->assertSame(0, vimigallery_rebuild_items($gallery->id, $context));

            // Without the activity the maps are gone.
            $this->getDataGenerator()->get_plugin_generator('mod_vimigallery')
                ->delete_activity((int) $this->origin->cmid);
            $this->assertSame(0, vimigallery_rebuild_items($gallery->id, $context));
            $this->assertSame([], $this->stored((int) $gallery->id));
        }
    }

    /**
     * Turning to one map of a live gallery reads this map and not all, however many there are.
     * Every way to a map leads to the same one.
     *
     * @dataProvider source_provider
     * @param string $kind The source.
     */
    public function test_one_map_costs_the_same_among_many(string $kind): void {
        global $DB;
        $settings = $this->prepare($kind);
        $gallery = $this->getDataGenerator()->create_module('vimigallery', $settings + [
            'course' => $this->course->id, 'freshness' => 'live',
        ]);
        $source = vimigallery_make_source($gallery);
        $count = 0;
        $reads = [];
        foreach ([1, 20, source_interface::MAX_ITEMS] as $total) {
            $this->add($kind, $total - $count, 1000 + $count);
            $count = $total;
            $listed = $source->get_items();
            $this->assertCount($total, $listed);
            $cm = get_fast_modinfo($this->course)->get_cm($gallery->cmid);
            $outline = $one = null;
            $ways = [
                'outline' => function () use ($cm, &$outline): void {
                    $outline = (new output\gallery($cm))->get_outline();
                },
                'one' => function () use ($cm, $listed, &$one): void {
                    $one = (new output\gallery($cm))->get_item((string) end($listed)->id);
                },
            ];
            foreach ($ways as $name => $way) {
                $before = $DB->perf_get_reads();
                $way();
                $reads[$name][$total] = $DB->perf_get_reads() - $before;
            }
            $this->assertSame(array_column($listed, 'id'), array_column($outline, 'id'));
            $this->assertSame(array_column($listed, 'profile'), array_column($outline, 'profile'));
            $this->assertSame($listed[0]->mapjson, $outline[0]->mapjson);
            $this->assertSame(end($listed)->mapjson, $one->mapjson);
            if ($kind === 'qtype') {
                // Only the first map comes with the list, and only one with a direct request.
                $this->assertCount(1, array_filter(array_column($outline, 'mapjson')));
            }
        }
        foreach ($reads as $name => $numbers) {
            $this->assertLessThanOrEqual($numbers[1], $numbers[source_interface::MAX_ITEMS], "$name: " . json_encode($reads));
            $this->assertLessThanOrEqual(20, max($numbers), "$name: " . json_encode($reads));
        }
    }

    /**
     * Make Moodle forget an installed plugin until core_component is reset.
     *
     * @param string $type The kind of plugin.
     * @param string $name The plugin.
     */
    private function remove_plugin(string $type, string $name): void {
        \core_component::get_plugin_list($type);
        $plugins = new \ReflectionProperty(\core_component::class, 'plugins');
        $value = $plugins->getValue();
        unset($value[$type][$name]);
        $plugins->setValue(null, $value);
        $this->assertNull(\core_component::get_plugin_directory($type, $name));
    }

    /**
     * While somebody refreshes, nobody else does. Whoever comes second is told so
     * instead of working with what the first one is about to change.
     */
    public function test_one_refresh_at_a_time(): void {
        global $CFG;
        $settings = $this->prepare('datafield');
        $this->add('datafield', 2, 1000);
        $gallery = $this->getDataGenerator()->create_module('vimigallery', $settings + [
            'course' => $this->course->id, 'freshness' => 'static',
        ]);
        $id = (int) $gallery->id;
        $context = \context_module::instance($gallery->cmid);
        $before = $this->stored($id);
        $this->add('datafield', 1, 2000);

        // These locks exclude everybody, the same process included.
        require_once(__DIR__ . '/fixtures/impatient_lock_factory.php');
        $CFG->lock_factory = fixtures\impatient_lock_factory::class;
        $lock = \core\lock\lock_config::get_lock_factory('mod_vimigallery_items')->get_lock((string) $id, 0);
        try {
            vimigallery_rebuild_items($id, $context);
            $this->fail('Two refreshes at once.');
        } catch (\moodle_exception $e) {
            $this->assertSame('locktimeout', $e->errorcode);
        } finally {
            $lock->release();
        }
        $this->assertSame($before, $this->stored($id));
        $this->assertSame(0, vimigallery_rebuild_items($id, $context));
        $this->assertSame(0, vimigallery_rebuild_items($id, $context));
        $this->assertCount(3, $this->stored($id));
    }
}
