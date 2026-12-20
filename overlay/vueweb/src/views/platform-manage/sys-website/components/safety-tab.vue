<script setup lang="ts">
import { computed, onMounted, ref } from 'vue';
import {
  ElAlert,
  ElButton,
  ElCard,
  ElInput,
  ElMessage,
  ElMessageBox,
  ElOption,
  ElRadioButton,
  ElRadioGroup,
  ElSelect,
  ElSwitch,
  ElTable,
  ElTableColumn,
  ElTag,
} from 'element-plus';
import {
  type SafetyDomain,
  type SafetyHit,
  type SafetyReview,
  type SafetyWord,
  addSafetyDomain,
  addSafetyWords,
  approveSafetyReview,
  checkSafetyText,
  deleteSafetyDomain,
  deleteSafetyWord,
  fetchSafetyDomains,
  fetchSafetyReviews,
  fetchSafetyWords,
  rejectSafetyReview,
  updateSafetyWord,
  websiteAdminErrorMessage,
} from '@/service/api/website-admin';
import { hitKindText, hitLevelText, normalizeDomain, splitWords } from './website-admin-view';

/**
 * 内容安全（契约 28 S5）：客户发布前 site-service 自动做敏感词与外链检查；命中 → 站点「待审核」不上线，转这里人工审核。
 * 通过 = 按原版本继续发布；驳回必须写原因（客户在官网后台能看到）。词库与外链规则平台可维护（L2）。
 */
const view = ref<'pending' | 'history'>('pending');
const reviews = ref<SafetyReview[]>([]);
const pendingCount = ref(0);
const loading = ref(false);
const error = ref('');

async function loadReviews() {
  loading.value = true;
  error.value = '';
  try {
    const r = await fetchSafetyReviews(view.value);
    reviews.value = r.items;
    pendingCount.value = r.pending_count;
  } catch (e) {
    error.value = websiteAdminErrorMessage(e, '加载失败');
  } finally {
    loading.value = false;
  }
}

async function approve(r: SafetyReview) {
  const v = await ElMessageBox.prompt('通过后将按客户提交的版本继续发布上线。可以写一句备注：', `通过审核 #${r.id}`, {
    inputType: 'textarea',
    inputValidator: (s: string) => (!s || s.length <= 500 ? true : '最多 500 字'),
  }).catch(() => null);
  if (!v) return;
  try {
    const out = await approveSafetyReview(r.id, v.value?.trim() || undefined);
    ElMessage.success(out.publish_result ? `已通过：${out.publish_result}` : '已通过');
    await loadReviews();
  } catch (e) {
    ElMessage.error(websiteAdminErrorMessage(e));
  }
}

async function reject(r: SafetyReview) {
  const v = await ElMessageBox.prompt('驳回后站点不会上线，客户在官网后台能看到驳回原因：', `驳回 #${r.id}`, {
    inputType: 'textarea',
    inputValidator: (s: string) => (s && s.trim().length >= 2 && s.length <= 500 ? true : '驳回原因必填（2–500 字）'),
  }).catch(() => null);
  if (!v) return;
  try {
    await rejectSafetyReview(r.id, v.value.trim());
    ElMessage.success('已驳回');
    await loadReviews();
  } catch (e) {
    ElMessage.error(websiteAdminErrorMessage(e));
  }
}

function hitsBrief(hits: SafetyHit[]): string {
  return hits
    .slice(0, 5)
    .map((h) => `${hitKindText(h.kind)}「${h.value}」`)
    .join('、');
}

// ------------------------------------------------------------------ 词库
const words = ref<SafetyWord[]>([]);
const wordQ = ref('');
const wordLevel = ref('');
const newWords = ref('');
const newLevel = ref<'block' | 'review'>('review');
const newCategory = ref('');
const newWordList = computed(() => splitWords(newWords.value));

async function loadWords() {
  try {
    words.value = (await fetchSafetyWords({ q: wordQ.value.trim() || undefined, level: wordLevel.value || undefined })).items;
  } catch (e) {
    ElMessage.error(websiteAdminErrorMessage(e, '词库加载失败'));
  }
}

async function addWords() {
  if (!newWordList.value.length) return;
  try {
    const r = await addSafetyWords({ words: newWordList.value.join('\n'), level: newLevel.value, category: newCategory.value.trim() || undefined });
    ElMessage.success(`已添加 ${r.added} 个${r.skipped ? `，跳过已存在 ${r.skipped} 个` : ''}`);
    newWords.value = '';
    await loadWords();
  } catch (e) {
    ElMessage.error(websiteAdminErrorMessage(e));
  }
}

async function toggleWord(w: SafetyWord, enabled: boolean) {
  try {
    await updateSafetyWord(w.id, { enabled });
    w.enabled = enabled;
  } catch (e) {
    ElMessage.error(websiteAdminErrorMessage(e));
  }
}

