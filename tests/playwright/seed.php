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
 * CLI seed for the mod_vimigallery Playwright user stories.
 *
 * Creates a course with a teacher and a student, a gallery with comments and
 * side-by-side comparison enabled, and two materialised upload maps, then prints
 * the environment the Playwright run reads. For a disposable dev/CI site only.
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
require_once($CFG->dirroot . '/group/lib.php');
require_once($CFG->dirroot . '/course/modlib.php');
require_once($CFG->dirroot . '/user/lib.php');
require_once($CFG->libdir . '/enrollib.php');

// Some of what happens below asks who is acting, for example a gallery that takes
// copies of the maps this person may see.
\core\session\manager::set_user(get_admin());

/**
 * Create or fetch a user with a known password, enrolled into a course.
 *
 * @param string $base Username stem.
 * @param string $first First name.
 * @param string $last Last name.
 * @param string $pass Password.
 * @param int $courseid Course to enrol into.
 * @param string $rolename Archetype role shortname.
 * @return stdClass The user record.
 */
function vimigallery_seed_user($base, $first, $last, $pass, $courseid, $rolename) {
    global $DB, $CFG;
    $username = $base . '_' . $courseid;
    $user = $DB->get_record('user', ['username' => $username]);
    if (!$user) {
        $user = (object) [
            'username' => $username,
            'auth' => 'manual',
            'confirmed' => 1,
            'firstname' => $first,
            'lastname' => $last,
            'email' => $username . '@example.invalid',
            'mnethostid' => $CFG->mnet_localhost_id,
        ];
        $user->id = user_create_user($user, false, false);
    }
    update_internal_user_password($DB->get_record('user', ['id' => $user->id]), $pass);
    $role = $DB->get_record('role', ['archetype' => $rolename], '*', MUST_EXIST);
    $manual = enrol_get_plugin('manual');
    $instance = $DB->get_record('enrol', ['courseid' => $courseid, 'enrol' => 'manual'], '*', MUST_EXIST);
    $manual->enrol_user($instance, $user->id, $role->id);
    return $user;
}

$now = time();
$course = create_course((object) [
    'fullname' => 'ViMi Gallery stories ' . $now,
    'shortname' => 'vgstories' . $now,
    'category' => 1,
    'numsections' => 1,
]);

$teacher = vimigallery_seed_user('vgal_t', 'Tay', 'Teacher', 'Vimi!gal_T1', $course->id, 'editingteacher');
$student = vimigallery_seed_user('vgal_s', 'Sam', 'Student', 'Vimi!gal_S1', $course->id, 'student');

$module = $DB->get_record('modules', ['name' => 'vimigallery'], '*', MUST_EXIST);
$created = add_moduleinfo((object) [
    'modulename' => 'vimigallery',
    'module' => $module->id,
    'course' => $course->id,
    'section' => 1,
    'visible' => 1,
    'name' => 'Class album',
    'intro' => '',
    'introformat' => FORMAT_HTML,
    'displaymode' => 'page',
    'showtabs' => 1,
    'showauthors' => 1,
    'sourcetype' => 'upload',
    'freshness' => 'live',
    'sourcemode' => 'reference',
    'allowcomments' => 1,
    'enablecompare' => 1,
    'completioncommentsmin' => 0,
], $course);
$cmid = (int) $created->coursemodule;
$galleryid = (int) $created->instance;

// Two materialised maps so the album, comments and compare have content.
foreach ([['Water cycle', 'a'], ['Food web', 'b']] as $i => $pair) {
    [$title, $key] = $pair;
    $map = json_encode([
        'profile' => 'conceptmap',
        'nodes' => [
            ['stableid' => 'n1', 'label' => $title],
            // Whatever a label contains, it is text.
            ['stableid' => 'n2', 'label' => $title . ' detail <img src="x" onerror="window.vimiattack = 1"> & a<b'],
        ],
        'relations' => [['stableid' => 'r1', 'sourceid' => 'n1', 'targetid' => 'n2', 'label' => 'includes']],
    ]);
    $DB->insert_record('vimigallery_item', (object) [
        'galleryid' => $galleryid,
        'sortorder' => $i,
        'visible' => 1,
        'sourcetype' => 'upload',
        'profile' => 'conceptmap',
        'mapjson' => $map,
        'authorname' => 'Author ' . strtoupper($key),
        'contenthash' => sha1($key),
        'sourceuserid' => null,
        'sourcekey' => 'upload:' . $key,
        'timecreated' => $now,
    ]);
}

