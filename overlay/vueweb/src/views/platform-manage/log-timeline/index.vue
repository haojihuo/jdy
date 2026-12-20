<script setup lang="ts">
import { computed, onMounted, ref } from 'vue';
import { useRoute, useRouter } from 'vue-router';
import { ElAlert, ElButton, ElDatePicker, ElEmpty, ElInput, ElTag, ElTimeline, ElTimelineItem } from 'element-plus';
import { type LogRow, fetchPlatformLogs } from '@/service/api/log-center';
import LogDetailDrawer from '../log-center/components/log-detail-drawer.vue';
import { type TimelineItem, fmtAt, toTimeline } from '../log-center/components/log-center-dict';

/**
 * 平台管理 → 日志与审计 → 企业 / 用户时间线（平台后台 X2；A3 §2.5「快捷入口：企业时间线、用户时间线」）。
 * 同时查登录日志、操作审计、业务事件（各取最近 50 条），按时间合成一条线；点一条看详情，点「看全部」进对应分类页（带同样条件）。
 * 客户中心「日志」页签带 ?company_id= 跳到这里。每类查询都会照常记「谁看过日志」。
 */
defineOptions({ name: 'PlatformLogTimeline' });

const route = useRoute();
const router = useRouter();
const q = (k: string) => (typeof route.query[k] === 'string' ? (route.query[k] as string) : '');

const companyId = ref(q('company_id'));
const userId = ref(q('user_id'));
const range = ref<[string, string] | null>(null);
const items = ref<TimelineItem[]>([]);
const loading = ref(false);
const errors = ref<string[]>([]);
const searched = ref(false);
const detail = ref<LogRow | null>(null);

const valid = computed(() => /^\d+$/.test(companyId.value.trim()) || /^\d+$/.test(userId.value.trim()));

function base(): Record<string, unknown> {
  const p: Record<string, unknown> = { company_id: companyId.value.trim(), user_id: userId.value.trim(), page: 1, per_page: 50 };
  if (range.value) {
    p.from = range.value[0];
    p.to = range.value[1];
  }
  return p;
}

async function load() {
  if (!valid.value) return;
  loading.value = true;
  errors.value = [];
  searched.value = true;
  void router.replace({ query: { ...route.query, company_id: companyId.value.trim() || undefined, user_id: userId.value.trim() || undefined } });
  const p = base();
  const names = ['登录日志', '操作审计', '业务事件'];
  const res = await Promise.allSettled([fetchPlatformLogs('login', p), fetchPlatformLogs('audit', p), fetchPlatformLogs('events', p)]);
  const rows = res.map((r, i) => {
    if (r.status === 'fulfilled') return r.value.items;
    errors.value.push(`${names[i]}：${(r.reason as Error)?.message || '加载失败'}`);
    return [];
  });
  items.value = toTimeline(rows[0], rows[1], rows[2]);
  loading.value = false;
}

function openList(name: string) {
  const query: Record<string, string> = {};
  if (companyId.value.trim()) query.company_id = companyId.value.trim();
  if (userId.value.trim()) query.user_id = userId.value.trim();
  if (range.value) {
    query.from = range.value[0];
    query.to = range.value[1];
  }
  void router.push({ name, query }).catch(() => undefined);
}

const KIND_TEXT: Record<TimelineItem['kind'], string> = { login: '登录', audit: '操作', event: '事件' };

onMounted(() => {
  if (valid.value) void load();
});
</script>

<template>
  <div class="h-full overflow-auto p-4">
    <div class="mb-3">
      <div class="text-16px font-600">企业 / 用户时间线</div>
      <div class="text-12px text-[var(--el-text-color-secondary)]">
        填企业ID看这家企业发生了什么（含平台对它的操作），填用户ID看这个人做了什么；两个都填取交集。每类最多取最近 50 条。
      </div>
    </div>
    <div class="mb-3 flex flex-wrap items-center gap-2">
      <ElInput v-model="companyId" placeholder="企业ID" clearable style="width: 130px" class="log-tl-cid" @keyup.enter="load" />
      <ElInput v-model="userId" placeholder="用户ID" clearable style="width: 130px" @keyup.enter="load" />
      <ElDatePicker
        v-model="range"
        type="datetimerange"
        value-format="YYYY-MM-DD HH:mm:ss"
        start-placeholder="开始（默认最近 7 天）"
        end-placeholder="结束"
        style="width: 340px"
      />
      <ElButton type="primary" :disabled="!valid" :loading="loading" @click="load">查看</ElButton>
      <template v-if="searched">
        <ElButton link type="primary" @click="openList('platform-manage_log-login')">看全部登录</ElButton>
        <ElButton link type="primary" @click="openList('platform-manage_log-audit')">看全部操作</ElButton>
        <ElButton link type="primary" @click="openList('platform-manage_log-events')">看全部事件</ElButton>
      </template>
    </div>
    <ElAlert v-for="e in errors" :key="e" type="warning" :title="e" :closable="false" class="mb-2" />
    <ElEmpty v-if="!searched" description="输入企业ID或用户ID" :image-size="80" />
    <ElEmpty v-else-if="!loading && items.length === 0" description="这段时间没有记录" :image-size="80" />
    <ElTimeline v-else v-loading="loading" class="log-timeline pl-4">
      <ElTimelineItem v-for="it in items" :key="it.key" :timestamp="fmtAt(it.at)" placement="top" :type="it.tag">
        <div class="cursor-pointer" @click="detail = it.row">
          <ElTag size="small" effect="plain" class="mr-6px">{{ KIND_TEXT[it.kind] }}</ElTag>
          <span class="font-600">{{ it.title }}</span>
          <div v-if="it.sub" class="mt-2px text-12px text-[var(--el-text-color-secondary)]">{{ it.sub }}</div>
        </div>
      </ElTimelineItem>
    </ElTimeline>
    <LogDetailDrawer :row="detail" @close="detail = null" />
  </div>
</template>
