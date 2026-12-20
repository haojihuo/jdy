<script setup lang="ts">
import { computed, ref } from 'vue';
import { useRouter } from 'vue-router';
import { ElButton, ElMessage } from 'element-plus';
import { ArrowRight } from '@element-plus/icons-vue';
import { createStudioSession } from '@/service/api/ai-studio';
import { resolveAiError } from '@/service/api/ai-generator';
import { handleQuotaError } from '@/service/api/ai-quota';
import { useAuthStore } from '@/store/modules/auth';
import { INDUSTRY_GROUPS } from '@/views/ai-studio/industry-templates';
import MarketAiHint from '@/components/market/market-ai-hint.vue'; // jdy2-market: MF1 hero import

/**
 * 首页顶部 AI 横幅：浅蓝紫渐变 + 问候语 + 「用一句话，构建你的业务系统」+ 白色输入框 + 行业快捷标签 + 右侧抽象星芒装饰。
 */
defineOptions({ name: 'HomeHeroLaunch' });

defineProps<{
  systemCount?: number | null;
  todoCount?: number | null;
  generatingCount?: number | null;
}>();

const router = useRouter();
const authStore = useAuthStore();

const intent = ref('');
const submitting = ref(false);
const inputRef = ref<HTMLInputElement | null>(null);

const greeting = computed(() => {
  const h = new Date().getHours();
  if (h < 6) return '夜深了';
  if (h < 9) return '早上好';
  if (h < 12) return '上午好';
  if (h < 14) return '中午好';
  if (h < 18) return '下午好';
  return '晚上好';
});

// 审计 Z-179：问候语优先用员工姓名（与顶栏一致），没有姓名时才退回登录名
const userName = computed(() => authStore.userInfo.displayName?.trim() || authStore.userInfo.userName || '');
const companyName = computed(() => authStore.userInfo.companyName || '');

/** 每个行业挑第一条做快捷示例，点一下填进输入框 */
const quickTemplates = computed(() =>
  INDUSTRY_GROUPS.slice(0, 5).map((g) => ({ key: g.key, name: g.name, prompt: g.templates[0]?.prompt ?? '' })),
);

const canSubmit = computed(() => intent.value.trim().length >= 4 && !submitting.value);

function useTemplate(prompt: string) {
  intent.value = prompt;
  inputRef.value?.focus();
}

async function launch() {
  if (!canSubmit.value) return;
  submitting.value = true;
  try {
    const session = await createStudioSession({ intent_text: intent.value.trim() });
    router.push({ name: 'ai-studio' as never, query: { session: String(session.id) } });
  } catch (error) {
    if (!handleQuotaError(error)) ElMessage.error(resolveAiError(error, '创建失败，请稍后重试'));
  } finally {
    submitting.value = false;
  }
}

function onKeydown(e: KeyboardEvent) {
  if (e.key === 'Enter' && !e.shiftKey) {
    e.preventDefault();
    launch();
  }
}

function goAiSystems() {
  router.push({ name: 'ai-system' as never });
}

function focus() {
  window.scrollTo({ top: 0, behavior: 'smooth' });
  inputRef.value?.focus();
}

defineExpose({ focus });
</script>

