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
 * List all ViMi Pad galleries in a course.
 *
 * @package    mod_vimigallery
 * @copyright  2026 Ralf Erlebach
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

require_once(__DIR__ . '/../../config.php');

$id = required_param('id', PARAM_INT);
$course = get_course($id);
require_login($course);

$PAGE->set_url('/mod/vimigallery/index.php', ['id' => $id]);
$PAGE->set_title(format_string($course->fullname));
$PAGE->set_heading(format_string($course->fullname));

\mod_vimigallery\event\course_module_instance_list_viewed::create([
    'context' => context_course::instance($course->id),
])->trigger();

echo $OUTPUT->header();
echo $OUTPUT->heading(get_string('modulenameplural', 'mod_vimigallery'));

$instances = get_all_instances_in_course('vimigallery', $course);
if (empty($instances)) {
    $galleries = get_string('modulenameplural', 'mod_vimigallery');
    echo $OUTPUT->notification(get_string('thereareno', 'moodle', $galleries), 'info', false);
    echo $OUTPUT->footer();
    return;
}

$table = new html_table();
$table->head = [get_string('name')];
foreach ($instances as $instance) {
    $link = new moodle_url('/mod/vimigallery/view.php', ['id' => $instance->coursemodule]);
    $table->data[] = [html_writer::link($link, format_string($instance->name))];
}
echo html_writer::table($table);
echo $OUTPUT->footer();
