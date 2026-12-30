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
 * Tests for the album: which map is shown and mounted, where it comes from, and
 * how comments are sent.
 *
 * @module     mod_vimigallery/tests/viewer
 * @copyright  2026 Ralf Erlebach
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

import Ajax from 'core/ajax';
import {init} from '../../amd/src/viewer.js';

const settle = async() => {
    for (let i = 0; i < 5; i++) {
        await Promise.resolve();
    }
};

describe('gallery viewer', () => {
    let mountValue;
    let root;

    /**
     * Build an album page with some maps; only the first one is in the page.
     *
     * @param {number} count The number of maps.
     */
    const page = (count) => {
        const slides = Array.from({length: count}, (_, i) => `
            <div class="vimigallery-slide" data-index="${i}" ${i < 2 ? `data-vimigallery-spoken="Map ${i + 1}, Ann"` : ''} ${i ? 'hidden' : ''}>
                <input type="hidden" id="v${i}" value='${i ? '' : '{"n":0}'}'>
                <div id="e${i}" class="vimigallery-editor" data-input="v${i}" data-profile="flow"
                    ${i ? `data-itemid="${10 + i}"` : ''}></div>
                <ul data-comments-for="${10 + i}"></ul>
                <textarea data-comment-input="${10 + i}"></textarea>
                <button data-comment-submit="${10 + i}"></button>
            </div>`).join('');
        document.body.innerHTML = `<div id="g"><script type="application/json" id="g_formconfigs">{"flow":{"x":1}}</script>
            <div class="vimigallery-track">${slides}</div><button data-vimigallery-prev></button>
            <span data-vimigallery-current>1</span><button data-vimigallery-next></button>
            <div data-vimigallery-status></div></div>`;
        root = document.getElementById('g');
    };
    const shown = () => Array.from(root.querySelectorAll('.vimigallery-slide'))
        .filter((slide) => !slide.hasAttribute('hidden')).map((slide) => slide.dataset.index);
    const mounted = () => mountValue.mock.calls.map(([element]) => element.id);
    const press = (key, target = root) => target.dispatchEvent(new KeyboardEvent('keydown', {key, bubbles: true}));

    beforeEach(() => {
        jest.clearAllMocks();
        mountValue = jest.fn();
        window.require = (names, callback) => callback({mountValue});
        window.M = {str: {'mod_vimipad': {known: 'Known'}, moodle: {servererror: 'No answer'}}};
        Ajax.call.mockImplementation(([{methodname, args}]) => [methodname === 'mod_vimigallery_get_item'
            ? Promise.resolve({mapjson: `{"n":${args.itemid}}`, profile: 'flow', formconfigs: '{"flow":{"x":1}}'})
            : Promise.resolve({authorname: 'Ann', content: args.content})]);
    });

    test('mounts the first map from the page and fetches its neighbour', async() => {
        page(3);
        init('g', true, 7, false);
        await settle();
        expect(mounted()).toEqual(['e0', 'e1']);
        const config = mountValue.mock.calls[0][1];
        expect(config).toMatchObject({
            value: '{"n":0}', readonly: true, profile: 'flow', formconfigs: {flow: {x: 1}}, showViewToggle: true,
        });
        expect(config.getString('known')).toBe('Known');
        expect(config.getString('unknown')).toBeUndefined();
        expect(config.onChange()).toBeUndefined();
        expect(Ajax.call.mock.calls).toEqual([[[{methodname: 'mod_vimigallery_get_item', args: {cmid: 7, itemid: '11'}}], true, true, false, 60000]]);
        expect(mountValue.mock.calls[1][1].value).toBe('{"n":11}');
    });

    test('moves with buttons, keys and swipes, and stops at both ends', async() => {
        page(3);
        init('g', false, 7, false);
        root.querySelector('[data-vimigallery-prev]').click();
        expect(shown()).toEqual(['0']);
        const status = root.querySelector('[data-vimigallery-status]');
        expect(status.textContent).toBe('');
        root.querySelector('[data-vimigallery-next]').click();
        expect(status.textContent).toBe('Map 2, Ann');
        expect(shown()).toEqual(['1']);
        expect(root.querySelector('[data-vimigallery-current]').textContent).toBe('2');
        press('ArrowRight');
        press('ArrowRight');
        expect(shown()).toEqual(['2']);
        expect(status.textContent).toBe('');
        press('ArrowLeft');
        press('x');
        expect(shown()).toEqual(['1']);

        const swipe = (from, to) => [['touchstart', from], ['touchend', to]].forEach(([type, clientX]) => {
            const event = new Event(type);
            event.changedTouches = [{clientX}];
            root.querySelector('.vimigallery-track').dispatchEvent(event);
        });
        swipe(100, 20);
        expect(shown()).toEqual(['2']);
        swipe(20, 100);
        expect(shown()).toEqual(['1']);
        swipe(100, 90);
        expect(shown()).toEqual(['1']);
        root.querySelector('.vimigallery-track').dispatchEvent(new Event('touchend'));
        expect(shown()).toEqual(['1']);
        await settle();
        // Every map was mounted once, however often it was passed.
        expect(mounted().sort()).toEqual(['e0', 'e1', 'e2']);
    });

    test('leaves the arrow keys to a comment box and to the map', () => {
        page(2);
        init('g', false, 7, true);
        press('ArrowRight', root.querySelector('textarea'));
        press('ArrowRight', root.querySelector('.vimigallery-editor'));
        expect(shown()).toEqual(['0']);
        press('ArrowRight', root.querySelector('[data-vimigallery-next]'));
        expect(shown()).toEqual(['1']);
    });

    test('a map that failed to load is reported and tried again', async() => {
        page(2);
        // What jQuery hands on without a connection.
        Ajax.call.mockImplementationOnce(() => [Promise.reject('')]);
        init('g', false, 7, false);
        await settle();
        expect(document.querySelector('#e1 [role="alert"]').textContent).toBe('No answer');
        expect(document.getElementById('e1').classList.contains('vimigallery-loading')).toBe(false);
        expect(mounted()).toEqual(['e0']);
        root.querySelector('[data-vimigallery-next]').click();
        await settle();
        expect(mounted()).toEqual(['e0', 'e1']);
        expect(root.querySelector('[role="alert"]')).toBeNull();
    });

    test('a damaged map says so in its place, a map of another form gets the settings of that', async() => {
        page(2);
        Ajax.call.mockImplementationOnce(() => [Promise.reject({errorcode: 'error:invalidmapvalue', message: '<b>Damaged</b>'})]);
        init('g', false, 7, false);
        await settle();
        expect(document.querySelector('#e1 [role="alert"]').textContent).toBe('<b>Damaged</b>');
        Ajax.call.mockImplementationOnce(() => [Promise.resolve({mapjson: '{}', profile: 'mindmap', formconfigs: '{"mindmap":{"y":2}}'})]);
        root.querySelector('[data-vimigallery-next]').click();
        await settle();
        expect(mountValue.mock.calls[1][1]).toMatchObject({profile: 'mindmap', formconfigs: {mindmap: {y: 2}}});
    });

    test('sends a comment, shows it as text and empties the box', async() => {
        page(1);
        init('g', false, 7, true);
        const box = root.querySelector('textarea');
        const button = root.querySelector('[data-comment-submit]');
        box.value = '   ';
        button.click();
        expect(Ajax.call).not.toHaveBeenCalled();
        box.value = ' <b>Nice</b> ';
        button.focus();
        button.click();
        expect(button.disabled).toBe(true);
        await settle();
        expect(document.activeElement).toBe(button);
        expect(Ajax.call.mock.calls[0][0][0]).toEqual({
            methodname: 'mod_vimigallery_post_comment', args: {cmid: 7, itemid: 10, content: '<b>Nice</b>'},
        });
        expect(root.querySelector('li').textContent).toContain('<b>Nice</b>');
        expect(root.querySelector('li b')).toBeNull();
        expect(box.value).toBe('');
        expect(button.disabled).toBe(false);
    });

    test('the button gets the focus back only if nobody has moved it', async() => {
        page(1);
        init('g', false, 7, true);
        const box = root.querySelector('textarea');
        const button = root.querySelector('[data-comment-submit]');
        for (const [place, expected] of [[document.body, button], [box, box]]) {
            document.activeElement.blur();
            place.focus();
            box.value = 'Text';
            button.click();
            await settle();
            expect(document.activeElement).toBe(expected);
        }
    });

    test('a refused comment stays in the box', async() => {
        page(1);
        Ajax.call.mockImplementation(() => [Promise.reject(new TypeError('Failed to fetch'))]);
        init('g', false, 7, true);
        root.querySelector('textarea').value = 'Text';
        root.querySelector('[data-comment-submit]').click();
        await settle();
        root.querySelector('[data-comment-submit]').click();
        await settle();
        const messages = root.querySelectorAll('[role="alert"]');
        expect(messages.length).toBe(1);
        expect(messages[0].textContent).toBe('No answer');
        expect(root.querySelector('textarea').value).toBe('Text');
        expect(root.querySelector('li')).toBeNull();
        expect(root.querySelector('[data-comment-submit]').disabled).toBe(false);
    });

    test('without the right to comment, or on another page, nothing is bound', () => {
        page(1);
        init('g', false, 7, false);
        root.querySelector('textarea').value = 'Text';
        root.querySelector('[data-comment-submit]').click();
        expect(Ajax.call).not.toHaveBeenCalled();
        expect(() => init('missing', false, 7, false)).not.toThrow();
        document.body.innerHTML = '<div id="g"><script id="g_formconfigs">broken</script></div>';
        expect(() => init('g', false, 7, false)).not.toThrow();
    });

    test('an album without arrows, counter, track or a map in every slide still works', async() => {
        window.M = {};
        document.body.innerHTML = `<div id="g"><script type="application/json" id="g_formconfigs">null</script>
            <div class="vimigallery-slide" data-index="0"><input id="v0"><div id="e0" class="vimigallery-editor" data-input="v0"></div></div>
            <div class="vimigallery-slide" data-index="1" hidden>No map here</div>
            <div class="vimigallery-slide" data-index="2" hidden><div id="e2" class="vimigallery-editor" data-input="gone"></div></div></div>`;
        root = document.getElementById('g');
        init('g', false, 7, true);
        press('ArrowRight');
        press('ArrowRight');
        expect(shown()).toEqual(['2']);
        expect(mounted()).toEqual(['e0']);
        const config = mountValue.mock.calls[0][1];
        expect(config).toMatchObject({value: '', profile: 'conceptmap', formconfigs: {}});
        expect(config.getString('known')).toBeUndefined();
        delete window.M;
        expect(config.getString('known')).toBeUndefined();
    });

    test('an album without forms, and a comment button without its box or list, do no harm', async() => {
        page(1);
        document.getElementById('g_formconfigs').remove();
        root.querySelector('ul').remove();
        init('g', false, 7, true);
        root.querySelector('textarea').value = 'Text';
        root.querySelector('[data-comment-submit]').click();
        expect(Ajax.call).not.toHaveBeenCalled();
        expect(mountValue.mock.calls[0][1].formconfigs).toEqual({});
    });
});
