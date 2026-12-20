<script setup lang="ts">
import { ref } from 'vue';
import { ElTabPane, ElTabs } from 'element-plus';
import PageTemplates from './components/page-templates.vue';
import SdkCatalog from './components/sdk-catalog.vue';
import SurveyTemplates from './components/survey-templates.vue';

/**
 * 平台后台 X5（A4 C10、§2.5）：消息与内容 → 平台模板。
 *   页面示例：自定义页面的平台示例页（存模板、发布 / 下架，企业一键复制）
 *   组件库：页面 SDK 版本与组件清单（只读）
 *   问卷模板：平台企业另存的问卷模板发布为平台模板
 * 发布 / 下架影响所有企业：二次确认 + 原因，写审计。
 */
defineOptions({ name: 'PlatformSysTemplates' });

const tab = ref('pages');
</script>

<template>
  <div class="h-full overflow-auto p-4">
    <div class="mb-3">
      <div class="text-16px font-600">平台模板</div>
      <div class="text-12px text-[var(--el-text-color-secondary)]">平台发布给所有企业用的自定义页面示例页、问卷模板，以及页面组件库。</div>
    </div>
    <ElTabs v-model="tab">
      <ElTabPane label="页面示例" name="pages"><PageTemplates v-if="tab === 'pages'" /></ElTabPane>
      <ElTabPane label="组件库" name="sdk"><SdkCatalog v-if="tab === 'sdk'" /></ElTabPane>
      <ElTabPane label="问卷模板" name="survey"><SurveyTemplates v-if="tab === 'survey'" /></ElTabPane>
    </ElTabs>
  </div>
</template>
