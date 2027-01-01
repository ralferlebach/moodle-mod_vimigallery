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

namespace mod_vimigallery\local;

/**
 * Learner comments on individual maps.
 *
 * @package    mod_vimigallery
 * @copyright  2026 Ralf Erlebach
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class comment_service {
    /** @var int Maximum stored comment length. */
    public const MAX_LENGTH = 20000;

    /**
     * @var int The most comments of one person in a gallery, so that nobody drowns what the others say.
     */
    public const MAX_COMMENTS = 1000;

    /** @var int The most characters in all comments of one person in a gallery. */
    public const MAX_CHARACTERS = 200000;

    /** @var int The most comments on one map that a page reads. */
    public const PER_MAP = 50;

    /** @var int The most characters in all comments that the page of a gallery reads. */
    public const PER_PAGE_CHARACTERS = 500000;

    /**
     * Store a comment on a map and refresh completion for the author.
     *
     * @param \stdClass $cm The gallery course module.
     * @param int $itemid The map (vimigallery_item) id.
     * @param int $userid The author.
     * @param string $content The comment text.
     * @return \stdClass The stored comment record.
     */
    public static function post(\stdClass $cm, int $itemid, int $userid, string $content): \stdClass {
        global $CFG, $DB;

        $content = \core_text::substr(trim($content), 0, self::MAX_LENGTH);
        if ($content === '') {
            throw new \moodle_exception('emptycomment', 'mod_vimigallery');
        }

        // Under the lock of the gallery: a refresh may be taking the map away just now.
        require_once($CFG->dirroot . '/mod/vimigallery/lib.php');
        $record = vimigallery_exclusively(
            (int) $cm->instance,
            static fn(): \stdClass|string => self::store($cm, $itemid, $userid, $content)
        );
        if (is_string($record)) {
            throw new \moodle_exception($record, 'mod_vimigallery');
        }

        \mod_vimigallery\event\comment_created::create([
            'context' => \context_module::instance($cm->id),
            'objectid' => $record->id,
            'userid' => $userid,
            'other' => ['itemid' => $itemid],
        ])->trigger();

        // Refresh completion for the author.
        $course = get_course($cm->course);
        $completion = new \completion_info($course);
        if ($completion->is_enabled($cm)) {
            $completion->update_state($cm, COMPLETION_UNKNOWN, $userid);
        }

        return $record;
    }

    /**
     * Check that a map can be commented on and store the comment.
     *
     * @param \stdClass $cm The gallery course module.
     * @param int $itemid The map (vimigallery_item) id.
     * @param int $userid The author.
     * @param string $content The comment text.
     * @return \stdClass|string The stored comment record, or the error if this map takes no comment from this person.
     */
    private static function store(\stdClass $cm, int $itemid, int $userid, string $content): \stdClass|string {
        global $DB;

        // The item must belong to this gallery and be one the reader can see:
        // a hidden item has been curated away, so it must not collect comments
        // even if someone knows its id.
        if ((new \mod_vimigallery\output\gallery(\cm_info::create($cm)))->get_stored($itemid, $userid) === null) {
            return 'invaliditem';
        }
        $sofar = $DB->get_record_sql(
            'SELECT COUNT(1) AS comments, SUM(' . $DB->sql_length('content') . ') AS characters
               FROM {vimigallery_comment}
              WHERE galleryid = ? AND userid = ?',
            [$cm->instance, $userid]
        );
        if (
            $sofar->comments >= self::MAX_COMMENTS
            || (int) $sofar->characters + \core_text::strlen($content) > self::MAX_CHARACTERS
        ) {
            return 'error:commentlimit';
        }

        $now = time();
        $record = (object) [
            'galleryid' => (int) $cm->instance,
            'itemid' => $itemid,
            'userid' => $userid,
            'content' => $content,
            'format' => FORMAT_PLAIN,
            'timecreated' => $now,
            'timemodified' => $now,
        ];
        $record->id = $DB->insert_record('vimigallery_comment', $record);
        return $record;
    }

    /**
     * The latest comments on some maps, grouped by map, and how many there are of each.
     *
     * What is read has a bound, however many there are: the limits for writing came later than
     * the comments, and a backup can bring any number. The latest comment of each map comes
     * first, then the second one of each, until there are enough. The others are on a page of
     * their own, see {@see comment_service::get_page()}. All of this takes a few queries for the
     * whole page. It takes the maps that are shown, so that comments on a hidden one cost nothing.
     *
     * @param int[] $itemids The maps.
     * @return \stdClass[] By map: 'total', the number of comments, and 'comments', the latest ones,
     *     oldest first and each with authorname. A map without any is not in it.
     */
    public static function get_for_items(array $itemids): array {
        global $DB;

        if ($itemids === []) {
            return [];
        }
        [$insql, $params] = $DB->get_in_or_equal($itemids);
        $maps = $DB->get_records_sql(
            "SELECT itemid, COUNT(1) AS total FROM {vimigallery_comment} WHERE itemid $insql GROUP BY itemid",
            $params
        );
        if (empty($maps)) {
            return [];
        }
        $latest = $DB->get_records_sql(
            'SELECT c.id, ' . $DB->sql_length('c.content') . " AS characters
               FROM (SELECT id, ROW_NUMBER() OVER (PARTITION BY itemid ORDER BY timecreated DESC, id DESC) AS place
                       FROM {vimigallery_comment}
                      WHERE itemid $insql) ranked
               JOIN {vimigallery_comment} c ON c.id = ranked.id
              WHERE ranked.place <= ?
           ORDER BY ranked.place, c.id",
            [...$params, self::PER_MAP]
        );
        $ids = [];
        $room = self::PER_PAGE_CHARACTERS;
        foreach ($latest as $comment) {
            $room -= min((int) $comment->characters, self::MAX_LENGTH);
            if ($room < 0) {
                break;
            }
            $ids[] = (int) $comment->id;
        }

        foreach ($maps as $map) {
            $map->total = (int) $map->total;
            $map->comments = [];
        }
        [$insql, $params] = $DB->get_in_or_equal($ids, SQL_PARAMS_QM, 'param', true, 0);
        foreach (self::read("id $insql", $params) as $comment) {
            $maps[$comment->itemid]->comments[] = $comment;
        }
        return $maps;
    }

    /**
     * Some of the comments on a map, oldest first.
     *
     * @param int $itemid The map.
     * @param int $page The page, counting from 0.
     * @return \stdClass[] Up to PER_MAP comments, each with authorname.
     */
    public static function get_page(int $itemid, int $page): array {
        return self::read('itemid = ?', [$itemid], $page * self::PER_MAP, self::PER_MAP);
    }

    /**
     * Read comments with their authors, oldest first.
     *
     * @param string $select The condition.
     * @param array $params Its parameters.
     * @param int $from How many to leave out.
     * @param int $limit How many to read at most, or 0 for all.
     * @return \stdClass[] The comments, each with authorname. None is longer than one may be, wherever it is from.
     */
    private static function read(string $select, array $params, int $from = 0, int $limit = 0): array {
        global $DB;

        $comments = array_values($DB->get_records_select(
            'vimigallery_comment',
            $select,
            $params,
            'timecreated ASC, id ASC',
            'id, itemid, userid, timecreated, ' . $DB->sql_substr('content', 1, self::MAX_LENGTH) . ' AS content',
            $from,
            $limit
        ));
        $names = self::author_names(array_column($comments, 'userid'));
        foreach ($comments as $comment) {
            $comment->authorname = $names[(int) $comment->userid] ?? '';
        }
        return $comments;
    }

    /**
     * Display names for a set of user ids, in one query.
     *
     * @param array $userids The user ids (may repeat).
     * @return array Map of userid => full name.
     */
    public static function author_names(array $userids): array {
        global $DB;

        $userids = array_values(array_unique(array_filter(array_map('intval', $userids))));
        if (empty($userids)) {
            return [];
        }
        [$insql, $params] = $DB->get_in_or_equal($userids);
        $users = $DB->get_records_select('user', "id $insql", $params);

        $names = [];
        foreach ($users as $user) {
            $names[(int) $user->id] = fullname($user);
        }
        return $names;
    }

    /**
     * The number of comments a user has posted in a gallery.
     *
     * @param int $galleryid The gallery instance id.
     * @param int $userid The user.
     * @return int The comment count.
     */
    public static function count_for_user(int $galleryid, int $userid): int {
        global $DB;
        return $DB->count_records('vimigallery_comment', ['galleryid' => $galleryid, 'userid' => $userid]);
    }
}
