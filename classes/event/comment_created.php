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
 * Somebody commented on a map.
 *
 * The log says who and where, not what. It does not name the author of the map either: whether
 * a gallery shows that name is a setting.
 *
 * @package    mod_vimigallery
 * @copyright  2026 Ralf Erlebach
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class comment_created extends \core\event\base {
    /**
     * Declare what this event does and which table its objectid points at.
     *
     * @return void
     */
    protected function init() {
        $this->data['crud'] = 'c';
        $this->data['edulevel'] = self::LEVEL_PARTICIPATING;
        $this->data['objecttable'] = 'vimigallery_comment';
    }

    /**
     * The name of the event.
     *
     * @return string
     */
    public static function get_name() {
        return get_string('eventcommentcreated', 'moodle');
    }

    /**
     * What happened, for the logs.
     *
     * @return string
     */
    public function get_description() {
        return "The user with id '{$this->userid}' added the comment with id '{$this->objectid}' to the map with id "
            . "'{$this->other['itemid']}' in the gallery with course module id '{$this->contextinstanceid}'.";
    }

    /**
     * Where it happened.
     *
     * @return \moodle_url
     */
    public function get_url() {
        return new \moodle_url('/mod/vimigallery/view.php', ['id' => $this->contextinstanceid]);
    }

    /**
     * The table of the object, for restored logs.
     *
     * @return array
     */
    public static function get_objectid_mapping() {
        return ['db' => 'vimigallery_comment', 'restore' => self::NOT_MAPPED];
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
