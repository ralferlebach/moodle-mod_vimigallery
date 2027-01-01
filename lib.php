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
 * Library of interface functions for mod_vimigallery.
 *
 * @package    mod_vimigallery
 * @copyright  2026 Ralf Erlebach
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

/**
 * Declare which optional module features are supported.
 *
 * @param string $feature One of the FEATURE_* constants.
 * @return mixed True/false for the feature, or null if unknown.
 */
function vimigallery_supports($feature) {
    switch ($feature) {
        case FEATURE_MOD_INTRO:
        case FEATURE_SHOW_DESCRIPTION:
        case FEATURE_BACKUP_MOODLE2:
        case FEATURE_COMPLETION_TRACKS_VIEWS:
            return true;
        case FEATURE_COMPLETION_HAS_RULES:
            return true;
        case FEATURE_GRADE_HAS_GRADE:
            return false;
        case FEATURE_MOD_PURPOSE:
            return MOD_PURPOSE_CONTENT;
        default:
            return null;
    }
}

/**
 * Build the source adapter for a gallery, or null for uploaded maps.
 *
 * @param stdClass $gallery The gallery instance record.
 * @return \mod_vimigallery\source\single_item_source|null The adapter, or null.
 */
function vimigallery_make_source($gallery) {
    switch ($gallery->sourcetype) {
        case 'datafield':
            return new \mod_vimigallery\source\datafield_source(
                (int) $gallery->sourcecmid,
                (int) $gallery->sourcefieldid
            );
        case 'qtype':
            return new \mod_vimigallery\source\qtype_source(
                (int) $gallery->sourcecmid,
                $gallery->sourcemode
            );
        case 'vimipad':
            return new \mod_vimigallery\source\vimipad_source(
                (int) $gallery->sourcecmid,
                $gallery->sourcemode
            );

        default:
            return null;
    }
}

/**
 * What can be emptied when a course is reset.
 *
 * @param MoodleQuickForm $mform The reset form.
 * @return void
 */
function vimigallery_reset_course_form_definition($mform): void {
    $mform->addElement('header', 'vimigalleryheader', get_string('modulenameplural', 'mod_vimigallery'));
    foreach (['comments', 'copies'] as $what) {
        $mform->addElement('advcheckbox', "reset_vimigallery_$what", get_string("reset:$what", 'mod_vimigallery'));
    }
}

/**
 * What is ticked in the reset form at first.
 *
 * @param stdClass $course The course.
 * @return int[]
 */
function vimigallery_reset_course_form_defaults($course): array {
    return ['reset_vimigallery_comments' => 1, 'reset_vimigallery_copies' => 1];
}

/**
 * Empty the galleries of a course.
 *
 * @param stdClass $data What the reset form asks for.
 * @return array[] What was done.
 */
function vimigallery_reset_userdata($data): array {
    return \mod_vimigallery\local\course_reset::run($data);
}

/**
 * Keep the settings of a gallery within what its form offers.
 *
 * A backup is a file that anybody can have written, and web services send what they
 * like. A value that the form does not have is replaced by its first one.
 *
 * @param stdClass $data The settings, changed in place. Nothing is added.
 * @return void
 */
function vimigallery_clean_settings(stdClass $data): void {
    $choices = [
        'sourcetype' => ['upload', 'datafield', 'qtype', 'vimipad'],
        'sourcemode' => ['reference', 'submissions', 'working'],
        'freshness' => ['live', 'static', 'snapshot'],
        'displaymode' => ['page', 'course'],
        'showtabs' => [0, 1],
        'showauthors' => [0, 1],
        'allowcomments' => [0, 1],
        'enablecompare' => [0, 1],
    ];
    foreach ($choices as $name => $values) {
        if (isset($data->$name) && !in_array((string) $data->$name, array_map('strval', $values), true)) {
            $data->$name = $values[0];
        }
    }
    if (isset($data->completioncommentsmin)) {
        $data->completioncommentsmin = max(0, (int) $data->completioncommentsmin);
    }
}

/**
 * Resolve the chosen source selection into the stored source columns.
 *
 * @param stdClass $data The form data (modified in place).
 * @return void
 */
