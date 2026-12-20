<script setup lang="ts">
import { computed } from 'vue';
import { ElEmpty, ElTag } from 'element-plus';
import type { AiStudioPageSummary, AiStudioPageWidget } from '@/service/api/ai-studio';

/**
 * 仪表盘 / 聚合页的只读预览。
 *
 * 不复用 dashboard-page 那套真画布：那边的组件要真去取数，而这里的页面还没落库，
 * 绑定指向的是蓝图里的栏目 key，取不到任何行。所以这里画的是「版面 + 绑定说明」——
 * 用户要确认的也正是这两件事：哪个位置摆了什么，那个数是从哪张表单来的。
 */
defineOptions({ name: 'AiStudioPageCanvas' });

const props = defineProps<{
  page: AiStudioPageSummary | null;
  /** 栏目 key → 栏目名，绑定说明里要把 key 换成用户认得的表单名 */
  formNames: Record<string, string>;
  selected: boolean;
}>();

const emit = defineEmits<{ select: [on: boolean] }>();

/** 与平台栅格一致：60 列、行高 10px */
const GRID_COLUMNS = 60;
const ROW_HEIGHT = 10;

const KIND_LABELS: Record<string, string> = {
  metric: '指标卡',
  bar: '柱状图',
  line: '折线图',
  pie: '饼图',
  table: '明细表',
  text: '文本',
  ranking: '排行榜',
  progress: '进度图',
  filter: '筛选',
};

const AGGREGATION_LABELS: Record<string, string> = {
  count: '计数',
  sum: '求和',
  avg: '平均值',
  max: '最大值',
  min: '最小值',
  distinct_count: '去重计数',
};

const isDashboard = computed(() => props.page?.page_type === 'dashboard');

const widgets = computed(() => props.page?.widgets ?? []);

/**
 * 版面高度按最靠下的那个组件算。
 *
 * 蓝图里的坐标是绝对的，容器不给高度就整个塌成 0 —— 组件都是绝对定位的。
 */
const canvasHeight = computed(() => {
  const bottom = widgets.value.reduce((max, widget, index) => {
    const position = positionOf(widget, index);
    return Math.max(max, position.y + position.h);
  }, 0);
  return bottom * ROW_HEIGHT;
});

/** 蓝图里没带坐标时按顺序摊开，别让所有组件叠在左上角 */
function positionOf(widget: AiStudioPageWidget, index: number) {
  const raw = widget.position;
  return {
    x: raw ? raw.x : (index % 2) * 30,
    y: raw ? raw.y : Math.floor(index / 2) * 32,
    w: raw?.w || 30,
    h: raw?.h || 32,
  };
}

function styleOf(widget: AiStudioPageWidget, index: number) {
  const { x, y, w, h } = positionOf(widget, index);
  return {
    left: `${(x / GRID_COLUMNS) * 100}%`,
    width: `${(w / GRID_COLUMNS) * 100}%`,
    top: `${y * ROW_HEIGHT}px`,
    height: `${h * ROW_HEIGHT}px`,
  };
}

/** 这个组件的数是怎么来的，一句话说完 */
function bindingOf(widget: AiStudioPageWidget): string {
  if (widget.kind === 'text') {
    return widget.content ?? '';
  }

  const form = (widget.column_key && props.formNames[widget.column_key]) || widget.column_key || '';

  if (widget.kind === 'filter') {
    return `按「${form}」的${widget.dimension?.label ?? ''}筛选`;
  }

  const metric = widget.metric
    ? `${AGGREGATION_LABELS[widget.metric.aggregation] ?? widget.metric.aggregation}（${widget.metric.label}）`
    : '';

  if (widget.kind === 'table') {
    const fields = (widget.fields ?? []).map((f) => f.label).join('、');
    return `取「${form}」的${fields ? `${fields}等字段` : '字段'}`;
  }

  if (widget.dimension) {
    return `按「${form}」的${widget.dimension.label}分组，算${metric || '条数'}`;
  }

  return `算「${form}」的${metric || '条数'}`;
}
</script>

