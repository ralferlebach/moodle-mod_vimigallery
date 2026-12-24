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
 * Maps from the ViMi Pad questions of a Quiz (mod_quiz) activity.
 *
 * In reference mode the gallery shows the model solutions of the quiz's ViMi Pad
 * questions. Because a model solution reveals the answer, reference mode is only
 * available to viewers who may grade the quiz; a teacher may still publish it to
 * everyone by choosing a static or snapshot freshness, which materialises the
 * maps at save time.
 *
 * A model solution belongs to a place in the quiz. It comes from the version of the
 * question that the quiz uses there, which Moodle decides: a fixed version, or the
 * latest one that is not a draft. A place filled at random has no solution of its own
 * and is left out, and so is a question that is missing or of another type.
 *
 * Submissions mode exposes learners' attempt responses instead of the reference
 * map, subject to the viewer's own quiz permissions and group membership. What an
 * attempt was about is read from the attempt, not from the quiz as it is now, so
 * later changes to the quiz or its questions do not mix anything up.
 *
 * @package    mod_vimigallery
 * @copyright  2026 Ralf Erlebach
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class qtype_source implements source_interface {
    /** Reference (model solution) mode. */
    public const MODE_REFERENCE = 'reference';

    /** Learner submissions mode. */
    public const MODE_SUBMISSIONS = 'submissions';

    /** @var string Prefix of the identity of a model solution, followed by its entry in the question bank. */
    private const REFERENCE_KEY = 'qe';

    /** @var string Prefix of the identity of an answer, followed by attempt and slot. */
    private const SUBMISSION_KEY = 'qa';

    /** @var int The course module id of the source quiz. */
    protected int $cmid;

    /** @var string The source mode, one of the MODE_* constants. */
    protected string $mode;

    /**
     * Constructor.
     *
     * @param int $cmid The course module id of the source quiz.
     * @param string $mode One of the MODE_* constants.
     */
    public function __construct(int $cmid, string $mode = self::MODE_REFERENCE) {
        $this->cmid = $cmid;
        $this->mode = $mode;
    }

    /**
     * The visible maps of the source quiz for the viewer.
     *
     * @param int|null $userid The viewer, or null for the current user.
     * @return \stdClass[] The visible maps, in question order.
     */
    public function get_items(?int $userid = null): array {
        global $USER;

        $userid = $userid ?? (int) $USER->id;

        // The qtype_vimipad plugin is an optional peer: this source reads its options table
        // directly, so if the plugin was never installed (or has been removed)
        // the gallery must degrade to empty rather than fail on a missing table.
        if (!\core_component::get_plugin_directory('qtype', 'vimipad')) {
            return [];
        }

        $cm = get_coursemodule_from_id('quiz', $this->cmid, 0, false, IGNORE_MISSING);
        if (!$cm) {
            return [];
        }
        $modinfo = get_fast_modinfo($cm->course, $userid);
        if (!isset($modinfo->cms[$cm->id]) || !$modinfo->cms[$cm->id]->uservisible) {
            return [];
        }
        $context = \context_module::instance($cm->id);

        if ($this->mode === self::MODE_SUBMISSIONS) {
            return $this->submission_items($cm, $context, $userid);
        }

        // A model solution reveals the answer, so only graders may see it live.
        if (!has_capability('mod/quiz:grade', $context, $userid)) {
            return [];
        }

        return $this->reference_items((int) $cm->instance, $context);
    }

    /**
     * Which of these maps the source still has although it did not list them.
     *
     * A model solution is there as long as the quiz uses its question, an answer as
     * long as its attempt.
     *
     * @param string[] $keys Item ids that this person did not get.
     * @param int $userid The person.
     * @return string[] Those of them that the source still has.
     */
    public function withheld(array $keys, int $userid): array {
        global $DB;

        $submissions = $this->mode === self::MODE_SUBMISSIONS;
        $pattern = $submissions ? '/^' . self::SUBMISSION_KEY . '(\d+)_(\d+)$/' : '/^' . self::REFERENCE_KEY . '(\d+)$/';
        $ids = [];
        $slots = [];
        foreach ($keys as $key) {
            if (preg_match($pattern, $key, $match)) {
                $ids[$key] = (int) $match[1];
                $slots[$key] = (int) ($match[2] ?? 0);
            }
        }
        if (!\core_component::get_plugin_directory('qtype', 'vimipad')) {
            // Without the question type nobody can tell. It may come back.
            return array_keys($ids);
        }
        $cm = get_coursemodule_from_id('quiz', $this->cmid, 0, false, IGNORE_MISSING);
        if (!$cm || $ids === []) {
            return [];
        }

        [$insql, $params] = $DB->get_in_or_equal(array_values($ids), SQL_PARAMS_NAMED, 'id');
        if (!$submissions) {
            $there = $DB->get_fieldset_sql(
                "SELECT DISTINCT qr.questionbankentryid
                   FROM {quiz_slots} qs
                   JOIN {question_references} qr ON qr.itemid = qs.id AND qr.component = 'mod_quiz'
                                                    AND qr.questionarea = 'slot'
                  WHERE qs.quizid = :quizid AND qr.questionbankentryid $insql",
                $params + ['quizid' => $cm->instance]
            );
            return array_keys(array_intersect($ids, $there));
        }

        $rows = $DB->get_records_sql(
            "SELECT qa.id, a.id AS attemptid, qa.slot
               FROM {quiz_attempts} a
               JOIN {question_attempts} qa ON qa.questionusageid = a.uniqueid
              WHERE a.quiz = :quizid AND a.preview = 0 AND a.state = 'finished' AND a.id $insql",
            $params + ['quizid' => $cm->instance]
        );
        $there = array_map(static fn(\stdClass $row): string => self::SUBMISSION_KEY . "{$row->attemptid}_{$row->slot}", $rows);
        return array_values(array_intersect(array_keys($slots), $there));
    }

    /**
     * The model solutions of this quiz's ViMi Pad questions, in slot order.
     *
     * The identity is the question, not its version. So a solution that somebody
     * improves stays the same item and keeps its comments.
     *
     * @param int $quizid The quiz instance id.
     * @param \context_module $context The quiz context.
     * @return \stdClass[] The gallery items.
     */
    protected function reference_items(int $quizid, \context_module $context): array {
        global $DB;

        $entries = [];
        foreach (\mod_quiz\question\bank\qbank_helper::get_question_structure($quizid, $context) as $slot) {
            if ($slot->qtype === 'vimipad') {
                $entries[(int) $slot->questionid] = self::REFERENCE_KEY . (int) $slot->questionbankentryid;
            }
        }
        if ($entries === []) {
            return [];
        }
        [$insql, $params] = $DB->get_in_or_equal(array_keys($entries));
        $maps = $DB->get_records_select_menu('qtype_vimipad_options', "questionid $insql", $params, '', 'questionid, referencemap');

        // A model solution is the teacher's work, never a learner's, so it names nobody.
        return $this->normalise_entries(array_map(
            static fn(int $questionid, string $key): \stdClass => (object) [
                'mapjson' => (string) ($maps[$questionid] ?? ''), 'authorname' => '', 'originkey' => $key,
            ],
            array_keys($entries),
            $entries
        ));
    }

    /**
     * The submitted vimipad answers of a quiz, as the viewer may see them.
     *
     * A learner sees only their own finished attempts, and only while the quiz lets
     * them look at them; a viewer with report or grade access sees everyone's,
     * restricted to their own groups under separate groups.
     *
     * @param \stdClass $cm The quiz course module.
     * @param \context_module $context The quiz context.
     * @param int $userid The viewer.
     * @return \stdClass[] The visible submitted maps.
     */
    protected function submission_items($cm, $context, int $userid): array {
        global $DB;

        $filter = $this->attempt_filter($cm, $context, $userid);

        // Newest first, bounded: each attempt costs a question-usage load, which
        // cannot be batched, so an unbounded cohort would make this page
        // unusable. The slice is reversed afterwards to restore chronology.
        // Only attempts with a ViMi Pad question count towards the bound.
        $attempts = $DB->get_records_select(
            'quiz_attempts',
            implode(' AND ', $filter->where) . " AND EXISTS (
                SELECT 1
                  FROM {question_attempts} qa
                  JOIN {question} q ON q.id = qa.questionid
                 WHERE qa.questionusageid = uniqueid AND q.qtype = 'vimipad')",
            $filter->params,
            'timefinish DESC, id DESC',
            'id, userid, uniqueid, state, timefinish',
            0,
            self::MAX_ITEMS
        );
        if (!$filter->all) {
            $attempts = array_filter($attempts, fn(\stdClass $attempt): bool => $this->may_review($cm, $context, $attempt));
        }
        $attempts = array_reverse($attempts, true);
        $slots = $this->vimipad_slots(array_column($attempts, 'uniqueid'));

        // Author names in one query rather than one per attempt.
        $usercache = \mod_vimigallery\local\comment_service::author_names(
            array_map(fn($a) => (int) $a->userid, $attempts)
        );

        $entries = [];
        foreach ($attempts as $attempt) {
            try {
                $quba = \question_engine::load_questions_usage_by_activity($attempt->uniqueid);
            } catch (\Exception $e) {
                continue;
            }
            foreach ($slots[(int) $attempt->uniqueid] as $slot) {
                $mapjson = $quba->get_question_attempt($slot)->get_last_qt_var('answer');
                if ($mapjson === null || trim((string) $mapjson) === '') {
                    continue;
                }
                $entries[] = (object) [
                    'mapjson' => $mapjson,
                    'authorname' => $usercache[(int) $attempt->userid] ?? '',
                    'sourceuserid' => (int) $attempt->userid,
                    // Identify the submission by what it actually is, not by its
                    // position: a new attempt arriving between the initial render
                    // and a lazy fetch would otherwise shift every later id onto
                    // a different learner's map.
                    'originkey' => self::SUBMISSION_KEY . (int) $attempt->id . '_' . (int) $slot,
                ];
            }
        }

        return $this->normalise_entries($entries);
    }

    /**
     * The attempt filter that applies to this viewer.
     *
     * Learners see only their own finished attempts; users who may view reports
     * or grade see everything, unless separate groups restrict them to their own
     * groups' members, as the reports of the quiz do.
     *
     * @param \stdClass $cm The quiz course module.
     * @param \context_module $context The quiz context.
     * @param int $userid The viewer.
     * @return object Object with where, params and all (not only their own).
     */
    protected function attempt_filter($cm, $context, int $userid) {
        global $DB;

        $filter = (object) [
            'where' => ['quiz = :quizid', 'state = :state', 'preview = 0'],
            'params' => ['quizid' => $cm->instance, 'state' => 'finished'],
            'all' => true,
        ];

        $canviewall = has_capability('mod/quiz:viewreports', $context, $userid)
            || has_capability('mod/quiz:grade', $context, $userid);

        if (!$canviewall) {
            $filter->where[] = 'userid = :owner';
            $filter->params['owner'] = $userid;
            $filter->all = false;
            return $filter;
        }

        $separate = groups_get_activity_groupmode($cm) == SEPARATEGROUPS
            && !has_capability('moodle/site:accessallgroups', $context, $userid);
        if (!$separate) {
            return $filter;
        }

        $allowed = $this->group_peer_userids($cm, $userid);
        [$insql, $inparams] = $DB->get_in_or_equal($allowed, SQL_PARAMS_NAMED, 'u');
        $filter->where[] = "userid $insql";
        $filter->params += $inparams;
        return $filter;
    }

    /**
     * The members of the groups the viewer may see in this quiz.
     *
     * @param \stdClass $cm The quiz course module.
     * @param int $userid The viewer.
     * @return int[] The user ids, including the viewer.
     */
    protected function group_peer_userids(\stdClass $cm, int $userid): array {
        $ids = [$userid => $userid];
        foreach (array_keys(groups_get_activity_allowed_groups($cm, $userid)) as $groupid) {
            foreach (groups_get_members($groupid, 'u.id') as $member) {
                $ids[$member->id] = (int) $member->id;
            }
        }
        return array_values($ids);
    }

    /**
     * Whether the quiz lets a learner look at their own finished attempt now.
     *
     * @param \stdClass $cm The quiz course module.
     * @param \context_module $context The quiz context.
     * @param \stdClass $attempt The attempt, with id, userid, state and timefinish.
     * @return bool
     */
    private function may_review(\stdClass $cm, \context_module $context, \stdClass $attempt): bool {
        global $CFG, $DB;

        require_once($CFG->dirroot . '/mod/quiz/locallib.php');
        $quiz = $DB->get_record('quiz', ['id' => $cm->instance], '*', MUST_EXIST);
        $quiz = quiz_update_effective_access($quiz, $attempt->userid);
        $when = quiz_attempt_state($quiz, $attempt);
        $options = \mod_quiz\question\display_options::make_from_quiz($quiz, $when);
        $right = $when === \mod_quiz\question\display_options::IMMEDIATELY_AFTER ? 'mod/quiz:attempt' : 'mod/quiz:reviewmyattempts';
        return $options->attempt && has_capability($right, $context, $attempt->userid);
    }

    /**
     * The slots with a ViMi Pad question of these attempts, as they were attempted.
     *
     * @param int[] $usageids The question usages of the attempts.
     * @return array<int,int[]> The slots for each question usage.
     */
    private function vimipad_slots(array $usageids): array {
        global $DB;

        if ($usageids === []) {
            return [];
        }
        [$insql, $params] = $DB->get_in_or_equal($usageids);
        $slots = [];
        $rows = $DB->get_records_sql(
            "SELECT qa.id, qa.questionusageid, qa.slot
               FROM {question_attempts} qa
               JOIN {question} q ON q.id = qa.questionid
              WHERE q.qtype = 'vimipad' AND qa.questionusageid $insql
           ORDER BY qa.slot",
            $params
        );
        foreach ($rows as $row) {
            $slots[(int) $row->questionusageid][] = (int) $row->slot;
        }
        return $slots;
    }

    /**
     * Normalise and validate raw {mapjson, authorname} entries into items.
     *
     * @param \stdClass[] $entries The raw entries.
     * @return \stdClass[] The valid items in order.
     */
    protected function normalise_entries(array $entries): array {
        $items = [];
        $sortorder = 0;
        foreach ($entries as $entry) {
            $decoded = json_decode($entry->mapjson, true);
            if (!is_array($decoded) || !isset($decoded['nodes'])) {
                continue;
            }
            $profile = isset($decoded['profile']) && is_string($decoded['profile'])
                ? $decoded['profile'] : 'conceptmap';
            $item = new \stdClass();
            // A stable id derived from the attempt and slot, so a lazy fetch
            // always returns the same submission it was rendered from.
            $item->id = $entry->originkey;
            $item->mapjson = $entry->mapjson;
            $item->profile = \core_text::substr($profile, 0, 40);
            $item->authorname = \core_text::substr($entry->authorname, 0, 255);
            $item->sortorder = $sortorder++;
            $item->visible = 1;
            // Provenance must survive normalisation: without it the privacy API
            // cannot find, export or remove a learner's materialised answer.
            $item->sourceuserid = isset($entry->sourceuserid) ? (int) $entry->sourceuserid : null;
            $items[] = $item;
        }
        return $items;
    }
}
