import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { after, before, beforeEach, test } from 'node:test';
import { chromium } from 'playwright';

const build = 'resources/dist/build';
const manifest = JSON.parse(readFileSync(build + '/manifest.json'));
let browser, page;

before(async () => { browser = await chromium.launch(); });
after(async () => { await browser?.close(); });

beforeEach(async (t) => {
    page = await browser.newPage();
    page.setDefaultTimeout(3000);
    const errors = [];
    page.on('pageerror', error => errors.push(error.message));
    t.after(async () => {
        await page.close();
        assert.deepEqual(errors, []);
    });

    // Mount the shipped page. Stand in for the control panel and hold each
    // selection request until the test explicitly completes it.
    await page.setContent('<div id="app"></div>');
    await page.addScriptTag({ path: 'node_modules/vue/dist/vue.global.prod.js' });
    await page.evaluate(() => {
        const wrapper = { template: '<div><slot /></div>' };
        window.requests = [];
        window.posts = [];
        window.__STATAMIC__ = {
            api: { inertia: { register(name, component) {
                if (name === 'sweep/Sweep') window.Sweep = component;
            } } },
            inertia: {
                Head: () => null,
                usePoll: () => ({ stop() {} }),
                router: {
                    post: (url) => posts.push(url),
                },
            },
            ui: {
                Header: wrapper, Panel: wrapper, PanelHeader: wrapper, Card: wrapper,
                Text: wrapper, Heading: wrapper, Badge: wrapper,
                Alert: { props: ['text'], template: '<div>{{ text }}</div>' },
                Button: { props: ['text'], template: '<button>{{ text }}</button>' },
                Checkbox: {
                    props: ['modelValue'],
                    template: `<input type="checkbox" :checked="modelValue" @change="$emit('update:modelValue', $event.target.checked)">`,
                },
            },
        };
    });
    await page.addScriptTag({ path: build + '/' + manifest['resources/js/cp.js'].file });
    await page.evaluate(() => {
        const data = [0, 1].map(index => ({
            index, selected: true, splits: [],
            changes: [{ hits: [{ selected: true }, { selected: true }] }],
        }));
        const app = Vue.createApp(Sweep, {
            sweep: {
                status: 'previewed', items: 2,
                tally: { searched: 2, matches: 4, matched_items: 2, splits: 0, skipped_for_permission: 0 },
            },
            mayApply: true, items: { data, page: 1, pages: 2, total: 2 },
            urls: { select: '/selection', apply: '/apply' },
        });
        app.config.errorHandler = error => { throw error; };
        Object.assign(app.config.globalProperties, {
            __: key => key, __n: key => key,
            $axios: { patch: (url, payload) => new Promise((resolve, reject) => {
                requests.push({ payload, succeed: (status = 204) => resolve({ status }), reject });
            }) },
        });
        app.mount('#app');
        window.leave = () => app.unmount();
    });
});

async function confirmApply() {
    await page.locator('[data-sweep-focus="open-apply"]').click();
    await page.locator('[data-sweep-focus="confirm-apply"]').click();
}

test('Apply waits for a pending deselection and submits only once', async () => {
    await page.getByRole('checkbox').nth(1).uncheck();
    assert.equal(await page.getByText('sweep::messages.next').isDisabled(), true);
    await confirmApply();
    assert.deepEqual(await page.evaluate(() => posts), []);
    assert.equal(await page.getByRole('checkbox').first().isDisabled(), true);
    assert.equal(await page.locator('[data-sweep-focus="confirm-apply"]').isDisabled(), true);
    await page.evaluate(() => requests[0].succeed());
    await page.waitForFunction(() => posts.length > 0);
    assert.deepEqual(await page.evaluate(() => posts), ['/apply']);
});

test('rapid match and item choices in one chunk save in order before Apply', async () => {
    const boxes = page.getByRole('checkbox');
    await boxes.nth(1).uncheck();
    await boxes.nth(3).uncheck();
    await boxes.nth(1).check();
    assert.equal(await page.evaluate(() => requests.length), 1);
    await confirmApply();
    for (let i = 0; i < 3; i++) {
        assert.deepEqual(await page.evaluate(() => posts), []);
        await page.evaluate(i => requests[i].succeed(), i);
    }
    assert.deepEqual(await page.evaluate(() => requests.map(r => r.payload)), [
        { item: 0, change: 0, hit: 0, selected: false },
        { item: 1, selected: false },
        { item: 0, change: 0, hit: 0, selected: true },
    ]);
    assert.deepEqual(await page.evaluate(() => posts), ['/apply']);
});

test('a failed save stops queued choices and the waiting Apply', async () => {
    await page.getByRole('checkbox').nth(1).uncheck();
    await page.getByRole('checkbox').nth(2).uncheck();
    await confirmApply();
    await page.evaluate(() => requests[0].reject(new Error('offline')));
    await page.getByText('sweep::messages.error_selection_not_saved').waitFor();
    assert.deepEqual(await page.evaluate(() => posts), []);
    assert.equal(await page.evaluate(() => requests.length), 1);
    assert.equal(await page.locator('[data-sweep-focus="open-apply"]').isDisabled(), true);
    assert.equal(await page.evaluate(() => document.activeElement.dataset.sweepFocus), 'reload');
});

test('an unexpected response such as a login page does not count as a save', async () => {
    await page.getByRole('checkbox').first().uncheck();
    await confirmApply();
    await page.evaluate(() => requests[0].succeed(200));
    await page.getByRole('alert').waitFor();
    assert.deepEqual(await page.evaluate(() => posts), []);
});

test('leaving the preview cancels a confirmation waiting on a save', async () => {
    await page.getByRole('checkbox').first().uncheck();
    await confirmApply();
    await page.evaluate(() => {
        leave();
        requests[0].succeed();
    });
    assert.deepEqual(await page.evaluate(() => posts), []);
});
