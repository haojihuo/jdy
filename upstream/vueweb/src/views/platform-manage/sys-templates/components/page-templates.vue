<script setup lang="ts">
import { computed, onMounted, ref } from 'vue';
import {
  ElAlert,
  ElButton,
  ElDialog,
  ElEmpty,
  ElForm,
  ElFormItem,
  ElInput,
  ElInputNumber,
  ElMessage,
  ElMessageBox,
  ElOption,
  ElSelect,
  ElTable,
  ElTableColumn,
  ElTag,
} from 'element-plus';
import {
  type PageTemplate,
  type PageTemplateSourcePage,
  createPageTemplate,
  deletePageTemplate,
  fetchPageTemplate,
  fetchPageTemplateSources,
  fetchPageTemplates,
  pageAdminErrorMessage,
  setPageTemplatePublished,
  updatePageTemplate,
} from '@/service/api/page-admin';
import L2ConfirmDialog from '../../sys-custom-page/components/l2-confirm-dialog.vue';
import { TEMPLATE_STATUS_TEXT, bytesText } from '../../sys-custom-page/components/page-admin-view';

/**
 * 平台后台 X5（A4 C10）：自定义页面的平台示例页。
 * 平台企业里先在工作台把页面做好（编译通过），这里挑一版存成模板（快照）→ 发布（L2）→ 各企业工作台「从平台模板创建」一键复制。
 * 下架后企业看不到，已经复制走的不受影响；发布中的不能删。
 */
defineOptions({ name: 'SysPageTemplates' });

const items = ref<PageTemplate[]>([]);
const loading = ref(false);
const error = ref('');

const sources = ref<PageTemplateSourcePage[]>([]);
const createVisible = ref(false);
const creating = ref(false);
const form = ref({ page_id: 0 as number, version_id: 0 as number, name: '', category: '', description: '', sort: 0 });
const editing = ref<PageTemplate | null>(null);

const viewVisible = ref(false);
const viewing = ref<PageTemplate | null>(null);

const l2Visible = ref(false);
const l2Saving = ref(false);
const l2Target = ref<{ t: PageTemplate; publish: boolean } | null>(null);

const sourceVersions = computed(() => sources.value.find((p) => p.id === form.value.page_id)?.versions ?? []);

async function load() {
  loading.value = true;
  error.value = '';
  try {
    items.value = await fetchPageTemplates();
  } catch (e) {
    error.value = pageAdminErrorMessage(e, '加载失败');
  } finally {
    loading.value = false;
  }
}

async function openCreate() {
  editing.value = null;
  form.value = { page_id: 0, version_id: 0, name: '', category: '', description: '', sort: 0 };
  createVisible.value = true;
  try {
    sources.value = await fetchPageTemplateSources();
  } catch (e) {
    ElMessage.error(pageAdminErrorMessage(e, '平台企业的页面没有取到'));
  }
}

function openEdit(t: PageTemplate) {
  editing.value = t;
  form.value = { page_id: t.source_page_id, version_id: t.source_version_id, name: t.name, category: t.category, description: t.description ?? '', sort: t.sort };
  createVisible.value = true;
}

function pickPage(id: number) {
  const page = sources.value.find((p) => p.id === id);
  form.value.version_id = page?.versions[0]?.id ?? 0;
  if (!form.value.name && page) form.value.name = page.name;
}

async function submitForm() {
  if (!form.value.name.trim()) {
    ElMessage.warning('请填模板名称');
    return;
  }
  creating.value = true;
  try {
    const meta = { name: form.value.name.trim(), category: form.value.category.trim(), description: form.value.description.trim(), sort: form.value.sort };
    if (editing.value) {
      await updatePageTemplate(editing.value.id, meta);
      ElMessage.success('已保存');
    } else {
      if (!form.value.page_id || !form.value.version_id) {
        ElMessage.warning('请选择页面和版本');
        return;
      }
      await createPageTemplate({ page_id: form.value.page_id, version_id: form.value.version_id, ...meta });
      ElMessage.success('已存成模板（草稿），发布后企业才能看到');
    }
    createVisible.value = false;
    await load();
  } catch (e) {
    ElMessage.error(pageAdminErrorMessage(e));
  } finally {
    creating.value = false;
  }
}

async function view(t: PageTemplate) {
  try {
    viewing.value = await fetchPageTemplate(t.id);
    viewVisible.value = true;
  } catch (e) {
    ElMessage.error(pageAdminErrorMessage(e));
  }
}

function askPublish(t: PageTemplate, publish: boolean) {
  l2Target.value = { t, publish };
  l2Visible.value = true;
}

async function doPublish(reason: string) {
  const target = l2Target.value;
  if (!target) return;
  l2Saving.value = true;
  try {
    await setPageTemplatePublished(target.t.id, target.publish, { confirm: true, reason });
    l2Visible.value = false;
    ElMessage.success(target.publish ? '已发布，各企业工作台里可以用了' : '已下架');
    await load();
  } catch (e) {
    ElMessage.error(pageAdminErrorMessage(e));
  } finally {
    l2Saving.value = false;
  }
}

async function remove(t: PageTemplate) {
  try {
    await ElMessageBox.confirm(`删除模板「${t.name}」？已经复制到企业的页面不受影响。`, '删除模板', { type: 'warning', confirmButtonText: '删除', cancelButtonText: '取消' });
  } catch {
    return;
  }
  try {
    await deletePageTemplate(t.id);
    ElMessage.success('已删除');
    await load();
  } catch (e) {
    ElMessage.error(pageAdminErrorMessage(e));
  }
}

onMounted(load);
</script>

