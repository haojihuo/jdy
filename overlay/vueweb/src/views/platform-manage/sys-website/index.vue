<script setup lang="ts">
import { ref } from 'vue';
import { ElTabPane, ElTabs } from 'element-plus';
import SitesTab from './components/sites-tab.vue';
import SafetyTab from './components/safety-tab.vue';
import LibraryTab from './components/library-tab.vue';
import IndustryTab from './components/industry-tab.vue';
import SiteDomainTab from './components/site-domain/site-domain-tab.vue';
import { WEBSITE_ADMIN_TABS, type WebsiteAdminTab } from './components/website-admin-view';

/**
 * 企业官网 S5（契约 product/28 §1 S5；方案 27 §7；原型 website-design/prototype.html 画面⑥）：平台管理 → 消息与内容 → 企业官网。
 *  - 站点管理：统计卡、列表、查看（预览 / 版本 / 访问 / 内容表单 / 内容安全）、下线 / 恢复（L3 双审）、代客调整（客户授权 + 2FA）；
 *  - 内容安全：发布前敏感词与外链检查命中的待审单（通过 / 驳回带原因，客户能看到原因）、词库与外链规则维护；
 *  - 主题库 / 区块库 / 行业起稿模板：只读浏览（上架、服务商主题审核本波不做，元数据已显示 owner / 价格 / 状态）。
 */
defineOptions({ name: 'PlatformSysWebsite' });

const tab = ref<WebsiteAdminTab>('sites');
const visited = ref<Record<string, boolean>>({ sites: true });

function onTab(name: string | number) {
  visited.value = { ...visited.value, [String(name)]: true };
}
</script>

<template>
  <div class="h-full overflow-auto p-4">
    <div class="mb-3">
      <div class="text-16px font-600">企业官网</div>
      <div class="text-12px text-gray-500">
        平台运营看到的所有企业官网：违规下线 / 恢复（双人复核）、代客调整（需客户授权与二次验证）、发布前内容安全审核，以及主题库、区块库与行业起稿模板。
      </div>
    </div>
    <ElTabs v-model="tab" @tab-change="onTab">
      <ElTabPane v-for="t in WEBSITE_ADMIN_TABS" :key="t.key" :label="t.label" :name="t.key" lazy>
        <template v-if="visited[t.key]">
          <SitesTab v-if="t.key === 'sites'" />
          <SafetyTab v-else-if="t.key === 'safety'" />
          <LibraryTab v-else-if="t.key === 'themes'" mode="themes" />
          <LibraryTab v-else-if="t.key === 'sections'" mode="sections" />
          <IndustryTab v-else-if="t.key === 'industries'" />
          <SiteDomainTab v-else-if="t.key === 'domains'" />
        </template>
      </ElTabPane>
    </ElTabs>
  </div>
</template>
