import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { dirname, join } from 'node:path';
import { after, before, test } from 'node:test';
import { fileURLToPath } from 'node:url';
import vue from '@vitejs/plugin-vue';
import { baseParse, type TemplateChildNode } from '@vue/compiler-dom';
import { parse } from '@vue/compiler-sfc';
import { createServer, type ViteDevServer } from 'vite';
import { createSSRApp, h, type Component } from 'vue';
import { renderToString } from 'vue/server-renderer';

const root = dirname(dirname(dirname(fileURLToPath(import.meta.url))));
let server: ViteDevServer;
let Index: Component;

before(async () => {
    server = await createServer({
        root,
        configFile: false,
        cacheDir: 'node_modules/.vite-knowledge-tests',
        plugins: [
            {
                name: 'knowledge-page-test-adapters',
                enforce: 'pre',
                resolveId(id) {
                    if (id === 'virtual:knowledge-inertia') return '\0knowledge-inertia';
                    if (id.endsWith('/layouts/AppLayout.vue')) return '\0knowledge-layout';
                    if (id.includes('/actions/')) return '\0knowledge-actions';
                },
                load(id) {
                    if (id === '\0knowledge-inertia')
                        return `
                        import { h, reactive } from 'vue';
                        export const Head = () => null;
                        export const Link = (props, { slots }) => h('a', props, slots.default?.());
                        export const usePage = () => ({ props: { auth: { user: { can_manage_knowledge_base: true } } } });
                        export const router = { get() {} };
                        export const useForm = (data) => { const keys = Object.keys(data); return reactive({ ...data, errors: {}, processing: false, post() {}, reset() {}, data() { return Object.fromEntries(keys.map(key => [key, this[key]])); } }); };
                    `;
                    if (id === '\0knowledge-layout')
                        return `import { h } from 'vue'; export default { setup(_, { slots }) { return () => h('main', slots.default?.()); } };`;
                    if (id === '\0knowledge-actions')
                        return `const action = { url: () => '/test' }; export const index = action, show = action, store = action;`;
                },
            },
            vue(),
        ],
        resolve: { alias: { '@inertiajs/vue3': 'virtual:knowledge-inertia', '@': join(root, 'resources/js') } },
        server: { middlewareMode: true, hmr: false, ws: false, watch: null },
        optimizeDeps: { noDiscovery: true, include: [] },
    });
    Index = (await server.ssrLoadModule('/resources/js/Pages/KnowledgeBase/Index.vue')).default;
});

after(async () => {
    await server?.close();
});

const render = (filters: Record<string, string> = {}) =>
    renderToString(
        createSSRApp({
            render: () =>
                h(Index, {
                    documents: { data: [], current_page: 1, last_page: 1, prev_page_url: null, next_page_url: null, total: 0 },
                    filters,
                    documentTypes: ['curriculum', 'lesson_note', 'textbook', 'other'],
                    supportedUploadExtensions: ['pdf', 'txt', 'md'],
                }),
        }),
    );

test('knowledge base separates search and labeled core filters and hides secondary controls by default', async () => {
    const html = await render();
    assert.match(html, /for="knowledge-search"[^>]*>Search documents/);
    assert.match(html, /id="knowledge-filters-heading"[^>]*>Filters/);
    assert.ok(html.indexOf('knowledge-search') < html.indexOf('knowledge-filters-heading'));
    assert.equal((html.match(/role="combobox"/g) ?? []).length, 2);
    assert.match(html, /aria-label="Document type"/);
    assert.match(html, /aria-label="Approval status"/);
    assert.match(html, /aria-expanded="false" aria-controls="knowledge-secondary-filters"/);
    assert.doesNotMatch(html, /aria-label="Processing status"|aria-label="Embedding status"/);
});

test('active secondary filters automatically expand with readable labels and counts', async () => {
    const html = await render({ processing_status: 'failed', embedding_status: 'pending' });
    assert.equal((html.match(/role="combobox"/g) ?? []).length, 4);
    assert.match(html, /aria-expanded="true" aria-controls="knowledge-secondary-filters"/);
    assert.match(html, /aria-label="Processing status"/);
    assert.match(html, /aria-label="Embedding status"/);
    assert.match(html, /2 active/);
    assert.match(html, /Clear all/);
});

test('search alone can be cleared without counting it as a secondary filter', async () => {
    const html = await render({ search: 'quadratic' });
    assert.match(html, /value="quadratic"/);
    assert.match(html, /Clear all/);
    assert.doesNotMatch(html, /aria-label="Processing status"/);
});

function elements(nodes: TemplateChildNode[]): Array<Extract<TemplateChildNode, { type: 1 }>> {
    return nodes.flatMap((node) => (node.type === 1 ? [node, ...elements(node.children)] : []));
}

test('the upload picker and format label are bound to server capabilities instead of hardcoded formats', () => {
    const source = readFileSync(join(root, 'resources/js/Pages/KnowledgeBase/Index.vue'), 'utf8');
    const template = parse(source).descriptor.template?.content ?? '';
    const fileInput = elements(baseParse(template).children).find(
        (element) =>
            element.tag === 'input' && element.props.some((prop) => prop.type === 6 && prop.name === 'type' && prop.value?.content === 'file'),
    );
    assert.ok(fileInput);
    assert.ok(
        fileInput.props.some(
            (prop) =>
                prop.type === 7 &&
                prop.name === 'bind' &&
                prop.arg?.type === 4 &&
                prop.arg.content === 'accept' &&
                prop.exp?.type === 4 &&
                prop.exp.content === 'acceptedUploadExtensions',
        ),
    );
    assert.match(template, /\{\{ supportedUploadFormats \}\}/);
    assert.doesNotMatch(template, /accept="\.pdf,|PDF, Word, text/);
});

test('the blurred topbar owns a stacking context above generator page content', () => {
    const source = readFileSync(join(root, 'resources/js/layouts/AppLayout.vue'), 'utf8');
    const template = parse(source).descriptor.template?.content ?? '';
    const header = elements(baseParse(template).children).find((element) => element.tag === 'header');
    const classes = header?.props.find((prop) => prop.type === 6 && prop.name === 'class');
    assert.ok(classes?.type === 6);
    const tokens = classes.value?.content.split(/\s+/) ?? [];
    assert.ok(tokens.includes('relative'));
    assert.ok(tokens.includes('z-10'));
    assert.ok(tokens.includes('backdrop-blur-sm'));
});

test('the document table contains its visually hidden header within its horizontal scroll area', () => {
    const source = readFileSync(join(root, 'resources/js/Pages/KnowledgeBase/Index.vue'), 'utf8');
    const template = parse(source).descriptor.template?.content ?? '';
    const container = elements(baseParse(template).children).find((element) =>
        element.props.some((prop) => prop.type === 6 && prop.name === 'class' && prop.value?.content.split(/\s+/).includes('overflow-x-auto')),
    );
    const classes = container?.props.find((prop) => prop.type === 6 && prop.name === 'class');
    assert.ok(classes?.type === 6);
    assert.ok(classes.value?.content.split(/\s+/).includes('relative'));
});
