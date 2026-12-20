<script setup lang="ts">
import { computed, ref, watch } from 'vue';
import { useRouter } from 'vue-router';
import { ElButton, ElCard, ElMessage, ElTag } from 'element-plus';
import { type OverviewDto, extractWebsiteErrorMessage, websiteApi } from '@/service/api/website';
import SiteGate from '../components/site-gate.vue';
import UndeliveredLeadsCard from './undelivered-leads-card.vue';
import { useWebsite } from '../components/use-website';
import { WEBSITE_ROUTES, collectSources, formatTime, siteStatus } from '../components/website-view';

/**
 * 企业官网 S3：概览 —— 访问地址与状态、最近发布、近 7 天访问与留言、快捷入口。
 * 没开通时 SiteGate 显示引导卡片，进入 S4 的 AI 起稿向导。
 */
defineOptions({ name: 'WebsiteOverview' });

const router = useRouter();
const { state, hasUnpublished } = useWebsite();

const ov = ref<OverviewDto | null>(null);
const ovError = ref('');

async function load(): Promise<void> {
  try {
    const api = await websiteApi();
    ov.value = await api.overview();
    ovError.value = '';
  } catch (error) {
    ovError.value = extractWebsiteErrorMessage(error, '统计加载失败');
  }
}
watch(
  () => state.phase,
  (p) => {
    if (p === 'ready') load();
  },
  { immediate: true },
);

const status = computed(() => siteStatus(state.site));
const visits = computed(() => ov.value?.visits || []);
const maxPv = computed(() => Math.max(1, ...visits.value.map((v) => v.pv)));
const pageCount = computed(() => state.config?.pages.length || 0);
const sectionCount = computed(() => state.config?.pages.reduce((n, p) => n + p.sections.length, 0) || 0);
const sourceCount = computed(() => (state.config ? collectSources(state.config).length : 0));

function go(name: string): void {
  router.push({ name: name as never }).catch(() => undefined);
}
async function copyUrl(): Promise<void> {
  const url = state.site?.url;
  if (!url) return;
  try {
    await navigator.clipboard.writeText(url);
    ElMessage.success('已复制');
  } catch {
    ElMessage.info(url);
  }
}
</script>

