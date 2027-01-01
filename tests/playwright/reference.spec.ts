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
 * The reference maps of ViMi Pad in galleries of every source, as they are now and as copies.
 */

import {createRequire} from 'module';
import {join} from 'path';
import {expect, Locator, Page, test} from '@playwright/test';
import {login, readEnv, Reference, ReferenceMap, scriptsReady} from './support/env';

const env = readEnv();
const {maps, deviationsOf} = createRequire(__filename)(join(env.referenceDir, 'browser.js')) as Reference;
const suite = `playwright mod_vimigallery, Moodle ${process.env.VIMIPAD_MOODLE ?? ''}`.trim();
const url = (cmid: number, page = 'view'): string => `${env.baseURL}/mod/vimigallery/${page}.php?id=${cmid}&lang=en`;
const drawing = (page: Page): Locator => page.locator('.vimigallery-slide:not([hidden]) svg.vimipad-canvas');

/** Expect a map to look like its reference. The ids are others where the map came into an activity by an import. */
const expectReference = async(svg: Locator, map: ReferenceMap, path: string, byorder = false): Promise<void> => {
    await expect(svg.locator('.vimipad-canvas-node')).toHaveCount(map.stored.nodes.length, {timeout: 30_000});
    expect.soft(await deviationsOf(svg, map, suite, path, byorder), `${map.id}, ${path}`).toEqual([]);
};

for (const [name, cmid] of Object.entries(env.references)) {
    const work = maps.find(map => name.startsWith(`${map.id}, `));
    test(`M - ${name}`, async({page}) => {
        test.setTimeout(240_000);
        await login(page, env.baseURL, env.teacher);
        const shown = work ? [work] : maps;
        // An import gives new ids, a reference solution keeps those of its file.
        const byorder = !!work && !name.includes('reference');
        const path = work ? `activity, ${name.slice(work.id.length + 2)}` : name;
        await page.goto(url(cmid));
        await scriptsReady(page);
        for (const [i, map] of shown.entries()) {
            if (i > 0) {
                await page.locator('[data-vimigallery-next]').click();
                await expect(page.locator('[data-vimigallery-current]')).toHaveText(String(i + 1));
            }
            await expectReference(drawing(page), map, path, byorder);
        }
        // Neither the way back nor a reload changes a picture.
        if (!work) {
            await page.locator('[data-vimigallery-prev]').click();
            await expectReference(drawing(page), maps[maps.length - 2], `${path}, back`);
        }
        await page.reload();
        await expectReference(drawing(page), shown[0], `${path}, reloaded`, byorder);
        // One can look around in a gallery, and nothing else.
        const canvas = page.locator('.vimigallery-slide:not([hidden])');
        await expect(canvas.getByRole('button', {name: 'Fit to view', exact: true})).toBeVisible();
        for (const edit of ['Tidy up', 'Undo', 'Add node']) {
            await expect(canvas.getByRole('button', {name: edit, exact: true})).toHaveCount(0);
        }
    });
}

test('K1 - two maps of different forms side by side, moved independently', async({page}) => {
    await login(page, env.baseURL, env.student);
    const pairs = [['all-flow', 'structure-fishbone'], ['far', 'nested'], ['all-venn', 'all-timeline']];
    for (const [one, other] of pairs) {
        await page.goto(url(env.references.copies, 'compare'));
        for (const [side, id] of [['left', one], ['right', other]]) {
            const option = page.locator(`#cmp${side} option`, {hasText: id}).first();
            await page.locator(`#cmp${side}`).selectOption((await option.getAttribute('value'))!);
        }
        await page.getByRole('button', {name: /Compare/i}).click();
        const pane = (side: string): Locator => page.locator(`[data-compare-side="${side}"]`);
        await expectReference(pane('left').locator('svg.vimipad-canvas'), maps.find(map => map.id === one)!, 'compared, left');
        await expectReference(pane('right').locator('svg.vimipad-canvas'), maps.find(map => map.id === other)!, 'compared, right');
        // Zooming on one side leaves the other alone.
        const zoom = (side: string): Promise<number> =>
            pane(side).locator('svg.vimipad-canvas').evaluate(el => (el as SVGSVGElement).getScreenCTM()!.a);
        const right = await zoom('right');
        await pane('left').getByRole('button', {name: '100 % (regular size)', exact: true}).click();
        expect(await zoom('left')).toBeCloseTo(1, 2);
        expect(await zoom('right')).toBe(right);
    }
});