// A second gallery holding one map in exactly the shape a submitted snapshot
// has, for the display story: the positions decoded under "layout" in the v1
// layout format, and the relation fields as the database returns them, so the
// direction is the string "1". The three nodes sit on one horizontal line,
// which no fallback layout would produce.
$display = add_moduleinfo((object) [
    'modulename' => 'vimigallery',
    'module' => $module->id,
    'course' => $course->id,
    'section' => 1,
    'visible' => 1,
    'name' => 'Display check',
    'intro' => '',
    'introformat' => FORMAT_HTML,
    'displaymode' => 'page',
    'showtabs' => 1,
    'showauthors' => 1,
    'sourcetype' => 'upload',
    'freshness' => 'live',
    'sourcemode' => 'reference',
    'allowcomments' => 0,
    'enablecompare' => 0,
    'completioncommentsmin' => 0,
], $course);
$ids = ['pump' => 'node_aaaaaaaaaaa1', 'valve' => 'node_aaaaaaaaaaa2', 'tank' => 'node_aaaaaaaaaaa3'];
$snapshotmap = json_encode([
    'profile' => 'conceptmap',
    'revision' => '3',
    'nodes' => [
        ['stableid' => $ids['pump'], 'type' => 'concept', 'label' => 'Pump', 'metadatajson' => '{}'],
        ['stableid' => $ids['valve'], 'type' => 'concept', 'label' => 'Valve', 'metadatajson' => '{}'],
        ['stableid' => $ids['tank'], 'type' => 'concept', 'label' => 'Tank', 'metadatajson' => '{}'],
    ],
    'relations' => [
        ['stableid' => 'rel_aaaaaaaaaaa1', 'sourceid' => $ids['pump'], 'targetid' => $ids['valve'],
            'type' => '', 'label' => 'feeds', 'direction' => '1', 'metadatajson' => '{}'],
        ['stableid' => 'rel_aaaaaaaaaaa2', 'sourceid' => $ids['valve'], 'targetid' => $ids['tank'],
            'type' => '', 'label' => 'fills', 'direction' => '1', 'metadatajson' => '{}'],
    ],
    'containers' => [],
    'layout' => [
        'v' => 1,
        'pos' => [
            $ids['pump'] => ['x' => 700, 'y' => 800],
            $ids['valve'] => ['x' => 1200, 'y' => 800],
            $ids['tank'] => ['x' => 1700, 'y' => 800],
        ],
        'size' => (object) [],
    ],
]);
$DB->insert_record('vimigallery_item', (object) [
    'galleryid' => (int) $display->instance,
    'sortorder' => 0,
    'visible' => 1,
    'sourcetype' => 'upload',
    'profile' => 'conceptmap',
    'mapjson' => $snapshotmap,
    'authorname' => 'Author S',
    'contenthash' => sha1('snapshot-shape'),
    'sourceuserid' => null,
    'sourcekey' => 'upload:snapshot',
    'timecreated' => $now,
]);
$displaypath = '/mod/vimigallery/view.php?id=' . (int) $display->coursemodule;

$path = '/mod/vimigallery/view.php?id=' . $cmid;

// A group activity whose groups are at work but have submitted nothing, and a
// live gallery on it, for the stories about the current working state. The
// student belongs to group A.
$groups = [];
foreach (['A', 'B'] as $name) {
    $groups[$name] = (int) groups_create_group((object) ['courseid' => $course->id, 'name' => 'Group ' . $name]);
}
groups_add_member($groups['A'], $student->id);
$padmodule = $DB->get_record('modules', ['name' => 'vimipad'], '*', MUST_EXIST);
$pad = add_moduleinfo((object) [
    'modulename' => 'vimipad',
    'module' => $padmodule->id,
    'course' => $course->id,
    'section' => 1,
    'visible' => 1,
    'name' => 'Group work',
    'intro' => '',
    'introformat' => FORMAT_HTML,
    'defaultprofile' => 'conceptmap',
    'collaborationmode' => 1,
    'groupmode' => SEPARATEGROUPS,
    'gradingmode' => 0,
    'aienabled' => 0,
], $course);
$workspaces = [];
foreach ($groups as $name => $groupid) {
    $workspaces[$name] = (int) $DB->insert_record('vimipad_workspace', (object) [
        'vimipadid' => (int) $pad->instance, 'userid' => null, 'groupid' => $groupid, 'currentrevision' => 1,
        'locked' => 0, 'timecreated' => $now, 'timemodified' => $now,
    ]);
    $stableid = 'node_' . substr(md5('seed' . $name), 0, 12);
    $DB->insert_record('vimipad_node', (object) [
        'workspaceid' => $workspaces[$name], 'stableid' => $stableid, 'type' => 'concept', 'label' => 'Idea of ' . $name,
        'contentformat' => FORMAT_HTML, 'createdby' => $student->id, 'modifiedby' => $student->id, 'deleted' => 0,
        'timecreated' => $now, 'timemodified' => $now,
    ]);
    $DB->insert_record('vimipad_operation', (object) [
        'workspaceid' => $workspaces[$name], 'revision' => 1, 'operationtype' => 'node_create',
        'payloadjson' => json_encode(['stableid' => $stableid, 'type' => 'concept', 'label' => 'Idea of ' . $name]),
        'userid' => $student->id, 'timecreated' => $now,
    ]);
}
$working = add_moduleinfo((object) [
    'modulename' => 'vimigallery',
    'module' => $module->id,
    'course' => $course->id,
    'section' => 1,
    'visible' => 1,
    'name' => 'Work in progress',
    'intro' => '',
    'introformat' => FORMAT_HTML,
    'displaymode' => 'page',
    'showtabs' => 1,
    'showauthors' => 1,
    'sourcetype' => 'vimipad',
    'vimipadsource' => (int) $pad->coursemodule,
    'freshness' => 'live',
    'sourcemode' => 'working',
    'allowcomments' => 0,
    'enablecompare' => 1,
    'completioncommentsmin' => 0,
], $course);
// The same as copies, taken by somebody who sees every group.
$stored = add_moduleinfo((object) [
    'modulename' => 'vimigallery',
    'module' => $module->id,
    'course' => $course->id,
    'section' => 1,
    'visible' => 1,
    'name' => 'Class at a glance',
    'intro' => '',
    'introformat' => FORMAT_HTML,
    'displaymode' => 'page',
    'showtabs' => 1,
    'showauthors' => 1,
    'sourcetype' => 'vimipad',
    'vimipadsource' => (int) $pad->coursemodule,
    'freshness' => 'snapshot',
    'sourcemode' => 'working',
    'allowcomments' => 0,
    'enablecompare' => 1,
    'completioncommentsmin' => 0,
], $course);

