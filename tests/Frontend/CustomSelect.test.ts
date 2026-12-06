import assert from 'node:assert/strict';
import { readdirSync, readFileSync } from 'node:fs';
import { dirname, join } from 'node:path';
import { after, before, test } from 'node:test';
import { fileURLToPath } from 'node:url';
import vue from '@vitejs/plugin-vue';
import { baseParse, type RootNode, type TemplateChildNode } from '@vue/compiler-dom';
import { parse } from '@vue/compiler-sfc';
import { createServer, type ViteDevServer } from 'vite';
import { createSSRApp, h, type Component } from 'vue';
import { renderToString } from 'vue/server-renderer';
import {
    filterSelectOptions,
    nextSelectOption,
    normalizeSelectSearch,
    selectMenuPosition,
    type SelectOption,
} from '../../resources/js/lib/select.ts';

const root = dirname(dirname(dirname(fileURLToPath(import.meta.url))));
const options: SelectOption[] = [
    { value: '', label: 'All subjects', disabled: false },
    { value: 0, label: 'Mathematics', group: 'Senior Secondary', disabled: false },
    { value: 'french', label: 'Fran\u00e7ais', disabled: false },
    { value: 'unavailable', label: 'Unavailable', disabled: true },
];
let server: ViteDevServer;
let CustomSelect: Component;

before(async () => {
    server = await createServer({
        root,
        configFile: false,
        cacheDir: 'node_modules/.vite-select-tests',
        plugins: [vue()],
        resolve: { alias: { '@': join(root, 'resources/js') } },
        server: { middlewareMode: true, hmr: false, ws: false, watch: null },
        optimizeDeps: { noDiscovery: true, include: [] },
    });
    CustomSelect = (await server.ssrLoadModule('/resources/js/components/Form/CustomSelect.vue')).default;
});

after(async () => {
    await server?.close();
});

test('search matches words, accents and group names without changing stored values', () => {
    assert.equal(normalizeSelectSearch('  FRAN\u00c7AIS '), 'francais');
    assert.deepEqual(
        filterSelectOptions(options, 'secondary math').map((item) => item.value),
        [0],
    );
    assert.deepEqual(
        filterSelectOptions(options, 'francais').map((item) => item.value),
        ['french'],
    );
    assert.deepEqual(filterSelectOptions(options, '   '), options);
    assert.deepEqual(filterSelectOptions(options, 'no such subject'), []);
});

test('keyboard navigation starts at either boundary and preserves the empty-value option', () => {
    assert.equal(nextSelectOption(options, -1, 1), 0);
    assert.equal(nextSelectOption(options, -1, -1), 2);
    assert.equal(nextSelectOption(options, 1, -1), 0);
});

test('keyboard navigation skips disabled choices and wraps predictably', () => {
    assert.equal(nextSelectOption(options, 2, 1), 0);
    assert.equal(nextSelectOption(options, 0, -1), 2);
    assert.equal(nextSelectOption([], -1, 1), -1);
    assert.equal(
        nextSelectOption(
            options.map((item) => ({ ...item, disabled: true })),
            0,
            1,
        ),
        -1,
    );
});

test('opens below the trigger when the viewport has sufficient space', () => {
    const position = selectMenuPosition({ top: 100, bottom: 142, left: 24, width: 300 }, { width: 1280, height: 800 });
    assert.deepEqual(position, { top: 148, left: 24, width: 300, maxHeight: 320 });
});

test('opens above a trigger near the viewport bottom', () => {
    const position = selectMenuPosition({ top: 700, bottom: 742, left: 24, width: 300 }, { width: 1280, height: 800 });
    assert.equal(position.top, 374);
    assert.ok(position.top + 320 < 700);
});

test('keeps menus inside narrow mobile viewports and matches short menu height', () => {
    const position = selectMenuPosition({ top: 500, bottom: 542, left: 240, width: 400 }, { width: 320, height: 600 }, 88);
    assert.equal(position.left, 8);
    assert.equal(position.width, 304);
    assert.equal(position.top, 406);
    assert.ok(position.left + position.width <= 312);
});

