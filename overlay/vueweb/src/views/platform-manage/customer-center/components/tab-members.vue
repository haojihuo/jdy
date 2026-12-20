<script setup lang="ts">
import { computed, onMounted, ref } from 'vue';
import { ElPagination, ElTable, ElTableColumn, ElTag } from 'element-plus';
import { fetchAccounts, fetchTab } from '@/service/api/customer-center';
import { DASH, MEMBER_LEVEL, formatNum, formatTime, maskMobile } from '../customer-center-utils';
import SectionBlock from './section-block.vue';
import TabState from './tab-state.vue';
import { useResult, useTabEnvelope } from './use-tab-data';

/**
 * 成员与组织（C0 §4.5 members：users / company 区块 + 上游 accounts）。
 * 姓名 / 级别来自上游 accounts（仅平台超管；平台管理员会 403 → 该区块「暂不可用」，其余照常）。
 * **手机号一律 maskMobile 后再展示**（accounts 给的是原值）；本波不提供「显示明文」（L2，第二波）。
 */
defineOptions({ name: 'CustomerCenterTabMembers' });

const props = defineProps<{ companyId: number }>();

const t = useTabEnvelope(() => fetchTab(props.companyId, 'members'));
const acc = useResult(() => fetchAccounts(props.companyId));

const users = computed(() => t.section<Api.CustomerCenter.UsersInventory>('users'));
const company = computed(() => t.section<Api.CustomerCenter.CompanyStats>('company'));

const STATUS: Record<string, { text: string; type: 'success' | 'info' | 'warning' }> = {
  active: { text: '正常', type: 'success' },
  frozen: { text: '已冻结', type: 'warning' },
};

/** 以 accounts 为主（有姓名），按 user_id 合并 users 的状态 / 加入 / 最近进入；accounts 不可用时只列 users */
const rows = computed(() => {
  const byUser = new Map((users.value?.members ?? []).map((m) => [Number(m.user_id), m]));
  const accounts = acc.data.value?.items;
  if (accounts) {
    return accounts.map((a) => {
      const u = byUser.get(Number(a.user_id));
      return {
        user_id: a.user_id,
        name: a.display_name || DASH,
        mobile: maskMobile(a.mobile),
        level: MEMBER_LEVEL[a.permission_level] ?? a.permission_level ?? DASH,
        is_admin: a.permission_level === 'super_admin' || a.permission_level === 'admin',
        status: u?.member_status ?? null,
        joined_at: u?.joined_at ?? null,
        last_entered_at: u?.last_entered_at ?? null,
      };
    });
  }
  return (users.value?.members ?? []).map((m) => ({
    user_id: m.user_id,
    name: DASH,
    mobile: DASH,
    level: m.is_owner ? '超管' : DASH,
    is_admin: !!m.is_owner,
    status: m.member_status,
    joined_at: m.joined_at,
    last_entered_at: m.last_entered_at,
  }));
});

const page = ref(1);
const pageSize = ref(20);
const pageRows = computed(() => rows.value.slice((page.value - 1) * pageSize.value, page.value * pageSize.value));

function reload() {
  void t.load();
  void acc.load();
}

onMounted(reload);
defineExpose({ reload });
</script>

<template>
  <TabState :loading="t.loading.value" :loaded="t.loaded.value" :reason="t.reason.value" :failed="t.failed.value" @retry="reload">
    <div class="cc-cards mb-12px">
      <div class="cc-card">
        <div class="cc-stat-label">成员 / 上限</div>
        <div class="cc-stat-value">{{ formatNum(company?.members ?? users?.summary?.members_active) }} / {{ company?.max_employees ?? '不限' }}</div>
      </div>
      <div class="cc-card">
        <div class="cc-stat-label">管理员（含超管）</div>
        <div class="cc-stat-value">{{ formatNum(company?.admins) }}</div>
      </div>
      <div class="cc-card">
        <div class="cc-stat-label">部门</div>
        <div class="cc-stat-value">{{ formatNum(company?.depts) }}</div>
      </div>
      <div class="cc-card">
        <div class="cc-stat-label">冻结成员</div>
        <div class="cc-stat-value">{{ formatNum(users?.summary?.members_frozen) }}</div>
      </div>
      <div class="cc-card">
        <div class="cc-stat-label">最近进入</div>
        <div class="cc-stat-value text-14px">{{ formatTime(users?.summary?.last_entered_at) }}</div>
      </div>
    </div>

    <SectionBlock v-if="!users" :env="t.data.value" section-key="users" title="成员关系" />
    <SectionBlock title="成员列表（手机号已脱敏）" :result="acc.loaded.value ? { available: true, data: rows } : null">
      <div v-if="acc.reason.value" class="cc-muted mb-6px">成员姓名 / 手机暂不可用（{{ acc.reason.value }}），下表只列成员关系。</div>
      <ElTable v-loading="acc.loading.value" :data="pageRows" border stripe size="small" class="cc-members-table" empty-text="没有成员">
        <ElTableColumn label="姓名" min-width="110" prop="name" />
        <ElTableColumn label="手机号（脱敏）" width="140">
          <template #default="{ row }"><span class="cc-masked-mobile">{{ row.mobile }}</span></template>
        </ElTableColumn>
        <ElTableColumn label="级别" width="90">
          <template #default="{ row }">
            <ElTag size="small" :type="row.is_admin ? 'primary' : 'info'" effect="plain">{{ row.level }}</ElTag>
          </template>
        </ElTableColumn>
        <ElTableColumn label="状态" width="90">
          <template #default="{ row }">
            <ElTag v-if="row.status" size="small" :type="STATUS[row.status]?.type ?? 'info'">{{ STATUS[row.status]?.text ?? row.status }}</ElTag>
            <span v-else class="cc-muted">{{ DASH }}</span>
          </template>
        </ElTableColumn>
        <ElTableColumn label="加入时间" width="160">
          <template #default="{ row }">{{ formatTime(row.joined_at) }}</template>
        </ElTableColumn>
        <ElTableColumn label="最近进入" width="160">
          <template #default="{ row }">{{ formatTime(row.last_entered_at) }}</template>
        </ElTableColumn>
      </ElTable>
      <div class="flex justify-end mt-10px">
        <ElPagination v-model:current-page="page" v-model:page-size="pageSize" :total="rows.length" :page-sizes="[20, 50, 100]" layout="total, sizes, prev, pager, next" small />
      </div>
    </SectionBlock>
  </TabState>
</template>
