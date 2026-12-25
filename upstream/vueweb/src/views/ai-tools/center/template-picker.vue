<script setup lang="ts">
import { computed, ref, watch } from 'vue';
import { ElButton, ElDialog, ElInput, ElMessage, vLoading } from 'element-plus';
import { Search } from '@element-plus/icons-vue';
import { extName } from '@/utils/ext-name';
import { AI_TOOL_CATEGORY_LABELS, type AiTool, type AiToolTemplate, type AiToolsMeta, createAiTool, fetchAiToolTemplates, toolErrorMessage } from '@/service/api/ai-tools';

/**
 * 从内置模板建工具：选一个 → 立刻生成草稿（可选「直接发布」）→ 打开搭建器。
 * 总开关开着时没有「直接发布」：从模板建的也要先试过，确认都对才能发布（后台也拦）。
 */

defineOptions({ name: 'TemplatePicker' });

const props = defineProps<{
  visible: boolean;
}>();

const emit = defineEmits<{
  (e: 'update:visible', v: boolean): void;
  (e: 'created', tool: AiTool, openBuilder: boolean): void;
}>();

const loading = ref(false);
const creating = ref<string | null>(null);
const templates = ref<AiToolTemplate[]>([]);
const meta = ref<AiToolsMeta | null>(null);
const keyword = ref('');

const filtered = computed(() => {
  const k = keyword.value.trim().toLowerCase();
  return templates.value.filter(
    (t) => !k || t.name.toLowerCase().includes(k) || t.description.toLowerCase().includes(k) || t.scenes.some((s) => s.toLowerCase().includes(k)),
  );
});

async function load() {
  loading.value = true;
  try {
    const r = await fetchAiToolTemplates();
    templates.value = r.templates;
    meta.value = r.meta;
  } catch (error) {
    ElMessage.error(toolErrorMessage(error, '加载模板失败'));
  } finally {
    loading.value = false;
  }
}

watch(
  () => props.visible,
  (v) => {
    if (v && !templates.value.length) load();
  },
  { immediate: true },
);

function unavailable(t: AiToolTemplate): string {
  if (t.needs_ocr && !meta.value?.ocr_available) return '管理员未开通证照识别服务';
  // 隐患识别走专用的识别服务，不用视觉模型
  if (t.mode === 'hazard') return meta.value?.hazard_available ? '' : '管理员未开通隐患识别服务';
  if (!t.needs_ocr && t.inputs.some((p) => p.type === 'image' || p.type === 'images') && !meta.value?.vision_available) return '本环境未配置视觉模型';
  return '';
}

async function use(t: AiToolTemplate, publish: boolean) {
  creating.value = t.key;
  try {
    const { tool, definitionErrors } = await createAiTool({ name: t.name, template_key: t.key, publish });
    if (definitionErrors.length) ElMessage.warning(`已创建草稿，但有 ${definitionErrors.length} 处需要调整`);
    else ElMessage.success(publish ? `「${t.name}」已创建并发布，可以挂到表单上了` : `「${t.name}」已创建为草稿`);
    emit('created', tool, !publish || definitionErrors.length > 0);
    emit('update:visible', false);
  } catch (error) {
    ElMessage.error(toolErrorMessage(error, '创建失败'));
  } finally {
    creating.value = null;
  }
}
</script>

