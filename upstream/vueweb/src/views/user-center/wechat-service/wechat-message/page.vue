<script setup lang="ts">
import { computed, onMounted, reactive, ref, watch } from 'vue';
import type { FormRules } from 'element-plus';
import { ElMessage, ElMessageBox } from 'element-plus';
import { Plus, RefreshRight } from '@element-plus/icons-vue';
import {
  type WeixinArticleDto,
  type WeixinBroadcastCapabilityDto,
  broadcastWeixinArticle,
  createWeixinArticle,
  deleteWeixinArticle,
  extractWeixinErrorMessage,
  fetchWeixinArticles,
  fetchWeixinBroadcastCapability,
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
import WechatMessageDialog, { type WechatMessageForm } from './dialog.vue';

const canEdit = useWechatEditAccess();

defineOptions({ name: 'WechatMessage' });

type BroadcastStatus = 'draft' | 'processing' | 'success' | 'failed' | string;

interface WechatMessageItem {
  id: number;
  title: string;
  description: string;
  linkUrl: string;
  imageUrl: string;
  content: string;
  updatedAt: string;
  broadcastStatus: BroadcastStatus;
  broadcastError: string;
  broadcastAt: string;
}

const UI_SORT_TO_API: Record<string, string> = {
  title: 'title',
  description: 'description',
  linkUrl: 'link_url',
  updatedAt: 'updated_at',
};

function mapDtoToRow(dto: WeixinArticleDto): WechatMessageItem {
  return {
    id: dto.id,
    title: dto.title || '',
    description: dto.description || '',
    linkUrl: dto.link_url || '',
    imageUrl: dto.image_url || '',
    content: dto.content || '',
    updatedAt: dto.updated_at || '',
    broadcastStatus: dto.broadcast_status || 'draft',
    broadcastError: dto.broadcast_error || '',
    broadcastAt: dto.broadcast_at || '',
  };
}

function formatContentPreview(content: string) {
  const text = content
    .replace(/<[^>]+>/g, '')
    .replace(/&nbsp;/g, ' ')
    .trim();
  return text || '-';
}

function broadcastStatusLabel(status: BroadcastStatus) {
  switch (status) {
    case 'processing':
      return '发送中';
    case 'success':
      return '已群发';
    case 'failed':
      return '群发失败';
    default:
      return '未群发';
  }
}

function broadcastStatusType(status: BroadcastStatus) {
  switch (status) {
    case 'processing':
      return 'warning';
    case 'success':
      return 'success';
    case 'failed':
      return 'danger';
    default:
      return 'info';
  }
}

const loading = ref(false);
const saving = ref(false);
const broadcastingId = ref<number | null>(null);
const capabilityLoading = ref(false);
const capability = ref<WeixinBroadcastCapabilityDto | null>(null);
const keyword = ref('');
const tableRef = ref();
const tableData = ref<WechatMessageItem[]>([]);
const total = ref(0);
const page = ref(1);
const pageSize = ref(WECHAT_DEFAULT_PAGE_SIZE);

const broadcastBlocked = computed(() => capability.value?.can_broadcast === false);
const capabilityTip = computed(
  () =>
    capability.value?.tip ||
    '全员群发会推给公众号全部关注用户（含非企业成员），与「微信消息推送」点名推送不同。',
);

const dialogVisible = ref(false);
const editingId = ref<number | null>(null);

const formModel = reactive<WechatMessageForm>({
  title: '',
  description: '',
  linkUrl: '',
  imageUrl: '',
  content: '',
});

const formRules: FormRules<WechatMessageForm> = {
  title: [{ required: true, message: '请输入消息标题', trigger: 'blur' }],
  description: [{ required: true, message: '请输入消息描述', trigger: 'blur' }],
  linkUrl: [{ required: true, message: '请输入链接地址', trigger: 'blur' }],
  imageUrl: [{ required: true, message: '请上传封面图', trigger: 'change' }],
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
  { key: 'title', label: '消息标题', checked: true, fixed: false },
  { key: 'description', label: '消息描述', checked: true, fixed: false },
  { key: 'linkUrl', label: '链接地址', checked: true, fixed: false },
  { key: 'cover', label: '封面', checked: true, fixed: false },
  { key: 'broadcastStatus', label: '群发状态', checked: true, fixed: false },
  { key: 'content', label: '消息内容', checked: false, fixed: false },
]);

