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
 * Curation of a gallery's materialised items: order and visibility.
 *
 * Operates on the stored vimigallery_item rows (uploads and materialised
 * static/snapshot sources). Live sources have no stored items and are not
 * curated here.
 *
 * @package    mod_vimigallery
 * @copyright  2026 Ralf Erlebach
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class curation {
    /** Move an item towards the start. */
    public const UP = 'up';

    /** Move an item towards the end. */
    public const DOWN = 'down';

    /**
     * Move an item one step up or down within its gallery.
     *
     * @param int $galleryid The gallery instance id.
     * @param int $itemid The item to move.
     * @param string $direction One of self::UP or self::DOWN.
     * @return void
     */
    public static function move(int $galleryid, int $itemid, string $direction): void {
        self::arrange($galleryid, 'order', 0, static function () use ($galleryid, $itemid, $direction): bool {
            global $DB;

            $items = array_values($DB->get_records(
                'vimigallery_item',
                ['galleryid' => $galleryid],
                'sortorder ASC, id ASC',
                'id, sortorder'
            ));

            $index = null;
            foreach ($items as $i => $item) {
                if ((int) $item->id === $itemid) {
                    $index = $i;
                    break;
                }
            }
            if ($index === null) {
                return false;
            }

            $swap = $direction === self::UP ? $index - 1 : $index + 1;
            if ($swap < 0 || $swap >= count($items)) {
                return false;
            }

            $tmp = $items[$index];
            $items[$index] = $items[$swap];
            $items[$swap] = $tmp;

            return self::write_order($items);
        });
    }

    /**
     * Set an item's visibility, guarding that it belongs to the gallery.
     *
     * @param int $galleryid The gallery instance id.
     * @param int $itemid The item to change.
     * @param bool $visible Whether the item is shown to learners.
     * @return void
     */
    public static function set_visible(int $galleryid, int $itemid, bool $visible): void {
        $change = $visible ? 'show' : 'hide';
        self::arrange($galleryid, $change, $itemid, static function () use ($galleryid, $itemid, $visible): bool {
            global $DB;

            // Only a map that is not in this state already: a second click changes nothing.
            $item = ['id' => $itemid, 'galleryid' => $galleryid, 'visible' => $visible ? 0 : 1];
            if (!$DB->record_exists('vimigallery_item', $item)) {
                return false;
            }
            return $DB->set_field('vimigallery_item', 'visible', $visible ? 1 : 0, ['id' => $itemid]);
        });
    }

    /**
     * Renumber a gallery's items to a contiguous 0..n-1 order.
     *
     * @param int $galleryid The gallery instance id.
     * @return void
     */
    public static function normalise(int $galleryid): void {
        self::arrange($galleryid, 'order', 0, static function () use ($galleryid): bool {
            global $DB;

            $items = array_values($DB->get_records(
                'vimigallery_item',
                ['galleryid' => $galleryid],
                'sortorder ASC, id ASC',
                'id, sortorder'
            ));
            return self::write_order($items);
        });
    }

    /**
     * Persist an explicit item order given a list of item ids.
     *
     * Only ids belonging to the gallery are honoured; any of the gallery's items
     * not listed are appended after, keeping their relative order.
     *
     * @param int $galleryid The gallery instance id.
     * @param int[] $itemids The desired item order.
     * @return void
     */
    public static function set_order(int $galleryid, array $itemids): void {
        self::arrange($galleryid, 'order', 0, static function () use ($galleryid, $itemids): bool {
            global $DB;

            $existing = $DB->get_records(
                'vimigallery_item',
                ['galleryid' => $galleryid],
                'sortorder ASC, id ASC',
                'id, sortorder'
            );
            $ordered = [];
            foreach ($itemids as $id) {
                $id = (int) $id;
                if (isset($existing[$id])) {
                    $ordered[$id] = $existing[$id];
                }
            }
            foreach ($existing as $id => $row) {
                if (!isset($ordered[$id])) {
                    $ordered[$id] = $row;
                }
            }
            return self::write_order(array_values($ordered));
        });
    }

    /**
     * Bring the stored maps up to date with their source.
     *
     * @param int $galleryid The gallery instance id.
     * @return int How many maps were kept without being updated.
     */
    public static function refresh(int $galleryid): int {
        global $CFG;

        require_once($CFG->dirroot . '/mod/vimigallery/lib.php');
        $context = self::context($galleryid);
        [$kept, $changed] = vimigallery_exclusively($galleryid, static function () use ($galleryid, $context): array {
            $before = self::fingerprint($galleryid);
            $kept = vimigallery_write_items($galleryid, $context, false);
            return [$kept, self::fingerprint($galleryid) !== $before];
        });
        if ($changed) {
            \mod_vimigallery\event\maps_refreshed::create([
                'context' => $context, 'objectid' => $galleryid, 'other' => ['kept' => $kept],
            ])->trigger();
        }
        return $kept;
    }

    /**
     * What a refresh can change about the stored maps.
     *
     * @param int $galleryid The gallery instance id.
     * @return string
     */
    private static function fingerprint(int $galleryid): string {
        global $DB;

        return json_encode($DB->get_records('vimigallery_item', ['galleryid' => $galleryid], 'id', 'id, sortorder, sourcekey,
            contenthash, profile, authorname, sourceuserid, questionslot, questionversion'));
    }

    /**
     * Change the arrangement while nobody else does, a refresh included, and log it.
     *
     * Logged is what has really happened: nothing if the work fails, and nothing if there
     * was nothing to change.
     *
     * @param int $galleryid The gallery instance id.
     * @param string $change What is changed: order, hide or show.
     * @param int $itemid The map it is about, or 0 for all.
     * @param callable $work What to do. All of it happens or nothing. Returns whether it changed something.
     * @return void
     */
    private static function arrange(int $galleryid, string $change, int $itemid, callable $work): void {
        global $CFG;

        require_once($CFG->dirroot . '/mod/vimigallery/lib.php');
        if (vimigallery_exclusively($galleryid, $work)) {
            \mod_vimigallery\event\maps_arranged::create([
                'context' => self::context($galleryid),
                'objectid' => $galleryid,
                'other' => ['change' => $change, 'itemid' => $itemid],
            ])->trigger();
        }
    }

    /**
     * The context of a gallery.
     *
     * @param int $galleryid The gallery instance id.
     * @return \context_module
     */
    private static function context(int $galleryid): \context_module {
        $cm = get_coursemodule_from_instance('vimigallery', $galleryid, 0, false, MUST_EXIST);
        return \context_module::instance($cm->id);
    }

    /**
     * Persist the given item ordering as contiguous sort orders.
     *
     * @param \stdClass[] $items The items in the desired order.
     * @return bool Whether the order is another one now.
     */
    protected static function write_order(array $items): bool {
        global $DB;
        $changed = false;
        foreach ($items as $order => $item) {
            if ((int) $item->sortorder !== $order) {
                $DB->set_field('vimigallery_item', 'sortorder', $order, ['id' => $item->id]);
                $changed = true;
            }
        }
        return $changed;
    }
}
