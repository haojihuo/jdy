import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { describe, it } from 'node:test';
import { runInNewContext } from 'node:vm';
import { transformSync } from 'esbuild';

type Fields = Array<{ field_id: string }>;
type Loader = {
  loadScenarioFormDisplayFields: (
    systemId: number,
    columnId: number,
    options?: { force?: boolean },
  ) => Promise<Fields>;
  enrichScenarioFormFields: (systemId: number, columnId: number) => Promise<Fields>;
  getCachedScenarioFormFields: (systemId: number, columnId: number) => Fields | null;
};

function deferred<T>() {
  let resolve!: (value: T) => void;
  const promise = new Promise<T>((done) => {
    resolve = done;
  });
  return { promise, resolve };
}

function createLoader(api: {
  fields: () => Promise<{ items: Fields }>;
  schema: () => Promise<{ schema: { fieldSchema: unknown[] } }>;
}): Loader {
  const source = readFileSync(new URL('./scenario-fields-loader.ts', import.meta.url), 'utf8');
  const importPattern = /import \{[\s\S]*?\} from '@\/service\/api\/form-designer';/;
  assert.match(source, importPattern);
  const withStub = source.replace(
    importPattern,
    `
    const getFormDesignerDisplayFields = () => globalThis.__scenarioTestApi.fields();
    const getFormDefinitionSchema = () => globalThis.__scenarioTestApi.schema();
  `,
  );
  const compiled = transformSync(withStub, { loader: 'ts', format: 'cjs' }).code;
  const module = { exports: {} };
  runInNewContext(compiled, { module, exports: module.exports, __scenarioTestApi: api });
  return module.exports as Loader;
}

describe('表单推送字段缓存', () => {
  it('字段接口返回异常结构时拒绝核验，不能误判所有字段已删除', async () => {
    const loader = createLoader({
      fields: async () => ({ items: undefined as unknown as Fields }),
      schema: async () => ({ schema: { fieldSchema: [] } }),
    });

    await assert.rejects(loader.loadScenarioFormDisplayFields(10, 20, { force: true }));
    assert.equal(loader.getCachedScenarioFormFields(10, 20), null);
  });

  it('旧字段请求晚于强制刷新返回时，缓存和调用结果仍为新字段', async () => {
    const old = deferred<{ items: Fields }>();
    let calls = 0;
    const loader = createLoader({
      fields: () => {
        calls += 1;
        return calls === 1 ? old.promise : Promise.resolve({ items: [{ field_id: 'new' }] });
      },
      schema: async () => ({ schema: { fieldSchema: [] } }),
    });

    const oldRequest = loader.loadScenarioFormDisplayFields(10, 20);
    const refreshed = await loader.loadScenarioFormDisplayFields(10, 20, { force: true });
    old.resolve({ items: [{ field_id: 'deleted' }] });

    assert.deepEqual(
      refreshed.map((item) => item.field_id),
      ['new'],
    );
    assert.deepEqual(
      (await oldRequest).map((item) => item.field_id),
      ['new'],
    );
    assert.deepEqual(
      loader.getCachedScenarioFormFields(10, 20)?.map((item) => item.field_id),
      ['new'],
    );
  });

  it('旧补充信息晚于强制刷新返回时，不回灌已删字段', async () => {
    const oldSchema = deferred<{ schema: { fieldSchema: unknown[] } }>();
    let fieldCalls = 0;
    let schemaCalls = 0;
    const loader = createLoader({
      fields: async () => {
        fieldCalls += 1;
        return { items: [{ field_id: fieldCalls === 1 ? 'deleted' : 'new' }] };
      },
      schema: () => {
        schemaCalls += 1;
        return schemaCalls === 1
          ? oldSchema.promise
          : Promise.resolve({ schema: { fieldSchema: [] } });
      },
    });

    await loader.loadScenarioFormDisplayFields(10, 20);
    const oldEnrich = loader.enrichScenarioFormFields(10, 20);
    const refreshed = await loader.loadScenarioFormDisplayFields(10, 20, { force: true });
    const newEnrich = await loader.enrichScenarioFormFields(10, 20);
    oldSchema.resolve({ schema: { fieldSchema: [] } });

    assert.deepEqual(
      refreshed.map((item) => item.field_id),
      ['new'],
    );
    assert.deepEqual(
      newEnrich.map((item) => item.field_id),
      ['new'],
    );
    assert.deepEqual(
      (await oldEnrich).map((item) => item.field_id),
      ['new'],
    );
    assert.deepEqual(
      loader.getCachedScenarioFormFields(10, 20)?.map((item) => item.field_id),
      ['new'],
    );
  });
});
