<script setup lang="ts">
import { computed, onBeforeUnmount, ref, watch } from 'vue';
import type { CursorTarget, SwarmPrint, SwarmWorker } from '../../composables/use-swarm';
import PrintSheet from '../print-sheet.vue';

/**
 * 打印模板这个节目的舞台：一次一份，几个光标同时在同一张纸上画。
 *
 * 纸就是打印模板真正的设计视图（和「打印模板」页签里那张是同一个组件），格子
 * 被哪个 worker 画到就亮一下它的颜色、露出内容。纸比舞台大就整张缩小，保证
 * 每个光标落笔的地方都在视野里。
 */

defineOptions({ name: 'AiStudioSwarmPrintStage' });

const props = defineProps<{
  print: SwarmPrint;
  workers: SwarmWorker[];
}>();

const emit = defineEmits<{
  (e: 'open', key: string): void;
}>();

const bodyRef = ref<HTMLElement>();
const fitRef = ref<HTMLElement>();
const sheetRef = ref<InstanceType<typeof PrintSheet>>();
const chipRefs = ref<Array<HTMLElement | null>>([]);

function setChipRef(el: unknown, index: number) {
  chipRefs.value[index] = (el as HTMLElement | null) ?? null;
}

// ---------- 把纸缩到舞台里 ----------

/** 纸四周留的边 */
const MARGIN = 20;
const MIN_SCALE = 0.35;

const body = ref({ w: 0, h: 0 });
const sheet = ref({ w: 0, h: 0 });

function measure() {
  const b = bodyRef.value;
  const s = fitRef.value;
  if (b) body.value = { w: b.clientWidth, h: b.clientHeight };
  // offsetWidth 不受 transform 影响，量出来的是纸的原始大小
  if (s) sheet.value = { w: s.offsetWidth, h: s.offsetHeight };
}

const observer = typeof ResizeObserver === 'undefined' ? undefined : new ResizeObserver(measure);

watch(
  [bodyRef, fitRef],
  (els, old) => {
    // 换了一份模板，纸的那个元素是新的：旧的不看了，看新的
    (old ?? []).forEach((el) => {
      if (el) observer?.unobserve(el);
    });
    els.forEach((el) => {
      if (el) observer?.observe(el);
    });
    measure();
  },
  { flush: 'post' },
);

onBeforeUnmount(() => observer?.disconnect());

const scale = computed(() => {
  const { w, h } = sheet.value;
  if (!w || !h || !body.value.w || !body.value.h) return 1;
  const fit = Math.min((body.value.w - MARGIN * 2) / w, (body.value.h - MARGIN * 2) / h);
  return Math.min(1, Math.max(MIN_SCALE, fit));
});

const paperStyle = computed(() => {
  const { w, h } = sheet.value;
  if (!w || !h) return undefined;
  return { width: `${w * scale.value}px`, height: `${h * scale.value}px` };
});

// ---------- 状态文字 ----------

/** 这一份真正在落笔的 worker 数 */
const painters = computed(() => props.workers.filter((w) => w.total > 0).length);

const percent = computed(() =>
  props.print.cells ? Math.round((props.print.paintedCount / props.print.cells) * 100) : 0,
);

// ---------- 给光标层定位 ----------

/** 第 index 个 worker 的光标现在该落在哪：在画就是那一格，没在画就停在自己的名牌上 */
function rectOf(index: number, target: CursorTarget): DOMRect | null {
  if (target.kind === 'cell' && sheetRef.value) return sheetRef.value.cellRect(target.cellKey);
  return chipRefs.value[index]?.getBoundingClientRect() ?? null;
}

defineExpose({ rectOf });
</script>

<template>
  <div class="swarm-print">
    <div class="swarm-print__head">
      <span class="swarm-print__count">第 {{ print.position }} / {{ print.count }} 份</span>
      <span class="swarm-print__name truncate">{{ print.name }}</span>
      <span v-if="print.formName && print.formName !== print.name" class="swarm-print__form truncate">
        {{ print.formName }}
      </span>

      <!-- 每个 worker 一块名牌：没轮到落笔时光标停在这里，画的时候这里记它画了几格 -->
      <span class="swarm-print__dock">
        <span
          v-for="w in workers"
          :key="w.index"
          :ref="(el) => setChipRef(el, w.index)"
          class="swarm-print__chip"
          :class="{ 'is-on': w.total > 0, 'is-done': w.phase === 'done' }"
          :style="{ '--sw-color': w.color }"
        >
          <i class="swarm-print__chip-dot" />
          <template v-if="w.total">{{ w.drawn }}/{{ w.total }}</template>
          <template v-else>{{ w.index + 1 }}</template>
        </span>
      </span>
    </div>

    <div ref="bodyRef" class="swarm-print__body" @click="emit('open', print.key)">
      <div v-if="print.data" :key="print.id" class="swarm-print__paper" :style="paperStyle">
        <div ref="fitRef" class="swarm-print__fit" :style="{ transform: `scale(${scale})` }">
          <PrintSheet ref="sheetRef" :data="print.data" :painted="print.painted" />
        </div>
      </div>
      <div v-else :key="`${print.id}:wait`" class="swarm-print__placeholder" :class="`is-${print.phase}`">
        <template v-if="print.phase === 'failed'">「{{ print.name }}」的内容没取回来，先跳过这一份</template>
        <template v-else>正在打开「{{ print.name }}」…</template>
      </div>
    </div>

    <div class="swarm-print__foot">
      <template v-if="print.phase === 'done'">
        <span class="swarm-print__foot-text is-done">✓ 画完 · {{ print.cells }} 格</span>
      </template>
      <template v-else-if="print.phase === 'painting'">
        <span class="swarm-print__track">
          <span class="swarm-print__fill" :style="{ width: `${percent}%` }" />
        </span>
        <span class="swarm-print__foot-text">
          已画 {{ print.paintedCount }} / {{ print.cells }} 格 · {{ painters }} 个智能体一起画
        </span>
      </template>
      <span v-else class="swarm-print__foot-text">点这张纸可以去看真实的打印模板</span>
    </div>
  </div>
