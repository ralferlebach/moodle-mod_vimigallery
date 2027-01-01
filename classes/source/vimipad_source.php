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
 * Maps from a ViMi Pad (mod_vimipad) activity.
 *
 * In reference mode the gallery shows the activity's model solution; because that
 * reveals the answer, it is shown live only to graders (a teacher may publish it
 * to everyone with a static or snapshot freshness). In submissions mode it shows
 * the submitted maps: a learner sees only their own (and their groups'), while a
 * grader sees all, subject to separate-group restrictions. In working mode it
 * shows the maps as they are right now, submitted or not; who may see which one is
 * the activity's own decision, asked through its public API.
 *
 * @package    mod_vimigallery
 * @copyright  2026 Ralf Erlebach
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class vimipad_source implements single_item_source {
    /** Reference (model solution) mode. */
    public const MODE_REFERENCE = 'reference';

    /** Learner submissions mode. */
    public const MODE_SUBMISSIONS = 'submissions';

    /** Current working state, whether submitted or not. */
    public const MODE_WORKING = 'working';

    /** @var string Prefix of the identity of a working map, followed by the workspace id. */
    private const WORKING_KEY = 'vpw';

    /** @var int The course module id of the source ViMi Pad activity. */
    protected int $cmid;

    /** @var string The source mode. */
    protected string $mode;

    /**
     * Constructor.
     *
     * @param int $cmid The course module id of the source ViMi Pad activity.
     * @param string $mode One of the MODE_* constants.
     */
    public function __construct(int $cmid, string $mode = self::MODE_SUBMISSIONS) {
        $this->cmid = $cmid;
        $this->mode = $mode;
    }

    /**
     * The visible maps of the source activity for the viewer.
     *
     * @param int|null $userid The viewer, or null for the current user.
     * @return \stdClass[] The visible maps.
     */
    public function get_items(?int $userid = null): array {
        global $USER;

        return $this->collect($userid ?? (int) $USER->id, false);
    }

    /**
     * What an album page needs: the same items, but of the current maps only the first
     * one complete. The others are put together when somebody turns to them, so a page
     * costs the same for three groups and for three hundred.
     *
     * Contributors are left out too. They matter only for copies that are kept.
     *
     * @param int|null $userid The viewer, or null for the current user.
     * @return \stdClass[] The items; an empty mapjson means "not fetched".
     */
    public function get_outline(?int $userid = null): array {
        global $USER;

        return $this->collect($userid ?? (int) $USER->id, true);
    }

    /**
     * The maps the viewer may see, complete or in outline.
     *
     * @param int $userid The viewer.
     * @param bool $outline Whether the outline is enough.
     * @return \stdClass[] The items.
     */
    private function collect(int $userid, bool $outline): array {
        $cm = $this->visible_cm($userid);
        if ($cm === null) {
            return [];
        }
        if ($this->mode === self::MODE_WORKING) {
            return $this->working_items($userid, null, $outline);
        }
        if ($this->mode === self::MODE_REFERENCE) {
            // The model solution gives the answer away: ViMi Pad hands it to graders only.
            $reference = \mod_vimipad\api\submissions::reference($this->cmid, $userid);
            return $this->as_items([
                (object) ['mapjson' => (string) $reference, 'authorname' => ''],
            ]);
        }

        return $this->submission_items($userid, $outline);
    }

    /**
     * One of the visible maps, without building the others.
     *
     * Working maps gain most from this: their value is put together on request. Of the
     * others nothing is looked up that a single map does not need.
     *
     * @param string $itemid The item id.
     * @param int|null $userid The viewer, or null for the current user.
     * @return \stdClass|null The item, or null if the viewer may not see it.
     * @throws \moodle_exception If the map is damaged.
     */
    public function get_item(string $itemid, ?int $userid = null): ?\stdClass {
        global $USER;

        $userid = $userid ?? (int) $USER->id;
        if ($this->mode === self::MODE_WORKING && $this->visible_cm($userid) !== null) {
            return $this->working_items($userid, $itemid, true)[0] ?? null;
        }
        if ($this->mode === self::MODE_REFERENCE) {
            return array_column($this->get_items($userid), null, 'id')[$itemid] ?? null;
        }
        if (!preg_match('/^vp(\d+)$/D', $itemid, $match) || $this->visible_cm($userid) === null) {
            return null;
        }
        // The same list as for everybody's overview, with this one map.
        $rows = array_filter(
            \mod_vimipad\api\submissions::visible($this->cmid, $userid, self::MAX_ITEMS, [(int) $match[1]]),
            static fn(\stdClass $row): bool => $row->mapjson !== null
        );
        return map_reader::whole($this->as_items($this->as_entries($rows, true))[0] ?? null);
    }

    /**
     * The identities of the working maps a viewer may see right now.
     *
     * For stored copies: a copy keeps the content of the day it was taken, but
     * who may look at it is decided by the activity today.
     *
     * @param int|null $userid The viewer, or null for the current user.
     * @return string[] The origin keys, none if the activity is out of reach.
     */
    public function viewable_working_keys(?int $userid = null): array {
        global $USER;

        $userid = $userid ?? (int) $USER->id;
        if ($this->visible_cm($userid) === null) {
            return [];
        }
        return array_map(
            static fn(\stdClass $workspace): string => self::WORKING_KEY . $workspace->id,
            \mod_vimipad\api\workspaces::viewable($this->cmid, $userid)
        );
    }

    /**
     * Which of these maps the source still has although it did not list them.
     *
     * A submission that a newer one has replaced is gone only for those who may see
     * the newer one. For everybody else it stays until such a person refreshes.
     *
     * @param string[] $keys Item ids that this person did not get.
     * @param int $userid The person.
     * @return string[] Those of them that the source still has.
     */
    public function withheld(array $keys, int $userid): array {
        $cm = get_coursemodule_from_id('vimipad', $this->cmid, 0, false, IGNORE_MISSING);
        $working = $this->mode === self::MODE_WORKING;
        $prefix = $working ? self::WORKING_KEY : 'vp';
        $ids = [];
        foreach ($keys as $key) {
            if (preg_match('/^' . $prefix . '(\d+)$/', $key, $match)) {
                $ids[$key] = (int) $match[1];
            }
        }
        if (!$cm || $ids === []) {
            return [];
        }

        $mayenter = $this->visible_cm($userid) !== null;
        if ($this->mode === self::MODE_REFERENCE) {
            $open = $mayenter && \mod_vimipad\api\submissions::reference($this->cmid, $userid) !== null;
            return !$open && \mod_vimipad\api\submissions::has_reference($this->cmid) ? array_keys($ids) : [];
        }
        $there = $working
            ? \mod_vimipad\api\workspaces::existing($this->cmid, array_values($ids))
            : \mod_vimipad\api\submissions::existing($this->cmid, array_values($ids), $mayenter ? $userid : null);
        return array_keys(array_intersect($ids, $there));
    }

    /**
     * Whether a stored origin key belongs to a working map.
     *
     * @param string|null $key The origin key.
     * @return bool
     */
    public static function is_working_key(?string $key): bool {
        return preg_match('/^' . self::WORKING_KEY . '\d+$/', (string) $key) === 1;
    }

    /**
     * The source course module, if the viewer may enter it.
     *
     * @param int $userid The viewer.
     * @return \stdClass|null The course module, or null.
     */
    protected function visible_cm(int $userid): ?\stdClass {
        $cm = get_coursemodule_from_id('vimipad', $this->cmid, 0, false, IGNORE_MISSING);
        if (!$cm) {
            return null;
        }
        $modinfo = get_fast_modinfo($cm->course, $userid);
        if (!isset($modinfo->cms[$cm->id]) || !$modinfo->cms[$cm->id]->uservisible) {
            return null;
        }
        return $cm;
    }

    /**
     * The maps as they are now, one per existing workspace the viewer may see.
     *
     * A group or person that has not started contributes nothing, and looking
     * creates nothing. The identity is the workspace, not its revision, so a map
     * stays the same item, and keeps its comments, while it changes.
     *
     * @param int $userid The viewer.
     * @param string|null $only Build just the item with this id.
     * @param bool $outline Leave out all maps but the first, and the contributors.
     * @return \stdClass[] The gallery items.
     */
    protected function working_items(int $userid, ?string $only = null, bool $outline = false): array {
        $workspaces = \mod_vimipad\api\workspaces::viewable($this->cmid, $userid);

        // Beyond the bound, keep the maps worked on last, then restore the order
        // so an edit does not make the maps change places.
        if (count($workspaces) > self::MAX_ITEMS) {
            usort($workspaces, static fn($a, $b): int => [$b->timemodified, $b->id] <=> [$a->timemodified, $a->id]);
            $workspaces = array_slice($workspaces, 0, self::MAX_ITEMS);
            usort($workspaces, static fn($a, $b): int => $a->id <=> $b->id);
        }
        if ($only !== null) {
            $workspaces = array_filter($workspaces, static fn($ws): bool => self::WORKING_KEY . $ws->id === $only);
        }

        $names = \mod_vimigallery\local\comment_service::author_names(array_column($workspaces, 'userid'));
        $groupnames = $this->group_names(array_column($workspaces, 'groupid'));
        $entries = [];
        foreach ($workspaces as $workspace) {
            $mapjson = '';
            if (!$outline || $entries === []) {
                $value = \mod_vimipad\api\map::current_value($workspace->id, $workspace->profile);
                // The time of reading is not part of the map. Leaving it out keeps an
                // unchanged map byte-identical from one refresh to the next.
                unset($value['metadata']);
                $mapjson = json_encode($value);
            }
            $entries[] = (object) [
                'mapjson' => $mapjson,
                'profile' => $workspace->profile,
                'authorname' => $workspace->groupid > 0
                    ? ($groupnames[$workspace->groupid] ?? get_string('groupdeleted', 'mod_vimipad'))
                    : ($names[$workspace->userid] ?? ''),
                'sourceuserid' => $workspace->userid > 0 ? $workspace->userid : null,
                // A map without a single owner is joint work, so everyone who
                // contributed is recorded for the privacy API.
                'contributors' => $workspace->userid > 0 || $outline
                    ? []
                    : \mod_vimipad\api\submissions::workspace_contributors($workspace->id),
                'originkey' => self::WORKING_KEY . $workspace->id,
            ];
        }
        return $this->as_items($entries);
    }

    /**
     * The submissions this viewer may see, the latest ones if there are too many.
     *
     * Which ones that are is for ViMi Pad to say. A rule of our own would sooner or
     * later show what is hidden there.
     *
     * @param int $userid The viewer.
     * @param bool $outline Leave out the contributors and all maps but the first.
     * @return array The gallery items.
     */
    protected function submission_items(int $userid, bool $outline = false): array {
        $rows = \mod_vimipad\api\submissions::visible($this->cmid, $userid, self::MAX_ITEMS, $outline ? [] : null);
        if ($outline && $rows !== []) {
            $first = \mod_vimipad\api\submissions::visible($this->cmid, $userid, self::MAX_ITEMS, [$rows[0]->id]);
            $rows[0]->mapjson = array_column($first, 'mapjson', 'id')[$rows[0]->id] ?? null;
        }
        return $this->as_items($this->as_entries($rows, $outline));
    }

    /**
     * Label each submitted snapshot with its owner, batching the name lookups.
     *
     * @param array $rows The snapshot rows.
     * @param bool $outline Leave out the contributors.
     * @return array The entries ready for as_items().
     */
    protected function as_entries(array $rows, bool $outline = false): array {
        // One query for the users and one for the groups.
        $names = \mod_vimigallery\local\comment_service::author_names(
            array_map(fn($r) => (int) $r->userid, $rows)
        );
        $groupnames = $this->group_names(array_map(fn($r) => (int) $r->groupid, $rows));

        $entries = [];
        foreach ($rows as $row) {
            $groupid = (int) $row->groupid;
            $entries[] = (object) [
                'mapjson' => (string) $row->mapjson,
                // Without the map, its form is a guess until somebody turns to it.
                'profile' => $row->mapjson === null ? $row->profile : null,
                'authorname' => $groupid > 0
                    ? ($groupnames[$groupid] ?? get_string('groupdeleted', 'mod_vimipad'))
                    : ($names[(int) $row->userid] ?? ''),
                'sourceuserid' => $groupid > 0 ? null : (int) $row->userid,
                // The map of a group, or the one that a whole course shares, is joint work:
                // one owner id cannot describe it, so the contributors travel alongside and
                // the gallery records them.
                'contributors' => (int) $row->userid === 0 && !$outline
                    ? \mod_vimipad\api\submissions::contributors((int) $row->id)
                    : [],
                // Identify the submission by its snapshot, not by its position.
                'originkey' => 'vp' . (int) $row->id,
            ];
        }
        return $entries;
    }

    /**
     * The names of groups in one query.
     *
     * @param int[] $groupids The groups; 0 stands for none.
     * @return string[] Group id => name.
     */
    protected function group_names(array $groupids): array {
        global $DB;

        $groupids = array_values(array_unique(array_filter($groupids)));
        if ($groupids === []) {
            return [];
        }
        [$insql, $params] = $DB->get_in_or_equal($groupids);
        return array_map('strval', $DB->get_records_select_menu('groups', "id $insql", $params, '', 'id, name'));
    }

    /**
     * Turn raw {mapjson, authorname} rows into normalised, validated items.
     *
     * @param \stdClass[] $entries The raw entries.
     * @return \stdClass[] The valid gallery items in order.
     */
    protected function as_items(array $entries): array {
        $items = [];
        $sortorder = 0;
        foreach ($entries as $entry) {
            if (isset($entry->profile)) {
                // A current map, which its activity put together a moment ago, or one that
                // is read when it is asked for.
                $profile = $entry->profile;
            } else {
                $profile = map_reader::profile($entry->mapjson);
                if ($profile === null && !isset($entry->originkey)) {
                    // There is no model solution.
                    continue;
                }
            }

            $item = new \stdClass();
            $item->id = $entry->originkey ?? ('vp' . $sortorder);
            // A damaged submission is listed as such, because the overview cannot know it.
            $item->damaged = $profile === null;
            $item->fault = $item->damaged ? map_reader::fault($entry->mapjson) : '';
            $item->mapjson = $item->damaged ? '' : $entry->mapjson;
            $item->profile = $profile ?? map_reader::DEFAULT_PROFILE;
            $item->authorname = \core_text::substr($entry->authorname, 0, 255);
            $item->sortorder = $sortorder++;
            $item->visible = 1;
            $item->sourceuserid = empty($entry->sourceuserid) ? null : (int) $entry->sourceuserid;
            $item->contributors = $entry->contributors ?? [];
            $items[] = $item;
        }
        return $items;
    }
}
