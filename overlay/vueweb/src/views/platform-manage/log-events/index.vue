<script setup lang="ts">
import LogQueryPage from '../log-center/components/log-query-page.vue';

/** 平台管理 → 日志与审计 → 业务事件（平台后台 X2；A3 §2.1 B 类）。数据：log-service event_index（只存索引，明细在各服务）。 */
defineOptions({ name: 'PlatformLogEvents' });
</script>

<template>
  <LogQueryPage
    scope="platform"
    kind="events"
    title="业务事件"
    desc="审批动作、市场安装、推广点击、短信、单据、客户运营等业务事件的统一索引；明细以各业务服务为准。类型支持前缀，如 market.*。"
    export-kind="events"
    export-label="业务事件"
  />
</template>
