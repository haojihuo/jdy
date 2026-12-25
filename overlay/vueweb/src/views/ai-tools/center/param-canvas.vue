<script setup lang="ts">
import { computed, ref, watch } from 'vue';
import { ElDropdown, ElDropdownItem, ElDropdownMenu, ElIcon, ElInput, ElMessage } from 'element-plus';
import { Delete, InfoFilled, Plus, Pointer, Search } from '@element-plus/icons-vue';
import { VueDraggable } from 'vue-draggable-plus';
import { type AiParamSpec, type AiParamType, type AiToolDefinition, isJudgementParam } from '@/service/api/ai-tools';
import { PARAM_TYPE_METAS, PARAM_TYPE_META_MAP, type ParamTypeMeta, newParamSpec, nextParamKey } from './param-types';
import ParamPropPanel from './param-prop-panel.vue';
import { extName } from '@/utils/ext-name';

/**
 * 搭建器「输入与输出」：左侧字段组件库，中间输入 / 输出两张字段列表（按内容高度排），右侧选中字段的设置。
 * 直接改 definition.inputs / outputs（父组件持有 reactive 对象）。
 */

defineOptions({ name: 'ParamCanvas' });

const props = defineProps<{
  definition: AiToolDefinition;
  /** OCR 模式下输出由模板决定，不可增删 */
  outputsLocked?: boolean;
  /** 隐患识别这类专用接口：输入也是固定的，不可增删 */
  inputsLocked?: boolean;
  /** 锁住的原因里「由谁决定」那几个字；不给按证照类型说 */
  lockedBy?: string;
  /** 右侧开着「对话修改」面板：收起组件库，把宽度让给字段列表 */
  compact?: boolean;
}>();

type Zone = 'inputs' | 'outputs';

/** 父组件持有的 reactive 定义；这里就是要改它 */
const def = computed(() => props.definition);

const selected = ref<{ zone: Zone; key: string } | null>(null);
const activeZone = ref<Zone>('inputs');
const paletteQuery = ref('');

const selectedSpec = computed<AiParamSpec | null>(() => {
  const s = selected.value;
  if (!s) return null;
  return def.value[s.zone].find((p) => p.key === s.key) ?? null;
});

// 对话修改 / 恢复版本会整份替换定义：选中的字段没了就收起设置
watch(selectedSpec, (spec) => {
  if (!spec) selected.value = null;
});

const allKeys = computed(() => [...def.value.inputs, ...def.value.outputs].map((p) => p.key));
const siblingKeys = computed(() => allKeys.value.filter((k) => k !== selected.value?.key));

const outputsFrozen = computed(() => Boolean(props.outputsLocked) || Boolean(def.value.dynamic_outputs));
const outputMetas = PARAM_TYPE_METAS.filter((m) => m.outputOk);

// ---- 左侧组件库 ----

const PALETTE_GROUPS: { label: string; types: AiParamType[] }[] = [
  { label: '基础字段', types: ['text', 'long_text', 'number', 'date', 'datetime', 'boolean', 'enum', 'multi_enum'] },
  { label: '文件与组织', types: ['image', 'images', 'file', 'files', 'member', 'department'] },
  { label: '结构', types: ['table', 'json'] },
];

const paletteGroups = computed(() => {
  const q = paletteQuery.value.trim().toLowerCase();
  return PALETTE_GROUPS.map((g) => ({
    label: g.label,
    items: g.types.map((t) => PARAM_TYPE_META_MAP[t]).filter((m) => !q || m.label.toLowerCase().includes(q) || m.hint.toLowerCase().includes(q)),
  })).filter((g) => g.items.length);
});

/** 不能加到某个区的原因；能加返回空串 */
function blockedReason(zone: Zone, type: AiParamType): string {
  if (zone === 'inputs') return props.inputsLocked ? `这个${extName.tool}的输入由${props.lockedBy || '处理方式'}决定，不能增减` : '';
  if (props.outputsLocked) return props.lockedBy ? `这个${extName.tool}的输出由${props.lockedBy}决定，不能增减` : '标准证照 OCR 的输出由证照类型决定';
  if (def.value.dynamic_outputs) return '已开启动态出参，输出在挂到表单时决定';
  if (!PARAM_TYPE_META_MAP[type]?.outputOk) return `「${PARAM_TYPE_META_MAP[type]?.label ?? type}」只能作为输入`;
  return '';
}

