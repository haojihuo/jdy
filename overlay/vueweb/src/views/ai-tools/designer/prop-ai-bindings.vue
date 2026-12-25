<script setup lang="ts">
import { computed, reactive, ref, watch } from 'vue';
import { ElButton, ElMessageBox, ElTag, ElTooltip } from 'element-plus';
import type { FieldSchema } from '@/views/form-designer/types/schema';
import type { AiTool } from '@/service/api/ai-tools';
import { AI_BINDINGS_KEY, AI_BINDING_TRIGGERS, type AiBinding, findField, readAiBindings } from '../shared/binding';
import { resolveToolRef } from '../runtime/use-resolved-tools';
import AiBindingDialog from './ai-binding-dialog.vue';
import FormReverseDialog from './form-reverse-dialog.vue';
import { extName } from '@/utils/ext-name';

/**
 * 设计器属性面板「AI 小工具」分组：列出挂在这个字段上的工具，增 / 改 / 删。
 * 配置存 specialSettings.aiBindings，forms-service 原样保存，不需要改后端。
 */

defineOptions({ name: 'PropAiBindings' });

const props = defineProps<{
  field: FieldSchema;
  allFields: FieldSchema[];
  updateValue: (path: string, value: unknown) => void;
}>();

const bindings = computed(() => readAiBindings(props.field));
const dialogVisible = ref(false);
const editing = ref<AiBinding | null>(null);

/** 钉了版本的绑定：工具当前版本（用来提示「有新版本」） */
const currentVersions = reactive<Record<number, number>>({});
watch(
  () => bindings.value.filter((b) => b.toolVersion).map((b) => b.toolId).join(','),
  async () => {
    for (const b of bindings.value) {
      if (!b.toolVersion || currentVersions[b.toolId]) continue;
      const r = await resolveToolRef(b.toolId, null);
      const v = r.tool?.version ?? r.version;
      if (v) currentVersions[b.toolId] = v;
    }
  },
  { immediate: true },
);

function newerVersion(b: AiBinding): number | null {
  const cur = currentVersions[b.toolId];
  return b.toolVersion && cur && cur > b.toolVersion ? cur : null;
}

function write(list: AiBinding[]) {
  props.updateValue(`specialSettings.${AI_BINDINGS_KEY}`, list.map((b) => ({ ...b })));
}

function add() {
  editing.value = null;
  dialogVisible.value = true;
}

function edit(b: AiBinding) {
  editing.value = b;
  dialogVisible.value = true;
}

async function remove(b: AiBinding) {
  try {
    await ElMessageBox.confirm(`移除「${b.toolName || extName.full}」的绑定？不影响${extName.tool}本身。`, '移除绑定', { type: 'warning' });
  } catch {
    return;
  }
  write(bindings.value.filter((x) => x.id !== b.id));
}

function onSave(b: AiBinding) {
  const list = bindings.value.slice();
  const idx = list.findIndex((x) => x.id === b.id);
  if (idx >= 0) list[idx] = b;
  else list.push(b);
  write(list);
}

const reverseVisible = ref(false);

function onReverseCreated(payload: { tool: AiTool; binding: AiBinding }) {
  onSave(payload.binding);
}

function triggerText(b: AiBinding): string {
  if (b.trigger === 'button') return `按钮「${b.label || extName.run}」`;
  return AI_BINDING_TRIGGERS.find((t) => t.value === b.trigger)?.label ?? b.trigger;
}

function confirmText(b: AiBinding): string {
  if (b.confirm === 'direct') return '直接写入';
  if (b.confirm === 'notify') return '只提示不改值';
  return '先看对照卡';
}

function targetsText(b: AiBinding): string {
  const names = b.outputs.map((o) => findField(props.allFields, o.targetFieldId)?.label).filter((x): x is string => Boolean(x));
  if (!names.length) return '未设置目标字段';
  return names.length > 4 ? `${names.slice(0, 4).join('、')} 等 ${names.length} 个字段` : names.join('、');
}

function brokenTargets(b: AiBinding): number {
  return b.outputs.filter((o) => !findField(props.allFields, o.targetFieldId)).length;
}
</script>

