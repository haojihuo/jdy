<script setup lang="ts">
import { computed, nextTick, onBeforeUnmount, ref, watch } from 'vue';
import { ElButton } from 'element-plus';
import type { AiStudioPlanPreview } from '@/service/api/ai-studio';
import PreviewForm from './preview-form.vue';
import PreviewLegend from './preview-legend.vue';
import PreviewOverview from './preview-overview.vue';
import { flashSets, previewGate, sortCards, tabBadge, unresolvedInvalid } from './plan-model';

/**
 * 原型弹窗壳（契约 43 · 8.3）。
 *
 * 顶部固定不滚：标题、第几版、比上一版一句、图例、页签。底部固定：一句说明 +〔不要了〕〔我还要改〕〔就这样做〕。
 * 中间默认「全局总览」，点卡片或页签看各单据。数据由外面（use-studio）拉好传进来，这里只画和发事件。
 */
defineOptions({ name: 'AiStudioPlanPreviewDialog' });

const props = defineProps<{
  open: boolean;
  preview: AiStudioPlanPreview | null;
  loading: boolean;
  error: string;
  busy: boolean;
  tech: boolean;
  /** 当前页签：overview 或单据 key */
  tab: string;
}>();

const emit = defineEmits<{
  close: [];
  'update:tab': [tab: string];
  accept: [];
  reject: [];
  /** 我还要改；在某张单据页签里点的带上它 */
  refine: [formKey: string];
  resolve: [itemId: string, choice: string];
  /** 方案过期了：按现在的系统重新出一版 */
  regenerate: [];
  retry: [];
}>();

const closeRef = ref<HTMLButtonElement>();
const bodyRef = ref<HTMLElement>();

const plan = computed(() => props.preview?.plan ?? null);
const flash = computed(() =>
  props.preview ? flashSets(props.preview) : { forms: new Set<string>(), items: new Set<string>(), viewForms: new Set<string>(), viewItems: new Set<string>() },
);
const cards = computed(() => (props.preview ? sortCards(props.preview.cards, props.preview.order) : []));
const pendingForms = computed(() => new Set(props.preview ? unresolvedInvalid(props.preview).map((i) => i.form) : []));
const names = computed(() => Object.fromEntries(cards.value.map((c) => [c.form, c.name])) as Record<string, string>);
const changedForms = computed(() => cards.value.filter((c) => c.state !== 'related').length);
const gate = computed(() => (props.preview ? previewGate(props.preview) : null));
const expired = computed(() => gate.value?.reason === 'expired');

/** 系统在看方案之后变过 */
const staleNotice = computed(() => {
  const p = props.preview;
  if (!p) return '';
  if (expired.value) {
    if (p.plan.expired_reason === 'superseded') return '这版方案已经有新的一版了，请看最新那版。';
    if (p.plan.expired_reason === 'timeout') return '这版方案放得太久，已经过期了，让我按现在的系统重新出一版。';
    return '系统在你看方案之后改过，这版方案对不上了，让我重新出一版。';
  }
  if (p.plan.stale || p.plan.blocked_by.includes('stale') || flash.value.viewForms.size) {
    return '系统在你看方案之后改过，下面标出的几处和刚才不一样了，请再看一眼。';
  }
  return '';
});

const footHint = computed(() => {
  if (expired.value) return '这版方案不能再执行了，系统没有改。';
  if (gate.value?.reason === 'invalid') return '还有会失效的项要你定，选好处理办法才能「就这样做」。系统还没改。';
  return '点「就这样做」才会真的改，几张单据一起改，要么全改好，要么一处都不动。';
});

function setTab(tab: string) {
  emit('update:tab', tab);
}

function onRefine() {
  emit('refine', props.tab !== 'overview' && names.value[props.tab] ? props.tab : '');
}

function onKey(e: KeyboardEvent) {
  if (e.key === 'Escape' && props.open) emit('close');
}

