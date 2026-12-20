<script setup lang="ts">
import { onMounted, ref } from 'vue';
import { ElAlert, ElButton, ElCard, ElIcon, ElMessage, ElMessageBox, ElOption, ElSelect, ElTable, ElTableColumn, ElTag } from 'element-plus';
import { Refresh } from '@element-plus/icons-vue';
import {
  type AiModelEndpointStatus,
  type AiModelProbeResult,
  type AiModelPurposeStatus,
  type AiModelsStatus,
  contextErrorMessage,
  fetchModelsStatus,
  pinModel,
  probeModel,
  probeProviders,
} from '@/service/api/ai-context';

/**
 * 平台管理 → AI 模型主备（契约 17 · A1，AG1）。只有平台企业超管能看能改（后端再判一次）。
 *
 * 每个用途（生成主链路 / 轻量判断 / 看图 / 文档解析 / 联网搜索 / AI 问数）一张卡：主备端点、当前在用、熔断状态、最近失败；
 * 「切到这个」= 手动钉住（它失败了仍会按顺序往后换）；「交还自动」= 回到主模型优先 + 熔断自动切换。
 * 页面上只显示「是否已配置密钥」，不显示密钥。
 */
const loading = ref(false);
const status = ref<AiModelsStatus | null>(null);
const error = ref('');
const probing = ref('');
const probingAll = ref(false);
const probeResults = ref<AiModelProbeResult[] | null>(null);
const kimiReady = ref(false);

/** 「探测全部提供方」：每个配了密钥的提供方各发一次极小的真实调用（与生成链路同样的参数），点数记到平台企业 */
async function probeAll() {
  try {
    await ElMessageBox.confirm(
      '对每个已配置密钥的模型提供方各发一次极小的真实调用（JSON 模式），会消耗少量点数，记到平台企业。继续？',
      '探测全部提供方',
      { type: 'info' },
    );
  } catch {
    return;
  }
  probingAll.value = true;
  try {
    const r = await probeProviders();
    probeResults.value = r.results;
    kimiReady.value = r.kimi_ready;
    const bad = r.results.filter(x => !x.ok).length;
    if (bad === 0) ElMessage.success(`全部通过（${r.results.length} 个）`);
    else ElMessage.warning(`${bad} 个不通，见下方原因`);
    await load();
  } catch (err) {
    ElMessage.error(contextErrorMessage(err, '探测失败'));
  } finally {
    probingAll.value = false;
  }
}

async function load() {
  loading.value = true;
  error.value = '';
  try {
    status.value = await fetchModelsStatus();
  } catch (e) {
    error.value = contextErrorMessage(e, '加载失败');
  } finally {
    loading.value = false;
  }
}

function fmt(ts: number | null | undefined) {
  if (!ts) return '—';
  return new Date(ts * 1000).toLocaleString();
}

async function pin(p: AiModelPurposeStatus, endpoint: string | null) {
  const target = endpoint ? p.endpoints.find(e => e.id === endpoint)?.label : '自动';
  try {
    await ElMessageBox.confirm(
      endpoint ? `「${p.label}」改为优先用 ${target}（${endpoint}）？它失败时仍会按顺序自动换备用。` : `「${p.label}」交还自动切换（主模型优先）？`,
      '切换模型',
      { type: 'warning' },
    );
  } catch {
    return;
  }
  try {
    await pinModel(p.purpose, endpoint);
    ElMessage.success('已切换');
    await load();
  } catch (e) {
    ElMessage.error(contextErrorMessage(e, '切换失败'));
  }
}

async function probe(p: AiModelPurposeStatus, e: AiModelEndpointStatus) {
  probing.value = `${p.purpose}|${e.id}`;
  try {
    const r = await probeModel(p.purpose, e.id);
    if (r.ok) ElMessage.success(`${e.label} 正常（${r.model}，${r.ms} ms）`);
    else ElMessage.error(`${e.label} 不通：${r.reason_text ? `${r.reason_text}｜` : ''}${r.error ?? ''}`);
    await load();
  } catch (err) {
    ElMessage.error(contextErrorMessage(err, '探测失败'));
  } finally {
    probing.value = '';
  }
}