async function setWordLevel(w: SafetyWord, level: 'block' | 'review') {
  try {
    await updateSafetyWord(w.id, { level });
    w.level = level;
  } catch (e) {
    ElMessage.error(websiteAdminErrorMessage(e));
  }
}

async function removeWord(w: SafetyWord) {
  const ok = await ElMessageBox.confirm(`删除敏感词「${w.word}」？`, '删除', { type: 'warning' }).catch(() => null);
  if (!ok) return;
  try {
    await deleteSafetyWord(w.id);
    await loadWords();
  } catch (e) {
    ElMessage.error(websiteAdminErrorMessage(e));
  }
}

// ------------------------------------------------------------------ 外链规则
const domains = ref<SafetyDomain[]>([]);
const domainMode = ref('');
const newDomain = ref('');
const newDomainKind = ref<'allow' | 'deny'>('allow');
const newDomainOk = computed(() => normalizeDomain(newDomain.value));

async function loadDomains() {
  try {
    const r = await fetchSafetyDomains();
    domains.value = r.items;
    domainMode.value = r.mode;
  } catch (e) {
    ElMessage.error(websiteAdminErrorMessage(e, '外链规则加载失败'));
  }
}

async function addDomain() {
  if (!newDomainOk.value) return;
  try {
    await addSafetyDomain({ domain: newDomainOk.value, kind: newDomainKind.value });
    newDomain.value = '';
    await loadDomains();
  } catch (e) {
    ElMessage.error(websiteAdminErrorMessage(e));
  }
}

async function removeDomain(d: SafetyDomain) {
  try {
    await deleteSafetyDomain(d.id);
    await loadDomains();
  } catch (e) {
    ElMessage.error(websiteAdminErrorMessage(e));
  }
}

// ------------------------------------------------------------------ 试一试
const tryText = ref('');
const tryResult = ref<{ hits: SafetyHit[]; verdict: string } | null>(null);
async function runCheck() {
  try {
    tryResult.value = await checkSafetyText(tryText.value);
  } catch (e) {
    ElMessage.error(websiteAdminErrorMessage(e));
  }
}

onMounted(() => {
  loadReviews();
  loadWords();
  loadDomains();
});
</script>

