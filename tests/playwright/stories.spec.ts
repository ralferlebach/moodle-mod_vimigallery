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
 * User-story browser tests for mod_vimigallery, grouped by role. Each test
 * records a video on every run - see playwright.config.ts. Requires a seeded,
 * running site (see seed.php).
 */

import {test, expect, Browser, Locator, Page} from '@playwright/test';
import {readEnv, login, callService, scriptsReady, TestUser} from './support/env';

const env = readEnv();

/** Open the gallery in English so labels resolve regardless of site language. */
function galleryUrl(env: ReturnType<typeof readEnv>): string {
    const sep = env.galleryPath.includes('?') ? '&' : '?';
    return `${env.baseURL}${env.galleryPath}${sep}lang=en`;
}

/** Open a page as a user in a context of its own. */
async function pageAs(browser: Browser, user: TestUser): Promise<Page> {
    const page = await (await browser.newContext()).newPage();
    await login(page, env.baseURL, user);
    return page;
}

/** The slide on show, and a node in it. */
const slide = (page: Page) => page.locator('.vimigallery-slide:not([hidden])');
const nodeIn = (page: Page, label: string) => slide(page).locator('.vimipad-canvas-node', {hasText: label}).first();

/** Open a gallery page and wait until its buttons react. */
async function openGallery(page: Page, url: string): Promise<void> {
    await page.goto(url);
    await scriptsReady(page);
}

/** The teacher takes somebody into a group or out of it, on the page of Moodle for that. */
async function changeMember(teacher: Page, group: string, user: TestUser, way: 'add' | 'remove'): Promise<void> {
    await teacher.goto(`${env.baseURL}/group/members.php?group=${group}&lang=en`);
    await scriptsReady(teacher);
    const option = teacher.locator(`#${way}select option`, {hasText: user.fullname});
    await teacher.locator(`#${way}select`).selectOption((await option.getAttribute('value'))!);
    await teacher.locator(`#${way}`).click();
    await expect(option).toHaveCount(0);
}

