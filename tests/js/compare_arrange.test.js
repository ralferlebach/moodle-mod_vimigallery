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
 * Tests for the comparison view and the arrange page.
 *
 * @module     mod_vimigallery/tests/compare_arrange
 * @copyright  2026 Ralf Erlebach
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

import Ajax from 'core/ajax';
import SortableList from 'core/sortable_list';
import {init as initCompare} from '../../amd/src/compare.js';
import {init as initArrange} from '../../amd/src/arrange.js';

describe('comparison', () => {
    let mountValue;

    beforeEach(() => {
        mountValue = jest.fn();
        window.require = (names, callback) => callback({mountValue});
        window.M = {str: {'mod_vimipad': {known: 'Known'}}};
        document.body.innerHTML = `<div id="c"><script id="c_formconfigs">{"tree":{"t":1}}</script>
            <input id="l" value='{"side":"left"}'><input id="r" value='{"side":"right"}'>
            <div data-compare-side="left" data-input="l" data-profile="flow"></div>
            <div data-compare-side="right" data-input="r" data-profile="tree"></div>
            <input type="checkbox" data-compare-couple></div>`;
    });

    test('each side gets its own map, read-only', () => {
        initCompare('c');
        expect(mountValue.mock.calls.map(([element, config]) => [element.dataset.compareSide, config.value, config.readonly]))
            .toEqual([['left', '{"side":"left"}', true], ['right', '{"side":"right"}', true]]);
        expect(mountValue.mock.calls[1][1].formconfig).toEqual({t: 1});
        expect(mountValue.mock.calls[1][1].getString('known')).toBe('Known');
        expect(mountValue.mock.calls[1][1].onChange()).toBeUndefined();
    });

    test('scrolling is coupled once the box is ticked, and only once', () => {
        initCompare('c');
        const [left, right] = document.querySelectorAll('[data-compare-side]');
        const box = document.querySelector('[data-compare-couple]');
        left.scrollTop = 40;
        left.dispatchEvent(new Event('scroll'));
        expect(right.scrollTop).toBe(0);
        box.click();
        left.dispatchEvent(new Event('scroll'));
        expect(right.scrollTop).toBe(40);
        expect(box.disabled).toBe(true);
    });

    test('a page without words, forms, a value or the tick box shows its maps all the same', () => {
        window.M = {str: {}};
        document.getElementById('c_formconfigs').textContent = 'null';
        document.getElementById('l').value = '';
        document.querySelector('[data-compare-couple]').remove();
        initCompare('c');
        const config = mountValue.mock.calls[0][1];
        expect([config.value, config.formconfig, config.getString('known')]).toEqual(['', undefined, undefined]);
        document.getElementById('c_formconfigs').remove();
        delete window.M;
        initCompare('c');
        expect(mountValue).toHaveBeenCalledTimes(4);
        expect(config.getString('known')).toBeUndefined();
    });

    test('scrolling stays free until the box is ticked', () => {
        initCompare('c');
        const [left, right] = document.querySelectorAll('[data-compare-side]');
        document.querySelector('[data-compare-couple]').dispatchEvent(new Event('change'));
        left.scrollTop = 40;
        left.dispatchEvent(new Event('scroll'));
        expect(right.scrollTop).toBe(0);
    });

    test('a missing root, input or configuration does no harm', () => {
        expect(() => initCompare('missing')).not.toThrow();
        document.getElementById('c_formconfigs').textContent = 'broken';
        document.getElementById('l').remove();
        initCompare('c');
        expect(mountValue).toHaveBeenCalledTimes(1);
        expect(mountValue.mock.calls[0][1].formconfig).toBeUndefined();
    });
});

describe('arrange page', () => {
    test('a drop stores the order the list then has', () => {
        jest.useFakeTimers();
        const fail = jest.fn();
        Ajax.call.mockReturnValue([{fail}]);
        document.body.innerHTML = `<ul class="vimigallery-arrange-list">
            <li data-itemid="3"></li><li data-itemid="1"></li></ul>`;
        initArrange(9);
        expect(SortableList).toHaveBeenCalledWith('.vimigallery-arrange-list', {moveHandlerSelector: '.vimigallery-drag-handle'});
        const list = document.querySelector('ul');
        const [first] = list.children;
        first.dispatchEvent(new Event('sortablelist-drop'));
        // The element reaches its place only after the event.
        list.appendChild(first);
        jest.runAllTimers();
        expect(Ajax.call).toHaveBeenCalledWith([{methodname: 'mod_vimigallery_reorder', args: {cmid: 9, itemids: [1, 3]}}], true, true, false, 60000);
        window.M = {str: {moodle: {servererror: 'No answer'}}};
        fail.mock.calls[0][0]('timeout');
        expect(document.querySelector('[role="alert"]').textContent).toBe('No answer');
        fail.mock.calls[0][0]({errorcode: 'invalidsesskey', error: 'Session over'});
        expect(document.querySelector('[role="alert"]').textContent).toBe('Session over');
        window.M = undefined;
        fail.mock.calls[0][0](undefined);
        expect(document.querySelectorAll('[role="alert"]').length).toBe(1);
        jest.useRealTimers();
    });

    test('does nothing on a page without a list', () => {
        SortableList.mockClear();
        document.body.innerHTML = '';
        initArrange(9);
        expect(SortableList).not.toHaveBeenCalled();
    });
});
