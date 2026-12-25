<script setup lang="ts">
import { computed, onBeforeUnmount, onMounted, reactive, ref } from 'vue';
import {
  ElAlert,
  ElButton,
  ElCard,
  ElDatePicker,
  ElEmpty,
  ElForm,
  ElFormItem,
  ElImage,
  ElInput,
  ElMessage,
  ElOption,
  ElProgress,
  ElSelect,
  ElTable,
  ElTableColumn,
  ElTag,
} from 'element-plus';
import { handlePartnerError } from '@/components/partner';
import ReferralCodeCard from '@/components/partner/referral-code-card.vue';
import { PartnerApiError } from '@/service/api/partner-core';
import type { PromoFunnel, PromoOverview, PromoRender, PromoTemplateCard } from '@/service/api/partner-promo';
import {
  fetchPromoDownloadLink,
  fetchPromoFunnel,
  fetchPromoOverview,
  fetchPromoRenders,
  fetchPromoTemplates,
  generatePromo,
  savePromoSettings,
} from '@/service/api/partner-promo';

/**
 * 合作伙伴中心「推广」（PV；routeKey partner-center_promo）。
 *   邀请码卡片（PR 的 referral-code-card）→ 模板库（一键生成）→ 我的视频（下载 / 重新生成）→ 推广效果漏斗 → 推广设置。
 * 视频里的品牌名 / Logo / slogan 只取已审核的主页资料；电话、联系人、地区取下方推广设置。
 */
defineOptions({ name: 'PartnerCenterPromo' });

const disabled = ref(false);
const loading = ref(true);
const overview = ref<PromoOverview | null>(null);
const templates = ref<PromoTemplateCard[]>([]);
const categories = ref<string[]>([]);
const category = ref('');
const renders = ref<PromoRender[]>([]);
const generating = ref<number | null>(null);
const downloading = ref<number | null>(null);

const STATUS: Record<string, { label: string; type: 'success' | 'warning' | 'info' | 'danger' | 'primary' }> = {
  queued: { label: '排队中', type: 'info' },
  rendering: { label: '生成中', type: 'primary' },
  fetching: { label: '即将完成', type: 'primary' },
  ready: { label: '可下载', type: 'success' },
  failed: { label: '生成失败', type: 'danger' },
  expired: { label: '已过期清理', type: 'info' },
};
const busy = (s: string) => ['queued', 'rendering', 'fetching'].includes(s);

const shownTemplates = computed(() =>
  category.value ? templates.value.filter((t) => t.category === category.value) : templates.value,
);
const quotaLeft = computed(() => (overview.value ? Math.max(0, overview.value.daily.limit - overview.value.daily.used) : 0));

function isDisabled(e: unknown) {
  return e instanceof PartnerApiError && e.code === 'FEATURE_DISABLED';
}

async function loadAll() {
  loading.value = true;
  try {
    const [o, t, r] = await Promise.all([fetchPromoOverview(), fetchPromoTemplates(), fetchPromoRenders()]);
    overview.value = o;
    templates.value = t.items;
    categories.value = t.categories;
    renders.value = r.items;
    Object.assign(form, { phone: o.settings.phone ?? '', contact: o.settings.contact ?? '', city: o.settings.city ?? '' });
    schedulePoll();
    loadFunnel();
  } catch (e) {
    if (isDisabled(e)) disabled.value = true;
    else handlePartnerError(e, '推广页加载失败');
  } finally {
    loading.value = false;
  }
}

// ---- 生成中的视频：每 8 秒刷新一次，全部结束就停 ----
let timer: ReturnType<typeof setTimeout> | null = null;
function schedulePoll() {
  if (timer) clearTimeout(timer);
  timer = null;
  if (!renders.value.some((r) => busy(r.status))) return;
  timer = setTimeout(async () => {
    try {
      renders.value = (await fetchPromoRenders()).items;
    } catch {
      /* 下次再试 */
    }
    schedulePoll();
  }, 8000);
}
onBeforeUnmount(() => timer && clearTimeout(timer));