test.describe('mod_vimigallery - Teacher stories', () => {
    // T1: the gallery was created with comments and compare on - the teacher
    // confirms both surfaces are present on the page they configured.
    test('T1 - a gallery offers comments and the compare view', async ({page}) => {
        await login(page, env.baseURL, env.teacher);
        await page.goto(galleryUrl(env));
        await expect(page.getByRole('link', {name: /Compare/i}).first()).toBeVisible({timeout: 20_000});
        await expect(page.locator('[data-comment-submit]').first()).toBeVisible({timeout: 20_000});
    });

    // T2: a teacher hides a map; it is gone for students, on the page and for a
    // direct request, until it is shown again.
    test('T2 - a hidden map is out of reach for students until it is shown again', async ({browser}) => {
        const teacher = await pageAs(browser, env.teacher);
        const arrange = `${env.baseURL}/mod/vimigallery/arrange.php?id=${env.cmid}&lang=en`;
        const student = await pageAs(browser, env.student);
        await openGallery(student, galleryUrl(env));
        await expect(nodeIn(student, 'Water cycle')).toBeVisible({timeout: 30_000});
        await expect(student.locator('.vimigallery-counter')).toContainText('1 / 2');

        await teacher.goto(arrange);
        const row = teacher.locator('[data-itemid]').first();
        const itemid = Number(await row.getAttribute('data-itemid'));
        await row.locator('form:has(input[value="hide"]) button').click();
        const show = teacher.locator(`[data-itemid="${itemid}"] form:has(input[value="show"]) button`);
        await expect(show).toBeVisible();
        try {
            await openGallery(student, galleryUrl(env));
            await expect(nodeIn(student, 'Food web')).toBeVisible({timeout: 30_000});
            await expect(student.locator('.vimigallery-slide')).toHaveCount(1);
            await expect(student.locator('body')).not.toContainText('Water cycle');
            const args = {cmid: Number(env.cmid), itemid: String(itemid)};
            expect((await callService(student, 'mod_vimigallery_get_item', args)).errorcode).toBe('invaliditem');
            const comment = {cmid: Number(env.cmid), itemid, content: 'Not possible'};
            expect((await callService(student, 'mod_vimigallery_post_comment', comment)).errorcode).toBe('invaliditem');
            // Curating is not for students either.
            await student.goto(arrange);
            await expect(student.locator('form:has(input[value="hide"])')).toHaveCount(0);
        } finally {
            await show.click();
        }
        await openGallery(student, galleryUrl(env));
        await expect(nodeIn(student, 'Water cycle')).toBeVisible({timeout: 30_000});
        await teacher.context().close();
        await student.context().close();
    });

    // T3: an order that could not be stored does not stay on the page. The next attempt counts, and what is on
    // the page is what is there after loading it again.
    test('T3 - a lost order goes back to the stored one, and the next attempt counts', async ({browser}) => {
        const teacher = await pageAs(browser, env.teacher);
        const arrange = `${env.baseURL}/mod/vimigallery/arrange.php?id=${env.cmid}&lang=en`;
        const order = () => teacher.locator('.vimigallery-arrange-list > [data-itemid]')
            .evaluateAll(rows => rows.map(row => (row as HTMLElement).dataset.itemid));
        const failure = teacher.locator('#region-main').getByRole('alert');
        // Drag the first map below the second.
        const drag = async() => {
            const [first, second] = [0, 1].map(i => teacher.locator('.vimigallery-arrange-list > [data-itemid]').nth(i));
            const from = (await first.locator('.vimigallery-drag-handle').boundingBox())!;
            const to = (await second.boundingBox())!;
            await teacher.mouse.move(from.x + from.width / 2, from.y + from.height / 2);
            await teacher.mouse.down();
            await teacher.mouse.move(from.x + from.width / 2, to.y + to.height / 2, {steps: 8});
            await teacher.mouse.move(from.x + from.width / 2, to.y + to.height - 2, {steps: 8});
            await teacher.mouse.up();
        };
        const open = async() => {
            await teacher.goto(arrange);
            await scriptsReady(teacher);
        };
        await open();
        const before = await order();
        expect(before.length).toBe(2);
        const after = [...before].reverse();

        const service = '**/lib/ajax/service.php**mod_vimigallery_reorder**';
        await teacher.route(service, route => route.abort('internetdisconnected'));
        const lost = teacher.waitForEvent('requestfailed', request => request.url().includes('mod_vimigallery_reorder'));
        await drag();
        await lost;
        await expect(failure).toHaveText(/\w/);
        expect(await order()).toEqual(before);
        await teacher.unroute(service);
        await open();
        expect(await order()).toEqual(before);

        try {
            for (const expected of [after, before]) {
                const saved = teacher.waitForResponse(response => response.url().includes('mod_vimigallery_reorder'));
                await drag();
                expect((await (await saved).json())[0].error).toBe(false);
                expect(await order()).toEqual(expected);
                await expect(failure).toHaveCount(0);
                await open();
                expect(await order()).toEqual(expected);
            }
        } finally {
            await teacher.context().close();
        }
    });
});

