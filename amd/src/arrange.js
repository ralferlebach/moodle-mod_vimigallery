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
 * Drag-and-drop reordering for the gallery arrange page.
 *
 * The list stays fully usable without JavaScript through the up/down links; this
 * module adds drag-and-drop on top and persists the new order via a web service. If
 * that fails, the list goes back to the order that is stored.
 *
 * @module     mod_vimigallery/arrange
 * @copyright  2026 Ralf Erlebach
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

import SortableList from 'core/sortable_list';
import jQuery from 'jquery';
import Ajax from 'core/ajax';
import {clear as clearFailure, show as showFailure} from 'mod_vimigallery/failure';

/**
 * The longest wait for an answer, in milliseconds. After that it counts as a failure.
 *
 * @type {number}
 */
const REQUEST_TIMEOUT = 60000;

/**
 * Initialise drag-and-drop reordering.
 *
 * @param {number} cmid The gallery course module id.
 * @return {void}
 */
export const init = (cmid) => {
    const selector = '.vimigallery-arrange-list';
    const list = document.querySelector(selector);
    if (!list) {
        return;
    }

    new SortableList(selector, {
        moveHandlerSelector: '.vimigallery-drag-handle',
    });

    const items = () => Array.from(list.querySelectorAll('[data-itemid]'));
    // The order the server is known to have. The page never keeps showing another one that is not stored.
    let confirmed = items();
    let saving = false;
    let again = false;

    const restore = () => {
        // Moving an element takes the focus from it.
        const focused = document.activeElement;
        confirmed.forEach((item) => list.appendChild(item));
        if (list.contains(focused)) {
            focused.focus();
        }
    };

    const save = () => {
        // One request after the other. Otherwise an earlier order could arrive last.
        if (saving) {
            again = true;
            return;
        }
        saving = true;
        const order = items();
        const finish = (failure) => {
            saving = false;
            if (again) {
                // What came in the meantime has every item in its place, so it settles this one as well.
                again = false;
                save();
            } else if (failure) {
                restore();
                showFailure(list.parentElement, failure.reason);
            }
        };
        clearFailure(list.parentElement);
        Ajax.call([{
            methodname: 'mod_vimigallery_reorder',
            args: {cmid: cmid, itemids: order.map((item) => parseInt(item.getAttribute('data-itemid'), 10))},
        }], true, true, false, REQUEST_TIMEOUT)[0].then(() => {
            confirmed = order;
            return finish();
        }).catch((reason) => finish({reason}));
    };

    // Defer so the DOM reflects the final position before we read the order.
    jQuery(selector).children().on('sortablelist-drop', () => window.setTimeout(save, 0));
};
