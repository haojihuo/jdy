<script setup lang="ts">
import { onMounted, reactive, ref } from 'vue';
import { ElButton, ElDialog, ElEmpty, ElForm, ElFormItem, ElInput, ElMessage, ElPagination, ElRate, ElSkeleton, ElTag } from 'element-plus';
import { appendMarketReview, createMarketReview, fetchMarketReviews, markReviewUseful } from '@/service/api/market';
import { handleMarketError } from '@/components/market/use-market-error';
import { formatDate } from '@/components/market/market-utils';

/**
 * 评价（M1 §5.7）：只有买过并用满 7 天的企业能评（后端判 can_review）；企业名脱敏、显示使用时长和行业；
 * 星级 ≥ 3 条才出总分；服务商回复、追评、「有用」。
 */
defineOptions({ name: 'MarketReviewsPanel' });

const props = defineProps<{ code: string; owned: boolean }>();

const DIMS: Record<string, string> = { fit: '贴合业务', ease: '好上手', service: '服务响应' };

const loading = ref(false);
const list = ref<Api.Market.ReviewList | null>(null);
const page = ref(1);
const sort = ref<'newest' | 'useful'>('newest');

async function load() {
  loading.value = true;
  try {
    list.value = await fetchMarketReviews(props.code, { page: page.value, per_page: 10, sort: sort.value });
  } catch {
    list.value = null;
  } finally {
    loading.value = false;
  }
}

onMounted(load);

// —— 写评价 ——
const writeOpen = ref(false);
const saving = ref(false);
const form = reactive({ rating: 5, dims: { fit: 5, ease: 5, service: 5 } as Record<string, number>, content: '' });

async function submit() {
  if (form.content.trim().length < 10) {
    ElMessage.warning('多写几句，至少 10 个字，帮其他企业判断');
    return;
  }
  saving.value = true;
  try {
    await createMarketReview({ product_code: props.code, rating: form.rating, dims: form.dims, content: form.content.trim() });
    ElMessage.success('评价已提交，审核通过后展示');
    writeOpen.value = false;
    load();
  } catch (e) {
    handleMarketError(e, '提交失败');
  } finally {
    saving.value = false;
  }
}

async function useful(r: Api.Market.Review) {
  try {
    await markReviewUseful(r.id);
    r.useful_count = (r.useful_count ?? 0) + 1;
    r.useful_marked = true;
  } catch (e) {
    handleMarketError(e, '操作失败');
  }
}

const appendFor = ref<Api.Market.Review | null>(null);
const appendText = ref('');

async function saveAppend() {
  if (!appendFor.value || !appendText.value.trim()) return;
  try {
    await appendMarketReview(appendFor.value.id, appendText.value.trim());
    ElMessage.success('追评已提交');
    appendFor.value = null;
    appendText.value = '';
    load();
  } catch (e) {
    handleMarketError(e, '提交失败');
  }
}

function onPage(p: number) {
  page.value = p;
  load();
}

function changeSort(s: 'newest' | 'useful') {
  sort.value = s;
  page.value = 1;
  load();
}
</script>

