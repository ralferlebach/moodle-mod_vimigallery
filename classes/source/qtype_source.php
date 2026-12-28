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
 * later changes to the quiz or its questions do not mix anything up. The model solution
 * that belongs to an attempt is the one of the version that was attempted, see
 * {@see qtype_source::attempted_references()}.
 *
 * @package    mod_vimigallery
 * @copyright  2026 Ralf Erlebach
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class qtype_source implements single_item_source {
    /** Reference (model solution) mode. */
    public const MODE_REFERENCE = 'reference';

    /** Learner submissions mode. */
    public const MODE_SUBMISSIONS = 'submissions';

    /** @var string Prefix of the identity of a model solution, followed by its entry in the question bank. */
    private const REFERENCE_KEY = 'qe';

    /** @var string Prefix of the identity of the solution of one version, followed by the question id. */
    private const VERSION_KEY = 'qv';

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
        return $this->collect($userid);
    }

    /**
     * The visible maps, only the first of them complete.
     *
     * @param int|null $userid The viewer, or null for the current user.
     * @return \stdClass[] The same items in the same order.
     */
    public function get_outline(?int $userid = null): array {
        return $this->collect($userid, null, true);
    }

    /**
     * One of the visible maps, without reading the others.
     *
     * @param string $itemid The item id.
     * @param int|null $userid The viewer, or null for the current user.
     * @return \stdClass|null The item, or null if the viewer may not see it.
     */
    public function get_item(string $itemid, ?int $userid = null): ?\stdClass {
        return $this->collect($userid, $itemid)[0] ?? null;
    }

    /**
     * The maps the viewer may see: all, all in outline, or one.
     *
     * @param int|null $userid The viewer, or null for the current user.
     * @param string|null $only Read just the item with this id.
     * @param bool $outline Leave out all maps but the first.
     * @return \stdClass[] The items.
     */
    private function collect(?int $userid, ?string $only = null, bool $outline = false): array {
        global $USER;

        $userid = $userid ?? (int) $USER->id;
        $cm = $this->open_quiz($userid);
        if ($cm === null) {
            return [];
        }
        $context = \context_module::instance($cm->id);

        if ($this->mode === self::MODE_SUBMISSIONS) {
            return $this->submission_items($cm, $context, $userid, $only, $outline);
        }

        // A model solution reveals the answer, so only graders may see it live.
        if (!has_capability('mod/quiz:grade', $context, $userid)) {
            return [];
        }

        return $this->reference_items((int) $cm->instance, $context, $only);
    }

    /**
     * The quiz, if this person may enter it now.
     *
     * @param int $userid The viewer.
     * @return \stdClass|null The course module.
     */
    private function open_quiz(int $userid): ?\stdClass {
        // The qtype_vimipad plugin is an optional peer: this source reads its options table
        // directly, so if the plugin was never installed (or has been removed)
        // the gallery must degrade to empty rather than fail on a missing table.
        if (!\core_component::get_plugin_directory('qtype', 'vimipad')) {
            return null;
        }
        $cm = get_coursemodule_from_id('quiz', $this->cmid, 0, false, IGNORE_MISSING);
        if (!$cm) {
            return null;
        }
        $modinfo = get_fast_modinfo($cm->course, $userid);
        return isset($modinfo->cms[$cm->id]) && $modinfo->cms[$cm->id]->uservisible ? $cm : null;
    }

    /**
     * The model solutions that belong to these answers.
     *
     * An attempt was made with one version of a question. Whatever has become of the
     * question since, only the solution of that version fits the answer. Which one it was
     * is read from the attempt: two questions drawn at random can stand at the same place
     * and have the same version number, and one question can stand at several places.
     *
     * Only graders of the quiz get solutions, and only of attempts that the quiz lets them
     * see, by the same rules as the answers themselves. They are never stored. An answer
     * whose attempt, question or solution is gone has none, and gets no other instead.
     *
     * @param string[] $keys The identities of the answers.
     * @param int|null $userid The viewer, or null for the current user.
     * @return \stdClass[] The solutions as items, by place and version. In addition to the usual, each has
     *     its `answers` (which of the keys it belongs to), `questionname` and `questionslots` (int[]).
     */
    public function attempted_references(array $keys, ?int $userid = null): array {
        global $DB, $USER;

        $userid = $userid ?? (int) $USER->id;
        $cm = $this->open_quiz($userid);
        $context = $cm === null ? null : \context_module::instance($cm->id);
        if ($cm === null || !has_capability('mod/quiz:grade', $context, $userid)) {
            return [];
        }
        $attemptids = [];
        foreach ($keys as $key) {
            if (preg_match('/^' . self::SUBMISSION_KEY . '(\d+)_\d+$/', $key, $match)) {
                $attemptids[(int) $match[1]] = (int) $match[1];
            }
        }
        if ($attemptids === []) {
            return [];
        }
        $filter = $this->attempt_filter($cm, $context, $userid);
        [$insql, $params] = $DB->get_in_or_equal(array_values($attemptids), SQL_PARAMS_NAMED, 'attempt');
        $rows = $DB->get_records_sql(
            "SELECT qa.id, a.id AS attemptid, qa.slot, qa.questionid, q.name, qv.version
               FROM {quiz_attempts} a
               JOIN {question_attempts} qa ON qa.questionusageid = a.uniqueid
               JOIN {question} q ON q.id = qa.questionid AND q.qtype = 'vimipad'
               JOIN {question_versions} qv ON qv.questionid = q.id
              WHERE a.id $insql AND a.id IN (SELECT id FROM {quiz_attempts} WHERE " . implode(' AND ', $filter->where) . ")
           ORDER BY qa.slot, qv.version, qa.questionid, a.id",
            $params + $filter->params
        );
        $wanted = array_flip($keys);
        $questions = [];
        foreach ($rows as $row) {
            $key = self::SUBMISSION_KEY . "{$row->attemptid}_{$row->slot}";
            if (!isset($wanted[$key])) {
                continue;
            }
            $questions[$row->questionid] ??= (object) [
                'questionid' => (int) $row->questionid,
                'originkey' => self::VERSION_KEY . (int) $row->questionid,
                'questionslot' => (int) $row->slot,
                'questionversion' => (int) $row->version,
                'questionname' => $row->name,
                'questionslots' => [],
                'answers' => [],
            ];
            $questions[$row->questionid]->questionslots[(int) $row->slot] = (int) $row->slot;
            $questions[$row->questionid]->answers[] = $key;
        }
        $references = $this->solutions(array_values($questions));
        $details = array_column($questions, null, 'originkey');
        foreach ($references as $reference) {
            $question = $details[$reference->id];
            $reference->questionname = $question->questionname;
            $reference->questionslots = array_values($question->questionslots);
            $reference->answers = $question->answers;
        }
        return $references;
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
     * @param string|null $only Read just the item with this id.
     * @return \stdClass[] The gallery items.
     */
    protected function reference_items(int $quizid, \context_module $context, ?string $only = null): array {
        $questions = [];
        foreach (\mod_quiz\question\bank\qbank_helper::get_question_structure($quizid, $context) as $slot) {
            if ($slot->qtype === 'vimipad') {
                $questions[] = (object) [
                    'questionid' => (int) $slot->questionid,
                    'originkey' => self::REFERENCE_KEY . (int) $slot->questionbankentryid,
                    'questionslot' => (int) $slot->slot,
                    'questionversion' => (int) $slot->version,
                ];
            }
        }
        if ($only !== null) {
            $questions = array_values(array_filter($questions, static fn($question): bool => $question->originkey === $only));
        }
        return $this->solutions($questions);
    }

    /**
     * The model solutions of questions as gallery items.
     *
     * @param \stdClass[] $questions Objects with questionid, originkey, questionslot and questionversion.
     * @return \stdClass[] The items of those that have a solution.
     */
    private function solutions(array $questions): array {
        global $DB;

        if ($questions === []) {
            return [];
        }
        [$insql, $params] = $DB->get_in_or_equal(array_column($questions, 'questionid'));
        $maps = $DB->get_records_select_menu('qtype_vimipad_options', "questionid $insql", $params, '', 'questionid, referencemap');

        // A model solution is the teacher's work, never a learner's, so it names nobody.
        return $this->normalise_entries(array_map(static function (\stdClass $question) use ($maps): \stdClass {
            $question->mapjson = (string) ($maps[$question->questionid] ?? '');
            $question->authorname = '';
            return $question;
        }, $questions));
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
     * @param string|null $only Read just the item with this id.
     * @param bool $outline Leave out all maps but the first.
     * @return \stdClass[] The visible submitted maps.
     */
    protected function submission_items($cm, $context, int $userid, ?string $only = null, bool $outline = false): array {
        global $DB;

        $filter = $this->attempt_filter($cm, $context, $userid);

        // Newest first, bounded: an unbounded cohort would make this page unusable.
        // The slice is reversed afterwards to restore chronology. Only attempts with
        // a ViMi Pad question count towards the bound. This is also the check for a
        // single map: what the list does not show, nobody can ask for.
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
        if ($only !== null) {
            $attempts = preg_match('/^' . self::SUBMISSION_KEY . '(\d+)_\d+$/', $only, $match)
                ? array_intersect_key($attempts, [(int) $match[1] => true]) : [];
        }
        if (!$filter->all) {
            $attempts = $this->reviewable($cm, $context, $attempts, $userid);
        }
        $attempts = array_reverse($attempts, true);
        $answers = $this->answers(array_column($attempts, 'uniqueid'));

        // Author names in one query rather than one per attempt.
        $usercache = \mod_vimigallery\local\comment_service::author_names(
            array_map(fn($a) => (int) $a->userid, $attempts)
        );

        $entries = [];
        foreach ($attempts as $attempt) {
            foreach ($answers[(int) $attempt->uniqueid] ?? [] as $slot => $answer) {
                // Identify the submission by what it actually is, not by its
                // position: a new attempt arriving between the initial render
                // and a lazy fetch would otherwise shift every later id onto
                // a different learner's map.
                $key = self::SUBMISSION_KEY . (int) $attempt->id . '_' . $slot;
                if ($only !== null && $key !== $only) {
                    continue;
                }
                $entries[] = (object) [
                    'mapjson' => $answer->mapjson,
                    'authorname' => $usercache[(int) $attempt->userid] ?? '',
                    'sourceuserid' => (int) $attempt->userid,
                    'originkey' => $key,
                    'questionslot' => $slot,
                    'questionversion' => $answer->version,
                ];
            }
        }

        $items = $this->normalise_entries($entries);
        foreach (array_slice($items, $outline ? 1 : count($items)) as $item) {
            $item->mapjson = '';
        }
        return $items;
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
     * Those of a learner's own finished attempts that the quiz lets them look at now.
     *
     * @param \stdClass $cm The quiz course module.
     * @param \context_module $context The quiz context.
     * @param \stdClass[] $attempts Attempts of this learner, with id, userid, state and timefinish.
     * @param int $userid The learner.
     * @return \stdClass[] The attempts, with their keys.
     */
    private function reviewable(\stdClass $cm, \context_module $context, array $attempts, int $userid): array {
        global $CFG, $DB;

        if ($attempts === []) {
            return [];
        }
        require_once($CFG->dirroot . '/mod/quiz/locallib.php');
        $quiz = quiz_update_effective_access($DB->get_record('quiz', ['id' => $cm->instance], '*', MUST_EXIST), $userid);
        return array_filter($attempts, static function (\stdClass $attempt) use ($quiz, $context, $userid): bool {
            $when = quiz_attempt_state($quiz, $attempt);
            $right = $when === \mod_quiz\question\display_options::IMMEDIATELY_AFTER
                ? 'mod/quiz:attempt' : 'mod/quiz:reviewmyattempts';
            return \mod_quiz\question\display_options::make_from_quiz($quiz, $when)->attempt
                && has_capability($right, $context, $userid);
        });
    }

    /**
     * What was last answered to the ViMi Pad questions of these attempts, as they were attempted.
     *
     * Read as question_attempt::get_last_qt_var() does, but for all attempts at once. To load
     * the question usage of every attempt would build all its questions for one text each.
     *
     * @param int[] $usageids The question usages of the attempts.
     * @return array<int,array<int,\stdClass>> By question usage and slot: mapjson, and version of the question.
     */
    private function answers(array $usageids): array {
        global $DB;

        if ($usageids === []) {
            return [];
        }
        [$insql, $params] = $DB->get_in_or_equal($usageids);
        $rows = $DB->get_records_sql(
            "SELECT d.id, qa.id AS questionattemptid, qa.questionusageid, qa.slot, qv.version, s.sequencenumber,
                    (SELECT MAX(sequencenumber) FROM {question_attempt_steps} WHERE questionattemptid = qa.id) AS laststep
               FROM {question_attempts} qa
               JOIN {question} q ON q.id = qa.questionid
               JOIN {question_attempt_steps} s ON s.questionattemptid = qa.id
               JOIN {question_attempt_step_data} d ON d.attemptstepid = s.id AND d.name = 'answer'
          LEFT JOIN {question_versions} qv ON qv.questionid = q.id
              WHERE q.qtype = 'vimipad' AND qa.questionusageid $insql
           ORDER BY qa.slot, qa.id, ABS(s.sequencenumber)",
            $params
        );
        $last = [];
        foreach ($rows as $row) {
            // A step saved in the background has a negative number. It counts if nothing came after it.
            if ($row->sequencenumber >= 0 || -$row->sequencenumber > $row->laststep) {
                $last[$row->questionattemptid] = $row;
            }
        }
        // The maps can be large, so only those that count are read.
        $maps = $DB->get_records_list('question_attempt_step_data', 'id', array_column($last, 'id'), '', 'id, value');
        $answers = [];
        foreach ($last as $row) {
            $answers[(int) $row->questionusageid][(int) $row->slot] = (object) [
                'mapjson' => (string) $maps[$row->id]->value,
                'version' => (int) $row->version,
            ];
        }
        return $answers;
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
            $item->questionslot = $entry->questionslot;
            $item->questionversion = $entry->questionversion;
            $items[] = $item;
        }
        return $items;
    }
}
