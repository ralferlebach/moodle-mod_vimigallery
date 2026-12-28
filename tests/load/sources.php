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
 * Prepares galleries on several sources for vimigallery-sources.k6.js: the current maps of
 * many groups, live and as stored copies, and a database, all in one course.
 *
 *     php mod/vimigallery/tests/load/sources.php [groups] [concepts] > fixture.json
 *
 * Intended for a disposable site. Never point it at production.
 *
 * @package    mod_vimigallery
 * @copyright  2026 Ralf Erlebach
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

// phpcs:disable moodle.Files.MoodleInternal.MoodleInternalGlobalState

// A tool for the command line only. This stands before everything else, so a copy
// in a site installed from a Git checkout neither runs nor says anything on the web.
if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit(1);
}

define('CLI_SCRIPT', true);

require(__DIR__ . '/../../../../config.php');
require_once($CFG->dirroot . '/course/lib.php');
require_once($CFG->dirroot . '/course/modlib.php');
require_once($CFG->dirroot . '/group/lib.php');
require_once($CFG->dirroot . '/user/lib.php');
require_once($CFG->libdir . '/enrollib.php');

$groupcount = max(2, (int) ($argv[1] ?? 20));
$concepts = max(2, (int) ($argv[2] ?? 100));

$now = time();
$password = 'Vimi!load_1';
\core\session\manager::set_user(get_admin());
$course = create_course((object) ['fullname' => 'Load ' . $now, 'shortname' => 'vgsources' . $now, 'category' => 1]);
$manual = enrol_get_plugin('manual');
$enrol = $DB->get_record('enrol', ['courseid' => $course->id, 'enrol' => 'manual'], '*', MUST_EXIST);
$person = function (string $role) use ($DB, $CFG, $manual, $enrol, $password, $now): stdClass {
    static $count = 0;
    $name = 'vgal_' . $now . '_' . $count++;
    $user = (object) [
        'username' => $name, 'firstname' => 'Load', 'lastname' => 'Tester ' . $count, 'email' => $name . '@example.invalid',
        'confirmed' => 1, 'mnethostid' => $CFG->mnet_localhost_id, 'auth' => 'manual', 'password' => $password,
    ];
    $user->id = user_create_user($user, true, false);
    $manual->enrol_user($enrol, $user->id, $DB->get_field('role', 'id', ['shortname' => $role], MUST_EXIST));
    return $user;
};
$activity = function (string $name, array $settings) use ($DB, $course): stdClass {
    return add_moduleinfo((object) ($settings + [
        'modulename' => $name, 'module' => $DB->get_field('modules', 'id', ['name' => $name], MUST_EXIST),
        'course' => $course->id, 'section' => 1, 'visible' => 1, 'name' => 'Load ' . $name, 'intro' => '',
        'introformat' => FORMAT_HTML, 'cmidnumber' => '', 'groupmode' => NOGROUPS, 'groupingid' => 0,
    ]), $course);
};
$map = function (int $concepts, string $label): string {
    $nodes = [];
    $relations = [];
    for ($i = 0; $i < $concepts; $i++) {
        $nodes[] = ['stableid' => 'n' . $i, 'label' => $label . ' ' . $i];
        if ($i > 0) {
            $relations[] = ['stableid' => 'r' . $i, 'sourceid' => 'n' . ($i - 1), 'targetid' => 'n' . $i, 'label' => 'leads to'];
        }
    }
    return json_encode(['profile' => 'conceptmap', 'nodes' => $nodes, 'relations' => $relations]);
};

// One group, one map and one student each, and two teachers.
$pad = $activity('vimipad', [
    'defaultprofile' => 'conceptmap', 'collaborationmode' => 1, 'groupmode' => SEPARATEGROUPS, 'gradingmode' => 0, 'aienabled' => 0,
]);
$instance = $DB->get_record('vimipad', ['id' => $pad->instance], '*', MUST_EXIST);
$people = [];
$live = [];
for ($i = 0; $i < $groupcount; $i++) {
    $groupid = groups_create_group((object) ['courseid' => $course->id, 'name' => 'Group ' . $i]);
    $student = $person('student');
    groups_add_member($groupid, $student->id);
    $people[] = ['username' => $student->username, 'group' => $i, 'teacher' => false];
    $workspace = (new \mod_vimipad\local\service\workspace_service())->get_or_create_for_group($instance, $groupid);
    (new \mod_vimipad\local\service\import_service())->import_json(
        json_encode(['generator' => 'mod_vimipad', 'formatversion' => 1, 'data' => json_decode($map($concepts, 'Group ' . $i))]),
        $workspace,
        (int) $student->id
    );
    $live[] = 'vpw' . $workspace->id;
}
for ($i = 0; $i < 2; $i++) {
    array_splice($people, $i * 5, 0, [['username' => $person('editingteacher')->username, 'group' => -1, 'teacher' => true]]);
}

$data = $activity('data', []);
$fieldid = $DB->insert_record('data_fields', (object) [
    'dataid' => $data->instance, 'type' => 'vimipad', 'name' => 'Map', 'description' => '', 'param1' => 'conceptmap',
]);
for ($i = 0; $i < $groupcount; $i++) {
    $recordid = $DB->insert_record('data_records', (object) [
        'dataid' => $data->instance, 'userid' => 2, 'groupid' => 0, 'timecreated' => $now, 'timemodified' => $now, 'approved' => 1,
    ]);
    $DB->insert_record('data_content', (object) [
        'fieldid' => $fieldid, 'recordid' => $recordid, 'content' => $map($concepts, 'Entry ' . $i),
    ]);
}

$gallery = function (array $settings) use ($activity): stdClass {
    return $activity('vimigallery', $settings + [
        'displaymode' => 'page', 'showtabs' => 1, 'showauthors' => 1, 'freshness' => 'live', 'sourcemode' => 'reference',
        'allowcomments' => 1, 'enablecompare' => 1, 'completioncommentsmin' => 0,
    ]);
};
$onpad = ['sourcetype' => 'vimipad', 'vimipadsource' => $pad->coursemodule, 'sourcemode' => 'working'];
$stored = $gallery($onpad + ['freshness' => 'static']);
echo json_encode([
    'baseurl' => $CFG->wwwroot, 'password' => $password, 'people' => $people, 'groups' => $groupcount,
    'galleries' => [
        'live' => ['cmid' => (int) $gallery($onpad)->coursemodule, 'items' => $groupcount, 'ids' => $live],
        'stored' => ['cmid' => (int) $stored->coursemodule, 'items' => $groupcount, 'ids' => array_map(
            'strval',
            $DB->get_fieldset_select('vimigallery_item', 'id', 'galleryid = ? ORDER BY sortorder', [$stored->instance])
        )],
        'datafield' => ['cmid' => (int) $gallery([
            'sourcetype' => 'datafield', 'datafieldsource' => $data->coursemodule . ':' . $fieldid,
        ])->coursemodule, 'items' => $groupcount, 'ids' => []],
    ],
]) . "\n";
