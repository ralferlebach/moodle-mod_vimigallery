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

// A page is no class, so no annotation can name it. Without one all of them count.
// phpcs:disable moodle.PHPUnit.TestCaseCovers

/**
 * Comments from the time before there was a limit: 1.1.0 stored any number of them, and a backup can bring them.
 *
 * They are all kept, but no page reads more of them than it can show.
 *
 * @package    mod_vimigallery
 * @copyright  2026 Ralf Erlebach
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class old_comments_test extends \advanced_testcase {
    /** @var \stdClass The course. */
    private \stdClass $course;

    /** @var \stdClass The gallery. */
    private \stdClass $gallery;

    /** @var int[] The maps. */
    private array $maps = [];

    /** @var \stdClass Who wrote all of it. */
    private \stdClass $author;

    /**
     * A gallery with some maps, and one person who has written in it.
     *
     * @param int $maps How many maps.
     */
    private function prepare(int $maps): void {
        global $DB;
        $this->resetAfterTest();
        $gen = $this->getDataGenerator();
        $this->course = $gen->create_course();
        $this->author = $gen->create_and_enrol($this->course, 'student', ['firstname' => 'Ada', 'lastname' => 'O & Long']);
        $this->gallery = $gen->create_module('vimigallery', [
            'course' => $this->course->id, 'allowcomments' => 1, 'showauthors' => 1,
        ]);
        for ($i = 0; $i < $maps; $i++) {
            $this->maps[] = (int) $DB->insert_record('vimigallery_item', (object) [
                'galleryid' => $this->gallery->id, 'sortorder' => $i, 'visible' => 1, 'sourcetype' => 'upload',
                'profile' => 'conceptmap', 'mapjson' => '{"nodes":[]}', 'authorname' => "Map <$i>", 'sourcekey' => "upload:$i",
                'learnerwork' => 0, 'timecreated' => 1,
            ]);
        }
    }

    /**
     * Store comments as 1.1.0 did, without asking how many there are.
     *
     * @param int $map The map, by its position.
     * @param int $count How many.
     * @param string $text What they say, after their number.
     */
    private function write(int $map, int $count, string $text): void {
        global $DB;
        $DB->insert_records('vimigallery_comment', array_map(fn(int $number): \stdClass => (object) [
            'galleryid' => $this->gallery->id, 'itemid' => $this->maps[$map], 'userid' => $this->author->id,
            'content' => "#$number# $text", 'format' => FORMAT_PLAIN, 'timecreated' => $number, 'timemodified' => $number,
        ], range(1, $count)));
    }

    /**
     * The page of the gallery, and how much was read for it.
     *
     * @return array The page and the bytes.
     */
    private function view(): array {
        global $DB, $PAGE;
        require_once(__DIR__ . '/fixtures/counting_database.php');
        $PAGE = new \moodle_page();
        $PAGE->set_url('/mod/vimigallery/view.php', ['id' => $this->gallery->cmid]);
        $PAGE->set_context(\context_module::instance($this->gallery->cmid));
        $renderer = $PAGE->get_renderer('mod_vimigallery');
        $gallery = new output\gallery(get_fast_modinfo($this->course)->get_cm($this->gallery->cmid));
        $real = $DB;
        $DB = $counter = new fixtures\counting_database($real, PHP_INT_MAX);
        try {
            $page = $renderer->render($gallery);
        } finally {
            $DB = $real;
        }
        return [$page, $counter->bytes, $counter->rows];
    }

    /**
     * Open the page with all comments on a map.
     *
     * @param array $params The parameters of the address.
     * @return string The page.
     */
    private function open(array $params): string {
        global $CFG, $OUTPUT, $PAGE;
        $_GET = $params;
        $PAGE = new \moodle_page();
        $OUTPUT = new \core\output\bootstrap_renderer();
        ob_start();
        try {
            // Outside of this class, as a web server does it.
            \Closure::bind(static function (string $vimipage): void {
                global $CFG, $COURSE, $DB, $OUTPUT, $PAGE, $SESSION, $USER;
                include($vimipage);
            }, null, null)($CFG->dirroot . '/mod/vimigallery/comments.php');
            return ob_get_contents();
        } finally {
            if (function_exists('vimi_keep_branches')) {
                // The measurement of branches, see .github/scripts/branch_coverage.php.
                vimi_keep_branches();
            }
            ob_end_clean();
            $_GET = [];
        }
    }

    /**
     * The numbers of the comments in a page, in its order.
     *
     * @param string $page The page.
     * @return int[]
     */
    private static function numbers(string $page): array {
        preg_match_all('/vimigallery-comment-body">#(\d+)#/', $page, $found);
        return array_map('intval', $found[1]);
    }

    /**
     * Far more comments than one person may write now: the page shows the latest ones and leads to the others.
     */
    public function test_many_comments(): void {
        global $DB;
        $this->prepare(3);
        $count = 3 * comment_service::MAX_COMMENTS;
        $this->write(0, $count, 'short');
        $this->write(1, 2, 'short');
        $this->setUser($this->getDataGenerator()->create_and_enrol($this->course, 'student'));
        [$page, $bytes, $rows] = $this->view();
        $this->assertSame([...range($count - comment_service::PER_MAP + 1, $count), 1, 2], self::numbers($page));
        $this->assertSame(1, substr_count($page, '/mod/vimigallery/comments.php'));
        $this->assertStringContainsString(get_string('allcomments', 'mod_vimigallery'), $page);

        // Neither the bytes read nor the comment rows visited grow with the stock.
        $this->write(0, 5 * $count, 'short');
        [, $morebytes, $morerows] = $this->view();
        $this->assertEqualsWithDelta($bytes, $morebytes, 500);
        $this->assertEqualsWithDelta($rows, $morerows, 5);
        $this->assertLessThan((count($this->maps) + 1) * (comment_service::PER_MAP + 1), $rows);

        // A hidden map costs nothing, and its comments can no more be opened than the map.
        $DB->set_field('vimigallery_item', 'visible', 0, ['id' => $this->maps[0]]);
        [$page, $less] = $this->view();
        $this->assertSame([1, 2], self::numbers($page));
        $this->assertLessThan($bytes - 50 * 10, $less);

        // None of it is gone.
        $this->assertSame(6 * $count + 2, $DB->count_records('vimigallery_comment'));
    }

    /**
     * Long comments on many maps: each map has its latest one, and altogether it is not too much.
     */
    public function test_long_comments(): void {
        $this->prepare(20);
        $long = str_repeat("\u{1F600}", comment_service::MAX_LENGTH - 10);
        foreach (array_keys($this->maps) as $map) {
            $this->write($map, 12, $long);
        }
        $loaded = comment_service::get_for_items($this->maps);
        $this->assertCount(20, $loaded);
        $characters = 0;
        foreach ($loaded as $map) {
            // Every map shows its latest, and says there are more behind the budget.
            $this->assertNotEmpty($map->comments);
            $this->assertStringStartsWith('#12#', end($map->comments)->content);
            $this->assertTrue($map->more);
            $characters += array_sum(array_map('core_text::strlen', array_column($map->comments, 'content')));
        }
        $this->assertLessThanOrEqual(comment_service::PER_PAGE_CHARACTERS, $characters);
        $this->assertGreaterThan(0.9 * comment_service::PER_PAGE_CHARACTERS, $characters);
        [$page, $bytes] = $this->view();
        $this->assertSame(20, substr_count($page, '/mod/vimigallery/comments.php'));
        $this->assertLessThan(4.5 * comment_service::PER_PAGE_CHARACTERS, $bytes);

        // One that is longer than any comment may be, from a forged backup.
        $this->write(0, 1, str_repeat('x', 5 * comment_service::MAX_LENGTH));
        foreach (comment_service::get_page($this->maps[0])->comments as $comment) {
            $this->assertLessThanOrEqual(comment_service::MAX_LENGTH, \core_text::strlen($comment->content));
        }
    }

    /**
     * All comments on a map, page by page: none is missing, none twice, and markup is text.
     */
    public function test_all_comments(): void {
        global $DB;
        $this->prepare(2);
        $this->write(0, 120, '<b>bold</b>');
        $this->write(1, 1, 'other map');
        $this->setUser($this->getDataGenerator()->create_and_enrol($this->course, 'student'));
        $open = fn(array $p): string => $this->open(['id' => $this->gallery->cmid, 'item' => $this->maps[0]] + $p);
        $seen = [];
        $params = [];
        $pages = 0;
        do {
            $page = $open($params);
            $pages++;
            $nums = self::numbers($page);
            $this->assertLessThanOrEqual(comment_service::PER_MAP, count($nums));
            $seen = [...$seen, ...$nums];
            $this->assertStringNotContainsString('<b>bold', $page);
            $this->assertStringNotContainsString('other map', $page);
            $this->assertStringContainsString('Ada O &amp; Long', $page);
            $this->assertStringContainsString('Map &lt;0&gt;', $page);
            $this->assertStringContainsString('/mod/vimigallery/view.php?id=' . $this->gallery->cmid, $page);
            // Follow the page's own "next" link, as a reader would.
            $params = preg_match('~comments\\.php\\?[^"\']*?after=(\\d+)~', $page, $m) ? ['after' => (int) $m[1]] : null;
        } while ($params !== null && $pages < 10);
        $this->assertSame(range(1, 120), $seen);
        // The last page shows the newest, an address from before the first one shows the oldest.
        $this->assertSame(range(71, 120), self::numbers($open(['before' => comment_service::END])));
        $this->assertSame(range(1, 50), self::numbers($open(['after' => PHP_INT_MAX])));

        // Without names of the maps there is none here either. Who wrote a comment is always said.
        $DB->set_field('vimigallery', 'showauthors', 0, ['id' => $this->gallery->id]);
        $page = $open([]);
        $this->assertStringNotContainsString('Map &lt;0&gt;', $page);
        $this->assertStringContainsString('Ada O &amp; Long', $page);
    }

    /**
     * Whoever does not see the map in the gallery does not get to its comments.
     */
    public function test_who_may_read(): void {
        global $DB;
        $this->prepare(2);
        $this->write(0, 60, 'secret');
        $gen = $this->getDataGenerator();
        [$student, $outsider] = [$gen->create_and_enrol($this->course, 'student'), $gen->create_user()];
        $refused = function (string $code, int $map, ?int $cmid = null): void {
            try {
                $this->open(['id' => $cmid ?? $this->gallery->cmid, 'item' => $map]);
                $this->fail("Opened instead of: $code");
            } catch (\moodle_exception $e) {
                $this->assertSame($code, $e->errorcode);
                $this->assertStringNotContainsString('secret', $e->getMessage());
            }
        };
        $this->setUser($student);
        $this->assertCount(50, self::numbers($this->open(['id' => $this->gallery->cmid, 'item' => $this->maps[0]])));
        $refused('invaliditem', 0);
        $refused('invaliditem', -1);

        // By the address of another gallery.
        $other = $gen->create_module('vimigallery', ['course' => $this->course->id, 'allowcomments' => 1]);
        $refused('invaliditem', $this->maps[0], (int) $other->cmid);

        $DB->set_field('vimigallery_item', 'visible', 0, ['id' => $this->maps[0]]);
        $refused('invaliditem', $this->maps[0]);
        $DB->set_field('vimigallery_item', 'visible', 1, ['id' => $this->maps[0]]);

        // Copies of working states follow the rules of their activity, and there is none any more.
        $DB->set_field('vimigallery_item', 'sourcekey', 'vpw1', ['id' => $this->maps[0]]);
        $refused('invaliditem', $this->maps[0]);
        $DB->set_field('vimigallery_item', 'sourcekey', 'upload:0', ['id' => $this->maps[0]]);

        $DB->set_field('vimigallery', 'allowcomments', 0, ['id' => $this->gallery->id]);
        $refused('invaliditem', $this->maps[0]);
        $DB->set_field('vimigallery', 'allowcomments', 1, ['id' => $this->gallery->id]);

        $context = \context_module::instance($this->gallery->cmid);
        $role = (int) $DB->get_field('role', 'id', ['shortname' => 'student']);
        assign_capability('mod/vimigallery:view', CAP_PROHIBIT, $role, $context->id, true);
        $refused('nopermissions', $this->maps[0]);
        $this->setUser($outsider);
        $refused('redirecterrordetected', $this->maps[0]);
    }
}
