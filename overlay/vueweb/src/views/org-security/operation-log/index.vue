<script setup lang="ts">
import { ElAlert } from 'element-plus';
import LogQueryPage from '@/views/platform-manage/log-center/components/log-query-page.vue';
import { tierHint, useTenantLogContext } from '@/views/platform-manage/log-center/components/use-tenant-log-context';

/**
 * 安全 → 操作日志（平台后台 X2；A3 §2.6、契约 E5）。本企业成员的写操作（表单 / 系统设计、权限、成员、数据增删改、导入导出、设置）。
 * 需要 operationLog 权益（完整版）；免费版接口回 FEATURE_NOT_IN_PLAN，页面显示升级提示。服务商委托期间的操作见「委托操作」。
 */
defineOptions({ name: 'OrgSecurityOperationLog' });

const { context, error, loading } = useTenantLogContext();
</script>

<template>
  <div v-if="loading" v-loading="true" class="h-200px" />
  <ElAlert v-else-if="error" type="error" :title="error" :closable="false" class="m-4" />
  <LogQueryPage
    v-else
    scope="tenant"
    kind="audit"
    title="操作日志"
    desc="本企业成员的操作记录（不记录表单内容本身）。服务商委托期间的操作在「委托操作」里看。"
    :hint="context?.tier === 'full' ? tierHint(context) : ''"
    :context="context"
    export-kind="audit"
    export-label="操作日志"
  />
</template>
