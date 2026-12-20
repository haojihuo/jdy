import { computed, ref } from 'vue';
import type { Ref } from 'vue';
import { ElMessage, ElMessageBox } from 'element-plus';
import type { PersistedFieldSchema } from '@/views/form-designer/types/schema';
import type { BoundFieldRef } from '../utils/field-mismatch';
import type { CellStyle, TemplateData } from '../types';
import { type PtcfInput, convertPtcf } from '../utils/ptcf-converter';
import {
  isSubformChildField,
  listSubformContainers,
  subformContainerIdSet,
} from '../utils/subform-containers';
import { useCozeStream } from './use-coze-stream';
import { useCozemChat } from './use-coze-chat';
import type { useSheetHistory } from './use-sheet-history';
import type { useSheetPersist } from './use-sheet-persist';
import type { useSheetState } from './use-sheet-state';

export type PrintTemplateAiDeps = {
  sheet: ReturnType<typeof useSheetState>;
  history: ReturnType<typeof useSheetHistory>;
  persist: ReturnType<typeof useSheetPersist>;
  fields: () => PersistedFieldSchema[];
  formTitle?: () => string | undefined;
  systemId?: () => number | undefined;
  columnId?: () => number | undefined;
  printOptionsWatermark: () => string;
  paperType: () => string;
  paperOrientation: () => 'portrait' | 'landscape';
  refreshFieldMismatch: () => void;
  openAddMissingFieldsDialog: (opts?: { name?: string }) => void;
  missingFieldRefs: Ref<BoundFieldRef[]>;
};

