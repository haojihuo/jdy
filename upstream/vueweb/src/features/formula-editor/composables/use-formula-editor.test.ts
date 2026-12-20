import { nextTick, ref } from 'vue';
import { describe, expect, it } from 'vitest';
import { useFormulaEditor } from './use-formula-editor';

type MockField = {
  id: string;
  label: string;
  type: string;
  specialSettings: Record<string, unknown>;
};

function createField(id: string, label: string): MockField {
  return {
    id,
    label,
    type: 'input_text',
    specialSettings: {},
  };
}

function setupEditor() {
  const fields = ref<MockField[]>([createField('field_1', '金额')]);
  const selectedField = ref<MockField | null>(fields.value[0]!);

  const editor = useFormulaEditor({
    supportsFormula: () => true,
    onApply: (payload) => {
      const f = fields.value.find((item) => item.id === payload.targetFieldId);
      if (!f) return;
      f.specialSettings.formulaText = payload.formulaText;
      f.specialSettings.formulaMode = payload.formulaMode;
    },
  });

  return { editor, selectedField, fields };
}

describe('useFormulaEditor', () => {
  it('insertFormulaFunction should insert function token', async () => {
    const { editor } = setupEditor();
    editor.formulaTextDraft.value = '';

    editor.insertFormulaFunction('SUM');
    await nextTick();

    expect(editor.formulaTextDraft.value).toBe('SUM()');
    expect(editor.formulaSelectedFunction.value).toBe('SUM');
  });

  it('insertFormulaFieldRef should append field token', async () => {
    const { editor } = setupEditor();
    editor.formulaTextDraft.value = 'SUM()';

    editor.insertFormulaFieldRef('金额');
    await nextTick();

    expect(editor.formulaTextDraft.value).toBe('SUM(){金额}');
  });

  it('insertFormulaFieldRef uses brace format when fieldRefFormat is brace', async () => {
    const editor = useFormulaEditor({ fieldRefFormat: 'brace' });
    editor.formulaTextDraft.value = 'LEN(';
    editor.insertFormulaFieldRef('商品名称');
    await nextTick();
    expect(editor.formulaTextDraft.value).toBe('LEN({商品名称}');
  });

  it('insertFormulaFieldRef uses bracket format when fieldRefFormat is bracket', async () => {
    const editor = useFormulaEditor({ fieldRefFormat: 'bracket' });
    editor.formulaTextDraft.value = 'LEN(';
    editor.insertFormulaFieldRef('商品名称');
    await nextTick();
    expect(editor.formulaTextDraft.value).toBe('LEN([商品名称]');
  });

  it('open/apply formula editor should persist trimmed formula via onApply', async () => {
    const { editor, selectedField, fields } = setupEditor();
    selectedField.value = fields.value[0]!;
    selectedField.value.specialSettings.formulaText = '  ';

    const f = selectedField.value;
    editor.open({
      target: { id: f.id, label: f.label, type: f.type },
      initialFormulaText: String(f.specialSettings.formulaText ?? ''),
      initialFormulaMode: 'auto',
      getColumnSources: () => [{ id: 'current', name: '当前栏目' }],
      getFieldsForSource: () => [{ id: 'field_1', label: '金额', type: 'input_text' }],
    });
    editor.formulaTextDraft.value = '  SUM({金额})  ';
    editor.applyFormulaEditor();

    expect(fields.value[0]!.specialSettings.formulaText).toBe('SUM({金额})');
    expect(fields.value[0]!.specialSettings.formulaMode).toBe('auto');
    expect(editor.formulaDialogVisible.value).toBe(false);
  });
});