<template>
  <div class="mrp">
    <div class="mrp__head">
      <div v-if="list?.summary && list.summary.count >= 3 && list.summary.rating" class="mrp__score">
        <b>{{ list.summary.rating.toFixed(1) }}</b>
        <ElRate :model-value="list.summary.rating" disabled size="small" />
        <span class="mk-muted">{{ list.summary.count }} 条评价</span>
        <span v-for="(v, k) in list.summary.dims ?? {}" :key="k" class="mrp__dim">{{ DIMS[k] ?? k }} {{ Number(v).toFixed(1) }}</span>
      </div>
      <span v-else class="mk-muted">评价不足 3 条，暂不显示总分</span>
      <span class="mrp__spacer" />
      <ElButton link :type="sort === 'newest' ? 'primary' : 'default'" size="small" @click="changeSort('newest')">最新</ElButton>
      <ElButton link :type="sort === 'useful' ? 'primary' : 'default'" size="small" @click="changeSort('useful')">最有用</ElButton>
      <ElButton v-if="list?.can_review" type="primary" size="small" @click="writeOpen = true">写评价</ElButton>
      <span v-else-if="owned" class="mk-muted">用满 7 天后可以评价</span>
    </div>

    <ElSkeleton v-if="loading" :rows="4" animated />
    <ElEmpty v-else-if="!list?.items.length" description="还没有评价" :image-size="60" />
    <div v-else class="mrp__list">
      <article v-for="r in list.items" :key="r.id" class="mrp__item">
        <header>
          <ElRate :model-value="r.rating" disabled size="small" />
          <b>{{ r.company_label || '某企业' }}</b>
          <ElTag v-if="r.industry" size="small" effect="plain">{{ r.industry }}</ElTag>
          <span v-if="r.used_days" class="mk-muted">已用 {{ r.used_days }} 天</span>
          <span class="mrp__spacer" />
          <span class="mk-muted">{{ formatDate(r.created_at) }}</span>
        </header>
        <p class="mrp__content">{{ r.content }}</p>
        <div v-if="r.images?.length" class="mrp__imgs">
          <img v-for="(u, i) in r.images" :key="i" :src="u" alt="" />
        </div>
        <p v-if="r.append" class="mrp__append"><b>追评：</b>{{ r.append }}</p>
        <p v-if="r.reply" class="mrp__reply"><b>服务商回复：</b>{{ r.reply }}</p>
        <footer>
          <ElButton link size="small" :disabled="Boolean(r.useful_marked)" @click="useful(r)">有用 {{ r.useful_count ?? 0 }}</ElButton>
          <ElButton v-if="r.mine && !r.append" link size="small" type="primary" @click="appendFor = r">追评</ElButton>
        </footer>
      </article>
      <div class="mk-pager">
        <ElPagination
          v-if="list.total > 10"
          layout="prev, pager, next"
          :total="list.total"
          :page-size="10"
          :current-page="page"
          @current-change="onPage"
        />
      </div>
    </div>

    <ElDialog v-model="writeOpen" title="写评价" width="520px" append-to-body>
      <ElForm label-width="80px">
        <ElFormItem label="总体">
          <ElRate v-model="form.rating" />
        </ElFormItem>
        <ElFormItem v-for="(label, k) in DIMS" :key="k" :label="label">
          <ElRate v-model="form.dims[k]" />
        </ElFormItem>
        <ElFormItem label="说说体验">
          <ElInput v-model="form.content" type="textarea" :rows="5" maxlength="1000" show-word-limit placeholder="用在什么场景、好用在哪、哪里还不够" />
        </ElFormItem>
      </ElForm>
      <p class="mk-muted">企业名会脱敏展示；评价不能删除，可以追评一次。</p>
      <template #footer>
        <ElButton @click="writeOpen = false">取消</ElButton>
        <ElButton type="primary" :loading="saving" @click="submit">提交</ElButton>
      </template>
    </ElDialog>

    <ElDialog :model-value="Boolean(appendFor)" title="追评" width="480px" append-to-body @close="appendFor = null">
      <ElInput v-model="appendText" type="textarea" :rows="4" maxlength="500" show-word-limit />
      <template #footer>
        <ElButton @click="appendFor = null">取消</ElButton>
        <ElButton type="primary" @click="saveAppend">提交</ElButton>
      </template>
    </ElDialog>
  </div>
</template>

<style scoped lang="scss">
@use '@/components/market/market-page.scss' as *;

.mrp {
  &__head {
    display: flex;
    flex-wrap: wrap;
    align-items: center;
    gap: 8px;
    margin-bottom: 12px;
  }

  &__score {
    display: flex;
    flex-wrap: wrap;
    align-items: center;
    gap: 8px;

    b {
      font-size: 24px;
      color: var(--el-color-warning);
    }
  }

  &__dim {
    padding: 2px 8px;
    border-radius: 10px;
    font-size: 12px;
    background: var(--el-fill-color-light);
  }

  &__spacer {
    flex: 1;
  }

  &__item {
    padding: 12px 0;
    border-bottom: 1px solid var(--el-border-color-extra-light);

    header,
    footer {
      display: flex;
      flex-wrap: wrap;
      align-items: center;
      gap: 8px;
      font-size: 13px;
    }
  }

  &__content {
    margin: 8px 0;
    font-size: 14px;
    line-height: 1.7;
    white-space: pre-wrap;
  }

  &__imgs {
    display: flex;
    gap: 6px;

    img {
      width: 72px;
      height: 72px;
      border-radius: 6px;
      object-fit: cover;
    }
  }

  &__append,
  &__reply {
    margin: 6px 0;
    padding: 8px 10px;
    border-radius: 6px;
    font-size: 13px;
    background: var(--el-fill-color-lighter);
  }

  &__reply {
    background: var(--el-color-primary-light-9);
  }
}
</style>
