<script setup lang="ts">
import { computed, onMounted, ref, watch } from 'vue';
import { useRouter } from 'vue-router';
import { ElButton, ElIcon } from 'element-plus';
import { ArrowRight, Medal } from '@element-plus/icons-vue';
import { formatCents, formatDate, remainingDays } from '@/components/billing/billing-format';
import { fetchPartnerRoleTypes, fetchPartnerTodos } from '@/service/api/partner-core';
import PartnerStatusTag from './partner-status-tag.vue';
import { openPartnerCenter, openPendingApplication, openRejectedApplication, usePartnerEntry } from './use-partner-entry';

/**
 * 首页「成为合作伙伴 / 伙伴状态」卡片（12 §1、P6 B.2.1；由 overlay/patches.d/77-partner-entry.mjs 插进首页）。
 *   - 不是伙伴的企业超管（非平台企业）：可申请的角色 + 「查看可申请的角色」→ partner-join
 *   - 申请 / 入驻办理中：身份状态 + 「继续入驻申请」（只能看的人是「查看入驻进度」）→ 那张申请
 *   - 已是伙伴：每个身份的状态、标记、到期，待办数 → 合作伙伴中心
 *   - 其他人 / partner-service 不可用：整张卡不渲染
 */
defineOptions({ name: 'PartnerHomeCard' });

const router = useRouter();
const entry = usePartnerEntry();
const roles = ref<Api.PartnerCore.RoleType[]>([]);
const todoCount = ref<number | null>(null);

const mode = computed<'apply' | 'status' | null>(() => {
  if (entry.pendingEntry.value || entry.canEnterCenter.value) return 'status';
  if (entry.canApply.value || entry.rejectionEntry.value?.cooling) return 'apply';
  return null;
});

/** 上次申请被驳回：先说清原因和何时能再申请 */
const rejection = computed(() => entry.rejectionEntry.value);

const memberships = computed(() => entry.openMemberships.value.slice(0, 3));

/** 卡片上只提示最紧急的一件事 */
const alert = computed(() => {
  const ms = entry.openMemberships.value;
  const flagged = ms.find((m) => m.flags.length);
  if (ms.some((m) => m.status === 'SUSPENDED')) return '有身份已暂停，续费后恢复';
  if (ms.some((m) => m.status === 'GRACE')) return '有身份已到期，宽限期内请尽快续费';
  if (flagged) return '有身份带限制标记，请到合作伙伴中心查看';
  const soon = ms.find((m) => m.status === 'ACTIVE' && (remainingDays(m.expires_at) ?? 999) <= 30);
  if (soon) return `${soon.role_type_name} 将在 ${remainingDays(soon.expires_at)} 天后到期`;
  return '';
});

async function loadExtras() {
  if (mode.value === 'apply' && !roles.value.length) {
    try {
      roles.value = (await fetchPartnerRoleTypes()).filter((r) => r.self_apply !== false).slice(0, 3);
    } catch {
      roles.value = [];
    }
  }
  if (mode.value === 'status' && todoCount.value === null) {
    if (typeof entry.me.value?.todo_count === 'number') {
      todoCount.value = entry.me.value.todo_count;
      return;
    }
    try {
      todoCount.value = (await fetchPartnerTodos({ status: 'OPEN' })).length;
    } catch {
      todoCount.value = null;
    }
  }
}

onMounted(() => {
  entry.load().then(loadExtras);
});
watch(mode, loadExtras);

function minPrice(r: Api.PartnerCore.RoleType & { min_price_cents?: number | null }): string {
  const v = r.min_price_cents;
  if (v === null || v === undefined) return '';
  return v <= 0 ? '年费 0 元起' : `年费 ${formatCents(v)} 起`;
}

function goJoin() {
  router.push({ name: 'partner-join' as never }).catch(() => undefined);
}

function goCenter() {
  if (entry.pendingEntry.value) openPendingApplication(entry.pendingEntry.value);
  else openPartnerCenter();
}
</script>

