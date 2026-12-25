<script setup lang="ts">
import { computed } from 'vue';
import { PRODUCT_STATUS, metaOf } from '@/components/market-seller';
import { EvidenceLinks, LEVELS, diffLines, leftText, needsLevel, reasonName } from '@/components/market-govern';
import type { ProductRequest } from '@/service/api/market-govern';

/** 一张处理单的内容：原因、证据、备注、发起之后的变化 */
defineOptions({ name: 'RequestBody' });
const props = defineProps<{ row: ProductRequest; showLeft?: boolean }>();

const reason = computed(() => [reasonName(props.row.reason_code), props.row.reason].filter(Boolean).join('，') || '没有写');
const level = computed(() => (needsLevel(props.row.action) && props.row.level && props.row.level !== 'NONE' ? LEVELS.find((l) => l.value === props.row.level)?.label : ''));
const changes = computed(() => diffLines(props.row.diff, (s) => metaOf(PRODUCT_STATUS, s).label));
</script>

<template>
  <div>
    <p>原因：{{ reason }}</p>
    <p v-if="level">性质：{{ level }}</p>
    <p v-if="row.stranded_plan">付了钱还没装的客户怎么安排：{{ row.stranded_plan }}</p>
    <p v-if="row.internal_note">内部备注：{{ row.internal_note }}</p>
    <div v-if="row.evidence?.length" class="rqb__ev"><span>证据：</span><EvidenceLinks :items="row.evidence" /></div>
    <div v-if="changes.length" class="rqb__diff">
      <b>发起之后商品有变化：</b>
      <span v-for="c in changes" :key="c.field">{{ c.field }} {{ c.from }} → {{ c.to }}</span>
    </div>
    <p v-if="showLeft && row.expires_at" class="rqb__left">{{ leftText(row.expires_at) }}，过期后要重新发起</p>
  </div>
</template>

<style scoped>
.rqb__ev {
  display: flex;
  gap: 4px;
}

.rqb__ev > span {
  flex: none;
}

.rqb__diff {
  display: flex;
  flex-wrap: wrap;
  gap: 2px 12px;
  margin: 4px 0;
  padding: 6px 10px;
  border-radius: 6px;
  background: var(--el-color-warning-light-9);
}

.rqb__left {
  color: var(--el-text-color-secondary);
}
</style>
