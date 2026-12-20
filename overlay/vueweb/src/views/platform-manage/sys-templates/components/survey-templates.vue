<script setup lang="ts">
import { onMounted, ref } from 'vue';
import { ElAlert, ElButton, ElDialog, ElEmpty, ElForm, ElFormItem, ElInput, ElMessage, ElTable, ElTableColumn, ElTag } from 'element-plus';
import {
  type SurveyPlatformTemplate,
  fetchSurveyPlatformTemplates,
  pageAdminErrorMessage,
  setSurveyTemplatePlatform,
  updateSurveyPlatformTemplate,
} from '@/service/api/page-admin';
import L2ConfirmDialog from '../../sys-custom-page/components/l2-confirm-dialog.vue';

/**
 * 平台后台 X5（A4 C10）：问卷平台模板。
 * 平台企业的人在「问卷管理」里照常把问卷「另存为模板」→ 这里「发布为平台模板」（L2）→ 所有企业「从模板创建」里都能用（只读）。
 * 内置模板（种子数据）本来就对所有企业开放，只列出来看。
 */
defineOptions({ name: 'SysSurveyTemplates' });

const items = ref<SurveyPlatformTemplate[]>([]);
const loading = ref(false);
const error = ref('');

const editVisible = ref(false);
const editing = ref<SurveyPlatformTemplate | null>(null);
const editForm = ref({ name: '', category: '', description: '' });
const saving = ref(false);

const l2Visible = ref(false);
const l2Saving = ref(false);
const l2Target = ref<{ t: SurveyPlatformTemplate; publish: boolean } | null>(null);

async function load() {
  loading.value = true;
  error.value = '';
  try {
    items.value = await fetchSurveyPlatformTemplates();
  } catch (e) {
    error.value = pageAdminErrorMessage(e, '加载失败');
  } finally {
    loading.value = false;
  }
}

function openEdit(t: SurveyPlatformTemplate) {
  editing.value = t;
  editForm.value = { name: t.name, category: t.category, description: t.description ?? '' };
  editVisible.value = true;
}

async function saveEdit() {
  if (!editing.value) return;
  if (!editForm.value.name.trim()) {
    ElMessage.warning('请填名称');
    return;
  }
  saving.value = true;
  try {
    await updateSurveyPlatformTemplate(editing.value.id, {
      name: editForm.value.name.trim(),
      category: editForm.value.category.trim(),
      description: editForm.value.description.trim() || null,
    });
    editVisible.value = false;
    ElMessage.success('已保存');
    await load();
  } catch (e) {
    ElMessage.error(pageAdminErrorMessage(e));
  } finally {
    saving.value = false;
  }
}

function askPublish(t: SurveyPlatformTemplate, publish: boolean) {
  l2Target.value = { t, publish };
  l2Visible.value = true;
}

async function doPublish(reason: string) {
  const target = l2Target.value;
  if (!target) return;
  l2Saving.value = true;
  try {
    await setSurveyTemplatePlatform(target.t.id, target.publish, { confirm: true, reason });
    l2Visible.value = false;
    ElMessage.success(target.publish ? '已发布为平台模板' : '已下架');
    await load();
  } catch (e) {
    ElMessage.error(pageAdminErrorMessage(e));
  } finally {
    l2Saving.value = false;
  }
}

onMounted(load);
</script>

<template>
  <div>
    <div class="mb-3 flex flex-wrap items-center justify-between gap-2">
      <div class="text-12px text-[var(--el-text-color-secondary)]">
        要发布的模板，先在平台企业的「问卷管理」里把问卷「另存为模板」，再回到这里发布。发布后各企业只能用、不能改删；下架不影响已建的问卷。
      </div>
      <ElButton :loading="loading" @click="load">刷新</ElButton>
    </div>
    <ElAlert v-if="error" type="error" :title="error" :closable="false" class="mb-3" />
    <ElTable v-if="items.length" :data="items" size="small" border>
      <ElTableColumn prop="name" label="名称" min-width="180" />
      <ElTableColumn prop="category" label="分类" width="100" />
      <ElTableColumn label="类型" width="120">
        <template #default="{ row }">
          <ElTag v-if="row.builtin" size="small" type="info">内置</ElTag>
          <ElTag v-else-if="row.is_platform" size="small" type="success">平台模板</ElTag>
          <ElTag v-else size="small">平台企业模板</ElTag>
        </template>
      </ElTableColumn>
      <ElTableColumn prop="question_count" label="题数" width="70" />
      <ElTableColumn prop="use_count" label="被使用" width="80" />
      <ElTableColumn label="发布时间" width="170">
        <template #default="{ row }">{{ row.is_platform ? row.published_at : '' }}</template>
      </ElTableColumn>
      <ElTableColumn label="操作" width="200" fixed="right">
        <template #default="{ row }">
          <template v-if="!row.builtin">
            <ElButton text size="small" @click="openEdit(row)">编辑</ElButton>
            <ElButton v-if="!row.is_platform" text size="small" type="primary" @click="askPublish(row, true)">发布为平台模板</ElButton>
            <ElButton v-else text size="small" type="warning" @click="askPublish(row, false)">下架</ElButton>
          </template>
          <span v-else class="text-12px text-[var(--el-text-color-secondary)]">对所有企业开放</span>
        </template>
      </ElTableColumn>
    </ElTable>
    <ElEmpty v-else-if="!loading && !error" description="没有问卷模板" />

    <ElDialog v-model="editVisible" title="编辑问卷模板" width="480px" append-to-body>
      <ElForm label-width="64px">
        <ElFormItem label="名称" required><ElInput v-model="editForm.name" maxlength="200" /></ElFormItem>
        <ElFormItem label="分类"><ElInput v-model="editForm.category" maxlength="40" /></ElFormItem>
        <ElFormItem label="说明"><ElInput v-model="editForm.description" type="textarea" :rows="3" maxlength="500" /></ElFormItem>
      </ElForm>
      <template #footer>
        <ElButton @click="editVisible = false">取消</ElButton>
        <ElButton type="primary" :loading="saving" @click="saveEdit">保存</ElButton>
      </template>
    </ElDialog>

    <L2ConfirmDialog
      v-model="l2Visible"
      :title="l2Target?.publish ? '发布为平台模板' : '下架平台模板'"
      :lines="l2Target ? [`模板：${l2Target.t.name}（${l2Target.t.question_count} 题）`, l2Target.publish ? '发布后所有企业都能用它建问卷' : '下架后企业看不到，已建的问卷不受影响'] : []"
      :confirm-text="l2Target?.publish ? '发布' : '下架'"
      :danger="!l2Target?.publish"
      :loading="l2Saving"
      @confirm="doPublish"
    />
  </div>
</template>