function vimigallery_prepare_source_fields($data) {
    vimigallery_clean_settings($data);
    $data->sourcetype = empty($data->sourcetype) ? 'upload' : $data->sourcetype;
    $data->freshness = empty($data->freshness) ? 'live' : $data->freshness;
    $data->sourcemode = empty($data->sourcemode) ? 'reference' : $data->sourcemode;
    // Only a ViMi Pad activity has a working state. The form says so; data from
    // elsewhere falls back to the default instead of selecting nothing sensible.
    if ($data->sourcemode === 'working' && $data->sourcetype !== 'vimipad') {
        $data->sourcemode = 'reference';
    }

    vimigallery_decode_source_selection($data);
    vimigallery_validate_source_selection($data);
}

/**
 * Turn the form's per-type source selector into sourcecmid/sourcefieldid.
 *
 * @param object $data The submitted module data.
 * @return void
 */
function vimigallery_decode_source_selection($data) {
    $data->sourcecmid = 0;
    $data->sourcefieldid = 0;

    $selectors = [
        'datafield' => 'datafieldsource',
        'qtype' => 'qtypesource',
        'vimipad' => 'vimipadsource',
    ];
    $field = $selectors[$data->sourcetype] ?? null;
    if ($field === null || empty($data->$field)) {
        return;
    }

    if ($data->sourcetype !== 'datafield') {
        $data->sourcecmid = (int) $data->$field;
        return;
    }

    // The database selector carries "cmid:fieldid".
    $parts = explode(':', $data->$field);
    if (count($parts) === 2) {
        $data->sourcecmid = (int) $parts[0];
        $data->sourcefieldid = (int) $parts[1];
    }
}

/**
 * Verify that a chosen source really is a source this gallery may use.
 *
 * The form only offers activities from the gallery's own course, but the posted
 * ids are just numbers and can be swapped for any other course module. Without
 * this check a teacher with access to two courses could materialise content from
 * course B into a gallery in course A, contrary to the same-course contract the
 * UI states. Anything that does not check out falls back to an upload gallery
 * rather than silently pointing somewhere unintended.
 *
 * @param object $data The submitted module data (already carrying sourcecmid).
 * @return void
 */
function vimigallery_validate_source_selection($data) {
    if ($data->sourcetype === 'upload' || empty($data->sourcecmid)) {
        return;
    }

    if (!vimigallery_source_selection_is_valid($data)) {
        $data->sourcetype = 'upload';
        $data->sourcecmid = 0;
        $data->sourcefieldid = 0;
    }
}

/**
 * Whether the chosen source module (and field) checks out for this gallery.
 *
 * @param object $data The submitted module data.
 * @return bool True when the selection may be used.
 */
function vimigallery_source_selection_is_valid($data) {
    global $DB;

    $expected = [
        'datafield' => 'data',
        'qtype' => 'quiz',
        'vimipad' => 'vimipad',
    ];
    if (!isset($expected[$data->sourcetype])) {
        return false;
    }

    $cm = get_coursemodule_from_id($expected[$data->sourcetype], (int) $data->sourcecmid, 0, false, IGNORE_MISSING);
    if (!$cm || (int) $cm->course !== (int) $data->course) {
        return false;
    }
    if ($data->sourcetype !== 'datafield') {
        return true;
    }

    // The field must belong to this database activity and be a ViMi Pad field.
    $field = $DB->get_record('data_fields', ['id' => (int) $data->sourcefieldid], 'id, dataid, type');
    return $field && (int) $field->dataid === (int) $cm->instance && $field->type === 'vimipad';
}

/**
 * Add a new gallery instance.
 *
 * @param stdClass $data The form data.
 * @param mod_vimigallery_mod_form|null $mform The form.
 * @return int The new instance id.
 */
function vimigallery_add_instance($data, $mform = null) {
    global $DB;

    vimigallery_prepare_source_fields($data);
    $data->timemodified = time();
    $data->id = $DB->insert_record('vimigallery', $data);

    $context = context_module::instance($data->coursemodule);
    vimigallery_save_source_files($data, $context);
    vimigallery_rebuild_items($data->id, $context);

    return $data->id;
}

/**
 * Update an existing gallery instance.
 *
 * Settings, files and maps change together or not at all. A source that cannot be read
 * leaves the gallery as it was, not with new settings and old maps.
 *
 * @param stdClass $data The form data.
 * @param mod_vimigallery_mod_form|null $mform The form.
 * @return bool Always true.
 */
