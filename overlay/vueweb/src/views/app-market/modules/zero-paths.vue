<script setup lang="ts">
import { ref } from 'vue';
import { useRouter } from 'vue-router';
import { ElButton, ElIcon, ElInput, ElMessage } from 'element-plus';
import { Bell, MagicStick, Service } from '@element-plus/icons-vue';
import { createStudioSession } from '@/service/api/ai-studio';
import { createNotifySub } from '@/service/api/market';
import { handleMarketError } from '@/components/market/use-market-error';

/**
 * 「找不到？」三条路（M1 §6.3 零结果 / 首页底部）：
 *   ① 让 AI 生成：把搜索词当需求，开一个 AI 工作台会话；
 *   ② 找服务商定制：服务商名录（询价要针对具体商品，从商品详情页发起，这里不放入口）；
 *   ③ 上架了通知我：关键词到货通知（MB notify-me kind=KEYWORD）。
 */
defineOptions({ name: 'MarketZeroPaths' });

const props = withDefaults(defineProps<{ keyword?: string; compact?: boolean }>(), { keyword: '', compact: false });

const router = useRouter();
const aiLoading = ref(false);
const notifyWord = ref('');
const notifying = ref(false);
const notified = ref(false);

async function toAi() {
  const intent = props.keyword.trim() ? `我需要一个「${props.keyword.trim()}」系统` : '';
  if (!intent) {
    router.push({ name: 'ai-studio' as never }).catch(() => undefined);
    return;
  }
  aiLoading.value = true;
  try {
    const session = await createStudioSession({ intent_text: intent });
    router.push({ name: 'ai-studio' as never, query: { session: String(session.id) } });
  } catch {
    router.push({ name: 'ai-studio' as never }).catch(() => undefined);
  } finally {
    aiLoading.value = false;
  }
}

function toPartner() {
  router.push({ name: 'service-provider_directory' as never }).catch(() => undefined);
}

async function notify() {
  const w = (notifyWord.value || props.keyword).trim();
  if (!w) {
    ElMessage.warning('先填一个关键词，比如「设备点检」');
    return;
  }
  notifying.value = true;
  try {
    await createNotifySub('KEYWORD', w);
    notified.value = true;
    ElMessage.success(`「${w}」相关应用上架后会通知你`);
  } catch (e) {
    handleMarketError(e, '订阅失败');
  } finally {
    notifying.value = false;
  }
}
</script>

<template>
  <div class="mzp" :class="{ 'mzp--compact': compact }">
    <!-- R1：只有开通「AI 生成系统 · 新建/修改/发布」的人才显示（管理员权限配置 → AI 应用权限） -->
    <Jdy2AiAppGate need="studio_edit">
    <div class="mzp__item">
      <span class="mzp__icon mzp__icon--ai"><ElIcon><MagicStick /></ElIcon></span>
      <div class="mzp__body">
        <b>让 AI 生成</b>
        <p>描述一下你要管的事，AI 几分钟搭出一套系统，搭完还能自己改</p>
      </div>
      <ElButton type="primary" :loading="aiLoading" @click="toAi">{{ keyword.trim() ? `用 AI 生成「${keyword.trim()}」` : '去 AI 生成' }}</ElButton>
    </div>
    </Jdy2AiAppGate>
    <div class="mzp__item">
      <span class="mzp__icon mzp__icon--svc"><ElIcon><Service /></ElIcon></span>
      <div class="mzp__body">
        <b>找服务商定制</b>
        <p>说清需求，让认证服务商报价；可按里程碑付款、验收后结算</p>
      </div>
      <div class="mzp__btns">
        <ElButton @click="toPartner">服务商名录</ElButton>
      </div>
    </div>
    <div class="mzp__item">
      <span class="mzp__icon mzp__icon--bell"><ElIcon><Bell /></ElIcon></span>
      <div class="mzp__body">
        <b>上架了通知我</b>
        <p>有相关应用上架时发站内信给你</p>
      </div>
      <div class="mzp__btns">
        <ElInput v-if="!keyword.trim()" v-model="notifyWord" placeholder="关键词" class="mzp__word" maxlength="40" />
        <ElButton :loading="notifying" :disabled="notified" @click="notify">{{ notified ? '已订阅' : '通知我' }}</ElButton>
      </div>
    </div>
  </div>
</template>

<style scoped lang="scss">
.mzp {
  display: grid;
  grid-template-columns: repeat(auto-fit, minmax(280px, 1fr));
  gap: 12px;

  &__item {
    display: flex;
    flex-direction: column;
    gap: 10px;
    padding: 16px;
    border-radius: 12px;
    border: 1px solid var(--el-border-color-lighter);
    background: var(--el-fill-color-blank);
  }

  &__icon {
    display: grid;
    place-items: center;
    width: 36px;
    height: 36px;
    border-radius: 10px;
    font-size: 18px;
    color: #fff;

    &--ai {
      background: linear-gradient(135deg, #6366f1, #a855f7);
    }

    &--svc {
      background: linear-gradient(135deg, #0ea5e9, #22c55e);
    }

    &--bell {
      background: linear-gradient(135deg, #f59e0b, #ef4444);
    }
  }

  &__body {
    flex: 1;

    b {
      font-size: 14px;
    }

    p {
      margin: 4px 0 0;
      font-size: 12px;
      line-height: 1.6;
      color: var(--el-text-color-secondary);
    }
  }

  &__btns {
    display: flex;
    flex-wrap: wrap;
    gap: 8px;

    .el-button + .el-button {
      margin-left: 0;
    }
  }

  &__word {
    width: 140px;
  }

  &--compact &__item {
    padding: 12px;
  }
}
</style>
