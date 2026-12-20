<script setup lang="ts">
import type { FlowSide } from '../flow-types';
import { SIDE_NAMES } from '../flow-types';

/** 图例：颜色看是哪一方，外形看是哪种步骤，线看怎么往下走 */
const SIDES = Object.keys(SIDE_NAMES) as FlowSide[];
const SHAPES = [
  { kind: 'start', name: '开始' },
  { kind: 'action', name: '人来操作' },
  { kind: 'decision', name: '判断，分几种情况' },
  { kind: 'auto', name: '系统自动' },
  { kind: 'end', name: '结束' },
];
const LINES = [
  { kind: 'plain', name: '接着往下' },
  { kind: 'handover', name: '换人接手' },
  { kind: 'back', name: '退回' },
];
</script>

<template>
  <dl class="legend" aria-label="图例">
    <div>
      <dt>颜色</dt>
      <dd v-for="s in SIDES" :key="s" :class="`bf-${s}`">
        <i class="legend__side" />{{ SIDE_NAMES[s] }}
      </dd>
    </div>
    <div>
      <dt>外形</dt>
      <dd v-for="s in SHAPES" :key="s.kind">
        <svg class="legend__shape" width="26" height="16" aria-hidden="true">
          <path v-if="s.kind === 'decision'" d="M6 1.5 H20 L25 8 L20 14.5 H6 L1 8 Z" />
          <template v-else>
            <rect
              x="1.5"
              y="1.5"
              width="23"
              height="13"
              :rx="s.kind === 'start' || s.kind === 'end' ? 6.5 : 2"
              :stroke-width="s.kind === 'end' ? 3 : 1.5"
            />
            <path v-if="s.kind === 'auto'" d="M5.5 2 V14 M20.5 2 V14" />
          </template>
        </svg>
        {{ s.name }}
      </dd>
    </div>
    <div>
      <dt>连线</dt>
      <dd v-for="l in LINES" :key="l.kind">
        <svg class="legend__line" :class="`is-${l.kind}`" width="32" height="12" aria-hidden="true">
          <path class="legend__path" d="M4 6 H25" />
          <path class="legend__arrow" d="M32 6 L23 1.5 V10.5 Z" />
          <circle v-if="l.kind === 'handover'" class="legend__arrow" cx="4" cy="6" r="3.5" />
        </svg>
        {{ l.name }}
      </dd>
    </div>
  </dl>
</template>

<style scoped lang="scss">
.legend {
  display: flex;
  flex-wrap: wrap;
  gap: 6px 24px;
  margin: 0;
  color: var(--el-text-color-regular);
  font-size: 12px;
  line-height: 18px;

  > div {
    display: flex;
    flex-wrap: wrap;
    gap: 4px 12px;
  }

  dt {
    color: var(--el-text-color-secondary);
  }

  dd {
    display: inline-flex;
    align-items: center;
    gap: 5px;
    margin: 0;
  }
}

.legend__side {
  width: 12px;
  height: 12px;
  border-radius: 3px;
  background: var(--side);
}

.legend__shape {
  fill: none;
  stroke: var(--el-text-color-regular);
  stroke-width: 1.5;
}

.legend__line {
  --line: var(--el-text-color-secondary);

  &.is-handover {
    --line: var(--el-text-color-primary);
  }

  &.is-back {
    --line: var(--el-color-danger);
  }
}

.legend__path {
  stroke: var(--line);
  stroke-width: 1.5;

  .is-handover & {
    stroke-width: 2.5;
  }

  .is-back & {
    stroke-dasharray: 5 3;
  }
}

.legend__arrow {
  fill: var(--line);
}
</style>
