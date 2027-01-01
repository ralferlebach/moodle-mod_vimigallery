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
 * Accessibility of the ViMi Gallery pages: automatic checks against WCAG 2.2 A and AA with axe, use
 * without a mouse, and use at 200 % zoom. An automatic check finds only part of
 * all barriers; a clean result is no statement of conformance.
 */

import AxeBuilder from '@axe-core/playwright';
import {test, expect, Page} from '@playwright/test';
import {readEnv, login, scriptsReady} from './support/env';

const env = readEnv();

/**
 * The rules a region of the page breaks, with the elements concerned.
 *
 * @param page The page.
 * @param region The region to check.
 */
async function violations(page: Page, region = '[role="main"]'): Promise<string[]> {
    const result = await new AxeBuilder({page}).include(region)
        .withTags(['wcag2a', 'wcag2aa', 'wcag21a', 'wcag21aa', 'wcag22aa']).analyze();
    // Something must have been checked, or an empty list says nothing.
    expect(result.passes.length).toBeGreaterThan(5);
    return result.violations.map(v => `${v.id}: ${v.nodes.map(n => n.target.join(' ')).join(', ')}`);
}

test.describe('mod_vimigallery - accessibility', () => {
    const at = (script: string) => `${env.baseURL}/mod/vimigallery/${script}.php?id=${env.cmid}&item=${env.talkItem}&lang=en`;

    // The check must be able to fail, or the other results are worth nothing.
    test('X0 - control: a nameless button is reported', async ({page}) => {
        await login(page, env.baseURL, env.student);
        await page.goto(at('view'));
        await page.evaluate(() => document.querySelector('[role="main"]')!.append(document.createElement('button')));
        expect((await violations(page)).join()).toContain('button-name');
    });

    test('X1 - album, comparison, arranging and all comments', async ({page}) => {
        await login(page, env.baseURL, env.teacher);
        for (const script of ['view', 'compare', 'arrange', 'comments']) {
            await page.goto(at(script));
            await scriptsReady(page);
            if (script === 'view') {
                await expect(page.locator('.vimipad-canvas-node').first()).toBeVisible({timeout: 30_000});
            }
            expect(await violations(page), script).toEqual([]);
        }
    });

    test('X2 - the album can be paged with the keyboard alone', async ({page}) => {
        await login(page, env.baseURL, env.student);
        await page.goto(at('view'));
        await scriptsReady(page);
        await expect(page.locator('.vimipad-canvas-node').first()).toBeVisible({timeout: 30_000});
        const position = page.locator('[data-vimigallery-current]').first();
        const before = await position.innerText();
        await page.getByRole('button', {name: /Next/i}).first().focus();
        await page.keyboard.press('Enter');
        await expect(position).not.toHaveText(before);
    });

    // 1280 x 800 at 200 % leaves 640 x 400 CSS pixels.
    test('X3 - the album stays usable at 200 % zoom', async ({page}) => {
        await page.setViewportSize({width: 640, height: 400});
        await login(page, env.baseURL, env.student);
        await page.goto(at('view'));
        await scriptsReady(page);
        await expect(page.locator('.vimipad-canvas-node').first()).toBeAttached({timeout: 30_000});
        await page.getByRole('button', {name: /Next/i}).first().click();
        const wider = await page.evaluate(() => document.documentElement.scrollWidth - window.innerWidth);
        expect(wider).toBeLessThanOrEqual(0);
    });

    // 1280 x 1024 at 400 % leaves 320 x 256 CSS pixels, less than a small phone has.
    test('X4 - album, comparison, arranging and all comments at 400 % zoom and on small screens', async ({page}) => {
        await page.setViewportSize({width: 320, height: 256});
        await login(page, env.baseURL, env.teacher);
        for (const script of ['view', 'compare', 'arrange', 'comments']) {
            await page.goto(at(script));
            await scriptsReady(page);
            if (script === 'view') {
                await expect(page.locator('.vimipad-canvas-node').first()).toBeAttached({timeout: 30_000});
            }
            // What sticks out of the page to the right and does not scroll by itself.
            expect(await page.evaluate(() => {
                const scrolls = (e: Element | null): boolean => !!e && e !== document.body
                    && (['auto', 'scroll'].includes(getComputedStyle(e).overflowX) || e.tagName === 'svg'
                        || scrolls(e.parentElement));
                return [...document.querySelectorAll('[role="main"] *')]
                    .filter(e => e.getBoundingClientRect().right > window.innerWidth + 1 && e.getBoundingClientRect().width > 0)
                    .filter(e => !scrolls(e.parentElement))
                    .map(e => `${e.tagName}.${e.getAttribute('class')}`);
            }), script).toEqual([]);
        }
    });

    test('X5 - without seeing the page: which map is shown, what it says, and a comment', async ({page}) => {
        await login(page, env.baseURL, env.student);
        await page.goto(at('view'));
        await scriptsReady(page);
        await page.getByRole('button', {name: 'List', exact: true}).first().click();
        await expect(page.getByRole('table').first()).toBeVisible();
        expect(await violations(page)).toEqual([]);
        const comment = 'Read out ' + Date.now().toString(36);
        await page.locator('[data-comment-input]').first().fill(comment);
        const post = page.locator('[data-comment-submit]').first();
        await post.focus();
        await page.keyboard.press('Enter');
        await expect(page.locator('[data-comments-for][aria-live="polite"]').first()).toContainText(comment);
        await expect(post).toBeFocused();
        const next = page.getByRole('button', {name: /Next/i}).first();
        await next.focus();
        await page.keyboard.press('Enter');
        await expect(page.locator('[data-vimigallery-status]')).toHaveText(/^Map 2/);
        await expect(next).toBeFocused();
    });
});
