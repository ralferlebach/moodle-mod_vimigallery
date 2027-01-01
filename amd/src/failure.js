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
 * Tells people that something could not be fetched or stored, right where they are.
 *
 * The dialogue of Moodle is no help here: it has to be loaded first, which is impossible without a
 * connection, and up to Moodle 5.2 it cannot cope with what a lost connection leaves behind.
 *
 * @module     mod_vimigallery/failure
 * @copyright  2026 Ralf Erlebach
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

/**
 * What to say about a request that has failed.
 *
 * What Moodle itself says comes with a code. Everything else means that there was no usable
 * answer. It is a technical text of the browser, or an empty one.
 *
 * @param {*} reason What the request has failed with.
 * @return {string} The text.
 */
const explain = (reason) => {
    const strings = window.M && window.M.str && window.M.str.moodle || {};
    return reason && reason.errorcode && (reason.message || reason.error) || strings.servererror || 'Error';
};

/**
 * Remove the message from a place, because it is over or somebody tries again.
 *
 * @param {HTMLElement} place Where it is.
 * @return {void}
 */
export const clear = (place) => {
    place.querySelectorAll(':scope > [data-vimigallery-failure]').forEach((message) => message.remove());
};

/**
 * Show a message at the beginning of a place. It replaces the one before.
 *
 * @param {HTMLElement} place Where to show it.
 * @param {*} reason What the request has failed with.
 * @return {void}
 */
export const show = (place, reason) => {
    clear(place);
    const message = document.createElement('div');
    message.className = 'alert alert-danger';
    message.setAttribute('role', 'alert');
    message.setAttribute('data-vimigallery-failure', '');
    message.textContent = explain(reason);
    place.prepend(message);
};
