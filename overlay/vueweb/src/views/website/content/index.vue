<script setup lang="ts">
import { computed, ref, watch } from 'vue';
import { useRouter } from 'vue-router';
import { ElButton, ElCard, ElEmpty, ElTable, ElTableColumn, ElTag } from 'element-plus';
import { type SystemAppDto, fetchAccessibleSystemApps } from '@/service/api/system-app';
import { getFormDesignerDataSources } from '@/service/api/form-designer';
import SiteGate from '../components/site-gate.vue';
import { useWebsite } from '../components/use-website';
import { WEBSITE_ROUTES, collectSources, describeFilter, describeSort } from '../components/website-view';

/**
 * 企业官网 S3：内容 —— 本站用到的内容来源（低代码表单）一览：哪个页面的哪个区块、读哪张表单、怎么筛选排序、几条；
 * 「去表单管理」跳到数据管理页增删改内容（官网约 5 分钟内自动更新）；「改数据来源」回编辑器定位到那个区块。
 * 也列出可以接表单但还在用手填条目的区块，以及留言表单的绑定情况。
 */
defineOptions({ name: 'WebsiteContent' });

const router = useRouter();
const { state, sectionDefs } = useWebsite();

const systems = ref<SystemAppDto[]>([]);
const formNames = ref<Record<string, string>>({});

const usages = computed(() => (state.config ? collectSources(state.config) : []));

/** 能接表单、但没接的区块 */
const manual = computed(() => {
  if (!state.config) return [];
  const out: { page: string; pageTitle: string; id: string; title: string }[] = [];
  state.config.pages.forEach((p) =>
    p.sections.forEach((s) => {
      const d = sectionDefs.value[s.type];
      if (d?.collection && !(s.source && s.source.column_id)) out.push({ page: p.key, pageTitle: p.title, id: s.id, title: d.title });
    }),
  );
  return out;
});

const rows = computed(() =>
  usages.value.map((u) => ({
    ...u,
    sectionTitle: sectionDefs.value[u.section_type]?.title || u.section_type,
    systemName: systems.value.find((s) => s.id === u.source.system_id)?.name || `系统 #${u.source.system_id}`,
    formName: formNames.value[`${u.source.system_id}:${u.source.column_id}`] || `表单 #${u.source.column_id}`,
    filterText: describeFilter(u.source.filter),
    sortText: describeSort(u.source.sort),
    limit: u.source.limit ?? '—',
    slots: Object.keys(u.source.map || {}).length,
  })),
);

const lead = computed(() => state.config?.lead_form || null);
const leadFormName = computed(() => (lead.value ? formNames.value[`${lead.value.system_id}:${lead.value.column_id}`] || `表单 #${lead.value.column_id}` : ''));

async function loadNames(): Promise<void> {
  const sysIds = new Set<number>(usages.value.map((u) => u.source.system_id));
  if (lead.value?.system_id) sysIds.add(lead.value.system_id);
  if (sysIds.size === 0) return;
  try {
    if (!systems.value.length) systems.value = await fetchAccessibleSystemApps();
  } catch {
    // 名称拿不到就显示编号
  }
  await Promise.all(
    [...sysIds].map(async (sid) => {
      try {
        const res = await getFormDesignerDataSources({ system_id: sid });
        (res.items || []).forEach((i) => {
          formNames.value[`${sid}:${i.column_id}`] = i.definition_title || i.name;
        });
      } catch {
        // 没有这个系统的搭建权限时拿不到表单名
      }
    }),
  );
}
watch(
  () => [state.phase, usages.value.length, lead.value?.column_id] as const,
  ([phase]) => {
    if (phase === 'ready') loadNames();
  },
  { immediate: true },
);

function openForm(systemId: number): void {
  const name = systems.value.find((s) => s.id === systemId)?.name || '';
  router.push({ path: '/cube/system-manage', query: { systemId: String(systemId), tabTitle: name } }).catch(() => undefined);
}
function editSource(page: string, section: string): void {
  router.push({ name: WEBSITE_ROUTES.editor as never, query: { page, section } }).catch(() => undefined);
}
</script>

