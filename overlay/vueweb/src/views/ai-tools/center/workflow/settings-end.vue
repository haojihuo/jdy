<script setup lang="ts">
import { computed, watch } from 'vue';
import { ElIcon } from 'element-plus';
import { Close, Plus } from '@element-plus/icons-vue';
import type { AiParamSpec, AiWfNode, AiWfOperand } from '@/service/api/ai-tools';
import { PARAM_TYPE_META_MAP } from '../param-types';
import OperandInput from './operand-input.vue';
import { type WfContext, endMapping, varGroups } from './model';
import { extName } from '@/utils/ext-name';

/**
 * 结束节点：工具的每个输出从哪儿来。可以排几个备用来源，按顺序取第一个有值的
 * （比如「重大隐患」那条路上才有的结果，没走到就用后面的固定文字）。
 */

defineOptions({ name: 'WfSettingsEnd' });

const props = defineProps<{
  node: AiWfNode;
  ctx: WfContext;
  maxSources: number;
}>();

const emit = defineEmits<{
  (e: 'goto-params'): void;
}>();

watch(
  () => props.node,
  (node) => {
    if (!node.outputs || Array.isArray(node.outputs)) node.outputs = {};
  },
  { immediate: true },
);

const n = computed(() => props.node);
const map = computed(() => endMapping(n.value));
const groups = computed(() => varGroups(props.ctx, props.node.id));

/** 至少摆一个空位 */
function sources(key: string): (AiWfOperand | null)[] {
  const list = map.value[key] ?? [];
  return list.length ? list : [null];
}

function setSource(key: string, i: number, v: AiWfOperand | null) {
  const list = [...sources(key)];
  list[i] = v;
  map.value[key] = list;
}

function addSource(key: string) {
  map.value[key] = [...sources(key), null];
}

function removeSource(key: string, i: number) {
  const list = [...sources(key)];
  list.splice(i, 1);
  map.value[key] = list;
}

function accept(o: AiParamSpec) {
  // 明细表只能接明细表；其它类型不卡，后端会按输出的类型规整
  return o.type === 'table' ? (spec: AiParamSpec) => spec.type === 'table' : undefined;
}
</script>

<template>
  <div class="ns-sections">
    <p class="atx-hint ns-p">
      给{{ extName.tool }}的每个输出指定来源。排了几个来源时，按顺序取第一个有值的。
      <button type="button" class="atx-link" @click="emit('goto-params')">增减输出字段</button>
    </p>

    <p v-if="!ctx.outputs.length" class="we-empty">{{ extName.tool }}还没有输出字段，先到「输入与输出」里添加。</p>

    <section v-for="o in ctx.outputs" :key="o.key" class="ns-sec we-out">
      <h4 class="we-out__title">
        {{ o.label || o.key }}
        <span class="atx-hint">{{ PARAM_TYPE_META_MAP[o.type]?.label ?? o.type }}</span>
      </h4>
      <div v-for="(s, i) in sources(o.key)" :key="i" class="we-src">
        <span v-if="sources(o.key).length > 1" class="we-src__no">{{ i === 0 ? '先用' : '没有再用' }}</span>
        <OperandInput :model-value="s" :groups="groups" :kinds="o.type === 'table' ? ['ref'] : ['ref', 'const', 'today']" :accept="accept(o)" class="we-src__input" :aria-label="`输出「${o.label || o.key}」的第 ${i + 1} 个来源`" @update:model-value="(v) => setSource(o.key, i, v)" />
        <button v-if="sources(o.key).length > 1" type="button" class="atx-icon-btn is-danger" :aria-label="`删除输出「${o.label || o.key}」的第 ${i + 1} 个来源`" @click="removeSource(o.key, i)">
          <ElIcon><Close /></ElIcon>
        </button>
      </div>
      <button v-if="sources(o.key).length < maxSources" type="button" class="atx-link we-out__more" @click="addSource(o.key)">
        <ElIcon><Plus /></ElIcon>
        加一个备用来源
      </button>
    </section>
  </div>
</template>

<style scoped lang="scss">
.we-empty {
  margin: 0;
  font-size: 13px;
  color: var(--at-amber);
}

.we-out {
  padding: 12px;
  background: var(--at-fill);
  border-radius: var(--at-radius-sm);
}

.we-out__title {
  display: flex;
  gap: 8px;
  align-items: baseline;
  margin: 0 0 8px;
  font-size: 14px;
  font-weight: 500;
  color: var(--at-ink);

  .atx-hint {
    font-weight: 400;
  }
}

.we-src {
  display: flex;
  gap: 6px;
  align-items: center;
  min-width: 0;

  & + & {
    margin-top: 6px;
  }
}

.we-src__no {
  flex: 0 0 auto;
  width: 52px;
  font-size: 12px;
  color: var(--at-muted);
}

.we-src__input {
  flex: 1;
  min-width: 0;
}

.we-out__more {
  margin-top: 8px;
  font-weight: 400;
}
</style>
