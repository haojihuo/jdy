<script setup lang="ts">
import { computed, onMounted, ref } from 'vue';
import { ElAlert, ElButton, ElCard, ElEmpty, ElProgress, ElSkeleton } from 'element-plus';
import { type CdnUsage, type EgressIps, cdnErrorMessage, fetchCdnUsage, fetchEgressIps } from '@/service/api/site-domain-admin';
import { formatBytes, formatTime, usageLevel, usagePercent } from './site-domain-view';

/** 平台「CDN 与域名 → 用量」：共用流量、刷新次数、按企业和域名拆分、CDN 回源 IP 名单 */
defineOptions({ name: 'SiteDomainCdnUsage' });

const loading = ref(true);
const error = ref('');
const u = ref<CdnUsage | null>(null);
const eg = ref<EgressIps | null>(null);
const egError = ref('');

async function load(): Promise<void> {
  loading.value = true;
  error.value = '';
  egError.value = '';
  const [a, b] = await Promise.allSettled([fetchCdnUsage(30), fetchEgressIps()]);
  if (a.status === 'fulfilled') u.value = a.value;
  else error.value = cdnErrorMessage(a.reason, '用量加载失败');
  if (b.status === 'fulfilled') eg.value = b.value;
  else egError.value = cdnErrorMessage(b.reason, '回源 IP 名单加载失败');
  loading.value = false;
}

const flow = computed(() => usagePercent(u.value?.quota.used_bytes ?? null, u.value?.quota.bytes ?? null));
const purge = computed(() => usagePercent(u.value?.purge.used_this_cycle ?? null, u.value?.purge.limit ?? null));
const max = computed(() => Math.max(1, ...(u.value?.days || []).map((d) => d.bytes)));
const rows = computed(() => [...(u.value?.companies || [])].sort((a, b) => b.bytes - a.bytes));

onMounted(load);
</script>

