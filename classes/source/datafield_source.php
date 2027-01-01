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

namespace mod_vimigallery\source;

/**
 * Maps stored in a ViMi Pad field of a Database (mod_data) activity.
 *
 * The values of a `datafield_vimipad` field across the database's entries become
 * the gallery's maps. Visibility strictly follows the source database: the viewer
 * must be able to view its entries while it is open, unapproved entries are hidden
 * unless the viewer may approve (or owns them), others' entries stay hidden until the
 * viewer has made the required number of their own, and separate groups are honoured.
 *
 * @package    mod_vimigallery
 * @copyright  2026 Ralf Erlebach
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class datafield_source implements single_item_source {
    /** @var string Prefix of the identity of a map, followed by the entry. */
    private const KEY = 'df';

    /** @var int The course module id of the source database. */
    protected int $cmid;

    /** @var int The id of the ViMi Pad data field. */
    protected int $fieldid;

    /**
     * Constructor.
     *
     * @param int $cmid The course module id of the source database.
     * @param int $fieldid The id of the ViMi Pad data field.
     */
    public function __construct(int $cmid, int $fieldid) {
        $this->cmid = $cmid;
        $this->fieldid = $fieldid;
    }

    /**
     * The visible maps of the source field for the viewer.
     *
     * @param int|null $userid The viewer, or null for the current user.
     * @return \stdClass[] The visible maps, in entry order.
     */
    public function get_items(?int $userid = null): array {
        return $this->collect($userid);
    }

    /**
     * The visible maps, only the first of them complete.
     *
     * @param int|null $userid The viewer, or null for the current user.
     * @return \stdClass[] The same items in the same order.
     */
    public function get_outline(?int $userid = null): array {
        return $this->collect($userid, null, true);
    }

    /**
     * One of the visible maps, without reading the others.
     *
     * @param string $itemid The item id.
     * @param int|null $userid The viewer, or null for the current user.
     * @return \stdClass|null The item, or null if the viewer may not see it.
     * @throws \moodle_exception If the map is damaged.
     */
    public function get_item(string $itemid, ?int $userid = null): ?\stdClass {
        return map_reader::whole($this->collect($userid, $itemid)[0] ?? null);
    }

    /**
     * The maps the viewer may see: all, all in outline, or one.
     *
     * @param int|null $userid The viewer, or null for the current user.
     * @param string|null $only Read just the item with this id.
     * @param bool $outline Leave out all maps but the first.
     * @return \stdClass[] The items.
     */
    private function collect(?int $userid, ?string $only = null, bool $outline = false): array {
        global $USER;

        $userid = $userid ?? (int) $USER->id;
        $source = $this->resolve_source($userid);
        if ($source === null) {
            return [];
        }
        // What the list does not show, nobody can ask for either.
        $records = array_filter(
            $this->fetch_records($source, $userid),
            static fn(\stdClass $record): bool => $only === null || self::KEY . $record->id === $only
        );
        // Author names in one query rather than one per record.
        $names = \mod_vimigallery\local\comment_service::author_names(array_column($records, 'userid'));
        return map_table::items('data_content', 'content', array_map(static fn(\stdClass $record): \stdClass => (object) [
            'mapid' => (int) $record->contentid,
            'originkey' => self::KEY . $record->id,
            'authorname' => $names[(int) $record->userid] ?? '',
            'sourceuserid' => (int) $record->userid,
        ], $records), $outline);
    }

    /**
     * Which of these maps the source still has although it did not list them.
     *
     * That is every entry of this database that still has a map in this field.
     *
     * @param string[] $keys Item ids that this person did not get.
     * @param int $userid The person.
     * @return string[] Those of them that the source still has.
     */
    public function withheld(array $keys, int $userid): array {
        global $DB;

        $ids = [];
        foreach ($keys as $key) {
            if (preg_match('/^' . self::KEY . '(\d+)$/', $key, $match)) {
                $ids[$key] = (int) $match[1];
            }
        }
        if (!\core_component::get_plugin_directory('datafield', 'vimipad')) {
            // Without the field type nobody can tell. It may come back.
            return array_keys($ids);
        }
        $cm = get_coursemodule_from_id('data', $this->cmid, 0, false, IGNORE_MISSING);
        if (!$cm || $ids === []) {
            return [];
        }
        [$insql, $params] = $DB->get_in_or_equal(array_values($ids), SQL_PARAMS_NAMED, 'id');
        $there = $DB->get_fieldset_sql(
            "SELECT r.id
               FROM {data_records} r
               JOIN {data_fields} f ON f.dataid = r.dataid AND f.id = :fieldid AND f.type = :type
               JOIN {data_content} c ON c.recordid = r.id AND c.fieldid = f.id
              WHERE r.id $insql AND r.dataid = :dataid AND " . $DB->sql_isnotempty('data_content', 'c.content', true, true),
            $params + ['fieldid' => $this->fieldid, 'type' => 'vimipad', 'dataid' => $cm->instance]
        );
        return array_keys(array_intersect($ids, $there));
    }

    /**
     * Resolve the source database module and field, applying every access check.
     *
     * Returns null whenever the source cannot or must not be read: the peer
     * plugin is absent, the module is gone or invisible, the viewer lacks
     * mod/data:viewentry, the database is not open, or the configured field does
     * not belong to this database or is not a ViMi Pad field.
     *
     * @param int $userid The viewer.
     * @return object|null Object with cm, context, data and ownonly, or null.
     */
    protected function resolve_source(int $userid) {
        global $CFG, $DB;

        // The datafield_vimipad plugin is an optional peer: without it there are
        // no ViMi Pad fields to read, so degrade to empty instead of failing.
        if (!\core_component::get_plugin_directory('datafield', 'vimipad')) {
            return null;
        }

        $cm = get_coursemodule_from_id('data', $this->cmid, 0, false, IGNORE_MISSING);
        if (!$cm) {
            return null;
        }
        $modinfo = get_fast_modinfo($cm->course, $userid);
        if (!isset($modinfo->cms[$cm->id]) || !$modinfo->cms[$cm->id]->uservisible) {
            return null;
        }
        $context = \context_module::instance($cm->id);
        if (!has_capability('mod/data:viewentry', $context, $userid)) {
            return null;
        }
        // The field must belong to this database and be a ViMi Pad field.
        $field = $DB->get_record('data_fields', ['id' => $this->fieldid, 'dataid' => $cm->instance]);
        if (!$field || $field->type !== 'vimipad') {
            return null;
        }

        $data = $DB->get_record('data', ['id' => $cm->instance], '*', MUST_EXIST);

        // Outside its opening times a database shows nothing to those who do not manage it.
        require_once($CFG->dirroot . '/mod/data/lib.php');
        require_once($CFG->dirroot . '/mod/data/locallib.php');
        $manages = has_capability('mod/data:manageentries', $context, $userid);
        if (!data_get_time_availability_status($data, $manages)[0]) {
            return null;
        }

        return (object) [
            'cm' => $cm,
            'context' => $context,
            'data' => $data,
            'ownonly' => data_get_entries_left_to_view($data, data_numentries($data, $userid), $manages) > 0,
        ];
    }

    /**
     * Fetch the visible entries for this viewer, newest first and bounded, then
     * restored to chronological order. The maps in them are not read here.
     *
     * @param object $source The resolved source.
     * @param int $userid The viewer.
     * @return array The entry records.
     */
    protected function fetch_records($source, int $userid): array {
        global $DB;

        $params = ['dataid' => $source->cm->instance, 'fieldid' => $this->fieldid];
        $where = ['r.dataid = :dataid'];

        foreach ($this->visibility_clauses($source, $userid) as $clause) {
            $where[] = $clause->sql;
            $params += $clause->params;
        }

        $sql = "SELECT r.id, r.userid, c.id AS contentid
                  FROM {data_records} r
                  JOIN {data_content} c ON c.recordid = r.id AND c.fieldid = :fieldid
                 WHERE " . implode(' AND ', $where) . "
              ORDER BY r.timecreated DESC, r.id DESC";

        // Bounded: a database with thousands of entries must not become one page.
        return array_reverse($DB->get_records_sql($sql, $params, 0, self::MAX_ITEMS), true);
    }

    /**
     * The restrictions on entries that apply to this viewer.
     *
     * @param object $source The resolved source.
     * @param int $userid The viewer.
     * @return array List of objects with sql and params.
     */
    protected function visibility_clauses($source, int $userid): array {
        global $DB;

        $clauses = [];

        // Whoever still owes the database entries of their own sees no others.
        if ($source->ownonly) {
            $clauses[] = (object) ['sql' => 'r.userid = :contributor', 'params' => ['contributor' => $userid]];
        }

        // Approval: hide unapproved entries unless the viewer may approve them
        // or owns them.
        if (!empty($source->data->approval) && !has_capability('mod/data:approve', $source->context, $userid)) {
            $clauses[] = (object) [
                'sql' => '(r.approved = 1 OR r.userid = :owner)',
                'params' => ['owner' => $userid],
            ];
        }

        // Separate groups: restrict to the viewer's groups in this activity (plus group-0
        // entries) unless the viewer may access all groups.
        $groupmode = groups_get_activity_groupmode($source->cm);
        if ($groupmode != SEPARATEGROUPS || has_capability('moodle/site:accessallgroups', $source->context, $userid)) {
            return $clauses;
        }

        $groupids = array_keys(groups_get_activity_allowed_groups($source->cm, $userid));
        if (empty($groupids)) {
            $clauses[] = (object) ['sql' => 'r.groupid = 0', 'params' => []];
            return $clauses;
        }

        [$ingroup, $groupparams] = $DB->get_in_or_equal($groupids, SQL_PARAMS_NAMED, 'grp');
        $clauses[] = (object) [
            'sql' => "(r.groupid = 0 OR r.groupid $ingroup)",
            'params' => $groupparams,
        ];
        return $clauses;
    }
}
