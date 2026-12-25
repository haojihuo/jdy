<script setup lang="ts">
import { computed, onMounted, reactive, ref, watch } from 'vue';
import type { FormRules } from 'element-plus';
import { ElMessage, ElMessageBox } from 'element-plus';
import { Plus, RefreshRight } from '@element-plus/icons-vue';
import {
  type WeixinPushDto,
  type WeixinPushRecipientDto,
  type WeixinPushResultDetailItem,
  type WeixinPushStatus,
  createWeixinPush,
  deleteWeixinPush,
  extractWeixinErrorMessage,
  fetchWeixinPushRecipients,
  fetchWeixinPushes,
  sendWeixinPush,
  updateWeixinPush,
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
import { WECHAT_TEMPLATE_MESSAGE_VISIBLE } from '../wechat-features';
import WechatPushDialog, {
  type WechatPushForm,
  type WechatPushMode,
  type WechatPushUserOption,
} from './dialog.vue';

const canEdit = useWechatEditAccess();

defineOptions({ name: 'WechatPush' });

interface WechatPushResultRow {
  openid: string;
  displayName: string;
  ok: boolean;
  error: string;
}

interface WechatPushItem {
  id: number;
  pushMode: WechatPushMode;
  targetUserIds: string[];
  title: string;
  linkUrl: string;
  imageUrl: string;
  content: string;
  status: WeixinPushStatus;
  successCount: number;
  failCount: number;
  resultDetail: WechatPushResultRow[];
  errorMessage: string;
  updatedAt: string;
}

const PUSH_MODE_LABELS: Record<WechatPushMode, string> = {
  customer_service: '客服消息',
  template: '模板消息',
};

const STATUS_LABELS: Record<string, string> = {
  pending: '待发送',
  processing: '发送中',
  success: '成功',
  partial: '部分成功',
  failed: '失败',
};

const UI_SORT_TO_API: Record<string, string> = {
  pushMode: 'push_mode',
  title: 'title',
  status: 'status',
  updatedAt: 'updated_at',
};

const pushUserOptions = ref<WechatPushUserOption[]>([]);
const recipientMap = ref<Record<string, WechatPushUserOption>>({});
const recipientsLoading = ref(false);
const resultDialogVisible = ref(false);
const resultDialogTitle = ref('推送结果');
const resultDialogRows = ref<WechatPushResultRow[]>([]);

function mapResultDetail(detail: WeixinPushDto['result_detail']): WechatPushResultRow[] {
  if (!Array.isArray(detail)) return [];
  return detail.map((item: WeixinPushResultDetailItem | Record<string, unknown>) => {
    const openid = String(item.openid ?? '');
    const rawName = typeof item.display_name === 'string' ? item.display_name.trim() : '';
    const known = recipientMap.value[openid]?.nickname;
    const displayName = rawName || known || (openid ? `微信用户·${openid.slice(-4)}` : '微信用户');
    return {
      openid,
      displayName: displayName === openid && openid ? `微信用户·${openid.slice(-4)}` : displayName,
      ok: Boolean(item.ok),
      error: typeof item.error === 'string' ? item.error : '',
    };
  });
}

function mapDtoToRow(dto: WeixinPushDto): WechatPushItem {
  const mode = dto.push_mode === 'template' ? 'template' : 'customer_service';
  return {
    id: dto.id,
    pushMode: mode,
    targetUserIds: Array.isArray(dto.target_openids) ? [...dto.target_openids] : [],
    title: dto.title || '',
    linkUrl: dto.link_url || '',
    imageUrl: dto.image_url || '',
    content: dto.content || '',
    status: dto.status || 'pending',
    successCount: dto.success_count ?? 0,
    failCount: dto.fail_count ?? 0,
    resultDetail: mapResultDetail(dto.result_detail),
    errorMessage: dto.error_message || '',
    updatedAt: dto.updated_at || '',
  };
}

function resolvePushUsers(userIds: string[]) {
  return userIds.map((id) => {
    const known = recipientMap.value[id];
    if (known) return known;
    const fallback = id ? `微信用户·${id.slice(-4)}` : '微信用户';
    return { id, nickname: fallback, avatar: '', within48h: undefined };
  });
}

function resolveAvatarFallback(nickname: string) {
  return nickname.trim().slice(0, 1) || '?';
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
const tableData = ref<WechatPushItem[]>([]);
const total = ref(0);
const page = ref(1);
const pageSize = ref(WECHAT_DEFAULT_PAGE_SIZE);

const dialogVisible = ref(false);
const editingId = ref<number | null>(null);
const editingImageUrl = ref('');

const formModel = reactive<WechatPushForm>({
  pushMode: 'customer_service',
  targetUserIds: [],
  title: '',
  linkUrl: '',
  imageUrl: '',
  content: '',
});

const formRules: FormRules<WechatPushForm> = {
  pushMode: [{ required: true, message: '请选择推送模式', trigger: 'change' }],
  targetUserIds: [
    {
      type: 'array',
      required: true,
      min: 1,
      message: '请选择推送用户',
      trigger: 'change',
    },
  ],
  title: [{ required: true, message: '请输入标题', trigger: 'blur' }],
  content: [{ required: true, message: '请输入消息内容', trigger: 'blur' }],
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
  { key: 'pushMode', label: '推送模式', checked: true, fixed: false },
  { key: 'targetUserIds', label: '推送用户', checked: true, fixed: false },
  { key: 'title', label: '标题', checked: true, fixed: false },
  { key: 'status', label: '状态', checked: true, fixed: false },
  { key: 'linkUrl', label: '链接地址', checked: false, fixed: false },
  { key: 'imageUrl', label: '消息图片', checked: false, fixed: false },
  { key: 'content', label: '消息内容', checked: true, fixed: false },
]);

const { tableWrapRef, tableHeight } = useWechatTableHeight();

const dialogTitle = computed(() => (editingId.value ? '编辑推送' : '新增推送'));

function resetForm() {
  formModel.pushMode = 'customer_service';
  formModel.targetUserIds = [];
  formModel.title = '';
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

async function loadRecipients(searchKeyword = '') {
  recipientsLoading.value = true;
  try {
    const items = await fetchWeixinPushRecipients(200, searchKeyword);
    const mapped: WechatPushUserOption[] = items.map((item: WeixinPushRecipientDto) => {
      const openid = item.id || item.openid;
      const display =
        item.display_name?.trim() ||
        item.nickname?.trim() ||
        (openid ? `微信用户·${openid.slice(-4)}` : '微信用户');
      return {
        id: openid,
        nickname: display === openid && openid ? `微信用户·${openid.slice(-4)}` : display,
        avatar: item.avatar || '',
        lastInteractAt: item.last_interact_at ?? null,
        within48h: typeof item.within_48h === 'boolean' ? item.within_48h : undefined,
      };
    });
    pushUserOptions.value = mapped;
    const map: Record<string, WechatPushUserOption> = { ...recipientMap.value };
    for (const user of mapped) {
      map[user.id] = user;
    }
    recipientMap.value = map;
  } catch (error) {
    pushUserOptions.value = [];
    ElMessage.error(extractWeixinErrorMessage(error, '加载推送用户失败'));
  } finally {
    recipientsLoading.value = false;
  }
}

function openResultDetail(row: WechatPushItem) {
  resultDialogTitle.value = `推送结果 · ${row.title || `#${row.id}`}`;
  resultDialogRows.value = row.resultDetail.length
    ? row.resultDetail
    : row.targetUserIds.map((id) => {
        const known = recipientMap.value[id];
        return {
          openid: id,
          displayName: known?.nickname || (id ? `微信用户·${id.slice(-4)}` : '微信用户'),
          ok: false,
          error: row.errorMessage || '暂无明细',
        };
      });
  resultDialogVisible.value = true;
}

fetchList = async () => {
  loading.value = true;
  try {
    const sortProp = sortState.value.prop;
    const sortOrder = sortState.value.order;
    const result = await fetchWeixinPushes({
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
    ElMessage.error(extractWeixinErrorMessage(error, '加载推送列表失败'));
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

function openEdit(row: WechatPushItem) {
  if (!canEdit.value) return;
  editingId.value = row.id;
  editingImageUrl.value = row.imageUrl;
  formModel.pushMode = row.pushMode;
  formModel.targetUserIds = [...row.targetUserIds];
  formModel.title = row.title;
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
      push_mode: formModel.pushMode,
      title: formModel.title.trim(),
      content: formModel.content.trim(),
      link_url: formModel.linkUrl.trim() || null,
      image_url: resolvePersistImageUrl(formModel.imageUrl, editingImageUrl.value),
      target_openids: [...formModel.targetUserIds],
    };
    if (editingId.value) {
      await updateWeixinPush(editingId.value, payload);
      ElMessage.success('编辑成功');
    } else {
      await createWeixinPush(payload);
      ElMessage.success('已提交推送');
    }
    dialogVisible.value = false;
    await fetchList();
  } catch (error) {
    ElMessage.error(extractWeixinErrorMessage(error, '保存失败'));
  } finally {
    saving.value = false;
  }
}

async function handleResend(row: WechatPushItem) {
  if (!canEdit.value) return;
  try {
    await ElMessageBox.confirm(`确认重新推送「${row.title}」吗？`, '重新推送', {
      type: 'warning',
      confirmButtonText: '推送',
      cancelButtonText: '取消',
    });
  } catch {
    return;
  }

  try {
    await sendWeixinPush(row.id);
    ElMessage.success('已重新提交推送');
    await fetchList();
  } catch (error) {
    ElMessage.error(extractWeixinErrorMessage(error, '重新推送失败'));
  }
}

async function handleDelete(row: WechatPushItem) {
  if (!canEdit.value) return;
  const accepted = await confirmDelete({
    message: `确认删除推送「${row.title}」吗？`,
  });
  if (!accepted) return;

  try {
    await deleteWeixinPush(row.id);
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
  loadRecipients();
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
            placeholder="请输入标题"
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
          新增推送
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
          v-if="isColumnVisible('pushMode')"
          label="推送模式"
          prop="pushMode"
          width="120"
          :fixed="resolveColumnFixed('pushMode')"
          sortable="custom"
          align="left"
          header-align="left"
          show-overflow-tooltip
        >
          <template #default="{ row }">
            {{ PUSH_MODE_LABELS[row.pushMode] }}
          </template>
        </ElTableColumn>

        <ElTableColumn
          v-if="isColumnVisible('targetUserIds')"
          label="推送用户"
          prop="targetUserIds"
          min-width="220"
          :fixed="resolveColumnFixed('targetUserIds')"
          sortable="custom"
          align="left"
          header-align="left"
          show-overflow-tooltip
        >
          <template #default="{ row }">
            <div
              v-if="resolvePushUsers(row.targetUserIds).length"
              class="wechat-service-table__users"
            >
              <div
                v-for="user in resolvePushUsers(row.targetUserIds)"
                :key="user.id"
                class="wechat-service-table__user-item"
              >
                <ElAvatar :size="28" :src="user.avatar" class="wechat-service-page__user-avatar">
                  {{ resolveAvatarFallback(user.nickname) }}
                </ElAvatar>
                <span class="wechat-service-table__user-item-name">{{ user.nickname }}</span>
              </div>
            </div>
            <span v-else class="wechat-service-page__empty-text">-</span>
          </template>
        </ElTableColumn>

        <ElTableColumn
          v-if="isColumnVisible('title')"
          label="标题"
          prop="title"
          min-width="160"
          :fixed="resolveColumnFixed('title')"
          sortable="custom"
          align="left"
          header-align="left"
          show-overflow-tooltip
        />

        <ElTableColumn
          v-if="isColumnVisible('status')"
          label="状态"
          prop="status"
          width="110"
          :fixed="resolveColumnFixed('status')"
          sortable="custom"
          align="left"
          header-align="left"
          show-overflow-tooltip
        >
          <template #default="{ row }">
            <div class="wechat-push-page__status">
              <span>{{ STATUS_LABELS[row.status] || row.status }}</span>
              <span
                v-if="row.successCount || row.failCount"
                class="wechat-service-page__empty-text"
              >
                ({{ row.successCount }}/{{ row.successCount + row.failCount }})
              </span>
              <ElButton
                v-if="row.successCount || row.failCount || row.resultDetail.length"
                link
                type="primary"
                @click="openResultDetail(row)"
              >
                结果
              </ElButton>
            </div>
          </template>
        </ElTableColumn>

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
        />

        <ElTableColumn
          label="更新时间"
          prop="updatedAt"
          width="180"
          sortable="custom"
          align="left"
          header-align="left"
          show-overflow-tooltip
        />

        <ElTableColumn label="操作" width="200" fixed="right" align="center" header-align="center">
          <template #default="{ row }">
            <div class="wechat-service-page__actions">
              <ElButton :disabled="!canEdit" link type="primary" @click="openEdit(row)">
                编辑
              </ElButton>
              <ElButton
                v-if="row.status !== 'processing' && (WECHAT_TEMPLATE_MESSAGE_VISIBLE || row.pushMode !== 'template')"
                :disabled="!canEdit"
                link
                type="primary"
                @click="handleResend(row)"
              >
                重推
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

    <WechatPushDialog
      v-model="dialogVisible"
      v-model:form="formModel"
      :title="dialogTitle"
      :form-rules="formRules"
      :push-user-options="pushUserOptions"
      :recipients-loading="recipientsLoading"
      :saving="saving"
      @submit="handleSubmit"
      @search-recipients="loadRecipients"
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

    <StandardDialog
      v-model="resultDialogVisible"
      :title="resultDialogTitle"
      width="720px"
      :show-fullscreen="false"
    >
      <ElTable :data="resultDialogRows" max-height="420" border>
        <ElTableColumn label="用户" min-width="160" show-overflow-tooltip>
          <template #default="{ row }">
            {{ row.displayName }}
          </template>
        </ElTableColumn>
        <ElTableColumn label="结果" width="100" align="center">
          <template #default="{ row }">
            <span :class="row.ok ? 'wechat-push-page__ok' : 'wechat-push-page__fail'">
              {{ row.ok ? '成功' : '失败' }}
            </span>
          </template>
        </ElTableColumn>
        <ElTableColumn label="说明" min-width="220" show-overflow-tooltip>
          <template #default="{ row }">
            {{ row.ok ? '-' : row.error || '-' }}
          </template>
        </ElTableColumn>
      </ElTable>
    </StandardDialog>
  </section>
</template>

<style scoped lang="scss">
.wechat-push-page__status {
  display: inline-flex;
  flex-wrap: wrap;
  align-items: center;
  gap: 4px 8px;
}

.wechat-push-page__ok {
  color: #067647;
}

.wechat-push-page__fail {
  color: #b42318;
}
</style>
