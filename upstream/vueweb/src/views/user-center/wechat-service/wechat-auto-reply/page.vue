<script setup lang="ts">
import { computed, onMounted, reactive, ref, watch } from 'vue';
import type { FormRules } from 'element-plus';
import { ElMessage } from 'element-plus';
import { Plus, RefreshRight } from '@element-plus/icons-vue';
import {
  type WeixinAutoReplyDto,
  createWeixinAutoReply,
  deleteWeixinAutoReply,
  extractWeixinErrorMessage,
  fetchWeixinAutoReplies,
  updateWeixinAutoReply,
} from '@/service/api/weixin';
import { confirmDelete } from '@/hooks/common/confirm-delete';
import { useColumnSetting } from '@/hooks/common/column-setting';
import StandardDialog from '@/components/common/standard-dialog.vue';
import ColumnSetting from '@/components/common/column-setting.vue';
import {
  WECHAT_DEFAULT_PAGE_SIZE,
  WECHAT_PAGE_SIZES,
  useWechatImagePreview,
  useWechatTableHeight,
  useWechatTableSort,
} from '../index.vue';
import { useWechatEditAccess } from '../use-wechat-access';
import WechatAutoReplyDialog, { type WechatAutoReplyForm } from './dialog.vue';

const canEdit = useWechatEditAccess();

defineOptions({ name: 'WechatAutoReply' });

interface WechatAutoReplyItem {
  id: number;
  replyKeyword: string;
  title: string;
  description: string;
  linkUrl: string;
  imageUrl: string;
  content: string;
  updatedAt: string;
}

const UI_SORT_TO_API: Record<string, string> = {
  replyKeyword: 'keyword',
  title: 'title',
  description: 'description',
  linkUrl: 'link_url',
  updatedAt: 'updated_at',
};

function mapDtoToRow(dto: WeixinAutoReplyDto): WechatAutoReplyItem {
  return {
    id: dto.id,
    replyKeyword: dto.keyword || '',
    title: dto.title || '',
    description: dto.description || '',
    linkUrl: dto.link_url || '',
    imageUrl: dto.image_url || '',
    content: dto.content || '',
    updatedAt: dto.updated_at || '',
  };
}

function resolvePersistImageUrl(imageUrl: string, previousUrl: string): string | null {
  const value = imageUrl.trim();
  if (!value || value.startsWith('blob:')) {
    return previousUrl.trim() || null;
  }
  return value;
}

const loading = ref(false);
const saving = ref(false);
const keyword = ref('');
const tableRef = ref();
const tableData = ref<WechatAutoReplyItem[]>([]);
const total = ref(0);
const page = ref(1);
const pageSize = ref(WECHAT_DEFAULT_PAGE_SIZE);

const dialogVisible = ref(false);
const editingId = ref<number | null>(null);
const editingImageUrl = ref('');

const formModel = reactive<WechatAutoReplyForm>({
  replyKeyword: '',
  title: '',
  description: '',
  linkUrl: '',
  imageUrl: '',
  content: '',
});

const formRules: FormRules<WechatAutoReplyForm> = {
  replyKeyword: [{ required: true, message: '请输入关键词', trigger: 'blur' }],
  title: [{ required: true, message: '请输入标题', trigger: 'blur' }],
  description: [{ required: true, message: '请输入描述', trigger: 'blur' }],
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
  { key: 'replyKeyword', label: '关键词', checked: true, fixed: false },
  { key: 'title', label: '标题', checked: true, fixed: false },
  { key: 'description', label: '描述', checked: true, fixed: false },
  { key: 'linkUrl', label: '链接地址', checked: false, fixed: false },
  { key: 'imageUrl', label: '消息图片', checked: false, fixed: false },
  { key: 'content', label: '消息内容', checked: false, fixed: false },
]);

const { tableWrapRef, tableHeight } = useWechatTableHeight();

const dialogTitle = computed(() => (editingId.value ? '编辑自动回复' : '新增自动回复'));
const richTextMinHeight = 400;

