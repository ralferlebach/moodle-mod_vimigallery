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

namespace mod_vimigallery\output;

use cm_info;
use mod_vimigallery\source\qtype_source;
use mod_vimigallery\source\single_item_source;
use mod_vimigallery\source\source_interface;
use mod_vimigallery\source\vimipad_source;
use renderable;

/**
 * Renderable for one gallery: its settings and the maps it shows.
 *
 * @package    mod_vimigallery
 * @copyright  2026 Ralf Erlebach
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class gallery implements renderable {
    /** @var cm_info The course module. */
    public cm_info $cm;

    /** @var \stdClass The gallery instance record. */
    public \stdClass $instance;

    /** @var bool Whether the last reading left out maps because there are too many. */
    private bool $limited = false;

    /** @var array[] For each user id, the working maps they may see, as key => anything. */
    private array $workingkeys = [];

    /**
     * Constructor.
     *
     * @param cm_info $cm The course module.
     */
    public function __construct(cm_info $cm) {
        global $DB;
        $this->cm = $cm;
        $this->instance = $DB->get_record('vimigallery', ['id' => $cm->instance], '*', MUST_EXIST);
    }

    /**
     * The source to read at every view, if this gallery has one.
     *
     * Uploads and materialised (static/snapshot) sources come from the stored items.
     *
     * @return single_item_source|null The source, or null for stored items.
     */
    private function live_source(): ?single_item_source {
        global $CFG;

        require_once($CFG->dirroot . '/mod/vimigallery/lib.php');
        return $this->instance->freshness === 'live' ? vimigallery_make_source($this->instance) : null;
    }

    /**
     * The visible items in display order.
     *
     * A live source is read fresh, per viewer, honouring the rules of its activity.
     *
     * @return \stdClass[] The item records.
     */
    public function get_items(): array {
        $source = $this->live_source();
        $items = $source !== null ? $source->get_items() : $this->stored_items();
        return array_map([$this, 'presentable'], $items);
    }

    /**
     * An item as this gallery shows it: without its author if names are switched off.
     *
     * Every way to an item ends here, so no page or web service has to remember the
     * setting. An uploaded map may name its author in the file as well. This is about the
     * line with the name, not about anonymity: what people wrote into a map stays.
     *
     * @param \stdClass $item The item.
     * @return \stdClass The item.
     */
    private function presentable(\stdClass $item): \stdClass {
        if ($this->show_authors()) {
            return $item;
        }
        $item->authorname = '';
        // Decoded, not searched as text: JSON has more than one way to write a name.
        $map = json_decode((string) ($item->mapjson ?? ''));
        if ($map instanceof \stdClass && property_exists($map, 'author')) {
            unset($map->author);
            $item->mapjson = json_encode($map);
        }
        return $item;
    }

    /**
     * The visible items for a page that shows the first map and fetches the others
     * when somebody turns to them. An item without its map has an empty mapjson.
     *
     * @return \stdClass[] The item records.
     */
    public function get_outline(): array {
        return array_map([$this, 'presentable'], $this->live_source()?->get_outline() ?? $this->stored_items(1));
    }

    /**
     * The stored items this viewer may open, in the order of the gallery.
     *
     * A page never shows more than {@see source_interface::MAX_ITEMS} maps. Copies are
     * kept while their originals exist, so over time a gallery can hold more.
     *
     * @param int|null $complete How many items need their map, or null for all. The others get an empty mapjson.
     * @return \stdClass[] The item records.
     */
    private function stored_items(?int $complete = null): array {
        global $DB;

        // The database leaves out what may_open() would refuse, or the limit would count that as well.
        [$select, $params] = $this->openable();
        $items = $DB->get_records_select(
            'vimigallery_item',
            "galleryid = ? AND visible = 1 AND $select",
            [$this->instance->id, ...$params],
            'sortorder ASC, id ASC',
            'id, galleryid, sortorder, profile, authorname, sourcekey, questionslot, questionversion',
            0,
            source_interface::MAX_ITEMS + 1
        );
        $items = array_values(array_filter($items, fn(\stdClass $item): bool => $this->may_open($item)));
        $this->limited = count($items) > source_interface::MAX_ITEMS;
        $items = array_slice($items, 0, source_interface::MAX_ITEMS);

        $ids = array_column(array_slice($items, 0, $complete), 'id');
        $maps = $ids === [] ? [] : $DB->get_records_list('vimigallery_item', 'id', $ids, '', 'id, mapjson');
        foreach ($items as $item) {
            $item->mapjson = (string) ($maps[$item->id]->mapjson ?? '');
        }
        return $items;
    }

    /**
     * The condition for the stored maps that the current user may open, see {@see gallery::may_open()}.
     *
     * @return array{0: string, 1: array} SQL about the table of the maps, and its parameters.
     */
    private function openable(): array {
        global $DB, $USER;

        if (!$this->shows_working_state()) {
            $working = $DB->sql_like('sourcekey', '?', true, true, true);
            return ["(sourcekey IS NULL OR $working)", [vimipad_source::WORKING_KEY . '%']];
        }
        $keys = array_keys($this->working_keys((int) $USER->id));
        [$insql, $params] = $DB->get_in_or_equal($keys, SQL_PARAMS_QM, 'param', true, '');
        return ["sourcekey $insql", $params];
    }

    /**
     * Whether the last reading left out maps because a page takes only so many.
     *
     * @return bool
     */
    public function is_limited(): bool {
        return $this->limited;
    }

    /**
     * Whether a user may open a stored map.
     *
     * Uploaded maps, model solutions and submissions were put on show by whoever
     * set up the gallery. A copy of a working state is different: nobody handed it
     * in, so it stays under the rules of its ViMi Pad activity, as they are now.
     * If the activity or the map is gone, nobody can be asked and nothing is shown.
     *
     * @param \stdClass $item The stored item.
     * @param int|null $userid The user, or null for the current user.
     * @return bool
     */
    public function may_open(\stdClass $item, ?int $userid = null): bool {
        global $USER;

        if (!$this->shows_working_state() && !vimipad_source::is_working_key($item->sourcekey)) {
            return true;
        }
        return isset($this->working_keys($userid ?? (int) $USER->id)[(string) $item->sourcekey]);
    }

    /**
     * The working maps that a user may see now.
     *
     * @param int $userid The user.
     * @return array As key => anything.
     */
    private function working_keys(int $userid): array {
        global $CFG;

        if (!isset($this->workingkeys[$userid])) {
            require_once($CFG->dirroot . '/mod/vimigallery/lib.php');
            $source = $this->shows_working_state() ? vimigallery_make_source($this->instance) : null;
            $this->workingkeys[$userid] = $source instanceof vimipad_source
                ? array_flip($source->viewable_working_keys($userid)) : [];
        }
        return $this->workingkeys[$userid];
    }

    /**
     * One visible stored map by its number, without the map itself.
     *
     * Comments belong to these. What is read live from a source has none.
     *
     * @param int $itemid The number.
     * @param int|null $userid The viewer, or null for the current user.
     * @return \stdClass|null The item, or null if this viewer cannot see it.
     */
    public function get_stored(int $itemid, ?int $userid = null): ?\stdClass {
        global $DB;

        $item = $DB->get_record(
            'vimigallery_item',
            ['id' => $itemid, 'galleryid' => $this->instance->id, 'visible' => 1],
            'id, authorname, sourcekey, questionslot, questionversion'
        );
        return $item && $this->may_open($item, $userid) ? $this->presentable($item) : null;
    }

    /**
     * One visible item by its id.
     *
     * @param string $itemid The item id.
     * @return \stdClass|null The item, or null if this viewer cannot see it.
     */
    public function get_item(string $itemid): ?\stdClass {
        $item = $this->find_item($itemid);
        return $item === null ? null : $this->presentable($item);
    }

    /**
     * One visible item by its id, with everything known about it.
     *
     * @param string $itemid The item id.
     * @return \stdClass|null The item, or null if this viewer cannot see it.
     */
    private function find_item(string $itemid): ?\stdClass {
        global $DB;

        $source = $this->live_source();
        if ($source !== null) {
            return $source->get_item($itemid);
        }
        // No more digits than a number in the database can have.
        $item = preg_match('/^\d{1,18}$/D', $itemid) ? $DB->get_record('vimigallery_item', [
            'id' => $itemid, 'galleryid' => $this->instance->id, 'visible' => 1,
        ]) : false;
        return $item && $this->may_open($item) ? $item : null;
    }

    /**
     * The model solutions of the questions that these maps answer.
     *
     * They are read from the quiz at every view and only for its graders, whether the
     * gallery itself is live or holds copies. See {@see qtype_source::attempted_references()}.
     *
     * @param \stdClass[] $items Maps of this gallery that this viewer sees.
     * @return \stdClass[] The solutions as items. Their `answers` are ids of the maps.
     */
    public function get_references(array $items): array {
        global $CFG;

        require_once($CFG->dirroot . '/mod/vimigallery/lib.php');
        $source = $this->instance->sourcemode === qtype_source::MODE_SUBMISSIONS
            ? vimigallery_make_source($this->instance) : null;
        if (!$source instanceof qtype_source) {
            return [];
        }
        // A copy has a number of its own and says where it comes from.
        $ids = [];
        foreach ($items as $item) {
            $ids[(string) ($item->sourcekey ?? $item->id)] = (string) $item->id;
        }
        $references = $source->attempted_references(array_map('strval', array_keys($ids)));
        foreach ($references as $reference) {
            $reference->answers = array_map(static fn(string $key): string => $ids[$key], $reference->answers);
        }
        return $references;
    }

    /**
     * Which question of a quiz a map belongs to, and in which version.
     *
     * @param \stdClass $item The item.
     * @return string The text, or '' if the map is not from a quiz or that is not known.
     */
    public static function question_label(\stdClass $item): string {
        if (empty($item->questionslot) || empty($item->questionversion)) {
            return '';
        }
        return get_string('questionversion', 'mod_vimigallery', (object) [
            'question' => implode(' + ', $item->questionslots ?? [(int) $item->questionslot]),
            'version' => (int) $item->questionversion,
        ]);
    }

    /**
     * Whether the maps are working states rather than finished work.
     *
     * @return bool
     */
    public function shows_working_state(): bool {
        return $this->instance->sourcetype === 'vimipad'
            && $this->instance->sourcemode === vimipad_source::MODE_WORKING;
    }

    /**
     * Whether the map/list tabs should be shown.
     *
     * @return bool True to show tabs.
     */
    public function show_tabs(): bool {
        return !empty($this->instance->showtabs);
    }

    /**
     * Whether author names should be shown.
     *
     * @return bool True to show authors.
     */
    public function show_authors(): bool {
        return !empty($this->instance->showauthors);
    }

    /**
     * Whether commenting is enabled on this gallery.
     *
     * @return bool True if learners may comment.
     */
    public function allow_comments(): bool {
        return !empty($this->instance->allowcomments);
    }

    /**
     * Whether the current user may post comments here.
     *
     * @return bool True if the user has the comment capability.
     */
    public function can_comment(): bool {
        return $this->allow_comments()
            && has_capability('mod/vimigallery:comment', \context_module::instance($this->cm->id));
    }

    /**
     * The course module id of this gallery.
     *
     * @return int The cmid.
     */
    public function cmid(): int {
        return (int) $this->cm->id;
    }

    /**
     * Whether the side-by-side compare view is offered.
     *
     * @return bool True if compare is enabled.
     */
    public function enable_compare(): bool {
        return !empty($this->instance->enablecompare);
    }
}
