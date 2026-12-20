<script setup lang="ts">
import { ElAlert } from 'element-plus';
import LogQueryPage from '@/views/platform-manage/log-center/components/log-query-page.vue';
import { useTenantLogContext } from '@/views/platform-manage/log-center/components/use-tenant-log-context';

/**
 * 安全 → 平台操作记录（平台后台 X2；A3 §2.6、product/07 §2.5）。平台工作人员对本企业做过的敏感操作（L2 及以上：查看客户详情、改套餐、调账等）。
 * 只给企业超级管理员，需要 operationLog 权益；操作人只显示「平台客服 张*」，不显示平台员工 ID / IP。
 */
defineOptions({ name: 'OrgSecurityPlatformOps' });

const { context, error, loading } = useTenantLogContext();
</script>

<template>
  <div v-if="loading" v-loading="true" class="h-200px" />
  <ElAlert v-else-if="error" type="error" :title="error" :closable="false" class="m-4" />
  <ElAlert v-else-if="context && !context.is_super" type="info" title="只有企业超级管理员可以查看平台操作记录。" :closable="false" class="m-4" />
  <LogQueryPage
    v-else
    scope="tenant"
    kind="platform-ops"
    title="平台操作记录"
    desc="平台工作人员对本企业做过的敏感操作（查看客户详情、调整套餐、调账等），每一条都有原因与审批记录可追溯。"
    :context="context"
    export-kind="platform-ops"
    export-label="平台操作记录"
  />
</template>
