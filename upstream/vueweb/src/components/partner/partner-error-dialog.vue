<script setup lang="ts">
import { computed, ref } from 'vue';
import { ElButton, ElDialog, ElIcon, ElTag } from 'element-plus';
import { CircleCheckFilled, CircleCloseFilled, Lock, Odometer, Top, WarningFilled } from '@element-plus/icons-vue';
import { router } from '@/router';
import { safeOpenUrl } from '@/utils/jdy2-safe-url';
import { capabilityName, holdFlagMeta } from './partner-dict';
import type { PartnerErrorPayload } from './use-partner-error';

/**
 * 合作伙伴业务码对话框（use-partner-error.ts 用独立小 app 挂到 body，所以直接用 router 单例跳转）。
 *   ELIGIBILITY_NOT_MET     逐条门槛：名称、要求、实际、是否通过、「去完成」
 *   PARTNER_QUOTA_EXCEEDED  权益名、上限、已用 + 「升级伙伴套餐」（→ partner-center_memberships）
 *   CAPABILITY_DENIED       缺哪项能力 / 被哪些限制标记拦住
 */
defineOptions({ name: 'PartnerErrorDialog' });

const props = defineProps<{ payload: PartnerErrorPayload }>();
const emit = defineEmits<{ closed: [] }>();

const visible = ref(true);
const d = computed(() => props.payload.data ?? {});

interface EligItem {
  key: string;
  name: string;
  required: unknown;
  actual: unknown;
  passed: boolean;
  guide_url?: string | null;
}

const items = computed<EligItem[]>(() => {
  const raw = Array.isArray(d.value.items) ? d.value.items : [];
  return raw.map((i: any) => ({
    key: String(i.key ?? ''),
    name: String(i.name ?? i.key ?? ''),
    required: i.required,
    actual: i.actual,
    passed: Boolean(i.passed),
    guide_url: i.guide_url ?? null,
  }));
});
const failedCount = computed(() => items.value.filter((i) => !i.passed).length);

function show(v: unknown): string {
  if (v === null || v === undefined || v === '') return '—';
  if (typeof v === 'boolean') return v ? '是' : '否';
  if (Array.isArray(v)) return v.join('、');
  if (typeof v === 'number' && v < 0) return '不限';
  return String(v);
}

const flags = computed<string[]>(() => (Array.isArray(d.value.flags) ? d.value.flags.map(String) : []));

const view = computed(() => {
  switch (props.payload.code) {
    case 'ELIGIBILITY_NOT_MET':
      return {
        icon: WarningFilled,
        tone: 'warn',
        title: '门槛条件未满足',
        text: failedCount.value
          ? `还有 ${failedCount.value} 项条件未满足，完成后即可继续申请。`
          : '门槛条件未满足，请完成下列条件后再试。',
      };
    case 'PARTNER_QUOTA_EXCEEDED': {
      const limit = Number(d.value.limit ?? 0);
      return {
        icon: Odometer,
        tone: 'warn',
        title: `${d.value.name ?? d.value.key ?? '伙伴权益'}已达上限`,
        text:
          limit === 0
            ? `当前伙伴套餐不包含「${d.value.name ?? d.value.key}」。升级伙伴套餐后即可使用。`
            : `「${d.value.name ?? d.value.key}」已用 ${show(d.value.used)}，上限 ${show(d.value.limit)}。升级伙伴套餐可提高上限。`,
      };
    }
    default:
      return {
        icon: Lock,
        tone: 'info',
        title: flags.value.length ? '身份当前受限' : '身份没有这项能力',
        text: flags.value.length
          ? '该身份带有下列限制标记，暂时不能进行此操作：'
          : `该身份没有「${capabilityName(String(d.value.capability ?? ''))}」能力。不同角色类型能做的事不同，可以加一个具备该能力的身份。`,
      };
  }
});

const progress = computed(() => {
  if (props.payload.code !== 'PARTNER_QUOTA_EXCEEDED') return null;
  const limit = Number(d.value.limit ?? 0);
  const used = Number(d.value.used ?? 0);
  if (!(limit > 0)) return null;
  return Math.min(100, Math.round((used / limit) * 100));
});

function close() {
  visible.value = false;
}

function goGuide(url: string) {
  close();
  if (url.startsWith('/')) router.push(url).catch(() => undefined);
  else safeOpenUrl(url);
}

function goMemberships() {
  close();
  const query: Record<string, string> = {};
  if (d.value.membership_id) query.membership = String(d.value.membership_id);
  if (d.value.key) query.key = String(d.value.key);
  router.push({ name: 'partner-center_memberships' as never, query }).catch(() => undefined);
}

function goJoin() {
  close();
  router.push({ name: 'partner-join' as never, query: { purpose: 'add_role' } }).catch(() => undefined);
}
</script>

