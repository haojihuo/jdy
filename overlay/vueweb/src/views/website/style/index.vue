<script setup lang="ts">
import { computed, onBeforeUnmount, ref, watch } from 'vue';
import { ElAlert, ElButton, ElColorPicker, ElForm, ElFormItem, ElInput, ElMessage, ElOption, ElRadioButton, ElRadioGroup, ElSelect, ElTag } from 'element-plus';
import { type BrandConfig, type PreviewResult, type SiteConfig, extractWebsiteErrorMessage, websiteApi } from '@/service/api/website';
import SiteGate from '../components/site-gate.vue';
import PreviewFrame from '../components/preview-frame.vue';
import ImageInput from '../components/schema-form/image-input.vue';
import { isColor } from '../components/schema-form/schema-utils';
import { useWebsite } from '../components/use-website';
import { FONT_FALLBACK } from '../components/website-view';

/**
 * 企业官网 S3：风格 —— 选主题（S2 三套：稳重蓝 / 科技深色 / 简约白）、主色辅色、logo、标题字体、站点名称。
 * 右边用当前未保存的风格实时预览首页；保存 = PATCH /website/site/settings {theme, brand, revision}。
 */
defineOptions({ name: 'WebsiteStyle' });

const { state, patchSettings, themeDefs } = useWebsite();

const theme = ref('');
const brand = ref<BrandConfig>({ name: '', logo: '', primary: '', accent: '', font: '' });
const saving = ref(false);
const loadedKey = ref('');

const dirty = computed(() => Boolean(loadedKey.value) && JSON.stringify({ t: theme.value, b: brand.value }) !== loadedKey.value);

function load(): void {
  if (!state.config) return;
  theme.value = state.config.theme;
  brand.value = { ...state.config.brand };
  loadedKey.value = JSON.stringify({ t: theme.value, b: brand.value });
}
watch(
  () => [state.phase, state.config] as const,
  ([phase]) => {
    if (phase === 'ready' && !dirty.value) load();
  },
  { immediate: true },
);

const themes = computed(() => state.catalog.themes.filter((t) => t.status !== 'offline'));
const current = computed(() => themeDefs.value[theme.value] || null);
const fonts = computed(() => (current.value && current.value.fonts.length ? current.value.fonts : FONT_FALLBACK));

function pickTheme(key: string): void {
  if (key === theme.value) return;
  const prev = current.value;
  const next = themeDefs.value[key];
  theme.value = key;
  if (!next) return;
  // 配色没改过（还是上一个主题的默认）就跟着换；改过的保留
  if (!prev || (brand.value.primary || '').toLowerCase() === prev.defaults.primary.toLowerCase() || !brand.value.primary) brand.value.primary = next.defaults.primary;
  if (!prev || (brand.value.accent || '').toLowerCase() === prev.defaults.accent.toLowerCase() || !brand.value.accent) brand.value.accent = next.defaults.accent;
  if (next.fonts.length && !next.fonts.some((f) => f.key === brand.value.font)) brand.value.font = next.defaults.font || next.fonts[0].key;
}

function resetColors(): void {
  if (!current.value) return;
  brand.value.primary = current.value.defaults.primary;
  brand.value.accent = current.value.defaults.accent;
}

const errors = computed(() => {
  const out: string[] = [];
  if (!theme.value) out.push('请选择主题');
  if (Array.from(brand.value.name || '').length > 40) out.push('站点名称最多 40 字');
  if (brand.value.primary && !isColor(brand.value.primary)) out.push('主色格式应为 #RRGGBB');
  if (brand.value.accent && !isColor(brand.value.accent)) out.push('辅色格式应为 #RRGGBB');
  return out;
});

async function save(): Promise<void> {
  if (errors.value.length) {
    ElMessage.warning(errors.value[0]);
    return;
  }
  saving.value = true;
  try {
    await patchSettings({ theme: theme.value, brand: { ...brand.value, name: brand.value.name.trim() } });
    loadedKey.value = JSON.stringify({ t: theme.value, b: brand.value });
    ElMessage.success('风格已保存，发布后对外生效');
  } catch (error) {
    ElMessage.error(extractWebsiteErrorMessage(error, '保存失败'));
  } finally {
    saving.value = false;
  }
}

// 预览：风格改动 700ms 后用草稿配置出一次预览
const device = ref<'pc' | 'mobile'>('pc');
const preview = ref<PreviewResult | null>(null);
const previewLoading = ref(false);
const previewError = ref('');
let timer: ReturnType<typeof setTimeout> | null = null;
let seq = 0;
watch(
  () => [state.phase, theme.value, JSON.stringify(brand.value)] as const,
  ([phase]) => {
    if (phase !== 'ready' || !state.config || !theme.value) return;
    if (timer) clearTimeout(timer);
    timer = setTimeout(async () => {
      const my = ++seq;
      previewLoading.value = true;
      try {
        const api = await websiteApi();
        const config: SiteConfig = { ...JSON.parse(JSON.stringify(state.config)), theme: theme.value, brand: { ...brand.value } };
        const res = await api.preview({ page: 'home', config });
        if (my === seq) {
          preview.value = res;
          previewError.value = '';
        }
      } catch (error) {
        if (my === seq) previewError.value = `预览失败：${extractWebsiteErrorMessage(error)}`;
      } finally {
        if (my === seq) previewLoading.value = false;
      }
    }, 700);
  },
  { immediate: true },
);
onBeforeUnmount(() => {
  if (timer) clearTimeout(timer);
});
</script>

