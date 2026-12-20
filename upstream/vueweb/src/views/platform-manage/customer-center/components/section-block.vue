<script setup lang="ts">
import { computed } from 'vue';
import { sectionView, serviceName } from '../customer-center-utils';

/**
 * 区块：C0 §4.5 的 sections[key]。ok → 默认插槽；not_configured → 「未接入」；其他 → 「暂不可用」。
 * 也可以不传 env，直接传 result（直调网关接口的 Result）。
 */
defineOptions({ name: 'CustomerCenterSectionBlock' });

const props = defineProps<{
  title?: string;
  env?: Api.CustomerCenter.TabEnvelope | null;
  sectionKey?: string;
  result?: Api.CustomerCenter.Result<unknown> | null;
}>();

type View = { state: 'ok' | 'loading' } | { state: 'not_configured' | 'unavailable'; text: string };

const view = computed<View>(() => {
  if (props.result !== undefined) {
    const r = props.result;
    if (r === null) return { state: 'loading' };
    return r.available && r.data !== null ? { state: 'ok' } : { state: 'unavailable', text: r.reason || '暂不可用' };
  }
  return sectionView(props.env?.sections?.[props.sectionKey ?? '']);
});
</script>

<template>
  <div class="cc-section" :data-section="sectionKey" :data-state="view.state">
    <div v-if="title" class="cc-section-title">{{ title }}</div>
    <slot v-if="view.state === 'ok'" />
    <div v-else-if="view.state === 'loading'" v-loading="true" class="cc-section-loading" />
    <div v-else class="cc-section-down" :class="`is-${view.state}`">
      <span class="cc-section-down__tag">{{ view.state === 'not_configured' ? '未接入' : '暂不可用' }}</span>
      <span v-if="sectionKey" class="cc-muted">{{ serviceName(sectionKey) }}</span>
      <span v-if="view.state === 'unavailable' && view.text !== '暂不可用'" class="cc-muted">· {{ view.text }}</span>
      <span v-if="view.state === 'unavailable'" class="cc-muted">（其他区块不受影响）</span>
    </div>
  </div>
</template>

<style scoped lang="scss">
.cc-section-down {
  display: flex;
  align-items: center;
  gap: 8px;
  padding: 14px 16px;
  border: 1px dashed var(--el-border-color);
  border-radius: 6px;
  background: var(--el-fill-color-lighter);
  font-size: 13px;
}

.cc-section-loading {
  height: 60px;
}

.cc-section-down__tag {
  font-weight: 600;
  color: var(--el-color-warning);
}

.cc-section-down.is-not_configured .cc-section-loading {
  height: 60px;
}

.cc-section-down__tag {
  color: var(--el-text-color-secondary);
}
</style>
