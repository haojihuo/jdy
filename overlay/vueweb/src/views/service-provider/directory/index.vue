<script setup lang="ts">
import { onMounted, reactive, ref } from 'vue';
import { useRouter } from 'vue-router';
import { ElAlert, ElButton, ElCheckbox, ElEmpty, ElInput, ElOption, ElPagination, ElRate, ElSelect, ElTag } from 'element-plus';
import { handlePartnerError } from '@/components/partner';
import { fetchPartnerMe } from '@/service/api/partner-core';
import type { Dicts, DirectoryQuery, PartnerCard } from '@/service/api/partner-coop';
import { dictName, fetchDicts, fetchDirectory } from '@/service/api/partner-coop';
import DemandDialog from './modules/demand-dialog.vue';
import PartnerAuthImage from '@/components/partner/auth-image.vue';

/**
 * 服务商名录（契约 §8 service-provider_directory；P3 §1）。
 * 排序由后端算：综合 = 评分 + 匹配 + 响应 + 活跃（+ 付费加权 ≤ 15%）；每页第 1、5、9 位可能是「推广」，第一页另有新入驻曝光位。
 * 企业看不到服务商的数字分（Z13），只看星级（≥3 条评价才显示）、口碑标签、答复时长区间。
 * 勾选 1–3 家可一起发起合作（同一张需求单分别计时）。
 */
defineOptions({ name: 'ServiceProviderDirectory' });

const router = useRouter();
const dicts = ref<Dicts | null>(null);
const list = ref<PartnerCard[]>([]);
const total = ref(0);
const loading = ref(false);
const q = reactive<DirectoryQuery>({ keyword: '', role: '', industry: '', region: '', tags: '', price: '', resp: null, sort: 'composite', page: 1, page_size: 12 });
const picked = ref<PartnerCard[]>([]);
const demandOpen = ref(false);

async function load() {
  loading.value = true;
  try {
    const r = await fetchDirectory({ ...q, resp: q.resp || undefined });
    list.value = r.items;
    total.value = r.total;
  } catch (e) {
    handlePartnerError(e, '加载名录失败');
  } finally {
    loading.value = false;
  }
}

function search() {
  q.page = 1;
  load();
}

function isPicked(p: PartnerCard) {
  return picked.value.some(x => x.subject_id === p.subject_id);
}

function togglePick(p: PartnerCard, on: boolean | string | number) {
  if (on) {
    if (picked.value.length >= 3) return;
    picked.value.push(p);
  } else {
    picked.value = picked.value.filter(x => x.subject_id !== p.subject_id);
  }
}

function open(p: PartnerCard) {
  router.push({ name: 'service-provider_profile' as never, query: { id: String(p.subject_id) } });
}

function startOne(p: PartnerCard) {
  picked.value = [p];
  demandOpen.value = true;
}

function onCreated(ids: number[]) {
  picked.value = [];
  if (ids.length === 1) router.push({ name: 'service-provider_cooperations' as never, query: { id: String(ids[0]) } });
}

/**
 * 名录页顶部「成为合作伙伴」横幅（12 §1：想成为伙伴的企业不占菜单，入口之一是名录页横幅；R3 P2）。
 * 只给能申请的企业（A 的 can_join：超管、非平台 / 桥接企业、未拉黑）且当前还没有生效身份的显示；取不到 /me 就不显示。
 */
const showJoin = ref(false);
const JOIN_HIDE_KEY = 'jdy2.partner.directoryJoinBanner.hidden';

async function loadJoinBanner() {
  try {
    if (localStorage.getItem(JOIN_HIDE_KEY) === '1') return;
  } catch {
    // 无痕模式等拿不到 localStorage 时照常显示
  }
  try {
    const me = await fetchPartnerMe();
    const live = me.memberships.some((m) => ['ACTIVE', 'GRACE', 'ONBOARDING', 'APPLYING'].includes(m.status));
    showJoin.value = Boolean(me.can_apply) && !live;
  } catch {
    showJoin.value = false;
  }
}