async function generate(templateId: number) {
  generating.value = templateId;
  try {
    const res = await generatePromo(templateId);
    ElMessage.success(res.reused ? '已有相同内容的视频，直接复用（不占今日次数）' : '已提交生成，通常 1–3 分钟完成');
    if (overview.value) overview.value.daily = res.daily;
    renders.value = (await fetchPromoRenders()).items;
    schedulePoll();
  } catch (e) {
    if (e instanceof PartnerApiError && e.code === 'PROMO_VARS_MISSING') {
      // 后端文案已列出缺哪些、为什么
      ElMessage.warning({ message: `${e.message}。请到「资料与主页」或下方推广设置补齐`, duration: 6000 });
    } else {
      handlePartnerError(e, '生成失败');
    }
  } finally {
    generating.value = null;
  }
}

async function download(r: PromoRender) {
  downloading.value = r.id;
  try {
    const link = await fetchPromoDownloadLink(r.id);
    window.open(link.url, '_blank', 'noopener');
  } catch (e) {
    handlePartnerError(e, '下载失败');
  } finally {
    downloading.value = null;
  }
}

function fmtSize(b: number | null) {
  if (!b) return '-';
  return b > 1048576 ? `${(b / 1048576).toFixed(1)} MB` : `${Math.ceil(b / 1024)} KB`;
}
function fmtTime(s: string | null) {
  return s ? String(s).replace('T', ' ').slice(0, 16) : '-';
}

// ---- 推广效果漏斗 ----
const funnel = ref<PromoFunnel | null>(null);
const funnelRange = ref<[string, string] | null>(null);
const funnelS = ref('');
const FUNNEL_STEPS: [keyof PromoFunnel['funnel'], string][] = [
  ['clicks', '扫码 / 点击'],
  ['tickets', '进入注册'],
  ['registered', '注册成功'],
  ['companies', '创建企业'],
  ['bound', '绑定为我的客户'],
  ['effective', '有效客户'],
];
const sOptions = computed(() => renders.value.filter((r) => r.status !== 'failed').map((r) => ({ s: r.s, title: r.title })));

async function loadFunnel() {
  try {
    funnel.value = await fetchPromoFunnel({
      from: funnelRange.value?.[0],
      to: funnelRange.value?.[1],
      s: funnelS.value || undefined,
    });
  } catch (e) {
    if (!isDisabled(e)) handlePartnerError(e, '推广效果加载失败');
  }
}

// ---- 推广设置 ----
const form = reactive({ phone: '', contact: '', city: '' });
const saving = ref(false);
async function saveSettings() {
  saving.value = true;
  try {
    const s = await savePromoSettings({ ...form });
    if (overview.value) overview.value.settings = s;
    ElMessage.success('已保存；之前生成的视频会标出「可重新生成」');
    renders.value = (await fetchPromoRenders()).items;
  } catch (e) {
    handlePartnerError(e, '保存失败');
  } finally {
    saving.value = false;
  }
}

onMounted(loadAll);
</script>

