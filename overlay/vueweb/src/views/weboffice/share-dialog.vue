<script setup lang="ts">
import { ref, watch } from 'vue';
import { ElButton, ElDialog, ElEmpty, ElMessage, ElOption, ElSelect } from 'element-plus';
import { MemberPickerCancelledError, openMemberPicker } from '@/features/member-picker';
import {
  type WebOfficeGrant,
  fetchWebOfficeGrants,
  removeWebOfficeGrant,
  saveWebOfficeGrants,
} from '@/service/api/weboffice';

/** 在线文档分享名单：默认只有创建人和企业超级管理员能看，其他人在这里加 */
defineOptions({ name: 'WebOfficeShareDialog' });

const props = defineProps<{ fileId: string }>();
const visible = defineModel<boolean>({ required: true });

const grants = ref<WebOfficeGrant[]>([]);
const busy = ref(false);

async function run(job: () => Promise<WebOfficeGrant[]>, done = '') {
  busy.value = true;
  try {
    grants.value = await job();
    if (done) ElMessage.success(done);
  } catch (e: any) {
    ElMessage.error(e?.response?.data?.message || e?.message || '操作失败');
  } finally {
    busy.value = false;
  }
}

watch(visible, (open) => {
  if (open) run(() => fetchWebOfficeGrants(props.fileId));
});

async function add() {
  let picked: { id: number; name: string }[];
  try {
    const result = await openMemberPicker({ title: '选择要分享的成员', blockFrozenSelection: true });
    picked = result.members
      .filter((m) => m.platformUserId)
      .map((m) => ({ id: Number(m.platformUserId), name: m.name }));
  } catch (e) {
    if (!(e instanceof MemberPickerCancelledError)) ElMessage.error('成员列表打不开，请稍后再试');
    return;
  }
  if (picked.length) await run(() => saveWebOfficeGrants(props.fileId, picked, false), '已分享，对方可以查看');
}

function change(g: WebOfficeGrant, canEdit: boolean) {
  run(
    () => saveWebOfficeGrants(props.fileId, [{ id: g.user_id, name: g.user_name }], canEdit),
    canEdit ? '已改为可以编辑' : '已改为只能查看',
  );
}

function remove(g: WebOfficeGrant) {
  run(() => removeWebOfficeGrant(props.fileId, g.user_id), '已取消分享');
}
</script>

<template>
  <ElDialog v-model="visible" title="分享文档" width="480px" append-to-body>
    <div v-loading="busy" class="share">
      <ElEmpty v-if="!grants.length" :image-size="60" description="还没有分享给其他人" />
      <div v-for="g in grants" :key="g.user_id" class="share__row">
        <span class="share__name">{{ g.user_name || `成员 ${g.user_id}` }}</span>
        <ElSelect
          :model-value="g.can_edit"
          size="small"
          class="share__level"
          @update:model-value="(v: boolean) => change(g, v)"
        >
          <ElOption label="只能查看" :value="false" />
          <ElOption label="可以编辑" :value="true" />
        </ElSelect>
        <ElButton size="small" link type="danger" @click="remove(g)">取消分享</ElButton>
      </div>
    </div>
    <template #footer>
      <ElButton @click="visible = false">关闭</ElButton>
      <ElButton type="primary" :disabled="busy" @click="add">添加成员</ElButton>
    </template>
  </ElDialog>
</template>

<style scoped lang="scss">
.share {
  min-height: 80px;
  max-height: 50vh;
  overflow-y: auto;
}

.share__row {
  display: flex;
  align-items: center;
  gap: 12px;
  padding: 8px 0;
}

.share__name {
  flex: 1;
  min-width: 0;
  overflow: hidden;
  text-overflow: ellipsis;
  white-space: nowrap;
}

.share__level {
  width: 110px;
}
</style>