function add(zone: Zone, type: AiParamType) {
  const reason = blockedReason(zone, type);
  if (reason) {
    ElMessage.info(reason);
    return;
  }
  const spec = newParamSpec(type, nextParamKey(zone === 'inputs' ? 'in' : 'out', allKeys.value));
  def.value[zone].push(spec);
  selected.value = { zone, key: spec.key };
}

/** 从组件库拖进来时 clone 一份新 spec（key 先占位，落地后再修正唯一） */
function cloneFromPalette(meta: { type: AiParamType }): AiParamSpec {
  return newParamSpec(meta.type, `__new_${meta.type}`);
}

function setList(zone: Zone, list: AiParamSpec[]) {
  def.value[zone] = list;
}

function onZoneAdd(zone: Zone) {
  const list = def.value[zone];
  const idx = list.findIndex((p) => p.key.startsWith('__new_'));
  if (idx < 0) return;
  const spec = list[idx];
  const reason = blockedReason(zone, spec.type);
  if (reason) {
    list.splice(idx, 1);
    ElMessage.info(reason);
    return;
  }
  spec.key = nextParamKey(
    zone === 'inputs' ? 'in' : 'out',
    allKeys.value.filter((k) => k !== spec.key),
  );
  selected.value = { zone, key: spec.key };
}

function remove(zone: Zone, key: string) {
  const list = def.value[zone];
  const idx = list.findIndex((p) => p.key === key);
  if (idx >= 0) list.splice(idx, 1);
  if (selected.value?.key === key) selected.value = null;
}

function select(zone: Zone, key: string) {
  selected.value = { zone, key };
  activeZone.value = zone;
}

function isSelected(zone: Zone, key: string): boolean {
  return selected.value?.zone === zone && selected.value.key === key;
}

/** 设置面板改了标识，要把选中态跟过去 */
function onKeyRenamed(oldKey: string, newKey: string) {
  if (selected.value?.key === oldKey) selected.value = { ...selected.value, key: newKey };
}

function removeSelected() {
  if (selected.value) remove(selected.value.zone, selected.value.key);
}

// ---- 中间两张列表 ----

interface ZoneView {
  zone: Zone;
  title: string;
  note: string;
  list: AiParamSpec[];
  frozen: boolean;
  addable: ParamTypeMeta[];
  empty: string;
}

const outputNote = computed(() => {
  if (def.value.dynamic_outputs) return '动态出参：挂到表单时再勾选要填写的字段';
  if (props.outputsLocked) return `由${props.lockedBy || '证照类型'}决定，可以改名称与说明`;
  return 'AI 填写的结果';
});

const zones = computed<ZoneView[]>(() => [
  {
    zone: 'inputs',
    title: '输入',
    note: props.inputsLocked ? `由${props.lockedBy || '处理方式'}决定，可以改名称与说明` : 'AI 读取的信息',
    list: def.value.inputs,
    frozen: Boolean(props.inputsLocked),
    addable: PARAM_TYPE_METAS,
    empty: '还没有输入字段。从左侧拖一个进来，或点右上角「添加输入」。',
  },
  {
    zone: 'outputs',
    title: '输出',
    note: outputNote.value,
    list: def.value.outputs,
    frozen: outputsFrozen.value,
    addable: outputMetas,
    empty: def.value.dynamic_outputs ? '动态出参已开启，这里不需要定义输出字段。' : '还没有输出字段。从左侧拖一个进来，或点右上角「添加输出」。',
  },
]);

function typeLabel(type: AiParamType): string {
  return PARAM_TYPE_META_MAP[type]?.label ?? type;
}

function typeIcon(type: AiParamType) {
  return PARAM_TYPE_META_MAP[type]?.icon ?? Pointer;
}

/** 行尾的一句话：选项、列，或者填写说明 */
function rowNote(p: AiParamSpec): string {
  if (p.enum?.length) return p.enum.length > 4 ? `${p.enum.slice(0, 4).join(' / ')} 等 ${p.enum.length} 项` : p.enum.join(' / ');
  if (p.item?.length) return `列：${p.item.map((c) => c.label).join('、')}`;
  return p.description ?? '';
}