export function usePrintTemplateAi(deps: PrintTemplateAiDeps) {
  const aiHubVisible = ref(false);
  const aiConfigVisible = ref(false);
  const aiStreamVisible = ref(false);
  const aiSnapshot = ref<TemplateData | null>(null);
  const aiLastRequestBody = ref<Record<string, unknown> | null>(null);
  const coze = useCozeStream();

  function onAiConfigSubmit(body: Record<string, unknown>): void {
    aiLastRequestBody.value = body;
    aiStreamVisible.value = true;
    coze.execute(body);
  }

  function onAiCancel(): void {
    coze.abort();
  }

  function onAiRetry(): void {
    if (aiLastRequestBody.value) {
      coze.execute(aiLastRequestBody.value);
    }
  }

  function parseJsonSafe(raw: unknown): Record<string, unknown> | null {
    if (!raw) return null;
    if (typeof raw === 'object') return raw as Record<string, unknown>;
    if (typeof raw === 'string') {
      try {
        return JSON.parse(raw) as Record<string, unknown>;
      } catch {
        return null;
      }
    }
    return null;
  }

  function afterAiTemplateApplied(warnings?: string[]): void {
    deps.refreshFieldMismatch();
    if (warnings?.length) {
      ElMessage.warning(warnings[0]);
    }
    if (deps.missingFieldRefs.value.length) {
      ElMessage.warning(
        `模板已导入，但仍有 ${deps.missingFieldRefs.value.length} 处字段与表单不匹配，请补齐或从左侧拖入替换`,
      );
      deps.openAddMissingFieldsDialog({ name: 'AI 导入模板' });
    } else {
      ElMessage.success('AI 模板已导入，请保存');
    }
  }

  async function onAiImport(): Promise<void> {
    let output = coze.finalOutput.value;
    if (!output) {
      ElMessage.error('无可用的模板数据');
      return;
    }

    if (typeof output === 'string') {
      const parsed = parseJsonSafe(output);
      if (!parsed) {
        ElMessage.error('输出 JSON 解析失败');
        return;
      }
      output = parsed;
      coze.finalOutput.value = parsed;
    }

    let ptcfJson: PtcfInput | null = null;

    const ptcfRaw = parseJsonSafe(output.ptcf);
    if (ptcfRaw && ptcfRaw.colWidths) {
      ptcfJson = ptcfRaw as unknown as PtcfInput;
    } else if (output.lastPtcf) {
      const lastRaw = parseJsonSafe(output.lastPtcf);
      if (lastRaw && lastRaw.colWidths) {
        ptcfJson = lastRaw as unknown as PtcfInput;
        console.warn('[AI Layout] 使用 lastPtcf 作为回退');
      }
    }

    if (!ptcfJson) {
      const tdRaw = parseJsonSafe(output.templateData);
      if (tdRaw && Array.isArray(tdRaw.cells)) {
        const { validateTemplateData } = await import('../utils/template-data-validate');
        const checked = validateTemplateData({ version: '3.0', data: tdRaw });
        if (!checked.ok) {
          ElMessage.error(`AI 模板校验失败：${checked.errors[0] || '结构无效'}`);
          return;
        }
        aiSnapshot.value = deps.sheet.cloneData();
        if (deps.persist.migrateSubformRegions) {
          deps.persist.migrateSubformRegions(checked.data as unknown as Record<string, unknown>);
        }
        deps.sheet.restoreData(checked.data);
        deps.history.clearHistory();
        deps.persist.scheduleAutoSave();
        aiStreamVisible.value = false;
        afterAiTemplateApplied(checked.warnings);
        return;
      }

      ElMessage.error('模型未返回有效的模板数据');
      return;
    }

    const { data, errors, warnings } = convertPtcf(ptcfJson);
    if (errors.length > 0) {
      ElMessage.error(`模板转换失败：${errors[0]}`);
      console.warn('[AI Layout] PTCF convert errors:', errors);
      return;
    }
    if (warnings.length > 0) {
      console.warn('[AI Layout] PTCF convert warnings:', warnings);
    }

    aiSnapshot.value = deps.sheet.cloneData();

    if (deps.persist.migrateSubformRegions) {
      deps.persist.migrateSubformRegions(data as unknown as Record<string, unknown>);
    }
    deps.sheet.restoreData(data);
    deps.history.clearHistory();
    deps.persist.scheduleAutoSave();
    aiStreamVisible.value = false;
    afterAiTemplateApplied(warnings);
  }

  async function onAiRollback(): Promise<void> {
    if (!aiSnapshot.value) return;
    try {
      await ElMessageBox.confirm('确认回退到 AI 排版之前的状态？', '回退确认', {
        type: 'warning',
        confirmButtonText: '确认回退',
        cancelButtonText: '取消',
      });
      deps.sheet.restoreData(aiSnapshot.value);
      deps.history.clearHistory();
      deps.persist.scheduleAutoSave();
      aiSnapshot.value = null;
      ElMessage.success('已回退');
    } catch {
      // cancelled
    }
  }

  // --- AI Requirement Chat ---
  const aiChatVisible = ref(false);
  const cozeChat = useCozemChat();

  const NON_BINDABLE_TYPES_SET = new Set([
    'subform',
    'child_table',
    'divider',
    'tabs',
    'query',
    'select_data',
  ]);

  function buildCustomVariables(): Record<string, string> {
    const subformIds = subformContainerIdSet(deps.fields());
    // 与侧栏一致：主表含页签内字段（同属 root_values），排除子表容器
    const mainFields = deps
      .fields()
      .filter(
        (f) =>
          !f.parentId &&
          !subformIds.has(f.id) &&
          !NON_BINDABLE_TYPES_SET.has(f.type) &&
          !isSubformChildField(f, subformIds),
      )
      .map((f) => ({
        fieldCode: f.code,
        label: f.label,
        type: f.type,
        ...(f.tabId ? { tabId: f.tabId } : {}),
      }));

    const sfContainers = listSubformContainers(deps.fields());
    const subforms = sfContainers.map((sf) => ({
      subformName: sf.label,
      subformId: sf.id,
      subformCode: sf.code,
      fields: deps
        .fields()
        .filter((c) => c.parentId === sf.id && !NON_BINDABLE_TYPES_SET.has(c.type))
        .map((c) => ({ fieldCode: c.code, label: c.label, type: c.type })),
    }));

    return {
      form_title: deps.formTitle?.() || '未命名表单',
      system_id: String(deps.systemId?.() ?? 0),
      column_id: String(deps.columnId?.() ?? 0),
      main_fields: JSON.stringify(mainFields),
      subform_fields: JSON.stringify(subforms),
    };
  }

  async function openAiChat(): Promise<void> {
    aiChatVisible.value = true;
    if (!cozeChat.conversationId.value) {
      try {
        await cozeChat.initConversation(buildCustomVariables());
      } catch {
        // error is displayed inside the chat dialog
      }
    }
  }

  function onChatSend(text: string): void {
    cozeChat.send(text);
  }

  function onChatReset(): void {
    cozeChat.reset();
    cozeChat.initConversation(buildCustomVariables()).catch(() => {});
  }

  function convertRequirementToWorkflowInput(
    req: Record<string, unknown>,
  ): Record<string, unknown> {
    const sections = (req.sections ?? []) as Array<Record<string, unknown>>;

    const mainFields: Array<{ fieldCode: string; label: string; type: string; remark: string }> =
      [];
    const signatureFields: Array<{
      fieldCode: string;
      label: string;
      type: string;
      remark: string;
    }> = [];
    const layoutHints: string[] = [];

    for (const section of sections) {
      const sectionType = section.type as string;
      const sectionName = (section.name || section.sectionTitle || '') as string;

      if (sectionType === 'title') {
        layoutHints.push(`标题：${section.content || sectionName}`);
        continue;
      }

      if (sectionType === 'signature') {
        const fields = (section.fields ?? []) as Array<Record<string, unknown>>;
        for (const f of fields) {
          signatureFields.push({
            fieldCode: (f.fieldCode || '') as string,
            label: (f.label || '') as string,
            type: (f.type || 'signature_pad') as string,
            remark: '',
          });
        }
        layoutHints.push(`签字区：${fields.map((f) => f.label).join('、')}`);
        continue;
      }

      if (sectionType === 'pairs') {
        if (sectionName) layoutHints.push(`分区：${sectionName}`);
        const rows = (section.rows ?? []) as Array<Record<string, unknown>>;
        for (const row of rows) {
          const fields = (row.fields ?? []) as Array<Record<string, unknown>>;
          for (const f of fields) {
            mainFields.push({
              fieldCode: (f.fieldCode || '') as string,
              label: (f.label || '') as string,
              type: (f.type || 'input_text') as string,
              remark: [f.align ? `对齐:${f.align}` : '', f.highlight ? '高亮' : '']
                .filter(Boolean)
                .join(', '),
            });
          }
        }
        continue;
      }

      if (sectionType === 'highlight_field' || sectionType === 'long_text') {
        const f = section.field as Record<string, unknown> | undefined;
        if (f) {
          mainFields.push({
            fieldCode: (f.fieldCode || '') as string,
            label: (f.label || '') as string,
            type: (f.type || 'input_text') as string,
            remark: sectionType === 'highlight_field' ? '高亮突出,单独一行' : '大区域,自动换行',
          });
          layoutHints.push(`${sectionName || f.label}：${section.style || ''}`);
        }
        continue;
      }
    }

    const allMainFields = [...mainFields, ...signatureFields];

    const subformsInput = (req.subforms ?? []) as Array<Record<string, unknown>>;
    const subforms = subformsInput.map((sf) => ({
      subformName: (sf.subformName || '') as string,
      subformId: (sf.subformId || '') as string,
      subformCode: (sf.subformCode || '') as string,
      fields: ((sf.fields ?? []) as Array<Record<string, unknown>>).map((f) => ({
        fieldCode: (f.fieldCode || '') as string,
        label: (f.label || '') as string,
        type: (f.type || 'input_text') as string,
        remark: f.align ? `对齐:${f.align}` : '',
      })),
    }));

    const userNotes = (req.userNotes || '') as string;
    const excluded = (req.excludedFields ?? []) as string[];
    const footerSys = ((req.footer as Record<string, unknown>)?.systemFields ?? [
      'created_by',
      'created_at',
      'print_date',
    ]) as string[];

    return {
      templateName: (req.templateName || '') as string,
      paperType: (req.paperType || 'A4') as string,
      orientation: (req.orientation === 'landscape' ? '横向' : '纵向') as string,
      columnCount: (req.columnCount || 8) as number,
      systemId: deps.systemId?.() ?? 0,
      columnId: deps.columnId?.() ?? 0,
      mainFields: allMainFields,
      subforms,
      layoutRequirement: layoutHints.join('；'),
      styleRequirement: userNotes,
      signatureRequirement: signatureFields.length
        ? `签字区包含：${signatureFields.map((f) => f.label).join('、')}`
        : '',
      excludedFields: excluded,
      systemFooterFields: footerSys,
    };
  }

  function onRequirementGenerateDirect(requirementJson: Record<string, unknown>): void {
    aiChatVisible.value = false;

    const body = convertRequirementToWorkflowInput(requirementJson);

    aiLastRequestBody.value = body;
    aiStreamVisible.value = true;
    coze.execute(body);
  }

  // --- AI Selection Optimize ---
  const optimizeCoze = useCozeStream('/coze-optimize-api/stream_run');
  const optimizeStreamVisible = ref(false);
  const optimizeLastBody = ref<Record<string, unknown> | null>(null);

  const hasMultiCellSelection = computed(() => {
    const s = deps.sheet.normalizedSelection();
    return s.r1 !== s.r2 || s.c1 !== s.c2;
  });

  function onAiOptimizeSelection(): void {
    const s = deps.sheet.normalizedSelection();
    const region = deps.sheet.extractRegion(s.r1, s.c1, s.r2, s.c2);
    const body: Record<string, unknown> = {
      __aiMode: 'optimize',
      action: 'optimize_style',
      templateName: deps.printOptionsWatermark() || deps.formTitle?.() || '',
      paperType: deps.paperType(),
      orientation: deps.paperOrientation() === 'portrait' ? '纵向' : '横向',
      region,
      rowCount: s.r2 - s.r1 + 1,
      colCount: s.c2 - s.c1 + 1,
    };
    aiSnapshot.value = deps.sheet.cloneData();
    optimizeLastBody.value = body;
    optimizeStreamVisible.value = true;
    optimizeCoze.execute(body);
  }

  function onOptimizeCancel(): void {
    optimizeCoze.abort();
  }

  function onOptimizeRetry(): void {
    if (optimizeLastBody.value) {
      optimizeCoze.execute(optimizeLastBody.value);
    }
  }

  function onOptimizeImport(): void {
    const output = optimizeCoze.finalOutput.value;
    if (!output) {
      ElMessage.error('无可用的优化结果');
      return;
    }

    const stylesRaw = output.styles;
    if (!Array.isArray(stylesRaw) || stylesRaw.length === 0) {
      ElMessage.error('未能获取样式优化结果');
      return;
    }

    const s = deps.sheet.normalizedSelection();
    deps.history.pushHistory();
    deps.sheet.applyRegionStyles(
      s.r1,
      s.c1,
      stylesRaw as (Partial<CellStyle> | null)[][],
      output.suggestedColWidths as number[] | undefined,
      output.suggestedRowHeights as number[] | undefined,
    );
    optimizeStreamVisible.value = false;
    deps.persist.scheduleAutoSave();
    ElMessage.success('样式已应用');
  }

  // --- Full Schema dialog ---
  const schemaDialogVisible = ref(false);
  const schemaDraft = ref('');

  function currentSchemaText(): string {
    return JSON.stringify(deps.sheet.cloneData(), null, 2);
  }

  function openSchemaDialog(): void {
    schemaDraft.value = currentSchemaText();
    schemaDialogVisible.value = true;
  }

  function resetSchemaDraft(): void {
    schemaDraft.value = currentSchemaText();
  }

  async function copySchemaText(): Promise<void> {
    try {
      await navigator.clipboard.writeText(schemaDraft.value);
      ElMessage.success('已复制');
    } catch {
      ElMessage.error('复制失败');
    }
  }

  async function applySchemaChanges(): Promise<void> {
    try {
      const parsed = JSON.parse(schemaDraft.value) as unknown;
      if (!parsed || typeof parsed !== 'object') {
        ElMessage.error('JSON 格式无效');
        return;
      }
      const data = parsed as Record<string, unknown>;
      if (
        !Array.isArray(data.cells) ||
        !Array.isArray(data.rowHeights) ||
        !Array.isArray(data.colWidths)
      ) {
        ElMessage.error('Schema 结构无效，至少需要 cells、rowHeights、colWidths 字段');
        return;
      }

      await ElMessageBox.confirm('保存后将覆盖当前模板内容，是否继续？', '应用 Schema', {
        type: 'warning',
        confirmButtonText: '确认应用',
        cancelButtonText: '取消',
      });

      if (deps.persist.migrateSubformRegions) {
        deps.persist.migrateSubformRegions(data);
      }
      deps.sheet.restoreData(data as unknown as TemplateData);
      deps.history.clearHistory();
      deps.persist.scheduleAutoSave();
      schemaDialogVisible.value = false;
      ElMessage.success('已应用');
    } catch (error) {
      if (error instanceof SyntaxError) {
        ElMessage.error('JSON 解析失败，请检查格式');
        return;
      }
      if (error !== 'cancel' && error !== 'close') {
        ElMessage.error('操作失败');
      }
    }
  }
  return {
    aiHubVisible,
    aiConfigVisible,
    aiStreamVisible,
    aiChatVisible,
    aiSnapshot,
    coze,
    cozeChat,
    optimizeCoze,
    optimizeStreamVisible,
    schemaDialogVisible,
    schemaDraft,
    hasMultiCellSelection,
    onAiConfigSubmit,
    onAiCancel,
    onAiRetry,
    onAiImport,
    onAiRollback,
    openAiChat,
    onChatSend,
    onChatReset,
    onRequirementGenerateDirect,
    onAiOptimizeSelection,
    onOptimizeCancel,
    onOptimizeRetry,
    onOptimizeImport,
    openSchemaDialog,
    resetSchemaDraft,
    copySchemaText,
    applySchemaChanges,
  };
}