function vimigallery_update_instance($data, $mform = null) {
    global $DB;

    vimigallery_prepare_source_fields($data);
    $data->id = $data->instance;
    $data->timemodified = time();
    $context = context_module::instance($data->coursemodule);
    vimigallery_exclusively((int) $data->id, static function () use ($DB, $data, $context): void {
        $origin = 'id, sourcetype, sourcecmid, sourcefieldid, sourcemode';
        $before = $DB->get_record('vimigallery', ['id' => $data->id], $origin, MUST_EXIST);
        $DB->update_record('vimigallery', $data);
        $after = $DB->get_record('vimigallery', ['id' => $data->id], $origin, MUST_EXIST);

        vimigallery_save_source_files($data, $context);
        vimigallery_write_items((int) $data->id, $context, $before != $after);
    });

    return true;
}

/**
 * Delete a gallery instance and its items.
 *
 * @param int $id The instance id.
 * @return bool Always true.
 */
function vimigallery_delete_instance($id) {
    global $DB;

    if (!$DB->record_exists('vimigallery', ['id' => $id])) {
        return true;
    }
    // Children first, so a database that enforces the foreign keys does not
    // refuse the delete and no orphaned comments can survive the gallery.
    $DB->delete_records('vimigallery_comment', ['galleryid' => $id]);
    $itemids = $DB->get_fieldset_select('vimigallery_item', 'id', 'galleryid = ?', [$id]);
    if (!empty($itemids)) {
        [$insql, $inparams] = $DB->get_in_or_equal($itemids);
        $DB->delete_records_select('vimigallery_item_user', "itemid $insql", $inparams);
    }
    $DB->delete_records('vimigallery_item', ['galleryid' => $id]);
    $DB->delete_records('vimigallery', ['id' => $id]);

    return true;
}

/**
 * Persist the uploaded source files (JSON maps) into the module file area.
 *
 * @param stdClass $data The form data (carries the draft item id in vimijson).
 * @param context_module $context The module context.
 * @return void
 */
function vimigallery_save_source_files($data, context_module $context) {
    if (empty($data->vimijson)) {
        return;
    }
    file_save_draft_area_files(
        $data->vimijson,
        $context->id,
        'mod_vimigallery',
        'source',
        0,
        ['subdirs' => 0, 'maxfiles' => 200, 'accepted_types' => ['.json']]
    );
}

/**
 * Do something to the maps of a gallery that nobody else may do at the same time.
 *
 * All of it happens or nothing. Whoever comes second waits, and then finds what the
 * first one has made of the gallery.
 *
 * @param int $galleryid The gallery instance id.
 * @param callable $work What to do.
 * @return mixed What the work returns.
 * @throws moodle_exception If somebody else is still at it after ten seconds.
 */
function vimigallery_exclusively(int $galleryid, callable $work): mixed {
    global $DB;

    $lock = \core\lock\lock_config::get_lock_factory('mod_vimigallery_items')->get_lock((string) $galleryid, 10);
    if (!$lock) {
        // With its full name: an exception takes 'moodle' for the component of error messages.
        throw new moodle_exception('locktimeout', 'core_moodle');
    }
    try {
        $transaction = $DB->start_delegated_transaction();
        try {
            $result = $work();
            $transaction->allow_commit();
            return $result;
        } catch (\Throwable $e) {
            if (!$transaction->is_disposed()) {
                $transaction->rollback($e);
            }
            throw $e;
        }
    } finally {
        $lock->release();
    }
}

/**
 * Bring the stored maps of a gallery up to date with their source.
 *
 * Maps are recognised by the identity of their origin, never by their content or
 * position. A map that is known stays the same item: with its comments, its place and
 * whether it is shown. New maps go to the end. A map leaves the gallery only if the
 * source says that it is gone; see {@see \mod_vimigallery\source\source_interface::withheld()}.
 *
 * @param int $galleryid The gallery instance id.
 * @param context_module $context The gallery context.
 * @return int How many maps were kept without being updated.
 */
function vimigallery_rebuild_items($galleryid, context_module $context): int {
    return vimigallery_exclusively(
        (int) $galleryid,
        static fn(): int => vimigallery_write_items((int) $galleryid, $context, false)
    );
}

/**
 * The work of {@see vimigallery_rebuild_items()}, inside the lock and transaction.
 *
 * @param int $galleryid The gallery instance id.
 * @param context_module $context The gallery context.
 * @param bool $newsource Whether the gallery shows something else from now on. Nothing is kept then.
 * @return int How many maps were kept without being updated.
 */