test.describe('mod_vimigallery - Student stories', () => {
    // S1: a comment is stored with its author and its map, and typing it does not
    // turn the page of the album.
    test('S1 - a comment stays with its map and survives a reload', async ({page}) => {
        await login(page, env.baseURL, env.student);
        await openGallery(page, galleryUrl(env));

        const text = 'Great map ' + Date.now();
        const input = slide(page).locator('[data-comment-input]');
        await input.fill(text);
        await input.press('ArrowRight');
        await input.press('ArrowLeft');
        await expect(page.locator('[data-vimigallery-current]')).toHaveText('1');
        await slide(page).locator('[data-comment-submit]').click();
        await expect(slide(page).locator('.vimigallery-comment', {hasText: text})).toHaveCount(1);
        await expect(input).toHaveValue('');

        await openGallery(page, galleryUrl(env));
        const stored = slide(page).locator('.vimigallery-comment', {hasText: text});
        await expect(stored).toHaveCount(1);
        await expect(stored).toContainText(env.student.fullname);
        await page.locator('[data-vimigallery-next]').click();
        await expect(slide(page).locator('.vimigallery-comment', {hasText: text})).toHaveCount(0);
    });

    // S4: without a connection nothing is lost and nobody has to guess.
    test('S4 - a comment that cannot be sent says so and can be sent again', async ({page, context}) => {
        await login(page, env.baseURL, env.student);
        await openGallery(page, galleryUrl(env));
        const text = `Again <3 ${Date.now().toString(36)}`;
        const input = slide(page).locator('[data-comment-input]');
        const send = slide(page).locator('[data-comment-submit]');
        const sent = slide(page).locator('.vimigallery-comment', {hasText: text});
        await input.fill(text);
        await context.setOffline(true);
        await send.click();
        await expect(slide(page).getByRole('alert')).toContainText('An error occurred whilst communicating with the server');
        await expect(input).toHaveValue(text);
        await expect(sent).toHaveCount(0);
        await context.setOffline(false);
        await send.click();
        await expect(sent).toHaveCount(1);
        await expect(slide(page).getByRole('alert')).toHaveCount(0);
        await expect(input).toHaveValue('');
    });

    // S5: a map that has been talked about for long shows the latest comments. The others are a click away, and
    // whoever does not belong to the course gets none of them.
    test('S5 - of many comments the latest are in the album, and all of them on a page of their own', async ({page}) => {
        await login(page, env.baseURL, env.student);
        await openGallery(page, galleryUrl(env));
        await expect(slide(page).getByRole('link', {name: /Show all .* comments/})).toHaveCount(0);
        await page.locator('[data-vimigallery-next]').click();
        const old = (within: Locator | Page) => within.locator('.vimigallery-comment', {hasText: 'Old comment no.'});
        await expect(old(slide(page)).last()).toContainText('Old comment no. 120 <b>');
        expect(await old(slide(page)).count()).toBeLessThanOrEqual(50);
        const mine = 'The newest ' + Date.now().toString(36);
        await slide(page).locator('[data-comment-input]').fill(mine);
        await slide(page).locator('[data-comment-submit]').click();
        await expect(slide(page).locator('.vimigallery-comment').last()).toContainText(mine);

        await slide(page).getByRole('link', {name: /Show all \d+ comments/}).click();
        await expect(old(page)).toHaveCount(50);
        await expect(old(page).first()).toContainText('Old comment no. 1 <b>');
        const address = page.url();
        await page.getByRole('link', {name: /Page 3/}).first().click();
        await expect(old(page).last()).toContainText('Old comment no. 120 <b>');
        await expect(page.locator('.vimigallery-comment', {hasText: mine})).toHaveCount(1);
        await page.getByRole('link', {name: 'Back to Class album'}).click();
        await expect(page.locator('.vimigallery')).toBeVisible();

        // The address is of no use to anybody else, and neither is it for another map.
        await page.goto(address.replace(/item=\d+/, 'item=1'));
        await expect(old(page)).toHaveCount(0);
        await expect(page.locator('body')).toContainText('That map does not belong to this gallery');
    });

    // S3: the second map is not in the page; it is fetched when it is needed.
    // Labels are text in both, whatever they contain.
    test('S3 - the next map is fetched and is a different one', async ({page}) => {
        const markup = ' detail <img src="x" onerror="window.vimiattack = 1"> & a<b';
        const harmless = async (title: string) => {
            await expect(nodeIn(page, title + markup)).toBeVisible({timeout: 30_000});
            await expect(page.locator('img[src="x"]')).toHaveCount(0);
            expect(await page.evaluate(() => (window as unknown as {vimiattack?: number}).vimiattack)).toBeUndefined();
        };
        await login(page, env.baseURL, env.student);
        await openGallery(page, galleryUrl(env));
        await expect(nodeIn(page, 'Water cycle')).toBeVisible({timeout: 30_000});
        await harmless('Water cycle');
        await page.locator('[data-vimigallery-next]').click();
        await expect(nodeIn(page, 'Food web')).toBeVisible({timeout: 30_000});
        await harmless('Food web');
        await expect(page.locator('[data-vimigallery-current]')).toHaveText('2');
        await expect(slide(page).locator('.vimipad-canvas-node', {hasText: 'Water cycle'})).toHaveCount(0);
        await page.locator('.vimigallery').press('ArrowLeft');
        await expect(nodeIn(page, 'Water cycle')).toBeVisible();
    });

    // S2: a student opens the compare view and picks two maps to see side by side.
    test('S2 - a student compares two maps side by side', async ({page}) => {
        await login(page, env.baseURL, env.student);
        await page.goto(`${env.baseURL}/mod/vimigallery/compare.php?id=${env.cmid}&lang=en`);

        // Two selectors are offered; choose the first real map on each side.
        const left = page.locator('#cmpleft');
        const right = page.locator('#cmpright');
        await expect(left).toBeVisible({timeout: 20_000});
        // The first option is the "Choose a map..." placeholder; real maps follow.
        // Wait until at least two real maps are available, then select by value so
        // the choice does not depend on option order.
        // One placeholder option plus the gallery's maps. The seed creates two,
        // so at least three options must be present before selecting.
        await expect
            .poll(async () => left.locator('option').count(), {
                timeout: 20_000,
                message: 'compare selector should offer the placeholder plus at least two maps',
            })
            .toBeGreaterThanOrEqual(3);
        const values: string[] = await left.locator('option').evaluateAll(
            (els) => els.map((el) => (el as HTMLOptionElement).value).filter((v) => v !== '')
        );
        await left.selectOption(values[0]);
        await right.selectOption(values[1]);
        await page.getByRole('button', {name: /Compare/i}).click();

        // Each side draws the map that was chosen for it, and nothing can be edited.
        const pane = (side: string) => page.locator(`[data-compare-side="${side}"]`);
        await expect(pane('left').locator('.vimipad-canvas-node', {hasText: 'Water cycle'}).first()).toBeVisible({timeout: 30_000});
        await expect(pane('right').locator('.vimipad-canvas-node', {hasText: 'Food web'}).first()).toBeVisible({timeout: 30_000});
        await expect(pane('left').locator('.vimipad-canvas-node', {hasText: 'Food web'})).toHaveCount(0);
        await expect(pane('right').locator('.vimipad-canvas-node', {hasText: 'Water cycle'})).toHaveCount(0);
        for (const side of ['left', 'right']) {
            await expect(pane(side).locator('.vimipad-canvas-node')).toHaveCount(2);
            const first = (await pane(side).locator('.vimipad-canvas-node').nth(0).boundingBox())!;
            const second = (await pane(side).locator('.vimipad-canvas-node').nth(1).boundingBox())!;
            expect(Math.abs(first.x - second.x) + Math.abs(first.y - second.y)).toBeGreaterThan(20);
        }
        await expect(page.locator('#vimipad-node-label')).toHaveCount(0);
        // The two maps share no concept, only the wording of their relation, so
        // they are reported as hardly alike.
        const similarity = Number(/(\d+)\s?%/.exec(await page.locator('.vimigallery-similarity').innerText())![1]);
        expect(similarity).toBeLessThan(20);
    });
});