<template>
  <div>
    <ElAlert v-if="error" :title="error" type="error" show-icon :closable="false" class="mb-3" />
    <ElCard shadow="never" class="mb-3">
      <template #header>
        <div class="flex items-center gap-2">
          <span class="font-600">发布审核</span>
          <ElTag v-if="pendingCount" size="small" type="warning">待审 {{ pendingCount }}</ElTag>
          <span class="flex-1" />
          <ElRadioGroup v-model="view" size="small" @change="loadReviews">
            <ElRadioButton value="pending">待审核</ElRadioButton>
            <ElRadioButton value="history">处理记录</ElRadioButton>
          </ElRadioGroup>
        </div>
      </template>
      <ElTable v-loading="loading" :data="reviews" size="small" :empty-text="view === 'pending' ? '没有待审核的发布' : '还没有处理记录'">
        <ElTableColumn label="#" prop="id" width="70" />
        <ElTableColumn label="企业" min-width="160">
          <template #default="{ row }">{{ row.company_name || `企业 #${row.company_id}` }}（站点 #{{ row.site_id }}）</template>
        </ElTableColumn>
        <ElTableColumn label="命中" min-width="260">
          <template #default="{ row }">
            <div class="text-12px">{{ row.hit_count }} 处：{{ hitsBrief(row.hits) }}</div>
            <div v-for="(h, i) in row.hits.slice(0, 3)" :key="i" class="text-12px text-gray-400">{{ h.where }}：…{{ h.excerpt }}…</div>
          </template>
        </ElTableColumn>
        <ElTableColumn label="提交时间" prop="submitted_at" width="160" />
        <ElTableColumn v-if="view === 'history'" label="结果" min-width="180">
          <template #default="{ row }">
            <ElTag size="small" :type="row.status === 'approved' ? 'success' : row.status === 'rejected' ? 'danger' : 'info'">{{ row.status }}</ElTag>
            <div class="text-12px text-gray-400">{{ row.reason || row.note || '' }} {{ row.reviewed_by_name ? `· ${row.reviewed_by_name}` : '' }}</div>
          </template>
        </ElTableColumn>
        <ElTableColumn v-if="view === 'pending'" label="" width="130" align="right">
          <template #default="{ row }">
            <ElButton size="small" link type="success" @click="approve(row)">通过</ElButton>
            <ElButton size="small" link type="danger" @click="reject(row)">驳回</ElButton>
          </template>
        </ElTableColumn>
      </ElTable>
    </ElCard>

    <div class="grid grid-cols-1 gap-3 lg:grid-cols-2">
      <ElCard shadow="never">
        <template #header>
          <div class="flex items-center gap-2">
            <span class="font-600">敏感词库</span>
            <span class="flex-1" />
            <ElSelect v-model="wordLevel" size="small" class="w-28" @change="loadWords">
              <ElOption label="全部级别" value="" />
              <ElOption label="禁止" value="block" />
              <ElOption label="需人工审核" value="review" />
            </ElSelect>
            <ElInput v-model="wordQ" size="small" class="w-36" placeholder="搜索" clearable @keyup.enter="loadWords" @clear="loadWords" />
          </div>
        </template>
        <div class="mb-2 flex flex-wrap items-start gap-2">
          <ElInput v-model="newWords" type="textarea" :rows="2" class="flex-1" placeholder="一行一个，或用逗号 / 顿号分隔（每个 ≤ 50 字）" />
          <div class="flex flex-col gap-1">
            <ElSelect v-model="newLevel" size="small" class="w-28">
              <ElOption label="需人工审核" value="review" />
              <ElOption label="禁止" value="block" />
            </ElSelect>
            <ElInput v-model="newCategory" size="small" class="w-28" placeholder="分类（可选）" />
            <ElButton size="small" type="primary" :disabled="!newWordList.length" @click="addWords">添加 {{ newWordList.length || '' }}</ElButton>
          </div>
        </div>
        <ElTable :data="words" size="small" max-height="360" empty-text="词库为空（为空时只做外链检查）">
          <ElTableColumn label="词" prop="word" min-width="120" />
          <ElTableColumn label="分类" prop="category" width="90" />
          <ElTableColumn label="级别" width="130">
            <template #default="{ row }">
              <ElSelect :model-value="row.level" size="small" @change="(v: 'block' | 'review') => setWordLevel(row, v)">
                <ElOption label="需人工审核" value="review" />
                <ElOption label="禁止" value="block" />
              </ElSelect>
            </template>
          </ElTableColumn>
          <ElTableColumn label="启用" width="70">
            <template #default="{ row }">
              <ElSwitch :model-value="row.enabled" size="small" @change="(v: string | number | boolean) => toggleWord(row, Boolean(v))" />
            </template>
          </ElTableColumn>
          <ElTableColumn label="" width="60" align="right">
            <template #default="{ row }">
              <ElButton size="small" link type="danger" @click="removeWord(row)">删除</ElButton>
            </template>
          </ElTableColumn>
        </ElTable>
      </ElCard>

      <div class="flex flex-col gap-3">
        <ElCard shadow="never">
          <template #header>
            <div class="flex items-center gap-2">
              <span class="font-600">外链规则</span>
              <span class="text-12px text-gray-500">{{ domainMode }}</span>
            </div>
          </template>
          <div class="mb-2 flex items-center gap-2">
            <ElInput v-model="newDomain" size="small" class="flex-1" placeholder="域名，例如 beian.miit.gov.cn（含子域名）" />
            <ElSelect v-model="newDomainKind" size="small" class="w-28">
              <ElOption label="放行" value="allow" />
              <ElOption label="禁止" value="deny" />
            </ElSelect>
            <ElButton size="small" type="primary" :disabled="!newDomainOk" @click="addDomain">添加</ElButton>
          </div>
          <ElTable :data="domains" size="small" max-height="240" empty-text="没有规则">
            <ElTableColumn label="域名" prop="domain" />
            <ElTableColumn label="规则" width="80">
              <template #default="{ row }">
                <ElTag size="small" :type="row.kind === 'allow' ? 'success' : 'danger'">{{ row.kind === 'allow' ? '放行' : '禁止' }}</ElTag>
              </template>
            </ElTableColumn>
            <ElTableColumn label="" width="60" align="right">
              <template #default="{ row }">
                <ElButton size="small" link type="danger" @click="removeDomain(row)">删除</ElButton>
              </template>
            </ElTableColumn>
          </ElTable>
        </ElCard>

        <ElCard shadow="never">
          <template #header><span class="font-600">试一试</span></template>
          <ElInput v-model="tryText" type="textarea" :rows="3" placeholder="粘贴一段文字或链接，看会命中什么" />
          <div class="mt-2 flex items-center gap-2">
            <ElButton size="small" :disabled="!tryText.trim()" @click="runCheck">检查</ElButton>
            <span v-if="tryResult" class="text-12px">
              结论：{{ tryResult.verdict === 'pass' ? '通过' : tryResult.verdict === 'block' ? '禁止' : '需人工审核' }}；
              {{ tryResult.hits.map((h) => `${hitKindText(h.kind)}「${h.value}」(${hitLevelText(h.level)})`).join('、') || '无命中' }}
            </span>
          </div>
        </ElCard>
      </div>
    </div>
  </div>
</template>