function vimigallery_write_items(int $galleryid, context_module $context, bool $newsource): int {
    global $DB, $USER;

    $gallery = $DB->get_record('vimigallery', ['id' => $galleryid], '*', MUST_EXIST);
    $entries = vimigallery_collect_entries($gallery, $context);

    $known = [];
    $gone = [];
    foreach ($DB->get_records('vimigallery_item', ['galleryid' => $galleryid], 'sortorder, id', 'id, sourcekey') as $item) {
        $key = (string) $item->sourcekey;
        if ($newsource || $key === '' || isset($known[$key])) {
            $gone[] = $item->id;
        } else {
            $known[$key] = $item->id;
        }
    }
    $missing = array_map('strval', array_diff(array_keys($known), array_column($entries, 'sourcekey')));
    $source = $gallery->freshness === 'live' ? null : vimigallery_make_source($gallery);
    $kept = $source === null || $missing === [] ? [] : $source->withheld($missing, (int) $USER->id);
    if ($gallery->sourcetype === 'upload') {
        // A file that cannot be read any more is no reason to throw away what people
        // have written about the map it used to hold.
        $kept = array_values(array_intersect($missing, vimigallery_upload_keys(vimigallery_rejected_uploads($context))));
    }
    foreach (array_diff($missing, $kept) as $key) {
        $gone[] = $known[$key];
        unset($known[$key]);
    }

    \mod_vimigallery\local\course_reset::delete_items($gone);
    $place = 0;
    foreach ($known as $itemid) {
        $DB->set_field('vimigallery_item', 'sortorder', $place++, ['id' => $itemid]);
    }
    foreach ($entries as $entry) {
        $record = (object) [
            'sourcetype' => $entry['sourcetype'],
            'profile' => $entry['profile'],
            'mapjson' => $entry['mapjson'],
            'authorname' => $entry['authorname'],
            'contenthash' => sha1($entry['mapjson']),
            'sourceuserid' => $entry['sourceuserid'] ?? null,
            'questionslot' => $entry['questionslot'] ?? null,
            'questionversion' => $entry['questionversion'] ?? null,
            'learnerwork' => (int) $entry['learnerwork'],
        ];
        $itemid = $known[$entry['sourcekey']] ?? null;
        if ($itemid !== null) {
            $record->id = $itemid;
            $DB->update_record('vimigallery_item', $record);
            $DB->delete_records('vimigallery_item_user', ['itemid' => $itemid]);
        } else {
            $record->galleryid = $galleryid;
            $record->sortorder = $place++;
            $record->visible = 1;
            $record->sourcekey = $entry['sourcekey'];
            $record->timecreated = time();
            $itemid = $DB->insert_record('vimigallery_item', $record);
        }
        foreach ($entry['contributors'] ?? [] as $contributor) {
            $DB->insert_record('vimigallery_item_user', (object) ['itemid' => $itemid, 'userid' => (int) $contributor]);
        }
    }
    return count($kept);
}

/**
 * Collect the map entries a rebuild should materialise, without touching the
 * database. Activity sources are read through their adapter (live galleries
 * keep nothing); an upload gallery reads its stored JSON files, each validated
 * against the public ViMi Pad map policy.
 *
 * @param stdClass $gallery The gallery instance.
 * @param context_module $context The gallery context.
 * @return array The entries to insert.
 */
function vimigallery_collect_entries($gallery, context_module $context) {
    $entries = [];
    $source = vimigallery_make_source($gallery);
    if ($source !== null) {
        // Model solutions are the teacher's. All else in an activity is made by learners.
        $learnerwork = $gallery->sourcemode !== 'reference' || !in_array($gallery->sourcetype, ['vimipad', 'qtype'], true);
        // Activity sources: materialise for static/snapshot; live keeps no items.
        if ($gallery->freshness !== 'live') {
            // All maps at once, but only for a teacher who has just asked for copies.
            raise_memory_limit(MEMORY_HUGE);
            foreach ($source->get_items() as $sourceitem) {
                // Of a damaged map there is nothing to copy. A copy from before is kept, see withheld().
                if (!empty($sourceitem->damaged)) {
                    continue;
                }
                $entries[] = [
                    'sourcetype' => $gallery->sourcetype,
                    'profile' => $sourceitem->profile,
                    'mapjson' => $sourceitem->mapjson,
                    'authorname' => $sourceitem->authorname,
                    'sourceuserid' => $sourceitem->sourceuserid ?? null,
                    'questionslot' => $sourceitem->questionslot ?? null,
                    'questionversion' => $sourceitem->questionversion ?? null,
                    // The source item id is already a stable origin identity
                    // (attempt+slot, snapshot, record), so it doubles as the key
                    // that carries comments across a rebuild.
                    'sourcekey' => (string) $sourceitem->id,
                    'contributors' => $sourceitem->contributors ?? [],
                    'learnerwork' => $learnerwork,
                ];
            }
        }
    } else {
        $entries = vimigallery_upload_entries($context);
    }
    return $entries;
}