const { tableWrapRef, tableHeight } = useWechatTableHeight();

const dialogTitle = computed(() => (editingId.value ? '编辑消息' : '新增消息'));
const richTextMinHeight = 400;

function resetForm() {
  formModel.title = '';
  formModel.description = '';
  formModel.linkUrl = '';
  formModel.imageUrl = '';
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
      biz_type: 'message',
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
    ElMessage.error(extractWeixinErrorMessage(error, '加载消息失败'));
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

function openEdit(row: WechatMessageItem) {
  if (!canEdit.value) return;
  editingId.value = row.id;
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
      biz_type: 'message' as const,
      title: formModel.title.trim(),
      description: formModel.description.trim(),
      link_url: formModel.linkUrl.trim(),
      image_url: formModel.imageUrl.trim(),
      content: formModel.content || null,
      enabled: true,
    };
    if (editingId.value) {
      await updateWeixinArticle(editingId.value, payload);
      ElMessage.success('编辑成功');
    } else {
      await createWeixinArticle(payload);
      ElMessage.success('保存成功');
    }
    dialogVisible.value = false;
    await fetchList();
  } catch (error) {
    ElMessage.error(extractWeixinErrorMessage(error, '保存失败'));
  } finally {
    saving.value = false;
  }
}

async function loadCapability(probe = false) {
  capabilityLoading.value = true;
  try {
    capability.value = await fetchWeixinBroadcastCapability(probe);
  } catch (error) {
    if (probe) {
      ElMessage.error(extractWeixinErrorMessage(error, '检测群发权限失败'));
    }
  } finally {
    capabilityLoading.value = false;
  }
}

async function handleBroadcast(row: WechatMessageItem) {
  if (!canEdit.value) return;
  if (broadcastBlocked.value) {
    ElMessage.warning(capabilityTip.value);
    return;
  }
  if (!row.imageUrl) {
    ElMessage.warning('请先编辑并上传封面图后再群发');
    return;
  }
  if (row.broadcastStatus === 'success') {
    ElMessage.info('该消息已群发成功');
    return;
  }
  if (row.broadcastStatus === 'processing') {
    ElMessage.info('群发进行中，请稍候');
    return;
  }

  try {
    await ElMessageBox.confirm(
      `确认将「${row.title}」群发给公众号全部关注用户吗？\n\n说明：全员群发面向全部粉丝（含非企业成员），与「微信消息推送」点名推送不同；受微信群发额度限制。`,
      '全员群发确认',
      {
        type: 'warning',
        confirmButtonText: '确认群发',
        cancelButtonText: '取消',
      },
    );
  } catch {
    return;
  }

  broadcastingId.value = row.id;
  try {
    await broadcastWeixinArticle(row.id);
    ElMessage.success('已提交全员群发');
    await Promise.all([fetchList(), loadCapability(false)]);
  } catch (error) {
    ElMessage.error(extractWeixinErrorMessage(error, '群发失败'));
    await Promise.all([fetchList(), loadCapability(false)]);
  } finally {
    broadcastingId.value = null;
  }
}

async function handleDelete(row: WechatMessageItem) {
  if (!canEdit.value) return;
  const accepted = await confirmDelete({
    message: `确认删除消息「${row.title}」吗？`,
  });
  if (!accepted) return;

  try {
    await deleteWeixinArticle(row.id, 'message');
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
  loadCapability(false);
});
</script>

