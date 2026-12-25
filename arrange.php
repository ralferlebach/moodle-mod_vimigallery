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
 * Arrange (curate) the maps of a ViMi Pad gallery.
 *
 * @package    mod_vimigallery
 * @copyright  2026 Ralf Erlebach
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

require_once(__DIR__ . '/../../config.php');

$id = required_param('id', PARAM_INT);
// Mutations are accepted from POST only: a state-changing action must not be
// reachable by a plain link, prefetch or embedded image URL. The sesskey check
// below still guards against forged posts.
$action = (isset($_SERVER['REQUEST_METHOD']) && $_SERVER['REQUEST_METHOD'] === 'POST')
    ? optional_param('action', '', PARAM_ALPHA)
    : '';
$itemid = optional_param('item', 0, PARAM_INT);

[$course, $cm] = get_course_and_cm_from_cmid($id, 'vimigallery');
$gallery = $DB->get_record('vimigallery', ['id' => $cm->instance], '*', MUST_EXIST);

require_login($course, false, $cm);
$context = context_module::instance($cm->id);
require_capability('mod/vimigallery:manageitems', $context);

$PAGE->set_url('/mod/vimigallery/arrange.php', ['id' => $cm->id]);
$PAGE->set_title(format_string($gallery->name));
$PAGE->set_heading(format_string($course->fullname));
$PAGE->set_context($context);

$page = new \mod_vimigallery\output\arrange_page($cm, $gallery);
if ($action !== '') {
    $page->handle_request($action, $itemid);
}
$page->render();