watch(
  () => props.open,
  (open) => {
    if (open) {
      window.addEventListener('keydown', onKey);
      nextTick(() => closeRef.value?.focus());
    } else {
      window.removeEventListener('keydown', onKey);
    }
  },
  { immediate: true },
);
onBeforeUnmount(() => window.removeEventListener('keydown', onKey));

// 换页签、出新一版时回到顶上
watch(
  () => [props.tab, props.preview?.plan.preview_hash],
  () => nextTick(() => bodyRef.value?.scrollTo?.({ top: 0 })),
);
</script>

<template>
  <Teleport to="body">
    <div v-if="open" class="plan-mask" @click.self="emit('close')">
      <div class="plan-dlg" role="dialog" aria-modal="true" aria-labelledby="plan-dlg-title">
        <div class="plan-dlg__head">
          <h2 id="plan-dlg-title">原型图 · 只是预览，系统还没改</h2>
          <small v-if="plan">
            第 {{ plan.version }} 版方案<template v-if="preview?.since_previous?.summary"> · {{ preview.since_previous.summary }}</template>
          </small>
          <span class="plan-dlg__sp" />
          <button ref="closeRef" type="button" class="plan-dlg__x" aria-label="关闭" @click="emit('close')">×</button>
        </div>

        <PreviewLegend :counts="preview?.counts ?? null" :forms="preview?.counts.forms ?? changedForms" />

        <div v-if="staleNotice" class="plan-dlg__notice is-stale">{{ staleNotice }}</div>
        <div v-else-if="plan?.published && plan.sync_note" class="plan-dlg__notice">{{ plan.sync_note }}</div>

        <div v-if="preview" class="plan-dlg__tabs" role="tablist">
          <button type="button" role="tab" :aria-selected="tab === 'overview'" :class="{ 'is-on': tab === 'overview' }" @click="setTab('overview')">
            全局总览
          </button>
          <button
            v-for="card in cards"
            :key="card.form"
            type="button"
            role="tab"
            :aria-selected="tab === card.form"
            :class="{ 'is-on': tab === card.form }"
            @click="setTab(card.form)"
          >
            {{ card.name }}
            <span class="bdg" :class="`is-${tabBadge(card, preview.plan.version, pendingForms).tone}`">
              {{ tabBadge(card, preview.plan.version, pendingForms).text }}
            </span>
          </button>
        </div>

        <div ref="bodyRef" class="plan-dlg__body">
          <div v-if="loading && !preview" class="plan-dlg__empty">正在画原型图…</div>
          <div v-else-if="error && !preview" class="plan-dlg__empty">
            <p>{{ error }}</p>
            <ElButton size="small" @click="emit('retry')">再试一次</ElButton>
          </div>
          <template v-else-if="preview">
            <PreviewOverview
              v-if="tab === 'overview' || !preview.forms[tab]"
              :key="`ov:${preview.plan.preview_hash}`"
              :preview="preview"
              :flash="flash"
              :busy="busy"
              @open="setTab"
              @resolve="(id, choice) => emit('resolve', id, choice)"
            />
            <PreviewForm
              v-else
              :key="`${tab}:${preview.plan.preview_hash}`"
              :form="preview.forms[tab]"
              :invalid="preview.invalid"
              :flash="flash"
              :tech="tech"
              :busy="busy"
              :names="names"
              @open="setTab"
              @resolve="(id, choice) => emit('resolve', id, choice)"
            />
          </template>
        </div>

        <div class="plan-dlg__foot">
          <span class="plan-dlg__hint">{{ footHint }}</span>
          <ElButton :disabled="busy" @click="emit('reject')">不要了</ElButton>
          <template v-if="expired">
            <ElButton type="primary" :disabled="busy" @click="emit('regenerate')">重新出一版</ElButton>
          </template>
          <template v-else>
            <ElButton :disabled="busy" @click="onRefine">我还要改</ElButton>
            <ElButton type="primary" :loading="busy" :disabled="!preview" @click="emit('accept')">就这样做</ElButton>
          </template>
        </div>
      </div>
    </div>
  </Teleport>
</template>

