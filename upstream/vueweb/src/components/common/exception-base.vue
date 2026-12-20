<script lang="ts" setup>
import { computed } from 'vue';
import { useRoute } from 'vue-router'; // jdy2-audit: Z-176 import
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
const jdy2ExceptionText = computed(() => {
  if (props.type === '403') {
    if (jdy2Route.query.reason === 'plan') {
      return {
        title: '当前套餐未包含此功能',
        description: '企业当前的套餐没有开通这个功能。如需使用，请联系企业管理员升级套餐。',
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
      <SvgIcon :local-icon="icon" />
    </div>
    <!-- jdy2-audit: Z-176 exception template -->
    <div class="max-w-480px px-16px text-center">
      <h1 class="m-0 text-20px font-600 text-[var(--el-text-color-primary)]">{{ jdy2ExceptionText.title }}</h1>
      <p class="mb-0 mt-8px text-14px leading-22px text-[var(--el-text-color-regular)]">
        {{ jdy2ExceptionText.description }}
      </p>
    </div>
    <ElButton type="primary" @click="routerPushByKey('root')">
      {{ $t('common.backToHome') }}
    </ElButton>
  </div>
</template>

<style scoped></style>
