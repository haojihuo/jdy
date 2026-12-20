import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { before, describe, test } from 'node:test';
import { fileURLToPath } from 'node:url';
import { Script } from 'node:vm';
import { compileScript, compileTemplate, parse } from '@vue/compiler-sfc';
import { Window } from 'happy-dom';
import ts from 'typescript';
import { createColumnRenameGate, designerHeaderSaving } from './designer-save-gate';

type Schema = {
  title: string;
  layoutMode: string;
  fields: Array<{ id: string; label: string; span: string }>;
};

type VueModule = typeof import('vue');
type HeaderComponent = import('vue').Component;

function installDom(): void {
  const win = new Window({ url: 'http://localhost/designer' });
  const names = [
    'window',
    'document',
    'navigator',
    'HTMLElement',
    'HTMLInputElement',
    'HTMLButtonElement',
    'SVGElement',
    'Element',
    'Node',
    'Event',
    'MouseEvent',
    'FocusEvent',
    'InputEvent',
    'KeyboardEvent',
    'DocumentFragment',
    'NodeFilter',
    'getComputedStyle',
    'requestAnimationFrame',
    'cancelAnimationFrame',
    'MutationObserver',
  ] as const;
  const source = win as unknown as Record<string, unknown>;
  for (const name of names) {
    Object.defineProperty(globalThis, name, {
      value: name === 'window' ? win : source[name],
      configurable: true,
      writable: true,
    });
  }
}

function loadDesignerHeader(vue: VueModule): HeaderComponent {
  const filename = fileURLToPath(new URL('../components/designer-header.vue', import.meta.url));
  const descriptor = parse(readFileSync(filename, 'utf8'), { filename }).descriptor;
  const script = compileScript(descriptor, { id: 'designer-header' });
  const template = compileTemplate({
    id: 'designer-header',
    filename: 'designer-header.vue',
    source: descriptor.template?.content ?? '',
    compilerOptions: { bindingMetadata: script.bindings },
  });
  const scriptSource = script.content
    .replace(/import\s+\{\s*defineComponent\s+as\s+_defineComponent\s*\}\s+from\s+'vue'\s*;?/, '')
    .replace(/import\s+\{\s*ArrowLeft\s*\}\s+from\s+'@element-plus\/icons-vue'\s*;?/, '')
    .replace('export default', 'exports.default =');
  const scriptJs = ts.transpileModule(scriptSource, {
    compilerOptions: { target: ts.ScriptTarget.ES2022 },
  }).outputText;
  const scriptExports: { default?: HeaderComponent & { render?: object } } = {};
  new Script(
    `const _defineComponent = vue.defineComponent;\nconst ArrowLeft = { name: 'ArrowLeft' };\n${scriptJs}`,
  ).runInNewContext({ exports: scriptExports, vue });

  const importLine = template.code.match(/import\s+\{([^}]+)\}\s+from\s+"vue"/);
  const bindings = (importLine?.[1] ?? '')
    .split(',')
    .map((item) => item.trim())
    .filter(Boolean)
    .map((spec) => {
      const [imported, local] = spec.split(/\s+as\s+/);
      return `const ${local ?? imported} = vue.${imported};`;
    })
    .join('\n');
  const templateBody = template.code
    .replace(/import\s+\{[^}]+\}\s+from\s+"vue"\s*/, '')
    .replace('export function render', 'function render');
  const templateSandbox: { vue: VueModule; compiled?: object } = { vue };
  new Script(`${bindings}\n${templateBody}\ncompiled = render;`).runInNewContext(templateSandbox);
  const render = templateSandbox.compiled;
  const component = scriptExports.default;
  assert.ok(component && render);
  component.render = render;
  return component;
}