<template>
  <section class="hero">
    <div class="hero__body">
      <div class="hero__greet">
        <div class="hero__greet-line">
          <h1 class="hero__hello">{{ greeting }}{{ userName ? `，${userName}` : '' }}</h1>
          <span class="hero__beta">公测版</span>
        </div>
        <p class="hero__slogan">
          <template v-if="companyName">{{ companyName }} · </template>让业务更简单，让工作更高效。
        </p>
      </div>

      <div class="hero__pitch">
        <h2 class="hero__title">用一句话，构建你的业务系统</h2>
        <p class="hero__desc">通过 AI 快速生成业务表单、流转（审批 / 告知 / 下发）、打印模板和看板，发布后立即可用。</p>
      </div>

      <div class="hero__bar">
        <span class="hero__spark" aria-hidden="true">
          <icon-local-ai-sparkle />
        </span>
        <input
          ref="inputRef"
          v-model="intent"
          type="text"
          class="hero__input"
          aria-label="描述你想创建的系统"
          maxlength="2000"
          placeholder="描述你想创建的系统，例如：设备点检管理系统（含设备台账、日常点检记录、异常审批与打印）"
          @keydown="onKeydown"
        />
        <ElButton
          type="primary"
          class="hero__btn"
          :disabled="!canSubmit"
          :loading="submitting"
          @click="launch"
        >
          <span class="hero__btn-spark"><icon-local-ai-sparkle /></span>
          <span>AI 生成系统</span>
        </ElButton>
      </div>

      <!-- jdy2-market: MF1 hero hint —— 输入需求时提示「应用市场已有 N 个现成应用」 -->
      <MarketAiHint :text="intent" />
      <div class="hero__tags">
        <button
          v-for="t in quickTemplates"
          :key="t.key"
          type="button"
          class="hero__tag"
          :title="t.prompt"
          @click="useTemplate(t.prompt)"
        >
          {{ t.name }}
        </button>
        <button type="button" class="hero__tag hero__tag--more" @click="goAiSystems">
          更多模板与专家
          <ElIcon :size="12"><ArrowRight /></ElIcon>
        </button>
      </div>
    </div>

    <!-- 右侧轻盈的抽象 AI 星芒装饰 -->
    <div class="hero__art" aria-hidden="true">
      <svg class="hero__art-svg" viewBox="0 0 280 220" fill="none" xmlns="http://www.w3.org/2000/svg">
        <defs>
          <linearGradient id="jdyHeroTileBack" x1="20" y1="20" x2="210" y2="195" gradientUnits="userSpaceOnUse">
            <stop offset="0%" stop-color="#C7D2FE" stop-opacity="0.55" />
            <stop offset="100%" stop-color="#A5B4FC" stop-opacity="0.25" />
          </linearGradient>
          <linearGradient id="jdyHeroTileFront" x1="65" y1="28" x2="235" y2="195" gradientUnits="userSpaceOnUse">
            <stop offset="0%" stop-color="#FFFFFF" stop-opacity="0.92" />
            <stop offset="55%" stop-color="#EEF2FF" stop-opacity="0.82" />
            <stop offset="100%" stop-color="#C7D2FE" stop-opacity="0.65" />
          </linearGradient>
          <linearGradient id="jdyHeroStar" x1="110" y1="55" x2="195" y2="150" gradientUnits="userSpaceOnUse">
            <stop offset="0%" stop-color="#4F46E5" />
            <stop offset="55%" stop-color="#6366F1" />
            <stop offset="100%" stop-color="#8B5CF6" />
          </linearGradient>
          <radialGradient id="jdyHeroGlow" cx="50%" cy="50%" r="50%">
            <stop offset="0%" stop-color="#818CF8" stop-opacity="0.38" />
            <stop offset="100%" stop-color="#818CF8" stop-opacity="0" />
          </radialGradient>
        </defs>
        <circle cx="165" cy="112" r="96" fill="url(#jdyHeroGlow)" />
        <rect
          x="56"
          y="36"
          width="116"
          height="116"
          rx="26"
          transform="rotate(-14 56 36)"
          fill="url(#jdyHeroTileBack)"
          stroke="#FFFFFF"
          stroke-opacity="0.55"
        />
        <rect
          x="96"
          y="34"
          width="124"
          height="124"
          rx="28"
          transform="rotate(10 96 34)"
          fill="url(#jdyHeroTileFront)"
          stroke="#FFFFFF"
          stroke-opacity="0.9"
          stroke-width="1.5"
        />
        <path
          d="M148 64C150.5 86 160 95.5 182 98C160 100.5 150.5 110 148 132C145.5 110 136 100.5 114 98C136 95.5 145.5 86 148 64Z"
          fill="url(#jdyHeroStar)"
        />
        <path
          d="M214 42C215.2 50.5 218.5 53.8 227 55C218.5 56.2 215.2 59.5 214 68C212.8 59.5 209.5 56.2 201 55C209.5 53.8 212.8 50.5 214 42Z"
          fill="#6366F1"
          fill-opacity="0.7"
        />
        <circle cx="62" cy="62" r="5" fill="#818CF8" fill-opacity="0.55" />
        <circle cx="236" cy="134" r="6" fill="#6366F1" fill-opacity="0.5" />
        <circle cx="88" cy="176" r="4" fill="#A5B4FC" fill-opacity="0.7" />
        <path
          d="M36 178 Q128 198 248 164"
          stroke="#818CF8"
          stroke-opacity="0.32"
          stroke-width="1.5"
          stroke-linecap="round"
          fill="none"
        />
      </svg>
    </div>
  </section>
</template>

