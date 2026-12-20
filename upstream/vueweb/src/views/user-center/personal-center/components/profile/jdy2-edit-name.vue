<script setup lang="ts">
import { ref } from 'vue';
import { ElButton, ElMessage, ElMessageBox } from 'element-plus';
import { updateMyDisplayName } from '@/service/api/jdy2-account';

/**
 * FD8 修复 F2（E01 P2-2）：个人中心「修改姓名」。改的是本人在当前企业里的姓名（成员列表、顶栏、问候里显示的那个），
 * 后端 PATCH /api/v1/org/me/display-name（1–32 字，不能有尖括号 / 控制字符）。改完刷新页面，顶栏等处一起更新。
 */
defineOptions({ name: 'Jdy2EditName' });

const props = defineProps<{ name: string }>();
const busy = ref(false);

function check(v: string): string | true {
  const s = (v ?? '').trim();
  if (!s) return '请输入姓名';
  if ([...s].length > 32) return '姓名不能超过 32 个字';
  if (/[<>\u0000-\u001f\u007f]/.test(s)) return '姓名不能包含尖括号或控制字符';
  return true;
}

async function edit() {
  const r = await ElMessageBox.prompt('姓名会显示在成员列表、顶栏和审批记录里（只改当前企业）。', '修改姓名', {
    confirmButtonText: '保存',
    cancelButtonText: '取消',
    inputValue: props.name === '企业管理员' ? '' : props.name,
    inputPlaceholder: '请输入你的姓名',
    inputValidator: check,
  }).catch(() => null);
  if (!r) return;
  busy.value = true;
  try {
    await updateMyDisplayName(r.value.trim());
    ElMessage.success('姓名已修改');
    window.setTimeout(() => window.location.reload(), 400);
  } catch (e) {
    ElMessage.error(e instanceof Error && e.message ? e.message : '修改失败，请稍后重试');
  } finally {
    busy.value = false;
  }
}
</script>

<template>
  <ElButton link type="primary" size="small" class="ml-8px" :loading="busy" data-testid="jdy2-edit-name" @click="edit">修改姓名</ElButton>
</template>
