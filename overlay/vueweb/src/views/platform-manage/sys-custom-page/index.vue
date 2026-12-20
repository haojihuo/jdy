<script setup lang="ts">
import { computed, onMounted, ref } from 'vue';
import { ElAlert, ElButton, ElCard, ElDescriptions, ElDescriptionsItem, ElIcon, ElInput, ElMessage, ElRadio, ElRadioGroup, ElTable, ElTableColumn, ElTag } from 'element-plus';
import { Refresh } from '@element-plus/icons-vue';
import {
  type AssistAccess,
  type AssistMode,
  type PageAdminOverview,
  fetchAssistAccess,
  fetchPageAdminOverview,
  pageAdminErrorMessage,
  resetAssistAccess,
  saveAssistAccess,
} from '@/service/api/page-admin';
import L2ConfirmDialog from './components/l2-confirm-dialog.vue';
import { ASSIST_MODE_TEXT, accessChanges, describeAccess, formatCompanyIds, parseCompanyIds, workerRisk } from './components/page-admin-view';

/**
 * 平台后台 X5（A4 C4）：系统设置 → 自定义页面。
 *  - 模型链与限额：只读（来自 page-service 的 .env / config，密钥只显示是否已配置），改要走 SSH + 22-page-service.sh；
 *  - 页面助手开放范围：在线改（全部开放 / 按套餐 + 名单 / 只按名单），L2 二次确认 + 原因，写审计；可恢复为 .env 默认。
 */
defineOptions({ name: 'PlatformSysCustomPage' });

const overview = ref<PageAdminOverview | null>(null);
const access = ref<AssistAccess | null>(null);
const loading = ref(false);
const error = ref('');

const mode = ref<AssistMode>('list');
const idsText = ref('');
const confirmVisible = ref(false);
const resetVisible = ref(false);
const saving = ref(false);

const parsed = computed(() => parseCompanyIds(idsText.value));
const changes = computed(() => (access.value ? accessChanges(access.value, { mode: mode.value, ids: parsed.value.ids }) : []));
const dirty = computed(() => changes.value.length > 0);
const riskWorker = computed(() => (access.value ? workerRisk(access.value, { mode: mode.value, ids: parsed.value.ids }) : false));
const confirmWarning = computed(() =>
  riskWorker.value
    ? '服务器 jdy2.conf 的 JDY2_PAGE_AI_COMPANIES 为空，22-page-service.sh 没装页面助手后台进程：开放后任务会一直排队。请先让运维在 jdy2.conf 里写上平台企业号并重跑 22。'
    : '',
);

const limitRows = computed(() => {
  const o = overview.value;
  if (!o) return [];
  const a = o.assistant_limits;
  const p = o.page_limits;
  return [
    { k: '一轮最多回合', v: `${a.max_rounds}` },
    { k: '一轮最长工作时间', v: `${Math.round((a.max_work_seconds ?? 0) / 60)} 分钟` },
    { k: '一轮输入 / 输出 token 上限', v: `${a.max_input_tokens} / ${a.max_output_tokens}` },
    { k: '一轮最多截图', v: `${a.max_screenshots} 张（截图：${o.shots.driver === 'off' ? '关' : o.shots.driver}）` },
    { k: '一句话 / 源码最长', v: `${a.max_message_chars} / ${a.max_source_chars} 字` },
    { k: '每家企业页面上限', v: `${p.max_pages_per_company} 个；每页保留 ${p.max_versions_per_page} 版` },
    { k: '取数 / 编译限速', v: `每人每分钟 ${p.query_rate_per_minute} 次 / ${p.build_rate_per_minute} 次` },
    { k: '源码 / 清单大小上限', v: `${Math.round(p.max_source_bytes / 1024)} KB / ${Math.round(p.max_manifest_bytes / 1024)} KB；最多 ${p.max_sources} 个数据源` },
    { k: '缓存', v: `权限 ${p.access_cache_seconds} 秒、查询 ${p.query_cache_seconds} 秒、开放范围 ${o.settings_cache_seconds} 秒` },
    { k: '编译', v: `${o.build_driver}，单次最长 ${p.build_timeout} 秒；运行库 ${o.runtime_version ?? '未构建'}` },
  ];
});

function takeAccess(a: AssistAccess) {
  access.value = a;
  mode.value = a.mode;
  idsText.value = formatCompanyIds(a.company_ids);
}