<style scoped lang="scss">
.hero {
  position: relative;
  display: flex;
  align-items: center;
  justify-content: space-between;
  gap: 24px;
  overflow: hidden;
  padding: 24px 28px;
  border-radius: 12px;
  border: 1px solid #e2e8f6;
  background: linear-gradient(115deg, #f3f6ff 0%, #eaefff 52%, #e4e9ff 100%);
  box-shadow: 0 2px 10px rgba(30, 41, 59, 0.04);

  &__body {
    position: relative;
    z-index: 1;
    flex: 1;
    min-width: 0;
    max-width: 780px;
  }

  &__greet-line {
    display: flex;
    align-items: center;
    gap: 10px;
  }

  &__hello {
    margin: 0;
    font-size: 22px;
    font-weight: 700;
    line-height: 1.3;
    color: #1e293b;
    letter-spacing: -0.2px;
  }

  &__beta {
    display: inline-flex;
    align-items: center;
    padding: 2px 8px;
    border-radius: 999px;
    font-size: 11px;
    font-weight: 600;
    color: #4f46e5;
    background: rgba(79, 70, 229, 0.1);
    border: 1px solid rgba(79, 70, 229, 0.18);
  }

  &__slogan {
    margin: 4px 0 0;
    font-size: 13px;
    color: #64748b;
  }

  &__pitch {
    margin-top: 14px;
  }

  &__title {
    margin: 0;
    font-size: 20px;
    font-weight: 700;
    line-height: 1.35;
    background: linear-gradient(90deg, #3b5bfd 0%, #4f46e5 55%, #6d4aff 100%);
    -webkit-background-clip: text;
    background-clip: text;
    color: transparent;
  }

  &__desc {
    margin: 4px 0 0;
    font-size: 13px;
    color: #64748b;
  }

  &__bar {
    display: flex;
    align-items: center;
    gap: 10px;
    margin-top: 14px;
    padding: 6px 6px 6px 14px;
    border-radius: 10px;
    background: #ffffff;
    border: 1px solid #dce3f4;
    box-shadow: 0 4px 14px rgba(79, 70, 229, 0.07);
    transition: border-color 0.18s ease, box-shadow 0.18s ease;

    &:focus-within {
      border-color: #6366f1;
      box-shadow: 0 4px 18px rgba(79, 70, 229, 0.14);
    }
  }

  &__spark {
    display: inline-flex;
    align-items: center;
    justify-content: center;
    flex-shrink: 0;
    font-size: 18px;
    color: #4f46e5;
  }

  &__input {
    flex: 1;
    min-width: 0;
    height: 36px;
    padding: 0;
    border: 0;
    outline: none;
    background: transparent;
    font-size: 14px;
    color: #1e293b;

    &::placeholder {
      color: #64748b; /* 审计 Z-181：slate-400 在白底只有 2.56:1，提到 slate-500（4.76:1） */
    }
  }

  &__btn {
    flex-shrink: 0;
    height: 38px;
    padding: 0 18px;
    border: 0;
    border-radius: 8px;
    font-size: 14px;
    font-weight: 600;
    color: #ffffff;
    background: linear-gradient(95deg, #4361ee 0%, #5b46f5 100%);
    box-shadow: 0 4px 10px rgba(79, 70, 229, 0.28);

    &:hover:not(:disabled) {
      background: linear-gradient(95deg, #3a56e4 0%, #4f3be8 100%);
    }

    &:disabled {
      opacity: 0.65;
      color: #ffffff;
      background: linear-gradient(95deg, #6478f0 0%, #7a68f6 100%);
    }
  }

  &__btn-spark {
    display: inline-flex;
    align-items: center;
    margin-right: 6px;
    font-size: 14px;
  }

  &__tags {
    display: flex;
    align-items: center;
    flex-wrap: wrap;
    gap: 8px;
    margin-top: 12px;
  }

  &__tag {
    display: inline-flex;
    align-items: center;
    gap: 3px;
    padding: 4px 12px;
    border-radius: 999px;
    border: 1px solid rgba(99, 102, 241, 0.16);
    background: rgba(255, 255, 255, 0.72);
    font-size: 12px;
    font-weight: 500;
    color: #475569;
    cursor: pointer;
    transition: all 0.16s ease;

    &:hover {
      color: #4f46e5;
      border-color: rgba(79, 70, 229, 0.38);
      background: #ffffff;
    }

    &--more {
      color: #4f46e5;
      background: transparent;
      border-color: transparent;

      &:hover {
        background: rgba(255, 255, 255, 0.65);
      }
    }
  }

  &__art {
    position: relative;
    flex-shrink: 0;
    width: 248px;
    height: 184px;
    pointer-events: none;

    @media (max-width: 992px) {
      display: none;
    }
  }

  &__art-svg {
    width: 100%;
    height: 100%;
  }
}
</style>