<template>
  <section v-if="mode" class="phc" :class="`is-${mode}`">
    <div class="phc__icon"><ElIcon :size="22"><Medal /></ElIcon></div>

    <template v-if="mode === 'apply'">
      <div class="phc__body">
        <h3 class="phc__title">{{ rejection?.cooling ? '入驻申请未通过' : '成为合作伙伴' }}</h3>
        <p v-if="rejection" class="phc__desc">
          {{ rejection.cooling ? '' : '上次申请未通过，' }}原因：{{ rejection.reason }}。{{ rejection.cooling ? `${rejection.until}以后可以再申请。` : '现在可以重新申请。' }}
        </p>
        <p v-else class="phc__desc">入驻服务商名录、承接企业的搭建与数据维护委托，获得专属资源加成与入驻礼包。</p>
        <ul v-if="roles.length && !rejection" class="phc__roles">
          <li v-for="r in roles" :key="r.code">
            <strong>{{ r.name }}</strong>
            <small>{{ minPrice(r) || r.description || '' }}</small>
          </li>
        </ul>
      </div>
      <ElButton v-if="rejection?.cooling" type="primary" plain class="phc__cta" @click="openRejectedApplication(rejection.no)">查看申请</ElButton>
      <ElButton v-else type="primary" class="phc__cta" @click="goJoin">
        查看可申请的角色
        <ElIcon class="ml-4px"><ArrowRight /></ElIcon>
      </ElButton>
    </template>

    <template v-else>
      <div class="phc__body">
        <h3 class="phc__title">
          伙伴状态
          <small v-if="todoCount">{{ todoCount }} 项待办</small>
        </h3>
        <ul class="phc__ms">
          <li v-for="m in memberships" :key="m.id">
            <strong>{{ m.role_type_name }}<template v-if="m.plan_name"> · {{ m.plan_name }}</template></strong>
            <PartnerStatusTag :status="m.status" :flags="m.flags" />
            <small v-if="m.expires_at">到期 {{ formatDate(m.expires_at) }}</small>
          </li>
        </ul>
        <p v-if="alert" class="phc__alert">{{ alert }}</p>
      </div>
      <ElButton type="primary" plain class="phc__cta" @click="goCenter">
        {{ entry.pendingEntry.value?.label ?? '合作伙伴中心' }}
        <ElIcon class="ml-4px"><ArrowRight /></ElIcon>
      </ElButton>
    </template>
  </section>
</template>

<style scoped lang="scss">
.phc {
  display: flex;
  align-items: center;
  gap: 18px;
  padding: 18px 24px;
  border-radius: 12px;
  border: 1px solid #e6ebf5;
  background: linear-gradient(100deg, #fffaf0 0%, #ffffff 55%);
  box-shadow: 0 1px 4px rgba(15, 23, 42, 0.03);

  &.is-status {
    background: linear-gradient(100deg, #f5f7ff 0%, #ffffff 55%);
  }

  &__icon {
    display: grid;
    flex: none;
    place-items: center;
    width: 44px;
    height: 44px;
    border-radius: 12px;
    color: #b45309;
    background: #fef3c7;
  }

  &.is-status &__icon {
    color: #4f46e5;
    background: #eef2ff;
  }

  &__body {
    flex: 1;
    min-width: 0;
  }

  &__title {
    display: flex;
    align-items: baseline;
    gap: 10px;
    margin: 0 0 4px;
    font-size: 16px;
    font-weight: 600;
    color: #1e293b;

    small {
      font-size: 12px;
      font-weight: 500;
      color: #dc2626;
    }
  }

  &__desc {
    margin: 0;
    font-size: 13px;
    color: #64748b;
  }

  &__roles,
  &__ms {
    display: flex;
    flex-wrap: wrap;
    gap: 8px 20px;
    margin: 10px 0 0;
    padding: 0;
    list-style: none;

    li {
      display: inline-flex;
      align-items: center;
      gap: 8px;
      font-size: 13px;
    }

    strong {
      font-weight: 600;
      color: #334155;
    }

    small {
      font-size: 12px;
      color: #64748b;
    }
  }

  &__alert {
    margin: 8px 0 0;
    font-size: 12px;
    color: #b45309;
  }

  &__cta {
    flex: none;
  }

  @media (max-width: 760px) {
    flex-wrap: wrap;

    &__cta {
      width: 100%;
    }
  }
}
</style>
