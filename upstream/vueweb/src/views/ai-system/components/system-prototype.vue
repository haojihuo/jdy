<script setup lang="ts">
import { computed } from 'vue';
import type { AiSystemItem, AiSystemWidget } from '@/service/api/ai-system';

/**
 * 卡片左侧的「原型图」。
 *
 * 用户上传了封面就显示封面；否则按蓝图摘要现画一张系统缩略：浏览器窗口 → 左侧目录栏
 * （真实的顶层目录名）→ 右侧第一块仪表盘的部件布局（真实坐标，按类型画成指标 / 柱图 / 表格）。
 * 没有仪表盘的系统（纯表单类）画一张列表页。纯 CSS，不请求任何接口。
 */
defineOptions({ name: 'AiSystemPrototype' });

const props = defineProps<{
  item: AiSystemItem;
  /** 生成中的系统：加一层「生成中」水印 */
  draft?: boolean;
}>();

/** 几套企业级配色，按会话 id 轮流，让列表里相邻两张不撞色 */
const PALETTES = [
  { from: '#eef2ff', to: '#e0e7ff', accent: '#4f6bff', soft: '#c7d2fe' },
  { from: '#ecfeff', to: '#cffafe', accent: '#0891b2', soft: '#a5f3fc' },
  { from: '#f5f3ff', to: '#ede9fe', accent: '#7c3aed', soft: '#ddd6fe' },
  { from: '#f0fdf4', to: '#dcfce7', accent: '#16a34a', soft: '#bbf7d0' },
  { from: '#fff7ed', to: '#ffedd5', accent: '#ea580c', soft: '#fed7aa' },
];

const palette = computed(() => PALETTES[Math.abs(props.item.session_id) % PALETTES.length]);

const groups = computed(() => {
  const g = props.item.overview?.groups ?? [];
  return g.length ? g.slice(0, 6) : ['工作台', '基础资料', '业务单据', '统计报表'];
});

interface PlacedWidget extends AiSystemWidget {
  left: string;
  top: string;
  width: string;
  height: string;
}

/** 蓝图里的网格坐标 → 百分比。网格宽高按部件实际占到的最大值算，保证铺满又不溢出 */
const widgets = computed<PlacedWidget[]>(() => {
  const list = props.item.overview?.dashboard?.widgets ?? [];
  if (!list.length) return [];
  const cols = Math.max(...list.map((w) => w.x + w.w), 1);
  const rows = Math.max(...list.map((w) => w.y + w.h), 1);
  const gap = 1.2;
  return list.map((w) => ({
    ...w,
    left: `${(w.x / cols) * 100 + gap / 2}%`,
    top: `${(w.y / rows) * 100 + gap / 2}%`,
    width: `${(w.w / cols) * 100 - gap}%`,
    height: `${(w.h / rows) * 100 - gap}%`,
  }));
});

/** 没有仪表盘就画列表页：表头 + 5 行，行宽用固定的几组数字，看着像真的 */
const TABLE_ROWS = [
  [34, 18, 22, 14],
  [28, 16, 26, 12],
  [38, 14, 20, 16],
  [30, 20, 18, 14],
  [26, 18, 24, 12],
];

const BARS = [38, 62, 48, 80, 56, 70];

function kindClass(kind: string) {
  const k = kind.toLowerCase();
  if (k.includes('bar') || k.includes('column') || k.includes('line') || k.includes('area') || k.includes('chart')) return 'chart';
  if (k.includes('pie') || k.includes('ring') || k.includes('donut')) return 'pie';
  if (k.includes('table') || k.includes('list') || k.includes('rank')) return 'table';
  return 'metric';
}
</script>

