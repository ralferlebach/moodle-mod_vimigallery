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
 * @covers     \mod_vimigallery\source\map_reader
 * @covers     \mod_vimigallery\source\map_table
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

    /** @var int[] The questions, if the source is a quiz. */
    private array $questionids = [];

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
            $this->questionids = [(int) $questions
                ->create_question('vimipad', 'stub', ['category' => $questions->create_question_category()->id])->id];
            quiz_add_quiz_question($this->questionids[0], $this->origin);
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
        $slots = array_map(fn(int $id): int => $quba->add_question(\question_bank::load_question($id), 1), $this->questionids);
        $quba->start_all_questions();
        foreach ($slots as $slot) {
            $quba->process_action($slot, ['answer' => self::MAP]);
            if (count($slots) > 1) {
                $quba->process_action($slot, ['answer' => self::MAP . ' ']);
            }
        }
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
     * Do something and count what is read from the database meanwhile.
     *
     * @param callable $way What to do.
     * @param int $limit From how many bytes a text is large.
     * @return array [int $large, int $bytes, mixed $result] How many large texts, how much of
     *     everything else, and what came out.
     */
    private function measure(callable $way, int $limit): array {
        global $DB;
        require_once(__DIR__ . '/fixtures/counting_database.php');
        $real = $DB;
        $DB = $counter = new fixtures\counting_database($real, $limit);
        try {
            $result = $way();
        } finally {
            $DB = $real;
        }
        return [$counter->large, $counter->bytes - $counter->large * $limit, $result];
    }

    /**
     * From a quiz with large maps only those are read that somebody gets to see.
     */
    public function test_maps_of_a_quiz_are_read_one_at_a_time(): void {
        global $DB;
        $this->prepare('qtype');
        // A second place with another question, and every answer changed a few times.
        $questions = $this->getDataGenerator()->get_plugin_generator('core_question');
        $category = $DB->get_field('question_bank_entries', 'questioncategoryid', []);
        $this->questionids[] = (int) $questions->create_question('vimipad', 'stub', ['category' => $category])->id;
        quiz_add_quiz_question($this->questionids[1], $this->origin);
        $map = fn(string $name): string => json_encode([
            'profile' => 'mindmap', 'layoutjson' => str_repeat('x', 1000), 'revision' => 1,
            'nodes' => [['stableid' => 'n', 'label' => $name, 'content' => str_repeat('y', 30000)]], 'relations' => [],
        ]);
        $limit = 30000;
        foreach (['reference', 'submissions'] as $mode) {
            $source = new source\qtype_source((int) $this->origin->cmid, $mode);
            $numbers = [];
            $count = 0;
            foreach ($mode === 'reference' ? [0] : [1, 20, source_interface::MAX_ITEMS] as $total) {
                $this->add('qtype', $total - $count, 1000 + $count);
                $count = $total;
                foreach (['question_attempt_step_data' => 'value', 'qtype_vimipad_options' => 'referencemap'] as $table => $field) {
                    foreach ($DB->get_records_select($table, $field === 'value' ? "name = 'answer'" : '1 = 1', [], 'id') as $row) {
                        $DB->set_field($table, $field, $map("$table $row->id"), ['id' => $row->id]);
                    }
                }
                $listed = $source->get_items();
                $this->assertCount(2 * max(1, $total), $listed);
                $this->assertCount(count($listed), array_unique(array_column($listed, 'mapjson')));
                [$large, $rest, $outline] = $this->measure(fn() => $source->get_outline(), $limit);
                $this->assertSame(1, $large, "$mode, outline of $total");
                $numbers['outline'][$total] = $rest;
                foreach ($listed as $number => $item) {
                    if ($number > 0) {
                        $item = clone $item;
                        $item->mapjson = '';
                    }
                    $this->assertEquals($item, $outline[$number]);
                }
                $this->assertSame('mindmap', $outline[0]->profile);
                [$large, $rest, $one] = $this->measure(fn() => $source->get_item(end($listed)->id), $limit);
                $this->assertSame(1, $large, "$mode, one of $total");
                $numbers['one'][$total] = $rest;
                $last = clone end($listed);
                $last->sortorder = 0;
                $this->assertEquals($last, $one);
            }
            // The rest is a few hundred bytes for each map of the list.
            foreach ($numbers as $way => $bytes) {
                $this->assertLessThan(20000 + 1000 * 2 * max(1, $count), end($bytes), "$mode, $way: " . json_encode($numbers));
            }
        }
    }

    /**
     * In a list there are only maps, however they are written. The first one is shown at once.
     */
    public function test_what_is_no_map_is_not_listed(): void {
        global $DB;
        $this->prepare('qtype');
        $source = new source\qtype_source((int) $this->origin->cmid, 'submissions');
        $values = [
            'nonsense', '', '{"profile":"mindmap","layoutjson":"', '{"profile":"mindmap"}', '{"profile":"mindmap","layoutjson":"}',
            '{"revision":0,"nodes":[],"profile":"argumentmap"}', '{"profile":"mindmap","nodes":[]}',
            "{\n \"profile\": \"mindmap\",\n \"nodes\": []\n}\n", '{"nodes":null}', '{"profile":["x"],"nodes":[]}', '[]',
        ];
        $this->add('qtype', count($values), 1000);
        $ids = $DB->get_fieldset_select('question_attempt_step_data', 'id', "name = 'answer' ORDER BY id");
        $this->assertCount(count($values), $ids);
        foreach ($ids as $number => $id) {
            $DB->set_field('question_attempt_step_data', 'value', $values[$number], ['id' => $id]);
        }
        // Those that begin and end like a map are listed, and say so if they are none.
        $listed = $source->get_items();
        $outline = $source->get_outline();
        $this->assertSame(array_column($listed, 'id'), array_column($outline, 'id'));
        $this->assertSame([true, true, false, false, false, true, false], array_column($listed, 'damaged'));
        $whole = array_values(array_filter($listed, static fn(\stdClass $item): bool => !$item->damaged));
        $this->assertSame(['argumentmap', 'mindmap', 'mindmap', 'conceptmap'], array_column($whole, 'profile'));
        $this->assertSame([''], array_unique(array_column($outline, 'mapjson')));
        foreach ($listed as $item) {
            try {
                $this->assertSame($item->mapjson, $source->get_item($item->id)->mapjson);
                $this->assertFalse($item->damaged);
            } catch (\moodle_exception $damaged) {
                $this->assertSame('error:invalidmapvalue', $damaged->errorcode);
                $this->assertTrue($item->damaged);
            }
        }
        $DB->delete_records_list('question_attempt_step_data', 'id', array_slice($ids, 0, 5));
        $this->assertSame([$values[5], '', '', '', ''], array_column($source->get_outline(), 'mapjson'));
        foreach (['', 'qa', 'qa1', "{$listed[0]->id}\n", 'qa1_1_1', 'qe1'] as $other) {
            $this->assertNull($source->get_item($other));
        }
    }

    /**
     * Maps that are written in another way or are damaged, among 1, 20 and 200 attempts with two places each.
     *
     * List, overview and single map agree, and the overview reads one map whatever they look like.
     */
    public function test_unusual_and_damaged_maps(): void {
        global $DB, $PAGE;
        $settings = $this->prepare('qtype');
        $questions = $this->getDataGenerator()->get_plugin_generator('core_question');
        $category = $DB->get_field('question_bank_entries', 'questioncategoryid', []);
        $this->questionids[] = (int) $questions->create_question('vimipad', 'stub', ['category' => $category])->id;
        quiz_add_quiz_question($this->questionids[1], $this->origin);
        $body = str_repeat('y', 30000);
        $ways = [
            // As ViMi Pad writes them.
            '{"profile":"mindmap","nodes":[{"stableid":"n","label":"L","content":"' . $body . '"}]}',
            // The same with the profile at the end and with spaces: valid, but it does not show at the beginning.
            '{ "nodes" : [{"stableid":"n","label":"L","content":"' . $body . '"}], "profile" : "mindmap" }',
            // Looks like the first one and is damaged in the middle.
            '{"profile":"mindmap","nodes":[{"stableid":"n","label":"L","content":"' . $body . '}]}',
        ];
        $gallery = $this->getDataGenerator()->create_module('vimigallery', $settings + [
            'course' => $this->course->id, 'freshness' => 'live',
        ]);
        foreach (['submissions', 'reference'] as $mode) {
            $source = new source\qtype_source((int) $this->origin->cmid, $mode);
            [$table, $field, $where] = $mode === 'reference'
                ? ['qtype_vimipad_options', 'referencemap', '1 = 1'] : ['question_attempt_step_data', 'value', "name = 'answer'"];
            $count = 0;
            foreach ($mode === 'reference' ? [0] : [1, 20, source_interface::MAX_ITEMS] as $total) {
                $this->add('qtype', $total - $count, 1000 + $count);
                $count = $total;
                foreach ($ways as $number => $value) {
                    $DB->set_field_select($table, $field, $value, $where);
                    [$large, $rest, $outline] = $this->measure(fn() => $source->get_outline(), 30000);
                    $this->assertCount(2 * max(1, $total), $outline, "$mode, $number, $total");
                    $this->assertSame(1, $large, "$mode, $number, $total");
                    $this->assertLessThan(20000 + 2000 * max(1, $total), $rest);
                    $last = end($outline)->id;
                    $listed = $source->get_items();
                    foreach (['id', 'sortorder', 'sourceuserid', 'questionslot', 'questionversion'] as $what) {
                        $this->assertSame(array_column($listed, $what), array_column($outline, $what));
                    }
                    $this->assertSame($number === 2, end($listed)->damaged);
                    if ($number < 2) {
                        $this->assertSame($value, $outline[0]->mapjson);
                        [$large, , $one] = $this->measure(fn() => $source->get_item($last), 30000);
                        $this->assertSame([1, 'mindmap', $value], [$large, $one->profile, $one->mapjson]);
                        continue;
                    }
                    // Whoever opens a damaged one is told so.
                    try {
                        $source->get_item($last);
                        $this->fail('A damaged map was opened.');
                    } catch (\moodle_exception $damaged) {
                        $this->assertSame('error:invalidmapvalue', $damaged->errorcode);
                    }
                    $this->assertSame([''], array_unique(array_column([...$listed, ...$outline], 'mapjson')));
                }
            }
        }

        // The web service says so too, and hands out what a map that turned out to be different needs.
        $answers = "name = 'answer'";
        $DB->set_field_select('question_attempt_step_data', 'value', $ways[1], $answers);
        $outline = (new source\qtype_source((int) $this->origin->cmid, 'submissions'))->get_outline();
        $last = end($outline)->id;
        $ask = fn(): array => \core_external\external_api::clean_returnvalue(
            external\get_item::execute_returns(),
            external\get_item::execute((int) $gallery->cmid, $last)
        );
        $answer = $ask();
        $this->assertSame('mindmap', $answer['profile']);
        $this->assertSame('mindmap', json_decode($answer['formconfigs'])->mindmap->profile);
        $DB->set_field_select('question_attempt_step_data', 'value', $ways[2], $answers);
        try {
            $ask();
            $this->fail('A damaged map was handed out.');
        } catch (\moodle_exception $damaged) {
            $this->assertSame('error:invalidmapvalue', $damaged->errorcode);
        }
        // On the page none of them comes with a map, not even the first one, so that each can say so in its place.
        $cm = get_fast_modinfo($this->course)->get_cm($gallery->cmid);
        $renderer = $PAGE->get_renderer('mod_vimigallery');
        $page = $renderer->render(new output\gallery($cm));
        $this->assertSame(2 * source_interface::MAX_ITEMS, substr_count($page, 'data-itemid='));
        $this->assertStringNotContainsString('yyyy', $page);
        $page = $renderer->render(new output\compare($cm, $last, $outline[0]->id));
        $this->assertSame(2, substr_count($page, s(get_string('error:invalidmapvalue', 'mod_vimipad', 'notjson'))));

        // Somebody without a right to it learns nothing about it.
        $this->setUser($this->getDataGenerator()->create_and_enrol($this->course, 'student'));
        try {
            $ask();
            $this->fail('A foreign map was handed out.');
        } catch (\moodle_exception $refused) {
            $this->assertSame('invaliditem', $refused->errorcode);
        }
    }

    /**
     * A copy stays when its original has been damaged, and is brought up to date when that is whole again.
     */
    public function test_a_copy_outlives_a_damaged_original(): void {
        global $DB;
        $settings = $this->prepare('qtype');
        $this->add('qtype', 2, 1000);
        $gallery = $this->getDataGenerator()->create_module('vimigallery', $settings + [
            'course' => $this->course->id, 'freshness' => 'static',
        ]);
        $context = \context_module::instance($gallery->cmid);
        $before = $this->stored((int) $gallery->id);
        $maps = fn(): array => array_values($DB->get_records_menu('vimigallery_item', [], 'sortorder', 'id, mapjson'));
        $this->assertSame([self::MAP, self::MAP], $maps());
        $DB->set_field('question_attempt_step_data', 'value', '{"profile":"mindmap","nodes":[}', ['name' => 'answer']);
        $this->assertSame(2, vimigallery_rebuild_items((int) $gallery->id, $context));
        $this->assertSame([$before, [self::MAP, self::MAP]], [$this->stored((int) $gallery->id), $maps()]);
        $whole = '{"nodes":[],"profile":"mindmap"}';
        $DB->set_field('question_attempt_step_data', 'value', $whole, ['name' => 'answer']);
        $this->assertSame(0, vimigallery_rebuild_items((int) $gallery->id, $context));
        $this->assertSame([$before, [$whole, $whole]], [$this->stored((int) $gallery->id), $maps()]);
    }

    /**
     * What counts as a map is the same for every activity it can come from.
     */
    public function test_what_is_a_map(): void {
        $cases = [
            '{"nodes":[]}' => 'conceptmap', '{"nodes":{}}' => 'conceptmap', " {\"nodes\":[]}\n" => 'conceptmap',
            '{"profile":"mindmap","nodes":[],"relations":[],"containers":[],"memberships":[]}' => 'mindmap',
            '{"profile":["x"],"nodes":[]}' => 'conceptmap', '{"profile":"is a <b>","nodes":[]}' => 'conceptmap',
            '{"profile":"unheardof","nodes":[]}' => 'unheardof',
            '' => null, 'null' => null, '[]' => null, '5' => null, '{"nodes":null}' => null, '{"nodes":"x"}' => null,
            '{"nodes":{"a":{}}}' => null, '{"nodes":[],"relations":"x"}' => null, '{"nodes":[]' => null,
        ];
        foreach ($cases as $json => $profile) {
            $this->assertSame($profile, source\map_reader::profile((string) $json), $json);
        }
        $this->assertNull(source\map_reader::profile(null));
        $this->assertNull(source\map_reader::profile(str_pad('{"nodes":[]}', \mod_vimipad\api\value::MAX_BYTES + 1)));
        $this->assertSame('conceptmap', source\map_reader::profile(
            str_pad('{"nodes":[]}', \mod_vimipad\api\value::MAX_BYTES)
        ));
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

    /**
     * Large maps from a database or an activity are read one at a time as well.
     *
     * One person can store many of them. If a page took them all, it would not come up for anybody.
     *
     * @dataProvider large_provider
     * @param string $kind The source.
     * @param string $table The table with the maps.
     * @param string $field The field with the map.
     */
    public function test_large_maps_are_read_one_at_a_time(string $kind, string $table, string $field): void {
        global $DB;
        $settings = $this->prepare($kind);
        $gallery = $this->getDataGenerator()->create_module('vimigallery', $settings + [
            'course' => $this->course->id, 'freshness' => 'live',
        ]);
        $this->add($kind, 20, 1000);
        $node = '[{"stableid":"n","label":"L","content":"' . str_repeat('y', 30000) . '"}]';
        $whole = '{"profile":"mindmap","nodes":' . $node . '}';
        $DB->set_field($table, $field, $whole, []);
        $source = vimigallery_make_source($gallery);
        $cm = get_fast_modinfo($this->course)->get_cm($gallery->cmid);
        [$large, $rest, $outline] = $this->measure(fn() => (new output\gallery($cm))->get_outline(), 30000);
        $this->assertCount(20, $outline);
        $this->assertSame(1, $large);
        $this->assertLessThan(60000, $rest);
        $this->assertSame([$whole] + array_fill(0, 20, ''), array_column($outline, 'mapjson'));
        $last = (string) end($outline)->id;
        [$large, , $one] = $this->measure(fn() => (new output\gallery($cm))->get_item($last), 30000);
        $this->assertSame([1, 'mindmap', $whole], [$large, $one->profile, $one->mapjson]);
        $listed = $source->get_items();
        foreach (['id', 'authorname', 'sourceuserid', 'sortorder'] as $what) {
            $this->assertSame(array_column($listed, $what), array_column($source->get_outline(), $what));
        }

        // One that is damaged in the middle is in every list, and whoever opens it is told so. No copy is made of it.
        $DB->set_field($table, $field, '{"profile":"mindmap","nodes":' . $node . '"}', []);
        $this->assertSame(array_column($outline, 'id'), array_column($source->get_items(), 'id'));
        $this->assertSame([true], array_unique(array_column($source->get_items(), 'damaged')));
        try {
            $source->get_item($last);
            $this->fail('A damaged map was opened.');
        } catch (\moodle_exception $damaged) {
            $this->assertSame('error:invalidmapvalue', $damaged->errorcode);
        }
        $this->assertSame(0, vimigallery_rebuild_items((int) $gallery->id, \context_module::instance($gallery->cmid)));

        // Nobody gets a map this way that is not in their list.
        $this->setUser($this->getDataGenerator()->create_and_enrol($this->course, 'student'));
        $mayread = $kind === 'datafield';
        $this->assertCount($mayread ? 20 : 0, $source->get_outline());
        if ($mayread) {
            $DB->set_field('data', 'approval', 1, []);
            $DB->set_field('data_records', 'approved', 0, ['id' => (int) substr($last, 2)]);
            $this->assertCount(19, $source->get_outline());
        }
        foreach ([$last, "$last\n", 'df', 'vp', 'vp0', '1'] as $other) {
            $this->assertNull($source->get_item($other));
        }
    }

    /**
     * Where the maps of these sources are.
     *
     * @return array
     */
    public static function large_provider(): array {
        return [
            'database' => ['datafield', 'data_content', 'content'],
            'submissions' => ['submissions', 'vimipad_snapshot', 'snapshotjson'],
        ];
    }

    /**
     * Whoever arranges a gallery gets by without its maps, so that large ones do not keep a teacher from it.
     */
    public function test_arranging_reads_no_maps(): void {
        global $DB, $PAGE;
        $settings = $this->prepare('datafield');
        $this->add('datafield', 3, 1000);
        $gallery = $this->getDataGenerator()->create_module('vimigallery', $settings + [
            'course' => $this->course->id, 'freshness' => 'static',
        ]);
        $DB->set_field('vimigallery_item', 'mapjson', str_repeat('y', 30000), ['galleryid' => $gallery->id]);
        $PAGE->set_url('/mod/vimigallery/arrange.php', ['id' => $gallery->cmid]);
        $cm = get_fast_modinfo($this->course)->get_cm($gallery->cmid);
        $PAGE->set_cm($cm);
        $ids = array_keys($DB->get_records('vimigallery_item', ['galleryid' => $gallery->id], 'sortorder', 'id'));
        [$large, , $page] = $this->measure(function () use ($cm, $gallery, $ids): string {
            local\curation::move((int) $gallery->id, $ids[0], local\curation::DOWN);
            local\curation::set_order((int) $gallery->id, array_reverse($ids));
            local\curation::normalise((int) $gallery->id);
            ob_start();
            (new output\arrange_page($cm, $gallery))->render();
            return ob_get_clean();
        }, 30000);
        $this->assertSame(0, $large);
        $this->assertSame(3, substr_count($page, 'data-itemid='));
        $this->assertSame(array_reverse($ids), array_keys(
            $DB->get_records('vimigallery_item', ['galleryid' => $gallery->id], 'sortorder', 'id')
        ));
    }
}
