<script setup lang="ts">
import { computed, ref, watch } from 'vue';
import {
  type FormDesignerDisplayFieldItem,
  getFormDesignerDisplayFields,
} from '@/service/api/form-designer';
import { useFlowDesigner } from '../use-flow-designer';
import type { ApproverMode, SourceConfig } from '../types';
import MemberSelect from './member-select.vue';
import Jdy2DownwardSource from './jdy2-downward-source.vue'; // jdy2-r4: downward import

const props = defineProps<{ config: SourceConfig; targetLabel: string }>();

const ctx = useFlowDesigner();

/** 通过 computed 别名读写来源对象，避免直接改 prop（满足 vue/no-mutating-props） */
const cfg = computed(() => props.config);

const modes: { value: ApproverMode; label: string }[] = [
  { value: 'member', label: '指定成员' },
  { value: 'memberField', label: '成员字段' },
  { value: 'initiator', label: '发起人本人' },
  { value: 'deptLeader', label: '上级部门负责人' },
  { value: 'subordinates', label: '发起人的下属' }, // jdy2-r4: downward modes
  { value: 'deptMembers', label: '指定部门' },
];

/** 成员字段：调取表单中成员单选/多选字段 */
const MEMBER_FIELD_TYPES = new Set(['member_picker', 'member_multi']);
const memberFields = ref<FormDesignerDisplayFieldItem[]>([]);
const loadingMembers = ref(false);
const membersError = ref('');
let memberFieldsLoaded = false;

async function loadMemberFields(): Promise<void> {
  if (memberFieldsLoaded) return;
  const systemId = ctx.flow.systemAppId;
  const columnId = ctx.flow.columnId;
  if (!systemId || !columnId) {
    membersError.value = '缺少栏目信息，无法加载成员字段';
    return;
  }
  loadingMembers.value = true;
  membersError.value = '';
  try {
    const res = await getFormDesignerDisplayFields({ system_id: systemId, column_id: columnId });
    memberFields.value = (res.items || []).filter(
      (it) => it.selectable && MEMBER_FIELD_TYPES.has(it.type),
    );
    memberFieldsLoaded = true;
  } catch (e) {
    membersError.value = e instanceof Error ? e.message : '加载成员字段失败';
  } finally {
    loadingMembers.value = false;
  }
}

function onSelectMemberField(id: string): void {
  const f = memberFields.value.find((x) => x.field_id === id);
  cfg.value.memberFieldId = id;
  cfg.value.memberFieldLabel = f?.display_path ?? '';
  // 成员多选可能产生多人；成员单选仅一人
  cfg.value.memberFieldMulti = f?.type === 'member_multi';
}

// 切换到「成员字段」时按需加载（初次即命中也加载）
watch(
  () => cfg.value.mode,
  (m) => {
    if (m === 'memberField') loadMemberFields();
  },
  { immediate: true },
);
</script>

<template>
  <div class="form-item">
    <label>{{ targetLabel }}来源</label>
    <ElRadioGroup v-model="cfg.mode">
      <ElRadio v-for="m in modes" :key="m.value" :data-ai="`approval.source.${targetLabel}.${m.value}`" :value="m.value">{{ m.label }}</ElRadio>
    </ElRadioGroup>
  </div>

  <div v-if="cfg.mode === 'member'" class="form-item">
    <label>选择{{ targetLabel }}</label>
    <MemberSelect v-model="cfg.members" :placeholder="`未选择${targetLabel}`" />
  </div>

  <div v-else-if="cfg.mode === 'memberField'" class="form-item" data-ai="approval.member-field">
    <label>成员字段</label>
    <ElSelect
      :model-value="cfg.memberFieldId"
      :loading="loadingMembers"
      filterable
      clearable
      placeholder="选择成员字段"
      class="w-full"
      @update:model-value="onSelectMemberField"
    >
      <ElOption
        v-for="f in memberFields"
        :key="f.field_id"
        :data-ai-option="f.field_id"
        :label="f.display_path"
        :value="f.field_id"
      />
    </ElSelect>
    <p v-if="membersError" class="form-hint form-hint--error">{{ membersError }}</p>
    <p v-else-if="!loadingMembers && !memberFields.length" class="form-hint">
      当前表单没有成员字段（成员单选 / 成员多选）
    </p>
    <p v-else class="form-hint">提交表单后，取该成员字段所选人员作为当前节点处理对象。</p>
  </div>

  <div v-else-if="cfg.mode === 'deptLeader'" class="form-item" data-ai="approval.dept-level">
    <label>部门层级</label>
    <ElSelect v-model="cfg.deptLeaderLevel" class="w-full">
      <ElOption
        v-for="n in 10"
        :key="n"
        :data-ai-option="n"
        :label="n === 1 ? '1 级（发起人所在部门）' : `${n} 级`"
        :value="n"
      />
    </ElSelect>
    <p class="form-hint">
      从发起人所在部门向上取第
      {{ cfg.deptLeaderLevel }} 级部门的负责人；组织层级不够深时取最顶层部门。
    </p>
    <p class="form-hint">
      负责人在「组织权限 /
      内部组织」中按部门设置，一个部门可以有多个负责人，多人时按上面的审批方式处理。
    </p>
  </div>
  <!-- jdy2-r4: downward block -->
  <Jdy2DownwardSource
    v-else-if="cfg.mode === 'subordinates' || cfg.mode === 'deptMembers'"
    :config="cfg"
    :target-label="targetLabel"
  />
</template>

<style scoped lang="scss">
.form-item {
  display: flex;
  flex-direction: column;
  gap: 8px;

  > label {
    font-size: 13px;
    font-weight: 600;
    color: var(--el-text-color-primary);
  }
}

.member-tags {
  display: flex;
  flex-wrap: wrap;
  gap: 8px;
}

.member-empty {
  font-size: 13px;
  color: var(--el-text-color-secondary);
}

.form-hint {
  margin: 0;
  font-size: 12px;
  line-height: 1.6;
  color: var(--el-text-color-secondary);

  &--error {
    color: var(--el-color-danger);
  }
}

.w-full {
  width: 100%;
}
</style>
