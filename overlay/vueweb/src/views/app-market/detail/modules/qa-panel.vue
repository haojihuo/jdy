<script setup lang="ts">
import { onMounted, ref } from 'vue';
import { ElButton, ElEmpty, ElInput, ElMessage, ElSkeleton, ElTag } from 'element-plus';
import { answerMarketQuestion, askMarketQuestion, fetchMarketQa } from '@/service/api/market';
import { handleMarketError } from '@/components/market/use-market-error';
import { formatDate } from '@/components/market/market-utils';

/** 问答（M1 §5.7，开关 qa）：买前提问，服务商和买过的企业都能回答；服务商的回答标「服务商」 */
defineOptions({ name: 'MarketQaPanel' });

const props = defineProps<{ code: string }>();

const loading = ref(false);
const items = ref<Api.Market.Question[]>([]);
const ask = ref('');
const asking = ref(false);
const answering = ref<number | null>(null);
const answer = ref('');

async function load() {
  loading.value = true;
  try {
    items.value = (await fetchMarketQa(props.code, { per_page: 50 })).items;
  } catch {
    items.value = [];
  } finally {
    loading.value = false;
  }
}

onMounted(load);

async function submitAsk() {
  const t = ask.value.trim();
  if (t.length < 5) {
    ElMessage.warning('问题至少 5 个字');
    return;
  }
  asking.value = true;
  try {
    await askMarketQuestion(props.code, t);
    ask.value = '';
    ElMessage.success('问题已提交，有人回答会通知你');
    load();
  } catch (e) {
    handleMarketError(e, '提交失败');
  } finally {
    asking.value = false;
  }
}

async function submitAnswer(q: Api.Market.Question) {
  const t = answer.value.trim();
  if (!t) return;
  try {
    await answerMarketQuestion(q.id, t);
    answer.value = '';
    answering.value = null;
    load();
  } catch (e) {
    handleMarketError(e, '提交失败');
  }
}
</script>

<template>
  <div class="mqa">
    <div class="mqa__ask">
      <ElInput v-model="ask" placeholder="装之前想确认什么？比如「能不能对接我们现有的设备台账」" maxlength="300" @keyup.enter="submitAsk" />
      <ElButton type="primary" :loading="asking" @click="submitAsk">提问</ElButton>
    </div>
    <ElSkeleton v-if="loading" :rows="3" animated />
    <ElEmpty v-else-if="!items.length" description="还没有人提问" :image-size="60" />
    <div v-for="q in items" v-else :key="q.id" class="mqa__item">
      <p class="mqa__q"><span class="mqa__badge">问</span>{{ q.question }} <small class="mk-muted">{{ formatDate(q.created_at) }}</small></p>
      <p v-for="a in q.answers" :key="a.id" class="mqa__a">
        <span class="mqa__badge mqa__badge--a">答</span>
        <ElTag v-if="a.by_owner" size="small" type="success" effect="plain" class="mr-4px">服务商</ElTag>
        {{ a.content }}
      </p>
      <p v-if="!q.answers.length" class="mk-muted mqa__a">暂无回答</p>
      <div v-if="answering === q.id" class="mqa__ask mqa__answer">
        <ElInput v-model="answer" size="small" placeholder="写下你的回答" maxlength="500" />
        <ElButton size="small" type="primary" @click="submitAnswer(q)">回答</ElButton>
        <ElButton size="small" @click="answering = null">取消</ElButton>
      </div>
      <ElButton v-else-if="q.can_answer" link size="small" type="primary" @click="answering = q.id">我来回答</ElButton>
    </div>
  </div>
</template>

<style scoped lang="scss">
@use '@/components/market/market-page.scss' as *;

.mqa {
  &__ask {
    display: flex;
    gap: 8px;
    margin-bottom: 12px;
  }

  &__answer {
    margin: 6px 0 0 28px;
  }

  &__item {
    padding: 10px 0;
    border-bottom: 1px solid var(--el-border-color-extra-light);
  }

  &__q,
  &__a {
    display: flex;
    align-items: center;
    gap: 6px;
    margin: 4px 0;
    font-size: 13px;
  }

  &__q {
    font-weight: 600;
  }

  &__badge {
    display: inline-grid;
    place-items: center;
    width: 20px;
    height: 20px;
    border-radius: 4px;
    font-size: 12px;
    color: #fff;
    background: var(--el-color-warning);

    &--a {
      background: var(--el-color-success);
    }
  }
}
</style>
