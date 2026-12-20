<script setup lang="ts">
import { computed, ref, watch } from 'vue';
import { ElAlert, ElButton, ElDescriptions, ElDescriptionsItem, ElDrawer, ElImage, ElOption, ElRadioButton, ElRadioGroup, ElSelect, ElTag } from 'element-plus';
import type { MarketItem } from '@/service/api/site-market';
import { siteMarketApi, siteMarketErrorText } from '@/service/api/site-market';
import type { PreviewResult, SiteConfig } from '@/service/api/website';
import { websiteApi } from '@/service/api/website';
import PreviewFrame from '@/views/website/components/preview-frame.vue';
import { ACTION_TEXT, licenseTag, ownerText, primaryAction, priceText } from './theme-market-view';

/**
 * Q5：商品详情抽屉 ——「在自己的站点上试穿」：site-service 拿当前草稿 + 候选主题 / 区块拼临时配置（POST market/try-on，不落库），
 * 再交给企业端 POST /website/preview 出一次性预览地址（S1：CSP sandbox，拿不到平台 cookie）。渲染器里没有的素材只看截图。
 */
defineOptions({ name: 'ThemeMarketItemDetail' });

const props = defineProps<{ item: MarketItem | null; hasSite: boolean; busy?: boolean }>();
const visible = defineModel<boolean>({ required: true });
const emit = defineEmits<{ act: [item: MarketItem]; remove: [item: MarketItem] }>();

const device = ref<'pc' | 'mobile'>('pc');
const variant = ref('');
const preview = ref<PreviewResult | null>(null);
const loading = ref(false);
const error = ref('');
let seq = 0;

const action = computed(() => (props.item ? primaryAction(props.item) : 'unavailable'));
const tag = computed(() => (props.item ? licenseTag(props.item.license) : null));
const canTry = computed(() => Boolean(props.item?.previewable && props.hasSite));

async function tryOn(): Promise<void> {
  const it = props.item;
  preview.value = null;
  error.value = '';
  if (!it || !canTry.value) return;
  const my = ++seq;
  loading.value = true;
  try {
    const api = await siteMarketApi();
    const r = await api.tryOn({ kind: it.kind, key: it.key, variant: variant.value || undefined });
    if (my !== seq) return;
    if (!Object.keys(r.config).length) return;
    const w = await websiteApi();
    const p = await w.preview({ page: r.page, config: r.config as unknown as SiteConfig });
    if (my !== seq) return;
    // 区块试穿：直接定位到试穿的区块（预览地址是一次性令牌，带锚点不影响）
    preview.value = r.anchor && p.url ? { ...p, url: `${p.url}#${r.anchor}` } : p;
  } catch (e) {
    if (my === seq) error.value = siteMarketErrorText(e, '预览生成失败');
  } finally {
    if (my === seq) loading.value = false;
  }
}

watch(
  () => [visible.value, props.item?.kind, props.item?.key] as const,
  ([open]) => {
    if (!open) return;
    variant.value = props.item?.variants[0]?.key ?? '';
    device.value = 'pc';
    tryOn();
  },
  { immediate: true },
);
</script>

