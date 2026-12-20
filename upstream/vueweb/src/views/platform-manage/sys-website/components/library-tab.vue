<script setup lang="ts">
import { onMounted, ref } from 'vue';
import { ElAlert, ElButton, ElCard, ElDrawer, ElOption, ElSelect, ElTable, ElTableColumn, ElTag } from 'element-plus';
import {
  type SectionDetail,
  type SectionMeta,
  type ThemeMeta,
  fetchSectionDetail,
  fetchSectionPreviewHtml,
  fetchSections,
  fetchThemes,
  websiteAdminErrorMessage,
} from '@/service/api/website-admin';
import { libraryStatusMeta, ownerText } from './website-admin-view';

/**
 * 主题库 / 区块库（只读，契约 28 S5）：读 site-service resources/themes、resources/sections 的元数据（S2 交付）；
 * 区块可按「变体 × 主题」用 fixture 渲染预览（S1 渲染器，iframe 无脚本沙箱）。上架、下架、服务商主题审核下一波做。
 */
const props = defineProps<{ mode: 'themes' | 'sections' }>();

const themes = ref<ThemeMeta[]>([]);
const sections = ref<SectionMeta[]>([]);
const loading = ref(false);
const error = ref('');

const current = ref<SectionDetail | null>(null);
const drawer = ref(false);
const variant = ref('');
const theme = ref('');
const html = ref('');
const previewError = ref('');
const previewLoading = ref(false);

async function load() {
  loading.value = true;
  error.value = '';
  try {
    themes.value = await fetchThemes();
    if (props.mode === 'sections') sections.value = await fetchSections();
  } catch (e) {
    error.value = websiteAdminErrorMessage(e, '加载失败');
  } finally {
    loading.value = false;
  }
}

async function openSection(row: SectionMeta) {
  drawer.value = true;
  current.value = null;
  html.value = '';
  previewError.value = '';
  try {
    current.value = await fetchSectionDetail(row.type);
    variant.value = current.value.variants[0] ?? '';
    theme.value = themes.value.find((t) => t.is_default)?.key ?? themes.value[0]?.key ?? '';
  } catch (e) {
    previewError.value = websiteAdminErrorMessage(e, '加载失败');
  }
}

async function preview() {
  if (!current.value) return;
  previewLoading.value = true;
  previewError.value = '';
  try {
    html.value = await fetchSectionPreviewHtml({ section: current.value.type, variant: variant.value, theme: theme.value });
  } catch (e) {
    html.value = '';
    previewError.value = websiteAdminErrorMessage(e, '预览失败');
  } finally {
    previewLoading.value = false;
  }
}

function pretty(v: unknown): string {
  return JSON.stringify(v, null, 2);
}

onMounted(() => load());
</script>

