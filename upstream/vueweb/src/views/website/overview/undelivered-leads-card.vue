<script setup lang="ts">
import { computed, onMounted, ref } from 'vue';
import { ElButton, ElCard, ElMessage, ElMessageBox, ElTag } from 'element-plus';
import { extractWebsiteErrorMessage } from '@/service/api/website';
import {
  type UndeliveredLeads,
  dismissUndeliveredLead,
  fetchUndeliveredLeads,
  retryUndeliveredLead,
} from '@/service/api/website-leads';
import { formatTime } from '../components/website-view';

/**
 * 官网概览 ·「没送达的留言」（G4 2026-12-19）：留言没写进绑定的表单时，在这里能看到内容、重新投递或标记已处理。
 * 没有这类留言时只显示一行「全部送达」。
 */
defineOptions({ name: 'WebsiteUndeliveredLeadsCard' });

const data = ref<UndeliveredLeads | null>(null);
const error = ref('');
const loading = ref(false);
const busy = ref<number | null>(null);
const expanded = ref(false);

const total = computed(() => (data.value ? data.value.failed + data.value.pending : 0));
const shown = computed(() => (data.value ? (expanded.value ? data.value.items : data.value.items.slice(0, 3)) : []));

async function load(): Promise<void> {
  loading.value = true;
  try {
    data.value = await fetchUndeliveredLeads();
    error.value = '';
  } catch (e) {
    error.value = extractWebsiteErrorMessage(e, '没送达的留言加载失败');
  } finally {
    loading.value = false;
  }
}

async function retry(id: number): Promise<void> {
  busy.value = id;
  try {
    const r = await retryUndeliveredLead(id);
    if (r.status === 'ok') ElMessage.success('已写进留言表单');
    else ElMessage.warning(r.reason || '还是没写进去，请检查接收留言的表单');
    await load();
  } catch (e) {
    ElMessage.error(extractWebsiteErrorMessage(e, '重新投递失败'));
  } finally {
    busy.value = null;
  }
}

async function dismiss(id: number): Promise<void> {
  try {
    await ElMessageBox.confirm('标记为已处理后，这条留言的内容会被清除，不能再重新投递。确定已经线下联系过了吗？', '标记已处理', {
      type: 'warning',
      confirmButtonText: '已处理，清除',
      cancelButtonText: '取消',
    });
  } catch {
    return;
  }
  busy.value = id;
  try {
    await dismissUndeliveredLead(id);
    ElMessage.success('已标记处理');
    await load();
  } catch (e) {
    ElMessage.error(extractWebsiteErrorMessage(e, '操作失败'));
  } finally {
    busy.value = null;
  }
}

onMounted(load);
defineExpose({ load });
</script>

<template>
  <ElCard shadow="never" class="ul-card">
    <template #header>
      <div class="ul-head">
        <b>没送达的留言</b>
        <ElTag v-if="data && data.failed" type="danger" size="small">{{ data.failed }} 条没送达</ElTag>
        <ElTag v-if="data && data.pending" type="warning" size="small" effect="plain">{{ data.pending }} 条自动重试中</ElTag>
        <ElButton size="small" text :loading="loading" class="ul-refresh" @click="load">刷新</ElButton>
      </div>
    </template>
    <p v-if="error" class="ul-muted">{{ error }}</p>
    <p v-else-if="data && !total" class="ul-muted">访客留言都已写进绑定的表单。</p>
    <template v-else-if="data">
      <p class="ul-muted">
        这些留言没能写进绑定的表单，访客已看到「请直接电话联系」的提示。请尽快联系对方；检查好表单后可以「重新投递」。
      </p>
      <div v-for="it in shown" :key="it.id" class="ul-item">
        <div class="ul-meta">
          <ElTag :type="it.status === 'failed' ? 'danger' : 'warning'" size="small" effect="plain">
            {{ it.status === 'failed' ? '没送达' : '重试中' }}
          </ElTag>
          <span>{{ formatTime(it.created_at) }}</span>
          <span class="ul-reason">{{ it.reason }}</span>
        </div>
        <dl v-if="it.fields.length" class="ul-fields">
          <template v-for="(f, i) in it.fields" :key="i">
            <dt>{{ f.label }}</dt>
            <dd>{{ f.value }}</dd>
          </template>
        </dl>
        <p v-else class="ul-muted">{{ it.readable ? '（内容为空）' : '（内容读不出来了）' }}</p>
        <div class="ul-ops">
          <ElButton size="small" type="primary" plain :loading="busy === it.id" :disabled="!it.readable" @click="retry(it.id)">重新投递</ElButton>
          <ElButton size="small" :disabled="busy === it.id" @click="dismiss(it.id)">标记已处理</ElButton>
        </div>
      </div>
      <ElButton v-if="data.items.length > 3" size="small" text type="primary" @click="expanded = !expanded">
        {{ expanded ? '收起' : `查看全部 ${data.items.length} 条` }}
      </ElButton>
    </template>
  </ElCard>
</template>

<style scoped lang="scss">
.ul-head {
  display: flex;
  align-items: center;
  gap: 8px;
}
.ul-refresh {
  margin-left: auto;
}
.ul-muted {
  font-size: 12px;
  color: var(--el-text-color-secondary);
  line-height: 1.7;
  margin: 0 0 8px;
}
.ul-item {
  border-top: 1px solid var(--el-border-color-lighter);
  padding: 10px 0;
}
.ul-meta {
  display: flex;
  align-items: center;
  flex-wrap: wrap;
  gap: 8px;
  font-size: 12px;
  color: var(--el-text-color-secondary);
}
.ul-reason {
  color: var(--el-color-danger);
}
.ul-fields {
  display: grid;
  grid-template-columns: max-content 1fr;
  gap: 4px 12px;
  margin: 8px 0;
  font-size: 13px;
  dt {
    color: var(--el-text-color-secondary);
  }
  dd {
    margin: 0;
    white-space: pre-wrap;
    word-break: break-all;
  }
}
.ul-ops {
  display: flex;
  gap: 8px;
}
</style>
