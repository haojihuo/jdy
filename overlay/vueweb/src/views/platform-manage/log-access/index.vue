<script setup lang="ts">
import LogQueryPage from '../log-center/components/log-query-page.vue';

/** 平台管理 → 日志与审计 → 谁看过日志（平台后台 X2；A3 §2.5「访问审计」）。数据：log-service log_access_audit（只追加）。 */
defineOptions({ name: 'PlatformLogAccess' });
</script>

<template>
  <LogQueryPage
    scope="platform"
    kind="access"
    title="谁看过日志"
    desc="每一次查询日志（含企业端成员查看本企业日志、导出时的逐页读取）都会记一条：谁、什么时候、什么条件、返回多少行。本页的查询本身也会被记录。"
    export-kind="access"
    export-label="日志访问记录"
  />
</template>