function stateTag(e: AiModelEndpointStatus): { text: string; type: 'success' | 'warning' | 'danger' | 'info' } {
  if (!e.configured) return { text: '未配置', type: 'info' };
  if (e.resting_until) return { text: `熔断中（至 ${fmt(e.resting_until)}）`, type: 'danger' };
  if (e.recent_failures > 0) return { text: `近期失败 ${e.recent_failures} 次`, type: 'warning' };
  return { text: '正常', type: 'success' };
}

onMounted(load);
</script>

<template>
  <div class="h-full overflow-auto p-4">
    <div class="mb-3 flex items-center justify-between">
      <div>
        <div class="text-16px font-600">AI 模型主备</div>
        <div class="text-12px text-[var(--el-text-color-secondary)]">
          主模型连续失败（超时、5xx、限流、余额不足；Kimi 还包括参数类报错）会自动切到备用，熔断
          {{ status?.breaker.rest ?? 300 }} 秒后自动探测切回；也可以手动切换。
        </div>
      </div>
      <div class="flex gap-2">
        <ElButton type="primary" plain :loading="probingAll" @click="probeAll">探测全部提供方</ElButton>
        <ElButton :loading="loading" @click="load">
          <ElIcon class="mr-1"><Refresh /></ElIcon>
          刷新
        </ElButton>
      </div>
    </div>

    <ElAlert v-if="status && status.kimi_configured" :type="status.primary === 'kimi' ? 'success' : 'warning'" :closable="false" class="mb-3">
      <template #title>
        当前缺省主模型：{{ status.primary === 'kimi' ? 'Kimi 主、原模型备' : '原模型（DeepSeek）主、Kimi 备（首次部署安全阀）' }}
      </template>
      <div class="text-12px leading-20px">
        切换步骤：① 点「探测全部提供方」，Kimi 各项都显示通过；② 二选一——在服务器 jdy2.conf 写
        <code>JDY2_AI_PRIMARY=kimi</code> 后重跑 <code>08-ai-service.sh</code>（长期生效），或在下面「生成主链路」「轻量判断」「看图」的切换里选「固定用 Kimi」（立即生效，Kimi
        失败仍会自动换备用）；③ 切回：jdy2.conf 改回 <code>JDY2_AI_PRIMARY=deepseek</code> 重跑 08，或在切换里选「自动」。Kimi 的参数类报错（型号 / JSON
        模式 / 参数不被接受）会自动换备用并计入熔断。
      </div>
    </ElAlert>

    <ElCard v-if="probeResults" shadow="never" class="mb-3">
      <template #header>
        <div class="flex items-center gap-2">
          <span class="font-600">探测结果</span>
          <ElTag v-if="probeResults.some(r => r.provider === 'kimi')" size="small" :type="kimiReady ? 'success' : 'danger'">
            {{ kimiReady ? 'Kimi 全部通过，可以切为主模型' : 'Kimi 未全部通过，先别切为主模型' }}
          </ElTag>
        </div>
      </template>
      <ElTable :data="probeResults" size="small" empty-text="没有配置密钥的提供方">
        <ElTableColumn label="提供方" min-width="140">
          <template #default="{ row }">{{ row.label }}</template>
        </ElTableColumn>
        <ElTableColumn prop="endpoint" label="端点" min-width="160" />
        <ElTableColumn label="用途" min-width="120">
          <template #default="{ row }">{{ row.purposes.join(' / ') }}</template>
        </ElTableColumn>
        <ElTableColumn label="结果" min-width="300">
          <template #default="{ row }">
            <ElTag size="small" :type="row.ok ? 'success' : 'danger'">{{ row.ok ? '通过' : '失败' }}</ElTag>
            <span class="ml-2 text-12px">
              <template v-if="row.ok">{{ row.model }} · {{ row.ms }} ms<template v-if="row.note"> · {{ row.note }}</template></template>
              <template v-else>{{ row.reason_text }}<template v-if="row.status"> · HTTP {{ row.status }}</template> · {{ row.error }}</template>
            </span>
          </template>
        </ElTableColumn>
      </ElTable>
    </ElCard>

    <ElAlert v-if="error" type="error" :title="error" :closable="false" class="mb-3" />
    <ElAlert
      v-if="status && !status.kimi_configured"
      type="info"
      :closable="false"
      class="mb-3"
      title="还没有配置 Kimi 密钥：各用途只用原来的模型（与接入前一致）。在服务器 jdy2.conf 里填 JDY2_AI_KIMI_API_KEY 后重新部署 ai-service 即可启用。"
    />

    <div v-if="status" class="grid gap-3">
      <ElCard v-for="p in status.purposes" :key="p.purpose" shadow="never">
        <template #header>
          <div class="flex flex-wrap items-center gap-2">
            <span class="font-600">{{ p.label }}</span>
            <ElTag size="small" effect="plain">{{ p.purpose }}</ElTag>
            <ElTag v-if="p.pinned" size="small" type="warning">手动：{{ p.pinned }}</ElTag>
            <ElTag v-else size="small" type="success">自动</ElTag>
            <span class="text-12px text-[var(--el-text-color-secondary)]">
              当前优先：{{ p.active ?? '无可用模型' }}
              <template v-if="p.last_route">· 最近一次实际用：{{ p.last_route.endpoint }}（{{ p.last_route.model }}，{{ fmt(p.last_route.at) }}）</template>
            </span>
            <span class="flex-1" />
            <ElSelect
              size="small"
              class="w-220px"
              :model-value="p.pinned ?? ''"
              placeholder="切换"
              @change="(v: string) => pin(p, v || null)"
            >
              <ElOption label="自动（主模型优先）" value="" />
              <ElOption v-for="e in p.endpoints.filter(x => x.configured)" :key="e.id" :label="`固定用 ${e.label} · ${e.model}`" :value="e.id" />
            </ElSelect>
          </div>
        </template>
        <ElTable :data="p.endpoints" size="small" empty-text="这个用途没有配置模型">
          <ElTableColumn label="角色" width="80">
            <template #default="{ row }">
              <ElTag size="small" :type="row.role === 'primary' ? 'primary' : 'info'" effect="plain">{{ row.role === 'primary' ? '主' : '备' }}</ElTag>
            </template>
          </ElTableColumn>
          <ElTableColumn label="提供方" min-width="140">
            <template #default="{ row }">
              {{ row.label }}
              <ElTag v-if="row.active" size="small" type="success" class="ml-1">在用</ElTag>
            </template>
          </ElTableColumn>
          <ElTableColumn prop="model" label="模型" min-width="150" />
          <ElTableColumn label="状态" min-width="170">
            <template #default="{ row }">
              <ElTag size="small" :type="stateTag(row).type">{{ stateTag(row).text }}</ElTag>
            </template>
          </ElTableColumn>
          <ElTableColumn label="最近成功" width="170">
            <template #default="{ row }">{{ fmt(row.last_success_at) }}</template>
          </ElTableColumn>
          <ElTableColumn label="最近失败" min-width="220">
            <template #default="{ row }">
              <span v-if="row.last_failure" class="text-12px" :title="row.last_failure.error">
                {{ fmt(row.last_failure.at) }} · <template v-if="row.last_failure.reason_text">{{ row.last_failure.reason_text }} · </template>{{ row.last_failure.error }}
              </span>
              <span v-else>—</span>
            </template>
          </ElTableColumn>
          <ElTableColumn label="" width="90">
            <template #default="{ row }">
              <ElButton
                v-if="row.configured && ['chat', 'fast', 'vision', 'agent'].includes(p.purpose)"
                size="small"
                text
                type="primary"
                :loading="probing === `${p.purpose}|${row.id}`"
                @click="probe(p, row)"
              >
                探测
              </ElButton>
            </template>
          </ElTableColumn>
        </ElTable>
      </ElCard>
    </div>
  </div>
</template>