<template>
  <SiteGate title="内容">
    <div class="ct">
      <ElCard shadow="never" class="mb-16px">
        <template #header>
          <div class="flex items-center">
            <b>本站用到的内容来源</b>
            <span class="ct-muted ml-10px">新闻、案例、项目公示等列表内容直接用低代码表单管理，改完官网约 5 分钟内自动更新，不用重新发布</span>
          </div>
        </template>
        <ElTable v-if="rows.length" :data="rows" size="small">
          <ElTableColumn label="页面 / 区块" min-width="160">
            <template #default="{ row }">{{ row.page_title }} · {{ row.sectionTitle }}</template>
          </ElTableColumn>
          <ElTableColumn label="表单" min-width="180">
            <template #default="{ row }">{{ row.systemName }} / {{ row.formName }}</template>
          </ElTableColumn>
          <ElTableColumn label="筛选" prop="filterText" min-width="160" />
          <ElTableColumn label="排序" prop="sortText" min-width="120" />
          <ElTableColumn label="条数" prop="limit" width="70" />
          <ElTableColumn label="字段对应" width="90">
            <template #default="{ row }">
              <ElTag v-if="row.slots === 0" type="warning" size="small">未对应</ElTag>
              <span v-else>{{ row.slots }} 项</span>
            </template>
          </ElTableColumn>
          <ElTableColumn label="" width="200" align="right">
            <template #default="{ row }">
              <ElButton size="small" text type="primary" @click="openForm(row.source.system_id)">去表单管理 ↗</ElButton>
              <ElButton size="small" text @click="editSource(row.page_key, row.section_id)">改数据来源</ElButton>
            </template>
          </ElTableColumn>
        </ElTable>
        <ElEmpty v-else description="还没有区块从表单取数据" :image-size="70" />
      </ElCard>

      <ElCard v-if="manual.length" shadow="never" class="mb-16px">
        <template #header><b>可以接表单、但还在用手填条目的区块</b></template>
        <div v-for="m in manual" :key="`${m.page}/${m.id}`" class="ct-row">
          <span>{{ m.pageTitle }} · {{ m.title }}</span>
          <ElButton size="small" text type="primary" @click="editSource(m.page, m.id)">去设置数据来源</ElButton>
        </div>
        <p class="ct-muted mt-8px">内容经常更新（新闻、项目公示、招聘）的区块建议接表单：员工在表单里录入，官网自动更新。</p>
      </ElCard>

      <ElCard shadow="never">
        <template #header><b>留言表单（官网线索）</b></template>
        <div v-if="lead" class="ct-row">
          <span>访客留言写入：{{ leadFormName }}（已对应 {{ Object.keys(lead.map || {}).length }} 个字段，每天最多 {{ lead.daily_limit || 200 }} 条）</span>
          <span>
            <ElButton size="small" text type="primary" @click="openForm(lead.system_id)">查看线索 ↗</ElButton>
            <ElButton size="small" text @click="router.push({ name: WEBSITE_ROUTES.settings as never })">修改</ElButton>
          </span>
        </div>
        <div v-else class="ct-row">
          <span class="ct-warn">还没绑定接收留言的表单，页面里的「留言 / 预约」区块提交不了。</span>
          <ElButton size="small" type="primary" @click="router.push({ name: WEBSITE_ROUTES.settings as never })">去绑定</ElButton>
        </div>
      </ElCard>
    </div>
  </SiteGate>
</template>

<style scoped lang="scss">
.ct {
  padding: 16px 20px 24px;
}
.ct-muted {
  font-size: 12px;
  color: var(--el-text-color-secondary);
}
.ct-warn {
  color: var(--el-color-warning);
  font-size: 13px;
}
.ct-row {
  display: flex;
  align-items: center;
  justify-content: space-between;
  padding: 6px 0;
  font-size: 13px;
  border-bottom: 1px dashed var(--el-border-color-lighter);
  &:last-child {
    border-bottom: 0;
  }
}
</style>
