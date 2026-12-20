<script setup lang="ts">
import { computed, onActivated, ref, watch } from 'vue';
import { useRoute, useRouter } from 'vue-router';
import H5QrPanel from '@/components/mobile-entry/h5-qr-panel.vue';
import { useAuthStore } from '@/store/modules/auth';
import {
  type BindProblem,
  type WeixinBindDto,
  fetchWeixinBind,
  toBindProblem,
} from '@/service/api/weixin-bind';
import StatusCard from './status-card.vue';
import BindWizard from './wizard.vue';

/** 微信服务页第一个页签「手机端入口」：左边二维码，右边公众号状态；?guide=1 时整页换成绑定向导 */
defineOptions({ name: 'WechatMobileEntry' });

const route = useRoute();
const router = useRouter();
const authStore = useAuthStore();

const bind = ref<WeixinBindDto | null>(null);
const loading = ref(false);
const problem = ref<BindProblem | null>(null);

const companyId = computed(() => Number(authStore.userInfo.companyId) || 0);
const companyName = computed(() => authStore.userInfo.companyName?.trim() || '');
const guideOpen = computed(() => route.query.guide === '1');

async function load() {
  if (loading.value) return;
  loading.value = true;
  try {
    bind.value = await fetchWeixinBind();
    problem.value = null;
  } catch (error) {
    problem.value = toBindProblem(error);
  } finally {
    loading.value = false;
  }
}

/** 向导开着这件事记在地址里：刷新、误关再开都回到原处 */
function setGuide(open: boolean) {
  if (route.name !== 'user-center_wechat-service') return;
  const query = { ...route.query };
  if (open) query.guide = '1';
  else delete query.guide;
  router.replace({ query }).catch(() => undefined);
}

watch(guideOpen, (open) => {
  if (!open) load();
});
// 首次进入和从「高级设置」切回来都会触发；那边改了密钥，这里的进度要跟着变
onActivated(load);
</script>

<template>
  <div class="wxb-page">
    <BindWizard
      v-if="guideOpen && bind"
      :bind="bind"
      :refresh="load"
      @update="bind = $event"
      @exit="setGuide(false)"
    />
    <div v-else class="wxb-cards">
      <article class="wxb-card">
        <header class="wxb-card__head"><h3>手机端二维码</h3></header>
        <p class="wxb-card__lead">
          这是本企业专用的。发到员工群，或打印出来贴在公司，扫码就能用手机办公。
        </p>
        <H5QrPanel :company-id="companyId" :company-name="companyName" :url="bind?.h5_url" />
      </article>
      <StatusCard
        :bind="bind"
        :loading="loading"
        :load-problem="problem"
        :refresh="load"
        @update="bind = $event"
        @open="setGuide(true)"
      />
    </div>
  </div>
</template>

<style lang="scss">
@use './bind.scss';
</style>
