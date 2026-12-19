// Started by mcp.sh with the seeded ids and tokens of a throwaway Kanboard.
import assert from 'node:assert/strict';
import {execFileSync} from 'node:child_process';
import {readFileSync} from 'node:fs';
import {createRequire} from 'node:module';
import {join} from 'node:path';

const {chromium} = createRequire(import.meta.url)(process.env.PLAYWRIGHT || 'playwright');
const seed = JSON.parse(readFileSync(process.argv[2], 'utf8'));
const origin = 'http://127.0.0.1:' + Number(process.env.MCP_TEST_PORT);

async function rpc(as, method, params = {}, path = '/admin') {
    const res = await fetch(origin + '/mcp' + path, {
        method: 'POST', redirect: 'error', signal: AbortSignal.timeout(20000),
        headers: {'Content-Type': 'application/json', Authorization: 'Bearer ' + seed[as]},
        body: JSON.stringify({jsonrpc: '2.0', id: 1, method, params})
    });
    return res.status === 200 ? res.json() : {status: res.status};
}
async function list(as, path) {
    const {result} = await rpc(as, 'tools/list', {}, path);
    return Object.fromEntries(result.tools.map(tool => [tool.name, tool]));
}
async function call(as, name, args, path) {
    const {result, error, status} = await rpc(as, 'tools/call', {name, arguments: args}, path);
    if (status) return {status};
    if (error) return {error: error.message, code: error.code};
    const text = result.content[0].text;
    return result.isError ? {error: text, code: result.structuredContent?.code} : {value: JSON.parse(text)};
}
async function login(browser, username) {
    const context = await browser.newContext();
    const page = await context.newPage();
    page.setDefaultTimeout(8000);
    page.on('pageerror', error => assert.fail('page error: ' + error.message));
    await page.goto(origin);
    await page.locator('[name=username]').fill(username);
    await page.locator('[name=password]').fill(username === 'admin' ? 'admin' : seed.password);
    await page.getByRole('button', {name: 'Sign in'}).click();
    await page.waitForURL(url => !url.href.includes('login'));
    return page;
}
async function matrix(page, screen) {
    for (const [width, height] of [[1280, 800], [375, 812]]) {
        await page.setViewportSize({width, height});
        for (const colorScheme of ['light', 'dark']) {
            await page.emulateMedia({colorScheme});
            const name = [screen, width, colorScheme].join('-');
            if (process.env.SHOTS) {
                const input = await page.screenshot({fullPage: true});
                execFileSync('convert', ['png:-', '-strip', '-quality', '78', join(process.env.SHOTS, name + '.webp')], {input});
            }
            assert.ok(await page.evaluate(() => document.documentElement.scrollWidth <= innerWidth + 1), name + ' overflows');
        }
    }
    await page.setViewportSize({width: 1280, height: 800});
    await page.emulateMedia({colorScheme: 'light'});
}
function checkDefinition(tool, title) {
    assert.equal(tool.annotations.title ?? tool.title, title);
    const size = JSON.stringify(tool.inputSchema).length;
    assert.ok(size < 5000, tool.name + ' schema is ' + size + ' bytes');
    return tool.name + ' ' + size + ' B';
}

const TOOL = 'bulkdelete_preview';
const impact = (as, project_ids, path) => call(as, TOOL, {action: 'impact', project_ids}, path);
const mine = tools => Object.keys(tools).filter(name => name.startsWith('bulkdelete_'));

// Who sees what.
const admin = await list('admin');
assert.deepEqual(mine(admin), [TOOL]);
assert.deepEqual(mine(await list('reader')), [TOOL]);
for (const as of ['admin', 'reader', 'user']) assert.deepEqual(mine(await list(as, '')), []);
assert.equal(admin[TOOL].annotations.readOnlyHint, true);
console.log('PASS tools/list: admin 1, read-only 1, /mcp 0; schema', checkDefinition(admin[TOOL], 'Bulk project delete preview'));

// Denied calls and bad arguments.
assert.deepEqual(await impact('user', [seed.full]), {status: 403});
assert.equal((await impact('user', [seed.full], '')).error, 'unknown tool');
const refused = [[], [0], [-1], Array(51).fill(seed.full), ['a']];
for (const ids of refused) assert.equal((await impact('admin', ids)).code, -32602, JSON.stringify(ids));
console.log('PASS denied: a normal user, and', refused.length, 'bad lists refused with -32602');

// The counts, read with a read-only token.
const {value} = await impact('reader', [seed.full, 999, seed.full, seed.empty]);
assert.deepEqual(value.projects, [
    {name: 'Full', id: seed.full, tasks: 2, subtasks: 2, comments: 1, files: 2, bytes: 3072},
    {name: 'Empty', id: seed.empty, tasks: 0, subtasks: 0, comments: 0, files: 0, bytes: 0}
]);
assert.deepEqual(value.totals, {tasks: 2, subtasks: 2, comments: 1, files: 2, bytes: 3072});
assert.deepEqual(value.not_found, [999]);
assert.ok(value.confirm_url.startsWith(origin + '/'));
console.log('PASS impact with a read-only token:', JSON.stringify(value.totals), 'not_found', JSON.stringify(value.not_found));

const browser = await chromium.launch();
try {
    // A normal user may not open the link.
    const user = await login(browser, 'member');
    const denied = await user.goto(value.confirm_url);
    assert.equal(denied.status(), 403);
    assert.equal(await user.locator('#bpd-confirm-form').count(), 0);

    // The link opens a page. Only the exact word arms the button.
    const page = await login(browser, 'admin');
    await page.goto(value.confirm_url);
    const button = page.locator('#bpd-submit-btn');
    assert.equal(await button.isDisabled(), true);
    await page.locator('#bpd-confirm-input').fill('delete');
    assert.equal(await button.isDisabled(), true);
    await matrix(page, 'confirm');
    assert.equal((await impact('reader', [seed.full, seed.empty])).value.projects.length, 2, 'Opening the link changed something');
    await page.locator('#bpd-confirm-input').fill('DELETE');
    assert.equal(await button.isEnabled(), true);
    await button.click();
    await page.getByText('2 project(s) deleted.').waitFor();
    const left = (await impact('reader', [seed.full, seed.empty, seed.kept, seed.listed])).value;
    assert.deepEqual([left.not_found, left.projects.map(p => p.name)], [[seed.full, seed.empty], ['Kept', 'Listed']]);
    console.log('PASS link: 403 for a normal user; an admin types DELETE, 2 projects go and the others stay');

    // The modal on the project list still works with the same markup.
    await page.goto(origin + '/?controller=ProjectListController&action=show');
    await page.locator('#bpd-toggle').click();
    await page.locator(`[data-project-id="${seed.listed}"]`).check();
    await page.locator('#bpd-delete-btn').click();
    await page.locator('#bpd-modal #bpd-confirm-input').fill('DELETE');
    await page.locator('#bpd-modal #bpd-submit-btn').click();
    await page.getByText('1 project(s) deleted.').waitFor();
    assert.deepEqual((await impact('reader', [seed.listed, seed.kept])).value.not_found, [seed.listed]);
    console.log('PASS project list: selecting a project and confirming in the modal still deletes it');
} finally {
    await browser.close();
}
