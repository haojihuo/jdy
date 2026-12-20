<script setup lang="ts">
import {
  computed,
  nextTick,
  onActivated,
  onBeforeUnmount,
  onDeactivated,
  onMounted,
  ref,
  watch,
} from 'vue';
import { useRoute, useRouter } from 'vue-router';
import { useElementSize } from '@vueuse/core';
import { ElButton, ElDrawer } from 'element-plus';
import { ArrowRight, Expand, Fold, Menu, VideoPlay } from '@element-plus/icons-vue';
import { useAppStore } from '@/store/modules/app';
import { localStg } from '@/utils/storage';
import { bizFlows } from './flows/index';
import FlowCanvas from './modules/flow-canvas.vue';
import FlowLegend from './modules/flow-legend.vue';
import FlowList from './modules/flow-list.vue';
import StepPanel from './modules/step-panel.vue';
import { pathTo, readSummary, resolveQuery } from './modules/flow-model';
import { createSiderKeeper } from './modules/sider-keeper';
import './modules/side-theme.scss';

/**
 * 平台管理 → 业务流程（product/biz-flow/00-规范.md）：用泳道图讲清企业、机构、平台三方怎么配合。
 * 流程内容在 flows/*.ts，排版走线在 modules/flow-layout.ts；当前看哪张、哪一步记在地址栏 flow / step。
 */
defineOptions({ name: 'PlatformBizFlow' });

const route = useRoute();
const router = useRouter();
const appStore = useAppStore();

// —— 系统左侧栏：进来收起，离开还原 ——
const sider = createSiderKeeper({
  get: () => appStore.siderCollapse,
  set: (v) => appStore.setSiderCollapse(v),
  isMobile: () => appStore.isMobile,
  patchMobileBackup: (siderCollapse) => {
    const backup = localStg.get('backupThemeSettingBeforeIsMobile');
    if (backup) localStg.set('backupThemeSettingBeforeIsMobile', { ...backup, siderCollapse });
  },
  defer: (fn) => setTimeout(fn),
});
watch(() => appStore.siderCollapse, sider.siderChanged, { flush: 'sync' });
watch(() => appStore.isMobile, sider.mobileChanged, { flush: 'sync' });
onMounted(sider.enter);
onActivated(sider.enter);
onDeactivated(sider.leave);
onBeforeUnmount(sider.leave);

// —— 当前图和步骤 ——
/** 页面被缓存时，别的页面的地址变化不归这里管 */
const ownPath = route.path;
const initial = resolveQuery(bizFlows, route.query);
const flow = ref(initial.flow);
const stepId = ref(initial.stepId);
/** 「一步一步看」走过的步骤；空 = 没在走 */
const trail = ref<string[]>([]);
const walking = computed(() => trail.value.length > 0);

const root = ref<HTMLElement | null>(null);
const scrollRef = ref<HTMLElement | null>(null);
const canvasRef = ref<InstanceType<typeof FlowCanvas> | null>(null);
const { width } = useElementSize(root, undefined, { box: 'border-box' });
const narrow = computed(() => width.value > 0 && width.value < 900);
const drawer = ref(false);
const listHidden = ref(false);

function syncQuery(push = false) {
  if (!flow.value || route.path !== ownPath) return;
  const step = stepId.value || undefined;
  if (route.query.flow === flow.value.id && (route.query.step ?? undefined) === step) return;
  const query = { ...route.query, flow: flow.value.id, step };
  if (!step) delete query.step;
  if (push) router.push({ query });
  else router.replace({ query });
}

function show(next: typeof flow.value, step = '') {
  const changed = next?.id !== flow.value?.id;
  flow.value = next;
  stepId.value = step;
  if (changed) {
    trail.value = [];
    scrollRef.value?.scrollTo({ top: 0 });
  }
}

function openFlow(id: string) {
  drawer.value = false;
  const next = bizFlows.find((f) => f.id === id);
  if (!next || next.id === flow.value?.id) return;
  show(next);
  syncQuery(true);
}

watch(
  () => [route.path, route.query.flow, route.query.step],
  () => {
    if (route.path !== ownPath) return;
    // 从菜单再次进来时地址不带编号：接着看原来那张
    if (route.query.flow !== undefined) {
      const { flow: next, stepId: step } = resolveQuery(bizFlows, route.query);
      if (next?.id !== flow.value?.id || step !== stepId.value) {
        trail.value = [];
        show(next, step);
        if (step) canvasRef.value?.reveal(step);
      }
    }
    syncQuery();
  },
);

onMounted(() => syncQuery());