<template>
  <div v-if="!page" class="h-full flex items-center justify-center">
    <ElEmpty description="这个页面还没有生成内容" />
  </div>

  <div v-else class="ai-page h-full overflow-y-auto">
    <div class="ai-page__main min-w-0 flex-1">
      <!-- 点整张页面：用户对页面的要求一般是整体的（「再加一张饼图」） -->
      <div
        class="ai-page__hint"
        :class="{ 'is-on': selected }"
        role="button"
        tabindex="0"
        @click="emit('select', !selected)"
        @keydown.enter="emit('select', !selected)"
      >
        {{
          selected
            ? '已选中这个页面，在左边说要怎么改'
            : '只读预览。点这里选中整个页面，再在左边告诉 AI 要怎么改'
        }}
      </div>

      <template v-if="isDashboard">
        <div class="ai-page__canvas" :style="{ height: `${canvasHeight}px` }">
          <div
            v-for="(widget, index) in widgets"
            :key="widget.title + index"
            class="ai-page__widget"
            :style="styleOf(widget, index)"
          >
            <div class="ai-page__widget-head">
              <span class="truncate font-600">{{ widget.title }}</span>
              <ElTag size="small" effect="plain" round>
                {{ KIND_LABELS[widget.kind] ?? widget.kind }}
              </ElTag>
            </div>
            <p class="ai-page__widget-binding">{{ bindingOf(widget) }}</p>
            <div class="ai-page__widget-mock" :class="`is-${widget.kind}`">
              <span v-for="bar in 5" :key="bar" class="ai-page__bar" />
            </div>
          </div>
        </div>
      </template>

      <!-- 聚合页：把报表算出来的那几列摆成表头，行数据要等报表跑过才有 -->
      <div v-else class="ai-page__table">
        <div class="ai-page__table-head">
          <span v-for="field in page.fields ?? []" :key="field" class="ai-page__cell">
            {{ field }}
          </span>
        </div>
        <div v-for="row in 4" :key="row" class="ai-page__table-row">
          <span v-for="field in page.fields ?? []" :key="field" class="ai-page__cell">
            <i class="ai-page__skeleton" />
          </span>
        </div>
        <p class="ai-page__note">
          数据由报表「{{ page.dataset_name || page.name }}」算出来，同步到系统后按刷新周期更新。
        </p>
      </div>
    </div>

    <aside class="ai-page__inspector shrink-0">
      <div class="ai-page__head">
        <span class="ai-page__title truncate">{{ page.name }}</span>
        <ElTag size="small" effect="plain" round :type="isDashboard ? 'primary' : 'success'">
          {{ isDashboard ? '仪表盘' : '报表页' }}
        </ElTag>
      </div>

      <section class="ai-page__section is-first">
        <h4>这个页面是什么</h4>
        <dl>
          <div>
            <dt>页面类型</dt>
            <dd>{{ isDashboard ? '仪表盘（指标卡与图表）' : '报表页（一张明细表）' }}</dd>
          </div>
          <div v-if="isDashboard">
            <dt>组件数量</dt>
            <dd>{{ widgets.length }} 个</dd>
          </div>
          <template v-else>
            <div>
              <dt>数据来源</dt>
              <dd>报表「{{ page.dataset_name || page.name }}」</dd>
            </div>
            <div>
              <dt>展示列</dt>
              <dd>{{ (page.fields ?? []).length }} 列</dd>
            </div>
          </template>
          <div>
            <dt>能不能改</dt>
            <dd class="is-muted">这里只读。同步到系统后可以在系统设置里自由编辑</dd>
          </div>
        </dl>
      </section>

      <section v-if="isDashboard && widgets.length" class="ai-page__section">
        <h4>每个组件的数从哪来</h4>
        <dl>
          <div v-for="(widget, index) in widgets" :key="widget.title + index">
            <dt>{{ widget.title }}</dt>
            <dd>{{ bindingOf(widget) }}</dd>
          </div>
        </dl>
      </section>

      <section v-else-if="!isDashboard && (page.fields ?? []).length" class="ai-page__section">
        <h4>展示哪几列</h4>
        <dl>
          <div v-for="field in page.fields ?? []" :key="field">
            <dt>{{ field }}</dt>
            <dd class="is-muted">报表输出列</dd>
          </div>
        </dl>
      </section>

      <p class="ai-page__foot">
        {{
          isDashboard
            ? '指标卡与图表按表单整表统计。想看筛过的明细，去左边目录里的报表页。'
            : '这张表的内容由数据工厂按周期重算，页面本身不存数据。'
        }}
      </p>
    </aside>
  </div>
</template>

<style scoped lang="scss">
.ai-page {
  display: flex;
  gap: 0;
  background: var(--el-bg-color-page);
}

.ai-page__main {
  padding: 12px;
}

.ai-page__hint {
  margin-bottom: 12px;
  padding: 6px 10px;
  border: 1px solid var(--ai-line, var(--el-border-color-lighter));
  border-radius: 6px;
  background: var(--el-bg-color);
  color: var(--el-text-color-secondary);
  font-size: 12px;
  cursor: pointer;

  &.is-on {
    border-color: var(--el-color-primary);
    background: var(--el-color-primary-light-9);
    color: var(--el-color-primary);
  }
}