async function load() {
  loading.value = true;
  error.value = '';
  try {
    const [o, a] = await Promise.all([fetchPageAdminOverview(), fetchAssistAccess()]);
    overview.value = o;
    takeAccess(a);
  } catch (e) {
    error.value = pageAdminErrorMessage(e, '加载失败');
  } finally {
    loading.value = false;
  }
}

function startSave() {
  if (parsed.value.invalid.length) {
    ElMessage.warning(`名单里这些不是企业号：${parsed.value.invalid.slice(0, 5).join('、')}`);
    return;
  }
  if (!dirty.value) {
    ElMessage.info('没有改动');
    return;
  }
  confirmVisible.value = true;
}

async function doSave(reason: string) {
  if (!access.value) return;
  saving.value = true;
  try {
    const a = await saveAssistAccess({ mode: mode.value, company_ids: parsed.value.ids, version: access.value.version, confirm: true, reason });
    takeAccess(a);
    confirmVisible.value = false;
    ElMessage.success(`已保存，最多 ${a.cache_seconds} 秒后对所有企业生效`);
  } catch (e) {
    ElMessage.error(pageAdminErrorMessage(e));
  } finally {
    saving.value = false;
  }
}

async function doReset(reason: string) {
  if (!access.value) return;
  saving.value = true;
  try {
    const a = await resetAssistAccess({ version: access.value.version, confirm: true, reason });
    takeAccess(a);
    resetVisible.value = false;
    ElMessage.success('已恢复为服务器默认（.env 的 PAGE_AI_COMPANIES）');
  } catch (e) {
    ElMessage.error(pageAdminErrorMessage(e));
  } finally {
    saving.value = false;
  }
}

onMounted(load);
</script>