/** 图片类输入会作为附件直接送给模型，不需要在任务说明里写 {{key}} */
function unreferenced(p: AiParamSpec): boolean {
  const logic = def.value.logic;
  if (logic.mode !== 'prompt' || !(logic.template ?? '').trim()) return false;
  if (p.type === 'image' || p.type === 'images') return false;
  return !(logic.template ?? '').includes(`{{${p.key}}}`);
}
</script>

<template>
  <div class="param-canvas" :class="{ 'is-compact': compact }">
    <!-- 左：字段组件库 -->
    <aside v-if="!compact" class="pc-palette atx-panel" aria-label="字段组件">
      <h2 class="atx-h3">字段组件</h2>
      <ElInput v-model="paletteQuery" :prefix-icon="Search" placeholder="搜索组件" clearable class="pc-palette__search" />

      <div class="pc-target">
        <span class="atx-hint">添加到</span>
        <div class="atx-seg" role="group" aria-label="添加到输入还是输出">
          <button type="button" class="atx-seg__item atx-seg__item--sm" :class="{ 'is-active': activeZone === 'inputs' }" :aria-pressed="activeZone === 'inputs'" @click="activeZone = 'inputs'">
            输入
          </button>
          <button type="button" class="atx-seg__item atx-seg__item--sm" :class="{ 'is-active': activeZone === 'outputs' }" :aria-pressed="activeZone === 'outputs'" @click="activeZone = 'outputs'">
            输出
          </button>
        </div>
      </div>

      <div class="pc-palette__scroll">
        <section v-for="g in paletteGroups" :key="g.label" class="pc-group">
          <h3 class="pc-group__title">{{ g.label }}</h3>
          <VueDraggable :model-value="g.items" :group="{ name: 'ai-params', pull: 'clone', put: false }" :sort="false" :clone="cloneFromPalette" item-key="type" class="pc-group__grid">
            <!-- 用 div 而不是 button：Firefox 里 button 拖不起来 -->
            <div
              v-for="m in g.items"
              :key="m.type"
              class="pc-chip"
              :class="{ 'is-off': Boolean(blockedReason(activeZone, m.type)) }"
              role="button"
              tabindex="0"
              :title="blockedReason(activeZone, m.type) || `${m.hint}（对应表单控件：${m.controls}）`"
              @click="add(activeZone, m.type)"
              @keydown.enter="add(activeZone, m.type)"
            >
              <ElIcon class="pc-chip__icon"><component :is="m.icon" /></ElIcon>
              <span class="pc-chip__label">{{ m.label }}</span>
            </div>
          </VueDraggable>
        </section>
        <p v-if="!paletteGroups.length" class="atx-hint">没有叫这个名字的组件</p>
      </div>
      <p class="atx-hint pc-palette__foot">点一下添加，也可以直接拖到中间的列表里。</p>
    </aside>

    <!-- 中：输入 / 输出字段列表 -->
    <main class="pc-center">
      <header class="pc-center__head">
        <h2 class="atx-h2">定义输入与输出</h2>
        <p class="atx-sub">输入是 AI 读取的信息，输出是 AI 填写的结果。拖动行首可以调整顺序。</p>
      </header>

      <section v-for="z in zones" :key="z.zone" class="pc-zone atx-panel" :class="{ 'is-frozen': z.frozen }">
        <header class="pc-zone__head">
          <h3 class="atx-h3">{{ z.title }}</h3>
          <span class="pc-zone__count">{{ z.list.length }} 个字段</span>
          <span class="pc-zone__note">{{ z.note }}</span>
          <ElDropdown v-if="!z.frozen" trigger="click" placement="bottom-end" max-height="360px" class="pc-zone__add" @command="(t: AiParamType) => add(z.zone, t)">
            <button type="button" class="atx-link">
              <ElIcon><Plus /></ElIcon>
              添加{{ z.title }}
            </button>
            <template #dropdown>
              <ElDropdownMenu>
                <ElDropdownItem v-for="m in z.addable" :key="m.type" :command="m.type" :icon="m.icon">{{ m.label }}</ElDropdownItem>
              </ElDropdownMenu>
            </template>
          </ElDropdown>
        </header>

        <div class="pc-zone__body">
          <p v-if="!z.list.length" class="pc-zone__empty">{{ z.empty }}</p>
          <VueDraggable
            :model-value="z.list"
            :group="{ name: 'ai-params', pull: false, put: !z.frozen }"
            :disabled="z.frozen"
            :animation="160"
            handle=".pc-row__grip"
            item-key="key"
            class="pc-zone__list"
            ghost-class="pc-ghost"
            @update:model-value="(v: AiParamSpec[]) => setList(z.zone, v)"
            @add="onZoneAdd(z.zone)"
          >
            <div
              v-for="p in z.list"
              :key="p.key"
              class="pc-row"
              :class="{ 'is-selected': isSelected(z.zone, p.key) }"
              role="button"
              tabindex="0"
              :aria-pressed="isSelected(z.zone, p.key)"
              @click="select(z.zone, p.key)"
              @keydown.enter.self="select(z.zone, p.key)"
              @keydown.space.self.prevent="select(z.zone, p.key)"
            >
              <span class="pc-row__grip" :class="{ 'is-off': z.frozen }" aria-hidden="true">
                <svg viewBox="0 0 10 16" width="10" height="16" fill="currentColor">
                  <circle cx="2" cy="3" r="1.4" />
                  <circle cx="8" cy="3" r="1.4" />
                  <circle cx="2" cy="8" r="1.4" />
                  <circle cx="8" cy="8" r="1.4" />
                  <circle cx="2" cy="13" r="1.4" />
                  <circle cx="8" cy="13" r="1.4" />
                </svg>
              </span>
              <ElIcon class="pc-row__icon"><component :is="typeIcon(p.type)" /></ElIcon>
              <span class="pc-row__name">
                <span class="pc-row__label" :class="{ 'is-blank': !p.label }">{{ p.label || '未命名' }}</span>
                <span v-if="z.zone === 'inputs' && p.required" class="pc-row__req" title="必填">*</span>
              </span>
              <code class="atx-key pc-row__key">{{ p.key }}</code>
              <span class="pc-row__type">{{ typeLabel(p.type) }}</span>
              <span class="pc-row__note">
                <span class="pc-row__note-text" :title="rowNote(p)">{{ rowNote(p) }}</span>
                <span v-if="z.zone === 'inputs' && unreferenced(p)" class="atx-tag atx-tag--amber" title="任务说明里还没有用到这个输入">任务说明未引用</span>
                <span v-if="z.zone === 'outputs' && isJudgementParam(p)" class="atx-tag" title="判断类结果：填表时需要人工确认后才能写入">需确认</span>
              </span>
              <button v-if="!z.frozen" type="button" class="atx-icon-btn is-danger pc-row__del" :aria-label="`删除字段「${p.label || p.key}」`" @click.stop="remove(z.zone, p.key)">
                <ElIcon><Delete /></ElIcon>
              </button>
              <span v-else class="pc-row__del" />
            </div>
          </VueDraggable>
        </div>
      </section>

      <p class="pc-tip">
        <ElIcon><InfoFilled /></ElIcon>
        字段名称与说明会提供给 AI，描述越具体，结果越准确。
      </p>
    </main>

    <!-- 右：字段设置 -->
    <aside class="pc-props atx-panel" aria-label="字段设置">
      <ParamPropPanel
        v-if="selectedSpec && selected"
        :key="`${selected.zone}:${selected.key}`"
        :spec="selectedSpec"
        :zone="selected.zone"
        :sibling-keys="siblingKeys"
        :locked="selected.zone === 'outputs' ? Boolean(outputsLocked) : Boolean(inputsLocked)"
        :locked-note="lockedBy ? `这一项由${lockedBy}决定，这里只能修改名称与填写说明。` : undefined"
        @rename="onKeyRenamed"
        @remove="removeSelected"
        @close="selected = null"
      />
      <div v-else class="pc-props__empty">
        <h2 class="atx-h3">字段设置</h2>
        <p class="atx-sub">在中间选中一个字段，这里可以修改它的名称、类型、选项和填写说明。</p>
      </div>
    </aside>
  </div>
