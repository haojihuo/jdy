<script setup lang="ts">
import { ElButton, ElInput, ElRadioButton, ElRadioGroup } from 'element-plus';
import { FolderAdd, Plus } from '@element-plus/icons-vue';
import RuleCondition from './rule-condition.vue';

/**
 * 条件树编辑器（P2 §2.1：AND/OR 两层）。
 * 根分组下可以放条件或子分组，子分组下只能放条件——再深企业端的进度就讲不清楚了。
 * 门槛配置页、流程「条件判断」节点的每个分支共用这一个组件；后者额外传 variables（表单字段、审核结果等）。
 */
defineOptions({ name: 'PartnerRuleTreeEditor' });

const props = defineProps<{
  tree: Api.PartnerFlow.RuleGroup;
  metrics: Api.PartnerFlow.Metric[];
  variables?: Api.PartnerFlow.FlowVariable[];
  allowRefresh?: boolean;
  readonly?: boolean;
}>();

function isGroup(item: Api.PartnerFlow.RuleItem): item is Api.PartnerFlow.RuleGroup {
  return Array.isArray((item as Api.PartnerFlow.RuleGroup).items);
}

function newCondition(): Api.PartnerFlow.Condition {
  return { cmp: 'gte' };
}

function addCondition(group: Api.PartnerFlow.RuleGroup) {
  group.items.push(newCondition());
}

function addGroup() {
  props.tree.items.push({ logic: props.tree.logic === 'AND' ? 'OR' : 'AND', label: '', items: [newCondition()] });
}

function removeAt(group: Api.PartnerFlow.RuleGroup, idx: number) {
  group.items.splice(idx, 1);
}

const LOGIC_TEXT: Record<Api.PartnerFlow.Logic, string> = { AND: '全部满足', OR: '满足其一' };
</script>

<template>
  <div class="rte">
    <div class="rte-head">
      <ElRadioGroup v-model="tree.logic" size="small" :disabled="readonly">
        <ElRadioButton value="AND">全部满足（AND）</ElRadioButton>
        <ElRadioButton value="OR">满足其一（OR）</ElRadioButton>
      </ElRadioGroup>
      <span class="rte-tip">下面 {{ tree.items.length }} 项{{ LOGIC_TEXT[tree.logic] }}</span>
    </div>

    <div v-if="!tree.items.length" class="rte-empty">还没有条件{{ readonly ? '' : '，点下面的按钮添加' }}。没有条件 = 不设门槛。</div>

    <template v-for="(item, idx) in tree.items" :key="idx">
      <div v-if="isGroup(item)" class="rte-group">
        <div class="rte-group__head">
          <ElRadioGroup v-model="item.logic" size="small" :disabled="readonly">
            <ElRadioButton value="AND">AND</ElRadioButton>
            <ElRadioButton value="OR">OR</ElRadioButton>
          </ElRadioGroup>
          <ElInput v-model="item.label" size="small" class="rte-group__label" placeholder="分组标题，如「搭建能力（满足其一）」" :disabled="readonly" />
          <ElButton v-if="!readonly" link type="danger" size="small" @click="removeAt(tree, idx)">删除分组</ElButton>
        </div>
        <div class="rte-group__body">
          <template v-for="(sub, j) in item.items" :key="j">
            <RuleCondition
              v-if="!isGroup(sub)"
              :cond="sub"
              :metrics="metrics"
              :variables="variables"
              :allow-refresh="allowRefresh"
              :readonly="readonly"
              @remove="removeAt(item, j)"
            />
          </template>
          <ElButton v-if="!readonly" size="small" :icon="Plus" class="rte-add" @click="addCondition(item)">添加条件</ElButton>
        </div>
      </div>
      <RuleCondition
        v-else
        :cond="item"
        :metrics="metrics"
        :variables="variables"
        :allow-refresh="allowRefresh"
        :readonly="readonly"
        @remove="removeAt(tree, idx)"
      />
    </template>

    <div v-if="!readonly" class="rte-actions">
      <ElButton size="small" type="primary" plain :icon="Plus" @click="addCondition(tree)">添加条件</ElButton>
      <ElButton size="small" :icon="FolderAdd" @click="addGroup">添加分组</ElButton>
    </div>
  </div>
</template>

<style scoped>
.rte {
  display: flex;
  flex-direction: column;
  gap: 8px;
}

.rte-head {
  display: flex;
  align-items: center;
  gap: 10px;
}

.rte-tip,
.rte-empty {
  font-size: 12px;
  color: var(--el-text-color-secondary);
}

.rte-empty {
  padding: 14px;
  text-align: center;
  border: 1px dashed var(--el-border-color);
  border-radius: 6px;
}

.rte-group {
  padding: 8px;
  border: 1px solid var(--el-color-primary-light-7);
  border-left: 3px solid var(--el-color-primary);
  border-radius: 6px;
  background: var(--el-color-primary-light-9);
}

.rte-group__head {
  display: flex;
  align-items: center;
  gap: 8px;
  margin-bottom: 8px;
}

.rte-group__label {
  flex: 1;
}

.rte-group__body {
  display: flex;
  flex-direction: column;
  gap: 6px;
}

.rte-add {
  align-self: flex-start;
}

.rte-actions {
  display: flex;
  gap: 8px;
}
</style>
