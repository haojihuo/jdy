<script setup lang="ts">
import { ref } from 'vue';
import { ElMessage } from 'element-plus';
import type { AiCompanyMember, AiSystemItem } from '@/service/api/ai-system';
import {
  fetchAiAclCandidates,
  fetchAiSystemAccessMembers,
  replaceAiSystemAccessMembers,
  resolveAiSystemError,
} from '@/service/api/ai-system';
import { type OrgDeptNodeDto, fetchOrgDeptTree } from '@/service/api/org';
import StandardDialog from '@/components/common/standard-dialog.vue';
import MemberTransfer from './member-transfer.vue';

/**
 * 托管系统的渲染态可见成员（左右双栏穿梭 + 左侧部门树形结构）。
 *
 * 决定这套系统发布后在 CUBE 侧栏对哪些员工可见。底层用的是平台既有的
 * system-apps/{id}/access-members（超管看全部，其他人只看被加进名单的），
 * 由 ai-service 代为转发，所以 CUBE 系统设置那边看到的是同一份名单。
 *
 * 可见 ≠ 能用：员工还要落在某张表单的「表单权限」范围里才能打开它。AI 发布时
 * 默认给每张表单配了「全员 · 添加并管理本人数据」，所以只加到这里通常就够了。
 */
defineOptions({ name: 'AiSystemAccessMembersDialog' });

const visible = ref(false);
const loading = ref(false);
const saving = ref(false);

const system = ref<AiSystemItem | null>(null);
const candidates = ref<AiCompanyMember[]>([]);
const deptTree = ref<OrgDeptNodeDto[]>([]);
const selected = ref<number[]>([]);
const transferRef = ref<InstanceType<typeof MemberTransfer> | null>(null);

const emit = defineEmits<{ (e: 'open-permissions', item: AiSystemItem): void }>();

async function open(item: AiSystemItem) {
  if (!item.system_app_id) return;
  system.value = item;
  visible.value = true;
  loading.value = true;
  transferRef.value?.reset();
  try {
    const [members, current, tree] = await Promise.all([
      fetchAiAclCandidates(),
      fetchAiSystemAccessMembers(item.system_app_id),
      fetchOrgDeptTree(false).catch(() => [] as OrgDeptNodeDto[]),
    ]);
    candidates.value = members;
    deptTree.value = tree;
    selected.value = current.map((m) => m.iam_user_id);
  } catch (error) {
    ElMessage.error(resolveAiSystemError(error, '加载可见成员失败'));
    visible.value = false;
  } finally {
    loading.value = false;
  }
}

async function save() {
  if (!system.value?.system_app_id) return;
  saving.value = true;
  try {
    await replaceAiSystemAccessMembers(system.value.system_app_id, selected.value);
    ElMessage.success('可见成员已保存');
    visible.value = false;
  } catch (error) {
    ElMessage.error(resolveAiSystemError(error, '保存失败'));
  } finally {
    saving.value = false;
  }
}

function goPermissions() {
  if (!system.value) return;
  const item = system.value;
  visible.value = false;
  emit('open-permissions', item);
}

defineExpose({ open });
</script>

<template>
  <StandardDialog
    v-model="visible"
    :title="`可见成员 · ${system?.name ?? ''}`"
    width="820px"
    :show-fullscreen="false"
    :close-on-click-modal="false"
  >
    <div v-loading="loading" class="acc">
      <div class="acc__notice">
        右侧已选员工能在 CUBE 侧栏看到这套系统；企业超管不用选，天然可见。
        这份名单与 CUBE 系统设置里的「可访问成员」是同一份。
        每张表单具体能看 / 能改哪些数据，在
        <a class="acc__link" @click="goPermissions">「表单权限」</a>
        里按表单设置（AI 发布时默认「全员 · 添加并管理本人数据」）。
      </div>

      <MemberTransfer
        ref="transferRef"
        v-model="selected"
        :candidates="candidates"
        :dept-tree="deptTree"
        left-title="未授权成员"
        right-title="已授权可见成员"
        empty-right-text="还没有选择可见成员，目前仅企业超管可见"
        empty-right-sub="点击左侧成员或「全选加入」即可快速授权"
      />
    </div>

    <template #footer>
      <ElButton @click="visible = false">取消</ElButton>
      <ElButton type="primary" :loading="saving" @click="save">保存</ElButton>
    </template>
  </StandardDialog>
</template>

<style scoped lang="scss">
.acc {
  display: flex;
  flex-direction: column;
  gap: 14px;

  &__notice {
    padding: 10px 14px;
    border-radius: 8px;
    border: 1px solid #e2e8f6;
    background: #f5f7ff;
    font-size: 13px;
    line-height: 1.55;
    color: #475569;
  }

  &__link {
    color: #4f46e5;
    font-weight: 600;
    cursor: pointer;

    &:hover {
      text-decoration: underline;
    }
  }
}
</style>
