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
    $talkitem = $DB->insert_record('vimigallery_item', (object) [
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

// The second map has been talked about for long: more than a page shows at once.
$DB->insert_records('vimigallery_comment', array_map(static fn(int $number): stdClass => (object) [
    'galleryid' => $galleryid, 'itemid' => $talkitem, 'userid' => $teacher->id, 'content' => "Old comment no. $number <b>",
    'format' => FORMAT_PLAIN, 'timecreated' => $now - DAYSECS + $number, 'timemodified' => $now - DAYSECS + $number,
], range(1, 120)));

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

// A quiz with separate groups, and a live gallery of its answers, for the story of somebody whose access to
// the quiz ends while the gallery is open. The third answer is damaged, the second one is written as older
// data can be. Without the question type there is no such story.
$tutor = vimigallery_seed_user('vgal_u', 'Uma', 'Tutor', 'Vimi!gal_U1', $course->id, 'teacher');
groups_add_member($groups['A'], $tutor->id);
$answerscmid = '';
$answerids = [];
if (core_component::get_plugin_directory('qtype', 'vimipad')) {
    require_once($CFG->dirroot . '/question/editlib.php');
    require_once($CFG->dirroot . '/mod/quiz/locallib.php');
    if (class_exists(\core_question\local\bank\question_bank_helper::class)) {
        // Since Moodle 5.0 questions belong to an activity, not to the course.
        $bank = \core_question\local\bank\question_bank_helper::create_default_open_instance($course, 'Questions');
        $category = question_get_default_category(context_module::instance($bank->id)->id, true);
    } else {
        $contexts = new core_question\local\bank\question_edit_contexts(context_course::instance($course->id));
        $category = question_make_default_categories($contexts->all());
    }
    $entryid = $DB->insert_record('question_bank_entries', (object) [
        'questioncategoryid' => $category->id, 'idnumber' => null, 'ownerid' => $teacher->id,
    ]);
    $questionid = $DB->insert_record('question', (object) [
        'parent' => 0, 'name' => 'Draw a map', 'questiontext' => 'Draw a map.', 'questiontextformat' => FORMAT_HTML,
        'generalfeedback' => '', 'generalfeedbackformat' => FORMAT_HTML, 'defaultmark' => 1, 'penalty' => 0,
        'qtype' => 'vimipad', 'length' => 1, 'stamp' => make_unique_id_code(), 'timecreated' => $now, 'timemodified' => $now,
        'createdby' => $teacher->id, 'modifiedby' => $teacher->id,
    ]);
    $DB->insert_record('question_versions', (object) [
        'questionbankentryid' => $entryid, 'version' => 1, 'questionid' => $questionid, 'status' => 'ready',
    ]);
    $DB->insert_record('qtype_vimipad_options', (object) [
        'questionid' => $questionid, 'profile' => 'conceptmap', 'allowedshapes' => '', 'referencemap' => null,
        'minnodes' => 0, 'minrelations' => 0,
    ]);
    $quizinfo = add_moduleinfo((object) [
        'modulename' => 'quiz', 'module' => $DB->get_field('modules', 'id', ['name' => 'quiz'], MUST_EXIST),
        'course' => $course->id, 'section' => 1, 'visible' => 1, 'name' => 'Map quiz', 'intro' => '',
        'introformat' => FORMAT_HTML, 'groupmode' => SEPARATEGROUPS, 'preferredbehaviour' => 'deferredfeedback',
        'attempts' => 0, 'grade' => 100, 'timeopen' => 0, 'timeclose' => 0, 'timelimit' => 0,
        'overduehandling' => 'autosubmit', 'graceperiod' => 0, 'grademethod' => 1, 'decimalpoints' => 2,
        'questiondecimalpoints' => -1, 'questionsperpage' => 1, 'navmethod' => 'free', 'shuffleanswers' => 1,
        'sumgrades' => 0, 'quizpassword' => '', 'password' => '', 'subnet' => '', 'browsersecurity' => '-',
        'delay1' => 0, 'delay2' => 0, 'showuserpicture' => 0, 'showblocks' => 0, 'completionattemptsexhausted' => 0,
        'completionminattempts' => 0, 'allowofflineattempts' => 0,
    ], $course);
    $quiz = $DB->get_record('quiz', ['id' => $quizinfo->instance], '*', MUST_EXIST);
    quiz_add_quiz_question($questionid, $quiz, 0, 1);
    foreach (['First', 'Second', 'Third', 'Fourth', 'Fifth', 'Sixth'] as $i => $word) {
        $nodes = '[{"stableid":"n1","label":"' . $word . ' answer"}]';
        $value = $i === 1 ? "{\n \"nodes\" : $nodes,\n \"relations\" : [],\n \"profile\" : \"mindmap\"\n}\n"
            : '{"profile":"conceptmap","nodes":' . $nodes . ($i === 2 ? ',"relations":[}' : ',"relations":[]}');
        $usage = question_engine::make_questions_usage_by_activity(
            'mod_quiz',
            context_module::instance($quizinfo->coursemodule)
        );
        $usage->set_preferred_behaviour('deferredfeedback');
        $slot = $usage->add_question(question_bank::load_question($questionid), 1);
        $usage->start_all_questions();
        $usage->process_action($slot, ['answer' => $value]);
        $usage->finish_all_questions();
        question_engine::save_questions_usage_by_activity($usage);
        $attemptid = $DB->insert_record('quiz_attempts', (object) [
            'quiz' => $quiz->id, 'userid' => $student->id, 'attempt' => $i + 1, 'uniqueid' => $usage->get_id(),
            'layout' => '1,0', 'currentpage' => 0, 'preview' => 0, 'state' => 'finished', 'timestart' => $now + $i,
            'timefinish' => $now + $i, 'timemodified' => $now + $i, 'sumgrades' => 0,
        ]);
        $answerids[] = "qa{$attemptid}_$slot";
    }
    $answers = add_moduleinfo((object) [
        'modulename' => 'vimigallery', 'module' => $module->id, 'course' => $course->id, 'section' => 1, 'visible' => 1,
        'name' => 'Answers of the quiz', 'intro' => '', 'introformat' => FORMAT_HTML, 'displaymode' => 'page',
        'showtabs' => 1, 'showauthors' => 1, 'sourcetype' => 'qtype', 'qtypesource' => (int) $quizinfo->coursemodule,
        'freshness' => 'live', 'sourcemode' => 'submissions', 'allowcomments' => 0, 'enablecompare' => 1,
        'completioncommentsmin' => 0,
    ], $course);
    $answerscmid = $answers->coursemodule;
}

// The reference maps of ViMi Pad, which every way to the screen is compared with: as copies, as answers of a
// quiz, as entries of a database and as maps that groups are working on.
$referencedir = realpath($CFG->dirroot . '/mod/vimipad/tests/fixtures/representation');
$references = json_decode(file_get_contents($referencedir . '/maps.json'));
$referencegalleries = [];
$gallery = static fn(string $name, array $source): stdClass => add_moduleinfo((object) ($source + [
    'modulename' => 'vimigallery', 'module' => $module->id, 'course' => $course->id, 'section' => 1, 'visible' => 1,
    'name' => $name, 'intro' => '', 'introformat' => FORMAT_HTML, 'displaymode' => 'page', 'showtabs' => 1,
    'showauthors' => 1, 'freshness' => 'live', 'sourcemode' => 'reference', 'allowcomments' => 0, 'enablecompare' => 1,
    'completioncommentsmin' => 0,
]), $course);
$copies = $gallery('Reference copies', ['sourcetype' => 'upload']);
foreach ($references as $i => $map) {
    $DB->insert_record('vimigallery_item', (object) [
        // The profile was noted down wrongly for every other one. The map says it itself.
        'galleryid' => (int) $copies->instance, 'sortorder' => $i, 'visible' => 1, 'sourcetype' => 'upload',
        'profile' => $i % 2 ? 'conceptmap' : $map->profile, 'mapjson' => json_encode($map->stored), 'authorname' => $map->id,
        'contenthash' => sha1($map->id), 'sourceuserid' => null, 'sourcekey' => 'upload:' . $map->id, 'timecreated' => $now,
    ]);
}
$referencegalleries['copies'] = (int) $copies->coursemodule;

if (core_component::get_plugin_directory('datafield', 'vimipad')) {
    $database = add_moduleinfo((object) [
        'modulename' => 'data', 'module' => $DB->get_field('modules', 'id', ['name' => 'data'], MUST_EXIST),
        'course' => $course->id, 'section' => 1, 'visible' => 1, 'name' => 'Reference bank', 'intro' => '',
        'introformat' => FORMAT_HTML,
    ], $course);
    $mapfield = (int) $DB->insert_record('data_fields', (object) [
        'dataid' => $database->instance, 'type' => 'vimipad', 'name' => 'Map', 'description' => '', 'param1' => 'conceptmap',
    ]);
    foreach ($references as $i => $map) {
        $record = $DB->insert_record('data_records', (object) [
            'dataid' => $database->instance, 'userid' => $student->id, 'groupid' => 0, 'timecreated' => $now + $i,
            'timemodified' => $now + $i, 'approved' => 1,
        ]);
        $DB->insert_record('data_content', (object) [
            'fieldid' => $mapfield, 'recordid' => $record, 'content' => json_encode($map->stored),
        ]);
    }
    foreach (['live', 'snapshot'] as $freshness) {
        $referencegalleries["database, $freshness"] = (int) $gallery("Reference entries, $freshness", [
            'sourcetype' => 'datafield', 'datafieldsource' => $database->coursemodule . ':' . $mapfield, 'freshness' => $freshness,
        ])->coursemodule;
    }
}

if ($answerscmid !== '') {
    $quizsettings = [
        'modulename' => 'quiz', 'module' => $DB->get_field('modules', 'id', ['name' => 'quiz'], MUST_EXIST),
        'course' => $course->id, 'section' => 1, 'visible' => 1, 'intro' => '',
        'introformat' => FORMAT_HTML, 'preferredbehaviour' => 'deferredfeedback', 'attempts' => 0, 'grade' => 100,
        'timeopen' => 0, 'timeclose' => 0, 'timelimit' => 0, 'overduehandling' => 'autosubmit', 'graceperiod' => 0,
        'grademethod' => 1, 'decimalpoints' => 2, 'questiondecimalpoints' => -1, 'questionsperpage' => 1, 'navmethod' => 'free',
        'shuffleanswers' => 1, 'sumgrades' => 0, 'quizpassword' => '', 'password' => '', 'subnet' => '', 'browsersecurity' => '-',
        'delay1' => 0, 'delay2' => 0, 'showuserpicture' => 0, 'showblocks' => 0, 'completionattemptsexhausted' => 0,
        'completionminattempts' => 0, 'allowofflineattempts' => 0,
    ];
    $quizinfo = add_moduleinfo((object) (['name' => 'Reference quiz'] + $quizsettings), $course);
    $quiz = $DB->get_record('quiz', ['id' => $quizinfo->instance], '*', MUST_EXIST);
    quiz_add_quiz_question($questionid, $quiz, 0, 1);
    foreach ($references as $i => $map) {
        $usage = question_engine::make_questions_usage_by_activity('mod_quiz', context_module::instance($quizinfo->coursemodule));
        $usage->set_preferred_behaviour('deferredfeedback');
        $slot = $usage->add_question(question_bank::load_question($questionid), 1);
        $usage->start_all_questions();
        $usage->process_action($slot, ['answer' => json_encode($map->stored)]);
        $usage->finish_all_questions();
        question_engine::save_questions_usage_by_activity($usage);
        $DB->insert_record('quiz_attempts', (object) [
            'quiz' => $quiz->id, 'userid' => $student->id, 'attempt' => $i + 1, 'uniqueid' => $usage->get_id(),
            'layout' => '1,0', 'currentpage' => 0, 'preview' => 0, 'state' => 'finished', 'timestart' => $now + $i,
            'timefinish' => $now + $i, 'timemodified' => $now + $i, 'sumgrades' => 0,
        ]);
    }
    // The same maps as reference solutions, each in a question of its own.
    $solutions = add_moduleinfo((object) (['name' => 'Reference solutions'] + $quizsettings), $course);
    $solved = $DB->get_record('quiz', ['id' => $solutions->instance], '*', MUST_EXIST);
    foreach ($references as $i => $map) {
        $entryid = $DB->insert_record('question_bank_entries', (object) [
            'questioncategoryid' => $category->id, 'idnumber' => null, 'ownerid' => $teacher->id,
        ]);
        $solution = $DB->get_record('question', ['id' => $questionid], '*', MUST_EXIST);
        unset($solution->id);
        [$solution->name, $solution->stamp] = ["Solution $map->id", make_unique_id_code()];
        $solution->id = $DB->insert_record('question', $solution);
        $DB->insert_record('question_versions', (object) [
            'questionbankentryid' => $entryid, 'version' => 1, 'questionid' => $solution->id, 'status' => 'ready',
        ]);
        $DB->insert_record('qtype_vimipad_options', (object) [
            'questionid' => $solution->id, 'profile' => $map->profile, 'allowedshapes' => '',
            'referencemap' => json_encode($map->stored), 'minnodes' => 0, 'minrelations' => 0,
        ]);
        quiz_add_quiz_question($solution->id, $solved, $i + 1, 1);
    }
    foreach (['live', 'snapshot'] as $freshness) {
        $referencegalleries["quiz references, $freshness"] = (int) $gallery("Reference solutions, $freshness", [
            'sourcetype' => 'qtype', 'qtypesource' => (int) $solutions->coursemodule, 'sourcemode' => 'reference',
            'freshness' => $freshness,
        ])->coursemodule;
        $referencegalleries["quiz answers, $freshness"] = (int) $gallery("Reference answers, $freshness", [
            'sourcetype' => 'qtype', 'qtypesource' => (int) $quizinfo->coursemodule, 'sourcemode' => 'submissions',
            'freshness' => $freshness,
        ])->coursemodule;
    }
}

// An activity has one form. Each of these has a reference solution and somebody at work, who hands in later.
foreach ($references as $map) {
    if (!in_array($map->id, ['all-flow', 'structure-fishbone', 'nested', 'routed-mindmap'])) {
        continue;
    }
    $work = add_moduleinfo((object) [
        'modulename' => 'vimipad', 'module' => $padmodule->id, 'course' => $course->id, 'section' => 1, 'visible' => 1,
        'name' => 'Reference ' . $map->id, 'intro' => '', 'introformat' => FORMAT_HTML, 'defaultprofile' => $map->profile,
        'collaborationmode' => 0, 'gradingmode' => 0, 'aienabled' => 0,
    ], $course);
    $instance = $DB->get_record('vimipad', ['id' => $work->instance], '*', MUST_EXIST);
    $workcontext = context_module::instance($work->coursemodule);
    $service = new \mod_vimipad\local\service\workspace_service();
    $workspace = $service->get_or_create_for_user($instance, $workcontext, (int) $student->id);
    (new \mod_vimipad\local\service\import_service())->import_json(json_encode([
        'generator' => 'mod_vimipad', 'formatversion' => 1, 'profile' => $map->profile, 'data' => $map->stored,
    ]), $workspace, (int) $student->id, 'replace');
    $DB->set_field('vimipad', 'referencemapjson', json_encode($map->stored), ['id' => $instance->id]);
    foreach (['reference', 'working', 'submissions'] as $mode) {
        if ($mode === 'submissions') {
            $workspace = $service->find_for_user($instance, (int) $student->id);
            (new \mod_vimipad\local\service\snapshot_service())
                ->create_submission($instance, $workspace, $workcontext, (int) $student->id);
        }
        foreach (['live', 'snapshot'] as $freshness) {
            $referencegalleries["$map->id, $mode, $freshness"] = (int) $gallery("$map->id, $mode, $freshness", [
                'sourcetype' => 'vimipad', 'vimipadsource' => (int) $work->coursemodule, 'sourcemode' => $mode,
                'freshness' => $freshness,
            ])->coursemodule;
        }
    }
}

echo "export VIMIPAD_REFERENCE_DIR='{$referencedir}'\n";
echo "export VIMIGALLERY_REFERENCES='" . json_encode($referencegalleries) . "'\n";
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
echo "export VIMIGALLERY_ANSWERS_CMID='{$answerscmid}'\n";
echo "export VIMIGALLERY_ANSWERS='" . implode(',', $answerids) . "'\n";
echo "export VIMIGALLERY_GROUP_A='{$groups['A']}'\n";
echo "export VIMIGALLERY_TUTOR='{$tutor->username}'\n";
echo "export VIMIGALLERY_TUTOR_PASS='Vimi!gal_U1'\n";
echo "export VIMIGALLERY_CMID='{$cmid}'\n";
echo "export VIMIGALLERY_TALK_ITEM='{$talkitem}'\n";
echo "export VIMIGALLERY_TEACHER='{$teacher->username}'\n";
echo "export VIMIGALLERY_TEACHER_PASS='Vimi!gal_T1'\n";
echo "export VIMIGALLERY_TEACHER_NAME='Tay Teacher'\n";
echo "export VIMIGALLERY_STUDENT='{$student->username}'\n";
echo "export VIMIGALLERY_STUDENT_PASS='Vimi!gal_S1'\n";
echo "export VIMIGALLERY_STUDENT_NAME='Sam Student'\n";