<style scoped lang="scss">
@use './plan-vars.scss' as *;

.plan-mask {
  @include plan-vars;

  position: fixed;
  inset: 0;
  z-index: 2050;
  display: grid;
  place-items: center;
  background: rgb(0 0 0 / 45%);
}

.plan-dlg {
  display: flex;
  width: min(1200px, 96vw);
  height: min(900px, 94vh);
  overflow: hidden;
  flex-direction: column;
  border-radius: 10px;
  background: #fff;
  box-shadow: 0 12px 40px rgb(0 0 0 / 25%);
  color: var(--el-text-color-primary);
  font-size: 14px;
  line-height: 1.5;
}

.plan-dlg__head {
  display: flex;
  flex: none;
  align-items: center;
  gap: 10px;
  padding: 14px 20px 10px;

  h2 {
    margin: 0;
    font-size: 17px;
  }

  small {
    min-width: 0;
    overflow: hidden;
    color: var(--el-text-color-secondary);
    text-overflow: ellipsis;
    white-space: nowrap;
  }
}

.plan-dlg__sp {
  flex: 1;
}

.plan-dlg__x {
  width: 30px;
  height: 30px;
  border: 0;
  border-radius: 4px;
  background: none;
  color: var(--el-text-color-secondary);
  font-size: 20px;
  cursor: pointer;

  &:hover {
    background: #f2f3f5;
  }
}

.plan-dlg__notice {
  flex: none;
  padding: 6px 20px;
  border-bottom: 1px solid var(--plan-warn-line);
  background: var(--plan-warn-soft);
  color: var(--plan-warn);
  font-size: 12px;

  &.is-stale {
    font-size: 13px;
    font-weight: 600;
  }
}

.plan-dlg__tabs {
  display: flex;
  flex: none;
  gap: 4px;
  overflow-x: auto;
  padding: 10px 20px 0;
  border-bottom: 1px solid var(--el-border-color-light);

  button {
    display: flex;
    align-items: center;
    gap: 6px;
    margin-bottom: -1px;
    padding: 8px 13px;
    border: 1px solid transparent;
    border-bottom: 0;
    border-radius: 6px 6px 0 0;
    background: none;
    color: var(--el-text-color-regular);
    font-size: 14px;
    white-space: nowrap;
    cursor: pointer;

    &.is-on {
      border-color: var(--el-border-color-light);
      background: #fff;
      color: var(--el-text-color-primary);
      font-weight: 600;
    }
  }
}

.bdg {
  padding: 0 6px;
  border-radius: 9px;
  font-size: 11px;
  font-weight: 500;
  line-height: 17px;

  &.is-m {
    background: var(--plan-mod-soft);
    color: var(--plan-mod);
  }

  &.is-r {
    background: #f1f5f9;
    color: var(--plan-rel-text);
  }

  &.is-a {
    background: var(--plan-add-soft);
    color: var(--plan-add);
  }

  &.is-p {
    background: var(--plan-pend-soft);
    color: var(--plan-pend-text);
  }

  &.is-v {
    background: var(--plan-move-soft);
    color: #6d28d9;
  }

  &.is-d {
    background: var(--plan-del-soft);
    color: var(--plan-del);
  }
}

.plan-dlg__body {
  min-height: 0;
  flex: 1;
  overflow: auto;
  padding: 14px 20px 20px;
}

.plan-dlg__empty {
  display: flex;
  height: 100%;
  flex-direction: column;
  align-items: center;
  justify-content: center;
  gap: 10px;
  color: var(--el-text-color-secondary);

  p {
    margin: 0;
  }
}

.plan-dlg__foot {
  display: flex;
  flex: none;
  align-items: center;
  gap: 10px;
  padding: 12px 20px;
  border-top: 1px solid var(--el-border-color-lighter);
  background: #fff;

  .el-button + .el-button {
    margin-left: 0;
  }
}

.plan-dlg__hint {
  flex: 1;
  font-size: 12px;
  color: var(--el-text-color-secondary);
}
</style>