/**
 * Read the gallery's uploaded JSON files as map entries.
 *
 * Uploads are teacher-supplied but still arbitrary input, so each file is
 * bounded in size and validated against the public ViMi Pad map policy before it
 * is materialised and later handed to the editor or the scorer.
 *
 * @param context_module $context The gallery context.
 * @return array The entries to insert.
 */
function vimigallery_upload_entries(context_module $context) {
    $entries = [];
    // Upload source (default): one frozen item per stored JSON file.
    foreach (vimigallery_uploads($context) as $file) {
        if (!vimigallery_is_map_file($file)) {
            continue;
        }
        $content = $file->get_content();
        $decoded = json_decode($content, true);
        $profile = isset($decoded['profile']) && is_string($decoded['profile'])
            ? $decoded['profile'] : 'conceptmap';
        $author = isset($decoded['author']) && is_string($decoded['author'])
            ? $decoded['author'] : '';
        $entries[] = [
            'sourcetype' => 'upload',
            'profile' => core_text::substr($profile, 0, 40),
            'mapjson' => $content,
            'authorname' => core_text::substr($author, 0, 255),
            'sourceuserid' => null,
            // An uploaded file keeps its identity through its stored name, so a
            // comment stays with the same file across a rebuild even when two
            // uploads happen to hold identical maps.
            'sourcekey' => vimigallery_upload_keys([$file->get_filename()])[0],
            'learnerwork' => false,
        ];
    }

    return $entries;
}

/**
 * The files uploaded to a gallery.
 *
 * @param context_module $context The gallery context.
 * @return stored_file[] The files by name.
 */
function vimigallery_uploads(context_module $context): array {
    return get_file_storage()->get_area_files($context->id, 'mod_vimigallery', 'source', 0, 'filename', false);
}

/**
 * Whether a file holds a map that a gallery can show.
 *
 * Uploads are teacher-supplied but still arbitrary input. They must satisfy the public
 * ViMi Pad map policy before they are stored as maps and later handed to the editor or
 * the scorer. The size comes first, so that a huge file is not even read.
 *
 * @param stored_file $file The file.
 * @return bool
 */
function vimigallery_is_map_file(stored_file $file): bool {
    return $file->get_filesize() <= \mod_vimipad\api\value::MAX_BYTES
        && \mod_vimipad\api\value::is_valid($file->get_content());
}

/**
 * The names of the uploaded files that hold no map and are therefore not shown.
 *
 * The form refuses such files. They can still come from a restore, or from a time when
 * the rules were others.
 *
 * @param context_module $context The gallery context.
 * @return string[] The names.
 */
function vimigallery_rejected_uploads(context_module $context): array {
    $rejected = array_filter(
        vimigallery_uploads($context),
        static fn(stored_file $file): bool => !vimigallery_is_map_file($file)
    );
    return array_values(array_map(static fn(stored_file $file): string => $file->get_filename(), $rejected));
}

/**
 * The identities of the maps from files with these names.
 *
 * @param string[] $filenames The names.
 * @return string[] The keys, in the same order.
 */
function vimigallery_upload_keys(array $filenames): array {
    return array_map(static fn(string $name): string => 'upload:' . $name, $filenames);
}

/**
 * List the ViMi Pad database fields available as gallery sources in a course.
 *
 * @param int $courseid The course id.
 * @return array Map of "cmid:fieldid" => "Database name: Field name".
 */
