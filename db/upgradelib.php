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

/**
 * Helpers for old data, from an upgrade or from an old backup.
 *
 * @package    mod_vimigallery
 * @copyright  2026 Ralf Erlebach
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

/**
 * Whether a stored map from the time before that was recorded is the work of learners.
 *
 * Uploaded maps are the teacher's, and so are model solutions. Everything else that came
 * from an activity counts as made by learners, also if nothing tells any more by whom.
 *
 * @param stdClass $item The map, with sourcetype, sourcekey and sourceuserid.
 * @param string $sourcemode The setting of its gallery.
 * @return bool
 */
function vimigallery_is_learnerwork(stdClass $item, string $sourcemode): bool {
    if (!empty($item->sourceuserid)) {
        return true;
    }
    if (in_array($item->sourcetype, ['vimipad', 'qtype'], true)) {
        // The keys of model solutions: "qe" and once "qt" for questions, "vp0" for an activity.
        // A submission that was restored without its original has "vp0" as well.
        return !preg_match('/^q[et]\d+$/', (string) $item->sourcekey)
            && !($sourcemode === 'reference' && in_array((string) $item->sourcekey, ['', 'vp0'], true));
    }
    return $item->sourcetype !== 'upload';
}

/**
 * Record for all stored maps whose work they are.
 *
 * @return void
 */
function vimigallery_upgrade_learnerwork(): void {
    global $DB;

    $items = $DB->get_recordset_sql(
        'SELECT i.id, i.sourcetype, i.sourcekey, i.sourceuserid, g.sourcemode
           FROM {vimigallery_item} i
           JOIN {vimigallery} g ON g.id = i.galleryid
          WHERE NOT EXISTS (SELECT 1 FROM {vimigallery_item_user} iu WHERE iu.itemid = i.id)'
    );
    foreach ($items as $item) {
        if (!vimigallery_is_learnerwork($item, (string) $item->sourcemode)) {
            $DB->set_field('vimigallery_item', 'learnerwork', 0, ['id' => $item->id]);
        }
    }
    $items->close();
}
