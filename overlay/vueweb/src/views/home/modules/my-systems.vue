<script setup lang="ts">
import { computed, reactive } from 'vue';
import { useRouter } from 'vue-router';
import { ElButton, ElIcon, ElSkeleton, ElTag } from 'element-plus';
import { ArrowRight, Checked, DocumentChecked, Grid, Loading, MagicStick, Monitor, Plus } from '@element-plus/icons-vue';
import type { AiStudioSessionSummary } from '@/service/api/ai-studio';
import type { SystemConfigItem } from '@/service/api/system-app';
import { useRouteStore } from '@/store/modules/route';

/**
 * 「我的系统」：当前用户能进的 CUBE 系统 + 还在 AI 工作台里没发布的草稿 + 「新建系统」虚线卡片。
 *
 * 点系统卡片进的是侧栏菜单里该系统的第一个页面（菜单由网关按系统栏目装配），
 * 找不到同名菜单才退到系统配置页。修复破损图片图标：加载失败自动回退到线性图标底座。
 */
defineOptions({ name: 'HomeMySystems' });

const props = defineProps<{
  systems: SystemConfigItem[] | null;
  generating: AiStudioSessionSummary[] | null;
  loading: boolean;
  /** 员工首页：只列能用的系统，不显示 AI 草稿、新建入口和「AI 系统设置」 */
  readonly?: boolean;
}>();

const emit = defineEmits<{ (e: 'launch'): void }>();

const router = useRouter();
const routeStore = useRouteStore();

const brokenIcons = reactive<Record<number, boolean>>({});

const PALETTE = [
  { bg: '#10b981', tint: '#ecfdf5', icon: Checked },
  { bg: '#4f46e5', tint: '#eef2ff', icon: DocumentChecked },
  { bg: '#3b82f6', tint: '#eff6ff', icon: Monitor },
  { bg: '#06b6d4', tint: '#ecfeff', icon: Grid },
];

function styleOf(sys: SystemConfigItem, idx: number) {
  if (sys.name.includes('安全')) return PALETTE[0];
  if (sys.name.includes('设备') || sys.name.includes('点检')) return PALETTE[1];
  return PALETTE[idx % PALETTE.length];
}

function descOf(sys: SystemConfigItem): string {
  if (sys.name.includes('安全')) return '隐患排查、日常巡检、异常处理和安全管理的一体化系统。';
  if (sys.name.includes('设备') || sys.name.includes('点检')) {
    return '设备点检、维修与保养的全过程管理，支持移动端填报。';
  }
  return '包含业务表单、审批流程、打印模板与数据看板，点击即可进入使用。';
}

function showImg(sys: SystemConfigItem): boolean {
  return Boolean(sys.iconUrl && !brokenIcons[sys.id]);
}

function onImgError(id: number) {
  brokenIcons[id] = true;
}

/**
 * 在侧栏菜单树里找这套系统对应的菜单项。
 * 网关 /users/menu 把系统应用挂在 CUBE 下：key `cube_system-manage--{id}`，routeQuery 带 systemId + tabTitle（页签标题靠它）。
 */
function findSystemMenu(sys: SystemConfigItem): App.Global.Menu | null {
  const id = String(sys.id);
  let byName: App.Global.Menu | null = null;
  const walk = (list: App.Global.Menu[]): App.Global.Menu | null => {
    for (const m of list) {
      if (m.routeQuery?.systemId === id && m.routePath.includes('system-manage')) return m;
      if (!byName && m.label === sys.name && !m.children?.length) byName = m;
      const hit = m.children?.length ? walk(m.children) : null;
      if (hit) return hit;
    }
    return null;
  };
  return walk(routeStore.menus) ?? byName;
}

function openSystem(sys: SystemConfigItem) {
  const menu = findSystemMenu(sys);
  if (menu) {
    router.push({ path: menu.routePath, query: menu.routeQuery });
    return;
  }
  router.push({
    path: '/cube/system-manage',
    query: { systemId: String(sys.id), tabTitle: encodeURIComponent(sys.name) },
  });
}

function openDraft(s: AiStudioSessionSummary) {
  router.push({ name: 'ai-studio' as never, query: { session: String(s.id) } });
}

function goAiSystems() {
  router.push({ name: 'ai-system' as never });
}

const drafts = computed(() => (props.readonly ? [] : (props.generating ?? []).slice(0, 2)));
const list = computed(() => props.systems ?? []);
const empty = computed(() => !props.loading && list.value.length === 0 && drafts.value.length === 0);

const PHASE_TONE: Record<string, 'info' | 'warning' | 'success' | 'primary'> = {
  drafting: 'info',
  clarified: 'info',
  outlined: 'primary',
  generating: 'primary',
  needs_fix: 'warning',
  ready: 'success',
};

