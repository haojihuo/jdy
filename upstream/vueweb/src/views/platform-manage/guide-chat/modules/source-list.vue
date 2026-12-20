<script setup lang="ts">
import { computed } from 'vue';
import { ElTag } from 'element-plus';
import type { GuideRef } from '@/service/api/ai-guide';
import { groupRefs, supportMeta } from '../../sys-guide/modules/guide-view';

/** 资料来源：按模块归类，编号与正文角标一致，点开看整条资料 */
const props = defineProps<{ refs: GuideRef[] }>();
const emit = defineEmits<{ open: [no: number] }>();
const groups = computed(() => groupRefs(props.refs));
</script>

<template>
  <div class="sources">
    <div class="sources__title">资料来源</div>
    <div v-for="g in groups" :key="g.module" class="sources__group">
      <span class="sources__module">{{ g.module }}</span>
      <div class="sources__items">
        <button
          v-for="it in g.items"
          :key="it.ref.id"
          type="button"
          class="sources__item"
          @click="emit('open', it.no)"
        >
          <span class="sources__no">{{ it.no }}</span>
          <span>{{ it.ref.title }}</span>
          <ElTag :type="supportMeta(it.ref.support).type" size="small" effect="plain">
            {{ supportMeta(it.ref.support).label }}
          </ElTag>
          <span v-if="it.ref.audience === 'platform'" class="sources__hint">仅平台内部</span>
          <span v-if="it.ref.confidence === 'low'" class="sources__hint">需再核实</span>
        </button>
      </div>
    </div>
  </div>
</template>

<style scoped lang="scss">
.sources {
  margin-top: 14px;
  padding-top: 10px;
  border-top: 1px solid var(--el-border-color-lighter);
  font-size: 13px;
}

.sources__title {
  margin-bottom: 4px;
  color: var(--el-text-color-secondary);
  font-size: 12px;
}

.sources__group {
  display: flex;
  gap: 10px;
}

.sources__module {
  flex: none;
  width: 84px;
  padding: 4px 0;
  color: var(--el-text-color-secondary);
}

.sources__items {
  flex: 1;
  min-width: 0;
}

.sources__item {
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  gap: 6px;
  width: 100%;
  padding: 4px 6px;
  border: 0;
  border-radius: 4px;
  background: none;
  color: var(--el-text-color-primary);
  text-align: left;
  cursor: pointer;

  &:hover {
    background: var(--el-fill-color-light);
    color: var(--el-color-primary);
  }

  &:focus-visible {
    outline: 2px solid var(--el-color-primary);
  }
}

.sources__no {
  min-width: 18px;
  border-radius: 4px;
  background: var(--el-fill-color);
  color: var(--el-color-primary);
  font-size: 11px;
  line-height: 18px;
  text-align: center;
}

.sources__hint {
  color: var(--el-text-color-secondary);
  font-size: 12px;
}
</style>
