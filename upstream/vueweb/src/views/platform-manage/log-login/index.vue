<script setup lang="ts">
import LogQueryPage from '../log-center/components/log-query-page.vue';

/** 平台管理 → 日志与审计 → 登录日志（平台后台 X2；A3 §2.1 L 类）。数据：log-service login_logs，经网关 /api/v1/platform/logs/login。 */
defineOptions({ name: 'PlatformLogLogin' });
</script>

<template>
  <LogQueryPage
    scope="platform"
    kind="login"
    title="登录日志"
    desc="密码 / 短信 / 微信 / 委托进入的成功与失败；账号只存掩码，按账号查时由服务端比对。时间按北京时间显示，默认最近 7 天，单次最多 90 天。"
    export-kind="login"
    export-label="登录日志"
  />
</template>
