<script setup lang="ts">
import { computed, onMounted, reactive, ref, watch } from 'vue';
import type { FormRules } from 'element-plus';
import { ElMessage } from 'element-plus';
import { Plus, RefreshRight } from '@element-plus/icons-vue';
import {
  type WeixinArticleDto,
  createWeixinArticle,
  deleteWeixinArticle,
  extractWeixinErrorMessage,
  fetchWeixinArticles,
  updateWeixinArticle,
} from '@/service/api/weixin';
import { confirmDelete } from '@/hooks/common/confirm-delete';
import { useColumnSetting } from '@/hooks/common/column-setting';
import ColumnSetting from '@/components/common/column-setting.vue';
import {
  WECHAT_DEFAULT_PAGE_SIZE,
  WECHAT_PAGE_SIZES,
  useWechatTableHeight,
  useWechatTableSort,
} from '../index.vue';
import { useWechatEditAccess } from '../use-wechat-access';
import WechatPublishDialog, { type WechatPublishForm } from './dialog.vue';

const canEdit = useWechatEditAccess();

defineOptions({ name: 'WechatPublish' });

interface WechatPublishItem {
  id: number;
  title: string;
  linkUrl: string;
  content: string;
  updatedAt: string;
}

const UI_SORT_TO_API: Record<string, string> = {
  title: 'title',
  updatedAt: 'updated_at',
};

function mapDtoToRow(dto: WeixinArticleDto): WechatPublishItem {
  return {
    id: dto.id,
    title: dto.title || '',
    linkUrl: dto.link_url || '',
    content: dto.content || '',
    updatedAt: dto.updated_at || '',
  };
}

function stripHtml(html: string) {
  return html
    .replace(/<[^>]+>/g, '')
    .replace(/&nbsp;/g, ' ')
    .trim();
}

function formatContentPreview(content: string) {
  const text = stripHtml(content);
  return text || '-';
}

const loading = ref(false);
const saving = ref(false);
const keyword = ref('');
const tableRef = ref();
const tableData = ref<WechatPublishItem[]>([]);
const total = ref(0);
const page = ref(1);
const pageSize = ref(WECHAT_DEFAULT_PAGE_SIZE);

const dialogVisible = ref(false);
const editingId = ref<number | null>(null);

const formModel = reactive<WechatPublishForm>({
  title: '',
  content: '',
});

const formRules: FormRules<WechatPublishForm> = {
  title: [{ required: true, message: '请输入信息标题', trigger: 'blur' }],
  content: [{ required: true, message: '请输入信息内容', trigger: 'blur' }],
};

const {
  columnSettingOpen,
  draftColumnSettingItems,
  draftShowTableBorder,
  tableBorderEnabled,
  checkAllColumns,
  isColumnVisible,
  resolveColumnFixed,
  onColumnSettingShow,
  onColumnSettingHide,
  onColumnCheckedChange,
  onColumnFixedChange,
  applyColumnSetting,
  cancelColumnSetting,
} = useColumnSetting([
  { key: 'title', label: '信息标题', checked: true, fixed: false },
  { key: 'content', label: '信息内容', checked: true, fixed: false },
]);

const { tableWrapRef, tableHeight } = useWechatTableHeight();

const dialogTitle = computed(() => (editingId.value ? '编辑信息' : '新增信息'));
const richTextMinHeight = 400;

function resetForm() {
  formModel.title = '';
  formModel.content = '';
}

let fetchList: () => Promise<void>;

const { sortState, handleSortChange, resetSort } = useWechatTableSort(() => fetchList(), {
  resetPage: () => {
    page.value = 1;
  },
  tableRef,
});

fetchList = async () => {
  loading.value = true;
  try {
    const sortProp = sortState.value.prop;
    const sortOrder = sortState.value.order;
    const result = await fetchWeixinArticles({
      biz_type: 'publish',
      keyword: keyword.value.trim() || undefined,
      page: page.value,
      page_size: pageSize.value,
      sort_by: sortProp ? UI_SORT_TO_API[sortProp] || 'updated_at' : 'updated_at',
      sort_order: sortOrder === 'ascending' ? 'asc' : 'desc',
    });
    tableData.value = result.items.map(mapDtoToRow);
    total.value = result.total;
  } catch (error) {
    tableData.value = [];
    total.value = 0;
    ElMessage.error(extractWeixinErrorMessage(error, '加载发布信息失败'));
  } finally {
    loading.value = false;
  }
};

function handleSearch() {
  page.value = 1;
  fetchList();
}

function handleReset() {
  keyword.value = '';
  page.value = 1;
  resetSort();
  fetchList();
}

function openCreate() {
  if (!canEdit.value) return;
  editingId.value = null;
  resetForm();
  dialogVisible.value = true;
}

function openEdit(row: WechatPublishItem) {
  if (!canEdit.value) return;
  editingId.value = row.id;
  formModel.title = row.title;
  formModel.content = row.content;
  dialogVisible.value = true;
}