<template>
  <div class="prop-ai-bindings">
    <div v-for="b in bindings" :key="b.id" class="prop-ai-bindings__item">
      <div class="prop-ai-bindings__head">
        <icon-local-ai-sparkle class="prop-ai-bindings__icon" />
        <span class="prop-ai-bindings__name">{{ b.toolName || `${extName.tool} #${b.toolId}` }}</span>
        <ElTag size="small" type="info" effect="plain">{{ b.toolVersion ? `v${b.toolVersion}` : '最新' }}</ElTag>
        <ElTooltip v-if="newerVersion(b)" :content="`${extName.tool}已发布 v${newerVersion(b)}，这里仍锁在 v${b.toolVersion}。点「编辑」保存即可升级。`" placement="top">
          <ElTag size="small" type="warning" effect="plain">有新版本 v{{ newerVersion(b) }}</ElTag>
        </ElTooltip>
      </div>
      <div class="prop-ai-bindings__meta">
        <span>{{ triggerText(b) }}</span>
        <span>·</span>
        <span>{{ confirmText(b) }}</span>
        <span v-if="b.extraRules">·</span>
        <ElTooltip v-if="b.extraRules" :content="b.extraRules" placement="top">
          <span>有补充要求</span>
        </ElTooltip>
      </div>
      <div class="prop-ai-bindings__targets">
        {{ b.confirm === 'notify' ? '检查' : '填到' }}：{{ b.confirm === 'notify' && !b.outputs.length ? `${extName.tool}全部出参` : targetsText(b) }}
        <ElTooltip v-if="brokenTargets(b)" content="有目标字段已被删除，运行时会跳过" placement="top">
          <ElTag size="small" type="danger" effect="plain" class="ml-4px">{{ brokenTargets(b) }} 个失效</ElTag>
        </ElTooltip>
      </div>
      <div class="prop-ai-bindings__actions">
        <ElButton text size="small" type="primary" @click="edit(b)">编辑</ElButton>
        <ElButton text size="small" type="danger" @click="remove(b)">移除</ElButton>
      </div>
    </div>

    <div class="prop-ai-bindings__btns">
      <ElButton class="prop-ai-bindings__add" size="small" plain @click="add">
        <icon-local-ai-sparkle class="mr-4px" />
        {{ bindings.length ? `再挂一个${extName.item}` : `挂一个${extName.one}` }}
      </ElButton>
      <ElTooltip :content="`勾选这张表单里要让 AI 填的字段，AI 生成一个出参正好是这些字段的${extName.item}并挂到本字段`" placement="top">
        <ElButton class="prop-ai-bindings__add" size="small" plain @click="reverseVisible = true">从表单反推</ElButton>
      </ElTooltip>
    </div>
    <div class="prop-ai-bindings__tip">
      填表时字段下方出现按钮，点一下 AI 读取资料并填写指定字段；结果需人工确认。也可以设成「提交前 · 只提示不改值」做填写体检。
    </div>

    <AiBindingDialog v-model:visible="dialogVisible" :field="field" :all-fields="allFields" :binding="editing" @save="onSave" />
    <FormReverseDialog v-model:visible="reverseVisible" :field="field" :all-fields="allFields" @created="onReverseCreated" />
  </div>
</template>

<style scoped lang="scss">
.prop-ai-bindings {
  display: flex;
  flex-direction: column;
  gap: 8px;
}

.prop-ai-bindings__item {
  padding: 8px 10px;
  background: #faf9ff;
  border: 1px solid #e4e0fb;
  border-radius: 6px;
}

.prop-ai-bindings__head {
  display: flex;
  gap: 6px;
  align-items: center;
}

.prop-ai-bindings__icon {
  font-size: 14px;
  color: #5b4bd6;
}

.prop-ai-bindings__name {
  flex: 1;
  overflow: hidden;
  font-size: 13px;
  font-weight: 600;
  text-overflow: ellipsis;
  white-space: nowrap;
}

.prop-ai-bindings__meta,
.prop-ai-bindings__targets {
  display: flex;
  flex-wrap: wrap;
  gap: 4px;
  margin-top: 4px;
  font-size: 12px;
  line-height: 1.5;
  color: var(--el-text-color-secondary);
}

.prop-ai-bindings__actions {
  display: flex;
  justify-content: flex-end;
  margin-top: 2px;
}

.prop-ai-bindings__btns {
  display: flex;
  flex-wrap: wrap;
  gap: 6px;

  :deep(.el-button + .el-button) {
    margin-left: 0;
  }
}

.prop-ai-bindings__add {
  --el-button-text-color: #5b4bd6;
  --el-button-border-color: #c9c2f5;
  --el-button-hover-text-color: #4f3fc9;
  --el-button-hover-border-color: #a99cf0;
  --el-button-hover-bg-color: #f5f3ff;
}

.prop-ai-bindings__tip {
  font-size: 12px;
  line-height: 1.5;
  color: var(--el-text-color-placeholder);
}
</style>
