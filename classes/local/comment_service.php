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

    /** @var int The most comments that the page of a gallery reads. */
    public const PER_PAGE = 1000;

    /** @var int Stands for the end of the comments on a map. */
    public const END = -1;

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
        // Counted only up to the limit: there can be any number from before it.
        if (self::has_written((int) $cm->instance, $userid, self::MAX_COMMENTS)) {
            return 'error:commentlimit';
        }
        $written = (int) $DB->get_field_sql(
            'SELECT SUM(' . $DB->sql_length('content') . ') FROM {vimigallery_comment} WHERE galleryid = ? AND userid = ?',
            [$cm->instance, $userid]
        );
        if ($written + \core_text::strlen($content) > self::MAX_CHARACTERS) {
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
     * The latest comments on some maps, grouped by map.
     *
     * What is read has a bound, here and in the database, however many there are: the limits for
     * writing came later than the comments, and a backup can bring any number. So nothing counts
     * or sorts all of them. Each map is asked for its latest few, which an index has in order.
     * The latest comment of each map comes first, then the second one of each, until there are
     * enough. The others are on a page of their own, see {@see comment_service::get_page()}.
     * It takes the maps that are shown, so that comments on a hidden one cost nothing.
     *
     * @param int[] $itemids The maps.
     * @return \stdClass[] By map: 'comments', the latest ones, oldest first and each with authorname,
     *     and 'more', whether there are others. A map without any is not in it.
     */
    public static function get_for_items(array $itemids): array {
        global $DB;

        if ($itemids === []) {
            return [];
        }
        // The latest PER_MAP+1 of each map, in one round trip. Each part uses the
        // (itemid, timecreated, id) index and stops at its own small limit, so however
        // many comments there are, only a bounded number of rows is read.
        $length = $DB->sql_length('content');
        $limit = self::PER_MAP + 1;
        $parts = [];
        $params = [];
        foreach (array_values(array_unique(array_map('intval', $itemids))) as $itemid) {
            $parts[] = "(SELECT id, itemid, timecreated, $length AS characters
                           FROM {vimigallery_comment}
                          WHERE itemid = ?
                       ORDER BY timecreated DESC, id DESC
                          LIMIT $limit)";
            $params[] = $itemid;
        }
        $rows = $DB->get_records_sql(implode("\n UNION ALL \n", $parts), $params);

        // Group by map, newest first, and remember how many each has (capped at the limit).
        $groups = [];
        foreach ($rows as $row) {
            $groups[(int) $row->itemid][] = $row;
        }
        foreach ($groups as &$group) {
            usort($group, static fn(\stdClass $a, \stdClass $b): int => [$b->timecreated, $b->id] <=> [$a->timecreated, $a->id]);
        }
        unset($group);

        // Round-robin across the maps, newest of each first, within the page budget.
        $wanted = [];
        for ($place = 0; $place < self::PER_MAP && count($wanted) < self::PER_PAGE; $place++) {
            foreach ($groups as $group) {
                if (isset($group[$place])) {
                    $wanted[] = $group[$place];
                }
            }
        }
        $wanted = array_slice($wanted, 0, self::PER_PAGE);
        $room = self::PER_PAGE_CHARACTERS;
        $chosen = [];
        foreach ($wanted as $row) {
            $room -= min((int) $row->characters, self::MAX_LENGTH);
            if ($room < 0) {
                break;
            }
            $chosen[(int) $row->itemid][] = (int) $row->id;
        }

        $ids = array_merge([], ...array_values($chosen)) ?: [];
        [$insql, $inparams] = $DB->get_in_or_equal($ids, SQL_PARAMS_QM, 'param', true, 0);
        $byitem = [];
        foreach (self::read("id $insql", $inparams) as $comment) {
            $byitem[(int) $comment->itemid][] = $comment;
        }
        $maps = [];
        foreach ($groups as $itemid => $group) {
            $shown = $byitem[$itemid] ?? [];
            $maps[$itemid] = (object) [
                'comments' => $shown,
                // More behind what is shown: the map had more than fit, or the limit itself was reached.
                'more' => count($group) > count($shown) || count($group) > self::PER_MAP,
            ];
        }
        return $maps;
    }

    /**
     * Some of the comments on a map, oldest first.
     *
     * A page is found by the comment next to it, not by its number. To find the last of many
     * pages by number, the database would have to count its way through all the others.
     *
     * @param int $itemid The map.
     * @param int $after Begin after this comment. Otherwise it begins at the first one.
     * @param int $before Or end before this comment, or with {@see comment_service::END} at the last one.
     * @return \stdClass With 'comments', up to PER_MAP of them and each with authorname, and
     *     'older' and 'newer', whether there are others.
     */
    public static function get_page(int $itemid, int $after = 0, int $before = 0): \stdClass {
        global $DB;

        $backwards = $before !== 0;
        $cursor = $before === self::END ? null
            : $DB->get_record('vimigallery_comment', ['id' => $before ?: $after, 'itemid' => $itemid], 'id, timecreated');
        if ($cursor === false) {
            // Comments may have gone since somebody took the address.
            [$backwards, $cursor] = [false, null];
        }
        $ids = self::next_to($itemid, $cursor, $backwards, self::PER_MAP + 1);
        $ahead = count($ids) > self::PER_MAP;
        $ids = array_slice($ids, 0, self::PER_MAP);
        // On the side where it began there is at least the comment that it was found by.
        $behind = $cursor !== null;
        [$insql, $params] = $DB->get_in_or_equal($ids, SQL_PARAMS_QM, 'param', true, 0);
        return (object) [
            'comments' => self::read("id $insql", $params),
            'older' => $backwards ? $ahead : $behind,
            'newer' => $backwards ? $behind : $ahead,
        ];
    }

    /**
     * The comments on a map that follow one of them.
     *
     * The order by time is what the index of this table has. An order by number alone would be the same,
     * but PostgreSQL then may read the comments on all other maps to find it.
     *
     * @param int $itemid The map.
     * @param \stdClass|null $cursor The comment, or null to begin at the end.
     * @param bool $backwards Whether the latest come first.
     * @param int $limit How many at most.
     * @return int[] Their numbers.
     */
    private static function next_to(int $itemid, ?\stdClass $cursor, bool $backwards, int $limit): array {
        global $DB;

        [$than, $order] = $backwards ? ['<', 'DESC'] : ['>', 'ASC'];
        $select = 'itemid = ?';
        $params = [$itemid];
        if ($cursor !== null) {
            $select .= " AND timecreated $than= ? AND (timecreated $than ? OR id $than ?)";
            array_push($params, $cursor->timecreated, $cursor->timecreated, $cursor->id);
        }
        return array_map('intval', array_keys(
            $DB->get_records_select('vimigallery_comment', $select, $params, "timecreated $order, id $order", 'id', 0, $limit)
        ));
    }

    /**
     * Read comments with their authors, oldest first.
     *
     * @param string $select The condition.
     * @param array $params Its parameters.
     * @return \stdClass[] The comments, each with authorname. None is longer than one may be, wherever it is from.
     */
    private static function read(string $select, array $params): array {
        global $DB;

        $comments = array_values($DB->get_records_select(
            'vimigallery_comment',
            $select,
            $params,
            'timecreated ASC, id ASC',
            'id, itemid, userid, timecreated, ' . $DB->sql_substr('content', 1, self::MAX_LENGTH) . ' AS content'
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
     * Whether somebody has written at least so many comments in a gallery.
     *
     * It looks at no more than that, however many there are.
     *
     * @param int $galleryid The gallery instance id.
     * @param int $userid The person.
     * @param int $number How many, at least 1.
     * @return bool
     */
    public static function has_written(int $galleryid, int $userid, int $number): bool {
        global $DB;
        return $DB->get_records(
            'vimigallery_comment',
            ['galleryid' => $galleryid, 'userid' => $userid],
            'timecreated ASC',
            'id',
            $number - 1,
            1
        ) !== [];
    }
}
