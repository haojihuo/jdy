<script setup lang="ts">
import { computed } from 'vue';
import { ElButton } from 'element-plus';
import {
  ArrowLeft,
  ArrowRight,
  Close,
  RefreshLeft,
  TopRight,
  WarningFilled,
} from '@element-plus/icons-vue';
import type { BizFlow } from '../flow-types';
import { KIND_NAMES, SIDE_SHORT, nextChoices, viewSteps } from './flow-model';

/** 步骤详情，停在图的下方：看一步的说明，也是「一步一步看」的控制台 */
const props = defineProps<{
  flow: BizFlow;
  stepId: string;
  walking: boolean;
  canBack: boolean;
  /** path 换成可直接打开的地址 */
  linkOf: (path: string) => string;
}>();
const emit = defineEmits<{
  go: [id: string];
  back: [];
  restart: [];
  walk: [];
  close: [];
}>();

const view = computed(() => viewSteps(props.flow).find((v) => v.step.id === props.stepId));
const choices = computed(() => nextChoices(props.flow, props.stepId));
/** 判断要用户自己选；其他岔路有主线（第一条），直接给「下一步」 */
const deciding = computed(() => view.value?.step.kind === 'decision' && choices.value.length > 1);

const hint = computed(() => {
  if (!choices.value.length) return '这条路走完了';
  return deciding.value ? '选一种情况往下看' : '接下来';
});
</script>

<template>
  <section v-if="view" class="panel" :class="`bf-${view.lane.side}`" aria-label="步骤详情">
    <header>
      <b class="panel__no">{{ view.no }}</b>
      <div class="panel__name" aria-live="polite">
        <h3>{{ view.step.title }}</h3>
        <span>{{ KIND_NAMES[view.step.kind] }}</span>
      </div>
      <ElButton size="small" text :icon="Close" @click="emit('close')">
        {{ walking ? '退出' : '关闭' }}
      </ElButton>
    </header>

    <div class="panel__body">
      <dl>
        <div>
          <dt>谁来做</dt>
          <dd>
            <span class="panel__side">{{ SIDE_SHORT[view.lane.side] }}</span>
            <strong>{{ view.lane.name }}</strong>
            <span class="panel__who">{{ view.lane.who }}</span>
          </dd>
        </div>
        <div>
          <dt>在哪里</dt>
          <dd>
            <span class="panel__where">{{ view.step.where || '系统自己完成，不用人操作' }}</span>
            <a
              v-if="view.step.path"
              class="panel__link"
              :href="linkOf(view.step.path)"
              target="_blank"
              rel="noopener noreferrer"
            >
              打开这个页面
              <TopRight aria-hidden="true" />
              <span class="panel__sr">（新标签页）</span>
            </a>
          </dd>
        </div>
      </dl>
      <dl>
        <div>
          <dt>做什么</dt>
          <dd>{{ view.step.desc }}</dd>
        </div>
        <div v-if="view.step.result">
          <dt>做完后</dt>
          <dd>{{ view.step.result }}</dd>
        </div>
        <div v-if="view.step.warn" class="panel__warn">
          <dt><WarningFilled aria-hidden="true" />注意</dt>
          <dd>{{ view.step.warn }}</dd>
        </div>
      </dl>
    </div>

    <footer>
      <ElButton v-if="walking" :icon="ArrowLeft" :disabled="!canBack" @click="emit('back')">
        上一步
      </ElButton>
      <span class="panel__hint">{{ hint }}</span>
      <ElButton
        v-for="(c, i) in choices"
        :key="c.edge.to"
        class="panel__next"
        :type="walking && (deciding || i === 0) ? 'primary' : undefined"
        :plain="deciding"
        @click="emit('go', c.to.id)"
      >
        <template v-if="walking && !deciding && i === 0">下一步：</template>
        <b v-if="c.edge.label">{{ c.edge.label }}：</b>
        {{ c.edge.kind === 'back' ? '退回到「' : '' }}{{ c.to.title
        }}{{ c.edge.kind === 'back' ? '」' : '' }}
        <small v-if="c.lane.id !== view.lane.id">（{{ c.lane.name }}）</small>
        <ArrowRight class="panel__arrow" aria-hidden="true" />
      </ElButton>
      <ElButton v-if="walking && !choices.length" :icon="RefreshLeft" @click="emit('restart')">
        从头再看
      </ElButton>
      <ElButton v-if="!walking" class="panel__walk" text type="primary" @click="emit('walk')">
        从这步开始一步一步看
      </ElButton>
    </footer>
  </section>
