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
 * All comments on one map of a ViMi Pad gallery, a page at a time.
 *
 * @package    mod_vimigallery
 * @copyright  2026 Ralf Erlebach
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

require_once(__DIR__ . '/../../config.php');

$id = required_param('id', PARAM_INT);
$itemid = required_param('item', PARAM_INT);
$after = optional_param('after', 0, PARAM_INT);
$before = optional_param('before', 0, PARAM_INT);

$cm = get_coursemodule_from_id('vimigallery', $id, 0, false, MUST_EXIST);
$course = get_course($cm->course);
require_login($course, true, $cm);

$context = context_module::instance($cm->id);
require_capability('mod/vimigallery:view', $context);

// The same rules as in the gallery: what it does not show this viewer, nobody gets here either.
$gallery = new \mod_vimigallery\output\gallery(get_fast_modinfo($course)->get_cm($cm->id));
$item = $gallery->allow_comments() ? $gallery->get_stored($itemid) : null;
if ($item === null) {
    throw new moodle_exception('invaliditem', 'mod_vimigallery', new moodle_url('/mod/vimigallery/view.php', ['id' => $id]));
}

$url = new moodle_url('/mod/vimigallery/comments.php', ['id' => $id, 'item' => $itemid]);
$PAGE->set_url($url, array_filter(['after' => $after, 'before' => $before]));
$PAGE->set_context($context);
$PAGE->set_cm($cm, $course);
$PAGE->set_title(get_string('comments', 'mod_vimigallery') . ': ' . format_string($cm->name));
$PAGE->set_heading(format_string($course->fullname));

$output = $PAGE->get_renderer('mod_vimigallery');

echo $output->header();
echo $output->heading(get_string('comments', 'mod_vimigallery'));
echo $output->comment_page($item, $after, $before, $url);
echo html_writer::div(html_writer::link(
    new moodle_url('/mod/vimigallery/view.php', ['id' => $id]),
    get_string('backto', 'moodle', format_string($cm->name)),
    ['class' => 'btn btn-secondary btn-sm']
), 'mt-3');
echo $output->footer();
