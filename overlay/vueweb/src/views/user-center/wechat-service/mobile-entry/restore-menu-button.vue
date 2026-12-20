<script setup lang="ts">
import { ElMessage, ElMessageBox } from 'element-plus';
import { type WeixinBindDto, restoreBindMenu } from '@/service/api/weixin-bind';
import { useBindAction } from './bind-flow';

defineOptions({ name: 'RestoreMenuButton' });

const props = defineProps<{ refresh: () => Promise<void> }>();
const emit = defineEmits<{ update: [WeixinBindDto] }>();
const { busy, problem, run } = useBindAction(props.refresh);

async function restore() {
  if (busy.value) return;
  try {
    await ElMessageBox.confirm(
      '公众号底部会换回绑定之前的菜单，现在这套菜单会消失。以后想用，可以再发布一次。',
      '恢复原来的菜单？',
      { confirmButtonText: '恢复旧菜单', cancelButtonText: '取消', type: 'warning' },
    );
  } catch {
    return;
  }
  let skipped: string[] = [];
  const ok = await run(async () => {
    const result = await restoreBindMenu();
    skipped = result.skipped;
    emit('update', result.bind);
  });
  if (ok && skipped.length) {
    ElMessageBox.alert(
      `旧菜单已经恢复，但“${skipped.join('”“')}”微信不让自动恢复。请打开微信公众平台，在“自定义菜单”里自己加上。`,
      '还有几项要手动加',
      { confirmButtonText: '知道了' },
    ).catch(() => undefined);
  } else if (ok) ElMessage.success('已经换回原来的菜单，微信里几分钟后生效');
  else if (problem.value) {
    ElMessageBox.alert(problem.value.action, problem.value.message, {
      confirmButtonText: '知道了',
      type: 'error',
    }).catch(() => undefined);
  }
}
</script>

<template>
  <ElButton :loading="busy" data-test="menu-restore" @click="restore">恢复旧菜单</ElButton>
</template>
