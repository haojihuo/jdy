<script setup lang="ts">
import { computed, ref, watch } from 'vue';
import { ElMessage } from 'element-plus';
import type {
  PlatformCustomerAccountItemDto,
  PlatformCustomerAccountsDto,
  PlatformCustomerListItemDto,
} from '@/service/api/platform-customers';
import {
  extractPlatformCustomerErrorMessage,
  fetchPlatformCustomerAccounts,
} from '@/service/api/platform-customers';
import StandardDialog from '@/components/common/standard-dialog.vue';

const props = defineProps<{
  item: PlatformCustomerListItemDto | null;
}>();

const visible = defineModel<boolean>({ required: true });

const PAGE_SIZE = 10;

const loading = ref(false);
const data = ref<PlatformCustomerAccountsDto | null>(null);
const page = ref(1);

/** UI copy via unicode escapes to avoid source-file encoding corruption */
const UI = {
  title: '\u4F01\u4E1A\u8D26\u53F7',
  name: '\u59D3\u540D',
  wechat: '\u5FAE\u4FE1',
  phone: '\u7535\u8BDD',
  role: '\u89D2\u8272',
  remark: '\u5907\u6CE8',
  confirm: '\u786E\u5B9A',
  pendingName: '\u5F85\u8BBE\u7F6E',
  wechatBound: '\u5DF2\u7ED1\u5B9A',
  wechatUnbound: '\u672A\u7ED1\u5B9A',
  empty: '\u6682\u65E0\u8D26\u53F7',
  loadFailed: '\u52A0\u8F7D\u4F01\u4E1A\u8D26\u53F7\u5931\u8D25',
  tableAria: '\u4F01\u4E1A\u8D26\u53F7\u5217\u8868',
  roleSuper: '\u8D85\u7EA7\u7BA1\u7406\u5458',
  roleAdmin: '\u7BA1\u7406\u5458',
  roleEmployee: '\u5458\u5DE5',
  totalPrefix: '\u5171',
  totalSuffix: '\u6761',
} as const;

const ROLE_LABEL: Record<string, string> = {
  super_admin: UI.roleSuper,
  admin: UI.roleAdmin,
  employee: UI.roleEmployee,
};

function buildSummary(s: {
  total: number;
  super_admin_count: number;
  admin_count: number;
  employee_count: number;
}) {
  return (
    `\u5F53\u524D\u4F01\u4E1A\u5171 ${s.total} \u4E2A\u8D26\u53F7\uFF0C` +
    `\u5176\u4E2D\u8D85\u7EA7\u7BA1\u7406\u5458 ${s.super_admin_count} \u4E2A\u3001` +
    `\u7BA1\u7406\u5458 ${s.admin_count} \u4E2A\u3001` +
    `\u5458\u5DE5 ${s.employee_count} \u4E2A\u3002`
  );
}

const summaryText = computed(() => {
  const s = data.value?.summary;
  if (!s) {
    return buildSummary({
      total: 0,
      super_admin_count: 0,
      admin_count: 0,
      employee_count: 0,
    });
  }
  return buildSummary(s);
});

const allRows = computed(() => data.value?.items ?? []);

const total = computed(() => allRows.value.length);

const pagedRows = computed(() => {
  const start = (page.value - 1) * PAGE_SIZE;
  return allRows.value.slice(start, start + PAGE_SIZE);
});

const totalLabel = computed(() => `${UI.totalPrefix} ${total.value} ${UI.totalSuffix}`);

function displayName(row: PlatformCustomerAccountItemDto) {
  return row.display_name?.trim() || UI.pendingName;
}

function wechatLabel(row: PlatformCustomerAccountItemDto) {
  return row.wechat_bound ? UI.wechatBound : UI.wechatUnbound;
}

function roleLabel(level: string) {
  return ROLE_LABEL[level] || level || '-';
}

function roleClass(level: string) {
  if (level === 'super_admin') return 'role-tag--super';
  if (level === 'admin') return 'role-tag--admin';
  return 'role-tag--employee';
}

async function loadAccounts() {
  if (!props.item) {
    data.value = null;
    page.value = 1;
    return;
  }
  loading.value = true;
  try {
    data.value = await fetchPlatformCustomerAccounts(props.item.company_id);
    page.value = 1;
  } catch (error) {
    data.value = null;
    page.value = 1;
    ElMessage.error(extractPlatformCustomerErrorMessage(error) || UI.loadFailed);
  } finally {
    loading.value = false;
  }
}