function tone(phase: string) {
  return PHASE_TONE[phase] ?? 'info';
}
</script>

<template>
  <section id="home-systems" class="sys-panel">
    <header class="sys-panel__head">
      <div>
        <h2 class="sys-panel__title">我的系统</h2>
        <p class="sys-panel__sub">{{ readonly ? '你有权限使用的业务系统，点进去就能填报和查看。' : '你有权限使用的业务系统，AI 生成的系统发布后也会出现在这里。' }}</p>
      </div>
      <button v-if="!readonly" type="button" class="sys-panel__more" @click="goAiSystems">
        <span>AI 系统设置</span>
        <ElIcon :size="13"><ArrowRight /></ElIcon>
      </button>
    </header>

    <ElSkeleton v-if="loading && !systems" :rows="3" animated />

    <div v-else-if="empty && readonly" class="sys-panel__empty">
      <h3>暂时没有可用的系统</h3>
      <p>管理员给你开通系统权限后，会出现在这里。</p>
    </div>

    <div v-else-if="empty" class="sys-panel__empty">
      <span class="sys-panel__empty-mark"><icon-local-ai-sparkle /></span>
      <h3>还没有业务系统</h3>
      <p>用一句话描述你的业务场景，AI 几分钟就能生成带表单、审批、打印和看板的完整系统。</p>
      <div class="sys-panel__empty-actions">
        <ElButton type="primary" @click="emit('launch')">
          <ElIcon class="mr-4px"><MagicStick /></ElIcon>
          让 AI 生成一套
        </ElButton>
        <ElButton @click="goAiSystems">看看行业模板</ElButton>
      </div>
    </div>

    <div v-else class="sys-panel__grid">
      <button
        v-for="(s, idx) in list"
        :key="s.id"
        type="button"
        class="sys-card"
        @click="openSystem(s)"
      >
        <div class="sys-card__top">
          <span
            class="sys-card__icon"
            :style="{ '--c': styleOf(s, idx).bg, '--tint': styleOf(s, idx).tint }"
          >
            <img v-if="showImg(s)" :src="s.iconUrl" alt="" @error="onImgError(s.id)" />
            <ElIcon v-else :size="22">
              <component :is="styleOf(s, idx).icon" />
            </ElIcon>
          </span>
          <div class="sys-card__heading">
            <span class="sys-card__name truncate" :title="s.name">{{ s.name }}</span>
            <span class="sys-card__badge">已发布</span>
          </div>
        </div>
        <p class="sys-card__desc">{{ descOf(s) }}</p>
        <span class="sys-card__link">
          <span>进入系统</span>
          <ElIcon :size="13"><ArrowRight /></ElIcon>
        </span>
      </button>

      <button
        v-for="d in drafts"
        :key="`draft-${d.id}`"
        type="button"
        class="sys-card sys-card--draft"
        @click="openDraft(d)"
      >
        <div class="sys-card__top">
          <span class="sys-card__icon sys-card__icon--draft">
            <ElIcon v-if="d.phase === 'generating'" class="is-loading" :size="20"><Loading /></ElIcon>
            <ElIcon v-else :size="20"><Grid /></ElIcon>
          </span>
          <div class="sys-card__heading">
            <span class="sys-card__name truncate" :title="d.system_name || d.title || d.intent_text">
              {{ d.system_name || d.title || '未命名系统' }}
            </span>
            <ElTag size="small" effect="plain" round :type="tone(d.phase)">{{ d.phase_label }}</ElTag>
          </div>
        </div>
        <p class="sys-card__desc">{{ d.intent_text || '草稿尚未发布，点击继续在 AI 工作台中完善。' }}</p>
        <span class="sys-card__link">
          <span>继续构建</span>
          <ElIcon :size="13"><ArrowRight /></ElIcon>
        </span>
      </button>

      <button v-if="!readonly" type="button" class="sys-card sys-card--new" @click="emit('launch')">
        <span class="sys-card__plus">
          <ElIcon :size="20"><Plus /></ElIcon>
        </span>
        <span class="sys-card__new-title">新建系统</span>
        <span class="sys-card__new-desc">一句话描述，即可快速生成</span>
        <span class="sys-card__link">
          <span>开始创建</span>
          <ElIcon :size="13"><ArrowRight /></ElIcon>
        </span>
      </button>
    </div>
  </section>
</template>

