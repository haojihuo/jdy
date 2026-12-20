<script setup lang="ts">
import { computed } from 'vue';
import { useRouter } from 'vue-router';
import { ElButton, ElEmpty } from 'element-plus';

/**
 * 日志页签：本企业的登录 / 操作时间线在日志中心（W1 log-service + A3 页面）按企业过滤查看。
 * custops 不转存这部分（C0 §4.5 logs 行：「跳日志中心」）；日志中心页面还没上线时按钮置灰。
 * 平台对该企业的操作见「平台操作记录」页签。
 */
defineOptions({ name: 'CustomerCenterTabLogs' });

const props = defineProps<{ companyId: number }>();
const emit = defineEmits<{ jump: [tab: Api.CustomerCenter.TabKey] }>();
const router = useRouter();

/** 日志中心候选路由（A3 页面上线后按实际 routeKey 补一项即可） */
const LOG_CENTER_ROUTES = ['platform-manage_log-timeline', 'platform-manage_log-login', 'platform-manage_log-audit']; // X2：日志中心按企业时间线打开

const target = computed(() => LOG_CENTER_ROUTES.map((n) => router.getRoutes().find((r) => r.name === n)).find(Boolean) ?? null);

function open() {
  if (!target.value) return;
  void router.push({ path: target.value.path, query: { company_id: String(props.companyId) } });
}
</script>

<template>
  <ElEmpty :image-size="80">
    <template #description>
      <div class="font-600">登录与操作日志在「日志中心」查看</div>
      <div class="cc-muted mt-4px">
        {{ target ? '将按本企业过滤打开日志中心。' : '日志中心页面上线后，这里可以一键按本企业过滤跳转。' }}
      </div>
    </template>
    <div class="flex gap-8px justify-center">
      <ElButton type="primary" :disabled="!target" class="cc-open-log-center" @click="open">到日志中心查看</ElButton>
      <ElButton @click="emit('jump', 'platform-ops')">看平台操作记录</ElButton>
    </div>
  </ElEmpty>
</template>