</template>

<style scoped lang="scss">
.param-canvas {
  display: grid;
  grid-template-columns: 240px minmax(0, 1fr) 320px;
  gap: 16px;
  height: 100%;
  min-height: 0;

  &.is-compact {
    grid-template-columns: minmax(0, 1fr) 300px;
  }
}

.pc-palette,
.pc-props {
  display: flex;
  flex-direction: column;
  min-height: 0;
  padding: 16px;
}

.pc-props {
  overflow: auto;
}

.pc-palette__search {
  margin-top: 12px;
}

.pc-target {
  display: flex;
  gap: 8px;
  align-items: center;
  justify-content: space-between;
  margin-top: 12px;

  .atx-seg {
    gap: 4px;
  }
}

.pc-palette__scroll {
  flex: 1;
  min-height: 0;
  margin: 4px -4px 0;
  padding: 0 4px;
  overflow: auto;
}

.pc-group__title {
  margin: 16px 0 8px;
  font-size: 12px;
  font-weight: 500;
  color: var(--at-faint);
}

.pc-group__grid {
  display: grid;
  grid-template-columns: repeat(2, minmax(0, 1fr));
  gap: 8px;
}

.pc-chip {
  display: flex;
  gap: 6px;
  align-items: center;
  min-width: 0;
  height: 36px;
  padding: 0 8px;
  font-size: 13px;
  color: var(--at-text);
  cursor: grab;
  user-select: none;
  background: var(--at-surface);
  border: 1px solid var(--at-line);
  border-radius: var(--at-radius-sm);
  transition:
    border-color 0.15s,
    background-color 0.15s,
    color 0.15s;

  &:hover {
    color: var(--at-blue-ink);
    background: var(--at-blue-soft);
    border-color: var(--at-blue-line);
  }

  &:focus-visible {
    outline: 2px solid var(--at-blue);
    outline-offset: 1px;
  }

  &.is-off {
    color: var(--at-faint);
    cursor: not-allowed;
    background: var(--at-fill);

    &:hover {
      border-color: var(--at-line);
    }

    .pc-chip__icon {
      color: inherit;
    }
  }
}