<template>
  <div class="pp-page promo-page">
    <div class="pp-head">
      <div>
        <h2>邀请码与推广视频</h2>
        <p>用平台提供的视频模板一键生成带你品牌和邀请二维码的推广视频；客户扫码注册后自动绑定为你的客户。</p>
      </div>
    </div>

    <ElCard v-if="disabled" shadow="never">
      <ElEmpty description="推广视频功能暂未开放" />
    </ElCard>

    <template v-else>
      <ElAlert
        v-if="overview && !overview.eligible"
        type="warning"
        :closable="false"
        show-icon
        title="当前没有有效的合作伙伴身份，不能生成或下载推广视频"
      />

      <ReferralCodeCard />

      <!-- 模板库 -->
      <ElCard v-loading="loading" shadow="never" class="pp-card">
        <template #header>
          <div class="card-head">
            <span>模板库</span>
            <div class="card-head__right">
              <span v-if="overview" class="pp-muted">今日还可生成 {{ quotaLeft }} / {{ overview.daily.limit }} 次（复用不计次）</span>
              <ElSelect v-model="category" clearable placeholder="全部分类" style="width: 140px">
                <ElOption v-for="c in categories" :key="c" :label="c" :value="c" />
              </ElSelect>
            </div>
          </div>
        </template>
        <ElEmpty v-if="!shownTemplates.length" description="暂时没有可用的推广模板" />
        <div v-else class="tpl-grid">
          <div v-for="t in shownTemplates" :key="t.id" class="tpl">
            <div class="tpl__cover" :class="`tpl__cover--${t.aspect.replace(':', 'x')}`">
              <ElImage v-if="t.cover" :src="t.cover.url" fit="cover" />
              <span v-else class="pp-muted">{{ t.aspect }}</span>
            </div>
            <div class="tpl__title">{{ t.title }}</div>
            <div class="pp-muted">
              {{ t.category }} · {{ t.aspect }}<template v-if="t.duration"> · {{ Math.round(t.duration) }} 秒</template>
            </div>
            <ElButton
              type="primary"
              size="small"
              :disabled="!overview?.eligible"
              :loading="generating === t.id"
              @click="generate(t.id)"
            >
              {{ t.my_last_render ? '再次生成' : '生成我的视频' }}
            </ElButton>
          </div>
        </div>
      </ElCard>

      <!-- 我的视频 -->
      <ElCard shadow="never" class="pp-card">
        <template #header>
          <div class="card-head">
            <span>我的视频</span>
            <span v-if="overview" class="pp-muted">成片保留 {{ overview.retention_days }} 天，过期后可重新生成</span>
          </div>
        </template>
        <ElTable :data="renders" size="small" empty-text="还没有生成过视频">
          <ElTableColumn label="模板" min-width="160">
            <template #default="{ row }">
              {{ row.title }}
              <span class="pp-muted">v{{ row.template_version }}</span>
              <ElTag v-if="row.source === 'batch'" size="small" type="info" class="ml">平台预生成</ElTag>
            </template>
          </ElTableColumn>
          <ElTableColumn label="素材号" prop="s" width="90" />
          <ElTableColumn label="状态" width="170">
            <template #default="{ row }">
              <ElTag :type="STATUS[row.status]?.type ?? 'info'" size="small">{{ STATUS[row.status]?.label ?? row.status }}</ElTag>
              <ElProgress
                v-if="row.status === 'rendering'"
                :percentage="Math.round((row.progress || 0) * 100)"
                :stroke-width="4"
                :show-text="false"
                class="prog"
              />
              <div v-if="row.status === 'failed' && row.error" class="pp-muted err">{{ row.error.message || row.error.code }}</div>
              <div v-if="row.stale" class="stale">{{ row.stale_reason }}</div>
            </template>
          </ElTableColumn>
          <ElTableColumn label="大小" width="90">
            <template #default="{ row }">{{ fmtSize(row.size_bytes) }}</template>
          </ElTableColumn>
          <ElTableColumn label="生成时间" width="140">
            <template #default="{ row }">{{ fmtTime(row.finished_at || row.created_at) }}</template>
          </ElTableColumn>
          <ElTableColumn label="操作" width="180" fixed="right">
            <template #default="{ row }">
              <ElButton
                v-if="row.status === 'ready'"
                link
                type="primary"
                :loading="downloading === row.id"
                @click="download(row)"
              >
                下载
              </ElButton>
              <ElButton
                v-if="row.can_regenerate"
                link
                type="primary"
                :loading="generating === row.template_id"
                :disabled="!overview?.eligible"
                @click="generate(row.template_id)"
              >
                重新生成
              </ElButton>
              <ElButton
                v-if="row.status === 'ready'"
                link
                @click="
                  funnelS = row.s;
                  loadFunnel();
                "
              >
                看效果
              </ElButton>
            </template>
          </ElTableColumn>
        </ElTable>
      </ElCard>

      <!-- 推广效果 -->
      <ElCard shadow="never" class="pp-card">
        <template #header>
          <div class="card-head">
            <span>推广效果</span>
            <div class="card-head__right">
              <ElSelect v-model="funnelS" clearable placeholder="全部素材" style="width: 180px" @change="loadFunnel">
                <ElOption v-for="o in sOptions" :key="o.s" :label="`${o.title ?? ''}（${o.s}）`" :value="o.s" />
              </ElSelect>
              <ElDatePicker
                v-model="funnelRange"
                type="daterange"
                value-format="YYYY-MM-DD"
                start-placeholder="开始"
                end-placeholder="结束"
                style="width: 240px"
                @change="loadFunnel"
              />
            </div>
          </div>
        </template>
        <ElAlert
          v-if="funnel && !funnel.ready"
          type="info"
          :closable="false"
          title="推广效果统计即将上线，目前显示为 0"
          class="mb"
        />
        <div v-if="funnel" class="funnel">
          <div v-for="[k, label] in FUNNEL_STEPS" :key="k" class="funnel__step">
            <div class="funnel__num">{{ funnel.funnel[k] ?? 0 }}</div>
            <div class="pp-muted">{{ label }}</div>
          </div>
        </div>
        <div v-if="funnel" class="pp-muted">{{ funnel.from }} 至 {{ funnel.to }}<template v-if="funnel.s">，素材 {{ funnel.s }}</template></div>
      </ElCard>

      <!-- 推广设置 -->
      <ElCard shadow="never" class="pp-card">
        <template #header>
          <div class="card-head">
            <span>推广设置</span>
            <span class="pp-muted">会印在视频里；品牌名、Logo、slogan 请到「资料与主页」修改（审核通过后生效）</span>
          </div>
        </template>
        <ElForm label-width="90px" style="max-width: 520px" :disabled="!overview?.can_edit_settings">
          <ElFormItem label="对外电话">
            <ElInput v-model="form.phone" maxlength="20" placeholder="手机、座机或 400 电话" />
          </ElFormItem>
          <ElFormItem label="对外联系人">
            <ElInput v-model="form.contact" maxlength="10" placeholder="如：王经理" />
          </ElFormItem>
          <ElFormItem label="服务地区">
            <ElInput v-model="form.city" maxlength="10" placeholder="如：杭州" />
          </ElFormItem>
          <ElFormItem>
            <ElButton type="primary" :loading="saving" @click="saveSettings">保存</ElButton>
            <span v-if="!overview?.can_edit_settings" class="pp-muted ml">只有伙伴管理员可以修改</span>
          </ElFormItem>
        </ElForm>
      </ElCard>
    </template>
  </div>
