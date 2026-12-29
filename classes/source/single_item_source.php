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
 * A source that can deliver one map without putting all of them together.
 *
 * The album fetches every map but the first when it is about to be shown, so a
 * source whose maps cost work to build should not build the whole album each time.
 *
 * @package    mod_vimigallery
 * @copyright  2026 Ralf Erlebach
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
interface single_item_source extends source_interface {
    /**
     * The maps {@see source_interface::get_items()} would return, as far as an overview needs them.
     *
     * The first item is complete. The others can have an empty `mapjson`, and `contributors`
     * can be missing.
     *
     * @param int|null $userid The viewer, or null for the current user.
     * @return \stdClass[] The items in the same order.
     */
    public function get_outline(?int $userid = null): array;

    /**
     * One of the maps {@see source_interface::get_items()} would return.
     *
     * The same access rules apply: a map the viewer may not see does not exist.
     *
     * @param string $itemid The item id.
     * @param int|null $userid The viewer, or null for the current user.
     * @return \stdClass|null The item, or null if there is none for this viewer.
     * @throws \moodle_exception If there is such a map but it cannot be read.
     */
    public function get_item(string $itemid, ?int $userid = null): ?\stdClass;
}
