<script setup lang="ts">
import { computed, onMounted } from 'vue';
import { ElAlert, ElDescriptions, ElDescriptionsItem, ElTable, ElTableColumn, ElTag } from 'element-plus';
import { fetchTab } from '@/service/api/customer-center';
import { DASH, formatCents, formatDate, formatMb, formatNum, formatTime } from '../customer-center-utils';
import SectionBlock from './section-block.vue';
import TabState from './tab-state.vue';
import { useTabEnvelope } from './use-tab-data';

/**
 * 表格类页签（C0 §4.5）：已装应用（market / installer）、AI 用量（ai）、存储（oss / forms / company / weboffice / datafactory / trend）、
 * 服务商与合作（partner）、工单与投诉（partner complaints / market after_sales）、平台操作记录（tabs/logs 的 audit）。
 * 一个区块不可用只影响自己（SectionBlock），整个请求失败才整页「暂不可用」（TabState）。
 */
defineOptions({ name: 'CustomerCenterTabMisc' });

type MiscTab = 'apps' | 'ai' | 'storage' | 'partner' | 'tickets' | 'platform-ops';

const props = defineProps<{ companyId: number; tab: MiscTab }>();

const remote = computed<Api.CustomerCenter.RemoteTab>(() => (props.tab === 'platform-ops' ? 'logs' : props.tab));
const t = useTabEnvelope(() => fetchTab(props.companyId, remote.value));
const env = computed(() => t.data.value);

const market = computed(() => t.section<Partial<Api.CustomerCenter.MarketInventory>>('market'));
const installer = computed(() => t.section<Api.CustomerCenter.InstallerInventory>('installer'));
const ai = computed(() => t.section<Api.CustomerCenter.AiInventory>('ai'));
const partner = computed(() => t.section<Partial<Api.CustomerCenter.PartnerInventory>>('partner'));
const audit = computed(() => t.section<Api.CustomerCenter.AuditItem[]>('audit'));

/** 存储：几个源只有批量统计，data = customer-stats 该企业条目（C0 §4.5 storage 行） */
const storageRows = computed(() => {
  const oss = t.section<{ files?: number; storage_mb?: number; recycle_mb?: number }>('oss');
  const forms = t.section<{ mongo_mb?: number; records_total?: number }>('forms');
  const company = t.section<{ tenant_db_mb?: number }>('company');
  const web = t.section<{ files?: number; storage_mb?: number }>('weboffice');
  const df = t.section<{ result_tables?: number; result_rows?: number }>('datafactory');
  return [
    { key: 'oss', label: '文件存储', mb: oss?.storage_mb, extra: oss ? `${formatNum(oss.files)} 个文件，回收站 ${formatMb(oss.recycle_mb)}` : null },
    { key: 'forms', label: '表单数据（Mongo）', mb: forms?.mongo_mb, extra: forms ? `${formatNum(forms.records_total)} 条记录` : null },
    { key: 'company', label: '租户库（MySQL）', mb: company?.tenant_db_mb, extra: null },
    { key: 'weboffice', label: '在线文档', mb: web?.storage_mb, extra: web ? `${formatNum(web.files)} 个文件` : null },
    { key: 'datafactory', label: '数据工厂结果表', mb: null, extra: df ? `${formatNum(df.result_tables)} 张表，约 ${formatNum(df.result_rows)} 行` : null },
  ].map((r) => ({ ...r, state: env.value?.sections?.[r.key]?.status ?? 'missing' }));
});
const storageTotal = computed(() => storageRows.value.reduce((s, r) => s + (Number(r.mb) || 0), 0));
const trend = computed(() => t.section<{ date: string; storage_mb: number | null; records_total: number | null }[]>('trend') ?? []);
const trendMax = computed(() => Math.max(1, ...trend.value.map((x) => Number(x.storage_mb) || 0)));

const SCENE: Record<string, string> = { generate: 'AI 生成应用', insight: '问数', tool: '小工具', page: '页面助手', ocr: 'OCR' };
const ACTION: Record<string, string> = {
  'customer.list.view': '查看客户列表',
  'customer.detail.view': '查看客户详情',
  'customer.definition.view': '查看搭建定义',
  'customer.tags.update': '修改客户标签',
  'customer.snapshot.refresh': '刷新客户快照',
  'tag.create': '新建标签',
  'tag.delete': '删除标签',
};

