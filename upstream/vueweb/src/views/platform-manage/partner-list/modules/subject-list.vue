<script setup lang="ts">
import { onMounted, reactive, ref } from 'vue';
import {
  ElButton,
  ElCard,
  ElDatePicker,
  ElInput,
  ElOption,
  ElPagination,
  ElSelect,
  ElTable,
  ElTableColumn,
} from 'element-plus';
import { Refresh, Search } from '@element-plus/icons-vue';
import { formatDate } from '@/components/billing/billing-format';
import {
  HOLD_FLAGS,
  MEMBERSHIP_STATUS,
  PartnerStatusTag,
  SUBJECT_TYPES,
  handlePartnerError,
} from '@/components/partner';
import { fetchAdminRoleTypes, fetchAdminSubjects } from '@/service/api/partner-core';

/**
 * 伙伴列表：按角色、档位、状态、限制标记、到期区间筛选（P1 §9.1「伙伴管理（列表）」）。
 * 一行是一个主体（企业 / 个体户 / 自然人），身份列逐个列出该主体的各角色身份。
 */
defineOptions({ name: 'PartnerSubjectList' });

const emit = defineEmits<{ open: [id: number] }>();

const loading = ref(false);
const rows = ref<Api.PartnerCore.SubjectRow[]>([]);
const total = ref(0);
const roleTypes = ref<Api.PartnerCore.RoleType[]>([]);
const expireRange = ref<[string, string] | null>(null);

const query = reactive<Api.PartnerCore.SubjectQuery>({
  keyword: '',
  role_type: '',
  plan: '',
  status: '',
  flag: '',
  page: 1,
  per_page: 20,
});

const statusOptions = Object.entries(MEMBERSHIP_STATUS).map(([value, m]) => ({ value, label: m.label }));
const flagOptions = Object.entries(HOLD_FLAGS).map(([value, m]) => ({ value, label: m.label }));

async function load() {
  loading.value = true;
  try {
    // 空串不传，避免后端把 '' 当成筛选值
    const params: Api.PartnerCore.SubjectQuery = { page: query.page, per_page: query.per_page };
    if (query.keyword) params.keyword = query.keyword.trim();
    if (query.role_type) params.role_type = query.role_type;
    if (query.plan) params.plan = query.plan.trim();
    if (query.status) params.status = query.status;
    if (query.flag) params.flag = query.flag;
    if (expireRange.value) {
      params.expire_from = expireRange.value[0];
      params.expire_to = expireRange.value[1];
    }
    const res = await fetchAdminSubjects(params);
    rows.value = res.items;
    total.value = res.total;
  } catch (e) {
    handlePartnerError(e, '伙伴列表加载失败');
    rows.value = [];
    total.value = 0;
  } finally {
    loading.value = false;
  }
}

function onRow(row: Api.PartnerCore.SubjectRow) {
  emit('open', row.id);
}

function search() {
  query.page = 1;
  load();
}

function reset() {
  Object.assign(query, { keyword: '', role_type: '', plan: '', status: '', flag: '', page: 1 });
  expireRange.value = null;
  load();
}

function onPage(p: number) {
  query.page = p;
  load();
}

function onSize(s: number) {
  query.per_page = s;
  query.page = 1;
  load();
}

onMounted(async () => {
  load();
  try {
    roleTypes.value = await fetchAdminRoleTypes();
  } catch {
    // 角色下拉拿不到不影响列表，筛选框留空即可
    roleTypes.value = [];
  }
});
</script>

