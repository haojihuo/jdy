<script setup lang="ts">
import LogQueryPage from '../log-center/components/log-query-page.vue';

/** 平台管理 → 日志与审计 → 安全事件（平台后台 X2；A3 §2.1 S 类）。数据：log-service security_events。 */
defineOptions({ name: 'PlatformLogSecurity' });
</script>

<template>
  <LogQueryPage
    scope="platform"
    kind="security"
    title="安全事件"
    desc="登录爆破（同 IP / 同账号短时间多次失败）、平台路由越权、审计积压丢弃、导出异常等。"
    export-kind="security"
    export-label="安全事件"
  />
</template>