test.describe('mod_vimigallery - a map is shown as its author drew it', () => {
    test.skip(env.displayPath === '', 'No display-check gallery seeded.');

    // The display gallery holds a map in snapshot shape: positions decoded under
    // "layout", directions as the database string "1". A gallery once redrew such
    // a map with an invented layout and without arrowheads.
    test('D1 - positions and arrowheads match the stored map', async ({page}) => {
        await login(page, env.baseURL, env.student);
        await page.goto(`${env.baseURL}${env.displayPath}&lang=en`);

        const node = (label: string) => page.locator('.vimipad-canvas-node', {hasText: label}).first();
        await expect(node('Pump')).toBeVisible({timeout: 30_000});

        // The three nodes were stored on one horizontal line, left to right. No
        // fallback layout produces that, so this fails if the stored positions
        // were not used.
        const centre = async (label: string) => {
            const box = (await node(label).boundingBox())!;
            return {x: box.x + box.width / 2, y: box.y + box.height / 2};
        };
        const pump = await centre('Pump');
        const valve = await centre('Valve');
        const tank = await centre('Tank');
        expect(Math.abs(pump.y - valve.y)).toBeLessThan(4);
        expect(Math.abs(valve.y - tank.y)).toBeLessThan(4);
        expect(pump.x).toBeLessThan(valve.x);
        expect(valve.x).toBeLessThan(tank.x);

        // Both relations are directed and must keep their arrowheads.
        await expect(page.locator('svg.vimipad-canvas [marker-end]')).toHaveCount(2);

        // A viewer gets no editing form.
        await expect(page.locator('#vimipad-node-label')).toHaveCount(0);
    });
});