</template>

<style scoped lang="scss">
@use '@/components/partner/partner-page.scss' as *;

.card-head {
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  justify-content: space-between;
  gap: 8px;

  &__right {
    display: flex;
    flex-wrap: wrap;
    align-items: center;
    gap: 8px;
  }
}

.tpl-grid {
  display: grid;
  grid-template-columns: repeat(auto-fill, minmax(170px, 1fr));
  gap: 16px;
}

.tpl {
  display: flex;
  flex-direction: column;
  gap: 6px;

  &__cover {
    display: flex;
    align-items: center;
    justify-content: center;
    overflow: hidden;
    background: var(--el-fill-color-light);
    border-radius: 6px;
    aspect-ratio: 9 / 16;

    &--16x9 {
      aspect-ratio: 16 / 9;
    }

    &--1x1 {
      aspect-ratio: 1 / 1;
    }

    :deep(.el-image) {
      width: 100%;
      height: 100%;
    }
  }

  &__title {
    font-weight: 600;
  }
}

.funnel {
  display: grid;
  grid-template-columns: repeat(6, 1fr);
  gap: 12px;
  margin-bottom: 8px;

  &__step {
    padding: 12px;
    text-align: center;
    background: var(--el-fill-color-lighter);
    border-radius: 6px;
  }

  &__num {
    font-size: 22px;
    font-weight: 700;
  }
}

.prog {
  margin-top: 4px;
}

.stale {
  margin-top: 2px;
  font-size: 12px;
  color: var(--el-color-warning);
}

.err {
  font-size: 12px;
}

.ml {
  margin-left: 6px;
}

.mb {
  margin-bottom: 12px;
}
</style>
