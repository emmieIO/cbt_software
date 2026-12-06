import assert from 'node:assert/strict';
import { dirname, join } from 'node:path';
import { after, before, test } from 'node:test';
import { fileURLToPath } from 'node:url';
import vue from '@vitejs/plugin-vue';
import { createServer, type ViteDevServer } from 'vite';
import { createSSRApp, h, type Component } from 'vue';
import { renderToString } from 'vue/server-renderer';

const root = dirname(dirname(dirname(fileURLToPath(import.meta.url))));
const credits = { limit: 5000, used: 120, reserved: 10, available: 4870, resets_at: '2027-01-01T00:00:00+01:00', timezone: 'Africa/Lagos' };
const run = {
    id: 'run-one',
    status: 'failed',
    requested_count: 5,
    difficulty: 'medium',
    class_level: '11',
    subject: { name: 'Mathematics' },
    topic: { name: 'Quadratic Equations' },
    drafts: [],
    type_distribution: { multiple_choice: 5 },
    error: 'Provider unavailable.',
    credit_usage: null,
    created_at: '2026-12-06T12:00:00+01:00',
    last_import_summary: null,
};
let server: ViteDevServer;
let Index: Component;
let Show: Component;
let polling: { calls: Array<{ interval: number; options: { only: string[] } }> };

before(async () => {
    server = await createServer({
        root,
        configFile: false,
        cacheDir: 'node_modules/.vite-credit-tests',
        plugins: [
            {
                name: 'credit-page-test-adapters',
                enforce: 'pre',
                resolveId(id) {
                    if (id === 'virtual:credit-inertia') return '\0credit-inertia';
                    if (id.endsWith('/layouts/AppLayout.vue')) return '\0credit-layout';
                    if (id.includes('/actions/')) return '\0credit-actions';
                    if (id.endsWith('/RichContentEditor.vue') || id.endsWith('/RichContentViewer.vue')) return '\0credit-content';
                },
                load(id) {
                    if (id === '\0credit-inertia')
                        return `
                        import { h, reactive } from 'vue';
                        export const polling = { calls: [] };
                        export const Head = () => null;
                        export const Link = (props, { slots }) => h('a', props, slots.default?.());
                        export const useRemember = (value) => value;
                        export const useForm = (data) => reactive({ ...data, errors: {}, processing: false, post() {}, patch() {}, clearErrors() {}, transform() { return this; } });
                        export const usePoll = (interval, options) => { polling.calls.push({ interval, options }); return { start() {}, stop() {} }; };
                    `;
                    if (id === '\0credit-layout')
                        return `import { h } from 'vue'; export default { setup(_, { slots }) { return () => h('main', slots.default?.()); } };`;
                    if (id === '\0credit-content')
                        return `export default { props: ['content', 'modelValue'], template: '<div>{{ content || modelValue }}</div>' };`;
                    if (id === '\0credit-actions')
                        return `const action = { url: (id) => '/test/' + (id ?? '') }; export const index = action, show = action, store = action, sources = action, update = action, review = action, retry = action, importDrafts = action;`;
                },
            },
            vue(),
        ],
        resolve: { alias: { '@inertiajs/vue3': 'virtual:credit-inertia', '@': join(root, 'resources/js') } },
        server: { middlewareMode: true, hmr: false, ws: false, watch: null },
        optimizeDeps: { noDiscovery: true, include: [] },
    });
    Index = (await server.ssrLoadModule('/resources/js/Pages/QuestionGeneration/Index.vue')).default;
    Show = (await server.ssrLoadModule('/resources/js/Pages/QuestionGeneration/Show.vue')).default;
    polling = (await server.ssrLoadModule('@inertiajs/vue3')).polling;
});

after(async () => {
    await server?.close();
});

const renderIndex = (balance = credits) =>
    renderToString(
        createSSRApp({
            render: () =>
                h(Index, {
                    subjects: [],
                    levels: [],
                    classLevels: {},
                    runs: { data: [], prev_page_url: null, next_page_url: null },
                    maxQuestions: 30,
                    aiCredits: balance,
                }),
        }),
    );
const renderShow = (generation = run, balance = credits) =>
    renderToString(
        createSSRApp({
            render: () => h(Show, { run: generation, canImport: true, canEditBank: true, aiCredits: balance }),
        }),
    );

test('generator displays shared school usage, reservations and a local renewal date', async () => {
    const html = await renderIndex();
    assert.match(html, /School AI question credits/);
    assert.match(html, /4,870/);
    assert.match(html, /5,000/);
    assert.match(html, /Reserved/);
    assert.match(html, /1 Jan 2027/);
    assert.match(html, /Africa\/Lagos/);
});

test('exhausted credits keep generation history visible and explain why generation is unavailable', async () => {
    const html = await renderIndex({ ...credits, used: 5000, reserved: 0, available: 0 });
    assert.match(html, /Generation history/);
    assert.match(html, /more AI question credits? needed/);
    assert.match(html, /Resets <time/);
    assert.doesNotMatch(html, /<dt[^>]*>Reserved<\/dt>/);
});

test('failed generation retries are disabled when the shared allowance is insufficient', async () => {
    const html = await renderShow(run, { ...credits, available: 4 });
    assert.match(html, /<button[^>]*\sdisabled(?:="")?(?=\s|>)[^>]*>\s*Retry generation/);
    assert.match(html, /Insufficient credits: 4 available;/);
    assert.match(html, /5 required to retry/);
});

test('retry becomes available when enough credits remain', async () => {
    const html = await renderShow();
    assert.match(html, /Retry generation/);
    assert.doesNotMatch(html, /<button[^>]*\sdisabled(?:="")?(?=\s|>)[^>]*>\s*Retry generation/);
    assert.doesNotMatch(html, /Insufficient credits/);
});

test('run accounting distinguishes held, charged and released credits without hiding review', async () => {
    for (const [status, count, label] of [
        ['reserved', 5, '5 credits reserved'],
        ['settled', 2, '2 credits charged'],
        ['released', 0, '0 credits charged'],
    ] as const) {
        const html = await renderShow({ ...run, credit_usage: { status, requested_credits: 5, charged_credits: count } });
        assert.match(html, new RegExp(label));
        if (status === 'released') assert.match(html, /Reservation released/);
    }
});

test('historical generations without accounting records render without a retroactive charge', async () => {
    const html = await renderShow({ ...run, status: 'completed' });
    assert.doesNotMatch(html, /credits charged|credits reserved|Retry generation/);
    assert.match(html, /Quadratic Equations/);
});

test('credit polling updates balances without replacing the active generation form', async () => {
    polling.calls.length = 0;
    await renderIndex();
    await renderShow();
    assert.deepEqual(
        polling.calls.map(({ interval, options }) => ({ interval, only: options.only })),
        [
            { interval: 30000, only: ['aiCredits'] },
            { interval: 30000, only: ['aiCredits'] },
            { interval: 2000, only: ['run'] },
        ],
    );
});
