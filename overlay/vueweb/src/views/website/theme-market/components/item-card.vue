<script setup lang="ts">
import { computed } from 'vue';
import { ElButton, ElTag } from 'element-plus';
import type { MarketItem } from '@/service/api/site-market';
import { ACTION_TEXT, licenseTag, ownerText, primaryAction, priceText, swatches } from './theme-market-view';

/** Q5：市场卡片（封面 / 色块、标题、出品方、价格、授权状态、主按钮） */
defineOptions({ name: 'ThemeMarketItemCard' });

const props = defineProps<{ item: MarketItem; busy?: boolean }>();
const emit = defineEmits<{ open: [item: MarketItem]; act: [item: MarketItem] }>();

const action = computed(() => primaryAction(props.item));
const tag = computed(() => licenseTag(props.item.license));
const colors = computed(() => swatches(props.item.tokens));
const disabled = computed(() => ['using', 'in-editor', 'unavailable'].includes(action.value));
const btnType = computed(() => (['buy', 'renew', 'claim'].includes(action.value) ? 'warning' : 'primary'));
</script>

<template>
  <div class="tm-card" :class="{ 'is-applied': item.applied }" @click="emit('open', item)">
    <div class="tm-cover" :class="{ dark: item.dark }">
      <img v-if="item.cover" :src="item.cover" :alt="item.title" loading="lazy" referrerpolicy="no-referrer" />
      <div v-else class="tm-swatch">
        <span v-for="c in colors" :key="c" :style="{ background: c }" />
        <em v-if="!colors.length">{{ item.kind === 'theme' ? '主题' : '区块' }}</em>
      </div>
      <ElTag v-if="item.applied" class="tm-flag" type="success" effect="dark" size="small">
        {{ item.kind === 'theme' ? '正在使用' : '已用在页面' }}
      </ElTag>
    </div>
    <div class="tm-body">
      <div class="tm-title" :title="item.title">{{ item.title }}</div>
      <div class="tm-meta">
        <span>{{ ownerText(item) }}</span>
        <span v-if="item.rating">· ★ {{ item.rating }}</span>
        <span v-if="item.kind === 'section' && item.variants.length">· {{ item.variants.length }} 种样式</span>
      </div>
      <div class="tm-summary">{{ item.summary || '—' }}</div>
      <div class="tm-foot">
        <span class="tm-price">{{ priceText(item) }}</span>
        <ElTag v-if="tag" :type="tag.type" size="small">{{ tag.text }}</ElTag>
      </div>
      <ElButton class="tm-btn" size="small" :type="btnType" :disabled="disabled" :loading="busy" @click.stop="emit('act', item)">
        {{ ACTION_TEXT[action] }}
      </ElButton>
    </div>
  </div>
</template>

<style scoped>
.tm-card {
  border: 1px solid var(--el-border-color-lighter);
  border-radius: 8px;
  overflow: hidden;
  background: var(--el-bg-color);
  cursor: pointer;
  transition: box-shadow 0.15s, border-color 0.15s;
  display: flex;
  flex-direction: column;
}
.tm-card:hover {
  border-color: var(--el-color-primary-light-5);
  box-shadow: 0 4px 14px rgba(0, 0, 0, 0.06);
}
.tm-card.is-applied {
  border-color: var(--el-color-success-light-5);
}
.tm-cover {
  position: relative;
  aspect-ratio: 16 / 10;
  background: var(--el-fill-color-light);
  display: flex;
  align-items: center;
  justify-content: center;
  overflow: hidden;
}
.tm-cover img {
  width: 100%;
  height: 100%;
  object-fit: cover;
}
.tm-swatch {
  display: flex;
  gap: 6px;
  align-items: center;
}
.tm-swatch span {
  width: 34px;
  height: 34px;
  border-radius: 50%;
  border: 2px solid #fff;
  box-shadow: 0 1px 4px rgba(0, 0, 0, 0.12);
}
.tm-swatch em {
  font-style: normal;
  color: var(--el-text-color-placeholder);
}
.tm-flag {
  position: absolute;
  top: 8px;
  left: 8px;
}
.tm-body {
  padding: 10px 12px 12px;
  display: flex;
  flex-direction: column;
  gap: 4px;
  flex: 1;
}
.tm-title {
  font-weight: 600;
  white-space: nowrap;
  overflow: hidden;
  text-overflow: ellipsis;
}
.tm-meta {
  font-size: 12px;
  color: var(--el-text-color-secondary);
}
.tm-summary {
  font-size: 12px;
  color: var(--el-text-color-regular);
  line-height: 18px;
  height: 36px;
  overflow: hidden;
}
.tm-foot {
  display: flex;
  align-items: center;
  justify-content: space-between;
  gap: 6px;
  margin-top: 2px;
}
.tm-price {
  color: var(--el-color-danger);
  font-weight: 600;
  font-size: 13px;
}
.tm-btn {
  margin-top: 6px;
  width: 100%;
}
</style>