<template>
  <ElSkeleton v-if="loading && !u" :rows="6" animated />
  <div v-else class="cu">
    <template v-if="error">
      <ElAlert type="error" :title="error" :closable="false" show-icon />
      <div><ElButton @click="load">重试</ElButton></div>
    </template>
    <template v-else-if="u">
      <ElAlert v-if="u.quota.level === 'critical'" type="error" :closable="false" show-icon title="流量快用完了，用完后所有绑了域名的官网都可能打不开。请尽快到 CDN 后台续费或加流量。" />
      <ElAlert v-else-if="u.quota.level === 'warn'" type="warning" :closable="false" show-icon title="流量已经用了七成以上，请留意剩余天数，考虑提前续费或加流量。" />
      <div class="cu-two">
        <ElCard shadow="never">
          <div class="cu-k">套餐流量（所有域名共用）</div>
          <div class="cu-v">{{ formatBytes(u.quota.used_bytes) }} <small>/ {{ formatBytes(u.quota.bytes) }}</small></div>
          <ElProgress :percentage="flow ?? 0" :status="usageLevel(flow)">{{ flow ?? 0 }}%</ElProgress>
          <div class="cu-k">{{ u.quota.cycle_start ? `从 ${u.quota.cycle_start.slice(0, 10)} 开始算` : '还没填套餐从哪天开始算，请到「接入配置」第 4 步填' }}</div>
        </ElCard>
        <ElCard shadow="never">
          <div class="cu-k">刷新和预热（所有域名共用，续费后重置）</div>
          <div class="cu-v">{{ u.purge.used_this_cycle }} <small>/ {{ u.purge.limit }} 次</small></div>
          <ElProgress :percentage="purge ?? 0" :status="usageLevel(purge)">{{ purge ?? 0 }}%</ElProgress>
          <div class="cu-k">只算本系统用掉的，在 CDN 后台手动刷新的不在内。</div>
        </ElCard>
      </div>
      <ElCard shadow="never">
        <template #header><b>最近 30 天每天流量</b></template>
        <div v-if="u.days.some((d) => d.bytes)" class="cu-bars" role="img" aria-label="最近 30 天每天流量柱状图">
          <i v-for="d in u.days" :key="d.day" :style="{ height: `${Math.max(2, (d.bytes / max) * 100)}%` }" :title="`${d.day}：${formatBytes(d.bytes)}，${d.requests} 次请求`" />
        </div>
        <ElEmpty v-else :image-size="60" description="还没有流量" />
        <div v-if="u.days.some((d) => d.bytes)" class="cu-ends"><span>{{ u.days[0].day }}</span><span>最高 {{ formatBytes(max) }}</span><span>{{ u.days[u.days.length - 1].day }}</span></div>
      </ElCard>
      <ElCard shadow="never">
        <template #header><b>哪家用得多</b></template>
        <ElEmpty v-if="!rows.length" :image-size="60" description="还没有数据" />
        <div v-for="c in rows" :key="c.company_id" class="cu-co">
          <div class="cu-line"><b>{{ c.site_name || '官网' }}（企业 #{{ c.company_id }}）</b><span>{{ formatBytes(c.bytes) }} · {{ c.requests }} 次</span></div>
          <div v-for="d in c.domains" :key="d.domain" class="cu-line cu-k"><span>{{ d.domain }}</span><span>{{ formatBytes(d.bytes) }} · {{ d.requests }} 次</span></div>
        </div>
        <div v-if="u.other.bytes || u.other.requests" class="cu-line cu-k"><span>对不上企业的（多半是已解绑的域名）</span><span>{{ formatBytes(u.other.bytes) }} · {{ u.other.requests }} 次</span></div>
        <p v-for="n in u.notes" :key="n" class="cu-k">{{ n }}</p>
        <p class="cu-k">{{ u.collected_at ? `${formatTime(u.collected_at)} 更新` : '还没有从 CDN 取过数' }}</p>
      </ElCard>
    </template>
    <ElCard shadow="never">
      <template #header><b>CDN 回源 IP 名单</b></template>
      <ElAlert v-if="egError" type="error" :title="egError" :closable="false" show-icon />
      <template v-else-if="eg">
        <ElAlert v-if="!eg.ips.length && !eg.extra.length" type="error" :closable="false" show-icon title="名单是空的，官网机现在会拒绝所有访问，绑了域名的官网都打不开。" />
        <ElAlert v-else-if="eg.stale" type="warning" :closable="false" show-icon :title="`名单很久没更新了，用的是上一次的。${eg.error || ''}`" />
        <p class="cu-k">只有从这些地址来的请求，官网机才放行。系统自动更新，不用手工改。</p>
        <div class="cu-ips"><code v-for="ip in [...eg.ips, ...eg.extra]" :key="ip">{{ ip }}</code></div>
        <p class="cu-k">{{ formatTime(eg.updated_at) }} 更新</p>
      </template>
    </ElCard>
  </div>
</template>

<style scoped lang="scss">
.cu {
  display: flex;
  flex-direction: column;
  gap: 12px;
  max-width: 980px;
}
.cu-two {
  display: grid;
  grid-template-columns: repeat(auto-fit, minmax(260px, 1fr));
  gap: 12px;
}
.cu-k {
  font-size: 12px;
  line-height: 1.9;
  color: var(--el-text-color-secondary);
}
.cu-v {
  margin: 4px 0;
  font-size: 22px;
  font-weight: 600;
  small {
    font-size: 13px;
    font-weight: 400;
    color: var(--el-text-color-secondary);
  }
}
.cu-bars {
  display: flex;
  align-items: flex-end;
  gap: 2px;
  height: 120px;
  i {
    flex: 1;
    background: var(--el-color-primary);
    border-radius: 3px 3px 0 0;
  }
}
.cu-ends,
.cu-line {
  display: flex;
  justify-content: space-between;
  gap: 12px;
}
.cu-ends {
  margin-top: 6px;
  font-size: 12px;
  color: var(--el-text-color-secondary);
}
.cu-line > :first-child {
  min-width: 0;
  word-break: break-all;
}
.cu-line > :last-child {
  flex-shrink: 0;
}
.cu-co {
  padding: 8px 0;
  border-bottom: 1px solid var(--el-border-color-lighter);
}
.cu-ips {
  display: flex;
  flex-wrap: wrap;
  gap: 6px;
  code {
    padding: 0 8px;
    word-break: break-all;
    background: var(--el-fill-color);
    border-radius: 4px;
  }
}
</style>
