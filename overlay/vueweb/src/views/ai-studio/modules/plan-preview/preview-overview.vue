<script setup lang="ts">
import { computed, ref } from 'vue';
import { ElButton } from 'element-plus';
import type { AiStudioPlanPreview } from '@/service/api/ai-studio';
import {
  type FlashSets,
  TONE_COLOR,
  cardChip,
  cardTone,
  countParts,
  fieldTone,
  layoutGraph,
  linkStyle,
  sortCards,
  unresolvedInvalid,
} from './plan-model';

/**
 * 全局总览：「要你定」提醒放最上，下面是单据卡片和它们之间的连线。
 * 箭头指向用数据的一方，线上写这条关系是什么，按状态上色，断开的线中打 ✕。点卡片看那张单。
 */
defineOptions({ name: 'AiStudioPreviewOverview' });

const props = defineProps<{
  preview: AiStudioPlanPreview;
  flash: FlashSets;
  busy: boolean;
}>();

const emit = defineEmits<{ open: [form: string]; resolve: [itemId: string, choice: string] }>();

const pending = computed(() => unresolvedInvalid(props.preview));

/** 只被引用的灰卡片太多时后端给了 folded_related：先收起来，点开再画 */
const showFolded = ref(false);
const cards = computed(() => {
  const sorted = sortCards(props.preview.cards, props.preview.order);
  if (props.preview.folded_related > 0 && !showFolded.value) return sorted.filter((c) => c.state !== 'related');
  return sorted;
});

const graph = computed(() => layoutGraph(cards.value, props.preview.links));
const names = computed(() =>
  Object.fromEntries(props.preview.cards.map((c) => [c.form, c.name])) as Record<string, string>,
);

const MARKERS = (['add', 'mod', 'del', 'same', 'move'] as const).map((tone) => ({ tone, color: TONE_COLOR[tone] }));

function flashOf(form: string): string {
  if (props.flash.forms.has(form)) return '这版有变化';
  if (props.flash.viewForms.has(form)) return '和刚才不一样';
  return '';
}

/** 跨单据的「流程走完以后」，从各单的流程里收出来，接成一条 */
const crossSteps = computed(() =>
  Object.entries(props.preview.forms ?? {}).flatMap(([key, form]) =>
    (form.flow?.after ?? []).map((step, i) => ({
      key: `${key}:${i}`,
      from: form.name,
      to: step.target ? (props.preview.forms[step.target]?.name ?? names.value[step.target] ?? '') : '',
      text: step.text,
      tone: fieldTone(step.status),
      isNew: step.status === 'add',
    })),
  ),
);

function onCardKey(e: KeyboardEvent, form: string) {
  if (e.key === 'Enter' || e.key === ' ') {
    e.preventDefault();
    emit('open', form);
  }
}
</script>