test.describe('mod_vimigallery - the current working state', () => {
    const url = `${env.baseURL}/mod/vimigallery/view.php?id=${env.workingCmid}&lang=en`;

    test('W1 - unsubmitted group maps are shown, and follow an edit', async ({browser}) => {
        const page = await pageAs(browser, env.teacher);
        await openGallery(page, url);
        await expect(page.locator('.vimigallery-counter')).toContainText('1 / 2');
        await expect(slide(page).locator('.vimigallery-author')).toHaveText('Group A');
        await expect(slide(page).locator('.vimigallery-workingstate')).toHaveText('Working state');
        await expect(nodeIn(page, 'Idea of A')).toBeVisible({timeout: 30_000});
        await page.locator('[data-vimigallery-next]').click();
        await expect(slide(page).locator('.vimigallery-author')).toHaveText('Group B');
        await expect(nodeIn(page, 'Idea of B')).toBeVisible({timeout: 30_000});

        // The student adds something to the map of group A, in the activity itself.
        const student = await pageAs(browser, env.student);
        await student.goto(`${env.baseURL}/mod/vimipad/view.php?id=${env.padCmid}&lang=en`);
        const label = 'Fresh ' + Date.now();
        const add = student.getByRole('group', {name: /Add concept/i});
        await add.getByLabel(/Concept label/i).fill(label);
        await add.getByRole('button', {name: /^Add$/}).click();
        await expect(student.locator('.vimipad-canvas-node', {hasText: label})).toBeVisible();
        await student.waitForLoadState('networkidle').catch(() => undefined);

        await expect(async() => {
            await openGallery(page, url);
            await expect(nodeIn(page, label)).toBeVisible({timeout: 5_000});
        }).toPass({timeout: 30_000});
        await page.locator('[data-vimigallery-next]').click();
        await expect(nodeIn(page, 'Idea of B')).toBeVisible({timeout: 30_000});
        await expect(slide(page).locator('.vimipad-canvas-node')).toHaveCount(1);
        await student.context().close();
        await page.context().close();
    });

    test('W2 - a student sees their own group only', async ({browser}) => {
        const page = await pageAs(browser, env.student);
        await openGallery(page, url);
        await expect(nodeIn(page, 'Idea of A')).toBeVisible({timeout: 30_000});
        await expect(page.locator('.vimigallery-slide')).toHaveCount(1);
        await expect(page.locator('body')).not.toContainText('Group B');
        const get = (workspace: string) => callService<{mapjson: string}>(
            page, 'mod_vimigallery_get_item', {cmid: Number(env.workingCmid), itemid: `vpw${workspace}`}
        );
        expect((await get(env.workspaceA)).data!.mapjson).toContain('Idea of A');
        expect((await get(env.workspaceB)).errorcode).toBe('invaliditem');
        await page.context().close();
    });

    test('W3 - stored copies stay closed to other groups as well', async ({browser}) => {
        const stored = `${env.baseURL}/mod/vimigallery/view.php?id=${env.storedCmid}&lang=en`;
        const teacher = await pageAs(browser, env.teacher);
        await openGallery(teacher, stored);
        await expect(teacher.locator('.vimigallery-counter')).toContainText('1 / 2');
        await expect(nodeIn(teacher, 'Idea of A')).toBeVisible({timeout: 30_000});
        await teacher.locator('[data-vimigallery-next]').click();
        await expect(nodeIn(teacher, 'Idea of B')).toBeVisible({timeout: 30_000});
        const other = await slide(teacher).locator('[data-itemid]').getAttribute('data-itemid');
        expect(Number(other)).toBeGreaterThan(0);

        const student = await pageAs(browser, env.student);
        await openGallery(student, stored);
        await expect(nodeIn(student, 'Idea of A')).toBeVisible({timeout: 30_000});
        await expect(student.locator('.vimigallery-slide')).toHaveCount(1);
        await expect(student.locator('body')).not.toContainText('Group B');
        const answer = await callService<{mapjson: string}>(
            student, 'mod_vimigallery_get_item', {cmid: Number(env.storedCmid), itemid: other!}
        );
        expect(answer.errorcode).toBe('invaliditem');
        await student.goto(stored.replace('view.php', 'arrange.php'));
        await expect(student.locator('body')).not.toContainText('Group B');
        await student.context().close();
        await teacher.context().close();
    });
});

