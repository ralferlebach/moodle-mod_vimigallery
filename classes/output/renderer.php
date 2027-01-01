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

use html_writer;
use mod_vimigallery\local\comment_service;
use moodle_url;
use plugin_renderer_base;

/**
 * Renderer for mod_vimigallery.
 *
 * Renders each map as a read-only embedded ViMi Pad editor (mod_vimipad
 * mountValue), mounted lazily. The maps are frozen values, so no network,
 * submission or export is involved.
 *
 * @package    mod_vimigallery
 * @copyright  2026 Ralf Erlebach
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class renderer extends plugin_renderer_base {
    /**
     * Render a gallery.
     *
     * @param gallery $gallery The gallery to render.
     * @return string HTML.
     */
    protected function render_gallery(gallery $gallery): string {
        $items = $gallery->get_outline();
        if (empty($items)) {
            return html_writer::div(
                get_string('nomaps', 'mod_vimigallery'),
                'vimigallery-empty text-muted'
            );
        }

        $this->preload_editor_strings();

        // The comments for the page in a few queries, rather than some per slide.
        $allcomments = $gallery->allow_comments()
            ? comment_service::get_for_items(array_filter(array_column($items, 'id'), 'is_numeric'))
            : [];

        $rootid = 'vimigallery_' . $gallery->instance->id;
        $multiple = count($items) > 1;

        $formconfigs = [];
        $slides = [];
        $index = 0;
        foreach ($items as $item) {
            $formconfigs += \mod_vimipad\profile\profiles::form_configs($item->profile, (string) $item->mapjson);
            $slides[] = $this->render_slide($gallery, $item, $index, $rootid, $allcomments);
            $index++;
        }

        $configscript = html_writer::tag(
            'script',
            json_encode($formconfigs, JSON_HEX_TAG | JSON_HEX_AMP),
            ['type' => 'application/json', 'id' => $rootid . '_formconfigs']
        );

        $track = html_writer::div(implode('', $slides), 'vimigallery-track');

        $controls = $multiple ? $this->render_controls(count($items)) : '';

        $this->page->requires->string_for_js('servererror', 'moodle');
        $this->page->requires->js_call_amd('mod_vimigallery/viewer', 'init', [
            $rootid,
            (bool) $gallery->show_tabs(),
            $gallery->cmid(),
            (bool) $gallery->can_comment(),
        ]);

        return $this->render_limit($gallery->is_limited()) . html_writer::div(
            $configscript . $track . $controls,
            'vimigallery',
            [
                'id' => $rootid,
                'data-vimigallery' => '1',
                // Focusable for the arrow keys, so it needs a name.
                'role' => 'group',
                'aria-label' => format_string($gallery->instance->name, true, ['escape' => false]),
            ]
        );
    }

    /**
     * Say so if the page does not show all maps.
     *
     * @param bool $limited Whether maps were left out.
     * @return string The notice, or nothing.
     */
    private function render_limit(bool $limited): string {
        return $limited ? html_writer::div(
            get_string('itemslimited', 'mod_vimigallery', \mod_vimigallery\source\source_interface::MAX_ITEMS),
            'vimigallery-limited alert alert-info'
        ) : '';
    }

    /**
     * Render one slide: the author line, the editor host and the comments.
     *
     * Only the first slide carries its map inline; the rest carry the item id the
     * viewer fetches them with, so a large album stays light.
     *
     * @param gallery $gallery The gallery renderable.
     * @param object $item The item to render.
     * @param int $index The zero-based slide index.
     * @param string $rootid The gallery root element id.
     * @param array $allcomments Comments for the whole gallery, keyed by item id.
     * @return string The slide HTML.
     */
    protected function render_slide(gallery $gallery, $item, int $index, string $rootid, array $allcomments): string {
        $baseid = $rootid . '_i' . $item->id;
        $inputid = $baseid . '_value';
        // The first one as well if it could not be read. Fetching it brings the reason.
        $inline = $index === 0 && (string) $item->mapjson !== '';

        $hidden = html_writer::empty_tag('input', [
            'type' => 'hidden',
            'id' => $inputid,
            'value' => $inline ? (string) $item->mapjson : '',
        ]);

        // No fixed height: the editor is taller than its canvas and would cover the buttons below.
        $containerattrs = [
            'id' => $baseid . '_editor',
            'class' => 'vimigallery-editor',
            'style' => 'min-height:480px;',
            'data-input' => $inputid,
            'data-profile' => $item->profile,
        ];
        if (!$inline) {
            $containerattrs['data-itemid'] = (string) $item->id;
        }

        // Read out when somebody turns to this map.
        $spoken = [get_string('mapn', 'mod_vimigallery', $index + 1)];
        $slidebody = '';
        if ($gallery->show_authors() && $item->authorname !== '') {
            $spoken[] = $item->authorname;
            $slidebody .= html_writer::div(
                html_writer::tag('strong', s($item->authorname)),
                'vimigallery-author mb-1'
            );
        }
        $question = gallery::question_label($item);
        if ($question !== '') {
            $spoken[] = $question;
            $slidebody .= html_writer::div($question, 'vimigallery-question text-muted small mb-1');
        }
        if ($gallery->shows_working_state()) {
            $slidebody .= html_writer::div(
                get_string('workingstate', 'mod_vimigallery'),
                'vimigallery-workingstate text-muted small mb-1'
            );
        }
        $slidebody .= $hidden . html_writer::tag('div', '', $containerattrs);

        // Comments belong to materialised items (numeric ids); live sources have
        // synthetic ids and are not commentable.
        if ($gallery->allow_comments() && is_numeric($item->id)) {
            $slidebody .= $this->render_comments($gallery, (int) $item->id, $allcomments[(int) $item->id] ?? null);
        }

        // Only the first slide is visible initially; the rest are mounted lazily.
        $slideattrs = [
            'class' => 'vimigallery-slide',
            'data-index' => $index,
            'data-vimigallery-spoken' => implode(', ', $spoken),
        ];
        if ($index !== 0) {
            $slideattrs['hidden'] = 'hidden';
        }
        return html_writer::tag('div', $slidebody, $slideattrs);
    }

    /**
     * Render the previous/next controls and the slide counter.
     *
     * @param int $total The number of slides.
     * @return string The controls HTML.
     */
    protected function render_controls(int $total): string {
        $prev = html_writer::tag('button', '&#8249;', [
            'type' => 'button',
            'class' => 'btn btn-outline-secondary vimigallery-prev',
            'data-vimigallery-prev' => '1',
            'aria-label' => get_string('previous'),
        ]);
        $next = html_writer::tag('button', '&#8250;', [
            'type' => 'button',
            'class' => 'btn btn-outline-secondary vimigallery-next',
            'data-vimigallery-next' => '1',
            'aria-label' => get_string('next'),
        ]);
        $counter = html_writer::div(
            html_writer::span('1', '', ['data-vimigallery-current' => '1']) . ' / ' . $total,
            'vimigallery-counter mx-2'
        );
        // Filled by the viewer when somebody turns to another map.
        $status = html_writer::div('', 'sr-only visually-hidden', ['role' => 'status', 'data-vimigallery-status' => '1']);
        return html_writer::div(
            $prev . $counter . $next . $status,
            'vimigallery-controls d-flex align-items-center justify-content-center mt-2'
        );
    }

    /**
     * Render the comment list and (if allowed) the post form for one map.
     *
     * @param gallery $gallery The gallery renderable.
     * @param int $itemid The materialised item id.
     * @param \stdClass|null $loaded The comments that were read for this map and how many there are, or null for none.
     * @return string The comments HTML.
     */
    protected function render_comments(gallery $gallery, int $itemid, ?\stdClass $loaded): string {
        $comments = $loaded->comments ?? [];
        $more = '';
        if ($loaded !== null && $loaded->more) {
            $more = html_writer::div(html_writer::link(
                new \moodle_url('/mod/vimigallery/comments.php', ['id' => $gallery->cmid(), 'item' => $itemid]),
                get_string('allcomments', 'mod_vimigallery')
            ), 'vimigallery-comments-more mb-2');
        }
        $listhtml = html_writer::tag('ul', $this->comment_items($comments), [
            'class' => 'vimigallery-comments list-unstyled',
            'data-comments-for' => $itemid,
            'aria-live' => 'polite',
        ]);

        $form = '';
        if ($gallery->can_comment()) {
            $textarea = html_writer::tag('textarea', '', [
                'class' => 'form-control vimigallery-comment-input',
                'rows' => 2,
                'data-comment-input' => $itemid,
                'aria-label' => get_string('addcomment', 'mod_vimigallery'),
            ]);
            $button = html_writer::tag('button', get_string('addcomment', 'mod_vimigallery'), [
                'type' => 'button',
                'class' => 'btn btn-secondary btn-sm mt-1 vimigallery-comment-submit',
                'data-comment-submit' => $itemid,
            ]);
            $form = html_writer::div($textarea . $button, 'vimigallery-comment-form mt-2');
        }

        return html_writer::div(
            html_writer::tag('h5', get_string('comments', 'mod_vimigallery'), ['class' => 'mt-3 h6'])
            . $more . $listhtml . $form,
            'vimigallery-comment-section'
        );
    }

    /**
     * Render comments as the items of a list.
     *
     * @param \stdClass[] $comments The comments.
     * @return string The items.
     */
    private function comment_items(array $comments): string {
        $list = '';
        foreach ($comments as $comment) {
            $meta = html_writer::tag(
                'span',
                s($comment->authorname) . ' · ' . userdate($comment->timecreated),
                ['class' => 'vimigallery-comment-meta text-muted small']
            );
            $body = html_writer::tag('div', nl2br(s($comment->content)), ['class' => 'vimigallery-comment-body']);
            $list .= html_writer::tag('li', $meta . $body, ['class' => 'vimigallery-comment']);
        }
        return $list;
    }

    /**
     * Render all comments on one map, a page at a time.
     *
     * @param \stdClass $item The map, as the gallery shows it to this viewer.
     * @param int $after Begin after this comment, or 0.
     * @param int $before End before this comment, or 0.
     * @param \moodle_url $url The address of the first page.
     * @return string HTML.
     */
    public function comment_page(\stdClass $item, int $after, int $before, \moodle_url $url): string {
        $page = comment_service::get_page((int) $item->id, $after, $before);
        $links = [];
        if ($page->older) {
            $links['firstpage'] = [];
            $links['previous'] = ['before' => $page->comments[0]->id ?? comment_service::END];
        }
        if ($page->newer) {
            $links['next'] = ['after' => end($page->comments)->id ?? 0];
            $links['lastpage'] = ['before' => comment_service::END];
        }
        $bar = '';
        foreach ($links as $text => $params) {
            $bar .= html_writer::link(new \moodle_url($url, $params), get_string($text), ['class' => 'btn btn-link btn-sm']);
        }
        $bar = $bar === '' ? '' : html_writer::tag('nav', $bar, ['aria-label' => get_string('page'), 'class' => 'mb-2']);
        $about = implode(' · ', array_filter([(string) $item->authorname, gallery::question_label($item)]));
        return ($about === '' ? '' : html_writer::tag('p', s($about), ['class' => 'text-muted']))
            . $bar
            . html_writer::tag('ul', $this->comment_items($page->comments), ['class' => 'vimigallery-comments list-unstyled'])
            . $bar;
    }

    /**
     * Render the side-by-side comparison view: two selectors, two read-only maps
     * and an optional similarity score.
     *
     * @param compare $compare The comparison renderable.
     * @return string The comparison HTML.
     */
    protected function render_compare(compare $compare): string {
        $items = $compare->get_items();
        $rootid = 'vimigallerycmp_' . $compare->instance->id;

        // Build the two selectors as a plain GET form.
        // The texts are escaped here: html_writer::select() prints them as they are.
        $options = ['' => get_string('choosemap', 'mod_vimigallery')];
        $index = 1;
        foreach ($items as $item) {
            $name = $item->authorname !== '' ? s($item->authorname) : get_string('mapn', 'mod_vimigallery', $index);
            $question = gallery::question_label($item);
            $solution = $compare->get_solution($item);
            $options[(string) $item->id] = $name . ($question === '' ? '' : " · $question")
                . ($solution === null ? '' : ' · ' . $compare->question_name($solution));
            $index++;
        }
        foreach ($compare->get_references() as $id => $item) {
            $options[(string) $id] = get_string('modelsolution', 'mod_vimigallery') . ' · ' . gallery::question_label($item)
                . ' · ' . $compare->question_name($item);
        }
        $leftid = $compare->get_left() ? (string) $compare->get_left()->id : '';
        $rightid = $compare->get_right() ? (string) $compare->get_right()->id : '';

        $selectors = $this->render_limit($compare->is_limited())
            . $this->render_compare_selectors($compare, $options, $leftid, $rightid)
            . $this->render_solution_links($compare, $options);
        foreach ($compare->get_problems() as $id => $problem) {
            $selectors .= html_writer::div(
                ($options[$id] ?? get_string('map', 'mod_vimigallery')) . ': ' . s($problem),
                'alert alert-danger',
                ['role' => 'alert']
            );
        }

        // Nothing selected yet: just the selectors.
        if ($compare->get_left() === null || $compare->get_right() === null) {
            return html_writer::div($selectors, 'vimigallery-compare', ['id' => $rootid]);
        }

        $this->preload_editor_strings();

        // Similarity line.
        $similarity = $compare->similarity();
        $simhtml = '';
        if ($similarity !== null) {
            $pct = round($similarity * 100);
            $simhtml = html_writer::div(
                get_string('similarity', 'mod_vimigallery', $pct),
                'vimigallery-similarity alert alert-info'
            );
        }

        // Coupled-scroll toggle.
        $toggle = html_writer::div(
            html_writer::checkbox(
                'coupledscroll',
                1,
                false,
                get_string('coupledscroll', 'mod_vimigallery'),
                ['data-compare-couple' => '1']
            ),
            'vimigallery-compare-toggle mb-2'
        );

        // Two read-only panes.
        [$formconfigs, $grid] = $this->render_compare_panes($compare, $rootid, $options);

        $configscript = html_writer::tag(
            'script',
            json_encode($formconfigs, JSON_HEX_TAG | JSON_HEX_AMP),
            ['type' => 'application/json', 'id' => $rootid . '_formconfigs']
        );

        $this->page->requires->js_call_amd('mod_vimigallery/compare', 'init', [$rootid]);

        return html_writer::div(
            $selectors . $simhtml . $toggle . $configscript . $grid,
            'vimigallery-compare',
            ['id' => $rootid, 'data-vimigallery-compare' => '1']
        );
    }

    /**
     * Render the two map selectors as a plain GET form.
     *
     * @param compare $compare The comparison renderable.
     * @param array $options The selectable maps, keyed by item id.
     * @param string $leftid The currently chosen left item id.
     * @param string $rightid The currently chosen right item id.
     * @return string The form HTML.
     */
    protected function render_compare_selectors($compare, array $options, string $leftid, string $rightid): string {
        $url = new \moodle_url('/mod/vimigallery/compare.php', ['id' => $compare->cmid()]);
        $selectors = html_writer::start_tag('form', [
            'method' => 'get', 'action' => $url->out_omit_querystring(), 'class' => 'form-inline mb-3',
        ]);
        $selectors .= html_writer::empty_tag('input', ['type' => 'hidden', 'name' => 'id', 'value' => $compare->cmid()]);
        foreach (['left' => $leftid, 'right' => $rightid] as $side => $selected) {
            // Together, so that on a narrow screen no label is left behind at the end of a line.
            $selectors .= html_writer::span(
                html_writer::label(get_string("compare$side", 'mod_vimigallery'), "cmp$side", true, ['class' => 'me-1'])
                    . html_writer::select($options, $side, $selected, false, ['id' => "cmp$side", 'class' => 'me-3']),
                'd-inline-block mb-1'
            );
        }
        $selectors .= html_writer::tag(
            'button',
            get_string('compare', 'mod_vimigallery'),
            ['type' => 'submit', 'class' => 'btn btn-primary btn-sm']
        );
        $selectors .= html_writer::end_tag('form');

        return $selectors;
    }

    /**
     * Render the two read-only map panes and collect their profile form configs.
     *
     * @param compare $compare The comparison renderable.
     * @param string $rootid The comparison root element id.
     * @param string[] $labels The escaped names of the maps, keyed by item id.
     * @return array [form configs keyed by profile, the grid HTML]
     */
    protected function render_compare_panes($compare, string $rootid, array $labels): array {
        $formconfigs = [];
        $panes = '';
        foreach (['left' => $compare->get_left(), 'right' => $compare->get_right()] as $side => $item) {
            $formconfigs += \mod_vimipad\profile\profiles::form_configs($item->profile, (string) $item->mapjson);
            $inputid = $rootid . '_' . $side . '_value';
            $containerid = $rootid . '_' . $side . '_editor';
            $header = html_writer::tag(
                'h5',
                $labels[(string) $item->id] ?? get_string('map', 'mod_vimigallery'),
                ['class' => 'h6']
            );
            $hidden = html_writer::empty_tag('input', ['type' => 'hidden', 'id' => $inputid, 'value' => (string) $item->mapjson]);
            $container = html_writer::tag('div', '', [
                'id' => $containerid,
                'class' => 'vimigallery-editor vimigallery-compare-pane',
                'style' => 'min-height:420px;height:55vh;',
                'data-input' => $inputid,
                'data-profile' => $item->profile,
                'data-compare-side' => $side,
            ]);
            $panes .= html_writer::div($header . $hidden . $container, 'col-md-6');
        }
        $grid = html_writer::div($panes, 'row vimigallery-compare-grid');

        return [$formconfigs, $grid];
    }

    /**
     * Links from the chosen answers to the solutions that belong to them.
     *
     * @param compare $compare The comparison.
     * @param string[] $labels The names of the maps by id, as HTML.
     * @return string HTML.
     */
    protected function render_solution_links(compare $compare, array $labels): string {
        $links = '';
        $sides = array_filter([$compare->get_left(), $compare->get_right()]);
        foreach ($sides as $item) {
            $solution = $compare->get_solution($item);
            if ($solution === null || in_array($solution->id, array_column($sides, 'id'), true)) {
                continue;
            }
            $label = $labels[(string) $item->id] ?? get_string('map', 'mod_vimigallery');
            $links .= html_writer::div(html_writer::link(
                new moodle_url('/mod/vimigallery/compare.php', [
                    'id' => $compare->cmid(), 'left' => $item->id, 'right' => $solution->id,
                ]),
                get_string('comparesolution', 'mod_vimigallery', $label)
            ), 'vimigallery-compare-solution mb-2');
        }
        return $links;
    }

    /**
     * Preload the mod_vimipad editor language strings for the embedded editor.
     *
     * @return void
     */
    protected function preload_editor_strings(): void {
        $strings = get_string_manager()->load_component_strings('mod_vimipad', current_language());
        $keys = [];
        foreach (array_keys($strings) as $key) {
            if (strpos($key, 'editor:') === 0 || strpos($key, 'constraint:') === 0) {
                $keys[] = $key;
            }
        }
        if ($keys) {
            $this->page->requires->strings_for_js($keys, 'mod_vimipad');
        }
    }

    /**
     * A small form with one button that changes something about a gallery.
     *
     * @param moodle_url $target The page that does it, with the course module id.
     * @param string $action What to do.
     * @param int $itemid The map to do it to, or 0 for the whole gallery.
     * @param string $label The content of the button, as HTML.
     * @param string $class Further classes of the button.
     * @return string HTML.
     */
    public function action_button(moodle_url $target, string $action, int $itemid, string $label, string $class = ''): string {
        $hidden = html_writer::empty_tag('input', ['type' => 'hidden', 'name' => 'id', 'value' => $target->param('id')])
            . html_writer::empty_tag('input', ['type' => 'hidden', 'name' => 'action', 'value' => $action])
            . html_writer::empty_tag('input', ['type' => 'hidden', 'name' => 'sesskey', 'value' => sesskey()]);
        if ($itemid > 0) {
            $hidden .= html_writer::empty_tag('input', ['type' => 'hidden', 'name' => 'item', 'value' => $itemid]);
        }
        $button = html_writer::tag('button', $label, [
            'type' => 'submit',
            'class' => trim('btn btn-link p-0 border-0 align-baseline ' . $class),
        ]);
        return html_writer::tag('form', $hidden . $button, [
            'method' => 'post',
            'action' => $target->out_omit_querystring(),
            'class' => 'd-inline',
        ]);
    }
}
