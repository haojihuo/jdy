<script setup lang="ts">
import { computed, onBeforeUnmount, ref, watch } from 'vue';
import { ElAlert, ElButton, ElDescriptions, ElDescriptionsItem, ElEmpty, ElImage, ElRadioButton, ElRadioGroup, ElSkeleton, ElTable, ElTableColumn, ElTag } from 'element-plus';
import SitePreviewFrame from '@/views/app-market/site-items/site-preview-frame.vue';
import { FLAG_LABELS, fetchSiteReview, siteReviewShot, themeName } from '@/views/app-market/site-items/api';
import type { Issue, SiteReviewInfo } from '@/views/app-market/site-items/api';

/**
 * 审核页「官网素材」（契约 29 Q1 / J3）：自动检查结果（本地规则 + Q2 校验）、提醒、截图，
 * 以及 fixture 在三套官方主题下的预览（电脑 / 手机，Q2 渲染）。通过 / 驳回用审核页底部原有按钮（双人：提审人不能自审）。
 */
defineOptions({ name: 'MarketSiteReviewPanel' });

const props = defineProps<{ reviewId: number }>();

const loading = ref(false);
const info = ref<SiteReviewInfo | null>(null);
const failed = ref('');
const shots = ref<string[]>([]);
const device = ref<'desktop' | 'mobile'>('desktop');

function freeShots() {
  shots.value.forEach((u) => URL.revokeObjectURL(u));
  shots.value = [];
}

async function load() {
  if (!props.reviewId) return;
  loading.value = true;
  failed.value = '';
  freeShots();
  try {
    info.value = await fetchSiteReview(props.reviewId);
    const n = Math.min(info.value.package?.screenshot_count ?? 0, 10);
    const urls = await Promise.all(Array.from({ length: n }, (_, i) => siteReviewShot(props.reviewId, i)));
    shots.value = urls.filter((u): u is string => !!u);
  } catch (e: any) {
    info.value = null;
    failed.value = e?.message || '官网素材信息加载失败';
  } finally {
    loading.value = false;
  }
}

watch(() => props.reviewId, load, { immediate: true });
onBeforeUnmount(freeShots);

const pkg = computed(() => info.value?.package ?? null);
const check = computed(() => pkg.value?.check ?? null);
const errors = computed<Issue[]>(() => check.value?.errors ?? []);
const warnings = computed<Issue[]>(() => check.value?.warnings ?? []);
const flags = computed(() => (info.value?.review.flags ?? []).filter((f) => f in FLAG_LABELS));
const items = computed(() => (info.value?.preview?.items ?? []).filter((i) => i.device === device.value));
const statusMeta = computed(() => {
  const s = pkg.value?.check_status;
  if (s === 'PASSED') return { label: '自动检查通过', type: 'success' as const };
  if (s === 'STUB') return { label: '只过了本地规则（素材校验服务未上线）', type: 'warning' as const };
  if (s === 'FAILED') return { label: '自动检查未通过', type: 'danger' as const };
  return { label: s || '未检查', type: 'info' as const };
});
</script>