<template>
  <SiteGate title="官网概览">
    <template #tags>
      <ElTag :type="status.type" size="small">{{ status.text }}</ElTag>
      <ElTag v-if="hasUnpublished" type="warning" size="small" effect="plain">有未发布的修改</ElTag>
    </template>
    <template #actions>
      <ElButton @click="go(WEBSITE_ROUTES.editor)">编辑页面</ElButton>
      <ElButton type="primary" @click="go(WEBSITE_ROUTES.publish)">发布</ElButton>
    </template>

    <div v-if="state.site" class="ov">
      <ElCard shadow="never" class="ov-wide">
        <div class="ov-url">
          <span class="ov-label">访问地址</span>
          <a v-if="state.site.url && state.site.status === 'published' && !state.site.offline" :href="state.site.url" target="_blank" rel="noopener noreferrer">{{ state.site.url }}</a>
          <span v-else>{{ state.site.url || '—' }}</span>
          <ElButton size="small" text @click="copyUrl">复制</ElButton>
        </div>
        <p class="ov-muted">
          <template v-if="state.site.published_version">当前线上 v{{ state.site.published_version }}，{{ formatTime(state.site.published_at) }} 发布。</template>
          <template v-else>还没发布过：改好后到「发布与版本」发布，访客才能打开。</template>
        </p>
      </ElCard>

      <ElCard shadow="never">
        <div class="ov-num">{{ ov?.visits_7d ?? '—' }}</div>
        <div class="ov-label">近 7 天访问（PV）</div>
        <div v-if="visits.length" class="ov-bars">
          <div v-for="v in visits" :key="v.day" class="ov-bar" :title="`${v.day}：${v.pv} 次 / ${v.uv} 人`">
            <i :style="{ height: `${Math.round((v.pv / maxPv) * 100)}%` }" />
            <small>{{ v.day.slice(5) }}</small>
          </div>
        </div>
      </ElCard>
      <ElCard shadow="never">
        <div class="ov-num">{{ ov?.leads_7d ?? '—' }}</div>
        <div class="ov-label">近 7 天留言（累计 {{ ov?.leads_total ?? '—' }}）</div>
        <p class="ov-muted mt-8px">
          <template v-if="state.config?.lead_form">留言写进绑定的表单，可在表单里跟进。</template>
          <template v-else>
            还没绑定接收留言的表单。
            <a class="ov-link" @click="go(WEBSITE_ROUTES.settings)">去绑定</a>
          </template>
        </p>
      </ElCard>
      <ElCard shadow="never">
        <div class="ov-num">{{ pageCount }} <small>页</small> · {{ sectionCount }} <small>区块</small></div>
        <div class="ov-label">内容规模（{{ sourceCount }} 个区块从表单取数据）</div>
      </ElCard>

      <UndeliveredLeadsCard v-if="state.config?.lead_form" class="ov-wide" />

      <ElCard shadow="never" class="ov-wide">
        <template #header><b>常用操作</b></template>
        <div class="ov-quick">
          <div class="ov-q" @click="go(WEBSITE_ROUTES.editor)"><b>页面编辑</b><span>改文字图片、加删区块、调顺序</span></div>
          <div class="ov-q" @click="go(WEBSITE_ROUTES.style)"><b>风格</b><span>主题、主色、Logo、字体</span></div>
          <div class="ov-q" @click="go(WEBSITE_ROUTES.content)"><b>内容</b><span>新闻、案例等由表单管理的内容</span></div>
          <div class="ov-q" @click="go(WEBSITE_ROUTES.settings)"><b>站点设置</b><span>导航、备案号、SEO、留言表单</span></div>
          <div class="ov-q" @click="go(WEBSITE_ROUTES.publish)"><b>发布与版本</b><span>发布前检查、回滚、访问地址</span></div>
        </div>
      </ElCard>
      <p v-if="ovError" class="ov-muted ov-wide">{{ ovError }}</p>
    </div>
  </SiteGate>
</template>

<style scoped lang="scss">
.ov {
  padding: 16px 20px 24px;
  display: grid;
  grid-template-columns: repeat(3, 1fr);
  gap: 16px;
  @media (max-width: 1100px) {
    grid-template-columns: 1fr;
  }
}
.ov-wide {
  grid-column: 1 / -1;
}
.ov-url {
  display: flex;
  align-items: center;
  gap: 10px;
  font-size: 16px;
  word-break: break-all;
  a {
    color: var(--el-color-primary);
  }
}
.ov-label {
  font-size: 12px;
  color: var(--el-text-color-secondary);
}
.ov-muted {
  font-size: 12px;
  color: var(--el-text-color-secondary);
  margin-top: 6px;
  line-height: 1.7;
}
.ov-link {
  color: var(--el-color-primary);
  cursor: pointer;
}
.ov-num {
  font-size: 26px;
  font-weight: 600;
  small {
    font-size: 13px;
    font-weight: 400;
  }
}
.ov-bars {
  display: flex;
  align-items: flex-end;
  gap: 6px;
  height: 70px;
  margin-top: 10px;
}
.ov-bar {
  flex: 1;
  height: 100%;
  display: flex;
  flex-direction: column;
  justify-content: flex-end;
  align-items: center;
  i {
    width: 100%;
    min-height: 2px;
    background: var(--el-color-primary-light-5);
    border-radius: 3px 3px 0 0;
  }
  small {
    font-size: 10px;
    color: var(--el-text-color-placeholder);
  }
}
.ov-quick {
  display: grid;
  grid-template-columns: repeat(5, 1fr);
  gap: 12px;
}
.ov-q {
  border: 1px solid var(--el-border-color-lighter);
  border-radius: 8px;
  padding: 12px;
  cursor: pointer;
  display: flex;
  flex-direction: column;
  gap: 4px;
  span {
    font-size: 12px;
    color: var(--el-text-color-secondary);
  }
  &:hover {
    border-color: var(--el-color-primary);
  }
}
</style>