.pc-chip__icon {
  flex: 0 0 auto;
  font-size: 15px;
  color: var(--at-muted);

  .pc-chip:hover:not(.is-off) & {
    color: var(--at-blue);
  }
}

.pc-chip__label {
  min-width: 0;
  overflow: hidden;
  text-overflow: ellipsis;
  white-space: nowrap;
}

.pc-palette__foot {
  flex: 0 0 auto;
  padding-top: 12px;
  margin: 0;
}

/* ---- 中间 ---- */

.pc-center {
  display: flex;
  flex-direction: column;
  gap: 16px;
  min-width: 0;
  min-height: 0;
  padding-right: 4px;
  overflow: auto;
  container-type: inline-size;
}

.pc-center__head {
  flex: 0 0 auto;
}

/* 两张列表按内容高度排，不拉伸 */
.pc-zone {
  flex: 0 0 auto;
}

.pc-zone__head {
  display: flex;
  gap: 8px;
  align-items: baseline;
  padding: 14px 16px 12px;
  border-bottom: 1px solid var(--at-line-soft);
}

.pc-zone__count {
  font-size: 13px;
  color: var(--at-muted);
}

.pc-zone__note {
  min-width: 0;
  padding-left: 8px;
  overflow: hidden;
  font-size: 13px;
  color: var(--at-faint);
  text-overflow: ellipsis;
  white-space: nowrap;
  border-left: 1px solid var(--at-line);
}

.pc-zone__add {
  flex: 0 0 auto;
  align-self: center;
  margin-left: auto;
}

.pc-zone__body {
  position: relative;
}

/* 空列表也要留出能接住拖放的高度；提示垫在下面 */
.pc-zone__list {
  position: relative;
  min-height: 64px;
}

.pc-zone__empty {
  position: absolute;
  inset: 0;
  display: flex;
  align-items: center;
  padding: 0 16px;
  margin: 0;
  font-size: 13px;
  color: var(--at-faint);
}

