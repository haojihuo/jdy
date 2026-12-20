<script setup lang="ts">
import { ElAlert } from 'element-plus';
import LogQueryPage from '@/views/platform-manage/log-center/components/log-query-page.vue';
import { tierHint, useTenantLogContext } from '@/views/platform-manage/log-center/components/use-tenant-log-context';

/**
 * 安全 → 登录日志（平台后台 X2；A3 §2.6、契约 E5）。本企业成员的登录记录（时间、方式、IP、设备、结果）。
 * 范围由网关强制：只能看本企业；员工只能看自己（员工一般从头像下拉「我的登录记录」进）。
 * 免费版最近 7 天；完整版（operationLog 权益）90 天并可导出。
 */
defineOptions({ name: 'OrgSecurityLoginLog' });

const { context, error, loading } = useTenantLogContext();
</script>

<template>
  <div v-if="loading" v-loading="true" class="h-200px" />
  <ElAlert v-else-if="error" type="error" :title="error" :closable="false" class="m-4" />
  <LogQueryPage
    v-else
    scope="tenant"
    kind="login"
    title="登录日志"
    :desc="context?.is_admin ? '本企业成员的登录记录。' : '你在本企业的登录记录。'"
    :hint="tierHint(context)"
    :context="context"
    export-kind="login"
    export-label="登录日志"
  />
</template>
