<script setup lang="ts">
import { ref } from 'vue';
import { ElAlert, ElRadioButton, ElRadioGroup } from 'element-plus';
import CdnSettings from './cdn-settings.vue';
import DomainTable from './domain-table.vue';
import CdnUsage from './cdn-usage.vue';
import CdnEvents from './cdn-events.vue';
import { fetchCdnSettings } from '@/service/api/site-domain-admin';

/** 官网自有域名 D3：平台「企业官网 → CDN 与域名」（契约 product/51 §5） */
defineOptions({ name: 'SiteDomainTab' });

type View = 'settings' | 'domains' | 'usage' | 'events';
const view = ref<View>('settings');
const simulated = ref(false);
const eventDomain = ref<{ id: number; display: string } | null>(null);

async function onView(): Promise<void> {
  eventDomain.value = null;
  if (view.value === 'settings') return;
  // 停在别的页时别人可能改了运行方式，「模拟」提示要跟上；读不到就保持原样，各页自己会报错
  simulated.value = await fetchCdnSettings().then((v) => v.simulated).catch(() => simulated.value);
}
function showEvents(d: { id: number; display: string }): void {
  eventDomain.value = { id: d.id, display: d.display };
  view.value = 'events';
}
</script>

<template>
  <div class="sdt">
    <ElAlert v-if="simulated" class="mb-3" type="warning" effect="dark" :closable="false" show-icon title="当前是模拟，不会真的生效" description="没有连真实的 CDN。这里的域名、证书、流量都是演示，客户的域名不会真的能访问。" />
    <ElRadioGroup v-model="view" class="mb-3" @change="onView">
      <ElRadioButton value="settings">接入配置</ElRadioButton>
      <ElRadioButton value="domains">域名管理</ElRadioButton>
      <ElRadioButton value="usage">用量</ElRadioButton>
      <ElRadioButton value="events">操作记录</ElRadioButton>
    </ElRadioGroup>
    <KeepAlive><CdnSettings v-if="view === 'settings'" @loaded="(v) => (simulated = v.simulated)" /></KeepAlive>
    <DomainTable v-if="view === 'domains'" @events="showEvents" />
    <CdnUsage v-else-if="view === 'usage'" />
    <CdnEvents v-else-if="view === 'events'" :domain="eventDomain" @clear="eventDomain = null" />
  </div>
</template>