<template>
  <div class="ov">
    <div v-for="item in pending" :key="item.id" class="ov__alert" role="alert">
      <span class="ov__alert-icon" aria-hidden="true">!</span>
      <div>
        <b>会失效，要你定：</b>{{ item.text }}
        <div v-if="item.note" class="ov__alert-note">{{ item.note }}</div>
        <div class="ov__opts">
          <ElButton
            v-for="opt in item.options"
            :key="opt.key"
            size="small"
            :type="opt.recommended ? 'primary' : undefined"
            :title="opt.effect"
            :disabled="busy"
            @click="emit('resolve', item.id, opt.key)"
          >
            {{ opt.label }}{{ opt.recommended ? '（推荐）' : '' }}
          </ElButton>
          <ElButton size="small" text @click="emit('open', item.form)">去{{ names[item.form] ?? '那张单' }}看 ›</ElButton>
        </div>
      </div>
    </div>

    <p class="ov__cap">
      这次改动涉及的单据和它们之间的关系。<b>点卡片</b>看那张单据的详细改动。箭头指向用数据的一方。
      线的颜色：绿＝新连上，蓝＝跟着变，红＝断开，灰虚线＝不变，紫＝挪过去。
    </p>

    <svg
      class="ov__graph"
      :viewBox="`0 0 ${graph.width} ${graph.height}`"
      role="img"
      aria-label="单据关系总览"
    >
      <defs>
        <marker
          v-for="m in MARKERS"
          :id="`plan-ar-${m.tone}`"
          :key="m.tone"
          viewBox="0 0 10 10"
          refX="9"
          refY="5"
          markerWidth="7"
          markerHeight="7"
          orient="auto-start-reverse"
        >
          <path d="M0,0 L10,5 L0,10 z" :fill="m.color" />
        </marker>
      </defs>

      <g v-for="line in graph.lines" :key="line.id">
        <line
          :x1="line.x1"
          :y1="line.y1"
          :x2="line.x2"
          :y2="line.y2"
          :stroke="linkStyle(line.link.status).color"
          :stroke-width="linkStyle(line.link.status).width"
          :stroke-dasharray="linkStyle(line.link.status).dash || undefined"
          :marker-end="`url(#plan-ar-${linkStyle(line.link.status).tone === 'rel' ? 'same' : linkStyle(line.link.status).tone})`"
        />
        <text
          v-if="linkStyle(line.link.status).cross"
          :x="line.mx"
          :y="line.my + 5"
          text-anchor="middle"
          font-size="16"
          font-weight="700"
          :fill="linkStyle(line.link.status).color"
          class="glabel"
        >✕</text>
        <text
          :x="line.lx"
          :y="linkStyle(line.link.status).cross ? line.ly - 10 : line.ly"
          text-anchor="middle"
          :fill="linkStyle(line.link.status).color"
          class="glabel"
        >{{ line.link.label }}</text>
      </g>

      <foreignObject
        v-for="card in cards"
        :key="card.form"
        :x="graph.boxes[card.form].x"
        :y="graph.boxes[card.form].y"
        :width="graph.boxes[card.form].w"
        :height="graph.boxes[card.form].h"
      >
        <div
          class="gcard"
          :class="[`is-${cardTone(card)}`, { 'is-flash': flashOf(card.form) }]"
          role="button"
          tabindex="0"
          :aria-label="`看${card.name}的详细改动`"
          @click="emit('open', card.form)"
          @keydown="onCardKey($event, card.form)"
        >
          <span v-if="flashOf(card.form)" class="gcard__vchg">{{ flashOf(card.form) }}</span>
          <h4>
            <span class="gcard__name">{{ card.name }}</span>
            <span class="chip" :class="`is-${cardChip(card).tone}`">{{ cardChip(card).label }}</span>
          </h4>
          <div class="gcard__cnt">
            <template v-if="card.state === 'new'">
              <em class="tx-add">整张新增</em>
            </template>
            <template v-else-if="card.state === 'related'">
              <span class="tx-muted">这次不改</span>
            </template>
            <template v-else>
              <template v-for="(part, i) in countParts(card.counts, true)" :key="part.text">
                <template v-if="i"> · </template><em :class="`tx-${part.tone}`">{{ part.text }}</em>
              </template>
            </template>
          </div>
          <ul>
            <li v-for="(line, i) in card.lines.slice(0, 4)" :key="i" :title="line">{{ line }}</li>
          </ul>
        </div>
      </foreignObject>

    </svg>

    <button
      v-if="preview.folded_related > 0"
      type="button"
      class="ov__fold"
      @click="showFolded = !showFolded"
    >
      {{ showFolded ? '收起只被引用的单据' : `还牵涉 ${preview.folded_related} 张，点开看` }}
    </button>

    <div v-if="crossSteps.length" class="ov__xflow">
      <h5>跨单据流程</h5>
      <ul>
        <li v-for="step in crossSteps" :key="step.key" :class="`tx-${step.tone}`">
          {{ step.from }} ⇢ <template v-if="step.to">{{ step.to }}：</template>{{ step.text }}
          <span v-if="step.isNew" class="chip is-add">新增</span>
        </li>
      </ul>
    </div>

    <div v-if="preview.losses.length" class="ov__box is-loss">
      <b>会丢掉的</b>
      <ul>
        <li v-for="(text, i) in preview.losses" :key="i">{{ text }}</li>
      </ul>
    </div>

    <div v-if="preview.unmet.length" class="ov__box is-unmet">
      <b>这版方案没做到的</b>
      <ul>
        <li v-for="(text, i) in preview.unmet" :key="i">{{ text }}</li>
      </ul>
    </div>

    <div v-if="preview.coverage?.unresolved?.length" class="ov__box">
      <b>有几处关联没认出来，改完请到平台里看一眼</b>
      <ul>
        <li v-for="(u, i) in preview.coverage.unresolved" :key="i">{{ u.what }}</li>
      </ul>
    </div>

    <p v-if="preview.coverage?.note" class="ov__note">{{ preview.coverage.note }}</p>
  </div>
</template>

<style scoped lang="scss">
@use './plan-vars.scss' as *;

.ov__alert {
  display: flex;
  align-items: flex-start;
  gap: 10px;
  margin-bottom: 12px;
  padding: 10px 12px;
  border: 2px solid #f97316;
  border-radius: 8px;
  background: var(--plan-pend-soft);
  color: var(--plan-pend-dark);
  font-size: 13px;
  line-height: 1.65;

  b {
    color: #7c2d12;
  }
}

.ov__alert-icon {
  display: grid;
  width: 22px;
  height: 22px;
  flex: none;
  place-items: center;
  border-radius: 50%;
  background: #f97316;
  color: #fff;
  font-weight: 700;
}

.ov__alert-note {
  margin-top: 4px;
}

.ov__opts {
  display: flex;
  flex-wrap: wrap;
  gap: 6px;
  margin-top: 6px;

  .el-button + .el-button {
    margin-left: 0;
  }
}

