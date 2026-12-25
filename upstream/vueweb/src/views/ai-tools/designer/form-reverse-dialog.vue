<script setup lang="ts">
import { computed, ref, watch } from 'vue';
import { useRouter } from 'vue-router';
import { ElAlert, ElButton, ElCheckbox, ElDialog, ElInput, ElMessage, ElMessageBox, ElRadioButton, ElRadioGroup, ElTag } from 'element-plus';
import {
  type AiFormFieldHint,
  type AiTool,
  type AiToolDraftResult,
  createAiTool,
  draftAiTool,
  isConsentError,
  resolveToolError,
  toolErrorMessage,
} from '@/service/api/ai-tools';
import type { FieldSchema } from '@/views/form-designer/types/schema';
import { type AiBinding, createAiBindingId, fieldCanFeedParam, fieldOutputParamSpec, flattenFields, ownerSubformId } from '../shared/binding';
import { extName } from '@/utils/ext-name';
import NoSecret from '../shared/no-secret.vue';

/**
 * 「从表单反推」：勾选这张表单里要让 AI 填的字段，一句话说明资料来源，AI 生成一个出参严格等于这些字段的小工具，
 * 发布后自动挂到当前字段上（入参 = 本字段照片 / 文字，出参 = 勾选的字段）。
 */

defineOptions({ name: 'AiFormReverseDialog' });

const router = useRouter();

const props = defineProps<{
  visible: boolean;
  /** 当前选中的字段（照片 / 文字来源） */
  field: FieldSchema;
  allFields: FieldSchema[];
}>();

const emit = defineEmits<{
  (e: 'update:visible', v: boolean): void;
  /** 工具已发布并生成绑定 */
  (e: 'created', payload: { tool: AiTool; binding: AiBinding }): void;
}>();

const step = ref<1 | 2>(1);
const brief = ref('');
const inputKind = ref<'image' | 'text' | 'both'>('image');
const picked = ref<Record<string, boolean>>({});
const drafting = ref(false);
const saving = ref(false);
const draft = ref<AiToolDraftResult | null>(null);
const toolName = ref('');

const isUploadField = computed(() => props.field.type === 'image_upload' || props.field.type === 'attachment');
const mySubform = computed(() => ownerSubformId(props.allFields, props.field.id));

/** 可勾选的字段：能当出参、不是本字段、同一子表或主表（主表里的明细表整体可选） */
const candidates = computed(() =>
  flattenFields(props.allFields).filter((f) => {
    if (f.id === props.field.id) return false;
    const owner = ownerSubformId(props.allFields, f.id);
    if (owner && owner !== mySubform.value) return false;
    if (f.type === 'subform' && mySubform.value) return false;
    return fieldOutputParamSpec(f, 'x') !== null;
  }),
);

function labelOf(f: FieldSchema): string {
  const owner = ownerSubformId(props.allFields, f.id);
  if (!owner) return f.label || f.id;
  const sub = flattenFields(props.allFields).find((x) => x.id === owner);
  return `${sub?.label || '子表'} · ${f.label || f.id}`;
}

const pickedFields = computed(() => candidates.value.filter((f) => picked.value[f.id]));

function toggleAll(on: boolean) {
  const next: Record<string, boolean> = {};
  for (const f of candidates.value) next[f.id] = on;
  picked.value = next;
}

watch(
  () => props.visible,
  (v) => {
    if (!v) return;
    step.value = 1;
    draft.value = null;
    toolName.value = '';
    inputKind.value = isUploadField.value ? 'image' : 'text';
    brief.value = isUploadField.value ? `拍下「${props.field.label || '资料'}」的照片，识别后填写下面这些字段` : `根据「${props.field.label || '本字段'}」里的文字，提取并填写下面这些字段`;
    // 默认勾上：主表里空着的文本 / 数字 / 日期 / 选项类字段（不含明细表、成员），最多 12 个
    const next: Record<string, boolean> = {};
    candidates.value
      .filter((f) => !['subform', 'member_picker', 'member_multi', 'department_picker', 'department_multi'].includes(f.type))
      .slice(0, 12)
      .forEach((f) => {
        next[f.id] = true;
      });
    picked.value = next;
  },
  { immediate: true },
);