watch(
  () => visible.value,
  (open) => {
    if (!open) return;
    data.value = null;
    page.value = 1;
    loadAccounts();
  },
);
</script>

<template>
  <StandardDialog
    v-model="visible"
    width="760px"
    top="8vh"
    :show-fullscreen="false"
    class="customer-accounts-dialog"
  >
    <template #title>
      <div class="customer-dialog__title-wrap">
        <div class="customer-dialog__title">{{ UI.title }}</div>
        <div class="customer-dialog__subtitle">{{ item?.company_name || '-' }}</div>
      </div>
    </template>

    <div v-loading="loading" class="customer-dialog__body accounts-body">
      <div class="accounts-hint">{{ summaryText }}</div>

      <div class="accounts-table-wrap">
        <table class="accounts-table" :aria-label="UI.tableAria">
          <thead>
            <tr>
              <th>{{ UI.name }}</th>
              <th>{{ UI.wechat }}</th>
              <th>{{ UI.phone }}</th>
              <th>{{ UI.role }}</th>
              <th>{{ UI.remark }}</th>
            </tr>
          </thead>
          <tbody>
            <tr v-for="row in pagedRows" :key="row.iam_user_id">
              <td>{{ displayName(row) }}</td>
              <td>{{ wechatLabel(row) }}</td>
              <td>{{ row.mobile || '-' }}</td>
              <td>
                <span class="role-tag" :class="roleClass(row.permission_level)">
                  {{ roleLabel(row.permission_level) }}
                </span>
              </td>
              <td>{{ row.remark || '-' }}</td>
            </tr>
            <tr v-if="!loading && total === 0">
              <td colspan="5" class="accounts-empty">{{ UI.empty }}</td>
            </tr>
          </tbody>
        </table>
      </div>

      <div v-if="total > 0" class="accounts-pager">
        <span class="accounts-pager__total">{{ totalLabel }}</span>
        <ElPagination
          v-model:current-page="page"
          :page-size="PAGE_SIZE"
          :total="total"
          layout="prev, pager, next"
          background
          small
        />
      </div>
    </div>

    <template #footer>
      <div class="customer-dialog__footer">
        <button
          class="customer-dialog__btn customer-dialog__btn--primary"
          type="button"
          @click="visible = false"
        >
          {{ UI.confirm }}
        </button>
      </div>
    </template>
  </StandardDialog>
</template>

<style scoped lang="scss">
@use './customer-dialog.scss';

.accounts-body {
  display: flex;
  flex-direction: column;
  gap: 16px;
}

.accounts-hint {
  padding: 12px 14px;
  border: 1px dashed #d5dbe8;
  border-radius: 8px;
  background: #f7f8fb;
  color: #6b7280;
  font-size: 13px;
  line-height: 1.6;
}

.accounts-table-wrap {
  overflow: auto;
  border: 1px solid #e8edf5;
  border-radius: 8px;
}

.accounts-pager {
  display: flex;
  align-items: center;
  justify-content: flex-end;
  gap: 12px;
  padding-top: 4px;
}

.accounts-pager__total {
  font-size: 13px;
  color: #8a92a4;
  white-space: nowrap;
}

.accounts-table {
  width: 100%;
  border-collapse: collapse;
  table-layout: fixed;
}

.accounts-table th,
.accounts-table td {
  padding: 14px 16px;
  text-align: left;
  font-size: 13px;
  line-height: 1.4;
  border-bottom: 1px solid #eef2f7;
  word-break: break-all;
}

.accounts-table th {
  background: #f5f7fb;
  color: #6b7280;
  font-weight: 600;
}

.accounts-table tbody tr:last-child td {
  border-bottom: 0;
}

.accounts-empty {
  text-align: center !important;
  color: #9aa3b5;
  padding: 28px 16px !important;
}

.role-tag {
  display: inline-flex;
  align-items: center;
  height: 24px;
  padding: 0 10px;
  border-radius: 999px;
  font-size: 12px;
  font-weight: 600;
  white-space: nowrap;
}

.role-tag--super,
.role-tag--admin {
  background: rgba(124, 92, 252, 0.12);
  color: #6d5efc;
}

.role-tag--employee {
  background: rgba(100, 116, 139, 0.12);
  color: #64748b;
}
</style>