<template>
  <div class="srp">
    <ElSkeleton v-if="loading" :rows="5" animated />
    <ElAlert v-else-if="failed" type="info" :closable="false" :title="failed">
      <ElButton size="small" link type="primary" @click="load">重试</ElButton>
    </ElAlert>
    <template v-else-if="info && pkg">
      <div class="srp__tags">
        <ElTag :type="statusMeta.type" effect="light">{{ statusMeta.label }}</ElTag>
        <ElTag v-for="f in flags" :key="f" :type="f === 'DUPLICATE_SUSPECTED' || f === 'KIT_STUB' ? 'warning' : 'info'" effect="plain">{{ FLAG_LABELS[f] }}</ElTag>
      </div>
      <ElDescriptions :column="3" size="small" border class="srp__desc">
        <ElDescriptionsItem label="类型">{{ pkg.kind === 'theme' ? '主题' : '区块' }}</ElDescriptionsItem>
        <ElDescriptionsItem label="版本">{{ pkg.version }}<span v-if="info.previous" class="srp__sub">（上一版 {{ info.previous.version }}）</span></ElDescriptionsItem>
        <ElDescriptionsItem label="站点键">{{ pkg.site_key }}</ElDescriptionsItem>
        <ElDescriptionsItem v-if="pkg.kind === 'section'" label="区块类型">{{ pkg.section_type }}</ElDescriptionsItem>
        <ElDescriptionsItem label="适配主题">{{ pkg.themes.map(themeName).join('、') }}</ElDescriptionsItem>
        <ElDescriptionsItem label="变体">{{ pkg.variants.join('、') || '—' }}</ElDescriptionsItem>
        <ElDescriptionsItem label="包大小">{{ (pkg.bytes / 1024).toFixed(1) }} KB</ElDescriptionsItem>
        <ElDescriptionsItem label="SHA-256" :span="2"><code class="srp__sha">{{ pkg.sha256 }}</code></ElDescriptionsItem>
      </ElDescriptions>

      <template v-if="errors.length || warnings.length">
        <h4 class="srp__h">检查明细</h4>
        <ElTable :data="[...errors.map((e) => ({ ...e, level: '错误' })), ...warnings.map((w) => ({ ...w, level: '提醒' }))]" size="small" max-height="240">
          <ElTableColumn prop="level" label="级别" width="70" />
          <ElTableColumn prop="path" label="位置" min-width="160" show-overflow-tooltip />
          <ElTableColumn prop="code" label="代码" width="140" />
          <ElTableColumn prop="message" label="说明" min-width="260" show-overflow-tooltip />
        </ElTable>
      </template>

      <template v-if="shots.length">
        <h4 class="srp__h">截图</h4>
        <div class="srp__shots">
          <ElImage v-for="(u, i) in shots" :key="i" :src="u" :preview-src-list="shots" :initial-index="i" fit="cover" class="srp__shot" />
        </div>
      </template>

      <div class="srp__bar">
        <h4 class="srp__h">官网素材预览（示例数据 × {{ pkg.kind === 'theme' ? '本主题' : '三套官方主题' }}）</h4>
        <ElRadioGroup v-model="device" size="small">
          <ElRadioButton value="desktop">电脑</ElRadioButton>
          <ElRadioButton value="mobile">手机</ElRadioButton>
        </ElRadioGroup>
      </div>
      <ElEmpty v-if="!items.length" :image-size="60" :description="info.preview?.error || (info.preview?.source === 'stub' ? '素材预览服务未上线，请下载包人工检查模板与样式' : '没有预览')" />
      <div v-else class="srp__grid">
        <div v-for="it in items" :key="it.theme + it.device" class="srp__cell">
          <SitePreviewFrame :item="it" :height="device === 'mobile' ? 460 : 280" />
          <div class="srp__sub">{{ themeName(it.theme) }} · {{ it.device === 'mobile' ? '手机' : '电脑' }}</div>
        </div>
      </div>
    </template>
    <ElEmpty v-else description="不是官网素材" :image-size="60" />
  </div>
</template>

<style scoped lang="scss">
.srp {
  &__tags {
    display: flex;
    flex-wrap: wrap;
    gap: 6px;
    margin-bottom: 10px;
  }
  &__desc {
    margin-bottom: 12px;
  }
  &__h {
    margin: 12px 0 8px;
    font-size: 14px;
    font-weight: 600;
  }
  &__sha {
    font-size: 11px;
    word-break: break-all;
  }
  &__shots {
    display: flex;
    gap: 8px;
    overflow-x: auto;
  }
  &__shot {
    flex: none;
    width: 180px;
    height: 110px;
    border-radius: 4px;
  }
  &__bar {
    display: flex;
    align-items: center;
    justify-content: space-between;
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