<template>
  <SiteGate title="风格" fill>
    <template #tags>
      <ElTag v-if="dirty" type="warning" size="small" effect="plain">有未保存的修改</ElTag>
    </template>
    <template #actions>
      <ElButton :disabled="!dirty" @click="load">放弃修改</ElButton>
      <ElButton type="primary" :loading="saving" :disabled="!dirty" @click="save">保存</ElButton>
    </template>
    <div class="st">
      <div class="st-left">
        <h5 class="st-h">主题</h5>
        <div class="st-themes">
          <div v-for="t in themes" :key="t.key" class="st-theme" :class="{ on: t.key === theme }" @click="pickTheme(t.key)">
            <div class="st-swatch" :class="{ dark: t.dark }">
              <i v-for="(c, i) in t.swatches.slice(0, 4)" :key="i" :style="{ background: c }" />
            </div>
            <b>{{ t.name }}</b>
            <ElTag v-if="t.is_default" size="small" effect="plain">默认</ElTag>
            <p>{{ t.description }}</p>
          </div>
        </div>
        <ElAlert v-if="themes.length === 0" type="warning" title="主题目录是空的，请联系平台" :closable="false" />

        <h5 class="st-h">品牌</h5>
        <ElForm label-width="84px" @submit.prevent>
          <ElFormItem label="站点名称">
            <ElInput v-model="brand.name" maxlength="40" show-word-limit placeholder="显示在导航栏和浏览器标签上" />
          </ElFormItem>
          <ElFormItem label="Logo">
            <ImageInput v-model="brand.logo" />
          </ElFormItem>
          <ElFormItem label="主色">
            <div class="flex items-center gap-8px">
              <ElColorPicker v-model="brand.primary" />
              <ElInput v-model="brand.primary" class="w-110px" maxlength="7" placeholder="#1F5FBF" />
            </div>
          </ElFormItem>
          <ElFormItem label="辅色">
            <div class="flex items-center gap-8px">
              <ElColorPicker v-model="brand.accent" />
              <ElInput v-model="brand.accent" class="w-110px" maxlength="7" placeholder="#F29B30" />
              <ElButton text type="primary" :disabled="!current" @click="resetColors">用主题默认配色</ElButton>
            </div>
          </ElFormItem>
          <ElFormItem label="标题字体">
            <ElSelect v-model="brand.font" class="w-220px">
              <ElOption v-for="f in fonts" :key="f.key" :value="f.key" :label="f.title" />
            </ElSelect>
          </ElFormItem>
        </ElForm>
        <p v-for="e in errors" :key="e" class="st-err">{{ e }}</p>
        <p class="st-tip">字体只用系统自带字体，不从外部加载；颜色会自动用在按钮、标题装饰、链接上。改完要「发布」后访客才能看到。</p>
      </div>
      <div class="st-right">
        <div class="st-tool">
          <span class="st-muted">首页预览（未保存的风格也能看）</span>
          <span class="flex-1" />
          <ElRadioGroup v-model="device" size="small">
            <ElRadioButton value="pc">电脑</ElRadioButton>
            <ElRadioButton value="mobile">手机</ElRadioButton>
          </ElRadioGroup>
        </div>
        <PreviewFrame :result="preview" :device="device" :loading="previewLoading" :error="previewError" />
      </div>
    </div>
  </SiteGate>
</template>

<style scoped lang="scss">
.st {
  display: flex;
  flex: 1;
  min-height: 0;
}
.st-left {
  width: 420px;
  flex-shrink: 0;
  padding: 16px 20px;
  overflow-y: auto;
  border-right: 1px solid var(--el-border-color-lighter);
}
.st-right {
  flex: 1;
  min-width: 0;
  display: flex;
  flex-direction: column;
}
.st-tool {
  display: flex;
  align-items: center;
  padding: 8px 14px;
  border-bottom: 1px solid var(--el-border-color-lighter);
}
.st-h {
  font-size: 14px;
  margin: 6px 0 10px;
}
.st-themes {
  display: grid;
  grid-template-columns: 1fr 1fr;
  gap: 10px;
  margin-bottom: 18px;
}
.st-theme {
  border: 1px solid var(--el-border-color-lighter);
  border-radius: 8px;
  padding: 10px;
  cursor: pointer;
  font-size: 13px;
  p {
    font-size: 12px;
    color: var(--el-text-color-secondary);
    line-height: 1.5;
    margin-top: 4px;
  }
  .el-tag {
    margin-left: 6px;
  }
  &.on {
    border-color: var(--el-color-primary);
    box-shadow: 0 0 0 1px var(--el-color-primary);
  }
}
.st-swatch {
  display: flex;
  height: 34px;
  border-radius: 6px;
  overflow: hidden;
  margin-bottom: 8px;
  border: 1px solid var(--el-border-color-lighter);
  i {
    flex: 1;
  }
}
.st-err {
  font-size: 12px;
  color: var(--el-color-danger);
}
.st-tip,
.st-muted {
  font-size: 12px;
  color: var(--el-text-color-secondary);
  line-height: 1.6;
}
</style>