async function handleSubmit() {
  if (!canEdit.value) return;
  saving.value = true;
  try {
    const payload = {
      biz_type: 'publish' as const,
      title: formModel.title.trim(),
      content: formModel.content,
      enabled: true,
    };
    if (editingId.value) {
      await updateWeixinArticle(editingId.value, payload);
      ElMessage.success('编辑成功');
    } else {
      await createWeixinArticle(payload);
      ElMessage.success('新增成功');
    }
    dialogVisible.value = false;
    await fetchList();
  } catch (error) {
    ElMessage.error(extractWeixinErrorMessage(error, '保存失败'));
  } finally {
    saving.value = false;
  }
}

async function handleDelete(row: WechatPublishItem) {
  if (!canEdit.value) return;
  const accepted = await confirmDelete({
    message: `确认删除信息「${row.title}」吗？`,
  });
  if (!accepted) return;

  try {
    await deleteWeixinArticle(row.id, 'publish');
    ElMessage.success('删除成功');
    if (tableData.value.length === 1 && page.value > 1) {
      page.value -= 1;
    }
    await fetchList();
  } catch (error) {
    ElMessage.error(extractWeixinErrorMessage(error, '删除失败'));
  }
}

watch(dialogVisible, (visible) => {
  if (!visible) {
    resetForm();
    editingId.value = null;
  }
});

onMounted(() => {
  fetchList();
});
</script>

<template>
  <section class="wechat-service-page">
    <div class="wechat-service-page__toolbar">
      <div class="wechat-service-page__filters">
        <div class="wechat-search-input">
          <ElInput
            v-model="keyword"
            class="wechat-search-input__field"
            clearable
            placeholder="请输入信息标题"
            @blur="handleSearch"
            @keyup.enter="handleSearch"
            @clear="handleSearch"
          />
        </div>

        <ElButton :icon="RefreshRight" @click="handleReset">重置</ElButton>
      </div>

      <div class="wechat-service-page__toolbar-actions">
        <ElButton
          :disabled="!canEdit"
          type="primary"
          :icon="Plus"
          class="wechat-service-page__create-btn"
          @click="openCreate"
        >
          新增信息
        </ElButton>

        <ColumnSetting
          v-model:visible="columnSettingOpen"
          v-model:border="draftShowTableBorder"
          v-model:items="draftColumnSettingItems"
          v-model:check-all="checkAllColumns"
          @show="onColumnSettingShow"
          @hide="onColumnSettingHide"
          @checked-change="onColumnCheckedChange"
          @fixed-change="onColumnFixedChange"
          @apply="applyColumnSetting"
          @cancel="cancelColumnSetting"
        />
      </div>
    </div>

    <div ref="tableWrapRef" class="wechat-service-page__table-wrap">
      <ElTable
        ref="tableRef"
        v-loading="loading"
        :data="tableData"
        :border="tableBorderEnabled"
        :height="tableHeight"
        fit
        class="wechat-service-page__table wechat-service-table"
        @sort-change="handleSortChange"
      >
        <ElTableColumn label="序号" width="72" fixed="left" align="center" header-align="center">
          <template #default="{ $index }">
            {{ (page - 1) * pageSize + $index + 1 }}
          </template>
        </ElTableColumn>

        <ElTableColumn
          v-if="isColumnVisible('title')"
          label="信息标题"
          prop="title"
          min-width="180"
          :fixed="resolveColumnFixed('title')"
          sortable="custom"
          align="left"
          header-align="left"
          show-overflow-tooltip
        />

        <ElTableColumn
          v-if="isColumnVisible('content')"
          label="信息内容"
          prop="content"
          min-width="260"
          :fixed="resolveColumnFixed('content')"
          sortable="custom"
          align="left"
          header-align="left"
          show-overflow-tooltip
        >
          <template #default="{ row }">
            <span class="wechat-service-table__ellipsis">
              {{ formatContentPreview(row.content) }}
            </span>
          </template>
        </ElTableColumn>

        <ElTableColumn
          label="发布时间"
          prop="updatedAt"
          width="180"
          sortable="custom"
          align="left"
          header-align="left"
          show-overflow-tooltip
        />

        <ElTableColumn label="操作" width="120" fixed="right" align="center" header-align="center">
          <template #default="{ row }">
            <div class="wechat-service-page__actions">
              <ElButton :disabled="!canEdit" link type="primary" @click="openEdit(row)">
                编辑
              </ElButton>
              <ElButton :disabled="!canEdit" link type="danger" @click="handleDelete(row)">
                删除
              </ElButton>
            </div>
          </template>
        </ElTableColumn>
      </ElTable>
    </div>

    <div class="wechat-service-page__pager">
      <ElPagination
        v-model:current-page="page"
        v-model:page-size="pageSize"
        :total="total"
        :page-sizes="WECHAT_PAGE_SIZES"
        layout="total, sizes, prev, pager, next"
        @current-change="fetchList"
        @size-change="handleSearch"
      />
    </div>

    <WechatPublishDialog
      v-model="dialogVisible"
      v-model:form="formModel"
      :title="dialogTitle"
      :form-rules="formRules"
      :rich-text-min-height="richTextMinHeight"
      :saving="saving"
      @submit="handleSubmit"
    />
  </section>
</template>
