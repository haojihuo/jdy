<script setup lang="ts">
import { computed, onMounted, reactive, ref, watch } from 'vue';
import type { FormRules } from 'element-plus';
import { ElMessage } from 'element-plus';
import { RefreshRight } from '@element-plus/icons-vue';
import {
  type WeixinInboundMessageDto,
  extractWeixinErrorMessage,
  fetchWeixinInboundMessages,
} from '@/service/api/weixin';
import { useColumnSetting } from '@/hooks/common/column-setting';
import ColumnSetting from '@/components/common/column-setting.vue';
import {
  WECHAT_DEFAULT_PAGE_SIZE,
  WECHAT_PAGE_SIZES,
  useWechatTableHeight,
  useWechatTableSort,
} from '../index.vue';
import WechatReceiveDialog, { type WechatReceiveForm } from './dialog.vue';

defineOptions({ name: 'WechatReceive' });

interface WechatReceiveItem {
  id: number;
  sourceUser: string;
  userNickname: string;
  avatar: string;
  content: string;
  sentAt: string;
}

const UI_SORT_TO_API: Record<string, string> = {
  userNickname: 'nickname',
  sourceUser: 'openid',
  content: 'content',
  sentAt: 'received_at',
};

function mapInboundToRow(dto: WeixinInboundMessageDto): WechatReceiveItem {
  const openid = dto.openid || '';
  const display =
    dto.display_name?.trim() ||
    dto.nickname?.trim() ||
    (openid ? `微信用户·${openid.slice(-4)}` : '-');

  return {
    id: dto.id,
    sourceUser: openid ? `…${openid.slice(-8)}` : '-',
    userNickname: display,
    avatar: dto.avatar_url || '',
    content: dto.content || '',
    sentAt: dto.received_at || '',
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

function resolveAvatarFallback(nickname: string) {
  return nickname.trim().slice(0, 1) || '?';
}

const loading = ref(false);
const keyword = ref('');
const tableRef = ref();
const tableData = ref<WechatReceiveItem[]>([]);
const total = ref(0);
const page = ref(1);
const pageSize = ref(WECHAT_DEFAULT_PAGE_SIZE);

const dialogVisible = ref(false);
const dialogReadonly = ref(true);
const viewingSentAt = ref('');
const viewingAvatar = ref('');

const formModel = reactive<WechatReceiveForm>({
  sourceUser: '',
  userNickname: '',
  content: '',
});

const formRules: FormRules<WechatReceiveForm> = {
  sourceUser: [
    { required: true, message: '\u8BF7\u8F93\u5165\u6765\u6E90\u7528\u6237', trigger: 'blur' },
  ],
  userNickname: [
    { required: true, message: '\u8BF7\u8F93\u5165\u7528\u6237\u6635\u79F0', trigger: 'blur' },
  ],
  content: [
    { required: true, message: '\u8BF7\u8F93\u5165\u6D88\u606F\u5185\u5BB9', trigger: 'blur' },
  ],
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
  { key: 'userNickname', label: '\u7528\u6237\u6635\u79F0', checked: true, fixed: false },
  { key: 'sourceUser', label: '\u6765\u6E90\u7528\u6237', checked: true, fixed: false },
  { key: 'content', label: '\u6D88\u606F\u5185\u5BB9', checked: true, fixed: false },
]);

const { tableWrapRef, tableHeight } = useWechatTableHeight();

const dialogTitle = computed(() => '\u6D88\u606F\u8BE6\u60C5');
const richTextMinHeight = 400;

function resetForm() {
  formModel.sourceUser = '';
  formModel.userNickname = '';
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
    const result = await fetchWeixinInboundMessages({
      keyword: keyword.value.trim() || undefined,
      page: page.value,
      page_size: pageSize.value,
      sort_by: sortProp ? UI_SORT_TO_API[sortProp] || 'received_at' : 'received_at',
      sort_order: sortOrder === 'ascending' ? 'asc' : 'desc',
    });
    tableData.value = result.items.map(mapInboundToRow);
    total.value = result.total;
  } catch (error) {
    tableData.value = [];
    total.value = 0;
    ElMessage.error(
      extractWeixinErrorMessage(error, '\u52A0\u8F7D\u63A5\u6536\u6D88\u606F\u5931\u8D25'),
    );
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

function openView(row: WechatReceiveItem) {
  dialogReadonly.value = true;
  viewingSentAt.value = row.sentAt;
  viewingAvatar.value = row.avatar;
  formModel.sourceUser = row.sourceUser;
  formModel.userNickname = row.userNickname;
  formModel.content = row.content;
  dialogVisible.value = true;
}

watch(dialogVisible, (visible) => {
  if (!visible) {
    resetForm();
    viewingSentAt.value = '';
    viewingAvatar.value = '';
    dialogReadonly.value = true;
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
            placeholder="请输入用户昵称或来源用户"
            @blur="handleSearch"
            @keyup.enter="handleSearch"
            @clear="handleSearch"
          />
        </div>

        <ElButton :icon="RefreshRight" @click="handleReset">重置</ElButton>
      </div>

      <div class="wechat-service-page__toolbar-actions">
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
          v-if="isColumnVisible('userNickname')"
          label="用户昵称"
          prop="userNickname"
          min-width="160"
          :fixed="resolveColumnFixed('userNickname')"
          sortable="custom"
          align="left"
          header-align="left"
          show-overflow-tooltip
        >
          <template #default="{ row }">
            <div class="wechat-service-table__user-cell">
              <ElAvatar :size="32" :src="row.avatar" class="wechat-service-page__user-avatar">
                {{ resolveAvatarFallback(row.userNickname) }}
              </ElAvatar>
              <span class="wechat-service-table__user-cell-name">{{ row.userNickname }}</span>
            </div>
          </template>
        </ElTableColumn>

        <ElTableColumn
          v-if="isColumnVisible('sourceUser')"
          label="来源用户"
          prop="sourceUser"
          min-width="180"
          :fixed="resolveColumnFixed('sourceUser')"
          sortable="custom"
          align="left"
          header-align="left"
          show-overflow-tooltip
        />

        <ElTableColumn
          v-if="isColumnVisible('content')"
          label="消息内容"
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
          label="接收时间"
          prop="sentAt"
          width="180"
          sortable="custom"
          align="left"
          header-align="left"
          show-overflow-tooltip
        />

        <ElTableColumn label="操作" width="80" fixed="right" align="center" header-align="center">
          <template #default="{ row }">
            <ElButton link type="primary" @click="openView(row)">查看</ElButton>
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

    <WechatReceiveDialog
      v-model="dialogVisible"
      v-model:form="formModel"
      :title="dialogTitle"
      :form-rules="formRules"
      :rich-text-min-height="richTextMinHeight"
      :sent-at="viewingSentAt"
      :user-avatar="viewingAvatar"
      :readonly="dialogReadonly"
    />
  </section>
</template>
