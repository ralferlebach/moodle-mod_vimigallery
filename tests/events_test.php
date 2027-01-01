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

use mod_vimigallery\event\comment_created;
use mod_vimigallery\event\course_module_instance_list_viewed;
use mod_vimigallery\event\maps_arranged;
use mod_vimigallery\event\maps_refreshed;
use mod_vimigallery\local\comment_service;
use mod_vimigallery\local\curation;

defined('MOODLE_INTERNAL') || die();

global $CFG;
require_once($CFG->dirroot . '/mod/vimigallery/lib.php');

/**
 * What the logs say about a gallery: what has happened, once, and nothing else.
 *
 * @package    mod_vimigallery
 * @copyright  2026 Ralf Erlebach
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers     \mod_vimigallery\event\comment_created
 * @covers     \mod_vimigallery\event\maps_arranged
 * @covers     \mod_vimigallery\event\maps_refreshed
 * @covers     \mod_vimigallery\event\course_module_instance_list_viewed
 * @covers     \mod_vimigallery\local\curation
 * @covers     \mod_vimigallery\local\comment_service
 */
final class events_test extends \advanced_testcase {
    /** @var \stdClass The gallery. */
    private \stdClass $gallery;

    /** @var \stdClass Its course module. */
    private \stdClass $cm;

    /** @var int The field of the database that the maps come from. */
    private int $fieldid;

    /** @var int[] The stored maps, in order. */
    private array $items;

    /**
     * A gallery with copies of three entries of a database.
     */
    protected function setUp(): void {
        global $DB;
        parent::setUp();
        $this->resetAfterTest();
        $this->setAdminUser();
        $gen = $this->getDataGenerator();
        $course = $gen->create_course();
        $data = $gen->create_module('data', ['course' => $course->id]);
        $this->fieldid = $DB->insert_record('data_fields', (object) [
            'dataid' => $data->id, 'type' => 'vimipad', 'name' => 'Map', 'description' => '',
        ]);
        for ($i = 1; $i <= 3; $i++) {
            $recordid = $DB->insert_record('data_records', (object) [
                'dataid' => $data->id, 'userid' => 2, 'groupid' => 0, 'approved' => 1, 'timecreated' => $i, 'timemodified' => $i,
            ]);
            $DB->insert_record('data_content', (object) [
                'fieldid' => $this->fieldid, 'recordid' => $recordid,
                'content' => '{"nodes":[{"stableid":"n1","label":"SECRET"}],"relations":[]}',
            ]);
        }
        $this->gallery = $gen->create_module('vimigallery', [
            'course' => $course->id, 'sourcetype' => 'datafield', 'datafieldsource' => $data->cmid . ':' . $this->fieldid,
            'freshness' => 'static', 'allowcomments' => 1,
        ]);
        $this->cm = get_coursemodule_from_id('vimigallery', $this->gallery->cmid);
        $this->items = $this->order();
    }

    /**
     * The stored maps.
     *
     * @return int[] In order.
     */
    private function order(): array {
        global $DB;
        return array_map('intval', array_keys(
            $DB->get_records('vimigallery_item', ['galleryid' => $this->gallery->id], 'sortorder', 'id')
        ));
    }

    /**
     * What the plugin logs while something is done.
     *
     * @param callable $work What is done.
     * @return \core\event\base[] The events, each checked for what all have in common.
     */
    private function logged(callable $work): array {
        $sink = $this->redirectEvents();
        try {
            $work();
        } catch (\moodle_exception $e) {
            $this->assertNotSame('', $e->getMessage());
        }
        $events = array_values(array_filter(
            $sink->get_events(),
            static fn(\core\event\base $event): bool => $event->component === 'mod_vimigallery'
        ));
        $sink->close();
        foreach ($events as $event) {
            $this->assertEquals(\context_module::instance($this->cm->id), $event->get_context());
            $this->assertStringNotContainsString('SECRET', json_encode($event->get_data()) . $event->get_description());
            $this->assertStringContainsString("'{$this->cm->id}'", $event->get_description());
            $this->assertStringNotContainsString('[[', $event::get_name());
            $this->assertSame((string) $this->cm->id, $event->get_url()->get_param('id'));
            $this->assertFalse($event::get_other_mapping());
            $this->assertSame($event->objecttable, $event::get_objectid_mapping()['db']);
            $this->assertEventContextNotUsed($event);
        }
        return $events;
    }

    /**
     * A comment is logged with its author and the map, but without a word of it.
     */
    public function test_comment(): void {
        $student = $this->getDataGenerator()->create_and_enrol(get_course($this->cm->course), 'student');
        $this->setUser($student);
        [$itemid] = $this->items;
        $answer = [];
        $events = $this->logged(function () use (&$answer, $itemid): void {
            $answer = external\post_comment::execute((int) $this->cm->id, $itemid, 'SECRET');
        });
        $this->assertCount(1, $events);
        $this->assertInstanceOf(comment_created::class, $events[0]);
        $this->assertEquals(
            [$answer['id'], $student->id, null, ['itemid' => $itemid], 'c', \core\event\base::LEVEL_PARTICIPATING],
            [$events[0]->objectid, $events[0]->userid, $events[0]->relateduserid, $events[0]->other, $events[0]->crud,
                $events[0]->edulevel]
        );
        $this->assertStringContainsString("'$itemid'", $events[0]->get_description());

        foreach ([[$itemid, '  '], [0, 'SECRET']] as [$id, $content]) {
            $this->assertSame([], $this->logged(fn() => comment_service::post($this->cm, $id, (int) $student->id, $content)));
        }
    }

