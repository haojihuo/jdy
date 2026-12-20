<script setup lang="ts">
import LogQueryPage from '../log-center/components/log-query-page.vue';

/** 平台管理 → 日志与审计 → 操作审计（平台后台 X2；A3 §2.1 A / P 类）。数据：log-service audit_logs。 */
defineOptions({ name: 'PlatformLogAudit' });
</script>

<template>
  <LogQueryPage
    scope="platform"
    kind="audit"
    title="操作审计"
    desc="企业侧与平台侧的写操作和敏感读（看客户详情、导出等），含级别、原因与双审单号。按「侧」筛平台员工的操作。"
    export-kind="audit"
    export-label="操作审计"
  />
</template>