function resetForm() {
  formModel.replyKeyword = '';
  formModel.title = '';
  formModel.description = '';
  formModel.linkUrl = '';
  formModel.imageUrl = '';
  formModel.content = '';
  editingImageUrl.value = '';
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
    const result = await fetchWeixinAutoReplies({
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
    ElMessage.error(extractWeixinErrorMessage(error, '加载自动回复失败'));
  } finally {
    loading.value = false;
  }
};

const { imagePreviewVisible, imagePreviewUrl, openImagePreview } = useWechatImagePreview();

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

function openEdit(row: WechatAutoReplyItem) {
  if (!canEdit.value) return;
  editingId.value = row.id;
  editingImageUrl.value = row.imageUrl;
  formModel.replyKeyword = row.replyKeyword;
  formModel.title = row.title;
  formModel.description = row.description;
  formModel.linkUrl = row.linkUrl;
  formModel.imageUrl = row.imageUrl;
  formModel.content = row.content;
  dialogVisible.value = true;
}

async function handleSubmit() {
  if (!canEdit.value) return;
  saving.value = true;
  try {
    const payload = {
      keyword: formModel.replyKeyword.trim(),
      title: formModel.title.trim(),
      description: formModel.description.trim(),
      link_url: formModel.linkUrl.trim() || null,
      image_url: resolvePersistImageUrl(formModel.imageUrl, editingImageUrl.value),
      content: formModel.content || null,
      match_mode: 'contain' as const,
      enabled: true,
    };
    if (editingId.value) {
      await updateWeixinAutoReply(editingId.value, payload);
      ElMessage.success('编辑成功');
    } else {
      await createWeixinAutoReply(payload);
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

async function handleDelete(row: WechatAutoReplyItem) {
  if (!canEdit.value) return;
  const accepted = await confirmDelete({
    message: `确认删除自动回复规则「${row.replyKeyword}」吗？`,
  });
  if (!accepted) return;

  try {
    await deleteWeixinAutoReply(row.id);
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
            placeholder="请输入关键词或标题"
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
          新增规则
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
          v-if="isColumnVisible('replyKeyword')"
          label="关键词"
          prop="replyKeyword"
          width="100"
          :fixed="resolveColumnFixed('replyKeyword')"
          sortable="custom"
          align="left"
          header-align="left"
          show-overflow-tooltip
        />

        <ElTableColumn
          v-if="isColumnVisible('title')"
          label="标题"
          prop="title"
          min-width="200"
          :fixed="resolveColumnFixed('title')"
          sortable="custom"
          align="left"
          header-align="left"
          show-overflow-tooltip
        />

        <ElTableColumn
          v-if="isColumnVisible('description')"
          label="描述"
          prop="description"
          min-width="200"
          :fixed="resolveColumnFixed('description')"
          sortable="custom"
          align="left"
          header-align="left"
          show-overflow-tooltip
        />

        <ElTableColumn
          v-if="isColumnVisible('linkUrl')"
          label="链接地址"
          prop="linkUrl"
          min-width="180"
          :fixed="resolveColumnFixed('linkUrl')"
          sortable="custom"
          align="left"
          header-align="left"
          show-overflow-tooltip
        >
          <template #default="{ row }">
            <span class="wechat-service-table__ellipsis">{{ row.linkUrl || '-' }}</span>
          </template>
        </ElTableColumn>

        <ElTableColumn
          v-if="isColumnVisible('imageUrl')"
          label="消息图片"
          prop="imageUrl"
          width="100"
          :fixed="resolveColumnFixed('imageUrl')"
          sortable="custom"
          align="center"
          header-align="center"
        >
          <template #default="{ row }">
            <ElButton
              v-if="row.imageUrl"
              link
              type="primary"
              class="wechat-service-table__image-link"
              @click="openImagePreview(row.imageUrl)"
            >
              查看图片
            </ElButton>
            <span v-else class="wechat-service-page__empty-text">-</span>
          </template>
        </ElTableColumn>

        <ElTableColumn
          v-if="isColumnVisible('content')"
          label="消息内容"
          prop="content"
          min-width="200"
          :fixed="resolveColumnFixed('content')"
          sortable="custom"
          align="left"
          header-align="left"
          show-overflow-tooltip
        >
          <template #default="{ row }">
            <span class="wechat-service-table__ellipsis">{{ row.content || '-' }}</span>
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

    <WechatAutoReplyDialog
      v-model="dialogVisible"
      v-model:form="formModel"
      :title="dialogTitle"
      :form-rules="formRules"
      :rich-text-min-height="richTextMinHeight"
      :saving="saving"
      @submit="handleSubmit"
    />

    <StandardDialog
      v-model="imagePreviewVisible"
      title="查看图片"
      width="680px"
      :show-fullscreen="false"
    >
      <div v-if="imagePreviewUrl" class="wechat-image-preview-dialog">
        <ElImage
          class="wechat-image-preview-dialog__image"
          :src="imagePreviewUrl"
          :preview-src-list="[imagePreviewUrl]"
          fit="contain"
          preview-teleported
        />
      </div>
      <ElEmpty v-else description="暂无图片" />
    </StandardDialog>
  </section>
</template>
