<script setup lang="ts">
import { ref } from 'vue';
import { ElButton, ElCard, ElDatePicker, ElMessage, ElTabPane, ElTabs, ElTag } from 'element-plus';
import { Download, Refresh } from '@element-plus/icons-vue';
import { costApi } from '@/service/api/cost-accounting';
import { jdy2ErrorMessage } from '@/utils/jdy2-error-message';
import { ymNow } from './modules/format';
import { downloadCostWorkbook } from './modules/export-xlsx';
import OverviewTab from './modules/overview-tab.vue';
import CompaniesTab from './modules/companies-tab.vue';
import ActionsTab from './modules/actions-tab.vue';
import ModelsTab from './modules/models-tab.vue';
import RatesTab from './modules/rates-tab.vue';
import AllocationTab from './modules/allocation-tab.vue';
import AlertsTab from './modules/alerts-tab.vue';
import SourcesTab from './modules/sources-tab.vue';

/**
 * 平台管理 → 成本核算（product/billing-handoff/CC-成本核算器.md）。
 * 后台按真实成本记账（模型词元 × 单价、第三方接口按次、存储、服务器分摊），前台只看点数；这里把两边对起来看毛利。
 * 只有平台超级管理员能看（菜单只下发给他们，接口也只认他们）。
 */
defineOptions({ name: 'PlatformManageCostAccounting' });

type Tab = 'overview' | 'companies' | 'actions' | 'models' | 'rates' | 'allocation' | 'alerts' | 'sources';
const tab = ref<Tab>('overview');
const month = ref(ymNow());
const reloadKey = ref(0);
const syncing = ref(false);
const exporting = ref(false);

function go(t: Tab) {
  tab.value = t;
}

async function syncNow() {
  syncing.value = true;
  try {
    const r = await costApi.sync();
    ElMessage.success(`已同步：模型调用 ${r.ai ?? 0} 笔、计量 ${r.usage ?? 0} 笔`);
    reloadKey.value++;
  } catch (e) {
    ElMessage.error(jdy2ErrorMessage(e, '同步失败'));
  } finally {
    syncing.value = false;
  }
}

async function exportXlsx() {
  exporting.value = true;
  try {
    const d = await costApi.exportData({ month: month.value });
    await downloadCostWorkbook(d.filename, d.sheets);
  } catch (e) {
    ElMessage.error(jdy2ErrorMessage(e, '导出失败'));
  } finally {
    exporting.value = false;
  }
}
</script>

<template>
  <div class="cost-page">
    <ElCard class="card-wrapper" shadow="never">
      <div class="page-head">
        <div>
          <h1 class="page-title">
            成本核算
            <ElTag size="small" type="info" class="ml-6px">只有平台超级管理员能看</ElTag>
          </h1>
          <p class="page-subtitle">
            每一笔真实花费（模型、识别、语音、短信、在线文档、存储、服务器）和客户扣的点数对起来看：哪个动作赚、哪家企业亏、该不该调价。
          </p>
        </div>
        <div class="head-actions">
          <ElDatePicker v-model="month" type="month" value-format="YYYY-MM" :clearable="false" style="width: 130px" />
          <ElButton :icon="Refresh" :loading="syncing" @click="syncNow">立即同步</ElButton>
          <ElButton type="primary" :icon="Download" :loading="exporting" @click="exportXlsx">导出 Excel</ElButton>
        </div>
      </div>

      <ElTabs v-model="tab">
        <ElTabPane label="总览" name="overview" lazy>
          <OverviewTab :key="`o${reloadKey}`" :month="month" @go="go" />
        </ElTabPane>
        <ElTabPane label="按企业" name="companies" lazy>
          <CompaniesTab :key="`c${reloadKey}`" :month="month" />
        </ElTabPane>
        <ElTabPane label="按动作" name="actions" lazy>
          <ActionsTab :key="`a${reloadKey}`" :month="month" />
        </ElTabPane>
        <ElTabPane label="按模型" name="models" lazy>
          <ModelsTab :key="`m${reloadKey}`" :month="month" />
        </ElTabPane>
        <ElTabPane label="单价配置" name="rates" lazy>
          <RatesTab :key="`r${reloadKey}`" />
        </ElTabPane>
        <ElTabPane label="分摊规则" name="allocation" lazy>
          <AllocationTab :key="`l${reloadKey}`" :month="month" />
        </ElTabPane>
        <ElTabPane label="预警与月报" name="alerts" lazy>
          <AlertsTab :key="`w${reloadKey}`" />
        </ElTabPane>
        <ElTabPane label="成本来源" name="sources" lazy>
          <SourcesTab :key="`s${reloadKey}`" :month="month" />
        </ElTabPane>
      </ElTabs>
    </ElCard>
  </div>
</template>

<style scoped>
.page-head {
  display: flex;
  align-items: flex-start;
  justify-content: space-between;
  gap: 12px;
  margin-bottom: 8px;
  flex-wrap: wrap;
}
.page-title {
  margin: 0;
  font-size: 18px;
  font-weight: 700;
  color: var(--el-text-color-primary);
}
.page-subtitle {
  margin: 4px 0 0;
  font-size: 13px;
  color: var(--el-text-color-secondary);
  max-width: 760px;
}
.head-actions {
  display: flex;
  gap: 8px;
  align-items: center;
}
</style>