    /**
     * Moving, sorting, hiding and showing are logged if they change something.
     */
    public function test_arrange(): void {
        [$a, $b, $c] = $this->items;
        $id = (int) $this->gallery->id;
        $steps = [
            ['order', 0, fn() => curation::move($id, $a, curation::DOWN)],
            [null, 0, fn() => curation::move($id, $b, curation::UP)],
            [null, 0, fn() => curation::move($id, 0, curation::UP)],
            ['order', 0, fn() => external\reorder::execute((int) $this->cm->id, [$c, $b, $a])],
            [null, 0, fn() => external\reorder::execute((int) $this->cm->id, [$c, $b, $a])],
            [null, 0, fn() => curation::normalise($id)],
            ['hide', $b, fn() => curation::set_visible($id, $b, false)],
            [null, 0, fn() => curation::set_visible($id, $b, false)],
            ['show', $b, fn() => curation::set_visible($id, $b, true)],
            [null, 0, fn() => curation::set_visible($id, $b, true)],
            [null, 0, fn() => curation::set_visible($id, 0, false)],
        ];
        foreach ($steps as $number => [$change, $itemid, $work]) {
            $events = $this->logged($work);
            $this->assertCount($change === null ? 0 : 1, $events, "Step $number");
            if ($change !== null) {
                $this->assertInstanceOf(maps_arranged::class, $events[0]);
                $this->assertEquals([$id, 2, 'u'], [$events[0]->objectid, $events[0]->userid, $events[0]->crud]);
                $this->assertSame(['change' => $change, 'itemid' => $itemid], $events[0]->other);
                $this->assertStringContainsString('order', $change === 'order' ? $events[0]->get_description() : 'order');
            }
        }
        $this->assertSame([$c, $b, $a], $this->order());
    }

    /**
     * A refresh is logged if the source has something new.
     */
    public function test_refresh(): void {
        global $DB;
        $id = (int) $this->gallery->id;
        $refresh = fn() => curation::refresh($id);
        $this->assertSame([], $this->logged($refresh));

        $DB->set_field('data_content', 'content', '{"nodes":[],"relations":[]}', ['fieldid' => $this->fieldid]);
        $events = $this->logged($refresh);
        $this->assertCount(1, $events);
        $this->assertInstanceOf(maps_refreshed::class, $events[0]);
        $this->assertEquals([$id, 'u', ['kept' => 0]], [$events[0]->objectid, $events[0]->crud, $events[0]->other]);
        $this->assertSame([], $this->logged($refresh));
        $DB->delete_records('data_content', ['fieldid' => $this->fieldid]);
        $this->assertCount(1, $this->logged($refresh));
        $this->assertSame([], $this->order());
    }

    /**
     * What fails, or has to wait too long for somebody else, changes nothing and is not logged.
     * The message about it can be read, on a page as well as in the answer of a web service.
     */
    public function test_nothing_logged_without_a_change(): void {
        global $CFG, $DB;
        [$a, $b, $c] = $this->items;
        $id = (int) $this->gallery->id;
        $before = $DB->get_records('vimigallery_item', ['galleryid' => $id]);
        $DB->set_field('data_content', 'content', '{"nodes":[],"relations":[]}', ['fieldid' => $this->fieldid]);
        $ways = [
            'mod_vimigallery_post_comment' => ['cmid' => $this->cm->id, 'itemid' => $a, 'content' => 'SECRET'],
            'mod_vimigallery_reorder' => ['cmid' => $this->cm->id, 'itemids' => [$c, $b, $a]],
        ];
        require_once(__DIR__ . '/fixtures/impatient_lock_factory.php');
        $CFG->lock_factory = fixtures\impatient_lock_factory::class;
        $lock = \core\lock\lock_config::get_lock_factory('mod_vimigallery_items')->get_lock((string) $id, 0);
        $message = get_string('locktimeout');
        $this->assertStringNotContainsString('[[', $message);
        try {
            foreach (
                [
                    fn() => curation::refresh($id), fn() => curation::move($id, $a, curation::DOWN),
                    fn() => curation::set_visible($id, $a, false),
                    fn() => comment_service::post($this->cm, $a, 2, 'SECRET'),
                ] as $work
            ) {
                $this->assertSame([], $this->logged($work));
                try {
                    $work();
                    $this->fail('Got in between.');
                } catch (\moodle_exception $e) {
                    $this->assertSame('locktimeout', $e->errorcode);
                    $this->assertSame($message, get_exception_info($e)->message);
                }
            }
            $_POST['sesskey'] = sesskey();
            foreach ($ways as $function => $arguments) {
                $answer = \core_external\external_api::call_external_function($function, $arguments, true);
                $this->assertTrue($answer['error']);
                $this->assertSame(['locktimeout', $message], [$answer['exception']->errorcode, $answer['exception']->message]);
            }
        } finally {
            $lock->release();
        }
        $this->assertEquals($before, $DB->get_records('vimigallery_item', ['galleryid' => $id]));
        $this->assertSame(0, $DB->count_records('vimigallery_comment'));

        // Afterwards everything works.
        foreach ($ways as $function => $arguments) {
            $answer = \core_external\external_api::call_external_function($function, $arguments, true);
            $this->assertFalse($answer['error']);
        }
        $this->assertSame([$c, $b, $a], $this->order());
        $this->assertCount(1, $this->logged(fn() => curation::refresh($id)));
    }

    /**
     * The list of galleries is logged as such, in the course.
     */
    public function test_list(): void {
        $context = \context_course::instance($this->cm->course);
        $event = course_module_instance_list_viewed::create(['context' => $context]);
        $sink = $this->redirectEvents();
        $event->trigger();
        $this->assertCount(1, $sink->get_events());
        $this->assertStringNotContainsString('[[', $event::get_name());
        $this->assertStringContainsString('mod/vimigallery/index.php', $event->get_url()->out(false));
    }
}