.pc-row {
  display: grid;
  grid-template-columns: 16px 18px minmax(72px, 1.2fr) minmax(0, 0.9fr) 76px minmax(0, 2.2fr) 28px;
  gap: 12px;
  align-items: center;
  min-height: 48px;
  padding: 0 12px 0 10px;
  cursor: pointer;
  background: var(--at-surface);
  transition: background-color 0.15s;

  & + & {
    border-top: 1px solid var(--at-line-soft);
  }

  &:last-child {
    border-radius: 0 0 var(--at-radius) var(--at-radius);
  }

  &:hover {
    background: var(--at-fill);
  }

  &:focus-visible {
    outline: 2px solid var(--at-blue);
    outline-offset: -2px;
  }

  /* 选中：整行浅蓝 + 一圈细线，右侧同时打开这个字段的设置 */
  &.is-selected {
    background: var(--at-blue-soft);
    box-shadow: inset 0 0 0 1px var(--at-blue-line);

    .pc-row__label {
      color: var(--at-blue-ink);
    }

    .pc-row__icon {
      color: var(--at-blue);
    }

    .atx-key {
      background: var(--at-surface);
    }
  }
}

.pc-row__grip {
  display: flex;
  align-items: center;
  justify-content: center;
  height: 28px;
  color: #a7afbb;
  cursor: grab;

  &:hover {
    color: var(--at-muted);
  }

  &.is-off {
    visibility: hidden;
  }
}

.pc-row__icon {
  font-size: 18px;
  color: var(--at-muted);
}

.pc-row__name {
  display: flex;
  gap: 2px;
  min-width: 0;
}

.pc-row__label {
  min-width: 0;
  overflow: hidden;
  font-size: 14px;
  font-weight: 500;
  color: var(--at-ink);
  text-overflow: ellipsis;
  white-space: nowrap;

  &.is-blank {
    font-weight: 400;
    color: var(--at-faint);
  }
}

.pc-row__req {
  color: var(--at-red);
}

.pc-row__key {
  justify-self: start;
  max-width: 100%;
  overflow: hidden;
  text-overflow: ellipsis;
  white-space: nowrap;
}

.pc-row__type {
  font-size: 13px;
  color: var(--at-muted);
  white-space: nowrap;
}

.pc-row__note {
  display: flex;
  gap: 8px;
  align-items: center;
  min-width: 0;
}

.pc-row__note-text {
  min-width: 0;
  overflow: hidden;
  font-size: 13px;
  color: var(--at-muted);
  text-overflow: ellipsis;
  white-space: nowrap;
}

.pc-row__del {
  width: 28px;
  opacity: 0;
  transition: opacity 0.15s;

  .pc-row:hover &,
  .pc-row.is-selected &,
  .pc-row:focus-within & {
    opacity: 1;
  }
}

.pc-ghost {
  background: var(--at-blue-soft);
  opacity: 0.6;
}

.pc-tip {
  display: flex;
  flex: 0 0 auto;
  gap: 8px;
  align-items: center;
  padding: 10px 16px;
  margin: 0;
  font-size: 13px;
  color: var(--at-muted);
  background: var(--at-fill-strong);
  border-radius: var(--at-radius-sm);

  .el-icon {
    flex: 0 0 auto;
    color: var(--at-faint);
  }
}

.pc-props__empty {
  padding: 4px 0;
}

/* 中间变窄时先收说明，再收标识 */
/* 窄的时候备注文字收起，只留标记；标记列给定宽，每一行的列才能对齐 */
@container (max-width: 720px) {
  .pc-row {
    grid-template-columns: 16px 18px minmax(72px, 1.4fr) minmax(0, 1fr) 76px 100px 28px;
  }

  .pc-row__note-text {
    display: none;
  }
}

@container (max-width: 480px) {
  .pc-row {
    grid-template-columns: 16px 18px minmax(0, 1fr) 76px 100px 28px;
  }

  .pc-row__key {
    display: none;
  }
}

@media (max-width: 1100px) {
  .param-canvas,
  .param-canvas.is-compact {
    grid-template-columns: minmax(0, 1fr) 280px;
  }

  .pc-palette {
    display: none;
  }
}
</style>