function formFieldHints(): AiFormFieldHint[] {
  return pickedFields.value
    .map((f, i) => fieldOutputParamSpec(f, `field_${i + 1}`))
    .filter((s): s is NonNullable<typeof s> => Boolean(s))
    .map((s) => ({
      key: s.key,
      label: s.label,
      type: s.type,
      enum: s.enum,
      description: s.description,
      target_field_id: s.target_field_id,
      item: s.item?.map((c) => ({ key: c.key, label: c.label, type: c.type, enum: c.enum, description: c.description, target_field_id: c.target_field_id })),
    }));
}

async function generate() {
  if (!pickedFields.value.length) {
    ElMessage.warning('至少勾一个要让 AI 填的字段');
    return;
  }
  if (!brief.value.trim()) {
    ElMessage.warning('说一句资料是什么');
    return;
  }
  drafting.value = true;
  try {
    const res = await draftAiTool({ brief: brief.value.trim(), form_fields: formFieldHints(), input_kind: inputKind.value });
    draft.value = res;
    toolName.value = res.tool.name;
    step.value = 2;
  } catch (error) {
    if (isConsentError(error)) ElMessage.warning(`${toolErrorMessage(error)}。请联系企业超级管理员在「${extName.center}」页完成外部 AI 授权。`);
    else ElMessage.error(toolErrorMessage(error, 'AI 生成失败'));
  } finally {
    drafting.value = false;
  }
}

/** 发布后按 form_fields 的 target_field_id 自动生成绑定 */
function buildBinding(tool: AiTool, res: AiToolDraftResult): AiBinding {
  const def = tool.definition ?? res.definition;
  const inputs: AiBinding['inputs'] = {};
  let selfUsed = false;
  for (const spec of def.inputs) {
    if (!selfUsed && fieldCanFeedParam(props.field, spec.type)) {
      inputs[spec.key] = { source: 'self' };
      selfUsed = true;
    } else if (spec.type === 'json') {
      inputs[spec.key] = { source: 'record' };
    } else {
      inputs[spec.key] = { source: 'field' };
    }
  }
  const outputs: AiBinding['outputs'] = [];
  for (const f of res.form_fields ?? []) {
    if (f.target_field_id && def.outputs.some((o) => o.key === f.key)) {
      outputs.push({ paramKey: f.key, targetFieldId: f.target_field_id, mode: 'fill_empty' });
    }
  }
  return {
    id: createAiBindingId(),
    toolId: tool.id,
    toolVersion: tool.has_judgement ? tool.version : null,
    toolName: tool.name,
    trigger: isUploadField.value ? 'auto_on_upload' : 'button',
    confirm: 'preview',
    inputs,
    outputs,
  };
}

/** 总开关开着：没试过不能发布。先存成草稿，新开一页去试，试对了发布，再回来挂 */
async function draftOnly(tool: AiTool) {
  emit('update:visible', false);
  try {
    await ElMessageBox.confirm(`「${tool.name}」存成草稿了，还没挂到表单上。先用一份资料试一次，确认都对再发布，然后回到这里点「添加」挂上。`, '去试一次', {
      confirmButtonText: '去试一次',
      cancelButtonText: '以后再试',
    });
    window.open(router.resolve({ path: '/ai-tools', query: { edit: String(tool.id), at: 'test' } }).href, '_blank', 'noopener');
  } catch {
    // 以后再试
  }
}

