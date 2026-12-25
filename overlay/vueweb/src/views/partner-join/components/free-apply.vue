<script setup lang="ts">
import { computed, onMounted, ref } from 'vue';
import { ElAlert, ElButton, ElDialog, ElMessage, ElSkeleton, ElTag } from 'element-plus';
import { createApplication, newIdempotencyKey, showPartnerError } from '@/service/api/partner-flow';
import { fetchPartnerMe } from '@/service/api/partner-core';
import { canHandleApplication, canViewApplication, rejectionEntryOf } from '@/components/partner/partner-pending';
import { openPartnerCenter, syncPartnerEntry } from '@/components/partner/use-partner-entry';
import {
  TIER_TAG,
  type EntitlementDef,
  type TierCatalogData,
  entitlementText,
  fetchTierCatalog,
  rateText,
} from '@/service/api/partner-tier';

/**
 * 服务商体系 V2（product/20 V6）：合作伙伴免费申请。
 * 合作伙伴身份不收年费、保证金、预存款；申请流程 = 填资料 → 签合作协议 → 平台审核，通过即为「基础合作伙伴」。
 * 之后按过去 12 个月的有效推广组织数自动晋级（成长 / 核心 / 战略），分成比例随等级提高。
 * 申请按钮只发起 PARTNER / PT_BASIC；能否申请以后端为准（已是伙伴、已有在办申请等后端会拒绝并给出原因）。
 */
defineOptions({ name: 'PartnerFreeApply' });

const emit = defineEmits<{ open: [no: string] }>();

const ROLE = 'PARTNER';
const PLAN = 'PT_BASIC';

const loading = ref(true);
const catalog = ref<TierCatalogData | null>(null);
const partner = ref<Api.PartnerCore.Membership | null>(null);
const me = ref<Api.PartnerCore.Me | null>(null);
const confirmVisible = ref(false);
const submitting = ref(false);
let key = newIdempotencyKey();

/** 卡片上展示的权益（其余在对比表里） */
const HIGHLIGHT = ['p_concurrent_delegations', 'p_sandbox_systems', 'p_pool_monthly_claims', 'p_market_listings', 'p_directory_pin_weight', 'p_support_level'];

const defs = computed(() => {
  const m: Record<string, EntitlementDef> = {};
  (catalog.value?.entitlement_defs ?? []).forEach((d) => {
    m[d.key] = d;
  });
  return m;
});
const highlight = computed(() => HIGHLIGHT.filter((k) => defs.value[k]));

const OPEN = ['APPLYING', 'ONBOARDING', 'ACTIVE', 'GRACE', 'SUSPENDED', 'DEACTIVATED', 'EXITING'];
/** 上次被驳回：原因、何时可再申请；期限没到时不给申请按钮（能不能申请仍以后端为准） */
const rejection = computed(() => rejectionEntryOf(me.value));
const state = computed(() => {
  const m = partner.value;
  if (!m && rejection.value?.cooling) return { can: false, text: `${rejection.value.until}以后可以再申请`, wait: true };
  if (!m) return { can: true, text: '' };
  if (m.status === 'APPLYING' || m.status === 'ONBOARDING') {
    // 普通员工打开申请详情会被后端拒绝，这里不给按钮，直接说找谁
    if (!canViewApplication(me.value)) return { can: false, text: '本企业的合作伙伴申请正在办理中，请联系企业超级管理员办理' };
    return {
      can: false,
      text: '你的合作伙伴申请正在办理中',
      resume: m.current_flow_instance_no ?? null,
      resumeText: canHandleApplication(me.value) ? '继续办理' : '查看办理进度',
    };
  }
  return { can: false, text: '你已经是合作伙伴', center: true };
});

async function load() {
  loading.value = true;
  try {
    const [c, mine] = await Promise.allSettled([fetchTierCatalog(), fetchPartnerMe()]);
    if (c.status === 'fulfilled') catalog.value = c.value;
    else showPartnerError(c.reason, '合作等级加载失败');
    me.value = mine.status === 'fulfilled' ? mine.value : null;
    const ms = me.value?.memberships ?? [];
    partner.value = ms.find((m) => m.role_type_code === ROLE && OPEN.includes(m.status)) ?? null;
  } finally {
    loading.value = false;
  }
}

onMounted(load);

function openConfirm() {
  key = newIdempotencyKey();
  confirmVisible.value = true;
}

async function submit() {
  submitting.value = true;
  try {
    const r = await createApplication({ role_id: ROLE, tier_id: PLAN, purpose: 'onboard' }, key);
    confirmVisible.value = false;
    if (r.instance_no) {
      ElMessage.success('申请已发起，请按步骤填写资料并签署合作协议');
      emit('open', r.instance_no);
    } else {
      ElMessage.success('已提交，流程生成后可在「我的申请」中查看办理进度');
      load();
    }
  } catch (e) {
    showPartnerError(e, '发起申请失败');
  } finally {
    submitting.value = false;
    // 头像 / 首页入口和菜单要跟着变，否则退出去再回来就找不到入口。报错时也读一次：可能身份已建好、只是没取到流程，或早有在办的申请
    void syncPartnerEntry();
  }
}

function goCenter() {
  openPartnerCenter();
}
</script>