<template>
  <ElDialog :model-value="visible" title="从模板创建" width="920px" append-to-body destroy-on-close @update:model-value="(v: boolean) => emit('update:visible', v)">
    <div class="tp-toolbar">
      <ElInput v-model="keyword" :prefix-icon="Search" placeholder="搜索模板：铭牌、证书、隐患、发票" clearable class="tp-search" />
      <span class="tp-hint">模板只是起点：创建后可以改输入、输出和任务说明，再发布成自己的版本。</span>
    </div>
    <div v-loading="loading" class="tp-grid">
      <p v-if="!loading && !filtered.length" class="tp-empty">没有符合「{{ keyword }}」的模板，换个关键词试试。</p>
      <article v-for="t in filtered" :key="t.key" class="tp-card" :class="{ 'is-unavailable': unavailable(t) }">
        <div class="tp-card__head">
          <h3 class="tp-card__name">{{ t.name }}</h3>
          <span class="tp-tag">{{ AI_TOOL_CATEGORY_LABELS[t.category] ?? t.category }}</span>
          <span v-if="t.mode === 'ocr'" class="tp-tag">证照 OCR</span>
          <span v-if="t.mode === 'workflow'" class="tp-tag">工作流</span>
          <span v-if="t.mode === 'hazard'" class="tp-tag">带法规依据</span>
          <span v-if="t.level" class="tp-tag">{{ t.level }}</span>
        </div>
        <p class="tp-card__desc">{{ t.description }}</p>
        <dl class="tp-card__io">
          <div>
            <dt>输入</dt>
            <dd>{{ t.inputs.map((p) => p.label).join('、') }}</dd>
          </div>
          <div>
            <dt>输出</dt>
            <dd>{{ t.dynamic_outputs ? '挂到表单时按目标字段决定' : t.outputs.map((p) => p.label).join('、') }}</dd>
          </div>
        </dl>
        <p v-if="t.scenes.length" class="tp-card__scenes">适用：{{ t.scenes.join('、') }}</p>
        <div class="tp-card__actions">
          <span v-if="unavailable(t)" class="tp-unavailable">{{ unavailable(t) }}，暂时不能使用</span>
          <template v-else>
            <ElButton v-if="extName.enabled" type="primary" :loading="creating === t.key" :disabled="Boolean(creating) && creating !== t.key" @click="use(t, false)">建草稿，去试一次</ElButton>
            <template v-else>
              <ElButton :loading="creating === t.key" @click="use(t, false)">创建草稿并编辑</ElButton>
              <ElButton type="primary" :loading="creating === t.key" @click="use(t, true)">直接启用</ElButton>
            </template>
          </template>
        </div>
      </article>
    </div>
  </ElDialog>
</template>

<style scoped lang="scss">
/* 这个对话框挂在 body 上，拿不到 .ai-tools 里的变量，颜色直接写（和 shared/ui.scss 同一套值） */
.tp-toolbar {
  display: flex;
  gap: 16px;
  align-items: center;
  margin-bottom: 16px;
}

.tp-search {
  flex: 0 0 300px;
}

.tp-hint {
  font-size: 13px;
  color: #566072;
}

.tp-grid {
  display: grid;
  grid-template-columns: repeat(2, minmax(0, 1fr));
  gap: 16px;
  min-height: 160px;
  max-height: 62vh;
  padding-right: 4px;
  overflow: auto;
}

.tp-empty {
  grid-column: 1 / -1;
  margin: 32px 0;
  font-size: 14px;
  color: #566072;
  text-align: center;
}

.tp-card {
  display: flex;
  flex-direction: column;
  gap: 10px;
  padding: 16px;
  border: 1px solid #e3e7ee;
  border-radius: 12px;
  transition: border-color 0.15s;

  &:hover {
    border-color: var(--el-color-primary-light-7);
  }

  &.is-unavailable {
    background: #f4f6fa;

    &:hover {
      border-color: #e3e7ee;
    }
  }
}

.tp-card__head {
  display: flex;
  flex-wrap: wrap;
  gap: 6px 8px;
  align-items: center;
}

.tp-card__name {
  margin: 0;
  font-size: 16px;
  font-weight: 600;
  color: #1a2233;
}

.tp-tag {
  display: inline-flex;
  align-items: center;
  height: 22px;
  padding: 0 8px;
  font-size: 12px;
  color: #566072;
  background: #f4f6fa;
  border-radius: 6px;
}

.tp-card__desc {
  margin: 0;
  font-size: 13px;
  line-height: 1.6;
  color: #566072;
}

.tp-card__io {
  display: flex;
  flex-direction: column;
  gap: 6px;
  margin: 0;

  > div {
    display: flex;
    gap: 10px;
    align-items: baseline;
  }

  dt {
    flex: 0 0 auto;
    padding: 1px 8px;
    font-size: 12px;
    color: #566072;
    background: #f4f6fa;
    border-radius: 4px;
  }

  dd {
    min-width: 0;
    margin: 0;
    font-size: 13px;
    line-height: 1.6;
    color: #364152;
  }
}

.tp-card__scenes {
  margin: 0;
  font-size: 12px;
  color: #6b7483;
}

.tp-card__actions {
  display: flex;
  gap: 12px;
  align-items: center;
  justify-content: flex-end;
  padding-top: 4px;
  margin-top: auto;

  .el-button + .el-button {
    margin-left: 0;
  }
}

.tp-unavailable {
  font-size: 13px;
  color: #9a5a06;
}
</style>
