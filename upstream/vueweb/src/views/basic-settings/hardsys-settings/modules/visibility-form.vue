<script setup lang="ts">
import { onMounted, reactive, ref, watch } from 'vue';
import { ElButton, ElCheckbox, ElCheckboxGroup, ElForm, ElFormItem, ElMessage, ElOption, ElSelect, ElSwitch, ElTreeSelect } from 'element-plus';
import {
  type HsDept,
  type HsLevel,
  type HsMember,
  type HsSystem,
  fetchHsDepts,
  fetchHsMembers,
  hsErrorMessage,
  putHsVisibility,
} from '@/service/api/hardsys';

/** 谁能在左侧栏看到并打开这套系统：全员 / 按身份 / 按部门 / 指定成员，命中任一即可见；企业超管永远可见。 */
const props = defineProps<{ system: HsSystem }>();
const emit = defineEmits<{ (e: 'saved'): void }>();

const form = reactive<{ all: boolean; levels: HsLevel[]; dept_ids: number[]; user_ids: number[] }>({
  all: false,
  levels: [],
  dept_ids: [],
  user_ids: [],
});

watch(
  () => props.system.visibility,
  (v) => {
    form.all = v.all;
    form.levels = [...v.levels];
    form.dept_ids = [...v.dept_ids];
    form.user_ids = [...v.user_ids];
  },
  { immediate: true },
);

const depts = ref<HsDept[]>([]);
const members = ref<HsMember[]>([]);
const memberLoading = ref(false);
const saving = ref(false);

onMounted(async () => {
  try {
    depts.value = (await fetchHsDepts()).items;
  } catch {
    depts.value = [];
  }
  await searchMembers('');
});

async function searchMembers(keyword: string) {
  memberLoading.value = true;
  try {
    const list = (await fetchHsMembers(keyword || undefined)).items;
    // 已选中的人不在搜索结果里时补上，保证回显
    const have = new Set(list.map((m) => m.user_id));
    members.value = [...members.value.filter((m) => form.user_ids.includes(m.user_id) && !have.has(m.user_id)), ...list];
  } catch {
    // 平台不可达时保留现有选项
  } finally {
    memberLoading.value = false;
  }
}

async function save() {
  saving.value = true;
  try {
    await putHsVisibility(props.system.id, {
      all: form.all,
      levels: form.levels,
      dept_ids: form.dept_ids,
      user_ids: form.user_ids,
    });
    ElMessage.success('已保存，成员刷新页面后生效');
    emit('saved');
  } catch (err) {
    ElMessage.error(hsErrorMessage(err, '保存失败'));
  } finally {
    saving.value = false;
  }
}
</script>

<template>
  <ElForm label-width="90px">
    <ElFormItem label="全员可见">
      <ElSwitch v-model="form.all" />
      <span class="ml-12px text-12px text-#909399">打开后下面三项不再生效</span>
    </ElFormItem>
    <template v-if="!form.all">
      <ElFormItem label="按身份">
        <ElCheckboxGroup v-model="form.levels">
          <ElCheckbox value="super_admin">超级管理员</ElCheckbox>
          <ElCheckbox value="admin">管理员</ElCheckbox>
          <ElCheckbox value="employee">普通员工</ElCheckbox>
        </ElCheckboxGroup>
      </ElFormItem>
      <ElFormItem label="按部门">
        <ElTreeSelect
          v-model="form.dept_ids"
          :data="depts"
          :props="{ label: 'name', children: 'children' }"
          node-key="id"
          value-key="id"
          multiple
          show-checkbox
          check-strictly
          collapse-tags
          collapse-tags-tooltip
          filterable
          clearable
          placeholder="选择部门（成员所在任一部门命中即可见）"
          style="width: 100%"
        />
      </ElFormItem>
      <ElFormItem label="指定成员">
        <ElSelect
          v-model="form.user_ids"
          multiple
          filterable
          remote
          reserve-keyword
          :remote-method="searchMembers"
          :loading="memberLoading"
          collapse-tags
          collapse-tags-tooltip
          clearable
          placeholder="输入姓名搜索"
          style="width: 100%"
        >
          <ElOption v-for="m in members" :key="m.user_id" :label="m.display_name || `#${m.user_id}`" :value="m.user_id">
            <span>{{ m.display_name || `#${m.user_id}` }}</span>
            <span v-if="m.primary_dept_name" class="ml-8px text-12px text-#909399">{{ m.primary_dept_name }}</span>
          </ElOption>
        </ElSelect>
      </ElFormItem>
    </template>
    <ElFormItem>
      <ElButton type="primary" :loading="saving" @click="save">保存</ElButton>
    </ElFormItem>
  </ElForm>
</template>