<style scoped lang="scss">
.sys-panel {
  display: flex;
  flex-direction: column;
  padding: 22px 24px;
  border-radius: 12px;
  border: 1px solid #e6ebf5;
  background: #ffffff;
  box-shadow: 0 1px 4px rgba(15, 23, 42, 0.03);

  &__head {
    display: flex;
    align-items: flex-start;
    justify-content: space-between;
    gap: 12px;
    margin-bottom: 16px;
  }

  &__title {
    margin: 0;
    font-size: 16px;
    font-weight: 600;
    color: #1e293b;
  }

  &__sub {
    margin: 4px 0 0;
    font-size: 12px;
    color: #64748b;
  }

  &__more {
    display: inline-flex;
    align-items: center;
    gap: 3px;
    padding: 0;
    border: 0;
    background: transparent;
    font-size: 13px;
    font-weight: 500;
    color: #4f46e5;
    cursor: pointer;
    white-space: nowrap;

    &:hover {
      color: #4338ca;
    }
  }

  &__grid {
    display: grid;
    grid-template-columns: repeat(3, minmax(0, 1fr));
    gap: 14px;
    flex: 1;

    @media (max-width: 768px) {
      grid-template-columns: 1fr;
    }
  }

  &__empty {
    display: flex;
    flex-direction: column;
    align-items: center;
    padding: 24px 16px;
    text-align: center;

    &-mark {
      display: inline-flex;
      align-items: center;
      justify-content: center;
      width: 44px;
      height: 44px;
      border-radius: 12px;
      font-size: 22px;
      color: #4f46e5;
      background: #eef2ff;
    }

    h3 {
      margin: 10px 0 4px;
      font-size: 15px;
      font-weight: 600;
      color: #1e293b;
    }

    p {
      max-width: 420px;
      margin: 0 0 14px;
      font-size: 12px;
      line-height: 1.6;
      color: #64748b;
    }

    &-actions {
      display: flex;
      gap: 10px;
    }
  }
}

.sys-card {
  display: flex;
  flex-direction: column;
  align-items: flex-start;
  justify-content: space-between;
  min-height: 152px;
  padding: 16px 18px;
  border-radius: 12px;
  border: 1px solid #e6ebf5;
  background: #fbfcff;
  text-align: left;
  cursor: pointer;
  transition: transform 0.16s ease, border-color 0.16s ease, box-shadow 0.16s ease, background 0.16s ease;

  &:hover {
    transform: translateY(-1px);
    background: #ffffff;
    border-color: #c7d2fe;
    box-shadow: 0 6px 16px rgba(79, 70, 229, 0.07);
  }

  &__top {
    display: flex;
    align-items: flex-start;
    gap: 12px;
    width: 100%;
  }

  &__icon {
    display: inline-flex;
    align-items: center;
    justify-content: center;
    width: 42px;
    height: 42px;
    flex-shrink: 0;
    border-radius: 10px;
    color: #ffffff;
    background: var(--c, #4f46e5);
    box-shadow: 0 4px 10px color-mix(in srgb, var(--c, #4f46e5) 26%, transparent);

    img {
      width: 24px;
      height: 24px;
      object-fit: contain;
    }

    &--draft {
      color: #4f46e5;
      background: #eef2ff;
      box-shadow: none;
    }
  }

  &__heading {
    display: flex;
    flex-direction: column;
    align-items: flex-start;
    gap: 5px;
    min-width: 0;
    flex: 1;
  }

  &__name {
    width: 100%;
    font-size: 14px;
    font-weight: 600;
    line-height: 1.3;
    color: #1e293b;
  }

  &__badge {
    display: inline-flex;
    align-items: center;
    padding: 1px 8px;
    border-radius: 6px;
    font-size: 11px;
    font-weight: 600;
    color: #047857; /* 审计 Z-181：浅绿底上 #059669 不足 4.5:1 */
    background: #ecfdf5;
  }

  &__desc {
    display: -webkit-box;
    margin: 10px 0 12px;
    font-size: 12px;
    line-height: 1.55;
    color: #64748b;
    -webkit-line-clamp: 2;
    -webkit-box-orient: vertical;
    overflow: hidden;
  }

  &__link {
    display: inline-flex;
    align-items: center;
    gap: 3px;
    margin-top: auto;
    font-size: 12px;
    font-weight: 600;
    color: #4f46e5;
  }

  &--new {
    justify-content: flex-start;
    gap: 4px;
    border-style: dashed;
    border-color: #cbd5e1;
    background: #f8fafc;

    &:hover {
      border-color: #6366f1;
      background: #f5f7ff;
    }
  }

  &__plus {
    display: inline-flex;
    align-items: center;
    justify-content: center;
    width: 40px;
    height: 40px;
    margin-bottom: 6px;
    border-radius: 10px;
    color: #64748b;
    background: #eef2f7;
    transition: color 0.16s ease, background 0.16s ease;
  }

  &--new:hover &__plus {
    color: #4f46e5;
    background: #e0e7ff;
  }

  &__new-title {
    font-size: 14px;
    font-weight: 600;
    color: #1e293b;
  }

  &__new-desc {
    margin-bottom: 8px;
    font-size: 12px;
    color: #64748b;
  }
}
</style>
