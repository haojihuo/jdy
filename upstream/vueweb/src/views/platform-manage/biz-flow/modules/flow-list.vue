<script setup lang="ts">
import { computed, ref } from 'vue';
import { ElInput } from 'element-plus';
import { Search } from '@element-plus/icons-vue';
import type { BizFlow, FlowSide } from '../flow-types';
import { SIDE_SHORT, groupFlows, readSummary } from './flow-model';

/** 内部左侧栏目：全部流程图按分组列出，可搜名字、可只看有某一方参与的 */
const props = defineProps<{ flows: BizFlow[]; activeId: string }>();
const emit = defineEmits<{ open: [id: string] }>();

const keyword = ref('');
const side = ref<FlowSide | ''>('');
const SIDES: { value: FlowSide | ''; label: string }[] = [
  { value: '', label: '全部' },
  { value: 'enterprise', label: SIDE_SHORT.enterprise },
  { value: 'partner', label: SIDE_SHORT.partner },
  { value: 'platform', label: SIDE_SHORT.platform },
];
const groups = computed(() => groupFlows(props.flows, keyword.value, side.value));
</script>

<template>
  <nav class="flow-list" aria-label="流程图目录">
    <ElInput
      v-model="keyword"
      :prefix-icon="Search"
      clearable
      placeholder="搜流程名字"
      aria-label="搜流程名字"
    />
    <div class="flow-list__filter" role="group" aria-label="只看有某一方参与的">
      <span>谁参与</span>
      <button
        v-for="s in SIDES"
        :key="s.value"
        type="button"
        :aria-pressed="side === s.value"
        @click="side = s.value"
      >
        {{ s.label }}
      </button>
    </div>
    <div class="flow-list__scroll">
      <section v-for="g in groups" :key="g.id">
        <h3>{{ g.name }}</h3>
        <button
          v-for="f in g.items"
          :key="f.id"
          type="button"
          class="flow-list__item"
          :class="{ 'is-active': f.id === activeId }"
          :aria-current="f.id === activeId ? 'page' : undefined"
          @click="emit('open', f.id)"
        >
          <span>{{ f.title }}</span>
          <small v-if="readSummary(f).notOpen">未开放</small>
        </button>
      </section>
      <p v-if="!groups.length" class="flow-list__empty">没有符合的流程图，换个词或选「全部」</p>
    </div>
  </nav>
</template>

<style scoped lang="scss">
.flow-list {
  display: flex;
  flex-direction: column;
  height: 100%;
  min-height: 0;
  color: var(--el-text-color-primary);
}

.flow-list__filter {
  display: flex;
  align-items: center;
  gap: 2px;
  margin-top: 10px;
  color: var(--el-text-color-secondary);
  font-size: 12px;
  white-space: nowrap;

  span {
    margin: 0 auto 0 4px;
  }

  button {
    padding: 4px 7px;
    border: 0;
    border-radius: 4px;
    background: none;
    color: var(--el-text-color-regular);
    font-size: 13px;
    cursor: pointer;

    &[aria-pressed='true'] {
      background: var(--el-color-primary);
      color: #fff;
    }
  }
}

.flow-list__scroll {
  flex: 1;
  min-height: 0;
  margin-top: 4px;
  overflow-y: auto;

  h3 {
    margin: 14px 8px 4px;
    color: var(--el-text-color-secondary);
    font-size: 12px;
    font-weight: 400;
  }
}

.flow-list__item {
  display: flex;
  align-items: center;
  justify-content: space-between;
  gap: 6px;
  width: 100%;
  padding: 8px;
  border: 0;
  border-radius: 6px;
  background: none;
  color: var(--el-text-color-primary);
  font-size: 14px;
  line-height: 1.4;
  text-align: left;
  cursor: pointer;

  &:hover {
    background: var(--el-fill-color);
  }

  small {
    flex: none;
    padding: 0 5px;
    border: 1px solid currentcolor;
    border-radius: 4px;
    color: var(--bf-partner);
    font-size: 12px;
    font-weight: 400;
    line-height: 18px;
  }

  &.is-active {
    background: var(--el-color-primary-light-9);
    color: var(--el-color-primary);
    font-weight: 600;
  }
}

.flow-list button:focus-visible {
  outline: 2px solid var(--el-color-primary);
  outline-offset: -2px;
}

.flow-list__empty {
  margin: 24px 8px;
  color: var(--el-text-color-secondary);
  font-size: 13px;
}
</style>