.ai-page__canvas {
  position: relative;
  border-radius: 8px;
  background: var(--el-bg-color);
  box-shadow: var(--ai-shadow, 0 1px 2px rgb(0 0 0 / 4%));
}

.ai-page__widget {
  position: absolute;
  display: flex;
  flex-direction: column;
  gap: 4px;
  box-sizing: border-box;
  padding: 8px 10px;
  border: 1px solid var(--el-border-color-lighter);
  border-radius: 8px;
  background: var(--el-bg-color);
  overflow: hidden;
}

.ai-page__widget-head {
  display: flex;
  align-items: center;
  gap: 6px;
  justify-content: space-between;
  font-size: 13px;
}

.ai-page__widget-binding {
  margin: 0;
  color: var(--el-text-color-secondary);
  font-size: 12px;
  line-height: 1.5;
}

/* 图形只给个形状：真数据要等报表跑过，画一条假的曲线反而会被当成真的 */
.ai-page__widget-mock {
  display: flex;
  align-items: flex-end;
  gap: 6px;
  flex: 1;
  min-height: 0;
  margin-top: 2px;
}

.ai-page__bar {
  flex: 1;
  border-radius: 3px 3px 0 0;
  background: var(--el-color-primary-light-8);

  &:nth-child(1) {
    height: 46%;
  }
  &:nth-child(2) {
    height: 72%;
  }
  &:nth-child(3) {
    height: 34%;
  }
  &:nth-child(4) {
    height: 88%;
  }
  &:nth-child(5) {
    height: 58%;
  }
}

.ai-page__widget-mock.is-metric,
.ai-page__widget-mock.is-table {
  align-items: stretch;
  flex-direction: column;
  gap: 4px;

  .ai-page__bar {
    height: 8px;
    flex: none;
    border-radius: 4px;
  }
}

.ai-page__table {
  border: 1px solid var(--ai-line, var(--el-border-color-lighter));
  border-radius: 8px;
  background: var(--el-bg-color);
  overflow: hidden;
}

.ai-page__table-head,
.ai-page__table-row {
  display: flex;
  border-bottom: 1px solid var(--el-border-color-lighter);
}

.ai-page__table-head {
  background: var(--el-fill-color-light);
  font-size: 13px;
  font-weight: 600;
}

.ai-page__cell {
  flex: 1;
  min-width: 0;
  padding: 8px 10px;
  font-size: 13px;
}

.ai-page__skeleton {
  display: block;
  width: 70%;
  height: 8px;
  border-radius: 4px;
  background: var(--el-fill-color);
}

.ai-page__note {
  margin: 0;
  padding: 8px 10px;
  color: var(--el-text-color-secondary);
  font-size: 12px;
}

.ai-page__inspector {
  width: 300px;
  padding: 12px;
  border-left: 1px solid var(--ai-line, var(--el-border-color-lighter));
  background: var(--el-bg-color);
  overflow-y: auto;
}

.ai-page__head {
  display: flex;
  align-items: center;
  gap: 6px;
  padding-bottom: 10px;
  border-bottom: 1px solid var(--ai-line, var(--el-border-color-lighter));
}

.ai-page__title {
  font-size: 14px;
  font-weight: 600;
}

.ai-page__section {
  margin-top: 14px;

  &.is-first {
    margin-top: 12px;
  }

  h4 {
    position: relative;
    margin: 0 0 8px;
    padding-left: 8px;
    font-size: 13px;
    font-weight: 600;

    &::before {
      position: absolute;
      top: 3px;
      left: 0;
      width: 2px;
      height: 12px;
      border-radius: 1px;
      background: var(--el-color-primary);
      content: '';
    }
  }

  dl {
    margin: 0;
  }

  div {
    display: flex;
    gap: 8px;
    padding: 4px 0;
    font-size: 12px;
    line-height: 1.6;
  }

  dt {
    flex: none;
    width: 84px;
    color: var(--el-text-color-secondary);
  }

  dd {
    margin: 0;
    min-width: 0;
    word-break: break-word;
  }

  .is-muted {
    color: var(--el-text-color-secondary);
  }
}

.ai-page__foot {
  margin: 14px 0 0;
  padding: 8px 10px;
  border-radius: 6px;
  background: var(--el-fill-color-lighter);
  color: var(--el-text-color-secondary);
  font-size: 12px;
  line-height: 1.6;
}
</style>
