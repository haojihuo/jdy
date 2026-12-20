<script setup lang="ts">
import { computed, watch } from 'vue';
import { ElButton, ElCheckbox, ElDatePicker, ElInput, ElInputNumber, ElOption, ElOptionGroup, ElSelect, ElSwitch, ElTooltip } from 'element-plus';
import { Delete } from '@element-plus/icons-vue';
import { CMP_LABEL, cmpsFor, repairConditionParams } from '@/service/api/partner-flow';

/**
 * 条件树里的一条条件：左值（门槛指标 或 流程变量）+ 指标参数 + 比较符 + 目标值。
 * 左值下拉里用 "m:<key>" / "v:<key>" 区分指标与变量，存回条件时拆成 metric / var 两个字段（P2 §2.3）。
 */
defineOptions({ name: 'PartnerRuleCondition' });

const props = defineProps<{
  cond: Api.PartnerFlow.Condition;
  metrics: Api.PartnerFlow.Metric[];
  variables?: Api.PartnerFlow.FlowVariable[];
  allowRefresh?: boolean;
  readonly?: boolean;
}>();

const emit = defineEmits<{ remove: [] }>();

const metricGroups = computed(() => {
  const map = new Map<string, Api.PartnerFlow.Metric[]>();
  props.metrics.forEach((m) => {
    const g = m.category_name || m.category || '其他';
    map.set(g, [...(map.get(g) ?? []), m]);
  });
  return [...map.entries()];
});

const varGroups = computed(() => {
  const map = new Map<string, Api.PartnerFlow.FlowVariable[]>();
  (props.variables ?? []).forEach((v) => {
    const g = v.group || '流程变量';
    map.set(g, [...(map.get(g) ?? []), v]);
  });
  return [...map.entries()];
});

const metric = computed(() => (props.cond.metric ? props.metrics.find((m) => m.key === props.cond.metric) : undefined));
// 旧数据兼容：指标目录加载后把 params["undefined"] 还给正确的参数键（R3 P1-7）
watch(
  metric,
  (m) => {
    if (m) repairConditionParams(props.cond, m);
  },
  { immediate: true },
);
const variable = computed(() => (props.cond.var ? props.variables?.find((v) => v.key === props.cond.var) : undefined));
const valueType = computed<Api.PartnerFlow.ValueType>(() => metric.value?.value_type ?? variable.value?.value_type ?? 'string');
const valueOptions = computed(() => metric.value?.options ?? variable.value?.options ?? []);
const cmps = computed(() => cmpsFor(valueType.value));
const multiValue = computed(() => ['in', 'not_in', 'contains_any'].includes(props.cond.cmp));
const noValue = computed(() => props.cond.cmp === 'true' || props.cond.cmp === 'false');

const operand = computed({
  get: () => (props.cond.metric ? `m:${props.cond.metric}` : props.cond.var ? `v:${props.cond.var}` : ''),
  set: (v: string) => {
    const c = props.cond;
    delete c.metric;
    delete c.var;
    if (v.startsWith('m:')) c.metric = v.slice(2);
    else if (v.startsWith('v:')) c.var = v.slice(2);
    // 换了左值：参数按新指标的默认值重建，比较符取第一个可用的，目标值清空
    const m = props.metrics.find((x) => x.key === c.metric);
    c.params = {};
    (m?.params ?? []).forEach((p) => {
      if (p.default !== undefined) c.params![p.key] = p.default;
    });
    if (!Object.keys(c.params).length) delete c.params;
    c.cmp = cmps.value[0];
    c.value = undefined;
  },
});

// 比较符切到多值 / 单值时把值的形状改过来，避免存出 "in": 3 这种
watch(
  () => props.cond.cmp,
  () => {
    const c = props.cond;
    if (noValue.value) {
      delete c.value;
    } else if (multiValue.value && !Array.isArray(c.value)) {
      c.value = c.value === undefined || c.value === null || c.value === '' ? [] : [c.value];
    } else if (!multiValue.value && Array.isArray(c.value) && valueType.value !== 'string[]') {
      c.value = c.value[0];
    }
  },
);

/** 目标值的形状随取值类型变化（数字 / 文本 / 数组），模板里统一按 any 读写 */
const val = computed<any>({
  get: () => props.cond.value,
  set: (v) => {
    props.cond.value = v;
  },
});

function param(key: string) {
  return props.cond.params?.[key];
}

function setParam(key: string, v: unknown) {
  if (!props.cond.params) props.cond.params = {};
  props.cond.params[key] = v;
}
</script>

