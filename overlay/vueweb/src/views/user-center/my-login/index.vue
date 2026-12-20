<script setup lang="ts">
import { ElAlert } from 'element-plus';
import LogQueryPage from '@/views/platform-manage/log-center/components/log-query-page.vue';
import { tierHint, useTenantLogContext } from '@/views/platform-manage/log-center/components/use-tenant-log-context';

/**
 * 个人中心 → 我的登录记录（平台后台 X2；A3 §2.6「员工自己可以在个人中心看我的登录记录」）。头像下拉进入（补丁 89）。
 * 网关强制只查本人（user_id = 自己，不限企业）；回看天数按当前企业的套餐（免费 7 天 / 完整版 90 天）。没有导出。
 * 登录失败且没认出是谁的记录（账号不存在等）不会出现在这里。
 */
defineOptions({ name: 'UserCenterMyLogin' });

const { context, error, loading } = useTenantLogContext();
</script>

<template>
  <div v-if="loading" v-loading="true" class="h-200px" />
  <ElAlert v-else-if="error" type="error" :title="error" :closable="false" class="m-4" />
  <LogQueryPage
    v-else
    scope="tenant"
    kind="my-login"
    title="我的登录记录"
    desc="你的账号最近的登录、登出、改密记录。发现不是自己的登录，请立即修改密码并联系企业管理员。"
    :hint="tierHint(context)"
    :context="context"
  />
</template>