test('accounts for a resized visual viewport when the on-screen keyboard opens', () => {
    const position = selectMenuPosition({ top: 210, bottom: 252, left: 12, width: 300 }, { width: 375, height: 310, top: 40 });
    assert.ok(position.top >= 48);
    assert.ok(position.top + position.maxHeight <= 342);
});

test('renders an accessible custom trigger and a hidden native form field', async () => {
    const html = await renderToString(
        createSSRApp({
            render: () =>
                h(
                    CustomSelect,
                    {
                        id: 'school-level',
                        name: 'level',
                        required: true,
                        modelValue: 'js',
                        'aria-label': 'School level',
                        'aria-describedby': 'level-help',
                    },
                    {
                        default: () => [h('option', { value: '', disabled: true }, 'Select level'), h('option', { value: 'js' }, 'Junior Secondary')],
                    },
                ),
        }),
    );
    assert.match(html, /<button[^>]+id="school-level"[^>]+role="combobox"/);
    assert.match(html, /aria-label="School level"/);
    assert.match(html, /aria-expanded="false"/);
    assert.match(html, /aria-required="true"/);
    assert.match(html, /aria-describedby="level-help"/);
    assert.match(html, /<select[^>]+name="level"[^>]+required[^>]+aria-hidden="true"[^>]+tabindex="-1"/);
    assert.match(html, /<select[^>]+hidden/);
    assert.ok(html.indexOf('<button') < html.indexOf('<select'), 'Wrapping labels must target the visible control first.');
    assert.match(html, /<option value="js">Junior Secondary<\/option>/);
    assert.doesNotMatch(html, /data-custom-select-menu/);
});

test('supports the existing options API, including numeric zero and disabled items', async () => {
    const html = await renderToString(
        createSSRApp({
            render: () =>
                h(CustomSelect, {
                    modelValue: 0,
                    label: 'Hour',
                    options: [
                        { id: 0, name: '00' },
                        { id: 1, name: '01', disabled: true },
                    ],
                }),
        }),
    );
    assert.match(html, /<option value="0">00<\/option>/);
    assert.match(html, /<option value="1" disabled>01<\/option>/);
    assert.match(html, /<label[^>]+for="select-/);
});

test('disabled and validation states are attached to the actual control', async () => {
    const html = await renderToString(
        createSSRApp({
            render: () => h(CustomSelect, { disabled: true, error: 'Select a current topic.', 'aria-label': 'Topic' }),
        }),
    );
    assert.match(html, /<button[^>]+aria-invalid="true"[^>]+disabled/);
    assert.match(html, /aria-describedby="[^"]+-error"/);
    assert.match(html, /Select a current topic\./);
});

test('all application select fields use the custom component with accessible labels', () => {
    const files: string[] = [];
    function collect(directory: string): void {
        for (const item of readdirSync(directory, { withFileTypes: true })) {
            const path = join(directory, item.name);
            if (item.isDirectory()) collect(path);
            else if (path.endsWith('.vue') && !path.endsWith('/CustomSelect.vue')) files.push(path);
        }
    }
    collect(join(root, 'resources/js'));
    let count = 0;
    function visit(node: RootNode | TemplateChildNode, file: string): void {
        if (node.type !== 0 && node.type !== 1) return;
        if (node.type === 1) {
            assert.notEqual(node.tag, 'select', `Native dropdown remains in ${file}`);
            if (node.tag === 'CustomSelect') {
                count++;
                assert.ok(
                    node.props.some((prop) =>
                        prop.type === 6
                            ? prop.name === 'aria-label'
                            : prop.name === 'bind' && prop.arg?.type === 4 && prop.arg.content === 'aria-label',
                    ),
                    `Missing select label in ${file}`,
                );
            }
        }
        for (const child of node.children) visit(child, file);
    }
    for (const file of files) {
        const { descriptor } = parse(readFileSync(file, 'utf8'));
        if (descriptor.template) visit(baseParse(descriptor.template.content), file);
    }
    assert.ok(count > 0, 'Expected application fields to use the shared dropdown.');
});
