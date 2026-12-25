<script setup lang="ts">
import { computed, onMounted } from 'vue';
import { useRouter } from 'vue-router';
import { ElAlert, ElButton, ElCard, ElMessage, ElResult, ElSkeleton, ElTag } from 'element-plus';
import { isWebsiteMockMode } from '@/service/api/website';
import { useWebsite } from './use-website';
import { useReleaseStore } from '@/store/modules/data-release'; // jdy2-release: site import
import { WEBSITE_ROUTES } from './website-view';

/**
 * 企业官网 S3：六个页面的外壳。按站点状态显示：加载中 / 开通引导（进 S4 向导）/ 套餐未开通 / 出错重试；
 * 就绪后渲染默认插槽。页面头部（标题 + 右侧按钮）由 title 与 #actions 插槽提供。
 */
defineOptions({ name: 'WebsiteSiteGate' });

const props = withDefaults(defineProps<{ title: string; fill?: boolean }>(), { fill: false });

const router = useRouter();
const { state, refresh } = useWebsite();

/** 下线 / 维护 / 审核中 / 驳回：每个页面顶上都提示（客户端能看到驳回原因，S5） */
const banner = computed<{ type: 'error' | 'warning' | 'info'; text: string } | null>(() => {
  const s = state.site;
  if (!s) return null;
  if (s.offline) return { type: 'error', text: `官网已被平台下线，公开访问已失效${s.offline_reason ? `：${s.offline_reason}` : ''}。如有疑问请联系平台。` };
  if (s.maintenance && useReleaseStore().me) return { type: 'warning', text: `官网显示「维护中」${s.maintenance_reason ? `（${s.maintenance_reason}）` : ''}：企业停用或欠费，恢复后自动上线。` };
  if (s.maintenance) return { type: 'warning', text: `官网显示「维护中」${s.maintenance_reason ? `（${s.maintenance_reason}）` : ''}：企业停用或欠费，恢复后自动上线，数据不会删除。` };
  if (s.review_status === 'pending') return { type: 'info', text: '最近一次发布正在等平台内容审核，审核通过后自动上线。' };
  if (s.review_status === 'rejected') return { type: 'warning', text: `最近一次发布未通过平台审核${s.review_reason ? `：${s.review_reason}` : ''}。改好后重新发布即可。` };
  return null;
});

onMounted(() => {
  refresh();
});

function goWizard(): void {
  const resolved = router.resolve(WEBSITE_ROUTES.wizardPath);
  if (!resolved.matched.length || resolved.name === 'not-found') {
    ElMessage.warning('开通向导还没上线，请联系平台开通');
    return;
  }
  router.push(WEBSITE_ROUTES.wizardPath);
}

function goPlan(): void {
  router.push('/plan-center').catch(() => undefined);
}
</script>

