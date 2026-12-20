<script setup lang="ts">
import { computed, onMounted, ref, watch } from 'vue';
import { useRoute, useRouter } from 'vue-router';
import { ElAlert, ElButton, ElEmpty, ElMessage, ElMessageBox, ElRate, ElTag } from 'element-plus';
import { handlePartnerError, partnerErrorText } from '@/components/partner';
import type { Dicts, PartnerDetail } from '@/service/api/partner-coop';
import { COOP_STATUS, companyBlock, companyReport, companyUnblock, dictName, dictNames, fetchDicts, fetchPartnerDetail } from '@/service/api/partner-coop';
import DemandDialog from '../directory/modules/demand-dialog.vue';
import PartnerAuthImage from '@/components/partner/auth-image.vue';
import { jdy2SanitizeRichHtml } from '@/utils/jdy2-rich-html';

/**
 * 服务商主页（隐藏页，?id=主体 id，activeMenu 挂名录；契约 §8 service-provider_profile；P3 §1.4）。
 * 只展示审核通过的版本（新版本审核中时仍显示旧版）；资质证书图片经 A 的文件代理加水印、证书号打码；
 * 未授权展示客户名的案例显示为「某 X 行业企业」。主页上不会出现服务商的电话 / 微信（审核时已拦截）。
 */
defineOptions({ name: 'ServiceProviderProfile' });

const route = useRoute();
const router = useRouter();
const dicts = ref<Dicts | null>(null);
const d = ref<PartnerDetail | null>(null);
const loading = ref(false);
const error = ref('');
const demandOpen = ref(false);

const sid = computed(() => Number(route.query.id || 0));
const promise = computed(() => {
  const p = d.value?.promise;
  if (Array.isArray(p)) return p.map(String);
  if (p && typeof p === 'object') return Object.entries(p as Record<string, unknown>).map(([k, v]) => `${k}：${String(v)}`);
  return [];
});

async function load() {
  if (!sid.value) {
    error.value = '缺少服务商参数';
    return;
  }
  loading.value = true;
  error.value = '';
  try {
    d.value = await fetchPartnerDetail(sid.value);
  } catch (e) {
    d.value = null;
    error.value = partnerErrorText(e, '服务商不存在或已下架');
  } finally {
    loading.value = false;
  }
}

async function toggleBlock() {
  if (!d.value) return;
  try {
    if (d.value.blocked) {
      await companyUnblock(d.value.subject_id);
      ElMessage.success('已取消拉黑');
    } else {
      await ElMessageBox.confirm('拉黑后对方不能再向你发邀约，你也不能向对方发起合作。确定拉黑？', '拉黑服务商', { type: 'warning' });
      await companyBlock(d.value.subject_id);
      ElMessage.success('已拉黑');
    }
    await load();
  } catch (e) {
    if (e !== 'cancel' && e !== 'close') handlePartnerError(e, '操作失败');
  }
}

async function report() {
  if (!d.value) return;
  try {
    const { value } = await ElMessageBox.prompt('请说明问题（虚假资质、诱导线下交易等）', '举报服务商', { inputPlaceholder: '举报说明' });
    await companyReport({ target_type: 'partner', target_id: d.value.subject_id, category: 'fake_qualification', description: value || '' });
    ElMessage.success('已提交举报');
  } catch (e) {
    if (e !== 'cancel' && e !== 'close') handlePartnerError(e, '举报失败');
  }
}

function gotoCoop() {
  if (d.value?.active_cooperation) {
    router.push({ name: 'service-provider_cooperations' as never, query: { id: String(d.value.active_cooperation.id) } });
  }
}

watch(sid, load);
onMounted(async () => {
  dicts.value = await fetchDicts().catch(() => null);
  load();
});
</script>

