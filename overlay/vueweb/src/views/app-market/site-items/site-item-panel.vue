<script setup lang="ts">
import { computed, onBeforeUnmount, ref, watch } from 'vue';
import { ElAlert, ElButton, ElEmpty, ElImage, ElRadioButton, ElRadioGroup, ElSkeleton, ElTag } from 'element-plus';
import { useRouter } from 'vue-router';
import SitePreviewFrame from './site-preview-frame.vue';
import { fetchMySiteTheme, fetchSiteItem, fetchSiteItemPreview, siteItemShot, themeName } from './api';
import type { PreviewResult, SiteItemInfo } from './api';

/**
 * 商品详情页里的「官网素材」卡片（契约 29 Q1：对 site_theme / site_section 显示在线预览与「适用于你的官网」）。
 *   素材信息（主题 / 区块、适配主题、变体）→ 截图 → 在线预览（电脑 / 手机，Q2 渲染 fixture）→ 适用于你的官网（S1 当前主题 + 本企业授权状态）。
 * 购买 / 领取仍用详情页原有按钮（市场下单）；应用到站点在「企业官网 → 主题与区块」（Q5）。
 */
defineOptions({ name: 'MarketSiteItemPanel' });

const props = defineProps<{ code: string }>();
const router = useRouter();

const loading = ref(true);
const info = ref<SiteItemInfo | null>(null);
const failed = ref('');
const shots = ref<string[]>([]);
const device = ref<'desktop' | 'mobile'>('desktop');
const preview = ref<PreviewResult | null>(null);
const pvLoading = ref(false);
const mySite = ref<{ state: 'ok' | 'none' | 'no_feature' | 'unknown'; theme?: string } | null>(null);

function freeShots() {
  shots.value.forEach((u) => URL.revokeObjectURL(u));
  shots.value = [];
}

async function load() {
  loading.value = true;
  failed.value = '';
  freeShots();
  preview.value = null;
  try {
    info.value = await fetchSiteItem(props.code);
    const n = Math.min(info.value.package?.screenshot_count ?? 0, 10);
    const urls = await Promise.all(Array.from({ length: n }, (_, i) => siteItemShot(props.code, i)));
    shots.value = urls.filter((u): u is string => !!u);
    mySite.value = await fetchMySiteTheme();
    loadPreview();
  } catch (e: any) {
    info.value = null;
    failed.value = e?.message || '官网素材信息加载失败';
  } finally {
    loading.value = false;
  }
}

async function loadPreview() {
  if (!info.value?.package || info.value.package.builtin) return;
  pvLoading.value = true;
  try {
    preview.value = await fetchSiteItemPreview(props.code, device.value);
  } catch (e: any) {
    preview.value = { builtin: false, source: 'error', items: [], error: e?.message || '预览暂时不可用' };
  } finally {
    pvLoading.value = false;
  }
}

watch(() => props.code, load, { immediate: true });
watch(device, loadPreview);
onBeforeUnmount(freeShots);

const pkg = computed(() => info.value?.package ?? null);
const kindLabel = computed(() => (info.value?.product.kind === 'theme' ? '官网主题' : '官网区块'));
const items = computed(() => (preview.value?.items ?? []).filter((i) => i.device === device.value));

/** 适用于你的官网 */
const fit = computed<{ type: 'success' | 'warning' | 'info' | 'error'; title: string; desc: string; action?: 'open' | 'website' }>(() => {
  const s = mySite.value;
  const lic = info.value?.license;
  const themes = pkg.value?.themes ?? ['*'];
  if (!s || s.state === 'unknown') return { type: 'info', title: '暂时无法读取你的官网信息', desc: '购买后可在「企业官网 → 主题与区块」里使用。' };
  if (s.state === 'no_feature') return { type: 'warning', title: '当前套餐没有企业官网功能', desc: '官网主题与区块需要开通「企业官网」后才能使用。' };
  if (s.state === 'none') return { type: 'warning', title: '你还没有开通企业官网', desc: '先在「企业官网」里开通站点，再使用这个' + kindLabel.value + '。', action: 'website' };
  const cur = s.theme ?? '';
  const ok = info.value?.product.kind === 'theme' || themes.includes('*') || themes.includes(cur);
  const owned = lic?.valid ? '你已拥有授权，' : lic ? `你的授权状态：${lic.state}，` : '';
  if (!ok) {
    return { type: 'warning', title: `与你当前的主题「${themeName(cur)}」不完全适配`, desc: `${owned}这个区块适配：${themes.map(themeName).join('、')}。换成适配的主题后可用。` };
  }
  return {
    type: 'success',
    title: info.value?.product.kind === 'theme' ? '可以直接用于你的官网（切换主题）' : `适用于你的官网（当前主题「${themeName(cur)}」）`,
    desc: `${owned}${info.value?.official_free ? '平台官方免费素材，开通官网即可使用。' : '购买后在「企业官网 → 主题与区块」里应用。'}`,
    action: lic?.valid || info.value?.official_free ? 'open' : undefined,
  };
});

