<script setup lang="ts">
import LogQueryPage from '../log-center/components/log-query-page.vue';

/** 平台管理 → 日志与审计 → AI 调用（平台后台 X2；A3 §2.1 I 类）。数据：event_index 里 type=ai.* 的事件（X1 汇聚器从 ai_usage_ledger 等同步）。 */
defineOptions({ name: 'PlatformLogAi' });
</script>

<template>
  <LogQueryPage
    scope="platform"
    kind="events"
    columns-key="ai"
    title="AI 调用"
    desc="AI 生成会话、用量与扣点（由日志汇聚器从 AI 服务同步，约 1 分钟延迟）。扣点以计费流水为准。"
    :defaults="{ type: 'ai.*' }"
    export-kind="events"
    export-label="AI 调用"
  />
</template>