function vimigallery_list_datafield_sources($courseid) {
    global $DB;

    $options = [];
    $modinfo = get_fast_modinfo($courseid);
    foreach ($modinfo->get_instances_of('data') as $cm) {
        $fields = $DB->get_records('data_fields', ['dataid' => $cm->instance, 'type' => 'vimipad'], 'name ASC');
        foreach ($fields as $field) {
            $key = $cm->id . ':' . $field->id;
            $options[$key] = format_string($cm->name) . ': ' . format_string($field->name);
        }
    }
    return $options;
}

/**
 * List the Quiz activities available as gallery sources in a course.
 *
 * @param int $courseid The course id.
 * @return array Map of cmid => quiz name.
 */
function vimigallery_list_quiz_sources($courseid) {
    $options = [];
    $modinfo = get_fast_modinfo($courseid);
    foreach ($modinfo->get_instances_of('quiz') as $cm) {
        $options[$cm->id] = format_string($cm->name);
    }
    return $options;
}

/**
 * List the ViMi Pad activities available as gallery sources in a course.
 *
 * @param int $courseid The course id.
 * @return array Map of cmid => activity name.
 */
function vimigallery_list_vimipad_sources($courseid) {
    $options = [];
    $modinfo = get_fast_modinfo($courseid);
    foreach ($modinfo->get_instances_of('vimipad') as $cm) {
        $options[$cm->id] = format_string($cm->name);
    }
    return $options;
}

/**
 * Course-module info: name, description content and the display mode.
 *
 * @param stdClass $coursemodule The course module record.
 * @return cached_cm_info|null The cached info, or null when missing.
 */
function vimigallery_get_coursemodule_info($coursemodule) {
    global $DB;

    $gallery = $DB->get_record(
        'vimigallery',
        ['id' => $coursemodule->instance],
        'id, name, intro, introformat, displaymode, completioncommentsmin',
        MUST_EXIST
    );

    $info = new cached_cm_info();
    $info->name = $gallery->name;
    // Carry the display mode so cm_info_view can decide without another query.
    $info->customdata = ['displaymode' => $gallery->displaymode];

    if ($coursemodule->completion == COMPLETION_TRACKING_AUTOMATIC) {
        $info->customdata['customcompletionrules']['completioncommentsmin'] =
            (int) $gallery->completioncommentsmin;
    }

    if ($coursemodule->showdescription) {
        $info->content = format_module_intro('vimigallery', $gallery, $coursemodule->id, false);
    }

    return $info;
}

/**
 * Drop the activity link when the gallery is embedded in the course page.
 *
 * @param cm_info $cm The course module.
 * @return void
 */
function vimigallery_cm_info_dynamic(cm_info $cm) {
    // The course cache has the mode, so a course page with many galleries asks nothing.
    if (vimigallery_display_mode($cm) !== 'course') {
        return;
    }

    // The set_no_view_link() call may only happen before the course module reaches
    // its dynamic state, i.e. from _cm_info_dynamic and never from _cm_info_view.
    // Calling it there raises "Cannot set this data from _cm_info_view", which
    // aborts rendering of the whole course page, not just this activity.
    $cm->set_no_view_link();
}

/**
 * Embed the album into the course page when the activity is shown inline.
 *
 * @param cm_info $cm The course module.
 * @return void
 */
function vimigallery_cm_info_view(cm_info $cm) {
    global $PAGE, $USER;

    if (vimigallery_display_mode($cm) !== 'course') {
        return;
    }
    // Moodle also asks for activities it only announces on the course page, with the reason why
    // they are not available. The maps, names and comments are for those who may open the
    // gallery. They are read with the rights of the current user, so for nobody else.
    if (
        (int) $cm->get_modinfo()->get_user_id() !== (int) $USER->id
        || !$cm->uservisible
        || !has_capability('mod/vimigallery:view', $cm->context)
    ) {
        return;
    }

    $output = new \mod_vimigallery\output\gallery($cm);
    $html = $PAGE->get_renderer('mod_vimigallery')->render($output);
    $cm->set_content($html, true);
}

/**
 * Read the configured display mode from the course module's cached custom data.
 *
 * @param cm_info $cm The course module.
 * @return string Either 'course' or 'page'.
 */
function vimigallery_display_mode(cm_info $cm): string {
    // By its method, because the property cannot be read while Moodle builds the module.
    $customdata = $cm->get_custom_data();
    return is_array($customdata) && isset($customdata['displaymode'])
        ? (string) $customdata['displaymode'] : 'page';
}