test.describe('mod_vimigallery - a gallery as part of the course page', () => {
    // The course page names the gallery and the group it is for. What is in it does not
    // leave the server until somebody belongs to the group, and no longer than that.
    test('C1 - maps, names and comments are only for those who may open the gallery', async ({browser}) => {
        test.setTimeout(120_000);
        const course = `${env.baseURL}/course/view.php?id=${env.course}&lang=en`;
        const teacher = await pageAs(browser, env.teacher);
        const student = await pageAs(browser, env.student);
        // Moodle greets people on their first course page with a tour that covers it.
        await student.addLocatorHandler(
            student.locator('[data-flexitour="container"] [data-role="end"]'), async button => button.click()
        );
        const received: Promise<string>[] = [];
        student.on('response', response => {
            if (/json|html/.test(response.headers()['content-type'] ?? '')) {
                received.push(response.text().catch(() => ''));
            }
        });
        const activity = student.locator(`#module-${env.planCmid}`);
        const get = (itemid: string) => callService<{mapjson: string}>(
            student, 'mod_vimigallery_get_item', {cmid: Number(env.planCmid), itemid}
        );
        const post = (content: string) => callService(
            student, 'mod_vimigallery_post_comment', {cmid: Number(env.planCmid), itemid: Number(env.planItems[0]), content}
        );
        const closed = async() => {
            await openGallery(student, course);
            await expect(activity).toContainText('For the other group');
            await expect(activity).toContainText('Group B');
            await expect(activity.locator('.vimigallery')).toHaveCount(0);
            for (const item of env.planItems) {
                expect((await get(item)).errorcode).toBe('requireloginerror');
            }
            expect((await post('Not possible')).errorcode).toBe('requireloginerror');
        };

        await closed();
        expect((await Promise.all(received)).join('\n').toLowerCase()).not.toContain('confidential');

        // The teacher takes the student into the group: now everything works, a comment included.
        await changeMember(teacher, env.groupB, env.student, 'add');
        await openGallery(student, course);
        await activity.locator('.vimigallery').scrollIntoViewIfNeeded();
        const own = (label: string) => activity.locator('.vimigallery-slide:not([hidden]) .vimipad-canvas-node', {hasText: label});
        await expect(own('First confidential idea')).toHaveCount(1, {timeout: 30_000});
        const text = `x < 5 & "y" <b>so</b> <img src="x" onerror="window.vimiattack = 1"> 水 ${Date.now()}`;
        const comment = activity.locator('.vimigallery-slide:not([hidden]) .vimigallery-comment', {hasText: text});
        await activity.locator('.vimigallery-slide:not([hidden]) [data-comment-input]').fill(text);
        await activity.locator('.vimigallery-slide:not([hidden]) [data-comment-submit]').click();
        await expect(comment).toHaveCount(1);
        await openGallery(student, course);
        await expect(comment).toHaveCount(1);
        await expect(student.locator('img[src="x"]')).toHaveCount(0);
        expect(await student.evaluate(() => (window as unknown as {vimiattack?: number}).vimiattack)).toBeUndefined();
        await expect(own('First confidential idea')).toHaveCount(1, {timeout: 30_000});

        // While the page is still open the student leaves the group. The next map has come in advance,
        // the one after it stays away.
        await changeMember(teacher, env.groupB, env.student, 'remove');
        received.length = 0;
        await activity.locator('[data-vimigallery-next]').click();
        await expect.poll(async() => (await Promise.all(received)).join('\n')).toContain('requireloginerror');
        await student.keyboard.press('Escape');
        await activity.locator('.vimigallery').press('ArrowRight');
        await expect(activity.locator('[data-vimigallery-current]')).toHaveText('3');
        await expect(activity.locator('.vimipad-canvas-node', {hasText: 'Third confidential idea'})).toHaveCount(0);
        await closed();
        expect((await Promise.all(received)).join('\n').toLowerCase()).not.toContain('confidential');
        await student.context().close();
        await teacher.context().close();
    });
});