<template>
  <div
    class="ai-proto"
    :style="{
      '--proto-from': palette.from,
      '--proto-to': palette.to,
      '--proto-accent': palette.accent,
      '--proto-soft': palette.soft,
    }"
  >
    <!-- 用户自己传的封面 -->
    <img v-if="item.product?.cover" :src="item.product.cover" :alt="item.name" class="ai-proto__cover" />

    <!-- 自动画的原型 -->
    <div v-else class="ai-proto__window">
      <div class="ai-proto__bar">
        <i /><i /><i />
        <span class="ai-proto__url">{{ item.overview?.app_name || item.name }}</span>
      </div>
      <div class="ai-proto__body">
        <aside class="ai-proto__side">
          <div class="ai-proto__logo" />
          <div
            v-for="(g, i) in groups"
            :key="g"
            class="ai-proto__nav"
            :class="{ 'is-active': i === 0 }"
          >
            {{ g }}
          </div>
        </aside>

        <main class="ai-proto__main">
          <div class="ai-proto__head">
            <span class="ai-proto__title">{{ item.overview?.dashboard?.name || groups[0] }}</span>
            <span class="ai-proto__chip" />
            <span class="ai-proto__chip ai-proto__chip--primary" />
          </div>

          <!-- 仪表盘布局 -->
          <div v-if="widgets.length" class="ai-proto__grid">
            <div
              v-for="(w, i) in widgets"
              :key="i"
              class="ai-proto__widget"
              :class="`ai-proto__widget--${kindClass(w.kind)}`"
              :style="{ left: w.left, top: w.top, width: w.width, height: w.height }"
            >
              <template v-if="kindClass(w.kind) === 'metric'">
                <i class="ai-proto__label" />
                <b class="ai-proto__num" />
              </template>
              <template v-else-if="kindClass(w.kind) === 'chart'">
                <i class="ai-proto__label" />
                <div class="ai-proto__bars">
                  <i v-for="(h, j) in BARS" :key="j" :style="{ height: `${h}%` }" />
                </div>
              </template>
              <template v-else-if="kindClass(w.kind) === 'pie'">
                <i class="ai-proto__label" />
                <div class="ai-proto__ring" />
              </template>
              <template v-else>
                <i class="ai-proto__label" />
                <div class="ai-proto__rows">
                  <i v-for="j in 3" :key="j" />
                </div>
              </template>
            </div>
          </div>

          <!-- 没有仪表盘：列表页 -->
          <div v-else class="ai-proto__table">
            <div class="ai-proto__thead">
              <i v-for="j in 4" :key="j" />
            </div>
            <div v-for="(r, i) in TABLE_ROWS" :key="i" class="ai-proto__tr">
              <i v-for="(wd, j) in r" :key="j" :style="{ width: `${wd}%` }" />
            </div>
          </div>
        </main>
      </div>
    </div>

    <div v-if="draft" class="ai-proto__draft">
      <slot name="draft">生成中</slot>
    </div>
  </div>
</template>

<style scoped lang="scss">
.ai-proto {
  position: relative;
  width: 100%;
  aspect-ratio: 16 / 10;
  overflow: hidden;
  border-radius: 10px;
  background: linear-gradient(135deg, var(--proto-from) 0%, var(--proto-to) 100%);
}

.ai-proto__cover {
  display: block;
  width: 100%;
  height: 100%;
  object-fit: cover;
}

/* 一个略带透视的浏览器窗口，右下角出血 */
.ai-proto__window {
  position: absolute;
  top: 14px;
  right: -10px;
  bottom: -10px;
  left: 16px;
  display: flex;
  flex-direction: column;
  overflow: hidden;
  border: 1px solid rgba(15, 23, 42, 0.08);
  border-radius: 8px 0 0 0;
  background: #fff;
  box-shadow: 0 10px 30px -12px rgba(15, 23, 42, 0.25);
}

.ai-proto__bar {
  display: flex;
  flex-shrink: 0;
  align-items: center;
  gap: 4px;
  height: 18px;
  padding: 0 8px;
  border-bottom: 1px solid #eef0f4;
  background: #f8fafc;

  i {
    width: 5px;
    height: 5px;
    border-radius: 50%;
    background: #d6dae2;
  }

  i:nth-child(1) {
    background: #fca5a5;
  }

  i:nth-child(2) {
    background: #fcd34d;
  }

  i:nth-child(3) {
    background: #86efac;
  }
}

.ai-proto__url {
  margin-left: 8px;
  padding: 0 8px;
  overflow: hidden;
  font-size: 7px;
  line-height: 11px;
  color: #64748b;
  white-space: nowrap;
  text-overflow: ellipsis;
  border-radius: 6px;
  background: #fff;
  border: 1px solid #e9edf3;
  max-width: 60%;
}

