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
 * Maps that stand in a field of a table, read without reading more of them than needed.
 *
 * A map can have some megabytes. A page that took all of them would need more memory than there
 * is, and one person could bring that about for everybody.
 *
 * @package    mod_vimigallery
 * @copyright  2026 Ralf Erlebach
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class map_table {
    /**
     * The items for these entries, without those that hold no map.
     *
     * Every way to a map lists the same ones: those that begin and end like a map. Whether one is
     * whole shows only when it is read. A damaged one is not left out, because the overview does
     * not read it. It is marked as damaged, or whoever opens it is told so.
     *
     * @param string $table The table with the maps.
     * @param string $field The field with the map.
     * @param \stdClass[] $entries Objects with mapid (the record in this table), authorname and originkey, for the work
     *     of a learner sourceuserid, and for a map from a quiz questionslot and questionversion.
     * @param bool $outline Read and return only the first map, the others get an empty mapjson.
     * @return \stdClass[] The items in order. The profile of one without its map is a guess.
     */
    public static function items(string $table, string $field, array $entries, bool $outline): array {
        global $DB;

        $glances = self::glances($table, $field, array_values(array_unique(array_column($entries, 'mapid'))));
        $entries = array_values(array_filter($entries, static fn(\stdClass $entry): bool => isset($glances[$entry->mapid])));
        $ids = array_values(array_unique(array_column($outline ? array_slice($entries, 0, 1) : $entries, 'mapid')));
        $maps = $ids === [] ? [] : $DB->get_records_list($table, 'id', $ids, '', "id, $field AS mapjson");

        $items = [];
        foreach ($entries as $entry) {
            $read = isset($maps[$entry->mapid]);
            $mapjson = (string) ($maps[$entry->mapid]->mapjson ?? '');
            $profile = $read ? map_reader::profile($mapjson) : $glances[$entry->mapid];
            $items[] = (object) [
                // A stable id derived from the origin, so a lazy fetch always returns
                // the same map it was rendered from.
                'id' => $entry->originkey,
                'mapjson' => $profile === null ? '' : $mapjson,
                'damaged' => $profile === null,
                'fault' => $profile === null ? map_reader::fault($mapjson) : '',
                'profile' => $profile ?? $glances[$entry->mapid],
                'authorname' => \core_text::substr($entry->authorname, 0, 255),
                'sortorder' => count($items),
                'visible' => 1,
                // Provenance must survive: without it the privacy API
                // cannot find, export or remove the copy of a learner's map.
                'sourceuserid' => $entry->sourceuserid ?? null,
                'questionslot' => $entry->questionslot ?? null,
                'questionversion' => $entry->questionversion ?? null,
            ];
        }
        return $items;
    }

    /**
     * Which of these records look like a map, told from how they begin and end.
     *
     * @param string $table The table with the maps.
     * @param string $field The field with the map.
     * @param int[] $ids The records.
     * @return array<int,string> By record the profile as far as it shows there, see {@see map_reader::glance()}.
     */
    private static function glances(string $table, string $field, array $ids): array {
        global $DB;

        if ($ids === []) {
            return [];
        }
        // The last character is asked for in this way because it takes a fourth of the time of cutting it out.
        [$insql, $params] = $DB->get_in_or_equal($ids);
        $head = $DB->sql_substr($field, 1, map_reader::HEAD_LENGTH);
        $rows = $DB->get_records_sql(
            "SELECT id, $head AS head, CASE
                    WHEN $field LIKE '%}' THEN '}'
                    WHEN $field LIKE ? OR $field LIKE ? OR $field LIKE ? OR $field LIKE ? THEN ' '
                    ELSE '-' END AS tail
               FROM {" . $table . "}
              WHERE id $insql",
            ['% ', "%\n", "%\r", "%\t", ...$params]
        );
        return array_filter(
            array_map(static fn(\stdClass $row): ?string => map_reader::glance((string) $row->head, (string) $row->tail), $rows),
            'is_string'
        );
    }
}
