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
 * Restore structure step for mod_vimigallery.
 *
 * @package    mod_vimigallery
 * @copyright  2026 Ralf Erlebach
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

/**
 * Define the gallery structure for restore.
 */
class restore_vimigallery_activity_structure_step extends restore_activity_structure_step {
    /**
     * Define the restore path elements.
     *
     * @return array The restore paths, wrapped for the activity.
     */
    protected function define_structure() {
        $paths = [];
        $paths[] = new restore_path_element('vimigallery', '/activity/vimigallery');
        $paths[] = new restore_path_element('vimigallery_item', '/activity/vimigallery/items/item');
        if ($this->get_setting_value('userinfo')) {
            $paths[] = new restore_path_element(
                'vimigallery_item_user',
                '/activity/vimigallery/items/item/contributors/contributor'
            );
            $paths[] = new restore_path_element(
                'vimigallery_comment',
                '/activity/vimigallery/items/item/comments/comment'
            );
        }
        return $this->prepare_activity_structure($paths);
    }

    /**
     * Restore a gallery instance.
     *
     * @param array $data The instance data.
     * @return void
     */
    protected function process_vimigallery($data) {
        global $DB;
        $data = (object) $data;
        $data->course = $this->get_courseid();
        $data->timemodified = time();
        vimigallery_clean_settings($data);
        $newid = $DB->insert_record('vimigallery', $data);
        $this->apply_activity_instance($newid);
    }

    /**
     * Restore one gallery item.
     *
     * @param array $data The item data.
     * @return void
     */
    protected function process_vimigallery_item($data) {
        global $CFG, $DB;
        $data = (object) $data;
        $oldid = $data->id;
        $data->galleryid = $this->get_new_parentid('vimigallery');
        if (!isset($data->learnerwork)) {
            // A backup from before build 2026122701 does not say whose work it is.
            require_once($CFG->dirroot . '/mod/vimigallery/db/upgradelib.php');
            $mode = (string) $DB->get_field('vimigallery', 'sourcemode', ['id' => $data->galleryid]);
            $data->learnerwork = vimigallery_is_learnerwork($data, $mode);
        }
        $data->learnerwork = (int) (bool) $data->learnerwork;
        if (!empty($data->sourceuserid)) {
            $data->sourceuserid = $this->get_mappingid('user', $data->sourceuserid) ?: null;
        }
        $newid = $DB->insert_record('vimigallery_item', $data);
        $this->set_mapping('vimigallery_item', $oldid, $newid);
    }

    /**
     * Restore one contributor to a map that is joint work.
     *
     * @param array $data The contributor data.
     * @return void
     */
    protected function process_vimigallery_item_user($data) {
        global $DB;
        $data = (object) $data;
        $data->itemid = $this->get_new_parentid('vimigallery_item');
        // Somebody has contributed, whether we know them here or not.
        $DB->set_field('vimigallery_item', 'learnerwork', 1, ['id' => $data->itemid]);
        $userid = $this->get_mappingid('user', $data->userid);
        if (!$userid) {
            return;
        }
        $data->userid = $userid;
        unset($data->id);
        $DB->insert_record('vimigallery_item_user', $data);
    }

    /**
     * Restore one comment on a map.
     *
     * @param array $data The comment data.
     * @return void
     */
    protected function process_vimigallery_comment($data) {
        global $DB;
        $data = (object) $data;
        $data->itemid = $this->get_new_parentid('vimigallery_item');
        $data->galleryid = $this->get_new_parentid('vimigallery');
        $data->userid = $this->get_mappingid('user', $data->userid);
        $DB->insert_record('vimigallery_comment', $data);
    }

    /**
     * Re-attach the module's files after restore.
     *
     * @return void
     */
    protected function after_execute() {
        $this->add_related_files('mod_vimigallery', 'intro', null);
        $this->add_related_files('mod_vimigallery', 'source', null);
    }

    /**
     * Remap the gallery's source activity once every module in the backup has
     * been restored.
     *
     * sourcecmid and sourcefieldid are ids of *another* activity, so they are
     * meaningless in the target site: left untouched they would point at a
     * missing module or, worse, at whatever unrelated module happens to carry
     * the same numeric id. The mappings only exist after all modules are in
     * place, which is why this runs in after_restore rather than while
     * processing the record. A source that did not travel with the backup is
     * cleared, turning the gallery into an empty upload gallery instead of a
     * gallery silently pointing somewhere wrong.
     *
     * @return void
     */
    protected function after_restore() {
        global $DB;

        $gallery = $DB->get_record('vimigallery', ['id' => $this->task->get_activityid()]);
        if ($gallery) {
            $this->remap_keys((int) $gallery->id);
        }
        if (!$gallery || empty($gallery->sourcecmid) || $gallery->sourcetype === 'upload') {
            return;
        }

        $newcmid = $this->get_mappingid('course_module', $gallery->sourcecmid);
        if (!$newcmid) {
            $DB->update_record('vimigallery', (object) [
                'id' => $gallery->id,
                'sourcetype' => 'upload',
                'sourcecmid' => 0,
                'sourcefieldid' => 0,
            ]);
            return;
        }

        $update = (object) ['id' => $gallery->id, 'sourcecmid' => $newcmid];
        if ($gallery->sourcetype === 'datafield' && !empty($gallery->sourcefieldid)) {
            $newfieldid = $this->get_mappingid('data_field', $gallery->sourcefieldid);
            if (!$newfieldid) {
                $update->sourcetype = 'upload';
                $update->sourcecmid = 0;
                $update->sourcefieldid = 0;
            } else {
                $update->sourcefieldid = $newfieldid;
            }
        }
        $DB->update_record('vimigallery', $update);
    }

    /**
     * Point the stored maps at the restored originals they came from.
     *
     * An id of the old site must not stay: here it could belong to anybody's map. For a
     * working state the key even decides who may look at the copy. A copy whose original
     * was not restored gets a key that no map has. It keeps its comments until the
     * gallery is refreshed, and a working state is shown to nobody.
     *
     * @param int $galleryid The restored gallery.
     * @return void
     */
    private function remap_keys(int $galleryid): void {
        global $DB;

        $origins = [
            'vpw' => 'vimipad_workspace', 'vp' => 'vimipad_snapshot', 'df' => 'data_record',
            'qe' => 'question_bank_entry', 'qa' => 'quiz_attempt',
        ];
        foreach ($DB->get_records('vimigallery_item', ['galleryid' => $galleryid], '', 'id, sourcekey') as $item) {
            if (!preg_match('/^(vpw|vp|df|qe|qt|qa)(\d+)(_\d+)?$/', (string) $item->sourcekey, $match)) {
                continue;
            }
            $kind = $match[1];
            $oldid = (int) $match[2];
            if ($kind === 'qt') {
                // Backups from before build 2026122401 name the version of the question.
                $questionid = (int) $this->get_mappingid('question', $oldid, 0);
                $newid = (int) $DB->get_field('question_versions', 'questionbankentryid', ['questionid' => $questionid]);
                $kind = 'qe';
            } else {
                $newid = (int) $this->get_mappingid($origins[$kind], $oldid, 0);
            }
            $DB->set_field('vimigallery_item', 'sourcekey', $kind . $newid . ($match[3] ?? ''), ['id' => $item->id]);
        }
    }
}