<template>
  <ElDrawer v-model="visible" :title="item?.title || ''" size="78%" destroy-on-close>
    <div v-if="item" class="tmd">
      <div class="tmd-main">
        <div class="tmd-bar">
          <ElRadioGroup v-model="device" size="small">
            <ElRadioButton value="pc">电脑</ElRadioButton>
            <ElRadioButton value="mobile">手机</ElRadioButton>
          </ElRadioGroup>
          <ElSelect v-if="item.kind === 'section' && item.variants.length > 1" v-model="variant" size="small" style="width: 160px" @change="tryOn">
            <ElOption v-for="v in item.variants" :key="v.key" :label="v.title" :value="v.key" />
          </ElSelect>
          <span class="tmd-tip">{{ canTry ? '用你自己站点的内容试穿，不会改动草稿' : '' }}</span>
        </div>
        <ElAlert v-if="!hasSite && item.previewable" type="info" :closable="false" show-icon title="还没开通官网：开通后可以用自己的内容试穿。下面是截图。" />
        <ElAlert v-else-if="!item.previewable" type="info" :closable="false" show-icon title="这个素材还在同步到渲染器，暂时只能看截图。" />
        <div v-if="canTry" class="tmd-frame">
          <PreviewFrame :result="preview" :device="device" :loading="loading" :error="error" />
        </div>
        <div v-else class="tmd-shots">
          <ElImage v-for="(s, i) in item.screenshots" :key="s" :src="s" :preview-src-list="item.screenshots" :initial-index="i" fit="cover" />
          <div v-if="!item.screenshots.length" class="tmd-empty">服务商没有提供截图</div>
        </div>
      </div>
      <div class="tmd-side">
        <div class="tmd-price">{{ priceText(item) }}</div>
        <ElTag v-if="tag" :type="tag.type">{{ tag.text }}</ElTag>
        <ElDescriptions :column="1" size="small" border class="tmd-desc">
          <ElDescriptionsItem label="类型">{{ item.kind === 'theme' ? '整站主题' : '页面区块' }}</ElDescriptionsItem>
          <ElDescriptionsItem label="出品方">{{ ownerText(item) }}</ElDescriptionsItem>
          <ElDescriptionsItem v-if="item.version" label="版本">{{ item.version }}</ElDescriptionsItem>
          <ElDescriptionsItem v-if="item.industry.length" label="适用行业">{{ item.industry.join('、') }}</ElDescriptionsItem>
          <ElDescriptionsItem v-if="item.kind === 'section' && item.variants.length" label="样式">
            {{ item.variants.map((v) => v.title).join('、') }}
          </ElDescriptionsItem>
          <ElDescriptionsItem v-if="item.sales !== null" label="已售">{{ item.sales }}</ElDescriptionsItem>
        </ElDescriptions>
        <p class="tmd-summary">{{ item.summary }}</p>
        <ElButton
          type="primary"
          :loading="busy"
          :disabled="['using', 'in-editor', 'unavailable'].includes(action)"
          @click="emit('act', item)"
        >
          {{ ACTION_TEXT[action] }}
        </ElButton>
        <ElButton v-if="item.kind === 'section' && item.in_editor" @click="emit('remove', item)">从编辑器移除</ElButton>
        <p class="tmd-note">
          购买 / 领取在应用市场完成，买断或订阅都会生成授权；授权到期后已发布的页面保留，但不能再次发布，直到续费或更换。
          已购客户可以自己决定是否升级到服务商的新版本。
        </p>
      </div>
    </div>
  </ElDrawer>
</template>

<style scoped>
.tmd {
  display: flex;
  gap: 16px;
  height: 100%;
}
.tmd-main {
  flex: 1;
  min-width: 0;
  display: flex;
  flex-direction: column;
  gap: 8px;
}
.tmd-bar {
  display: flex;
  align-items: center;
  gap: 10px;
}
.tmd-tip {
  font-size: 12px;
  color: var(--el-text-color-secondary);
}
.tmd-frame {
  flex: 1;
  min-height: 480px;
  display: flex;
}
.tmd-frame > * {
  flex: 1;
}
.tmd-shots {
  display: grid;
  grid-template-columns: repeat(auto-fill, minmax(260px, 1fr));
  gap: 10px;
}
.tmd-empty {
  color: var(--el-text-color-placeholder);
  padding: 40px 0;
  text-align: center;
}
.tmd-side {
  width: 280px;
  flex-shrink: 0;
  display: flex;
  flex-direction: column;
  gap: 10px;
  align-items: flex-start;
}
.tmd-side .el-button {
  width: 100%;
  margin-left: 0;
}
.tmd-desc {
  width: 100%;
}
.tmd-price {
  font-size: 20px;
  font-weight: 600;
  color: var(--el-color-danger);
}
.tmd-summary {
  margin: 0;
  font-size: 13px;
  line-height: 20px;
  color: var(--el-text-color-regular);
}
.tmd-note {
  margin: 0;
  font-size: 12px;
  line-height: 18px;
  color: var(--el-text-color-secondary);
}
</style>
