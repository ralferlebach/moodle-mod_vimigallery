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

namespace mod_vimigallery\event;

/**
 * Somebody changed the order of the maps in a gallery, or hid or showed one of them.
 *
 * What was changed is in 'change': order, hide or show. For the last two 'itemid' is the map.
 *
 * @package    mod_vimigallery
 * @copyright  2026 Ralf Erlebach
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class maps_arranged extends \core\event\base {
    /**
     * Declare what this event does and which table its objectid points at.
     *
     * @return void
     */
    protected function init() {
        $this->data['crud'] = 'u';
        $this->data['edulevel'] = self::LEVEL_TEACHING;
        $this->data['objecttable'] = 'vimigallery';
    }

    /**
     * The name of the event.
     *
     * @return string
     */
    public static function get_name() {
        return get_string('arrange', 'mod_vimigallery');
    }

    /**
     * What happened, for the logs.
     *
     * @return string
     */
    public function get_description() {
        $what = $this->other['change'] === 'order'
            ? 'changed the order of the maps'
            : "chose '{$this->other['change']}' for the map with id '{$this->other['itemid']}'";
        return "The user with id '{$this->userid}' $what in the gallery with course module id '{$this->contextinstanceid}'.";
    }

    /**
     * Where it happened.
     *
     * @return \moodle_url
     */
    public function get_url() {
        return new \moodle_url('/mod/vimigallery/arrange.php', ['id' => $this->contextinstanceid]);
    }

    /**
     * The table of the object, for restored logs.
     *
     * @return array
     */
    public static function get_objectid_mapping() {
        return ['db' => 'vimigallery', 'restore' => 'vimigallery'];
    }

    /**
     * No other ids need to be mapped in restored logs.
     *
     * @return bool
     */
    public static function get_other_mapping() {
        return false;
    }
}