<template>
  <div>
    <div class="mb-3 flex flex-wrap items-center justify-between gap-2">
      <div class="text-12px text-[var(--el-text-color-secondary)]">
        先在平台企业的工作台里做好页面（编译通过），再存成模板。模板读的数据源是平台企业的，企业复制后要换成自己的表单 / 数据流（工作台会提示）。
      </div>
      <div class="flex gap-2">
        <ElButton type="primary" @click="openCreate">从平台页面存模板</ElButton>
        <ElButton :loading="loading" @click="load">刷新</ElButton>
      </div>
    </div>
    <ElAlert v-if="error" type="error" :title="error" :closable="false" class="mb-3" />

    <ElTable v-if="items.length" :data="items" size="small" border>
      <ElTableColumn prop="name" label="名称" min-width="160" />
      <ElTableColumn prop="category" label="分类" width="100" />
      <ElTableColumn label="状态" width="90">
        <template #default="{ row }">
          <ElTag :type="TEMPLATE_STATUS_TEXT[row.status]?.type ?? 'info'" size="small">{{ TEMPLATE_STATUS_TEXT[row.status]?.label ?? row.status }}</ElTag>
        </template>
      </ElTableColumn>
      <ElTableColumn label="数据源" min-width="140">
        <template #default="{ row }">
          <span v-if="!row.sources.length" class="text-[var(--el-text-color-secondary)]">无（纯展示）</span>
          <span v-else>{{ row.sources.map((s: { name: string; kind: string }) => `${s.name}（${s.kind === 'flow' ? '数据流' : '表单'}）`).join('、') }}</span>
        </template>
      </ElTableColumn>
      <ElTableColumn label="大小" width="90">
        <template #default="{ row }">{{ bytesText(row.source_bytes) }}</template>
      </ElTableColumn>
      <ElTableColumn prop="use_count" label="被复制" width="80" />
      <ElTableColumn prop="sort" label="排序" width="70" />
      <ElTableColumn label="操作" width="260" fixed="right">
        <template #default="{ row }">
          <ElButton text size="small" @click="view(row)">查看</ElButton>
          <ElButton text size="small" @click="openEdit(row)">编辑</ElButton>
          <ElButton v-if="row.status !== 'published'" text size="small" type="primary" @click="askPublish(row, true)">发布</ElButton>
          <ElButton v-else text size="small" type="warning" @click="askPublish(row, false)">下架</ElButton>
          <ElButton v-if="row.status !== 'published'" text size="small" type="danger" @click="remove(row)">删除</ElButton>
        </template>
      </ElTableColumn>
    </ElTable>
    <ElEmpty v-else-if="!loading && !error" description="还没有页面模板" />

    <ElDialog v-model="createVisible" :title="editing ? '编辑模板' : '从平台页面存模板'" width="560px" append-to-body>
      <ElForm label-width="88px">
        <template v-if="!editing">
          <ElFormItem label="页面" required>
            <ElSelect v-model="form.page_id" filterable placeholder="平台企业里编译通过的页面" class="w-full" @change="pickPage">
              <ElOption v-for="p in sources" :key="p.id" :label="`${p.name}（系统 ${p.system_id} · 栏目 ${p.column_id}）`" :value="p.id" />
            </ElSelect>
          </ElFormItem>
          <ElFormItem label="版本" required>
            <ElSelect v-model="form.version_id" placeholder="选一版" class="w-full">
              <ElOption
                v-for="v in sourceVersions"
                :key="v.id"
                :label="`第 ${v.version_no} 版${v.is_published ? '（线上）' : ''}${v.note ? ' · ' + v.note : ''}`"
                :value="v.id"
              />
            </ElSelect>
          </ElFormItem>
        </template>
        <ElFormItem label="名称" required><ElInput v-model="form.name" maxlength="100" /></ElFormItem>
        <ElFormItem label="分类"><ElInput v-model="form.category" maxlength="40" placeholder="例如：安全、生产、人事" /></ElFormItem>
        <ElFormItem label="说明"><ElInput v-model="form.description" type="textarea" :rows="3" maxlength="500" show-word-limit /></ElFormItem>
        <ElFormItem label="排序"><ElInputNumber v-model="form.sort" :min="-9999" :max="9999" /></ElFormItem>
      </ElForm>
      <template #footer>
        <ElButton @click="createVisible = false">取消</ElButton>
        <ElButton type="primary" :loading="creating" @click="submitForm">保存</ElButton>
      </template>
    </ElDialog>

    <ElDialog v-model="viewVisible" :title="viewing?.name ?? '模板'" width="760px" append-to-body>
      <template v-if="viewing">
        <div class="mb-2 text-12px text-[var(--el-text-color-secondary)]">
          来自平台页面 {{ viewing.source_page_id }} 第 {{ viewing.source_version_id }} 号版本；运行库 {{ viewing.runtime_version ?? '-' }}。
        </div>
        <div class="mb-1 font-600">数据清单</div>
        <pre class="max-h-160px overflow-auto rounded bg-[var(--el-fill-color-light)] p-2 text-12px">{{ JSON.stringify(viewing.manifest, null, 2) }}</pre>
        <div class="mb-1 mt-2 font-600">源码</div>
        <pre class="max-h-360px overflow-auto rounded bg-[var(--el-fill-color-light)] p-2 text-12px">{{ viewing.source }}</pre>
      </template>
    </ElDialog>

    <L2ConfirmDialog
      v-model="l2Visible"
      :title="l2Target?.publish ? '发布页面模板' : '下架页面模板'"
      :lines="l2Target ? [`模板：${l2Target.t.name}`, l2Target.publish ? '发布后所有企业的工作台都能看到并复制' : '下架后企业看不到，已复制的页面不受影响'] : []"
      :confirm-text="l2Target?.publish ? '发布' : '下架'"
      :danger="!l2Target?.publish"
      :loading="l2Saving"
      @confirm="doPublish"
    />
  </div>
</template>