function select(id: string) {
  stepId.value = id;
  if (walking.value && flow.value) trail.value = pathTo(flow.value, id);
  syncQuery();
  canvasRef.value?.reveal(id);
}

function startWalk(id = '') {
  if (!flow.value) return;
  const first =
    id || flow.value.steps.find((s) => s.kind === 'start')?.id || flow.value.steps[0].id;
  trail.value = pathTo(flow.value, first);
  stepId.value = first;
  syncQuery();
  canvasRef.value?.reveal(first);
}

function go(id: string) {
  if (walking.value) trail.value = [...trail.value, id];
  stepId.value = id;
  syncQuery();
  canvasRef.value?.reveal(id);
}

function back() {
  if (trail.value.length < 2) return;
  trail.value = trail.value.slice(0, -1);
  stepId.value = trail.value[trail.value.length - 1];
  syncQuery();
  canvasRef.value?.reveal(stepId.value);
}

function closePanel() {
  const last = stepId.value;
  trail.value = [];
  stepId.value = '';
  syncQuery();
  nextTick(() => canvasRef.value?.focusStep(last));
}

const intro = computed(() => readSummary(flow.value ?? { summary: '' }));
const related = computed(() =>
  (flow.value?.related ?? []).flatMap((id) => bizFlows.filter((f) => f.id === id)),
);
const linkOf = (path: string) => router.resolve(path).href;
</script>

<template>
  <div ref="root" class="biz-flow bf-theme">
    <div class="biz-flow__card">
      <aside v-if="!narrow && !listHidden" class="biz-flow__side">
        <FlowList :flows="bizFlows" :active-id="flow?.id ?? ''" @open="openFlow" />
      </aside>

      <section v-if="flow" class="biz-flow__main" @keydown.esc="stepId && closePanel()">
        <div ref="scrollRef" class="biz-flow__scroll" data-flow-scroll>
          <header class="intro">
            <div class="intro__text">
              <h2>
                {{ flow.title }}
                <span v-if="intro.notOpen" class="intro__closed">正式站未开放</span>
              </h2>
              <p class="intro__summary">{{ intro.summary }}</p>
              <p class="intro__when"><b>什么时候看</b>{{ flow.when }}</p>
            </div>
            <div
              class="intro__duty bf-platform"
              :class="{ 'is-none': !flow.platformDuties.length }"
            >
              <h3>平台要做的事</h3>
              <ol v-if="flow.platformDuties.length > 1">
                <li v-for="d in flow.platformDuties" :key="d">{{ d }}</li>
              </ol>
              <p v-else>{{ flow.platformDuties[0] || '这条流程平台不用操作' }}</p>
            </div>
          </header>

          <div class="tools">
            <ElButton type="primary" :icon="VideoPlay" @click="startWalk()">
              {{ walking ? '从头开始' : '一步一步看' }}
            </ElButton>
            <ElButton v-if="narrow" :icon="Menu" @click="drawer = true">换一张图</ElButton>
            <ElButton v-else :icon="listHidden ? Expand : Fold" @click="listHidden = !listHidden">
              {{ listHidden ? '显示目录' : '收起目录，放大图' }}
            </ElButton>
            <span>每一行是一个角色，从左往右看；点任意一步看详情</span>
          </div>

          <FlowCanvas
            ref="canvasRef"
            :key="flow.id"
            :flow="flow"
            :active-id="stepId"
            :trail="trail"
            @select="select"
          />
          <FlowLegend class="biz-flow__legend" />

          <section v-if="flow.faqs?.length" class="more">
            <h3>常见问题</h3>
            <dl>
              <div v-for="f in flow.faqs" :key="f.q">
                <dt>{{ f.q }}</dt>
                <dd>{{ f.a }}</dd>
              </div>
            </dl>
          </section>

          <section v-if="related.length" class="more">
            <h3>接着看</h3>
            <div class="more__links">
              <button v-for="r in related" :key="r.id" type="button" @click="openFlow(r.id)">
                <span>
                  <b>{{ r.title }}</b>
                  <small>{{ r.when }}</small>
                </span>
                <ArrowRight aria-hidden="true" />
              </button>
            </div>
          </section>
        </div>

        <StepPanel
          v-if="stepId"
          :flow="flow"
          :step-id="stepId"
          :walking="walking"
          :can-back="trail.length > 1"
          :link-of="linkOf"
          @go="go"
          @back="back"
          @restart="startWalk()"
          @walk="startWalk(stepId)"
          @close="closePanel"
        />
      </section>
      <p v-else class="biz-flow__empty">还没有流程图</p>
    </div>

    <ElDrawer
      v-model="drawer"
      class="bf-theme"
      title="选一张流程图"
      direction="ltr"
      size="min(320px, 86vw)"
      append-to-body
    >
      <FlowList :flows="bizFlows" :active-id="flow?.id ?? ''" @open="openFlow" />
    </ElDrawer>
  </div>