<template>
  <div class="rc" :class="{ 'is-readonly': readonly }">
    <ElSelect v-model="operand" filterable placeholder="选择条件" class="rc-operand" :disabled="readonly">
      <ElOptionGroup v-for="[g, list] in metricGroups" :key="`m-${g}`" :label="`门槛指标 · ${g}`">
        <ElOption v-for="m in list" :key="m.key" :value="`m:${m.key}`" :label="m.name">
          <span>{{ m.name }}</span>
          <span class="rc-opt-key">{{ m.key }}</span>
        </ElOption>
      </ElOptionGroup>
      <ElOptionGroup v-for="[g, list] in varGroups" :key="`v-${g}`" :label="g">
        <ElOption v-for="v in list" :key="v.key" :value="`v:${v.key}`" :label="v.name">
          <span>{{ v.name }}</span>
          <span class="rc-opt-key">{{ v.key }}</span>
        </ElOption>
      </ElOptionGroup>
    </ElSelect>

    <template v-for="p in metric?.params ?? []" :key="p.key">
      <span class="rc-param">
        <span class="rc-param__name">{{ p.name }}</span>
        <ElSwitch v-if="p.type === 'bool'" :model-value="Boolean(param(p.key))" :disabled="readonly" @update:model-value="(v) => setParam(p.key, v)" />
        <ElSelect
          v-else-if="p.type === 'enum' || p.options?.length"
          :model-value="param(p.key) as string"
          clearable
          class="w-120px"
          :disabled="readonly"
          @update:model-value="(v) => setParam(p.key, v)"
        >
          <ElOption v-for="o in p.options ?? []" :key="String(o.value)" :value="o.value" :label="o.label" />
        </ElSelect>
        <ElInputNumber
          v-else-if="p.type === 'int' || p.type === 'decimal'"
          :model-value="(param(p.key) as number | undefined) ?? undefined"
          :min="0"
          :precision="p.type === 'int' ? 0 : 2"
          controls-position="right"
          class="w-100px"
          :placeholder="p.placeholder ?? (p.required ? '必填' : '可空')"
          :disabled="readonly"
          @update:model-value="(v) => setParam(p.key, v)"
        />
        <ElSelect
          v-else-if="p.type === 'string[]'"
          :model-value="(param(p.key) as string[]) ?? []"
          multiple
          filterable
          allow-create
          default-first-option
          collapse-tags
          class="w-180px"
          placeholder="输入后回车"
          :disabled="readonly"
          @update:model-value="(v) => setParam(p.key, v)"
        />
        <ElInput
          v-else
          :model-value="(param(p.key) as string) ?? ''"
          class="w-120px"
          :placeholder="p.placeholder"
          :disabled="readonly"
          @update:model-value="(v) => setParam(p.key, v)"
        />
        <span v-if="p.unit" class="rc-unit">{{ p.unit }}</span>
      </span>
    </template>

    <ElSelect v-model="cond.cmp" class="w-100px" :disabled="readonly || !operand">
      <ElOption v-for="c in cmps" :key="c" :value="c" :label="CMP_LABEL[c]" />
    </ElSelect>

    <template v-if="!noValue && operand">
      <ElSelect
        v-if="valueOptions.length"
        v-model="val"
        :multiple="multiValue || valueType === 'string[]'"
        filterable
        class="w-200px"
        :disabled="readonly"
      >
        <ElOption v-for="o in valueOptions" :key="String(o.value)" :value="o.value" :label="o.label" />
      </ElSelect>
      <ElInputNumber
        v-else-if="valueType === 'int' || valueType === 'decimal'"
        v-model="val"
        :precision="valueType === 'int' ? 0 : 2"
        controls-position="right"
        class="w-130px"
        :disabled="readonly"
      />
      <ElDatePicker v-else-if="valueType === 'date'" v-model="val" type="date" value-format="YYYY-MM-DD" class="w-150px" :disabled="readonly" />
      <ElSelect
        v-else-if="multiValue || valueType === 'string[]'"
        v-model="val"
        multiple
        filterable
        allow-create
        default-first-option
        class="w-220px"
        placeholder="输入后回车"
        :disabled="readonly"
      />
      <ElInput v-else v-model="val" class="w-160px" placeholder="目标值" :disabled="readonly" />
      <span v-if="metric?.unit" class="rc-unit">{{ metric.unit }}</span>
    </template>

    <ElInput v-model="cond.label" class="rc-label" placeholder="企业端显示文字（可空，默认自动生成）" :disabled="readonly" />

    <ElTooltip v-if="allowRefresh && cond.metric" content="求值前强制重算这个指标（不用每日快照）" placement="top">
      <ElCheckbox v-model="cond.refresh" :disabled="readonly">重算</ElCheckbox>
    </ElTooltip>

    <ElButton v-if="!readonly" link type="danger" :icon="Delete" class="rc-del" @click="emit('remove')" />
  </div>
</template>

<style scoped>
.rc {
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  gap: 8px;
  padding: 8px 10px;
  border: 1px solid var(--el-border-color-lighter);
  border-radius: 6px;
  background: var(--el-bg-color);
}

.rc-operand {
  width: 220px;
}

.rc-opt-key {
  float: right;
  margin-left: 12px;
  font-size: 12px;
  color: var(--el-text-color-placeholder);
}

.rc-param {
  display: inline-flex;
  align-items: center;
  gap: 4px;
}

.rc-param__name,
.rc-unit {
  font-size: 12px;
  color: var(--el-text-color-secondary);
}

.rc-label {
  flex: 1;
  min-width: 200px;
}

.rc-del {
  margin-left: auto;
}
</style>