<template>
  <div>
    <ElAlert v-if="error" :title="error" type="error" show-icon :closable="false" class="mb-3" />

    <div v-if="mode === 'themes'" v-loading="loading" class="grid grid-cols-1 gap-3 md:grid-cols-3">
      <ElCard v-for="t in themes" :key="t.key" shadow="never">
        <div class="mb-2 flex items-center gap-2">
          <span class="font-600">{{ t.name }}</span>
          <ElTag v-if="t.is_default" size="small">默认</ElTag>
          <ElTag size="small" :type="libraryStatusMeta(t.status).type">{{ libraryStatusMeta(t.status).label }}</ElTag>
        </div>
        <div class="mb-2 flex gap-1">
          <span v-for="c in t.swatches" :key="c" class="inline-block h-6 w-6 border border-gray-200 rounded" :style="{ background: c }" />
        </div>
        <div class="mb-1 text-12px text-gray-600">{{ t.description }}</div>
        <div class="text-12px text-gray-400">
          {{ t.key }} · v{{ t.version || '—' }} · {{ ownerText(t.owner) }} · {{ t.price_mode === 'paid' ? '付费' : '免费' }}
        </div>
        <div v-if="t.industry.length" class="text-12px text-gray-400">适合：{{ t.industry.join('、') }}</div>
        <div v-if="t.customizable.length" class="text-12px text-gray-400">客户可调：{{ t.customizable.join('、') }}</div>
      </ElCard>
      <div v-if="!loading && !themes.length" class="text-12px text-gray-400">没有主题（S2 主题目录为空）</div>
    </div>

    <ElCard v-else shadow="never">
      <ElTable v-loading="loading" :data="sections" size="small" empty-text="没有区块（S2 区块目录为空）">
        <ElTableColumn label="区块" min-width="160">
          <template #default="{ row }">
            <div>{{ row.title }}</div>
            <div class="text-12px text-gray-400">{{ row.type }}</div>
          </template>
        </ElTableColumn>
        <ElTableColumn label="变体" min-width="200">
          <template #default="{ row }">
            <ElTag v-for="v in row.variants" :key="v" size="small" class="mb-1 mr-1">{{ v }}</ElTag>
          </template>
        </ElTableColumn>
        <ElTableColumn label="数据" width="90">
          <template #default="{ row }">{{ row.collection ? '表单内容' : '区块内' }}</template>
        </ElTableColumn>
        <ElTableColumn label="出品 / 价格" width="130">
          <template #default="{ row }">{{ ownerText(row.owner) }} · {{ row.price_mode === 'paid' ? '付费' : '免费' }}</template>
        </ElTableColumn>
        <ElTableColumn label="状态" width="90">
          <template #default="{ row }">
            <ElTag size="small" :type="libraryStatusMeta(row.status).type">{{ libraryStatusMeta(row.status).label }}</ElTag>
          </template>
        </ElTableColumn>
        <ElTableColumn label="" width="80" align="right">
          <template #default="{ row }">
            <ElButton size="small" link type="primary" @click="openSection(row)">查看</ElButton>
          </template>
        </ElTableColumn>
      </ElTable>
    </ElCard>

    <ElDrawer v-model="drawer" :title="current ? `${current.title}（${current.type}）` : '区块'" size="70%" destroy-on-close>
      <template v-if="current">
        <div class="mb-2 text-12px text-gray-600">{{ current.description }}</div>
        <div class="mb-2 flex flex-wrap items-center gap-2">
          <ElSelect v-model="variant" size="small" class="w-40" placeholder="变体">
            <ElOption v-for="v in current.variants" :key="v" :label="v" :value="v" />
          </ElSelect>
          <ElSelect v-model="theme" size="small" class="w-40" placeholder="主题">
            <ElOption v-for="t in themes" :key="t.key" :label="t.name" :value="t.key" />
          </ElSelect>
          <ElButton size="small" :loading="previewLoading" :disabled="!current.has_fixture" @click="preview">用示例参数预览</ElButton>
          <span v-if="!current.has_fixture" class="text-12px text-gray-400">没有 fixture.json，不能预览</span>
        </div>
        <ElAlert v-if="previewError" :title="previewError" type="warning" show-icon :closable="false" class="mb-2" />
        <iframe v-if="html" :srcdoc="html" sandbox="" referrerpolicy="no-referrer" class="mb-3 h-100 w-full border border-gray-200 rounded" title="区块预览" />
        <div class="grid grid-cols-1 gap-3 lg:grid-cols-2">
          <div>
            <div class="mb-1 font-600">参数 Schema</div>
            <pre class="max-h-120 overflow-auto rounded bg-gray-50 p-2 text-12px">{{ pretty(current.schema) }}</pre>
          </div>
          <div>
            <div class="mb-1 font-600">示例参数（fixture）</div>
            <pre class="max-h-120 overflow-auto rounded bg-gray-50 p-2 text-12px">{{ current.fixture ? pretty(current.fixture) : '—' }}</pre>
          </div>
        </div>
      </template>
      <ElAlert v-else-if="previewError" :title="previewError" type="error" show-icon :closable="false" />
    </ElDrawer>
  </div>
</template>