<template>
  <section class="wechat-service-page">
    <ElAlert
      class="wechat-message-capability-alert"
      :type="broadcastBlocked ? 'error' : 'info'"
      :closable="false"
      show-icon
    >
      <template #title>
        <div class="wechat-message-capability-alert__row">
          <span>{{ capabilityTip }}</span>
          <ElButton link type="primary" :loading="capabilityLoading" @click="loadCapability(true)">
            检测群发权限
          </ElButton>
        </div>
      </template>
    </ElAlert>

    <div class="wechat-service-page__toolbar">
      <div class="wechat-service-page__filters">
        <div class="wechat-search-input">
          <ElInput
            v-model="keyword"
            class="wechat-search-input__field"
            clearable
            placeholder="请输入消息标题"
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
          新增消息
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
          label="消息标题"
          prop="title"
          min-width="180"
          :fixed="resolveColumnFixed('title')"
          sortable="custom"
          align="left"
          header-align="left"
          show-overflow-tooltip
        />

        <ElTableColumn
          v-if="isColumnVisible('description')"
          label="消息描述"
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
          label="链接"
          prop="linkUrl"
          min-width="200"
          :fixed="resolveColumnFixed('linkUrl')"
          sortable="custom"
          align="left"
          header-align="left"
          show-overflow-tooltip
        >
          <template #default="{ row }">
            <span class="wechat-service-table__ellipsis">
              {{ row.linkUrl || '-' }}
            </span>
          </template>
        </ElTableColumn>

        <ElTableColumn
          v-if="isColumnVisible('cover')"
          label="封面"
          width="88"
          :fixed="resolveColumnFixed('cover')"
          align="center"
          header-align="center"
        >
          <template #default="{ row }">
            <img
              v-if="row.imageUrl"
              :src="row.imageUrl"
              alt=""
              class="wechat-message-cover-thumb"
            />
            <span v-else>-</span>
          </template>
        </ElTableColumn>

        <ElTableColumn
          v-if="isColumnVisible('broadcastStatus')"
          label="群发状态"
          width="120"
          :fixed="resolveColumnFixed('broadcastStatus')"
          align="center"
          header-align="center"
        >
          <template #default="{ row }">
            <ElTooltip
              v-if="row.broadcastStatus === 'failed' && row.broadcastError"
              :content="row.broadcastError"
              placement="top"
            >
              <ElTag :type="broadcastStatusType(row.broadcastStatus)" size="small">
                {{ broadcastStatusLabel(row.broadcastStatus) }}
              </ElTag>
            </ElTooltip>
            <ElTag v-else :type="broadcastStatusType(row.broadcastStatus)" size="small">
              {{ broadcastStatusLabel(row.broadcastStatus) }}
            </ElTag>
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
            <span class="wechat-service-table__ellipsis">
              {{ formatContentPreview(row.content) }}
            </span>
          </template>
        </ElTableColumn>

        <ElTableColumn
          label="更新时间"
          prop="updatedAt"
          width="180"
          sortable="custom"
          align="left"
          header-align="left"
          show-overflow-tooltip
        />

        <ElTableColumn label="操作" width="180" fixed="right" align="center" header-align="center">
          <template #default="{ row }">
            <div class="wechat-service-page__actions">
              <ElButton
                link
                type="primary"
                :loading="broadcastingId === row.id"
                :disabled="
                  !canEdit ||
                  broadcastBlocked ||
                  row.broadcastStatus === 'success' ||
                  row.broadcastStatus === 'processing'
                "
                @click="handleBroadcast(row)"
              >
                群发
              </ElButton>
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

    <WechatMessageDialog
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

<style scoped lang="scss">
.wechat-message-capability-alert {
  margin-bottom: 12px;
}

.wechat-message-capability-alert__row {
  display: flex;
  flex-wrap: wrap;
  gap: 8px 16px;
  align-items: center;
  justify-content: space-between;
}

.wechat-message-cover-thumb {
  width: 48px;
  height: 36px;
  object-fit: cover;
  border-radius: 4px;
  vertical-align: middle;
}
</style>
