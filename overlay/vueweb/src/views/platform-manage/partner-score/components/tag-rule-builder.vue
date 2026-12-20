<script setup lang="ts">
import { ElButton, ElInput, ElOption, ElRadioButton, ElRadioGroup, ElSelect } from 'element-plus';
import type { TagCond, TagRule } from '@/service/api/partner-score';

/**
 * 标签规则的条件构造器（P4 §3.3）：两层 AND/OR，字段只能选快照里有的指标，不让写代码。
 * 外层条件可以是单条比较，也可以是一个子组（子组里只有单条比较）。
 */
defineOptions({ name: 'PartnerTagRuleBuilder' });

const rule = defineModel<TagRule>({ required: true });

interface FieldOption {
  value: string;
  label: string;
}

const FIELDS: FieldOption[] = [
  { value: 'total', label: '总分' },
  { value: 'band', label: '分档（S/A/B/C/D）' },
  { value: 'base', label: '维度基础分' },
  { value: 'dims.D1', label: '维度 D1 响应' },
  { value: 'dims.D2', label: '维度 D2 服务交付' },
  { value: 'dims.D3', label: '维度 D3 客户满意' },
  { value: 'dims.D4', label: '维度 D4 活跃与平台使用' },
  { value: 'dims.D5', label: '维度 D5 合规与信用' },
  { value: 'dims.D6', label: '维度 D6 生态贡献' },
  { value: 'dims.D7', label: '维度 D7 资历' },
  { value: 'ind.r1', label: '指标 r1 按时答复率（归一分）' },
  { value: 'ind.r3', label: '指标 r3 对话首响（归一分）' },
  { value: 'ind.s1', label: '指标 s1 委托按时完成（归一分）' },
  { value: 'ind.s4', label: '指标 s4 交付后使用度（归一分）' },
  { value: 'ind_raw.r2', label: '原始值 r2 答复时长中位数（分钟）' },
  { value: 'counts.effective_clients', label: '有效服务客户数' },
  { value: 'counts.reviews', label: '有效评价数' },
  { value: 'counts.complaints_upheld_90d', label: '近 90 天成立投诉数' },
  { value: 'counts.complaints_general_365d', label: '近 365 天一般以上投诉/违规数' },
  { value: 'days_since_active', label: '入驻天数' },
  { value: 'plan_code', label: '套餐代码' },
  { value: 'role_code', label: '角色代码' },
  { value: 'stars', label: '贝叶斯星级' },
];
const CMPS: TagCond['cmp'][] = ['>=', '>', '<=', '<', '=', '!=', 'in'];

function isGroup(c: TagRule['conds'][number]): c is { op: 'AND' | 'OR'; conds: TagCond[] } {
  return Array.isArray((c as { conds?: unknown }).conds);
}

function newCond(): TagCond {
  return { field: 'total', cmp: '>=', value: 80 };
}

function valueText(c: TagCond): string {
  return Array.isArray(c.value) ? c.value.join(',') : String(c.value ?? '');
}

/** 数字字段转成数字，in 用逗号分隔成数组，其余保留字符串 */
function setValue(c: TagCond, v: string) {
  if (c.cmp === 'in') {
    c.value = v
      .split(',')
      .map((x) => x.trim())
      .filter(Boolean);
    return;
  }
  const n = Number(v);
  c.value = v.trim() !== '' && Number.isFinite(n) ? n : v;
}
</script>

<template>
  <div class="rule-builder">
    <div class="row">
      满足以下
      <ElRadioGroup v-model="rule.op" size="small">
        <ElRadioButton value="AND">全部</ElRadioButton>
        <ElRadioButton value="OR">任一</ElRadioButton>
      </ElRadioGroup>
      条件
    </div>
    <div v-for="(c, i) in rule.conds" :key="i" class="item">
      <template v-if="isGroup(c)">
        <div class="group">
          <div class="row">
            子组：
            <ElRadioGroup v-model="c.op" size="small">
              <ElRadioButton value="AND">全部</ElRadioButton>
              <ElRadioButton value="OR">任一</ElRadioButton>
            </ElRadioGroup>
            <ElButton link type="danger" size="small" @click="rule.conds.splice(i, 1)">删除子组</ElButton>
          </div>
          <div v-for="(sc, j) in c.conds" :key="j" class="row">
            <ElSelect v-model="sc.field" size="small" style="width: 240px" filterable allow-create>
              <ElOption v-for="f in FIELDS" :key="f.value" :label="f.label" :value="f.value" />
            </ElSelect>
            <ElSelect v-model="sc.cmp" size="small" style="width: 80px">
              <ElOption v-for="o in CMPS" :key="o" :label="o" :value="o" />
            </ElSelect>
            <ElInput :model-value="valueText(sc)" size="small" style="width: 160px" @update:model-value="(v: string) => setValue(sc, v)" />
            <ElButton link type="danger" size="small" @click="c.conds.splice(j, 1)">删除</ElButton>
          </div>
          <ElButton link type="primary" size="small" @click="c.conds.push(newCond())">+ 条件</ElButton>
        </div>
      </template>
      <div v-else class="row">
        <ElSelect v-model="c.field" size="small" style="width: 240px" filterable allow-create>
          <ElOption v-for="f in FIELDS" :key="f.value" :label="f.label" :value="f.value" />
        </ElSelect>
        <ElSelect v-model="c.cmp" size="small" style="width: 80px">
          <ElOption v-for="o in CMPS" :key="o" :label="o" :value="o" />
        </ElSelect>
        <ElInput :model-value="valueText(c)" size="small" style="width: 160px" @update:model-value="(v: string) => setValue(c, v)" />
        <ElButton link type="danger" size="small" @click="rule.conds.splice(i, 1)">删除</ElButton>
      </div>
    </div>
    <div class="row">
      <ElButton size="small" @click="rule.conds.push(newCond())">+ 条件</ElButton>
      <ElButton size="small" @click="rule.conds.push({ op: 'AND', conds: [newCond()] })">+ 子组</ElButton>
      <span class="muted">提示：「in」的值用逗号分隔；ind.* 和 dims.* 是 0–100 的归一分</span>
    </div>
  </div>
</template>

<style scoped lang="scss">
.rule-builder {
  display: flex;
  flex-direction: column;
  gap: 6px;
  width: 100%;
}
.row {
  display: flex;
  align-items: center;
  gap: 6px;
  flex-wrap: wrap;
}
.group {
  padding: 8px;
  border: 1px dashed var(--el-border-color);
  border-radius: 6px;
  display: flex;
  flex-direction: column;
  gap: 6px;
}
.muted {
  color: var(--el-text-color-secondary);
  font-size: 12px;
}
</style>