.ai-proto__body {
  display: flex;
  flex: 1;
  min-height: 0;
}

.ai-proto__side {
  display: flex;
  flex-direction: column;
  gap: 3px;
  width: 27%;
  padding: 6px 5px;
  border-right: 1px solid #eef0f4;
  background: #f8fafc;
}

.ai-proto__logo {
  width: 60%;
  height: 6px;
  margin-bottom: 4px;
  border-radius: 2px;
  background: var(--proto-accent);
  opacity: 0.85;
}

.ai-proto__nav {
  padding: 2px 4px;
  overflow: hidden;
  font-size: 6.5px;
  line-height: 9px;
  color: #64748b;
  white-space: nowrap;
  text-overflow: ellipsis;
  border-radius: 3px;

  &.is-active {
    color: var(--proto-accent);
    background: var(--proto-from);
    font-weight: 600;
  }
}

.ai-proto__main {
  display: flex;
  flex: 1;
  flex-direction: column;
  min-width: 0;
  padding: 6px 7px;
  background: #fbfcfe;
}

.ai-proto__head {
  display: flex;
  flex-shrink: 0;
  align-items: center;
  gap: 3px;
  margin-bottom: 5px;
}

.ai-proto__title {
  flex: 1;
  overflow: hidden;
  font-size: 7px;
  font-weight: 600;
  line-height: 10px;
  color: #0f172a;
  white-space: nowrap;
  text-overflow: ellipsis;
}

.ai-proto__chip {
  width: 16px;
  height: 7px;
  border-radius: 2px;
  background: #e5e9f0;

  &--primary {
    background: var(--proto-accent);
  }
}

.ai-proto__grid {
  position: relative;
  flex: 1;
  min-height: 0;
}

.ai-proto__widget {
  position: absolute;
  display: flex;
  flex-direction: column;
  gap: 3px;
  padding: 4px 5px;
  overflow: hidden;
  border: 1px solid #e9edf3;
  border-radius: 3px;
  background: #fff;
}

.ai-proto__label {
  display: block;
  flex-shrink: 0;
  width: 45%;
  height: 3px;
  border-radius: 2px;
  background: #e2e6ee;
}

.ai-proto__num {
  display: block;
  width: 60%;
  height: 7px;
  margin-top: auto;
  border-radius: 2px;
  background: var(--proto-accent);
  opacity: 0.9;
}

.ai-proto__bars {
  display: flex;
  flex: 1;
  align-items: flex-end;
  gap: 2px;
  min-height: 0;

  i {
    flex: 1;
    border-radius: 1px 1px 0 0;
    background: var(--proto-soft);
  }

  i:nth-child(2n) {
    background: var(--proto-accent);
    opacity: 0.8;
  }
}

.ai-proto__ring {
  flex: 1;
  width: 60%;
  margin: 0 auto;
  aspect-ratio: 1;
  max-height: 100%;
  border-radius: 50%;
  background: conic-gradient(var(--proto-accent) 0 58%, var(--proto-soft) 58% 82%, #e5e9f0 82% 100%);
  mask: radial-gradient(circle, transparent 42%, #000 43%);
}

.ai-proto__rows {
  display: flex;
  flex: 1;
  flex-direction: column;
  justify-content: space-around;

  i {
    display: block;
    height: 3px;
    border-radius: 2px;
    background: #eceff4;
  }
}

.ai-proto__table {
  display: flex;
  flex: 1;
  flex-direction: column;
  gap: 4px;
  padding: 5px;
  border: 1px solid #e9edf3;
  border-radius: 3px;
  background: #fff;
}

.ai-proto__thead,
.ai-proto__tr {
  display: flex;
  gap: 5px;
}

.ai-proto__thead i {
  flex: 1;
  height: 5px;
  border-radius: 2px;
  background: var(--proto-soft);
}

.ai-proto__tr i {
  height: 3px;
  border-radius: 2px;
  background: #e8ebf1;
}

.ai-proto__draft {
  position: absolute;
  inset: 0;
  display: flex;
  align-items: center;
  justify-content: center;
  font-size: 12px;
  font-weight: 600;
  color: var(--proto-accent);
  background: rgba(255, 255, 255, 0.55);
  backdrop-filter: blur(1.5px);
}
</style>
