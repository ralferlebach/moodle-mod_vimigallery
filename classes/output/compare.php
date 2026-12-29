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
use renderable;

/**
 * Renderable for the side-by-side map comparison view.
 *
 * @package    mod_vimigallery
 * @copyright  2026 Ralf Erlebach
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class compare implements renderable {
    /** @var cm_info The course module. */
    protected $cm;

    /** @var \stdClass The gallery instance. */
    public $instance;

    /** @var array All gallery items (for the selectors). */
    protected $items;

    /** @var \stdClass|null The left-hand item. */
    protected $left;

    /** @var \stdClass|null The right-hand item. */
    protected $right;

    /** @var \stdClass[] The model solutions this person may compare the maps with, by id. */
    protected array $references;

    /** @var array<string,string> The id of the solution that belongs to an answer, by the id of the answer. */
    protected array $solutions = [];

    /** @var bool Whether the selectors do not offer all maps. */
    protected bool $limited;

    /** @var string[] Why chosen maps cannot be shown. */
    protected array $problems = [];

    /**
     * Build the comparison from the chosen item ids.
     *
     * @param cm_info $cm The gallery course module.
     * @param string $leftid The id of the left item (numeric or synthetic).
     * @param string $rightid The id of the right item.
     */
    public function __construct(cm_info $cm, string $leftid = '', string $rightid = '') {
        $gallery = new gallery($cm);
        $this->cm = $cm;
        $this->instance = $gallery->instance;
        $this->items = $gallery->get_outline();
        $this->limited = $gallery->is_limited();
        $left = $this->read($gallery, $leftid);
        $right = $this->read($gallery, $rightid);
        $this->references = array_column(
            $gallery->get_references(array_filter([...$this->items, $left, $right])),
            null,
            'id'
        );
        foreach ($this->references as $id => $reference) {
            $this->solutions += array_fill_keys($reference->answers, (string) $id);
        }
        $this->left = $left ?? $this->references[$leftid] ?? null;
        $this->right = $right ?? $this->references[$rightid] ?? null;
    }

    /**
     * A chosen map.
     *
     * @param gallery $gallery The gallery.
     * @param string $itemid Its id, or '' if none is chosen.
     * @return \stdClass|null The item, or null if there is none or it cannot be read.
     */
    private function read(gallery $gallery, string $itemid): ?\stdClass {
        try {
            return $itemid === '' ? null : $gallery->get_item($itemid);
        } catch (\moodle_exception $damaged) {
            $this->problems[$itemid] = $damaged->getMessage();
            return null;
        }
    }

    /**
     * Why chosen maps cannot be shown.
     *
     * @return string[] The reasons as text, by the id of the map.
     */
    public function get_problems(): array {
        return $this->problems;
    }

    /**
     * All items in outline, for building the selector dropdowns.
     *
     * @return array The gallery items.
     */
    public function get_items(): array {
        return $this->items;
    }

    /**
     * The model solutions this person may compare the maps with.
     *
     * @return \stdClass[] The solutions, by id.
     */
    public function get_references(): array {
        return $this->references;
    }

    /**
     * The model solution of the very question that a map answers.
     *
     * @param \stdClass $item A map of the gallery.
     * @return \stdClass|null The solution, or null if there is none or this person may not see it.
     */
    public function get_solution(\stdClass $item): ?\stdClass {
        return $this->references[$this->solutions[(string) $item->id] ?? ''] ?? null;
    }

    /**
     * What tells one question from another: its name, and its number where names are the same.
     *
     * @param \stdClass $reference A model solution.
     * @return string HTML.
     */
    public function question_name(\stdClass $reference): string {
        $names = array_count_values(array_column($this->references, 'questionname'));
        $number = $names[$reference->questionname] > 1 ? ' (' . substr($reference->id, 2) . ')' : '';
        return format_string($reference->questionname, true, ['context' => \context_module::instance($this->cm->id)]) . $number;
    }

    /**
     * Whether the selectors do not offer all maps, because there are too many.
     *
     * @return bool
     */
    public function is_limited(): bool {
        return $this->limited;
    }

    /**
     * The chosen left item.
     *
     * @return \stdClass|null The left item.
     */
    public function get_left() {
        return $this->left;
    }

    /**
     * The chosen right item.
     *
     * @return \stdClass|null The right item.
     */
    public function get_right() {
        return $this->right;
    }

    /**
     * The course module id.
     *
     * @return int The cmid.
     */
    public function cmid(): int {
        return (int) $this->cm->id;
    }

    /**
     * The similarity of the two chosen maps as a fraction (0.0-1.0).
     *
     * Uses mod_vimipad's public scoring facade with token matching. Returns null
     * when either side is missing or the maps cannot be scored (for example when
     * the reference scorer is unavailable or a map is not snapshot-shaped).
     *
     * A score only looks for what its reference contains. Neither map is the model
     * for the other here, so both directions are asked and the lower one counts.
     *
     * @return float|null The similarity fraction, or null.
     */
    public function similarity(): ?float {
        if ($this->left === null || $this->right === null) {
            return null;
        }
        if (!class_exists('\\mod_vimipad\\api\\score')) {
            return null;
        }
        $score = fn(\stdClass $response, \stdClass $reference): ?float => \mod_vimipad\api\score::fraction(
            (string) $response->mapjson,
            (string) $reference->mapjson,
            'reference',
            \mod_vimipad\api\score::MATCH_TOKEN
        );
        $there = $score($this->right, $this->left);
        $back = $score($this->left, $this->right);
        return $there === null || $back === null ? null : min($there, $back);
    }
}