function createHarness(input: {
  vue: VueModule;
  header: HeaderComponent;
  button: HeaderComponent;
  mode: 'create' | 'edit';
}) {
  const { vue, header, button: buttonComponent, mode } = input;
  const { createApp, h, nextTick, ref } = vue;
  const saving = ref(false);
  const renamingTitle = ref(false);
  const title = ref(mode === 'create' ? '未命名表单' : '客户跟进');
  const layoutMode = ref('single');
  const fields = ref<Schema['fields']>(
    mode === 'create' ? [] : [{ id: 'field_1', label: '客户名称', span: '1/3' }],
  );
  const columnName = ref(title.value);
  const dirty = ref(true);
  const puts: string[] = [];
  const posts: Schema[] = [];
  const order: string[] = [];
  const errors: string[] = [];
  let stored: Schema | null = null;
  let renameResult: 'ok' | 'fail' = 'ok';
  let definitionResult: 'ok' | 'fail' = 'ok';
  const renameWaiters: Array<() => void> = [];
  let blurTask: Promise<void> = Promise.resolve();
  let saveTask: Promise<void> = Promise.resolve();

  const gate = createColumnRenameGate({
    savedName: () => columnName.value,
    setRenaming: (active) => {
      renamingTitle.value = active;
    },
    async rename(name) {
      order.push('put');
      puts.push(name);
      await new Promise<void>((resolve) => {
        renameWaiters.push(resolve);
      });
      if (renameResult === 'fail') {
        errors.push(`表单名称保存失败：${name}`);
        throw new Error('rename failed');
      }
      columnName.value = name;
      gate.noteSavedName(name);
    },
  });
  gate.noteSavedName(columnName.value);

  function snapshot(): Schema {
    return {
      title: title.value.trim(),
      layoutMode: layoutMode.value,
      fields: fields.value.map((field) => ({ ...field })),
    };
  }

  async function onBlur(): Promise<void> {
    const previous = columnName.value;
    const ok = await gate.persist(title.value.trim());
    if (!ok) title.value = previous;
  }

  async function saveOnce(): Promise<void> {
    saving.value = true;
    try {
      const renamed = await gate.persist(title.value.trim());
      if (!renamed) return;
      order.push('post');
      const body = snapshot();
      posts.push(structuredClone(body));
      if (definitionResult === 'fail') {
        errors.push('定义保存失败');
        return;
      }
      stored = structuredClone(body);
      dirty.value = false;
    } finally {
      saving.value = false;
    }
  }

  function onSave(): Promise<void> {
    saveTask = gate.run(() => saveOnce());
    return saveTask;
  }

  const root = document.createElement('div');
  document.body.appendChild(root);
  const app = createApp({
    setup() {
      return () =>
        h('div', [
          h('input', {
            id: 'form-title',
            value: title.value,
            onInput: (event: Event) => {
              title.value = (event.target as HTMLInputElement).value;
            },
            onBlur: () => {
              blurTask = onBlur();
            },
          }),
          h(header, {
            title: title.value,
            editingName: false,
            nameDraft: title.value,
            hasUnsavedChanges: dirty.value,
            saving: designerHeaderSaving({
              saving: saving.value,
              renamingTitle: renamingTitle.value,
            }),
            isEditMode: mode === 'edit',
            setNameInputRef: () => {},
            onSaveDraft: () => {
              onSave().catch(() => undefined);
            },
          }),
        ]);
    },
  });
  app.component('ElButton', buttonComponent);
  app.component('ElIcon', { name: 'ElIcon', setup: () => () => h('i') });
  app.component('ElInput', { name: 'ElInput', setup: () => () => h('input') });
  app.component('ArrowLeft', { name: 'ArrowLeft', setup: () => () => h('span') });
  app.mount(root);

  function saveButton(): HTMLButtonElement {
    const found = [...document.querySelectorAll('button')].find((item) =>
      item.classList.contains('el-button--primary'),
    );
    assert.ok(found instanceof HTMLButtonElement);
    return found;
  }

  return {
    puts,
    posts,
    order,
    errors,
    title,
    layoutMode,
    fields,
    dirty,
    flush: () => nextTick(),
    releaseRename() {
      for (const resolve of renameWaiters.splice(0)) resolve();
    },
    failNextRename() {
      renameResult = 'fail';
    },
    allowRename() {
      renameResult = 'ok';
    },
    failNextDefinition() {
      definitionResult = 'fail';
    },
    allowDefinition() {
      definitionResult = 'ok';
    },
    reopen: () => (stored ? structuredClone(stored) : null),
    async editTitle(nextTitle: string): Promise<void> {
      const titleInput = document.querySelector('#form-title');
      assert.ok(titleInput instanceof HTMLInputElement);
      titleInput.focus();
      titleInput.value = nextTitle;
      titleInput.dispatchEvent(new Event('input', { bubbles: true }));
      await nextTick();
    },
    async blurTitle(): Promise<void> {
      const titleInput = document.querySelector('#form-title');
      assert.ok(titleInput instanceof HTMLInputElement);
      titleInput.dispatchEvent(new FocusEvent('blur', { bubbles: true }));
      await nextTick();
    },
    clickTwiceBeforePaint(): void {
      const button = saveButton();
      assert.equal(button.disabled, false);
      button.click();
      button.click();
    },
    async clickSave(): Promise<void> {
      const button = saveButton();
      assert.equal(button.disabled, false);
      button.click();
      await nextTick();
    },
    async clickWhileSaving(): Promise<void> {
      const button = saveButton();
      assert.equal(button.disabled, true);
      button.click();
      await nextTick();
    },
    async settle(): Promise<void> {
      this.releaseRename();
      await blurTask;
      await saveTask;
      await nextTick();
    },
    buttonText: () => saveButton().textContent ?? '',
    unmount() {
      app.unmount();
      root.remove();
    },
  };
}

