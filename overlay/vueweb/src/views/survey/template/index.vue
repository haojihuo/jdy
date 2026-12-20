<script setup lang="ts">
import { computed, onMounted, ref } from 'vue';
import { useRouter } from 'vue-router';
import { ElButton, ElDialog, ElEmpty, ElIcon, ElInput, ElMessage, ElMessageBox, ElSkeleton, ElTag } from 'element-plus';
import { Delete, View } from '@element-plus/icons-vue';
import type { SurveyQuestion, SurveyTemplateBrief, SurveyTemplateFull } from '@/service/api/survey';
import { deleteSurveyTemplate, fetchSurveyTemplate, fetchSurveyTemplates, surveyErrorMessage, useSurveyTemplate } from '@/service/api/survey';
import { questionNumbers, typeMeta } from '../shared/question-types';

/** 问卷管理 → 模板中心：内置 6 套 + 企业另存的模板；预览题目结构 → 一键使用 */
defineOptions({ name: 'SurveyTemplate' });

const router = useRouter();
const loading = ref(false);
const items = ref<SurveyTemplateBrief[]>([]);
const category = ref('');

const CATEGORY_LABEL: Record<string, string> = {
  customer: '客户',
  event: '活动',
  hr: '人事',
  product: '产品',
  training: '培训',
  general: '通用',
  custom: '企业自定义',
};

const categories = computed(() => {
  const set = new Set(items.value.map((t) => t.category));
  return ['', ...Array.from(set)];
});

const filtered = computed(() => (category.value ? items.value.filter((t) => t.category === category.value) : items.value));

async function load() {
  loading.value = true;
  try {
    items.value = await fetchSurveyTemplates();
  } catch (e) {
    ElMessage.error(surveyErrorMessage(e, '加载失败'));
  } finally {
    loading.value = false;
  }
}
onMounted(load);

// ---------- 预览 ----------
const previewVisible = ref(false);
const preview = ref<SurveyTemplateFull | null>(null);
const previewLoading = ref(false);

async function openPreview(t: SurveyTemplateBrief) {
  previewVisible.value = true;
  previewLoading.value = true;
  preview.value = null;
  try {
    preview.value = await fetchSurveyTemplate(t.id);
  } catch (e) {
    ElMessage.error(surveyErrorMessage(e, '加载失败'));
    previewVisible.value = false;
  } finally {
    previewLoading.value = false;
  }
}

const previewNumbers = computed(() => questionNumbers(preview.value?.schema.questions ?? []));

function optionSummary(q: SurveyQuestion): string {
  const labels = (q.options ?? []).map((o) => o.label);
  if (!labels.length) return '';
  return labels.length > 5 ? `${labels.slice(0, 5).join(' / ')} …` : labels.join(' / ');
}

// ---------- 使用 ----------
const useVisible = ref(false);
const useTarget = ref<SurveyTemplateBrief | null>(null);
const useTitle = ref('');
const using = ref(false);

function openUse(t: SurveyTemplateBrief) {
  useTarget.value = t;
  useTitle.value = t.name;
  useVisible.value = true;
}

async function confirmUse() {
  if (!useTarget.value) return;
  using.value = true;
  try {
    const s = await useSurveyTemplate(useTarget.value.id, useTitle.value.trim() || undefined);
    useVisible.value = false;
    previewVisible.value = false;
    ElMessage.success('已创建问卷，正在打开编辑器');
    const r = router.resolve({ name: 'survey-editor', query: { id: String(s.id) } });
    window.open(r.href, '_blank');
    router.push({ name: 'survey_list' });
  } catch (e) {
    ElMessage.error(surveyErrorMessage(e, '创建失败'));
  } finally {
    using.value = false;
  }
}

async function remove(t: SurveyTemplateBrief) {
  try {
    await ElMessageBox.confirm(`删除模板「${t.name}」？`, '确认删除', { type: 'warning', confirmButtonText: '删除' });
  } catch {
    return;
  }
  try {
    await deleteSurveyTemplate(t.id);
    ElMessage.success('已删除');
    await load();
  } catch (e) {
    ElMessage.error(surveyErrorMessage(e, '删除失败'));
  }
}
</script>

