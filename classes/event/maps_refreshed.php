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
 * The stored maps of a gallery were brought up to date with their source, and something changed.
 *
 * 'kept' is the number of maps that stayed as they were because the source did not deliver them.
 *
 * @package    mod_vimigallery
 * @copyright  2026 Ralf Erlebach
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class maps_refreshed extends \core\event\base {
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
        return get_string('refreshsnapshot', 'mod_vimigallery');
    }

    /**
     * What happened, for the logs.
     *
     * @return string
     */
    public function get_description() {
        return "The user with id '{$this->userid}' refreshed the stored maps of the gallery with course module id "
            . "'{$this->contextinstanceid}'. Maps kept without an update: {$this->other['kept']}.";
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
