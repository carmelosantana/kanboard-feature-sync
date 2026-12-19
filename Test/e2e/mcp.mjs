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

const PREVIEW = 'featuresync_preview', COPY = 'featuresync_copy';
const features = ['actions', 'tags', 'columns', 'categories', 'swimlanes'];
const args = {source_project_id: seed.source, target_project_ids: seed.targets, features};
const mine = tools => Object.keys(tools).filter(name => name.startsWith('featuresync_')).sort();

// Who sees what.
const admin = await list('admin');
assert.deepEqual(mine(admin), [COPY, PREVIEW]);
assert.deepEqual(mine(await list('reader')), [PREVIEW]);
for (const as of ['admin', 'reader', 'user']) assert.deepEqual(mine(await list(as, '')), []);
const sizes = [checkDefinition(admin[PREVIEW], 'Feature Sync preview'), checkDefinition(admin[COPY], 'Feature Sync copy')];
assert.equal(admin[PREVIEW].annotations.readOnlyHint, true);
assert.equal(admin[COPY].annotations.readOnlyHint, false);
console.log('PASS tools/list: admin 2, read-only 1, /mcp 0; schemas', sizes.join(', '));

// Denied calls.
assert.deepEqual(await call('user', PREVIEW, {action: 'compare', ...args}), {status: 403});
assert.equal((await call('user', COPY, {action: 'add_missing', ...args}, '')).error, 'unknown tool');
assert.equal((await call('reader', COPY, {action: 'add_missing', ...args})).error, 'unknown tool');
console.log('PASS denied: a normal user and a read-only copy');

// Arguments.
const refused = [{source_project_id: 999}, {target_project_ids: [seed.targets[0], 999]}, {target_project_ids: [seed.source]},
    {target_project_ids: []}, {target_project_ids: Array(21).fill(seed.targets[0])}, {features: []}, {features: ['users']}];
for (const change of refused) {
    for (const [tool, action] of [[PREVIEW, 'compare'], [COPY, 'add_missing']]) {
        assert.equal((await call('admin', tool, {action, ...args, ...change})).code, -32602, JSON.stringify(change));
    }
}
assert.equal((await call('admin', PREVIEW, {action: 'compare', ...args, mode: 'merge'})).code, -32602);
assert.match((await call('admin', COPY, {action: 'add_missing', ...args, source_project_id: 999})).error, /#999 does not exist/);
console.log('PASS arguments:', refused.length * 2 + 1, 'bad calls refused with -32602');

// Compare, copy, compare again.
const counts = value => value.targets.map(target => Object.fromEntries(Object.entries(target.features).map(([name, f]) => [name, f.add_count])));
const before = (await call('reader', PREVIEW, {action: 'compare', ...args})).value;
assert.deepEqual(counts(before), seed.targets.map(() => ({actions: 1, tags: 2, columns: 1, categories: 1, swimlanes: 1})));
assert.ok(!JSON.stringify(before).includes('private-subject'));
// The copy has no mode argument. One that is sent anyway must not turn it into a replace.
const copied = (await call('admin', COPY, {action: 'add_missing', ...args, mode: 'replace'})).value;
assert.deepEqual(copied.targets.map(target => target.added), counts(before));
assert.deepEqual(copied.targets.map(target => [target.status, target.actions_skipped]), seed.targets.map(() => ['ok', 0]));
const after = (await call('reader', PREVIEW, {action: 'compare', ...args})).value;
assert.equal(counts(after).flatMap(Object.values).reduce((a, b) => a + b), 0);
console.log('PASS compare, add_missing, compare again:', JSON.stringify(copied.targets[0].added), 'then 0 to add');

// McpServer's own tools see the copies.
const columns = async project_id => JSON.stringify((await call('admin', 'get_columns', {project_id: String(project_id)}, '')).value);
for (const project_id of seed.targets) {
    assert.match(await columns(project_id), /Backlog.*Review/);
    assert.match(JSON.stringify((await call('admin', 'board_read', {action: 'categories', project_id}, '')).value), /Bugs/);
}
assert.match(await columns(seed.targets[0]), /Shipped/);
console.log('PASS get_columns and board_read show the new column and category on both targets, next to their own');

// Replace: previewed over MCP, applied by a person, and the closed task stays.
const replace = (await call('admin', PREVIEW, {action: 'compare', ...args, target_project_ids: [seed.targets[0]], features: ['columns'], mode: 'replace'})).value;
assert.deepEqual(replace.targets[0].kept_columns, [{title: 'Shipped', tasks: 1}]);
assert.ok(!replace.targets[0].features.columns.remove.includes('Shipped'));
assert.ok(replace.settings_url.startsWith(origin + '/'));
const browser = await chromium.launch();
try {
    const page = await login(browser, 'admin');
    await page.goto(replace.settings_url);
    await page.locator('#fs-source-project').selectOption(String(seed.source));
    await page.locator('[name="features[]"][value=columns]').check();
    await page.locator('[name=sync_mode][value=replace]').check();
    await page.locator(`[name="target_project_ids[]"][value="${seed.targets[0]}"]`).check();
    await page.getByRole('button', {name: 'Continue to preview'}).click();
    await page.locator('.fs-risk-alert').getByText('Shipped').waitFor();
    await matrix(page, 'preview');
    await page.locator('#fs-confirmation').fill('replace');
    await page.locator('.fs-btn-apply').click();
    await page.getByText('Step 5: Apply Report').waitFor();
    await matrix(page, 'report');
    const task = await call('admin', 'get_task', {task_id: seed.closed}, '');
    assert.equal(task.value?.title, 'closed work', 'The closed task is gone: ' + task.error);
    assert.match(await columns(seed.targets[0]), /Shipped/);
} finally {
    await browser.close();
}
console.log('PASS replace: the settings link opens, a person applies it, and the closed task and its column stay');