<template>
  <div class="website-shell" :class="{ 'website-shell--fill': props.fill }">
    <div class="website-shell__head">
      <h2 class="website-shell__title">{{ props.title }}</h2>
      <ElTag v-if="isWebsiteMockMode()" type="warning" size="small" effect="plain">演示数据（未连官网服务）</ElTag>
      <slot name="tags" />
      <span class="flex-1" />
      <slot v-if="state.phase === 'ready'" name="actions" />
    </div>

    <div v-if="state.phase === 'loading' || state.phase === 'idle'" class="website-shell__body p-20px">
      <ElSkeleton :rows="6" animated />
    </div>

    <div v-else-if="state.phase === 'not-opened'" class="website-shell__body p-20px">
      <ElCard shadow="never" class="website-onboard">
        <div class="website-onboard__inner">
          <div class="website-onboard__text">
            <h3>还没有官网？用 AI 三分钟起一稿</h3>
            <p>填公司名称、行业和主营业务，AI 生成 3 套完整方案（栏目、区块、文案、配色）并排预览，选一套就能开始改。</p>
            <ul>
              <li>只用平台写好的区块拼页面，调不坏；手机自动适配</li>
              <li>新闻、案例、项目公示直接用低代码表单管理，改完官网自动更新</li>
              <li>发布即上线，每次发布留版本，可一键回滚</li>
            </ul>
            <div class="mt-16px flex gap-12px">
              <ElButton type="primary" size="large" @click="goWizard">开通官网（AI 起稿）</ElButton>
            </div>
            <p class="website-muted mt-8px">AI 起稿每次消耗 30 AI 点；只有企业管理员能开通。</p>
          </div>
          <div class="website-onboard__art" aria-hidden="true">
            <div class="art-bar" />
            <div class="art-hero" />
            <div class="art-row"><i /><i /><i /><i /></div>
            <div class="art-row art-row--2"><i /><i /></div>
          </div>
        </div>
      </ElCard>
    </div>

    <div v-else-if="state.phase === 'no-plan'" class="website-shell__body p-20px">
      <ElResult icon="warning" title="当前套餐未开通「企业官网」" sub-title="专业版及以上套餐包含企业官网，升级后即可开通。">
        <template #extra>
          <ElButton type="primary" @click="goPlan">查看套餐</ElButton>
        </template>
      </ElResult>
    </div>

    <div v-else-if="state.phase === 'error'" class="website-shell__body p-20px">
      <ElAlert type="error" :title="state.error || '加载失败'" :closable="false" show-icon />
      <ElButton class="mt-12px" @click="refresh(true)">重试</ElButton>
    </div>

    <div v-else class="website-shell__body">
      <ElAlert
        v-if="banner"
        class="website-banner"
        :type="banner.type"
        :title="banner.text"
        :closable="false"
        show-icon
      />
      <slot />
    </div>
  </div>
</template>

<style scoped lang="scss">
.website-shell {
  display: flex;
  flex-direction: column;
  min-height: 100%;
  background: var(--el-bg-color);
  border-radius: 8px;
}
.website-shell--fill {
  height: calc(100vh - 120px);
  min-height: 600px;
  overflow: hidden;
}
.website-shell__head {
  display: flex;
  align-items: center;
  gap: 10px;
  min-height: 52px;
  padding: 0 20px;
  border-bottom: 1px solid var(--el-border-color-lighter);
  flex-wrap: wrap;
}
.website-shell__title {
  font-size: 16px;
  font-weight: 600;
}
.website-shell__body {
  flex: 1;
  min-height: 0;
  display: flex;
  flex-direction: column;
}
.website-banner {
  margin: 12px 20px 0;
  width: auto;
}
.website-muted {
  color: var(--el-text-color-secondary);
  font-size: 12px;
}
.website-onboard__inner {
  display: flex;
  gap: 32px;
  align-items: center;
  flex-wrap: wrap;
}
.website-onboard__text {
  flex: 1;
  min-width: 280px;
  h3 {
    font-size: 20px;
    margin-bottom: 8px;
  }
  p {
    color: var(--el-text-color-regular);
    line-height: 1.8;
  }
  ul {
    margin-top: 10px;
    padding-left: 18px;
    list-style: disc;
    color: var(--el-text-color-regular);
    line-height: 2;
  }
}
.website-onboard__art {
  width: 260px;
  border: 1px solid var(--el-border-color);
  border-radius: 10px;
  padding: 10px;
  background: var(--el-fill-color-lighter);
  .art-bar {
    height: 10px;
    border-radius: 4px;
    background: var(--el-color-primary-light-5);
  }
  .art-hero {
    height: 70px;
    margin-top: 8px;
    border-radius: 6px;
    background: linear-gradient(120deg, var(--el-color-primary), var(--el-color-primary-light-5));
  }
  .art-row {
    display: grid;
    grid-template-columns: repeat(4, 1fr);
    gap: 6px;
    margin-top: 8px;
    i {
      height: 34px;
      border-radius: 4px;
      background: var(--el-fill-color-darker);
    }
  }
  .art-row--2 {
    grid-template-columns: 1fr 1fr;
  }
}
</style>