function go(action?: 'open' | 'website') {
  if (action === 'open') router.push({ path: '/website/theme-market', query: { tab: 'owned' } });
  if (action === 'website') router.push({ path: '/website' });
}
</script>

<template>
  <section class="mk-card msi">
    <div class="msi__head">
      <h3 class="msi__title">{{ kindLabel }}</h3>
      <ElTag v-if="pkg" size="small" effect="plain">{{ pkg.builtin ? '平台内置' : `v${pkg.version}` }}</ElTag>
      <ElTag v-if="info?.official_free" size="small" type="success" effect="light">开通官网免费用</ElTag>
    </div>
    <ElSkeleton v-if="loading" :rows="4" animated />
    <ElAlert v-else-if="failed" type="info" :closable="false" :title="failed" />
    <template v-else-if="info">
      <ElAlert :type="fit.type" :closable="false" show-icon class="msi__fit" :title="fit.title" :description="fit.desc">
        <template v-if="fit.action" #default>
          <div>{{ fit.desc }}</div>
          <ElButton size="small" type="primary" link @click="go(fit.action)">{{ fit.action === 'open' ? '去官网使用' : '去开通官网' }}</ElButton>
        </template>
      </ElAlert>

      <dl v-if="pkg" class="msi__meta">
        <template v-if="info.product.kind === 'section'">
          <dt>区块类型</dt>
          <dd>{{ pkg.section_type }}</dd>
          <dt>适配主题</dt>
          <dd>{{ pkg.themes.map(themeName).join('、') }}</dd>
        </template>
        <template v-if="pkg.variants.length">
          <dt>样式变体</dt>
          <dd>{{ pkg.variants.join('、') }}</dd>
        </template>
        <dt>出品方</dt>
        <dd>{{ pkg.owner === 'platform' ? '平台官方' : '服务商' }}</dd>
      </dl>

      <div v-if="shots.length" class="msi__shots">
        <ElImage v-for="(u, i) in shots" :key="i" :src="u" :preview-src-list="shots" :initial-index="i" fit="cover" class="msi__shot" />
      </div>

      <template v-if="pkg && !pkg.builtin">
        <div class="msi__bar">
          <span class="msi__sub">在线预览（示例数据）</span>
          <ElRadioGroup v-model="device" size="small">
            <ElRadioButton value="desktop">电脑</ElRadioButton>
            <ElRadioButton value="mobile">手机</ElRadioButton>
          </ElRadioGroup>
        </div>
        <ElSkeleton v-if="pvLoading" :rows="3" animated />
        <ElEmpty v-else-if="!items.length" :description="preview?.error || '预览暂时不可用'" :image-size="60" />
        <div v-else class="msi__grid">
          <div v-for="it in items" :key="it.theme + it.device" class="msi__cell">
            <SitePreviewFrame :item="it" />
            <div class="msi__sub">{{ info.product.kind === 'theme' ? info.product.title : `在「${themeName(it.theme)}」主题下` }}</div>
          </div>
        </div>
      </template>
      <p v-else-if="pkg?.builtin" class="msi__sub">平台内置主题：开通企业官网后在「主题」里切换即可预览全站效果。</p>
    </template>
  </section>
</template>

<style scoped lang="scss">
.msi {
  &__head {
    display: flex;
    align-items: center;
    gap: 8px;
    margin-bottom: 12px;
  }
  &__title {
    margin: 0;
    font-size: 16px;
    font-weight: 600;
  }
  &__fit {
    margin-bottom: 12px;
  }
  &__meta {
    display: grid;
    grid-template-columns: 80px 1fr;
    gap: 6px 12px;
    margin: 0 0 12px;
    font-size: 13px;
    dt {
      color: var(--el-text-color-secondary);
    }
    dd {
      margin: 0;
    }
  }
  &__shots {
    display: flex;
    gap: 8px;
    overflow-x: auto;
    margin-bottom: 12px;
  }
  &__shot {
    flex: none;
    width: 160px;
    height: 100px;
    border-radius: 4px;
  }
  &__bar {
    display: flex;
    align-items: center;
    justify-content: space-between;
    margin: 8px 0;
  }
  &__grid {
    display: flex;
    flex-wrap: wrap;
    gap: 12px;
  }
  &__cell {
    display: flex;
    flex-direction: column;
    gap: 4px;
  }
  &__sub {
    color: var(--el-text-color-secondary);
    font-size: 12px;
  }
}
</style>