<template>
  <div class="fa">
    <ElSkeleton v-if="loading" :rows="6" animated />
    <template v-else>
      <div class="fa-intro">
        <div>
          <h3>免费成为合作伙伴</h3>
          <p>
            不收年费、保证金、预存款。填写资料、签署合作协议、平台审核通过后即为「基础合作伙伴」；之后按过去
            {{ catalog?.window_months ?? 12 }} 个月推广的有效组织数自动晋级，分成比例和权益随等级提高。
          </p>
        </div>
        <div class="fa-intro__action">
          <ElButton v-if="state.can" type="primary" size="large" @click="openConfirm">免费申请</ElButton>
          <template v-else>
            <ElTag :type="state.wait ? 'info' : 'success'" size="large">{{ state.text }}</ElTag>
            <ElButton v-if="state.resume" type="primary" link @click="emit('open', state.resume)">{{ state.resumeText }}</ElButton>
            <ElButton v-if="state.center" type="primary" link @click="goCenter">去合作伙伴中心</ElButton>
          </template>
        </div>
      </div>

      <ElAlert v-if="rejection" :type="rejection.cooling ? 'error' : 'warning'" :closable="false" show-icon class="mb-16px">
        <template #title>
          {{ rejection.cooling ? `入驻申请未通过，${rejection.until}以后可以再申请` : '上次入驻申请未通过，现在可以重新申请' }}
          <ElButton link type="primary" @click="emit('open', rejection.no)">查看那次申请</ElButton>
        </template>
        原因：{{ rejection.reason }}
      </ElAlert>

      <div v-if="catalog" class="fa-grid">
        <article v-for="t in catalog.tiers" :key="t.code" class="fa-tier" :class="`is-${t.code.toLowerCase()}`">
          <header>
            <ElTag :type="TIER_TAG[t.code] ?? 'info'" effect="dark" round>{{ t.name }}</ElTag>
            <span class="fa-tier__th">{{ t.min_effective_clients > 0 ? `有效推广组织 ≥ ${t.min_effective_clients} 家` : '申请通过即可' }}</span>
          </header>
          <dl class="fa-rates">
            <div>
              <dt>首购分成</dt>
              <dd>{{ rateText(t.first_rate_bp) }}</dd>
            </div>
            <div>
              <dt>续费分成</dt>
              <dd>{{ rateText(t.renew_rate_bp) }}</dd>
            </div>
            <div>
              <dt>应用分成</dt>
              <dd>{{ rateText(t.app_rate_bp) }}</dd>
            </div>
          </dl>
          <ul class="fa-ents">
            <li v-for="k in highlight" :key="k">
              <span>{{ defs[k].name }}</span>
              <b>{{ entitlementText(defs[k], t.entitlements?.[k]) }}</b>
            </li>
          </ul>
          <p v-if="t.description" class="fa-tier__desc">{{ t.description }}</p>
        </article>
      </div>
      <ElAlert type="info" :closable="false" show-icon class="mt-12px">
        <template #title>
          晋级即时生效；连续低于当前等级门槛时，月度复核会先发降级通知，宽限 {{ catalog?.downgrade_grace_days ?? 30 }} 天后仍不达标才降级。
          分成比例以平台公布的规则为准。
        </template>
      </ElAlert>
    </template>

    <ElDialog v-model="confirmVisible" title="免费申请成为合作伙伴" width="min(480px, 96vw)" append-to-body>
      <p class="fa-confirm">申请流程：① 填写合作伙伴资料 → ② 阅读并签署合作协议 → ③ 平台审核。全程免费，审核通过后即为基础合作伙伴。</p>
      <template #footer>
        <ElButton @click="confirmVisible = false">取消</ElButton>
        <ElButton type="primary" :loading="submitting" @click="submit">开始申请</ElButton>
      </template>
    </ElDialog>
  </div>
</template>

<style scoped lang="scss">
.fa-intro {
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  justify-content: space-between;
  gap: 16px;
  padding: 16px 20px;
  margin-bottom: 16px;
  border-radius: 10px;
  background: var(--el-color-primary-light-9);

  // 手机上放不下时，按钮 / 日期换到下一行，不把说明文字挤成一窄条
  > div:first-child {
    flex: 1 1 240px;
    min-width: 0;
  }

  h3 {
    margin: 0;
    font-size: 16px;
    font-weight: 600;
  }

  p {
    margin: 6px 0 0;
    font-size: 13px;
    line-height: 1.6;
    color: var(--el-text-color-regular);
  }

  &__action {
    display: flex;
    flex: none;
    flex-wrap: wrap;
    align-items: center;
    max-width: 100%;
    gap: 8px;
  }
}

.fa-grid {
  display: grid;
  grid-template-columns: repeat(auto-fill, minmax(230px, 1fr));
  gap: 16px;
}

.fa-tier {
  display: flex;
  flex-direction: column;
  padding: 16px;
  border: 1px solid var(--el-border-color-light);
  border-radius: 10px;
  background: var(--el-bg-color);

  header {
    display: flex;
    flex-direction: column;
    align-items: flex-start;
    gap: 8px;
  }

  &__th {
    font-size: 13px;
    color: var(--el-text-color-secondary);
  }

  &__desc {
    margin: 10px 0 0;
    font-size: 12px;
    color: var(--el-text-color-secondary);
  }
}

.fa-rates {
  display: grid;
  grid-template-columns: repeat(3, 1fr);
  gap: 8px;
  margin: 14px 0;

  div {
    padding: 8px 0;
    text-align: center;
    border-radius: 6px;
    background: var(--el-fill-color-lighter);
  }

  dt {
    font-size: 12px;
    color: var(--el-text-color-secondary);
  }

  dd {
    margin: 4px 0 0;
    font-size: 18px;
    font-weight: 700;
    color: var(--el-color-primary);
  }
}

.fa-ents {
  margin: 0;
  padding: 0;
  list-style: none;

  li {
    display: flex;
    justify-content: space-between;
    padding: 5px 0;
    font-size: 13px;
    border-bottom: 1px dashed var(--el-border-color-lighter);

    &:last-child {
      border-bottom: 0;
    }

    span {
      color: var(--el-text-color-regular);
    }
  }
}

.fa-confirm {
  margin: 0;
  line-height: 1.7;
}
</style>