.ov__cap {
  margin: 2px 0 6px;
  font-size: 13px;
  color: var(--el-text-color-regular);
}

.ov__graph {
  display: block;
  width: 100%;
  border: 1px solid var(--el-border-color-lighter);
  border-radius: 8px;
  background: #fcfcfd;
}

.glabel {
  font-size: 11px;
  font-weight: 600;
  paint-order: stroke;
  stroke: #fcfcfd;
  stroke-linejoin: round;
  stroke-width: 4px;
}

.gcard {
  position: relative;
  height: 100%;
  box-sizing: border-box;
  overflow: hidden;
  padding: 8px 10px;
  border: 2px solid var(--el-border-color-lighter);
  border-radius: 8px;
  background: #fff;
  color: var(--el-text-color-regular);
  font-size: 12px;
  line-height: 1.5;
  cursor: pointer;

  &:hover {
    box-shadow: 0 2px 10px rgb(0 0 0 / 12%);
  }

  &:focus-visible {
    outline: 2px solid var(--el-color-primary);
  }

  &.is-mod {
    border-color: var(--plan-mod);
  }

  &.is-add {
    border-color: var(--plan-add);
    background: #fbfffc;
  }

  &.is-del {
    border-color: var(--plan-del);
    background: var(--plan-del-soft);
  }

  &.is-rel {
    border: 2px dashed var(--plan-rel);
    background: var(--plan-rel-soft);
  }

  &.is-flash {
    @include plan-flash;
  }

  h4 {
    display: flex;
    align-items: center;
    gap: 6px;
    margin: 0 0 2px;
    font-size: 14px;
    color: var(--el-text-color-primary);
  }

  ul {
    margin: 0;
    padding-left: 14px;
    list-style: disc;
  }

  li {
    overflow: hidden;
    text-overflow: ellipsis;
    white-space: nowrap;
  }
}

.gcard__name {
  min-width: 0;
  overflow: hidden;
  text-overflow: ellipsis;
  white-space: nowrap;
}

.gcard__cnt {
  margin-bottom: 3px;

  em {
    font-style: normal;
    font-weight: 600;
  }
}

.gcard__vchg {
  position: absolute;
  top: 6px;
  right: 6px;
  padding: 0 6px;
  border-radius: 3px;
  background: var(--plan-move);
  color: #fff;
  font-size: 11px;
}

.chip {
  flex: none;
  padding: 0 6px;
  border: 1px solid;
  border-radius: 3px;
  font-size: 11px;
  font-weight: 600;
  line-height: 18px;
  white-space: nowrap;

  &.is-add {
    border-color: var(--plan-add-line);
    background: var(--plan-add-soft);
    color: var(--plan-add);
  }

  &.is-mod {
    border-color: var(--plan-mod-line);
    background: var(--plan-mod-soft);
    color: var(--plan-mod);
  }

  &.is-del {
    border-color: var(--plan-del-line);
    background: var(--plan-del-soft);
    color: var(--plan-del);
  }

  &.is-rel {
    border-color: #cbd5e1;
    background: var(--plan-rel-soft);
    color: var(--plan-rel-text);
  }
}

.ov__fold {
  margin-top: 8px;
  padding: 0;
  border: 0;
  background: none;
  color: var(--el-color-primary);
  font-size: 13px;
  cursor: pointer;
}

.ov__xflow {
  margin-top: 14px;
  padding: 10px 12px;
  border: 1px solid var(--el-border-color-lighter);
  border-radius: 8px;
  font-size: 13px;

  h5 {
    margin: 0 0 6px;
    font-size: 13px;
  }

  ul {
    margin: 0;
    padding-left: 18px;
    list-style: disc;
  }

  .chip {
    margin-left: 6px;
  }
}

.ov__box {
  margin-top: 12px;
  padding: 8px 10px;
  border: 1px solid var(--el-border-color-lighter);
  border-radius: 6px;
  font-size: 13px;

  ul {
    margin: 2px 0 0;
    padding-left: 18px;
    list-style: disc;
  }

  &.is-loss {
    border-color: var(--plan-del-line);
    background: var(--plan-del-soft);
    color: var(--plan-del-text);
  }

  &.is-unmet {
    border-color: var(--plan-warn-line);
    background: var(--plan-warn-soft);
    color: var(--plan-warn);
  }
}

.ov__note {
  margin: 12px 0 0;
  font-size: 12px;
  color: var(--el-text-color-secondary);
}

.tx-add {
  color: var(--plan-add);
}

.tx-mod {
  color: var(--plan-mod);
}

.tx-del {
  color: var(--plan-del);
}

.tx-pend {
  color: var(--plan-pend-text);
}

.tx-move {
  color: var(--plan-move);
}

.tx-same,
.tx-muted {
  color: var(--el-text-color-secondary);
}
</style>