async function saveAndBind() {
  const res = draft.value;
  if (!res) return;
  const name = toolName.value.trim();
  if (!name) {
    ElMessage.warning(`给${extName.tool}起个名字`);
    return;
  }
  saving.value = true;
  try {
    let asDraft = extName.enabled;
    const create = () =>
      createAiTool({
        name,
        description: res.tool.description,
        icon: res.tool.icon,
        category: res.tool.category,
        definition: res.definition,
        publish: !asDraft,
        source: 'form',
      });
    const { tool, definitionErrors } = await create().catch((error) => {
      // 菜单没读到时，这里还不知道总开关开着：后台说「没试过不能发布」（什么都没建），改存草稿
      if (asDraft || resolveToolError(error)?.code !== 'EXT_TRIAL_REQUIRED') throw error;
      asDraft = true;
      return create();
    });
    if (asDraft) {
      await draftOnly(tool);
      return;
    }
    if (definitionErrors.length || tool.status !== 'published') {
      ElMessage.warning(`${extName.tool}已保存为草稿，但没能发布：${definitionErrors[0] ?? `请到「${extName.center}」里检查后发布`}`);
      emit('update:visible', false);
      return;
    }
    emit('created', { tool, binding: buildBinding(tool, res) });
    emit('update:visible', false);
    ElMessage.success(`「${tool.name}」已发布并挂到本字段，保存表单后生效`);
  } catch (error) {
    ElMessage.error(toolErrorMessage(error, '保存失败'));
  } finally {
    saving.value = false;
  }
}
</script>

<template>
  <ElDialog
    :model-value="visible"
    :title="`从表单反推一个${extName.one}`"
    width="720px"
    append-to-body
    destroy-on-close
    class="ai-form-reverse"
    @update:model-value="(v: boolean) => emit('update:visible', v)"
  >
    <template v-if="step === 1">
      <div class="afr-block">
        <div class="afr-label">资料是什么、从哪来</div>
        <ElInput v-model="brief" type="textarea" :autosize="{ minRows: 2, maxRows: 4 }" maxlength="500" show-word-limit placeholder="例：拍设备铭牌照片，识别后填设备台账" />
        <ElRadioGroup v-model="inputKind" size="small" class="mt-8px">
          <ElRadioButton value="image">看图片</ElRadioButton>
          <ElRadioButton value="text">读文字</ElRadioButton>
          <ElRadioButton value="both">图片 + 文字</ElRadioButton>
        </ElRadioGroup>
        <span class="afr-hint ml-8px">
          {{ isUploadField ? `入参默认取本字段「${field.label}」上传的内容` : `入参默认取本字段「${field.label}」的文字` }}
        </span>
      </div>

      <div class="afr-block">
        <div class="afr-label afr-label--row">
          <span>让 AI 填哪些字段（出参就是这些字段，类型 / 选项照抄）</span>
          <span class="afr-hint">
            已选 {{ pickedFields.length }} / {{ candidates.length }}
            <ElButton text size="small" @click="toggleAll(true)">全选</ElButton>
            <ElButton text size="small" @click="toggleAll(false)">清空</ElButton>
          </span>
        </div>
        <div class="afr-fields">
          <ElCheckbox v-for="f in candidates" :key="f.id" v-model="picked[f.id]" class="afr-field">
            {{ labelOf(f) }}
            <ElTag size="small" effect="plain" type="info" class="ml-4px">{{ fieldOutputParamSpec(f, 'x')?.type }}</ElTag>
          </ElCheckbox>
        </div>
        <ElAlert v-if="!candidates.length" type="warning" :closable="false" show-icon title="这张表单里没有可以让 AI 填写的字段" class="mt-8px" />
      </div>
    </template>

    <template v-else-if="draft">
      <ElAlert type="success" :closable="false" show-icon class="mb-10px">
        <template #title>
          {{ draft.summary }}
          <ElTag v-if="draft.repaired" size="small" type="warning" effect="plain" class="ml-6px">模型第一版有误，已自动修正</ElTag>
        </template>
      </ElAlert>
      <div class="afr-block">
        <div class="afr-label">{{ extName.tool }}名称</div>
        <ElInput v-model="toolName" maxlength="40" show-word-limit />
        <div class="afr-hint mt-4px">{{ draft.tool.description }}</div>
      </div>
      <div class="afr-block">
        <div class="afr-label">入参</div>
        <div class="afr-list">
          <span v-for="p in draft.definition.inputs" :key="p.key" class="afr-chip">{{ p.label }}<i>{{ p.type }}</i></span>
        </div>
      </div>
      <div class="afr-block">
        <div class="afr-label">出参（= 勾选的字段）</div>
        <table class="afr-table">
          <tbody>
            <tr v-for="p in draft.definition.outputs" :key="p.key">
              <td class="afr-table__name">
                {{ p.label }}
                <ElTag v-if="p.judgement" size="small" type="warning" effect="plain" class="ml-4px">判断类</ElTag>
              </td>
              <td class="afr-table__type">{{ p.enum?.length ? p.enum.join(' / ') : p.type }}</td>
              <td class="afr-table__desc">{{ p.description }}</td>
            </tr>
          </tbody>
        </table>
      </div>
      <div class="afr-hint">
        <template v-if="extName.enabled">先存成草稿，用一份资料试过、确认都对才能发布；发布以后在这里点「添加」挂到本字段。</template>
        <template v-else>发布后会自动挂到本字段：{{ isUploadField ? '上传完自动识别' : '按钮触发' }}、先看对照卡再写入、只填空值。细节可以之后在「{{ extName.center }}」里对话修改。</template>
      </div>
    </template>
    <NoSecret />

    <template #footer>
      <ElButton @click="emit('update:visible', false)">取消</ElButton>
      <template v-if="step === 1">
        <ElButton type="primary" :loading="drafting" :disabled="!pickedFields.length" @click="generate">
          <icon-local-ai-sparkle v-if="!drafting" class="mr-4px" />
          AI 生成
        </ElButton>
      </template>
      <template v-else>
        <ElButton @click="step = 1">上一步</ElButton>
        <ElButton type="primary" :loading="saving" @click="saveAndBind">{{ extName.enabled ? '存成草稿，去试一次' : '发布并挂到本字段' }}</ElButton>
      </template>
    </template>
  </ElDialog>
