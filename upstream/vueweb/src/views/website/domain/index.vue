<script setup lang="ts">
import { computed, onActivated, onBeforeUnmount, onDeactivated, onMounted, ref } from 'vue';
import { useRouter } from 'vue-router';
import { ElAlert, ElButton, ElResult, ElSkeleton } from 'element-plus';
import { type DomainList, type SiteDomain, domainErrorMessage, fetchDomains, toApiFailure } from '@/service/api/website-domain';
import SiteGate from '../components/site-gate.vue';
import { useWebsite } from '../components/use-website';
import AddDomain from './components/add-domain.vue';
import DomainCard from './components/domain-card.vue';
import StepBar from './components/step-bar.vue';
import { closedText, pollInterval } from './components/domain-view';

/**
 * 官网自有域名 D3：企业端「官网 → 域名」（契约 product/51 §5；接口.md §1）。四步：填域名 → 加 TXT → 加 CNAME → 完成。
 * 没开通官网、套餐不含官网由 SiteGate 统一提示；其余状态在本页。页面可见时每 15 秒自动刷新，切走就停。
 */
defineOptions({ name: 'WebsiteDomain' });

const router = useRouter();
const { state } = useWebsite();

const loading = ref(false);
const error = ref('');
const forbidden = ref(false);
const list = ref<DomainList | null>(null);
const adding = ref(false);

let timer = 0;
let alive = true;

function schedule(): void {
  window.clearTimeout(timer);
  const ms = list.value ? pollInterval(list.value.items) : 0;
  if (alive && ms) timer = window.setTimeout(() => (document.hidden ? schedule() : load(true)), ms);
}

async function load(quiet = false): Promise<void> {
  if (!quiet) loading.value = true;
  try {
    list.value = await fetchDomains();
    error.value = '';
    forbidden.value = false;
  } catch (e) {
    // 自动刷新偶尔失败不打扰，保留上一次的内容
    if (!quiet || !list.value) {
      forbidden.value = toApiFailure(e).status === 403;
      error.value = domainErrorMessage(e, '域名信息加载失败');
    }
  } finally {
    loading.value = false;
    schedule();
  }
}

const closed = computed(() => (list.value && !list.value.enabled ? closedText(list.value.reason, list.value.reason_text) : null));
const full = computed(() => Boolean(list.value && list.value.quota.used >= list.value.quota.max));
const showForm = computed(() => Boolean(list.value && !closed.value && !full.value && (adding.value || !list.value.items.length)));

function replace(d: SiteDomain): void {
  if (!list.value) return;
  list.value.items = list.value.items.map((x) => (x.id === d.id ? d : x));
  schedule();
}
function setList(l: DomainList): void {
  list.value = l;
  schedule();
}
async function added(): Promise<void> {
  adding.value = false;
  await load(true);
}
const goPlan = () => router.push('/plan-center').catch(() => undefined);

onMounted(() => load());
onActivated(() => {
  if (alive) return;
  alive = true;
  load(true);
});
onDeactivated(() => {
  alive = false;
  window.clearTimeout(timer);
});
onBeforeUnmount(() => {
  alive = false;
  window.clearTimeout(timer);
});
</script>

<template>
  <SiteGate title="域名">
    <div class="dm">
      <ElSkeleton v-if="loading && !list" :rows="6" animated />
      <ElResult v-else-if="forbidden && !list" icon="warning" title="没有权限" :sub-title="error || '只有企业管理员能管理官网域名。'" />
      <div v-else-if="!list">
        <ElAlert type="error" :title="error || '域名信息加载失败'" :closable="false" show-icon />
        <ElButton class="mt-3" @click="load()">重试</ElButton>
      </div>
      <template v-else>
        <ElAlert v-if="list.simulated" type="warning" effect="dark" :closable="false" show-icon title="当前是模拟，不会真的生效" description="可以照着走一遍流程，但域名不会真的能访问。正式开通后请重新绑定。" />

        <ElResult v-if="closed && !list.items.length" icon="info" :title="closed.title" :sub-title="closed.tip">
          <template v-if="closed.plan" #extra><ElButton type="primary" @click="goPlan">查看套餐</ElButton></template>
        </ElResult>
        <ElAlert v-else-if="closed" type="info" :closable="false" show-icon :title="closed.title" :description="closed.tip" />

        <section v-if="showForm" class="dm-new">
          <h3>绑定自己的域名</h3>
          <p class="dm-tip">绑好后，访客用你自己的网址就能打开官网。一共 4 步，要到买域名的网站加两条解析，照着做就行。</p>
          <StepBar :step="1" />
          <AddDomain :icp="state.config?.info.icp || ''" :icp-required="list.icp_required" :cancelable="list.items.length > 0" @added="added" @cancel="adding = false" />
        </section>

        <DomainCard v-for="d in list.items" :key="d.id" :d="d" :many="list.items.length > 1" @changed="replace" @list="setList" @reload="load(true)" />

        <div v-if="list.items.length && !closed && !showForm" class="dm-foot">
          <ElButton v-if="!full" @click="adding = true">再绑一个域名</ElButton>
          <span class="dm-tip">
            当前套餐能绑 {{ list.quota.max }} 个，已用 {{ list.quota.used }} 个。<template v-if="full">想绑更多，可以<ElButton link type="primary" @click="goPlan">升级套餐</ElButton>，或先解绑一个。</template>
          </span>
        </div>
        <p v-if="list.platform_url" class="dm-tip">平台地址一直能用：<span class="dm-url">{{ list.platform_url }}</span></p>
      </template>
    </div>
  </SiteGate>
</template>

<style scoped lang="scss">
.dm {
  display: flex;
  flex-direction: column;
  gap: 14px;
  max-width: 900px;
  padding: 16px 20px 28px;
}
.dm-new {
  padding: 16px;
  border: 1px solid var(--el-border-color-lighter);
  border-radius: 8px;
  h3 {
    font-size: 16px;
    font-weight: 600;
  }
}
.dm-tip {
  font-size: 12px;
  line-height: 1.8;
  color: var(--el-text-color-secondary);
}
.dm-url {
  word-break: break-all;
}
.dm-foot {
  display: flex;
  flex-wrap: wrap;
  gap: 10px;
  align-items: center;
}
@media (max-width: 767px) {
  .dm {
    padding: 12px;
  }
}
</style>