function hideJoin() {
  showJoin.value = false;
  try {
    localStorage.setItem(JOIN_HIDE_KEY, '1');
  } catch {
    // 忽略
  }
}

function goJoin() {
  router.push({ name: 'partner-join' as never });
}

onMounted(async () => {
  loadJoinBanner();
  try {
    dicts.value = await fetchDicts();
  } catch (e) {
    handlePartnerError(e, '加载字典失败');
  }
  load();
});
</script>

<template>
  <div class="pp-page">
    <header class="pp-head">
      <div>
        <h2>服务商名录</h2>
        <p>经平台审核的服务商；排序综合评分、与你的匹配度、响应速度和活跃度。标「推广」的为付费推广位。</p>
      </div>
      <div class="pp-head__actions">
        <ElButton :disabled="!picked.length" type="primary" @click="demandOpen = true">向所选 {{ picked.length }} 家发起合作</ElButton>
        <ElButton @click="picked = []; demandOpen = true">公开发布需求</ElButton>
      </div>
    </header>

    <ElAlert v-if="showJoin" type="success" show-icon class="sd-join" @close="hideJoin">
      <template #title>
        <span>你的企业也能为其他企业提供搭建、维护、推广服务。</span>
        <ElButton link type="primary" class="sd-join__btn" @click="goJoin">成为合作伙伴 →</ElButton>
      </template>
    </ElAlert>

    <section class="pp-card sd-filter">
      <ElInput v-model="q.keyword" placeholder="名称 / 能力关键词" clearable class="sd-kw" @keyup.enter="search" />
      <ElSelect v-model="q.role" placeholder="角色" clearable @change="search">
        <ElOption v-for="d in dicts?.role ?? []" :key="d.code" :label="d.name" :value="d.code" />
      </ElSelect>
      <ElSelect v-model="q.industry" placeholder="行业" clearable @change="search">
        <ElOption v-for="d in dicts?.industry ?? []" :key="d.code" :label="d.name" :value="d.code" />
      </ElSelect>
      <ElSelect v-model="q.region" placeholder="服务地区" clearable filterable @change="search">
        <ElOption v-for="d in dicts?.region ?? []" :key="d.code" :label="d.name" :value="d.code" />
      </ElSelect>
      <ElSelect v-model="q.tags" placeholder="能力标签" clearable @change="search">
        <ElOption v-for="d in dicts?.capability_tag ?? []" :key="d.code" :label="d.name" :value="d.code" />
      </ElSelect>
      <ElSelect v-model="q.price" placeholder="报价区间" clearable @change="search">
        <ElOption v-for="d in dicts?.price_band ?? []" :key="d.code" :label="d.name" :value="d.code" />
      </ElSelect>
      <ElSelect v-model="q.resp" placeholder="答复时长" clearable @change="search">
        <ElOption label="4 小时内" :value="4" />
        <ElOption label="24 小时内" :value="24" />
        <ElOption label="48 小时内" :value="48" />
      </ElSelect>
      <ElSelect v-model="q.sort" @change="search">
        <ElOption label="综合排序" value="composite" />
        <ElOption label="口碑优先" value="score" />
        <ElOption label="响应最快" value="response" />
        <ElOption label="服务企业多" value="served" />
        <ElOption label="最新入驻" value="newest" />
      </ElSelect>
      <ElButton type="primary" @click="search">搜索</ElButton>
    </section>

    <section v-loading="loading" class="sd-grid">
      <ElEmpty v-if="!loading && !list.length" description="没有符合条件的服务商，试试放宽筛选条件或公开发布需求" />
      <article v-for="p in list" :key="p.subject_id" class="pp-card sd-item" @click="open(p)">
        <div class="sd-item__head">
          <PartnerAuthImage v-if="p.logo_url" :src="p.logo_url" class="sd-logo" alt="logo" />
          <div v-else class="sd-logo sd-logo--empty">{{ (p.name || '服').slice(0, 1) }}</div>
          <div class="sd-item__title">
            <strong>{{ p.name }}</strong>
            <div class="sd-badges">
              <ElTag v-if="p.promo" size="small" type="warning">推广</ElTag>
              <ElTag v-if="p.newcomer" size="small" type="success">新入驻</ElTag>
              <ElTag v-for="r in p.role_codes" :key="r" size="small" type="info">{{ dictName(dicts, 'role', r) }}</ElTag>
            </div>
          </div>
          <ElCheckbox :model-value="isPicked(p)" :disabled="!isPicked(p) && picked.length >= 3" @click.stop @change="v => togglePick(p, v)" />
        </div>
        <p class="sd-slogan">{{ p.slogan || '—' }}</p>
        <div class="sd-line">
          <ElRate v-if="p.stars !== null" :model-value="p.stars" disabled allow-half size="small" />
          <span v-else class="pp-muted">评价不足 3 条</span>
          <span class="pp-muted">{{ p.review_count }} 条评价</span>
        </div>
        <div class="sd-tags">
          <ElTag v-for="t in p.tags" :key="t" size="small" effect="plain">{{ dictName(dicts, 'capability_tag', t) }}</ElTag>
          <ElTag v-for="t in p.score_tags" :key="t" size="small" type="success" effect="plain">{{ t }}</ElTag>
        </div>
        <div class="sd-line pp-muted">
          <span>答复：{{ p.response_band || '暂无数据' }}</span>
          <span>服务企业：{{ p.served_band }}</span>
          <span>案例 {{ p.case_count }}</span>
        </div>
        <div class="sd-line pp-muted">
          <span>{{ p.remote_ok ? '支持远程 · ' : '' }}{{ p.regions.map(r => dictName(dicts, 'region', r)).slice(0, 3).join('、') || '服务地区未填' }}</span>
          <span v-if="p.price_band">{{ dictName(dicts, 'price_band', p.price_band) }}</span>
        </div>
        <div class="sd-ops" @click.stop>
          <ElButton size="small" @click="open(p)">查看主页</ElButton>
          <ElButton size="small" type="primary" @click="startOne(p)">发起合作</ElButton>
        </div>
      </article>
    </section>

    <ElPagination
      v-if="total > (q.page_size || 12)"
      v-model:current-page="q.page"
      :page-size="q.page_size"
      :total="total"
      layout="prev, pager, next, total"
      @current-change="load"
    />

    <DemandDialog v-model="demandOpen" :partners="picked" :dicts="dicts" @created="onCreated" />
  </div>
