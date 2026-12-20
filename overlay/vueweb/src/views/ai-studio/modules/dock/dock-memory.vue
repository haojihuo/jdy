<script setup lang="ts">
import { computed, ref } from 'vue';
import { ElButton, ElInput, ElMessage, ElMessageBox, ElRadioButton, ElRadioGroup, ElSwitch, ElTag } from 'element-plus';
import {
  AI_MEMORY_MAX,
  type AiMemory,
  type AiMemoryScope,
  createMemory,
  deleteMemory,
  memoryErrorMessage,
  updateMemory,
} from '@/service/api/ai-memory';
import DockEmpty from './dock-empty.vue';

/** 记忆库：告诉 AI 一次，以后都记得。企业级的要 AI 管理员才能改 */
defineOptions({ name: 'AiStudioDockMemory' });

const props = defineProps<{
  sessionId: number;
  memories: AiMemory[];
  /** 能不能改企业级的 */
  canManage: boolean;
  readonly?: boolean;
}>();

const emit = defineEmits<{ (e: 'changed'): void }>();

const scope = ref<AiMemoryScope>('session');
const draft = ref('');
const adding = ref(false);
const editingId = ref(0);
const editingText = ref('');
const working = ref(0);

const groups = computed(() =>
  [
    { key: 'session' as const, title: '只用于这套系统', items: props.memories.filter((m) => m.scope === 'session') },
    { key: 'company' as const, title: '整个企业都生效', items: props.memories.filter((m) => m.scope === 'company') },
  ].filter((g) => g.items.length > 0),
);

function editable(m: AiMemory) {
  if (props.readonly) return false;
  return m.scope === 'session' || props.canManage;
}

async function add() {
  const content = draft.value.trim();
  if (!content || adding.value) return;
  adding.value = true;
  try {
    await createMemory({
      scope: scope.value,
      content,
      ...(scope.value === 'session' ? { session_id: props.sessionId } : {}),
    });
    draft.value = '';
    ElMessage.success('记住了，后面的生成和修改都会参考');
    emit('changed');
  } catch (e) {
    ElMessage.error(memoryErrorMessage(e, '没记上，请稍后再试'));
  } finally {
    adding.value = false;
  }
}

async function run(m: AiMemory, work: () => Promise<unknown>, fallback: string) {
  working.value = m.id;
  try {
    await work();
    emit('changed');
    return true;
  } catch (e) {
    ElMessage.error(memoryErrorMessage(e, fallback));
    emit('changed');
    return false;
  } finally {
    working.value = 0;
  }
}

function beginEdit(m: AiMemory) {
  editingId.value = m.id;
  editingText.value = m.content;
}

async function saveEdit(m: AiMemory) {
  const content = editingText.value.trim();
  if (!content) return;
  if (content === m.content || (await run(m, () => updateMemory(m.id, { content }), '没改成，请稍后再试'))) {
    editingId.value = 0;
  }
}

async function remove(m: AiMemory) {
  try {
    await ElMessageBox.confirm(
      m.scope === 'company' ? '删除后整个企业的系统都不再参考这一条。' : '删除后这套系统不再参考这一条。',
      '删除这条记忆',
      { confirmButtonText: '删除', cancelButtonText: '取消', type: 'warning' },
    );
  } catch {
    return;
  }
  await run(m, () => deleteMemory(m.id), '没删掉，请稍后再试');
}
</script>

<template>
  <div class="flex flex-col gap-3">
    <div v-if="!readonly" class="dock-memory__new rd-8px p-3">
      <ElInput
        v-model="draft"
        type="textarea"
        :autosize="{ minRows: 2, maxRows: 6 }"
        resize="none"
        :maxlength="AI_MEMORY_MAX"
        placeholder="想让 AI 一直记住的事，比如：我们的「车间」都叫「工区」；金额统一保留两位小数"
      />
      <div class="mt-2 flex flex-wrap items-center gap-2">
        <ElRadioGroup v-if="canManage" v-model="scope" size="small">
          <ElRadioButton value="session">只用于这套系统</ElRadioButton>
          <ElRadioButton value="company">整个企业</ElRadioButton>
        </ElRadioGroup>
        <span v-else class="text-12px text-[var(--el-text-color-secondary)]">只用于这套系统</span>
        <ElButton class="ml-auto" size="small" type="primary" :loading="adding" :disabled="!draft.trim()" @click="add">
          记住
        </ElButton>
      </div>
    </div>

    <DockEmpty
      v-if="!memories.length"
      title="还没有记住什么"
      hint="在上面写一条，或者在对话里说「以后都……」，AI 会先问你要不要记下来。"
    />

    <section v-for="g in groups" :key="g.key">
      <div class="mb-1.5 text-13px font-600">
        {{ g.title }}
        <span v-if="g.key === 'company' && !canManage" class="ml-1 text-12px text-[var(--el-text-color-secondary)] font-400">
          由 AI 管理员维护
        </span>
      </div>
      <div class="flex flex-col gap-2">
        <article v-for="m in g.items" :key="m.id" class="dock-card rd-8px p-3" :class="{ 'is-off': !m.enabled }">
          <template v-if="editingId === m.id">
            <ElInput
              v-model="editingText"
              type="textarea"
              :autosize="{ minRows: 2, maxRows: 8 }"
              resize="none"
              :maxlength="AI_MEMORY_MAX"
            />
            <div class="mt-2 flex justify-end gap-1">
              <ElButton size="small" @click="editingId = 0">取消</ElButton>
              <ElButton size="small" type="primary" :loading="working === m.id" :disabled="!editingText.trim()" @click="saveEdit(m)">
                保存
              </ElButton>
            </div>
          </template>
          <template v-else>
            <div class="flex items-start gap-2">
              <p class="dock-memory__text m-0 min-w-0 flex-1 whitespace-pre-wrap break-words text-14px leading-relaxed">{{ m.content }}</p>
              <ElSwitch
                v-if="editable(m)"
                class="shrink-0"
                size="small"
                :model-value="m.enabled"
                :loading="working === m.id"
                :aria-label="m.enabled ? '停用这条记忆' : '启用这条记忆'"
                @update:model-value="(v) => run(m, () => updateMemory(m.id, { enabled: Boolean(v) }), '没改成，请稍后再试')"
              />
              <ElTag v-else-if="!m.enabled" size="small" type="info">已停用</ElTag>
            </div>
            <div class="mt-1 flex items-center gap-1">
              <span class="text-12px text-[var(--el-text-color-secondary)]">{{ m.source === 'chat' ? '来自对话' : '手动添加' }}</span>
              <template v-if="editable(m)">
                <ElButton class="ml-auto" size="small" text type="primary" @click="beginEdit(m)">修改</ElButton>
                <ElButton size="small" text type="danger" @click="remove(m)">删除</ElButton>
              </template>
            </div>
          </template>
        </article>
      </div>
    </section>
  </div>
</template>

<style scoped>
.dock-card {
  border: 1px solid var(--el-border-color-lighter);
  background: var(--el-bg-color);
}
.dock-card.is-off .dock-memory__text {
  color: var(--el-text-color-secondary);
}
.dock-memory__new {
  background: var(--el-fill-color-light);
}
</style>