// A gallery that is part of the course page, for group B only. The course page says so to everybody.
$plan = add_moduleinfo((object) [
    'modulename' => 'vimigallery',
    'module' => $module->id,
    'course' => $course->id,
    'section' => 1,
    'visible' => 1,
    'name' => 'For the other group',
    'intro' => '',
    'introformat' => FORMAT_HTML,
    'displaymode' => 'course',
    'showtabs' => 1,
    'showauthors' => 1,
    'sourcetype' => 'upload',
    'freshness' => 'live',
    'sourcemode' => 'reference',
    'allowcomments' => 1,
    'enablecompare' => 0,
    'completioncommentsmin' => 0,
    'availability' => json_encode(\core_availability\tree::get_root_json([
        \availability_group\condition::get_json($groups['B']),
    ])),
], $course);
$planitems = [];
foreach (['First', 'Second', 'Third'] as $i => $word) {
    $planitems[] = $DB->insert_record('vimigallery_item', (object) [
        'galleryid' => (int) $plan->instance,
        'sortorder' => $i,
        'visible' => 1,
        'sourcetype' => 'upload',
        'profile' => 'conceptmap',
        'mapjson' => json_encode([
            'profile' => 'conceptmap', 'nodes' => [['stableid' => 'n1', 'label' => "$word confidential idea"]], 'relations' => [],
        ]),
        'authorname' => 'Confidential author',
        'contenthash' => sha1($word),
        'sourceuserid' => null,
        'sourcekey' => 'upload:' . $word,
        'timecreated' => $now,
    ]);
}

echo "export VIMIGALLERY_BASE_URL='{$CFG->wwwroot}'\n";
echo "export VIMIGALLERY_PATH='{$path}'\n";
echo "export VIMIGALLERY_DISPLAY_PATH='{$displaypath}'\n";
echo "export VIMIGALLERY_WORKING_CMID='{$working->coursemodule}'\n";
echo "export VIMIGALLERY_STORED_CMID='{$stored->coursemodule}'\n";
echo "export VIMIGALLERY_PAD_CMID='{$pad->coursemodule}'\n";
echo "export VIMIGALLERY_WORKSPACE_A='{$workspaces['A']}'\n";
echo "export VIMIGALLERY_WORKSPACE_B='{$workspaces['B']}'\n";
echo "export VIMIGALLERY_COURSE='{$course->id}'\n";
echo "export VIMIGALLERY_GROUP_B='{$groups['B']}'\n";
echo "export VIMIGALLERY_PLAN_CMID='{$plan->coursemodule}'\n";
echo "export VIMIGALLERY_PLAN_ITEMS='" . implode(',', $planitems) . "'\n";
echo "export VIMIGALLERY_CMID='{$cmid}'\n";
echo "export VIMIGALLERY_TEACHER='{$teacher->username}'\n";
echo "export VIMIGALLERY_TEACHER_PASS='Vimi!gal_T1'\n";
echo "export VIMIGALLERY_TEACHER_NAME='Tay Teacher'\n";
echo "export VIMIGALLERY_STUDENT='{$student->username}'\n";
echo "export VIMIGALLERY_STUDENT_PASS='Vimi!gal_S1'\n";
echo "export VIMIGALLERY_STUDENT_NAME='Sam Student'\n";