<template>
  <div v-loading="loading" class="pp-page">
    <ElAlert v-if="error" type="warning" :closable="false" :title="error" />
    <template v-if="d">
      <header class="pp-card spp-head">
        <PartnerAuthImage v-if="d.logo_url" :src="d.logo_url" class="spp-logo" alt="logo" />
        <div class="spp-head__main">
          <h2>
            {{ d.home?.brand_name || d.name }}
            <ElTag v-if="d.newcomer" size="small" type="success">新入驻</ElTag>
            <ElTag v-if="!d.listed" size="small" type="info">已不在名录</ElTag>
          </h2>
          <p class="pp-muted">{{ d.slogan }}</p>
          <div class="spp-line">
            <ElRate v-if="d.stars !== null" :model-value="d.stars" disabled allow-half />
            <span v-else class="pp-muted">评价不足 3 条</span>
            <span class="pp-muted">{{ d.review_count }} 条评价 · 答复 {{ d.response_band || '暂无数据' }} · 服务企业 {{ d.served_band }}</span>
          </div>
          <div class="spp-line">
            <ElTag v-for="t in d.tags" :key="t" size="small" effect="plain">{{ dictName(dicts, 'capability_tag', t) }}</ElTag>
            <ElTag v-for="t in d.score_tags" :key="t" size="small" type="success" effect="plain">{{ t }}</ElTag>
          </div>
        </div>
        <div class="spp-ops">
          <ElButton v-if="d.active_cooperation" type="success" @click="gotoCoop">
            查看合作（{{ COOP_STATUS[d.active_cooperation.status]?.label || d.active_cooperation.status }}）
          </ElButton>
          <ElButton v-else-if="!d.is_self && d.listed && !d.blocked" type="primary" @click="demandOpen = true">发起合作</ElButton>
          <ElButton v-if="!d.is_self" @click="toggleBlock">{{ d.blocked ? '取消拉黑' : '拉黑' }}</ElButton>
          <ElButton v-if="!d.is_self" link type="danger" @click="report">举报</ElButton>
        </div>
      </header>

      <section class="pp-card">
        <h3>基本信息</h3>
        <div class="pp-kv">
          <div><span>服务行业</span>{{ dictNames(dicts, 'industry', d.industries) || '—' }}</div>
          <div><span>服务地区</span>{{ dictNames(dicts, 'region', d.regions) || '—' }}{{ d.remote_ok ? '（支持远程）' : '' }}</div>
          <div><span>报价区间</span>{{ dictName(dicts, 'price_band', d.price_band) || '面议' }}</div>
          <div><span>团队规模</span>{{ dictName(dicts, 'size_band', d.team_size_band) || '—' }}</div>
          <div><span>成立年份</span>{{ d.founded_year || '—' }}</div>
        </div>
        <div v-if="promise.length" class="spp-promise">
          <strong>服务承诺：</strong>
          <ElTag v-for="p in promise" :key="p" type="success" effect="plain">{{ p }}</ElTag>
        </div>
      </section>

      <section class="pp-card">
        <h3>公司介绍</h3>
        <!-- intro 由后端白名单清洗过（只保留基本排版标签），这里按富文本展示 -->
        <!-- eslint-disable-next-line vue/no-v-html -->
        <div v-if="d.home?.intro" class="spp-intro" v-html="jdy2SanitizeRichHtml(d.home.intro)"></div>
        <ElEmpty v-else description="暂未填写" :image-size="60" />
      </section>

      <section class="pp-card">
        <h3>资质证书</h3>
        <ElEmpty v-if="!d.home?.qualifications?.length" description="暂无" :image-size="60" />
        <div class="spp-grid">
          <div v-for="(q, i) in d.home?.qualifications ?? []" :key="i" class="spp-qual">
            <PartnerAuthImage
              v-for="(u, j) in (q.images ?? []).filter(Boolean)"
              :key="j"
              :src="u as string"
              preview
              :preview-list="(q.images ?? []).filter(Boolean) as string[]"
              fit="cover"
              class="spp-qual__img"
            />
            <div>{{ dictName(dicts, 'qualification_type', q.type_code) }} · {{ q.name }}</div>
            <div class="pp-muted">编号 {{ q.cert_no || '—' }}，有效期至 {{ q.valid_to || '长期' }}</div>
            <ElTag v-if="q.expired" size="small" type="danger">已过期</ElTag>
          </div>
        </div>
      </section>

      <section class="pp-card">
        <h3>服务案例</h3>
        <ElEmpty v-if="!d.home?.cases?.length" description="暂无" :image-size="60" />
        <div v-for="(c, i) in d.home?.cases ?? []" :key="i" class="spp-case">
          <div class="spp-case__title">
            <strong>{{ c.title }}</strong>
            <ElTag v-if="c.verified" size="small" type="success">平台合作记录</ElTag>
          </div>
          <div class="pp-muted">{{ c.client_name }} · {{ dictName(dicts, 'industry', c.client_industry) }} · {{ c.period || '' }}</div>
          <p>{{ c.summary }}</p>
          <div class="spp-grid">
            <PartnerAuthImage v-for="(u, j) in (c.images ?? []).filter(Boolean)" :key="j" :src="u as string" preview :preview-list="(c.images ?? []).filter(Boolean) as string[]" fit="cover" class="spp-qual__img" />
          </div>
        </div>
      </section>
    </template>

    <DemandDialog v-if="d" v-model="demandOpen" :partners="[d]" :dicts="dicts" @created="load" />
  </div>
</template>

<style scoped lang="scss">
@use '@/components/partner/partner-page.scss';

.spp-head {
  display: flex;
  gap: 16px;

  &__main {
    flex: 1;

    h2 {
      display: flex;
      align-items: center;
      gap: 8px;
      margin: 0;
    }
  }
}

.spp-logo {
  width: 72px;
  height: 72px;
  border-radius: 10px;
  object-fit: cover;
}

.spp-line {
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  gap: 6px;
  margin-top: 6px;
}

.spp-ops {
  display: flex;
  flex-direction: column;
  align-items: flex-end;
  gap: 8px;
}

.spp-promise {
  display: flex;
  flex-wrap: wrap;
  gap: 6px;
  margin-top: 10px;
}

.spp-intro {
  line-height: 1.7;
}

.spp-grid {
  display: flex;
  flex-wrap: wrap;
  gap: 12px;
}

.spp-qual {
  width: 220px;
  font-size: 13px;

  &__img {
    width: 200px;
    height: 140px;
    border-radius: 6px;
  }
}

.spp-case {
  padding: 10px 0;
  border-bottom: 1px solid var(--el-border-color-lighter);

  &__title {
    display: flex;
    align-items: center;
    gap: 6px;
  }
}
</style>