</template>

<style scoped lang="scss">
.swarm-print {
  display: flex;
  min-height: 0;
  flex: 1;
  flex-direction: column;
  margin: 12px;
  overflow: hidden;
  border: 1px solid var(--el-border-color-lighter);
  border-radius: 10px;
  background: var(--el-bg-color);
  box-shadow: 0 1px 2px rgb(0 0 0 / 4%);
}

.swarm-print__head {
  display: flex;
  height: 36px;
  flex-shrink: 0;
  align-items: center;
  gap: 10px;
  padding: 0 12px;
  border-bottom: 1px solid var(--el-border-color-lighter);
  font-size: 12px;
}

.swarm-print__count {
  flex-shrink: 0;
  padding: 0 6px;
  border-radius: 4px;
  background: var(--el-color-primary-light-9);
  color: var(--el-color-primary);
  font-variant-numeric: tabular-nums;
  line-height: 20px;
}

.swarm-print__name {
  min-width: 0;
  color: var(--el-text-color-primary);
  font-weight: 600;
  font-size: 13px;
}

.swarm-print__form {
  min-width: 0;
  color: var(--el-text-color-secondary);
}

.swarm-print__dock {
  display: flex;
  flex-shrink: 0;
  gap: 6px;
  margin-left: auto;
}

.swarm-print__chip {
  --sw-color: var(--el-color-primary);

  display: inline-flex;
  min-width: 34px;
  align-items: center;
  justify-content: center;
  gap: 4px;
  height: 20px;
  padding: 0 6px;
  border: 1px solid var(--el-border-color-lighter);
  border-radius: 10px;
  color: var(--el-text-color-placeholder);
  font-size: 11px;
  font-variant-numeric: tabular-nums;
  transition:
    border-color 0.2s,
    color 0.2s,
    background-color 0.2s;

  &.is-on {
    border-color: color-mix(in srgb, var(--sw-color) 45%, transparent);
    background: color-mix(in srgb, var(--sw-color) 8%, transparent);
    color: var(--el-text-color-regular);
  }

  &.is-done {
    border-color: var(--el-color-success-light-5);
    background: var(--el-color-success-light-9);
    color: var(--el-color-success);
  }
}

.swarm-print__chip-dot {
  width: 6px;
  height: 6px;
  border-radius: 50%;
  background: var(--sw-color);
}

/* 桌面：一层淡淡的点阵，纸摆在中间偏上 */
.swarm-print__body {
  display: flex;
  min-height: 0;
  flex: 1;
  align-items: flex-start;
  justify-content: center;
  overflow: hidden;
  padding: 20px;
  background-color: var(--el-fill-color-lighter);
  background-image: radial-gradient(var(--el-border-color) 1px, transparent 1px);
  background-size: 14px 14px;
  cursor: pointer;
}

.swarm-print__paper {
  flex-shrink: 0;
  overflow: hidden;
  border-radius: 2px;
  background: #fff;
  box-shadow:
    0 1px 3px rgb(0 0 0 / 10%),
    0 8px 24px rgb(0 0 0 / 8%);
  animation: swarm-sheet-in 0.26s cubic-bezier(0.22, 1, 0.36, 1) both;
}

@keyframes swarm-sheet-in {
  from {
    opacity: 0;
    transform: translateY(12px) scale(0.985);
  }
}

.swarm-print__fit {
  width: max-content;
  transform-origin: 0 0;
}

.swarm-print__placeholder {
  align-self: center;
  padding: 6px 14px;
  border-radius: 6px;
  background: var(--el-bg-color);
  color: var(--el-text-color-secondary);
  font-size: 13px;
  box-shadow: 0 1px 2px rgb(0 0 0 / 6%);

  &.is-failed {
    color: var(--el-color-warning-dark-2);
  }
}

.swarm-print__foot {
  display: flex;
  height: 28px;
  flex-shrink: 0;
  align-items: center;
  gap: 8px;
  padding: 0 12px;
  border-top: 1px solid var(--el-border-color-lighter);
  font-size: 12px;
}

.swarm-print__track {
  width: 120px;
  height: 4px;
  flex-shrink: 0;
  overflow: hidden;
  border-radius: 2px;
  background: var(--el-fill-color);
}

.swarm-print__fill {
  display: block;
  height: 100%;
  border-radius: 2px;
  background: var(--el-color-primary);
  transition: width 0.15s ease-out;
}

.swarm-print__foot-text {
  min-width: 0;
  overflow: hidden;
  color: var(--el-text-color-secondary);
  text-overflow: ellipsis;
  white-space: nowrap;
  font-variant-numeric: tabular-nums;

  &.is-done {
    color: var(--el-color-success);
    font-weight: 600;
  }
}
</style>