function stateText(s: string) {
  if (s === 'ok') return '';
  return s === 'not_configured' ? '未接入' : '暂不可用';
}

function reload() {
  void t.load();
}

onMounted(reload);
defineExpose({ reload });
</script>

<template>
  <TabState :loading="t.loading.value" :loaded="t.loaded.value" :reason="t.reason.value" :failed="t.failed.value" @retry="reload">
    <!-- 已装应用 -->
    <template v-if="tab === 'apps'">
      <SectionBlock title="市场授权" :env="env" section-key="market">
        <ElTable :data="market?.licenses ?? []" border size="small" empty-text="没有已购应用">
          <ElTableColumn label="应用" min-width="140"><template #default="{ row }">{{ row.product_name || row.product_code || DASH }}</template></ElTableColumn>
          <ElTableColumn label="状态" prop="state" width="100" />
          <ElTableColumn label="席位" width="80" align="right"><template #default="{ row }">{{ formatNum(row.seats) }}</template></ElTableColumn>
          <ElTableColumn label="到期" width="170"><template #default="{ row }">{{ formatTime(row.expires_at) }}</template></ElTableColumn>
        </ElTable>
        <div class="cc-section-title">市场订单（最近 20）</div>
        <ElTable :data="market?.orders ?? []" border size="small" empty-text="没有订单">
          <ElTableColumn label="订单号" prop="order_no" min-width="140" />
          <ElTableColumn label="状态" prop="status" width="100" />
          <ElTableColumn label="金额" width="120" align="right"><template #default="{ row }">{{ formatCents(row.amount_cents) }}</template></ElTableColumn>
          <ElTableColumn label="时间" width="170"><template #default="{ row }">{{ formatTime(row.created_at) }}</template></ElTableColumn>
        </ElTable>
      </SectionBlock>
      <SectionBlock title="安装实例" :env="env" section-key="installer">
        <ElTable :data="installer?.installations ?? []" border size="small" empty-text="没有安装实例">
          <ElTableColumn label="应用" min-width="120"><template #default="{ row }">{{ row.product_code || DASH }}</template></ElTableColumn>
          <ElTableColumn label="版本" width="90"><template #default="{ row }">{{ row.version || DASH }}</template></ElTableColumn>
          <ElTableColumn label="系统 ID" width="90"><template #default="{ row }">{{ row.system_id ?? DASH }}</template></ElTableColumn>
          <ElTableColumn label="模式" width="150">
            <template #default="{ row }">
              {{ row.mode || DASH }}
              <ElTag v-if="row.sandbox" size="small" class="ml-4px">沙箱</ElTag>
              <ElTag v-if="row.demo" size="small" type="warning" class="ml-4px">试用</ElTag>
              <ElTag v-if="row.readonly" size="small" type="info" class="ml-4px">只读</ElTag>
            </template>
          </ElTableColumn>
          <ElTableColumn label="状态" prop="status" width="100" />
          <ElTableColumn label="更新" width="170"><template #default="{ row }">{{ formatTime(row.updated_at) }}</template></ElTableColumn>
        </ElTable>
        <div class="cc-section-title">安装任务（最近 20）</div>
        <ElTable :data="installer?.tasks ?? []" border size="small" empty-text="没有安装任务">
          <ElTableColumn label="任务 ID" prop="id" width="100" />
          <ElTableColumn label="类型" prop="type" width="100" />
          <ElTableColumn label="状态" width="110">
            <template #default="{ row }"><ElTag size="small" :type="row.status === 'failed' ? 'danger' : 'info'">{{ row.status }}</ElTag></template>
          </ElTableColumn>
          <ElTableColumn label="创建" width="170"><template #default="{ row }">{{ formatTime(row.created_at) }}</template></ElTableColumn>
          <ElTableColumn label="完成" width="170"><template #default="{ row }">{{ formatTime(row.finished_at) }}</template></ElTableColumn>
        </ElTable>
      </SectionBlock>
    </template>

    <!-- AI 用量 -->
    <template v-else-if="tab === 'ai'">
      <SectionBlock :env="env" section-key="ai">
        <template v-if="ai">
          <div class="cc-cards">
            <div class="cc-card"><div class="cc-stat-label">本月点数</div><div class="cc-stat-value">{{ formatNum(ai.summary?.points_month) }}</div></div>
            <div class="cc-card"><div class="cc-stat-label">本月调用 / 失败</div><div class="cc-stat-value">{{ formatNum(ai.summary?.calls_month) }} / {{ formatNum(ai.summary?.failed_month) }}</div></div>
            <div class="cc-card"><div class="cc-stat-label">AI 建系统会话</div><div class="cc-stat-value">{{ formatNum(ai.summary?.gen_sessions) }}</div></div>
            <div class="cc-card"><div class="cc-stat-label">问数会话</div><div class="cc-stat-value">{{ formatNum(ai.summary?.insight_sessions) }}</div></div>
            <div class="cc-card"><div class="cc-stat-label">小工具 / 30天运行</div><div class="cc-stat-value">{{ formatNum(ai.summary?.tools) }} / {{ formatNum(ai.summary?.tool_runs_30d) }}</div></div>
          </div>
          <div class="cc-grid-2">
            <div>
              <div class="cc-section-title">按场景（本月）</div>
              <ElTable :data="ai.by_scene" border size="small" empty-text="暂无">
                <ElTableColumn label="场景" min-width="110"><template #default="{ row }">{{ SCENE[row.scene] ?? row.scene }}</template></ElTableColumn>
                <ElTableColumn label="调用" width="80" align="right"><template #default="{ row }">{{ formatNum(row.calls) }}</template></ElTableColumn>
                <ElTableColumn label="点数" width="90" align="right"><template #default="{ row }">{{ formatNum(row.points) }}</template></ElTableColumn>
                <ElTableColumn label="失败" width="70" align="right"><template #default="{ row }">{{ formatNum(row.failed) }}</template></ElTableColumn>
              </ElTable>
            </div>
            <div>
              <div class="cc-section-title">按模型（本月）</div>
              <ElTable :data="ai.by_model" border size="small" empty-text="暂无">
                <ElTableColumn label="模型" prop="model" min-width="110" />
                <ElTableColumn label="调用" width="80" align="right"><template #default="{ row }">{{ formatNum(row.calls) }}</template></ElTableColumn>
                <ElTableColumn label="点数" width="90" align="right"><template #default="{ row }">{{ formatNum(row.points) }}</template></ElTableColumn>
                <ElTableColumn label="Tokens" width="110" align="right"><template #default="{ row }">{{ formatNum(row.tokens) }}</template></ElTableColumn>
              </ElTable>
            </div>
            <div>
              <div class="cc-section-title">成员 Top10（本月点数）</div>
              <ElTable :data="ai.top_users" border size="small" empty-text="暂无">
                <ElTableColumn label="成员 ID" prop="user_id" min-width="110" />
                <ElTableColumn label="点数" width="100" align="right"><template #default="{ row }">{{ formatNum(row.points) }}</template></ElTableColumn>
              </ElTable>
            </div>
            <div>
              <div class="cc-section-title">AI 建系统会话（只看状态，不含提示词与回复）</div>
              <ElTable :data="ai.gen_sessions" border size="small" empty-text="暂无">
                <ElTableColumn label="会话" prop="id" min-width="90" />
                <ElTableColumn label="状态" prop="status" width="100" />
                <ElTableColumn label="耗时" width="80" align="right">
                  <template #default="{ row }">{{ row.duration_s === null ? DASH : `${row.duration_s}s` }}</template>
                </ElTableColumn>
                <ElTableColumn label="时间" width="160"><template #default="{ row }">{{ formatTime(row.created_at) }}</template></ElTableColumn>
              </ElTable>
            </div>
          </div>
        </template>
      </SectionBlock>
    </template>

    <!-- 存储 -->
    <template v-else-if="tab === 'storage'">
      <div class="cc-cards">
        <div class="cc-card"><div class="cc-stat-label">合计（可取到的部分）</div><div class="cc-stat-value">{{ formatMb(storageTotal) }}</div></div>
      </div>
      <div class="cc-section-title">分项</div>
      <ElTable :data="storageRows" border size="small">
        <ElTableColumn label="类别" prop="label" min-width="150" />
        <ElTableColumn label="容量" width="120" align="right">
          <template #default="{ row }">
            <span v-if="row.state === 'ok'">{{ formatMb(row.mb) }}</span>
            <ElTag v-else size="small" :type="row.state === 'not_configured' ? 'info' : 'warning'">{{ stateText(row.state) }}</ElTag>
          </template>
        </ElTableColumn>
        <ElTableColumn label="说明" min-width="200"><template #default="{ row }">{{ row.extra || DASH }}</template></ElTableColumn>
      </ElTable>
      <SectionBlock title="近 30 天趋势（存储 MB）" :env="env" section-key="trend">
        <div class="cc-trend">
          <div
            v-for="p in trend"
            :key="p.date"
            class="cc-trend-bar"
            :title="`${p.date}：${formatMb(p.storage_mb)}，记录 ${formatNum(p.records_total)}`"
            :style="{ height: `${Math.max(2, ((Number(p.storage_mb) || 0) / trendMax) * 100)}%` }"
          />
        </div>
      </SectionBlock>
    </template>

    <!-- 服务商与合作 -->
    <template v-else-if="tab === 'partner'">
      <SectionBlock :env="env" section-key="partner">
        <template v-if="partner">
          <div class="cc-section-title">推荐归属</div>
          <ElDescriptions v-if="partner.binding" :column="3" border size="small">
            <ElDescriptionsItem label="服务商">{{ partner.binding.subject_name || DASH }}（{{ partner.binding.subject_id }}）</ElDescriptionsItem>
            <ElDescriptionsItem label="来源">{{ partner.binding.source }}</ElDescriptionsItem>
            <ElDescriptionsItem label="状态">{{ partner.binding.status }}</ElDescriptionsItem>
            <ElDescriptionsItem label="绑定时间">{{ formatTime(partner.binding.bound_at) }}</ElDescriptionsItem>
            <ElDescriptionsItem label="生效时间">{{ formatTime(partner.binding.effective_at) }}</ElDescriptionsItem>
          </ElDescriptions>
          <div v-else class="cc-muted">无推荐归属（自然注册或未绑定）</div>
          <div class="cc-cards mt-12px">
            <div class="cc-card"><div class="cc-stat-label">DAU / WAU / MAU</div><div class="cc-stat-value">{{ formatNum(partner.summary?.dau) }} / {{ formatNum(partner.summary?.wau) }} / {{ formatNum(partner.summary?.mau) }}</div></div>
            <div class="cc-card"><div class="cc-stat-label">活跃天数 近30 / 前30</div><div class="cc-stat-value">{{ formatNum(partner.summary?.active_days_30d) }} / {{ formatNum(partner.summary?.active_days_prev_30d) }}</div></div>
            <div class="cc-card"><div class="cc-stat-label">最近活跃日</div><div class="cc-stat-value text-16px">{{ formatDate(partner.summary?.last_active_day) }}</div></div>
            <div class="cc-card"><div class="cc-stat-label">进行中委托 / 沙箱</div><div class="cc-stat-value">{{ formatNum(partner.summary?.delegations_active) }} / {{ formatNum(partner.summary?.sandboxes) }}</div></div>
          </div>
          <div class="cc-section-title">改绑记录</div>
          <ElTable :data="partner.binding_changes ?? []" border size="small" empty-text="暂无">
            <ElTableColumn label="时间" width="170"><template #default="{ row }">{{ formatTime(row.created_at) }}</template></ElTableColumn>
            <ElTableColumn label="动作" prop="action" width="90" />
            <ElTableColumn label="原服务商" width="110"><template #default="{ row }">{{ row.from_subject_id ?? DASH }}</template></ElTableColumn>
            <ElTableColumn label="新服务商" width="110"><template #default="{ row }">{{ row.to_subject_id ?? DASH }}</template></ElTableColumn>
            <ElTableColumn label="状态" prop="status" min-width="100" />
          </ElTable>
          <div class="cc-section-title">委托</div>
          <ElTable :data="partner.delegations ?? []" border size="small" empty-text="暂无">
            <ElTableColumn label="服务商" min-width="130"><template #default="{ row }">{{ row.partner_name || row.partner_subject_id || DASH }}</template></ElTableColumn>
            <ElTableColumn label="范围" width="90"><template #default="{ row }">{{ row.scope || DASH }}</template></ElTableColumn>
            <ElTableColumn label="状态" prop="status" width="100" />
            <ElTableColumn label="开始" width="170"><template #default="{ row }">{{ formatTime(row.started_at) }}</template></ElTableColumn>
            <ElTableColumn label="结束" width="170"><template #default="{ row }">{{ formatTime(row.ended_at) }}</template></ElTableColumn>
          </ElTable>
        </template>
      </SectionBlock>
    </template>

    <!-- 工单与投诉 -->
    <template v-else-if="tab === 'tickets'">
      <SectionBlock title="投诉（只元数据）" :env="env" section-key="partner">
        <ElTable :data="partner?.complaints ?? []" border size="small" empty-text="没有投诉">
          <ElTableColumn label="编号" prop="id" width="100" />
          <ElTableColumn label="严重度" prop="severity" width="100" />
          <ElTableColumn label="状态" width="100">
            <template #default="{ row }"><ElTag size="small" :type="String(row.status).toLowerCase() === 'open' ? 'danger' : 'info'">{{ row.status }}</ElTag></template>
          </ElTableColumn>
          <ElTableColumn label="时间" min-width="170"><template #default="{ row }">{{ formatTime(row.created_at) }}</template></ElTableColumn>
        </ElTable>
      </SectionBlock>
      <SectionBlock title="市场售后（未结）" :env="env" section-key="market">
        <ElTable :data="market?.after_sales ?? []" border size="small" empty-text="没有未结售后">
          <ElTableColumn label="编号" prop="id" width="100" />
          <ElTableColumn label="状态" prop="status" width="120" />
          <ElTableColumn label="时间" min-width="170"><template #default="{ row }">{{ formatTime(row.created_at) }}</template></ElTableColumn>
        </ElTable>
      </SectionBlock>
      <div class="cc-section-title">工单</div>
      <ElAlert type="info" :closable="false" show-icon title="平台工单系统尚未上线，上线后在这里显示。" />
    </template>

    <!-- 平台操作记录 -->
    <template v-else-if="tab === 'platform-ops'">
      <ElAlert type="info" :closable="false" show-icon class="mb-10px" title="平台员工对该企业的操作审计（客户运营 custops 记录，最近 100 条）。本波客户中心只读，不发起任何运维操作。" />
      <SectionBlock :env="env" section-key="audit">
        <ElTable :data="audit ?? []" border size="small" empty-text="暂无平台操作记录">
          <ElTableColumn label="时间" width="170"><template #default="{ row }">{{ formatTime(row.at) }}</template></ElTableColumn>
          <ElTableColumn label="操作人" width="140"><template #default="{ row }">{{ row.actor_name || (row.actor_user_id ? `用户 ${row.actor_user_id}` : DASH) }}</template></ElTableColumn>
          <ElTableColumn label="操作" min-width="150"><template #default="{ row }">{{ ACTION[row.action] ?? row.action }}</template></ElTableColumn>
          <ElTableColumn label="对象" min-width="160"><template #default="{ row }">{{ row.target || DASH }}</template></ElTableColumn>
          <ElTableColumn label="结果" width="90">
            <template #default="{ row }"><ElTag size="small" :type="row.result === 'success' ? 'success' : 'danger'">{{ row.result === 'success' ? '成功' : row.result }}</ElTag></template>
          </ElTableColumn>
        </ElTable>
      </SectionBlock>
    </template>
  </TabState>
</template>

<style scoped lang="scss">
.cc-trend {
  display: flex;
  align-items: flex-end;
  gap: 3px;
  height: 90px;
  padding: 6px 8px;
  border: 1px solid var(--el-border-color-lighter);
  border-radius: 6px;
}

.cc-trend-bar {
  flex: 1;
  min-width: 4px;
  border-radius: 2px 2px 0 0;
  background: rgb(var(--primary-color) / 70%);
}
</style>