<template>
  <ElCard class="card-wrapper" shadow="never">
    <div class="page-head">
      <div>
        <h1 class="page-title">伙伴列表</h1>
        <p class="page-subtitle">查看全部合作伙伴主体与身份，点击一行进入详情处理标记、冻结、强制退出与违约账单。</p>
      </div>
      <ElButton :icon="Refresh" :loading="loading" @click="load">刷新</ElButton>
    </div>

    <div class="toolbar">
      <ElInput
        v-model="query.keyword"
        :prefix-icon="Search"
        clearable
        placeholder="名称 / 企业 ID / 信用代码"
        class="w-240px"
        @keyup.enter="search"
        @clear="search"
      />
      <ElSelect v-model="query.role_type" clearable placeholder="角色类型" class="w-150px" @change="search">
        <ElOption v-for="r in roleTypes" :key="r.code" :label="r.name" :value="r.code" />
      </ElSelect>
      <ElInput v-model="query.plan" clearable placeholder="套餐编码" class="w-140px" @keyup.enter="search" @clear="search" />
      <ElSelect v-model="query.status" clearable placeholder="身份状态" class="w-130px" @change="search">
        <ElOption v-for="o in statusOptions" :key="o.value" :label="o.label" :value="o.value" />
      </ElSelect>
      <ElSelect v-model="query.flag" clearable placeholder="限制标记" class="w-140px" @change="search">
        <ElOption v-for="o in flagOptions" :key="o.value" :label="o.label" :value="o.value" />
      </ElSelect>
      <ElDatePicker
        v-model="expireRange"
        type="daterange"
        value-format="YYYY-MM-DD"
        start-placeholder="到期从"
        end-placeholder="到期至"
        class="!w-260px"
        @change="search"
      />
      <ElButton type="primary" @click="search">查询</ElButton>
      <ElButton @click="reset">重置</ElButton>
    </div>

    <ElTable v-loading="loading" :data="rows" border stripe class="clickable" @row-click="onRow">
      <ElTableColumn label="伙伴主体" min-width="200">
        <template #default="{ row }">
          <div class="cell-main">{{ row.name }}</div>
          <div class="muted">
            {{ SUBJECT_TYPES[row.subject_type as Api.PartnerCore.SubjectType] ?? row.subject_type }}
            <template v-if="row.company_id"> · 企业 ID {{ row.company_id }}</template>
          </div>
        </template>
      </ElTableColumn>
      <ElTableColumn label="主体状态" width="110">
        <template #default="{ row }">
          <PartnerStatusTag kind="subject" :status="row.status" plain />
        </template>
      </ElTableColumn>
      <ElTableColumn label="身份" min-width="360">
        <template #default="{ row }">
          <div v-if="!row.memberships?.length" class="muted">—</div>
          <div v-for="m in row.memberships" :key="m.id" class="ms-line">
            <span class="ms-line__name">{{ m.role_type_name }}<template v-if="m.plan_name"> · {{ m.plan_name }}</template></span>
            <PartnerStatusTag :status="m.status" :flags="m.flags" plain />
            <span v-if="m.expires_at" class="muted">到期 {{ formatDate(m.expires_at) }}</span>
          </div>
        </template>
      </ElTableColumn>
      <ElTableColumn label="评分" width="80" align="center">
        <template #default="{ row }">{{ row.score ?? '—' }}</template>
      </ElTableColumn>
      <ElTableColumn label="首次入驻" width="120">
        <template #default="{ row }">{{ formatDate(row.first_joined_at) }}</template>
      </ElTableColumn>
    </ElTable>

    <div class="pager">
      <ElPagination
        :current-page="query.page"
        :page-size="query.per_page"
        :total="total"
        :page-sizes="[20, 50, 100]"
        layout="total, sizes, prev, pager, next"
        background
        @current-change="onPage"
        @size-change="onSize"
      />
    </div>
  </ElCard>
</template>

<style scoped>
.page-head {
  display: flex;
  align-items: flex-start;
  justify-content: space-between;
  gap: 12px;
  margin-bottom: 14px;
}

.page-title {
  margin: 0;
  font-size: 18px;
  font-weight: 700;
  color: var(--el-text-color-primary);
}

.page-subtitle {
  margin: 4px 0 0;
  font-size: 13px;
  color: var(--el-text-color-secondary);
}

.toolbar {
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  gap: 10px;
  margin-bottom: 10px;
}

.pager {
  display: flex;
  justify-content: flex-end;
  margin-top: 12px;
}

.cell-main {
  font-weight: 500;
}

.muted {
  font-size: 12px;
  color: var(--el-text-color-secondary);
}

.ms-line {
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  gap: 6px;
  padding: 2px 0;
}

.ms-line__name {
  font-size: 13px;
  color: var(--el-text-color-primary);
}

.clickable :deep(.el-table__row) {
  cursor: pointer;
}
</style>