<template>
  <div class="h-full overflow-auto p-4">
    <div class="mb-3 flex flex-wrap items-center justify-between gap-2">
      <div>
        <div class="text-16px font-600">自定义页面</div>
        <div class="text-12px text-[var(--el-text-color-secondary)]">
          页面服务（page-service）的模型链与限额只读；页面助手对哪些企业开放可以在这里改（影响所有企业，需二次确认并写原因）。密钥只显示是否已配置。
        </div>
      </div>
      <ElButton :loading="loading" @click="load">
        <ElIcon class="mr-1"><Refresh /></ElIcon>
        刷新
      </ElButton>
    </div>

    <ElAlert v-if="error" type="error" :title="error" :closable="false" class="mb-3" />

    <div class="grid gap-3">
      <!-- 开放范围 -->
      <ElCard v-if="access" shadow="never">
        <template #header>
          <div class="flex flex-wrap items-center gap-3">
            <span class="font-600">页面助手开放范围</span>
            <ElTag :type="access.source === 'db' ? 'success' : 'info'" size="small">{{ access.source === 'db' ? '平台后台设置' : '服务器默认（.env）' }}</ElTag>
            <span class="text-12px text-[var(--el-text-color-secondary)]">现在：{{ describeAccess(access.mode, access.company_ids) }}</span>
          </div>
        </template>
        <ElAlert
          v-if="access.invalid_stored_value"
          type="warning"
          :closable="false"
          class="mb-3"
          title="库里存的设置格式不对，已按服务器默认执行；重新保存一次即可修正。"
        />
        <div class="grid gap-3">
          <ElRadioGroup v-model="mode">
            <ElRadio v-for="m in access.modes" :key="m" :value="m">{{ ASSIST_MODE_TEXT[m].label }}</ElRadio>
          </ElRadioGroup>
          <div class="text-12px text-[var(--el-text-color-secondary)]">{{ ASSIST_MODE_TEXT[mode].hint }}</div>
          <div v-if="mode !== 'all'">
            <div class="mb-1 text-13px">企业名单（企业号，逗号 / 空格 / 换行隔开，最多 500 家）</div>
            <ElInput v-model="idsText" type="textarea" :rows="3" placeholder="例如：1, 12, 35" />
            <div v-if="parsed.invalid.length" class="mt-1 text-12px text-[var(--el-color-danger)]">
              这些不是企业号：{{ parsed.invalid.slice(0, 8).join('、') }}
            </div>
            <div v-else class="mt-1 text-12px text-[var(--el-text-color-secondary)]">共 {{ parsed.ids.length }} 家</div>
          </div>
          <div class="text-12px text-[var(--el-text-color-secondary)]">
            服务器默认：{{ describeAccess(access.env_default.mode, access.env_default.company_ids) }}。
            <template v-if="access.updated_at">上次修改 {{ access.updated_at }}（用户 {{ access.updated_by }}）：{{ access.reason }}</template>
          </div>
          <div class="flex gap-2">
            <ElButton type="primary" :disabled="!dirty" @click="startSave">保存</ElButton>
            <ElButton :disabled="!dirty" @click="takeAccess(access)">撤销修改</ElButton>
            <ElButton v-if="access.source === 'db'" text type="warning" @click="resetVisible = true">恢复为服务器默认</ElButton>
          </div>
        </div>
      </ElCard>

      <!-- 模型链 -->
      <ElCard v-if="overview" shadow="never">
        <template #header>
          <div class="flex flex-wrap items-center gap-3">
            <span class="font-600">模型链（只读）</span>
            <ElTag :type="overview.models.configured ? 'success' : 'danger'" size="small">
              {{ overview.models.configured ? '可用' : '一个能用的模型都没有' }}
            </ElTag>
            <span v-if="overview.models.pin" class="text-12px">手动钉住：{{ overview.models.pin }}</span>
          </div>
        </template>
        <ElTable :data="overview.models.chain" size="small" border>
          <ElTableColumn prop="order" label="顺序" width="60" />
          <ElTableColumn prop="id" label="型号" min-width="160" />
          <ElTableColumn label="厂商" width="100">
            <template #default="{ row }">{{ row.provider_label ?? '未知' }}</template>
          </ElTableColumn>
          <ElTableColumn label="密钥" width="100">
            <template #default="{ row }">
              <ElTag :type="row.key_configured ? 'success' : 'danger'" size="small">{{ row.key_configured ? '已配置' : '未配置' }}</ElTag>
            </template>
          </ElTableColumn>
          <ElTableColumn label="能用" width="80">
            <template #default="{ row }">{{ row.usable ? '是' : '否' }}</template>
          </ElTableColumn>
          <ElTableColumn prop="effort" label="思考力度" width="90" />
          <ElTableColumn prop="max_tokens" label="单次输出上限" width="120" />
          <ElTableColumn label="看图" width="70">
            <template #default="{ row }">{{ row.vision ? '能' : '不能' }}</template>
          </ElTableColumn>
        </ElTable>
        <div class="mt-2 text-12px text-[var(--el-text-color-secondary)]">
          熔断：{{ overview.models.breaker.window }} 秒内失败 {{ overview.models.breaker.failures }} 次歇 {{ overview.models.breaker.rest }} 秒。怎么改：{{ overview.models.how }}
        </div>
      </ElCard>

      <!-- 限额与计费 -->
      <ElCard v-if="overview" shadow="never">
        <template #header><span class="font-600">限额与计费（只读）</span></template>
        <ElAlert
          v-if="(overview.worker.stale_queued_runs ?? 0) > 0"
          type="error"
          :closable="false"
          class="mb-3"
          :title="`有 ${overview.worker.stale_queued_runs} 个页面助手任务排队超过 3 分钟没人接：服务器上可能没装后台进程（jdy2.conf 的 JDY2_PAGE_AI_COMPANIES 为空时 22 不装）`"
        />
        <ElDescriptions :column="2" border size="small">
          <ElDescriptionsItem v-for="r in limitRows" :key="r.k" :label="r.k">{{ r.v }}</ElDescriptionsItem>
          <ElDescriptionsItem label="AI 点数">
            {{ overview.billing.points_enabled ? '记点数' : '不记' }}；额度{{ overview.billing.quota_enforce ? '强制' : '不强制' }}；开工至少 {{ overview.billing.min_points }} 点；
            ai-service {{ overview.billing.ai_service_connected ? '已接' : '未接' }}
          </ElDescriptionsItem>
          <ElDescriptionsItem label="套餐权益">
            {{ overview.billing.plan_billing_connected ? '已接 billing' : '未接 billing' }}：{{ overview.billing.features.join('、') }}；计量 {{ overview.billing.meters.join('、') }}（在「套餐与计费」里配）
          </ElDescriptionsItem>
        </ElDescriptions>
      </ElCard>
    </div>

    <L2ConfirmDialog
      v-model="confirmVisible"
      title="修改页面助手开放范围"
      :lines="changes"
      :warning="confirmWarning"
      :loading="saving"
      @confirm="doSave"
    />
    <L2ConfirmDialog
      v-model="resetVisible"
      title="恢复为服务器默认"
      :lines="access ? [`恢复后：${describeAccess(access.env_default.mode, access.env_default.company_ids)}`] : []"
      confirm-text="恢复"
      :loading="saving"
      danger
      @confirm="doReset"
    />
  </div>
</template>
