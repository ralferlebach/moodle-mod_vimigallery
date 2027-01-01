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

/** Environment for the mod_vimigallery Playwright user stories. */

export interface TestUser {
    username: string;
    password: string;
    fullname: string;
}

export interface GalleryEnv {
    baseURL: string;
    /** The gallery activity path, e.g. /mod/vimigallery/view.php?id=42. */
    galleryPath: string;
    /** The gallery's course module id, for compare/arrange URLs. */
    cmid: string;
    /** The live gallery on unsubmitted group work, and the activity it shows. */
    workingCmid: string;
    storedCmid: string;
    padCmid: string;
    /** The workspaces of the two groups; the student belongs to group A. */
    workspaceA: string;
    workspaceB: string;
    /** The course, group B, and the gallery on the course page that is for group B only, with its maps. */
    course: string;
    groupB: string;
    planCmid: string;
    /** The map with more comments than a page shows. */
    talkItem: string;
    planItems: string[];
    /** The live gallery of answers in a quiz, or '' without the question type; its maps; group A, and its tutor. */
    answersCmid: string;
    answers: string[];
    groupA: string;
    tutor: TestUser;
    teacher: TestUser;
    student: TestUser;
    /** Path to the display-check gallery, or '' when not seeded. */
    displayPath: string;
    /** The folder of the reference maps, and the galleries that show them, by what they show. */
    referenceDir: string;
    references: Record<string, number>;
}

/**
 * Read the environment, throwing a clear error if the seed step has not run.
 *
 * @returns The resolved environment.
 */
export function readEnv(): GalleryEnv {
    const need = (name: string): string => {
        const value = process.env[name];
        if (!value) {
            throw new Error(
                `Missing ${name}. Run tests/playwright/seed.php first and export its output ` +
                `(see tests/playwright/README.md).`
            );
        }
        return value;
    };

    return {
        baseURL: process.env.VIMIGALLERY_BASE_URL ?? 'http://localhost:8000',
        galleryPath: need('VIMIGALLERY_PATH'),
        // The gallery holding one map in snapshot shape; optional so an older
        // seed still runs the other stories.
        displayPath: process.env.VIMIGALLERY_DISPLAY_PATH ?? '',
        referenceDir: need('VIMIPAD_REFERENCE_DIR'),
        references: JSON.parse(need('VIMIGALLERY_REFERENCES')),
        cmid: need('VIMIGALLERY_CMID'),
        workingCmid: need('VIMIGALLERY_WORKING_CMID'),
        storedCmid: need('VIMIGALLERY_STORED_CMID'),
        padCmid: need('VIMIGALLERY_PAD_CMID'),
        workspaceA: need('VIMIGALLERY_WORKSPACE_A'),
        workspaceB: need('VIMIGALLERY_WORKSPACE_B'),
        course: need('VIMIGALLERY_COURSE'),
        groupB: need('VIMIGALLERY_GROUP_B'),
        planCmid: need('VIMIGALLERY_PLAN_CMID'),
        talkItem: need('VIMIGALLERY_TALK_ITEM'),
        planItems: need('VIMIGALLERY_PLAN_ITEMS').split(','),
        answersCmid: process.env.VIMIGALLERY_ANSWERS_CMID ?? '',
        answers: (process.env.VIMIGALLERY_ANSWERS ?? '').split(','),
        groupA: need('VIMIGALLERY_GROUP_A'),
        tutor: {username: need('VIMIGALLERY_TUTOR'), password: need('VIMIGALLERY_TUTOR_PASS'), fullname: 'Uma Tutor'},
        teacher: {
            username: need('VIMIGALLERY_TEACHER'),
            password: need('VIMIGALLERY_TEACHER_PASS'),
            fullname: process.env.VIMIGALLERY_TEACHER_NAME ?? 'Tay Teacher',
        },
        student: {
            username: need('VIMIGALLERY_STUDENT'),
            password: need('VIMIGALLERY_STUDENT_PASS'),
            fullname: process.env.VIMIGALLERY_STUDENT_NAME ?? 'Sam Student',
        },
    };
}

/**
 * Log a user in through the standard Moodle login form.
 *
 * @param page The Playwright page.
 * @param baseURL The site base URL.
 * @param user The user to log in as.
 */
export async function login(page: import('@playwright/test').Page, baseURL: string, user: TestUser): Promise<void> {
    for (let attempt = 1; attempt <= 3; attempt++) {
        await page.goto(`${baseURL}/login/index.php`);
        // The login page's own script empties the password field when it starts, so
        // typing before it has run submits a blank password.
        await scriptsReady(page);
        await page.locator('#username').fill(user.username);
        await page.locator('#password').fill(user.password);
        // Sometimes that script starts later still, and Moodle answers a blank password
        // with its error message. So look for either outcome, and try again at once.
        await page.locator('#loginbtn').click();
        await page.locator('#loginerrormessage, body:not(.pagelayout-login)').first()
            .waitFor({state: 'attached', timeout: 30_000});
        if (await page.locator('#loginerrormessage').count() === 0) {
            return;
        }
    }
    throw new Error(`Moodle refused to log in ${user.username}.`);
}

/**
 * Wait until Moodle's scripts have started, so that buttons they bind react.
 *
 * @param page The Playwright page.
 */
export async function scriptsReady(page: import('@playwright/test').Page): Promise<void> {
    await page.waitForFunction(() => {
        const pending = (window as unknown as {M?: {util?: {pending_js?: unknown[]}}}).M?.util?.pending_js;
        return document.readyState === 'complete' && Array.isArray(pending) && pending.length === 0;
    }, undefined, {timeout: 30_000});
}

/**
 * Call a web service from the user's own session, as the page's scripts do.
 *
 * @param page A page of the logged-in user on this site.
 * @param methodname The web service.
 * @param args Its arguments.
 * @returns The answer, or the error code if it was refused.
 */
export async function callService<T>(
    page: import('@playwright/test').Page, methodname: string, args: Record<string, unknown>
): Promise<{data?: T; errorcode?: string}> {
    return page.evaluate(async ([method, methodargs]) => {
        const cfg = (window as unknown as {M: {cfg: {wwwroot: string; sesskey: string}}}).M.cfg;
        const response = await fetch(`${cfg.wwwroot}/lib/ajax/service.php?sesskey=${cfg.sesskey}`, {
            method: 'POST', body: JSON.stringify([{index: 0, methodname: method, args: methodargs}]),
        });
        const [answer] = await response.json();
        return answer.error ? {errorcode: answer.exception.errorcode} : {data: answer.data};
    }, [methodname, args] as [string, Record<string, unknown>]);
}

/** A reference map of ViMi Pad, and how to compare a drawing with it. See its tests/fixtures/representation/browser.js. */
export interface ReferenceMap {id: string; profile: string; stored: {nodes: object[]}}
export interface Reference {
    maps: ReferenceMap[];
    deviationsOf: (
        svg: import('@playwright/test').Locator, map: ReferenceMap, suite: string, path: string, byorder?: boolean
    ) => Promise<string[]>;
}