<template>
  <div class="tpl">
    <header class="tpl__bar">
      <div class="tpl__cats">
        <button
          v-for="c in categories"
          :key="c"
          type="button"
          class="tpl__cat"
          :class="{ 'is-active': category === c }"
          @click="category = c"
        >
          {{ c ? CATEGORY_LABEL[c] ?? c : '全部' }}
        </button>
      </div>
      <span class="tpl__count">{{ filtered.length }} 个模板</span>
    </header>

    <ElSkeleton v-if="loading && !items.length" :rows="6" animated />
    <ElEmpty v-else-if="!filtered.length" description="暂无模板" />

    <div v-else class="tpl__grid">
      <article v-for="t in filtered" :key="t.id" class="tcard">
        <div class="tcard__band" :style="{ background: `linear-gradient(135deg, ${t.color}, ${t.color}88)` }">
          <span class="tcard__cat">{{ CATEGORY_LABEL[t.category] ?? t.category }}</span>
          <ElTag v-if="!t.builtin" size="small" effect="dark" class="tcard__mine">企业模板</ElTag>
        </div>
        <div class="tcard__body">
          <h3 class="tcard__name">{{ t.name }}</h3>
          <p class="tcard__desc">{{ t.description || '—' }}</p>
          <div class="tcard__meta">{{ t.question_count }} 题 · 已使用 {{ t.use_count }} 次</div>
        </div>
        <footer class="tcard__foot">
          <ElButton size="small" text :icon="View" @click="openPreview(t)">预览</ElButton>
          <ElButton v-if="t.can_delete" size="small" text type="danger" :icon="Delete" @click="remove(t)">删除</ElButton>
          <span class="flex-1" />
          <ElButton size="small" type="primary" @click="openUse(t)">使用模板</ElButton>
        </footer>
      </article>
    </div>

    <!-- 预览 -->
    <ElDialog v-model="previewVisible" :title="preview?.name ?? '模板预览'" width="680px" append-to-body destroy-on-close>
      <ElSkeleton v-if="previewLoading" :rows="8" animated />
      <div v-else-if="preview" class="pv">
        <div class="pv__head" :style="{ borderColor: preview.schema.theme.color }">
          <h2>{{ preview.schema.title }}</h2>
          <p>{{ preview.schema.description }}</p>
        </div>
        <ol class="pv__list">
          <li v-for="q in preview.schema.questions" :key="q.id" class="pv__q" :class="`pv__q--${q.type}`">
            <template v-if="q.type === 'pagebreak'">
              <div class="pv__pb">— 分页 —</div>
            </template>
            <template v-else>
              <div class="pv__q-title">
                <span v-if="previewNumbers.get(q.id)" class="pv__num">{{ previewNumbers.get(q.id) }}.</span>
                {{ q.title }}
                <span v-if="q.required" class="pv__req">*</span>
                <ElTag size="small" effect="plain" class="ml-6px">
                  <ElIcon class="mr-2px"><component :is="typeMeta(q.type).icon" /></ElIcon>
                  {{ typeMeta(q.type).label }}
                </ElTag>
              </div>
              <div v-if="optionSummary(q)" class="pv__opts">{{ optionSummary(q) }}</div>
              <div v-if="q.rows?.length" class="pv__opts">行：{{ q.rows.map((r) => r.label).join(' / ') }}</div>
            </template>
          </li>
        </ol>
      </div>
      <template #footer>
        <ElButton @click="previewVisible = false">关闭</ElButton>
        <ElButton v-if="preview" type="primary" @click="openUse(preview)">使用此模板</ElButton>
      </template>
    </ElDialog>

    <!-- 使用 -->
    <ElDialog v-model="useVisible" title="用模板创建问卷" width="440px" append-to-body>
      <ElInput v-model="useTitle" placeholder="问卷标题" maxlength="200" @keyup.enter="confirmUse" />
      <p class="text-12px text-[var(--el-text-color-secondary)] mt-8px">创建后进入编辑器，可以随意增删题目；不会影响模板本身。</p>
      <template #footer>
        <ElButton @click="useVisible = false">取消</ElButton>
        <ElButton type="primary" :loading="using" @click="confirmUse">创建并编辑</ElButton>
      </template>
    </ElDialog>
  </div>
