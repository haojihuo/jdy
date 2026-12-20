<script setup lang="ts">
import { onMounted, ref, watch } from 'vue';
import { ElEmpty, ElTimeline, ElTimelineItem } from 'element-plus';
import { fetchDelegationTimeline } from '@/service/api/partner-delegation';
import { usePartnerError } from '@/components/partner/use-partner-error';
import { fmtTime, statusMeta } from './delegation-dict';

/** 委托时间线（状态流转与关键事件） */
defineOptions({ name: 'DelegationTimeline' });

const props = defineProps<{ id: number; side: 'customer' | 'workbench' | 'admin' }>();
const items = ref<Api.PartnerDelegation.TimelineItem[]>([]);
const loading = ref(false);
const { handlePartnerError } = usePartnerError();

const SIDE: Record<string, string> = { customer: '企业', partner: '服务商', platform: '平台', system: '系统' };

async function load() {
  loading.value = true;
  try {
    items.value = await fetchDelegationTimeline(props.id, props.side);
  } catch (e) {
    handlePartnerError(e, '时间线加载失败');
  } finally {
    loading.value = false;
  }
}

watch(() => props.id, load);
onMounted(load);
</script>

<template>
  <div v-loading="loading">
    <ElEmpty v-if="!items.length && !loading" description="暂无记录" :image-size="60" />
    <ElTimeline v-else>
      <ElTimelineItem v-for="it in items" :key="it.seq" :timestamp="fmtTime(it.created_at)" placement="top">
        <div class="text-13px">
          <span class="font-medium">{{ it.event }}</span>
          <span v-if="it.to_status" class="ml-6px text-#606266">→ {{ statusMeta(it.to_status).label }}</span>
          <span class="ml-6px text-#909399">{{ SIDE[it.actor_side || ''] || it.actor_side || '' }}{{ it.actor_name ? ` · ${it.actor_name}` : '' }}</span>
        </div>
      </ElTimelineItem>
    </ElTimeline>
  </div>
</template>