describe('designer save while the form name stays focused', { concurrency: false }, () => {
  let vue: VueModule;
  let header: HeaderComponent;
  let ElButton: HeaderComponent;

  before(async () => {
    installDom();
    vue = await import('vue');
    header = loadDesignerHeader(vue);
    ({ ElButton } = (await import('element-plus/es/components/button/index.mjs')) as {
      ElButton: HeaderComponent;
    });
  });

  test('create: blur then one click sends one name update and one definition save', async () => {
    const page = createHarness({ vue, header, button: ElButton, mode: 'create' });
    try {
      page.fields.value = [{ id: 'field_1', label: '客户名称', span: '1/3' }];
      await page.editTitle('客户跟进表');
      await page.blurTitle();
      assert.deepEqual(page.puts, ['客户跟进表']);
      assert.deepEqual(page.posts, []);
      assert.equal(page.buttonText().includes('保存'), true);
      await page.clickSave();
      assert.deepEqual(page.posts, []);
      await page.settle();

      assert.deepEqual(page.order, ['put', 'post']);
      assert.deepEqual(page.puts, ['客户跟进表']);
      assert.equal(page.posts.length, 1);
      assert.equal(page.dirty.value, false);
      assert.deepEqual(page.reopen(), {
        title: '客户跟进表',
        layoutMode: 'single',
        fields: [{ id: 'field_1', label: '客户名称', span: '1/3' }],
      });
    } finally {
      page.unmount();
    }
  });

  test('edit: a layout change is saved together with the renamed title', async () => {
    const page = createHarness({ vue, header, button: ElButton, mode: 'edit' });
    try {
      page.layoutMode.value = 'double';
      page.fields.value = [{ id: 'field_1', label: '客户名称', span: 'full' }];
      await page.editTitle('客户跟进-新布局');
      await page.blurTitle();
      assert.equal(page.buttonText().includes('保存修改'), true);
      await page.clickSave();
      await page.settle();

      assert.deepEqual(page.puts, ['客户跟进-新布局']);
      assert.deepEqual(page.reopen(), {
        title: '客户跟进-新布局',
        layoutMode: 'double',
        fields: [{ id: 'field_1', label: '客户名称', span: 'full' }],
      });
    } finally {
      page.unmount();
    }
  });

  test('tabbing out finishes the rename before a later save posts once', async () => {
    const page = createHarness({ vue, header, button: ElButton, mode: 'edit' });
    try {
      page.layoutMode.value = 'triple';
      await page.editTitle('先失焦');
      await page.blurTitle();
      page.releaseRename();
      await page.settle();
      assert.deepEqual(page.puts, ['先失焦']);
      assert.deepEqual(page.posts, []);

      await page.clickSave();
      await page.settle();
      assert.deepEqual(page.puts, ['先失焦']);
      assert.equal(page.posts.length, 1);
      assert.equal(page.reopen()?.layoutMode, 'triple');
      assert.equal(page.reopen()?.title, '先失焦');
    } finally {
      page.unmount();
    }
  });

  test('saving fields or layout without a new name does not rename the column', async () => {
    const page = createHarness({ vue, header, button: ElButton, mode: 'edit' });
    try {
      page.fields.value = [
        { id: 'field_1', label: '客户名称', span: '1/3' },
        { id: 'field_2', label: '跟进内容', span: '1/2' },
      ];
      await page.editTitle('客户跟进');
      await page.blurTitle();
      await page.clickSave();
      await page.settle();
      assert.deepEqual(page.puts, []);
      assert.deepEqual(page.order, ['post']);
      assert.equal(page.reopen()?.fields.length, 2);
      assert.equal(page.reopen()?.title, '客户跟进');
    } finally {
      page.unmount();
    }
  });

  test('a failed rename keeps the unsaved layout and a retry can save it', async () => {
    const page = createHarness({ vue, header, button: ElButton, mode: 'edit' });
    try {
      page.layoutMode.value = 'quad';
      page.failNextRename();
      await page.editTitle('改名失败');
      await page.blurTitle();
      await page.clickSave();
      await page.settle();
      assert.deepEqual(page.puts, ['改名失败']);
      assert.deepEqual(page.posts, []);
      assert.equal(page.dirty.value, true);
      assert.equal(page.title.value, '客户跟进');
      assert.equal(
        page.errors.some((item) => item.includes('表单名称保存失败')),
        true,
      );

      page.allowRename();
      await page.editTitle('改名成功');
      await page.blurTitle();
      await page.clickSave();
      await page.settle();
      assert.deepEqual(page.puts, ['改名失败', '改名成功']);
      assert.equal(page.posts.length, 1);
      assert.equal(page.reopen()?.title, '改名成功');
      assert.equal(page.reopen()?.layoutMode, 'quad');
      assert.equal(page.dirty.value, false);
    } finally {
      page.unmount();
    }
  });

  test('a definition failure after the rename keeps the form dirty for another save', async () => {
    const page = createHarness({ vue, header, button: ElButton, mode: 'create' });
    try {
      page.fields.value = [{ id: 'field_9', label: '备注', span: 'full' }];
      page.failNextDefinition();
      await page.editTitle('只改成功名称');
      await page.blurTitle();
      await page.clickSave();
      await page.settle();
      assert.deepEqual(page.puts, ['只改成功名称']);
      assert.equal(page.posts.length, 1);
      assert.equal(page.dirty.value, true);
      assert.equal(page.reopen(), null);

      page.allowDefinition();
      await page.clickSave();
      await page.settle();
      assert.deepEqual(page.puts, ['只改成功名称']);
      assert.equal(page.posts.length, 2);
      assert.equal(page.dirty.value, false);
      assert.equal(page.reopen()?.fields[0]?.id, 'field_9');
    } finally {
      page.unmount();
    }
  });

  test('two clicks while the rename is still running post the definition once', async () => {
    const page = createHarness({ vue, header, button: ElButton, mode: 'edit' });
    try {
      page.layoutMode.value = 'double';
      await page.editTitle('连点');
      await page.blurTitle();
      page.clickTwiceBeforePaint();
      await page.flush();
      await page.clickWhileSaving();
      assert.deepEqual(page.puts, ['连点']);
      assert.deepEqual(page.posts, []);
      await page.settle();
      assert.deepEqual(page.order, ['put', 'post']);
      assert.equal(page.posts.length, 1);
      assert.equal(page.reopen()?.title, '连点');
      assert.equal(page.reopen()?.layoutMode, 'double');
    } finally {
      page.unmount();
    }
  });
});