test.describe('mod_vimigallery - answers of a quiz', () => {
    test.skip(env.answersCmid === '', 'The question type ViMi Pad is not installed.');

    // The quiz has separate groups, and a tutor sees the answers of their own group only.
    test('Q1 - each place shows its own map or says why not, and access ends with the group', async ({browser}) => {
        test.setTimeout(120_000);
        const url = `${env.baseURL}/mod/vimigallery/view.php?id=${env.answersCmid}&lang=en`;
        const teacher = await pageAs(browser, env.teacher);
        const tutor = await pageAs(browser, env.tutor);
        const received: Promise<string>[] = [];
        tutor.on('response', response => {
            if (/json|html/.test(response.headers()['content-type'] ?? '')) {
                received.push(response.text().catch(() => ''));
            }
        });
        const get = (itemid: string) => callService<{mapjson: string}>(
            tutor, 'mod_vimigallery_get_item', {cmid: Number(env.answersCmid), itemid}
        );
        const next = tutor.locator('[data-vimigallery-next]');
        const nodes = slide(tutor).locator('.vimipad-canvas-node');
        const failure = slide(tutor).getByRole('alert');
        const words = ['First', 'Second', '', 'Fourth', 'Fifth', 'Sixth'];
        // The place on show has this map and no other one, or this message and no map.
        const shows = async(number: number, message?: RegExp) => {
            await expect(tutor.locator('[data-vimigallery-current]')).toHaveText(String(number));
            if (message) {
                await expect(failure).toHaveText(message);
                await expect(nodes).toHaveCount(0);
                return;
            }
            await expect(nodes).toHaveCount(1, {timeout: 30_000});
            await expect(nodes).toContainText(`${words[number - 1]} answer`);
            await expect(failure).toHaveCount(0);
        };

        // The second is written as older data can be. The third is damaged, and the ones after it are as good as ever.
        await openGallery(tutor, url);
        await expect(tutor.locator('.vimigallery-counter')).toContainText('1 / 6');
        await shows(1);
        await next.click();
        await shows(2);
        await next.click();
        await shows(3, /map/i);
        await next.click();
        await shows(4);
        expect((await get(env.answers[2])).errorcode).toBe('error:invalidmapvalue');
        expect((await get(env.answers[5])).data!.mapjson).toContain('Sixth answer');

        // While the gallery is open, the tutor is taken out of the group. The fifth map has come in advance. The
        // last one is asked for now, and stays away.
        await changeMember(teacher, env.groupA, env.tutor, 'remove');
        try {
            await tutor.waitForLoadState('networkidle');
            received.length = 0;
            await next.click();
            await shows(5);
            await expect.poll(async() => (await Promise.all(received)).join('\n')).toContain('invaliditem');
            await next.click();
            await shows(6, /\w/);
            for (const item of env.answers) {
                expect((await get(item)).errorcode).toBe('invaliditem');
            }
            await openGallery(tutor, url);
            await expect(tutor.locator('.vimigallery-slide')).toHaveCount(0);
            await tutor.goto(url.replace('view.php', 'compare.php') + `&left=${env.answers[0]}&right=${env.answers[1]}`);
            await expect(tutor.locator('.vimipad-canvas-node')).toHaveCount(0);
            const leaked = (await Promise.all(received)).join('\n');
            expect(leaked).not.toMatch(/(First|Second|Third|Fourth|Fifth|Sixth) answer/);
        } finally {
            await changeMember(teacher, env.groupA, env.tutor, 'add');
        }

        // Back in the group everything is where it was.
        await openGallery(tutor, url);
        await shows(1);
        for (const number of [2, 3, 4, 5, 6]) {
            await next.click();
            await shows(number, number === 3 ? /map/i : undefined);
        }
        await tutor.context().close();
        await teacher.context().close();
    });
});
