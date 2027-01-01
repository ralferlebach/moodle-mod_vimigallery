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

use mod_vimigallery\local\curation;

// A page is no class, so no annotation can name it. Without one all of them count.
// phpcs:disable moodle.PHPUnit.TestCaseCovers

/**
 * The pages themselves: who gets in, what they do and what they print.
 *
 * @package    mod_vimigallery
 * @copyright  2026 Ralf Erlebach
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class pages_test extends \advanced_testcase {
    /** @var string Text that must never reach a page as it is. */
    private const EVIL = '"><script>alert(1)</script>';

    /** @var \stdClass The course. */
    private \stdClass $course;

    /** @var \stdClass The gallery. */
    private \stdClass $gallery;

    /** @var int[] The ids of its maps. */
    private array $items = [];

    /**
     * A gallery with stored maps whose texts are an attack.
     *
     * @param int $maps How many.
     * @param array $settings Settings of the gallery.
     */
    private function prepare(int $maps, array $settings = []): void {
        global $DB;
        $this->resetAfterTest();
        $this->setAdminUser();
        $gen = $this->getDataGenerator();
        $this->course = $gen->create_course(['fullname' => 'Course' . self::EVIL]);
        $this->gallery = $gen->create_module('vimigallery', $settings + [
            'course' => $this->course->id, 'name' => 'Gallery' . self::EVIL, 'showauthors' => 1, 'allowcomments' => 1,
        ]);
        for ($i = 0; $i < $maps; $i++) {
            $this->items[] = $DB->insert_record('vimigallery_item', (object) [
                'galleryid' => $this->gallery->id, 'sortorder' => $i, 'visible' => 1, 'sourcetype' => 'upload',
                'profile' => 'mindmap', 'authorname' => "Author $i" . self::EVIL, 'contenthash' => '', 'timecreated' => 1,
                'mapjson' => json_encode(['nodes' => [['stableid' => 'n1', 'label' => self::EVIL]], 'relations' => []]),
                'sourcekey' => "upload:$i",
            ]);
        }
    }

    /**
     * Open a page as a browser would.
     *
     * @param string $name The file.
     * @param array $params The parameters.
     * @param bool $post Whether they are sent with a form.
     * @return string What it prints.
     */
    private function open(string $name, array $params, bool $post = false): string {
        global $CFG, $OUTPUT, $PAGE;
        [$_GET, $_POST] = $post ? [[], $params + ['sesskey' => sesskey()]] : [$params, []];
        $PAGE = new \moodle_page();
        $OUTPUT = new \core\output\bootstrap_renderer();
        ob_start();
        try {
            // Outside of this class, as a web server does it.
            \Closure::bind(static function (string $vimipage): void {
                global $CFG, $COURSE, $DB, $OUTPUT, $PAGE, $SESSION, $USER;
                include($vimipage);
            }, null, null)($CFG->dirroot . '/mod/vimigallery/' . $name);
            return ob_get_contents();
        } finally {
            if (function_exists('vimi_keep_branches')) {
                // The measurement of branches, see .github/scripts/branch_coverage.php.
                vimi_keep_branches();
            }
            ob_end_clean();
            [$_GET, $_POST] = [[], []];
        }
    }

    /**
     * Open a page that must not appear.
     *
     * @param string $code The expected error.
     * @param string $name The file.
     * @param array $params The parameters.
     * @param bool $post Whether they are sent with a form.
     */
    private function refused(string $code, string $name, array $params, bool $post = false): void {
        try {
            $this->open($name, $params, $post);
            $this->fail("$name must not open.");
        } catch (\moodle_exception $e) {
            $this->assertSame($code, $e->errorcode);
        }
    }

    /**
     * Send a form on the page for arranging. It ends with a redirect, which tests cannot follow.
     *
     * @param array $params What the form sends.
     */
    private function act(array $params): void {
        $this->refused('redirecterrordetected', 'arrange.php', $params + ['id' => $this->gallery->cmid], true);
    }

    /**
     * The gallery page has the buttons somebody may use, and all texts are text.
     */
    public function test_view(): void {
        $this->prepare(2, ['enablecompare' => 1, 'intro' => 'Introduction']);
        $page = $this->open('view.php', ['id' => $this->gallery->cmid]);
        $links = ['/mod/vimigallery/arrange.php', '/mod/vimigallery/compare.php'];
        // Moodle has the name and the description in the header of the activity. Once is enough.
        $this->assertStringNotContainsString('Introduction', $page);
        $this->assertStringNotContainsString('<h2', $page);
        foreach ([...$links, s('Author 0' . self::EVIL)] as $text) {
            $this->assertStringContainsString($text, $page);
        }
        $this->assertStringNotContainsString(self::EVIL, $page);
        $this->assertStringNotContainsString('<script>alert(1)', $page);

        $learner = $this->getDataGenerator()->create_and_enrol($this->course, 'student');
        $this->setUser($learner);
        $page = $this->open('view.php', ['id' => $this->gallery->cmid]);
        $this->assertStringNotContainsString('/mod/vimigallery/arrange.php', $page);

        // Nobody gets in without the right to, and nobody from outside.
        $student = $this->role('student');
        assign_capability('mod/vimigallery:view', CAP_PROHIBIT, $student, \context_module::instance($this->gallery->cmid)->id);
        $this->refused('nopermissions', 'view.php', ['id' => $this->gallery->cmid]);
        $this->refused('nopermissions', 'compare.php', ['id' => $this->gallery->cmid]);
        $this->setUser($this->getDataGenerator()->create_user());
        foreach (['view.php', 'compare.php', 'arrange.php'] as $name) {
            $this->refused('redirecterrordetected', $name, ['id' => $this->gallery->cmid]);
        }
        $this->refused('redirecterrordetected', 'index.php', ['id' => $this->course->id]);
    }

    /**
     * A role by its short name.
     *
     * @param string $shortname The short name.
     * @return int
     */
    private function role(string $shortname): int {
        global $DB;
        return (int) $DB->get_field('role', 'id', ['shortname' => $shortname], MUST_EXIST);
    }

    /**
     * A gallery without maps, comparing and introduction is a short page.
     */
    public function test_view_of_an_empty_gallery(): void {
        global $DB;
        $this->prepare(0);
        $DB->set_field('vimigallery', 'intro', '', ['id' => $this->gallery->id]);
        $page = $this->open('view.php', ['id' => $this->gallery->cmid]);
        $this->assertStringContainsString(get_string('nomaps', 'mod_vimigallery'), $page);
        $this->assertStringNotContainsString('/mod/vimigallery/compare.php', $page);
        $this->assertStringNotContainsString('id="vimigalleryintro"', $page);
        // Without the setting there is no comparison.
        $this->refused('redirecterrordetected', 'compare.php', ['id' => $this->gallery->cmid]);

        $page = $this->open('arrange.php', ['id' => $this->gallery->cmid]);
        $this->assertStringContainsString(get_string('nomaps', 'mod_vimigallery'), $page);
        $this->assertStringNotContainsString('vimigallery-arrange-list', $page);
    }

    /**
     * The comparison before and after choosing, with and without names.
     */
    public function test_compare(): void {
        global $DB;
        $this->prepare(3, ['enablecompare' => 1]);
        $params = ['id' => $this->gallery->cmid];
        $chosen = $params + ['left' => $this->items[0], 'right' => $this->items[1]];
        $names = [0 => s('Author 0' . self::EVIL), 1 => s('Author 1' . self::EVIL), 2 => s('Author 2' . self::EVIL)];
        $neutral = array_map(fn(int $n): string => get_string('mapn', 'mod_vimigallery', $n), [1, 2, 3]);
        foreach ([1, 0] as $show) {
            $DB->set_field('vimigallery', 'showauthors', $show, ['id' => $this->gallery->id]);
            [$expected, $hidden] = $show ? [$names, $neutral] : [$neutral, $names];
            foreach ([$params, $chosen] as $query) {
                $page = $this->open('compare.php', $query);
                foreach ($expected as $label) {
                    // Each label is offered on both sides, once.
                    $this->assertSame(2, preg_match_all('~<option[^>]*>' . preg_quote($label, '~') . '</option>~', $page));
                }
                foreach ($hidden as $label) {
                    $this->assertStringNotContainsString($label, $page);
                }
                $this->assertStringNotContainsString(self::EVIL, $page);
                $this->assertSame($query === $chosen ? 2 : 0, substr_count($page, 'data-compare-side='));
            }
        }
    }

    /**
     * Every button on the page for arranging does what it says, and only when sent as a form.
     */
    public function test_arrange(): void {
        global $DB;
        $this->prepare(3);
        [$a, $b, $c] = $this->items;
        $order = fn(): array => array_map('intval', $DB->get_fieldset_select(
            'vimigallery_item',
            'id',
            'galleryid = ? ORDER BY sortorder',
            [$this->gallery->id]
        ));
        $page = $this->open('arrange.php', ['id' => $this->gallery->cmid, 'action' => 'down', 'item' => $a]);
        $this->assertSame([$a, $b, $c], $order());
        $this->assertStringNotContainsString(self::EVIL, $page);
        foreach (['up' => 2, 'down' => 2, 'hide' => 3, 'show' => 0, 'refresh' => 0] as $action => $count) {
            $this->assertSame($count, substr_count($page, 'name="action" value="' . $action . '"'), $action);
        }

        $this->act(['action' => 'down', 'item' => $a]);
        $this->assertSame([$b, $a, $c], $order());
        $this->act(['action' => 'up', 'item' => $c]);
        $this->assertSame([$b, $c, $a], $order());
        $this->act(['action' => 'hide', 'item' => $c]);
        $this->assertEquals(0, $DB->get_field('vimigallery_item', 'visible', ['id' => $c]));
        $page = $this->open('arrange.php', ['id' => $this->gallery->cmid]);
        $this->assertSame(1, substr_count($page, 'name="action" value="show"'));
        $this->act(['action' => 'show', 'item' => $c]);
        $this->assertEquals(1, $DB->get_field('vimigallery_item', 'visible', ['id' => $c]));
        $this->act(['action' => 'nonsense', 'item' => $c]);
        $this->assertSame([$b, $c, $a], $order());

        // A file that is not shown is named here.
        $this->assertStringNotContainsString('These files cannot be shown', $page);
        get_file_storage()->create_file_from_string([
            'contextid' => \context_module::instance($this->gallery->cmid)->id, 'component' => 'mod_vimigallery',
            'filearea' => 'source', 'itemid' => 0, 'filepath' => '/', 'filename' => 'Broken old.json',
        ], '[1]');
        $page = $this->open('arrange.php', ['id' => $this->gallery->cmid]);
        $this->assertStringContainsString('ViMi Pad map: Broken old.json', $page);

        // Without the key of the session nothing happens.
        $this->refused('invalidsesskey', 'arrange.php', [
            'id' => $this->gallery->cmid, 'action' => 'hide', 'item' => $a, 'sesskey' => 'wrong',
        ], true);
        $this->assertEquals(1, $DB->get_field('vimigallery_item', 'visible', ['id' => $a]));

        // It is a page for those who manage the gallery.
        $this->setUser($this->getDataGenerator()->create_and_enrol($this->course, 'student'));
        $this->refused('nopermissions', 'arrange.php', ['id' => $this->gallery->cmid]);
        $this->refused('nopermissions', 'arrange.php', ['id' => $this->gallery->cmid, 'action' => 'hide', 'item' => $a], true);
        $this->assertEquals(1, $DB->get_field('vimigallery_item', 'visible', ['id' => $a]));
    }

    /**
     * While somebody else changes the gallery, each button on the page says so and changes nothing.
     * Afterwards it works, the same form included.
     */
    public function test_buttons_wait_their_turn(): void {
        global $CFG, $DB;
        $this->prepare(3);
        $gen = $this->getDataGenerator();
        $pad = $gen->create_module('vimipad', ['course' => $this->course->id]);
        $gen->get_plugin_generator('mod_vimipad')->create_workspace($pad, (int) $gen->create_user()->id, []);
        $DB->update_record('vimigallery', (object) ['id' => $this->gallery->id, 'sourcetype' => 'vimipad',
            'sourcemode' => 'working', 'sourcecmid' => $pad->cmid, 'freshness' => 'static']);
        $state = fn(): string => json_encode([
            $DB->get_records('vimigallery_item', [], 'id'), $DB->get_records('vimigallery', [], 'id'),
        ]);
        require_once(__DIR__ . '/fixtures/impatient_lock_factory.php');
        $CFG->lock_factory = fixtures\impatient_lock_factory::class;
        $locks = \core\lock\lock_config::get_lock_factory('mod_vimigallery_items');
        $sent = [
            ['down', $this->items[0]], ['up', $this->items[2]],
            ['hide', $this->items[1]], ['show', $this->items[1]], ['refresh', 0],
        ];
        foreach ($sent as [$action, $item]) {
            $form = ['id' => $this->gallery->cmid, 'action' => $action, 'item' => $item];
            $before = $state();
            $events = $this->redirectEvents();
            $lock = $locks->get_lock((string) $this->gallery->id, 0);
            try {
                $this->open('arrange.php', $form, true);
                $this->fail("$action did not wait");
            } catch (\moodle_exception $busy) {
                // What Moodle prints for it is a sentence of its own, not the name of one.
                $this->assertSame(['locktimeout', 'core_moodle'], [$busy->errorcode, $busy->module]);
                $this->assertStringContainsString(get_string('locktimeout'), $busy->getMessage());
                $this->assertStringNotContainsString('[[', $busy->getMessage());
            } finally {
                $lock->release();
            }
            $this->assertSame($before, $state(), $action);
            $this->assertSame([], $events->get_events(), $action);
            $this->act($form);
            $this->assertNotSame($before, $state(), $action);
            $this->assertNotSame([], $events->get_events(), $action);
            $events->close();
        }
    }

    /**
     * Copies of working states can be refreshed from the page. It names the owner of a
     * map only to those who may open the map.
     */
    public function test_refresh(): void {
        global $DB;
        $this->prepare(0);
        $gen = $this->getDataGenerator();
        $pad = $gen->create_module('vimipad', ['course' => $this->course->id]);
        $learner = $gen->create_and_enrol($this->course, 'student', ['firstname' => 'Ada', 'lastname' => 'L']);
        $gen->get_plugin_generator('mod_vimipad')->create_workspace($pad, (int) $learner->id, []);
        $this->gallery = $gen->create_module('vimigallery', [
            'course' => $this->course->id, 'sourcetype' => 'vimipad', 'vimipadsource' => $pad->cmid,
            'sourcemode' => 'working', 'freshness' => 'static',
        ]);
        $page = $this->open('arrange.php', ['id' => $this->gallery->cmid]);
        $this->assertStringContainsString('name="action" value="refresh"', $page);
        $this->assertStringContainsString('Ada L', $page);
        $this->act(['action' => 'refresh']);

        // Somebody who may arrange but not see the maps.
        $roleid = $gen->create_role();
        foreach (['view', 'manageitems'] as $right) {
            assign_capability("mod/vimigallery:$right", CAP_ALLOW, $roleid, \context_system::instance(), true);
        }
        $helper = $gen->create_user();
        $gen->enrol_user($helper->id, $this->course->id, $roleid);
        $this->setUser($helper);
        $page = $this->open('arrange.php', ['id' => $this->gallery->cmid]);
        $this->assertStringContainsString('vimigallery-arrange-item', $page);
        $this->assertStringNotContainsString('Ada L', $page);
        $this->act(['action' => 'refresh']);
        $this->assertSame(1, $DB->count_records('vimigallery_item', ['galleryid' => $this->gallery->id]));
    }

    /**
     * The list of galleries in a course.
     */
    public function test_index(): void {
        $this->prepare(0);
        $sink = $this->redirectEvents();
        $page = $this->open('index.php', ['id' => $this->course->id]);
        $viewed = array_values(array_filter(
            $sink->get_events(),
            static fn(\core\event\base $event): bool => $event instanceof event\course_module_instance_list_viewed
        ));
        $sink->close();
        $this->assertCount(1, $viewed);
        $this->assertEquals(\context_course::instance($this->course->id), $viewed[0]->get_context());
        $this->assertStringContainsString('/mod/vimigallery/view.php?id=' . $this->gallery->cmid, $page);
        $this->assertStringNotContainsString(self::EVIL, $page);

        $this->getDataGenerator()->get_plugin_generator('mod_vimigallery')
            ->delete_activity((int) $this->gallery->cmid);
        $page = $this->open('index.php', ['id' => $this->course->id]);
        $this->assertStringNotContainsString('/mod/vimigallery/view.php', $page);
        $this->assertStringContainsString(
            get_string('thereareno', 'moodle', get_string('modulenameplural', 'mod_vimigallery')),
            $page
        );
    }

    /**
     * Whoever opens the page has viewed the activity.
     */
    public function test_viewing_completes(): void {
        global $CFG, $DB;
        require_once($CFG->libdir . '/completionlib.php');
        $CFG->enablecompletion = 1;
        $this->prepare(1);
        $DB->set_field('course', 'enablecompletion', 1, ['id' => $this->course->id]);
        $DB->update_record('course_modules', (object) [
            'id' => $this->gallery->cmid, 'completion' => COMPLETION_TRACKING_AUTOMATIC, 'completionview' => 1,
        ]);
        rebuild_course_cache($this->course->id, true);
        $learner = $this->getDataGenerator()->create_and_enrol($this->course, 'student');
        $this->setUser($learner);
        $state = function () use ($learner): int {
            [$course, $cm] = get_course_and_cm_from_cmid($this->gallery->cmid);
            return (int) (new \completion_info($course))->get_data($cm, false, $learner->id)->completionstate;
        };
        $this->assertSame(COMPLETION_INCOMPLETE, $state());
        $this->open('view.php', ['id' => $this->gallery->cmid]);
        $this->assertSame(COMPLETION_COMPLETE, $state());
    }
}
