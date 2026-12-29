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

    /** @var int How much of a map is read to tell what it is. */
    private const HEAD_LENGTH = 160;

    /** @var string How a map begins that ViMi Pad has written: with its profile, then with something it always has. */
    private const HEAD = '/^\{"profile":"(\w{1,40})",("layoutjson":"|("revision":\d+,)?"nodes":\[)/';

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

        return $this->reference_items((int) $cm->instance, $context, $only, $outline);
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
     * @param bool $outline Leave out all maps but the first.
     * @return \stdClass[] The gallery items.
     */
    private function reference_items(int $quizid, \context_module $context, ?string $only, bool $outline): array {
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
        return $this->solutions($questions, $outline);
    }

    /**
     * The model solutions of questions as gallery items.
     *
     * @param \stdClass[] $questions Objects with questionid, originkey, questionslot and questionversion.
     * @param bool $outline Leave out all maps but the first.
     * @return \stdClass[] The items of those that have a solution.
     */
    private function solutions(array $questions, bool $outline = false): array {
        global $DB;

        if ($questions === []) {
            return [];
        }
        $ids = $DB->get_records_list(
            'qtype_vimipad_options',
            'questionid',
            array_column($questions, 'questionid'),
            '',
            'questionid, id'
        );
        // A model solution is the teacher's work, never a learner's, so it names nobody.
        return $this->items('qtype_vimipad_options', 'referencemap', array_map(static function (\stdClass $question) use ($ids) {
            $question->mapid = (int) ($ids[$question->questionid]->id ?? 0);
            $question->authorname = '';
            return $question;
        }, $questions), $outline);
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
    private function submission_items($cm, $context, int $userid, ?string $only, bool $outline): array {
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
        $onlyslot = null;
        if ($only !== null) {
            if (!preg_match('/^' . self::SUBMISSION_KEY . '(\d+)_(\d+)$/D', $only, $match)) {
                return [];
            }
            $attempts = array_intersect_key($attempts, [(int) $match[1] => true]);
            $onlyslot = (int) $match[2];
        }
        if (!$filter->all) {
            $attempts = $this->reviewable($cm, $context, $attempts, $userid);
        }
        $attempts = array_reverse($attempts, true);
        $answers = $this->answers(array_column($attempts, 'uniqueid'), $onlyslot);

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
                $entries[] = (object) [
                    'mapid' => (int) $answer->id,
                    'authorname' => $usercache[(int) $attempt->userid] ?? '',
                    'sourceuserid' => (int) $attempt->userid,
                    'originkey' => self::SUBMISSION_KEY . (int) $attempt->id . '_' . $slot,
                    'questionslot' => $slot,
                    'questionversion' => (int) $answer->version,
                ];
            }
        }

        return $this->items('question_attempt_step_data', 'value', $entries, $outline);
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
     * Where the last answers to the ViMi Pad questions of these attempts are, as they were attempted.
     *
     * Read as question_attempt::get_last_qt_var() does, but for all attempts at once. To load
     * the question usage of every attempt would build all its questions for one text each.
     * The answers themselves can be large and are not read here.
     *
     * @param int[] $usageids The question usages of the attempts.
     * @param int|null $slot Only this place in the quiz.
     * @return array<int,array<int,\stdClass>> By question usage and slot: id of the answer, and version of the question.
     */
    private function answers(array $usageids, ?int $slot): array {
        global $DB;

        if ($usageids === []) {
            return [];
        }
        [$insql, $params] = $DB->get_in_or_equal($usageids, SQL_PARAMS_NAMED);
        $where = '';
        if ($slot !== null) {
            $where = 'AND qa.slot = :slot';
            $params['slot'] = $slot;
        }
        // A step saved in the background has a negative number. It counts if nothing came after it.
        $counts = static fn(string $step): string => "($step.sequencenumber >= 0 OR -$step.sequencenumber > (
            SELECT MAX(sequencenumber) FROM {question_attempt_steps} WHERE questionattemptid = qa.id))";
        $rows = $DB->get_records_sql(
            "SELECT d.id, qa.questionusageid, qa.slot, qv.version
               FROM {question_attempts} qa
               JOIN {question} q ON q.id = qa.questionid
               JOIN {question_attempt_steps} s ON s.questionattemptid = qa.id
               JOIN {question_attempt_step_data} d ON d.attemptstepid = s.id AND d.name = 'answer'
          LEFT JOIN {question_versions} qv ON qv.questionid = q.id
              WHERE q.qtype = 'vimipad' AND qa.questionusageid $insql $where AND {$counts('s')} AND NOT EXISTS (
                    SELECT 1
                      FROM {question_attempt_steps} later
                      JOIN {question_attempt_step_data} ld ON ld.attemptstepid = later.id AND ld.name = 'answer'
                     WHERE later.questionattemptid = qa.id AND ABS(later.sequencenumber) > ABS(s.sequencenumber)
                           AND {$counts('later')})
           ORDER BY qa.slot, qa.id",
            $params
        );
        $answers = [];
        foreach ($rows as $row) {
            $answers[(int) $row->questionusageid][(int) $row->slot] = $row;
        }
        return $answers;
    }

    /**
     * The items for these entries, without those that hold no map.
     *
     * @param string $table The table with the maps.
     * @param string $field The field with the map.
     * @param \stdClass[] $entries Objects with mapid (the record in this table), authorname, originkey, questionslot,
     *     questionversion and for a submission sourceuserid.
     * @param bool $outline Read and return only the first map, the others get an empty mapjson.
     * @return \stdClass[] The valid items in order.
     */
    private function items(string $table, string $field, array $entries, bool $outline): array {
        global $DB;

        $read = static fn(array $ids): array => $ids === [] ? []
            : $DB->get_records_list($table, 'id', $ids, '', "id, $field AS mapjson");
        $ids = array_values(array_unique(array_column($entries, 'mapid')));
        $maps = [];
        if ($outline) {
            // What is not written like a map of ViMi Pad has to be read to know whether it is one.
            $heads = $this->heads($table, $field, $ids);
            $maps = array_map([$this, 'parse'], $read(array_keys(array_filter($heads, 'is_null'))));
            $maps += array_map(static fn(?string $profile): array => [$profile, null], $heads);
        } else {
            $maps = array_map([$this, 'parse'], $read($ids));
        }

        $items = [];
        foreach ($entries as $entry) {
            $id = $entry->mapid;
            if ($outline && $items === [] && isset($maps[$id]) && $maps[$id][1] === null) {
                // This would be the first one, and that one is shown.
                $maps[$id] = $this->parse($read([$id])[$id] ?? (object) ['mapjson' => '']);
            }
            if (($maps[$id][0] ?? null) === null) {
                continue;
            }
            $items[] = (object) [
                // A stable id derived from the attempt and slot, so a lazy fetch
                // always returns the same submission it was rendered from.
                'id' => $entry->originkey,
                'mapjson' => $outline && $items !== [] ? '' : $maps[$id][1],
                'profile' => $maps[$id][0],
                'authorname' => \core_text::substr($entry->authorname, 0, 255),
                'sortorder' => count($items),
                'visible' => 1,
                // Provenance must survive: without it the privacy API
                // cannot find, export or remove a learner's materialised answer.
                'sourceuserid' => $entry->sourceuserid ?? null,
                'questionslot' => $entry->questionslot,
                'questionversion' => $entry->questionversion,
            ];
        }
        return $items;
    }

    /**
     * The profiles of maps, told from how the maps begin and end.
     *
     * @param string $table The table with the maps.
     * @param string $field The field with the map.
     * @param int[] $ids The records.
     * @return array<int,string|null> By record. Null where this does not tell.
     */
    private function heads(string $table, string $field, array $ids): array {
        global $DB;

        if ($ids === []) {
            return [];
        }
        [$insql, $params] = $DB->get_in_or_equal($ids);
        $rows = $DB->get_records_select($table, "id $insql", $params, '', 'id, '
            . $DB->sql_substr($field, 1, self::HEAD_LENGTH) . ' AS head, '
            . $DB->sql_substr($field, $DB->sql_length($field), 1) . ' AS tail');
        return array_map(static fn(\stdClass $row): ?string => $row->tail === '}'
            && preg_match(self::HEAD, (string) $row->head, $match) ? $match[1] : null, $rows);
    }

    /**
     * Read a map.
     *
     * @param \stdClass $record A record with its mapjson.
     * @return array [string|null $profile, string $mapjson] The profile is null if this is no map.
     */
    private function parse(\stdClass $record): array {
        $map = json_decode((string) $record->mapjson, true);
        if (!is_array($map) || !isset($map['nodes'])) {
            return [null, ''];
        }
        $profile = isset($map['profile']) && is_string($map['profile']) ? $map['profile'] : 'conceptmap';
        return [\core_text::substr($profile, 0, 40), (string) $record->mapjson];
    }
}
