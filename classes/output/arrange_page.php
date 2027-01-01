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
use html_writer;
use mod_vimigallery\local\curation;
use moodle_url;
use stdClass;

/**
 * The page for arranging a gallery: arrange.php after the login.
 *
 * @package    mod_vimigallery
 * @copyright  2026 Ralf Erlebach
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class arrange_page {
    /** @var moodle_url The address of the page. */
    private moodle_url $url;

    /** @var renderer The renderer of the plugin. */
    private renderer $output;

    /**
     * Constructor.
     *
     * @param cm_info $cm The course module.
     * @param stdClass $gallery The gallery.
     */
    public function __construct(
        /** @var cm_info The course module. */
        private readonly cm_info $cm,
        /** @var stdClass The gallery. */
        private readonly stdClass $gallery
    ) {
        $this->url = new moodle_url('/mod/vimigallery/arrange.php', ['id' => $cm->id]);
    }

    /**
     * Do what a button asks for, then load the page again.
     *
     * @param string $action What to do.
     * @param int $itemid The map to do it to, or 0 for the whole gallery.
     */
    public function handle_request(string $action, int $itemid): void {
        require_sesskey();
        switch ($action) {
            case 'up':
                curation::move($this->gallery->id, $itemid, curation::UP);
                break;
            case 'down':
                curation::move($this->gallery->id, $itemid, curation::DOWN);
                break;
            case 'hide':
                curation::set_visible($this->gallery->id, $itemid, false);
                break;
            case 'show':
                curation::set_visible($this->gallery->id, $itemid, true);
                break;
            case 'refresh':
                $kept = curation::refresh((int) $this->gallery->id);
                if ($kept > 0) {
                    redirect($this->url, get_string('refreshkept', 'mod_vimigallery', $kept));
                }
                break;
        }
        redirect($this->url);
    }

    /**
     * Print the page.
     */
    public function render(): void {
        global $CFG, $DB, $OUTPUT, $PAGE;

        $this->output = $PAGE->get_renderer('mod_vimigallery');

        echo $OUTPUT->header();
        echo $OUTPUT->heading(get_string('arrange', 'mod_vimigallery'));

        echo html_writer::div(
            html_writer::link(
                new moodle_url('/mod/vimigallery/view.php', ['id' => $this->cm->id]),
                get_string('backtogallery', 'mod_vimigallery')
            ),
            'mb-3'
        );

        // A materialised source can be refreshed from its origin.
        if ($this->gallery->sourcetype !== 'upload' && $this->gallery->freshness !== 'live') {
            echo html_writer::div(
                $this->output->action_button(
                    $this->url,
                    'refresh',
                    0,
                    get_string('refreshsnapshot', 'mod_vimigallery'),
                    'btn-secondary text-white'
                ),
                'mb-3'
            );
        }

        // The form refuses such files, but a restored gallery can still have some.
        if ($this->gallery->sourcetype === 'upload') {
            require_once($CFG->dirroot . '/mod/vimigallery/lib.php');
            $rejected = vimigallery_rejected_uploads(\context_module::instance($this->cm->id));
            if ($rejected !== []) {
                echo $OUTPUT->notification(
                    get_string('error:nomapfiles', 'mod_vimigallery', s(implode(', ', $rejected))),
                    \core\output\notification::NOTIFY_WARNING
                );
            }
        }

        $page = new gallery($this->cm);
        // Without the maps themselves, which can be large.
        $items = array_values($DB->get_records(
            'vimigallery_item',
            ['galleryid' => $this->gallery->id],
            'sortorder ASC, id ASC',
            'id, visible, profile, authorname, sourcekey, questionslot, questionversion'
        ));

        if (empty($items)) {
            echo html_writer::div(get_string('nomaps', 'mod_vimigallery'), 'text-muted');
            echo $OUTPUT->footer();
            return;
        }

        $PAGE->requires->string_for_js('servererror', 'moodle');
        $PAGE->requires->js_call_amd('mod_vimigallery/arrange', 'init', [$this->cm->id]);

        echo html_writer::tag('p', get_string('arrange_help', 'mod_vimigallery'), ['class' => 'text-muted small']);

        $last = count($items) - 1;
        $rows = '';
        foreach ($items as $pos => $item) {
            $rows .= $this->render_row($page, $item, $pos > 0, $pos < $last);
        }

        echo html_writer::tag('ul', $rows, ['class' => 'vimigallery-arrange-list list-group']);
        echo $OUTPUT->footer();
    }

    /**
     * One map with its buttons.
     *
     * @param gallery $page The gallery, which knows who may open what.
     * @param stdClass $item The map.
     * @param bool $canup Whether it can move up.
     * @param bool $candown Whether it can move down.
     * @return string HTML.
     */
    private function render_row(gallery $page, stdClass $item, bool $canup, bool $candown): string {
        global $OUTPUT;

        $handle = html_writer::tag(
            'span',
            $OUTPUT->pix_icon('i/dragdrop', get_string('move')),
            ['class' => 'vimigallery-drag-handle', 'title' => get_string('move')]
        );

        $up = $canup
            ? $this->output->action_button($this->url, 'up', (int) $item->id, $OUTPUT->pix_icon('t/up', get_string('moveup')))
            : '';
        $down = $candown
            ? $this->output->action_button($this->url, 'down', (int) $item->id, $OUTPUT->pix_icon('t/down', get_string('movedown')))
            : '';

        $toggle = $item->visible ? 'hide' : 'show';
        $icon = $OUTPUT->pix_icon("t/$toggle", get_string($toggle));
        $vis = $this->output->action_button($this->url, $toggle, (int) $item->id, $icon);

        // Ordering works on every item. Whose map it is, is told only to those who
        // may open it.
        $author = $page->may_open($item) ? (string) $item->authorname : '';
        $label = html_writer::tag(
            'span',
            s($author !== '' ? $author : $item->profile),
            ['class' => 'vimigallery-arrange-label']
        );
        $question = gallery::question_label($item);
        $meta = html_writer::tag(
            'span',
            s($item->profile) . ($question === '' ? '' : " · $question"),
            ['class' => 'text-muted small ms-2']
        );
        $controls = html_writer::tag('span', "$vis $up $down", ['class' => 'vimigallery-arrange-controls float-end']);

        $rowclass = 'vimigallery-arrange-item list-group-item' . ($item->visible ? '' : ' dimmed_text');
        return html_writer::tag(
            'li',
            $handle . ' ' . $label . $meta . $controls,
            ['class' => $rowclass, 'data-itemid' => $item->id]
        );
    }
}