</template>

<style scoped lang="scss">
@use '@/components/partner/partner-page.scss';

.sd-join {
  margin-bottom: 12px;
}

.sd-join__btn {
  margin-left: 8px;
  vertical-align: baseline;
}

.sd-filter {
  display: flex;
  flex-wrap: wrap;
  gap: 8px;

  .el-select {
    width: 140px;
  }
}

.sd-kw {
  width: 220px;
}

.sd-grid {
  display: grid;
  grid-template-columns: repeat(auto-fill, minmax(300px, 1fr));
  gap: 16px;
  min-height: 120px;
}

.sd-item {
  display: flex;
  flex-direction: column;
  gap: 8px;
  cursor: pointer;

  &__head {
    display: flex;
    align-items: flex-start;
    gap: 10px;
  }

  &__title {
    flex: 1;
    min-width: 0;
  }
}

.sd-logo {
  width: 44px;
  height: 44px;
  border-radius: 8px;
  object-fit: cover;

  &--empty {
    display: flex;
    align-items: center;
    justify-content: center;
    background: var(--el-color-primary-light-8);
    color: var(--el-color-primary);
    font-weight: 700;
  }
}

.sd-badges,
.sd-tags {
  display: flex;
  flex-wrap: wrap;
  gap: 4px;
  margin-top: 4px;
}

.sd-slogan {
  margin: 0;
  min-height: 20px;
  font-size: 13px;
  color: var(--el-text-color-regular);
}

.sd-line {
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  gap: 10px;
  font-size: 12px;
}

.sd-ops {
  display: flex;
  justify-content: flex-end;
  gap: 6px;
  margin-top: auto;
}
</style>
