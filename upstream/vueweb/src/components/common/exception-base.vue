<script lang="ts" setup>
import { computed, ref } from 'vue';
import { useRoute, useRouter } from 'vue-router'; // jdy2-audit: Z-176 import
import { useRouteStore } from '@/store/modules/route'; // jdy2-partner-sider
import { useRouterPush } from '@/hooks/common/router';
import { $t } from '@/locales';

defineOptions({ name: 'ExceptionBase' });

type ExceptionType = '403' | '404' | '500';

interface Props {
  /**
   * Exception type
   *
   * - 403: no permission
   * - 404: not found
   * - 500: service error
   */
  type: ExceptionType;
}

const props = defineProps<Props>();

const { routerPushByKey } = useRouterPush();

const iconMap: Record<ExceptionType, string> = {
  '403': 'no-permission',
  '404': 'not-found',
  '500': 'service-error',
};

const icon = computed(() => iconMap[props.type]);

// jdy2-audit: Z-176 exception text
// 原来异常页只有一张大图和「返回首页」，用户不知道是没权限、套餐没开还是服务出错。
// ?reason=plan 时按套餐原因提示（路由守卫目前不带 reason，默认按权限说明）。
const jdy2Route = useRoute();
// jdy2-partner-sider: 伙伴中心菜单没取到（路由守卫带 reason=menu-failed），给重试，成功后回到原来要去的伙伴页面
const menuFailed = computed(
  () =>
    props.type === '403' &&
    jdy2Route.query.reason === 'menu-failed' &&
    /^\/partner-(center|join)([/?]|$)/.test(String(jdy2Route.query.from ?? '')),
);
const router = useRouter();
const retrying = ref(false);
async function retryMenu() {
  retrying.value = true;
  try {
    const routeStore = useRouteStore();
    await routeStore.refreshAuthoritativeMenu();
    if (routeStore.menuLoadState === 'ready') await router.replace(String(jdy2Route.query.from));
  } finally {
    retrying.value = false;
  }
}
const jdy2ExceptionText = computed(() => {
  if (props.type === '403') {
    if (jdy2Route.query.reason === 'plan') {
      return {
        title: '当前套餐未包含此功能',
        description: '企业当前的套餐没有开通这个功能。如需使用，请联系企业管理员升级套餐。',
      };
    }
    if (menuFailed.value) {
      return {
        title: '菜单没有加载出来',
        description: '可能是网络慢或服务暂时忙，不是你没有权限。请点「重试」。',
      };
    }
    return {
      title: '无权访问此页面',
      description: '你的账号没有这个页面的访问权限，或企业未开通该功能。如需使用，请联系企业管理员开通菜单权限。',
    };
  }
  if (props.type === '404') {
    return { title: '页面不存在', description: '你访问的页面不存在或已被移除，请检查链接是否正确。' };
  }
  return {
    title: '服务暂时不可用',
    description: '服务器处理请求时出错，请稍后刷新重试；如果问题持续存在，请联系管理员。',
  };
});
</script>

<template>
  <div class="size-full min-h-520px flex-col-center gap-24px overflow-hidden">
    <div class="flex text-400px text-primary">
      <SvgIcon :local-icon="menuFailed ? iconMap['500'] : icon" />
    </div>
    <!-- jdy2-audit: Z-176 exception template -->
    <div class="max-w-480px px-16px text-center">
      <h1 class="m-0 text-20px font-600 text-[var(--el-text-color-primary)]">{{ jdy2ExceptionText.title }}</h1>
      <p class="mb-0 mt-8px text-14px leading-22px text-[var(--el-text-color-regular)]">
        {{ jdy2ExceptionText.description }}
      </p>
    </div>
    <ElButton v-if="menuFailed" type="primary" :loading="retrying" @click="retryMenu">重试</ElButton>
    <ElButton :type="menuFailed ? undefined : 'primary'" class="!ml-0" @click="routerPushByKey('root')">
      {{ $t('common.backToHome') }}
    </ElButton>
  </div>
</template>

<style scoped></style>
