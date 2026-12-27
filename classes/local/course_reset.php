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
 * Empties the galleries of a course for the next round.
 *
 * What a teacher has put into a gallery stays: its settings and the uploaded maps.
 *
 * @package    mod_vimigallery
 * @copyright  2026 Ralf Erlebach
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class course_reset {
    /**
     * Do what the reset form of a course asks for.
     *
     * @param \stdClass $data The choices, with courseid.
     * @return array[] What was done: component, item and error for each step.
     */
    public static function run(\stdClass $data): array {
        global $DB;

        $done = [];
        $galleryids = $DB->get_fieldset_select('vimigallery', 'id', 'course = ?', [$data->courseid]);
        if (!empty($data->reset_vimigallery_comments)) {
            $DB->delete_records_list('vimigallery_comment', 'galleryid', $galleryids);
            $done[] = 'reset:comments';
        }
        if (!empty($data->reset_vimigallery_copies)) {
            foreach ($galleryids as $galleryid) {
                self::delete_copies((int) $galleryid);
            }
            $done[] = 'reset:copies';
        }
        return array_map(static fn(string $key): array => [
            'component' => get_string('modulenameplural', 'mod_vimigallery'),
            'item' => get_string($key, 'mod_vimigallery'),
            'error' => false,
        ], $done);
    }

    /**
     * Delete the stored copies of maps that learners have made, with the comments on them.
     *
     * A map of one person names its owner, that of a group its contributors. A map with
     * neither is a teacher's. That there is no owner proves nothing by itself.
     *
     * @param int $galleryid The gallery.
     */
    public static function delete_copies(int $galleryid): void {
        global $DB;

        $itemids = $DB->get_fieldset_sql(
            "SELECT DISTINCT i.id
               FROM {vimigallery_item} i
          LEFT JOIN {vimigallery_item_user} iu ON iu.itemid = i.id
              WHERE i.galleryid = :galleryid
                    AND (i.sourceuserid IS NOT NULL OR iu.id IS NOT NULL)",
            ['galleryid' => $galleryid]
        );
        // What refers to an item goes first, so no row is left pointing at a deleted one.
        $DB->delete_records_list('vimigallery_comment', 'itemid', $itemids);
        $DB->delete_records_list('vimigallery_item_user', 'itemid', $itemids);
        $DB->delete_records_list('vimigallery_item', 'id', $itemids);
    }
}