</template>

<style scoped lang="scss">
.afr-block {
  margin-bottom: 14px;
}

.afr-label {
  margin-bottom: 6px;
  font-size: 13px;
  font-weight: 600;
}

.afr-label--row {
  display: flex;
  align-items: center;
  justify-content: space-between;
}

.afr-hint {
  font-size: 12px;
  font-weight: 400;
  color: var(--el-text-color-secondary);
}

.afr-fields {
  display: grid;
  grid-template-columns: repeat(3, 1fr);
  gap: 2px 10px;
  max-height: 260px;
  padding: 8px 10px;
  overflow: auto;
  border: 1px solid var(--el-border-color-lighter);
  border-radius: 6px;
}

.afr-field {
  margin-right: 0;
  overflow: hidden;
  text-overflow: ellipsis;
  white-space: nowrap;
}

.afr-list {
  display: flex;
  flex-wrap: wrap;
  gap: 6px;
}

.afr-chip {
  padding: 2px 8px;
  font-size: 12px;
  background: #f5f3ff;
  border-radius: 4px;

  i {
    margin-left: 4px;
    font-style: normal;
    color: var(--el-text-color-placeholder);
  }
}

.afr-table {
  width: 100%;
  font-size: 12px;
  border-collapse: collapse;

  td {
    padding: 5px 8px;
    vertical-align: top;
    border-bottom: 1px solid var(--el-border-color-lighter);
  }
}

.afr-table__name {
  width: 160px;
  font-weight: 500;
}

.afr-table__type {
  width: 160px;
  color: var(--el-text-color-secondary);
}

.afr-table__desc {
  color: var(--el-text-color-secondary);
}
</style>