</template>

<style scoped lang="scss">
.tpl {
  padding: 16px;
}
.tpl__bar {
  display: flex;
  align-items: center;
  justify-content: space-between;
  margin-bottom: 16px;
}
.tpl__cats {
  display: flex;
  flex-wrap: wrap;
  gap: 6px;
}
.tpl__cat {
  padding: 5px 14px;
  border: 1px solid var(--el-border-color-lighter);
  border-radius: 999px;
  background: var(--el-bg-color);
  color: var(--el-text-color-regular);
  font-size: 13px;
  cursor: pointer;
  transition: all 0.15s;

  &:hover {
    border-color: var(--el-color-primary-light-5);
    color: var(--el-color-primary);
  }
  &.is-active {
    border-color: var(--el-color-primary);
    background: var(--el-color-primary);
    color: #fff;
  }
}
.tpl__count {
  font-size: 12.5px;
  color: var(--el-text-color-secondary);
}
.tpl__grid {
  display: grid;
  grid-template-columns: repeat(auto-fill, minmax(260px, 1fr));
  gap: 16px;
}
.tcard {
  display: flex;
  flex-direction: column;
  overflow: hidden;
  border: 1px solid var(--el-border-color-lighter);
  border-radius: 14px;
  background: var(--el-bg-color);
  transition: transform 0.15s, box-shadow 0.15s;

  &:hover {
    transform: translateY(-2px);
    box-shadow: 0 10px 28px rgb(15 23 42 / 10%);
  }
}
.tcard__band {
  position: relative;
  height: 72px;
}
.tcard__cat {
  position: absolute;
  top: 10px;
  left: 12px;
  padding: 2px 8px;
  border-radius: 999px;
  background: rgb(255 255 255 / 25%);
  color: #fff;
  font-size: 11px;
}
.tcard__mine {
  position: absolute;
  top: 10px;
  right: 10px;
  border: none;
  background: rgb(0 0 0 / 35%);
}
.tcard__body {
  flex: 1;
  padding: 12px 14px 4px;
}
.tcard__name {
  margin: 0 0 4px;
  font-size: 15px;
  font-weight: 600;
}
.tcard__desc {
  display: -webkit-box;
  min-height: 36px;
  margin: 0;
  overflow: hidden;
  -webkit-box-orient: vertical;
  -webkit-line-clamp: 2;
  font-size: 12.5px;
  line-height: 1.45;
  color: var(--el-text-color-secondary);
}
.tcard__meta {
  margin-top: 6px;
  font-size: 12px;
  color: var(--el-text-color-placeholder);
}
.tcard__foot {
  display: flex;
  align-items: center;
  padding: 6px 8px 8px;
  border-top: 1px dashed var(--el-border-color-lighter);
}

.pv__head {
  padding: 4px 0 10px 12px;
  border-left: 4px solid;
  margin-bottom: 12px;

  h2 {
    margin: 0 0 4px;
    font-size: 18px;
  }
  p {
    margin: 0;
    font-size: 13px;
    color: var(--el-text-color-secondary);
  }
}
.pv__list {
  margin: 0;
  padding: 0;
  list-style: none;
}
.pv__q {
  padding: 10px 12px;
  border: 1px solid var(--el-border-color-lighter);
  border-radius: 10px;
  margin-bottom: 8px;

  &--section {
    background: var(--el-fill-color-lighter);
  }
  &--pagebreak {
    padding: 0;
    border: none;
  }
}
.pv__pb {
  padding: 4px 0;
  text-align: center;
  font-size: 12px;
  color: var(--el-text-color-placeholder);
}
.pv__q-title {
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  font-size: 14px;
  font-weight: 500;
}
.pv__num {
  margin-right: 4px;
  color: var(--el-text-color-secondary);
}
.pv__req {
  margin-left: 2px;
  color: var(--el-color-danger);
}
.pv__opts {
  margin-top: 4px;
  font-size: 12.5px;
  color: var(--el-text-color-secondary);
}
</style>