</template>

<style scoped lang="scss">
.panel {
  display: flex;
  flex: none;
  flex-direction: column;
  max-height: 46%;
  border-top: 3px solid var(--side);
  background: var(--el-bg-color);
  box-shadow: 0 -4px 14px rgb(0 0 0 / 10%);
  color: var(--el-text-color-primary);
  font-size: 14px;

  header {
    display: flex;
    flex: none;
    align-items: center;
    gap: 10px;
    padding: 10px 24px 6px;
  }

  h3 {
    margin: 0;
    font-size: 16px;
    font-weight: 600;
  }

  footer {
    display: flex;
    flex: none;
    flex-wrap: wrap;
    align-items: center;
    gap: 8px;
    padding: 8px 24px 12px;

    .el-button {
      margin: 0;
    }
  }
}

.panel__no {
  min-width: 26px;
  border-radius: 13px;
  background: var(--side);
  color: var(--bf-on-side);
  line-height: 26px;
  text-align: center;
}

.panel__name {
  display: flex;
  flex: 1;
  flex-wrap: wrap;
  align-items: baseline;
  gap: 0 8px;
  min-width: 0;

  span {
    color: var(--side);
    font-size: 12px;
  }
}

.panel__body {
  display: grid;
  flex: 0 1 auto;
  grid-template-columns: minmax(0, 2fr) minmax(0, 3fr);
  gap: 4px 32px;
  min-height: 0;
  padding: 2px 24px;
  overflow-y: auto;

  dl {
    margin: 0;

    > div {
      display: flex;
      gap: 12px;
      padding: 3px 0;
      line-height: 1.6;
    }
  }

  dt {
    flex: none;
    width: 52px;
    color: var(--el-text-color-secondary);
  }

  dd {
    flex: 1;
    min-width: 0;
    margin: 0;
  }
}

.panel__side {
  margin-right: 6px;
  padding: 1px 6px;
  border-radius: 4px;
  background: var(--side);
  color: var(--bf-on-side);
  font-size: 12px;
}

.panel__who {
  margin-left: 8px;
  color: var(--el-text-color-secondary);
  font-size: 13px;
}

.panel__where {
  margin-right: 10px;
}

.panel__link {
  display: inline-flex;
  align-items: center;
  gap: 3px;
  color: var(--el-color-primary);
  font-weight: 600;
  text-decoration: underline;
  text-underline-offset: 3px;

  svg {
    width: 14px;
  }
}

.panel__sr {
  position: absolute;
  width: 1px;
  height: 1px;
  overflow: hidden;
  clip-path: inset(50%);
}

.panel__warn {
  dt,
  dd {
    color: var(--el-color-danger);
  }

  dt {
    display: flex;
    align-items: center;
    gap: 3px;
    font-weight: 600;
    line-height: inherit;
  }

  svg {
    width: 14px;
  }
}

.panel__hint {
  color: var(--el-text-color-secondary);
  font-size: 13px;
}

.panel__next {
  max-width: 100%;

  small {
    font-size: 12px;
    opacity: 0.85;
  }
}

.panel footer .panel__walk {
  margin-left: auto;
}

.panel__arrow {
  width: 12px;
  margin-left: 4px;
}

@container biz-flow (max-width: 760px) {
  .panel {
    max-height: 54%;

    header,
    footer {
      padding-right: 14px;
      padding-left: 14px;
    }
  }

  .panel__body {
    grid-template-columns: minmax(0, 1fr);
    padding: 2px 14px;
  }

  .panel__hint {
    width: 100%;
    order: -1;
  }
}
</style>