</template>

<style scoped lang="scss">
.biz-flow {
  container: biz-flow / inline-size;
  height: 100%;
  min-height: 0;
  overflow: hidden;
}

.biz-flow__card {
  display: flex;
  height: 100%;
  border-radius: 8px;
  overflow: hidden;
  background: var(--el-bg-color);
  color: var(--el-text-color-primary);
  font-size: 14px;
}

.biz-flow__side {
  flex: none;
  width: 220px;
  padding: 12px 10px;
  border-right: 1px solid var(--el-border-color-lighter);
  background: var(--el-fill-color-lighter);
}

.biz-flow__main {
  display: flex;
  flex: 1;
  flex-direction: column;
  min-width: 0;
}

.biz-flow__scroll {
  flex: 1;
  min-height: 0;
  padding: 20px 20px 32px;
  overflow-x: hidden;
  overflow-y: auto;
}

.biz-flow__legend {
  margin-top: 10px;
}

.biz-flow__empty {
  margin: auto;
  color: var(--el-text-color-secondary);
}

.intro {
  display: grid;
  grid-template-columns: minmax(0, 1fr) minmax(0, 1fr);
  gap: 12px 32px;

  h2 {
    margin: 0;
    font-size: 20px;
    font-weight: 600;
  }

  p {
    margin: 0;
    line-height: 1.6;
  }
}

.intro__closed {
  display: inline-block;
  margin-left: 8px;
  padding: 0 8px;
  border-radius: 4px;
  background: var(--bf-partner);
  color: var(--bf-on-side);
  font-size: 13px;
  line-height: 24px;
  vertical-align: 2px;
}

.intro__summary {
  padding-top: 6px;
  font-size: 15px;
}

.intro .intro__when {
  margin-top: 6px;
  color: var(--el-text-color-regular);

  b {
    margin-right: 8px;
    color: var(--el-text-color-secondary);
    font-weight: 400;
  }
}

.intro__duty {
  align-self: start;
  padding: 10px 16px 12px;
  border-radius: 8px;
  background: color-mix(in srgb, var(--side) 12%, var(--el-bg-color));
  line-height: 1.6;

  h3 {
    margin: 0 0 2px;
    color: var(--side);
    font-size: 14px;
    font-weight: 600;
  }

  ol {
    margin: 0;
    padding-left: 18px;
    list-style: decimal;
  }

  &.is-none {
    background: var(--el-fill-color-light);

    h3 {
      color: var(--el-text-color-secondary);
    }
  }
}

.tools {
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  gap: 8px;
  margin: 16px 0 10px;

  .el-button {
    margin: 0;
  }

  span {
    color: var(--el-text-color-secondary);
  }
}

.more {
  margin-top: 28px;

  h3 {
    margin: 0 0 10px;
    font-size: 16px;
    font-weight: 600;
  }

  dl {
    display: grid;
    grid-template-columns: repeat(2, minmax(0, 1fr));
    gap: 16px 32px;
    margin: 0;
    line-height: 1.6;
  }

  dt {
    font-weight: 600;
  }

  dd {
    margin: 2px 0 0;
    color: var(--el-text-color-regular);
  }
}

.more__links {
  display: grid;
  grid-template-columns: repeat(auto-fill, minmax(min(260px, 100%), 1fr));
  gap: 10px;

  button {
    display: flex;
    align-items: center;
    justify-content: space-between;
    gap: 10px;
    padding: 10px 14px;
    border: 1px solid var(--el-border-color);
    border-radius: 8px;
    background: none;
    color: var(--el-text-color-primary);
    font-size: 14px;
    line-height: 1.5;
    text-align: left;
    cursor: pointer;

    &:hover,
    &:focus-visible {
      border-color: var(--el-color-primary);
      color: var(--el-color-primary);
    }
  }

  small {
    display: block;
    color: var(--el-text-color-secondary);
    font-size: 12px;
  }

  svg {
    flex: none;
    width: 14px;
  }
}

@container biz-flow (max-width: 760px) {
  .biz-flow__scroll {
    padding: 14px 12px 24px;
  }

  .intro,
  .more dl {
    grid-template-columns: minmax(0, 1fr);
  }
}
</style>