<template>
  <ElDialog v-model="visible" width="520px" align-center append-to-body @closed="emit('closed')">
    <template #header>
      <div class="pe-head">
        <span class="pe-head__icon" :class="`is-${view.tone}`"><ElIcon><component :is="view.icon" /></ElIcon></span>
        <span class="pe-head__title">{{ view.title }}</span>
      </div>
    </template>

    <p class="pe-text">{{ view.text }}</p>

    <ul v-if="payload.code === 'ELIGIBILITY_NOT_MET' && items.length" class="pe-items">
      <li v-for="it in items" :key="it.key" :class="{ 'is-ok': it.passed }">
        <ElIcon class="pe-items__mark">
          <CircleCheckFilled v-if="it.passed" />
          <CircleCloseFilled v-else />
        </ElIcon>
        <div class="pe-items__body">
          <strong>{{ it.name }}</strong>
          <small>要求 {{ show(it.required) }} · 当前 {{ show(it.actual) }}</small>
        </div>
        <ElButton v-if="!it.passed && it.guide_url" size="small" link type="primary" @click="goGuide(it.guide_url)">去完成</ElButton>
      </li>
    </ul>

    <div v-if="progress !== null" class="pe-bar"><i :style="{ width: `${Math.max(progress, 4)}%` }" /></div>

    <div v-if="flags.length" class="pe-flags">
      <ElTag v-for="f in flags" :key="f" :type="holdFlagMeta(f).type" effect="light">{{ holdFlagMeta(f).label }}</ElTag>
      <p v-for="f in flags" :key="`${f}-d`">{{ holdFlagMeta(f).label }}：{{ holdFlagMeta(f).desc }}</p>
    </div>

    <template #footer>
      <div class="pe-foot">
        <ElButton
          v-if="payload.code === 'CAPABILITY_DENIED' && !flags.length"
          @click="goJoin"
        >
          加身份
        </ElButton>
        <ElButton v-if="payload.code === 'PARTNER_QUOTA_EXCEEDED'" type="primary" :icon="Top" @click="goMemberships">升级伙伴套餐</ElButton>
        <ElButton :type="payload.code === 'PARTNER_QUOTA_EXCEEDED' ? 'default' : 'primary'" @click="close">我知道了</ElButton>
      </div>
    </template>
  </ElDialog>
</template>

<style scoped lang="scss">
.pe-head {
  display: flex;
  align-items: center;
  gap: 10px;

  &__icon {
    display: grid;
    place-items: center;
    width: 34px;
    height: 34px;
    border-radius: 10px;
    font-size: 18px;

    &.is-warn {
      background: var(--el-color-warning-light-9);
      color: var(--el-color-warning);
    }

    &.is-info {
      background: var(--el-color-primary-light-9);
      color: var(--el-color-primary);
    }
  }

  &__title {
    font-size: 16px;
    font-weight: 600;
    color: var(--el-text-color-primary);
  }
}

.pe-text {
  margin: 0;
  line-height: 1.7;
  color: var(--el-text-color-regular);
}

.pe-items {
  margin: 12px 0 0;
  padding: 0;
  list-style: none;
  max-height: 320px;
  overflow: auto;

  li {
    display: flex;
    align-items: center;
    gap: 10px;
    padding: 10px 12px;
    border-radius: 8px;
    background: var(--el-color-danger-light-9);

    & + li {
      margin-top: 6px;
    }

    &.is-ok {
      background: var(--el-fill-color-lighter);

      .pe-items__mark {
        color: var(--el-color-success);
      }
    }
  }

  &__mark {
    flex: none;
    font-size: 18px;
    color: var(--el-color-danger);
  }

  &__body {
    display: flex;
    flex: 1;
    flex-direction: column;
    min-width: 0;

    strong {
      font-weight: 500;
      color: var(--el-text-color-primary);
    }

    small {
      font-size: 12px;
      color: var(--el-text-color-secondary);
    }
  }
}

.pe-bar {
  height: 6px;
  margin-top: 12px;
  overflow: hidden;
  border-radius: 99px;
  background: var(--el-fill-color);

  i {
    display: block;
    height: 100%;
    border-radius: inherit;
    background: var(--el-color-danger);
  }
}

.pe-flags {
  margin-top: 10px;
  display: flex;
  flex-wrap: wrap;
  gap: 6px;

  p {
    width: 100%;
    margin: 4px 0 0;
    font-size: 12px;
    line-height: 1.6;
    color: var(--el-text-color-secondary);
  }
}

.pe-foot {
  display: flex;
  justify-content: flex-end;
  gap: 8px;

  :deep(.el-button + .el-button) {
    margin-left: 0;
  }
}
</style>
