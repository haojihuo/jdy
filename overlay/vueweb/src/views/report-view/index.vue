<script setup lang="ts">
import { computed, onMounted, reactive, ref } from 'vue';
import { useRoute } from 'vue-router';
import { ElButton, ElEmpty, ElIcon, ElInput, ElMessage, ElRadio, ElRadioGroup } from 'element-plus';
import { Loading } from '@element-plus/icons-vue';
import type { AuthCompanyItem } from '@/service/api/auth';
import { fetchAuthCompanies, fetchAuthLogin } from '@/service/api/auth';
import type { AiInsightReport } from '@/service/api/ai-insight';
import { fetchInsightReport } from '@/service/api/ai-insight';
import { useAuthStore } from '@/store/modules/auth';
import { localStg } from '@/utils/storage';

/**
 * 手机端报告页：报告 Word 页脚右下角的二维码指向这里（/report-view?id=<报告id>）。
 *
 * - 常量路由（免登录可达），页面内自带登录：上游登录页登录成功后固定进工作台、不回跳，手机上扫码进来会迷路。
 *   这里复用同一套接口（/auth/companies → /auth/login → authStore.loginByToken），登录后留在本页直接拉报告。
 * - 报告正文用的是报告管理里「预览」同一份结构（structure），按手机宽度排版；表格横向可滚动。
 * - 权限沿用服务端：报告按企业隔离，别的企业的账号看不到（404）。
 */

defineOptions({ name: 'ReportView' });

const route = useRoute();
const authStore = useAuthStore();

const reportId = computed(() => {
  const raw = route.query.id;
  const n = Number(Array.isArray(raw) ? raw[0] : raw);
  return Number.isInteger(n) && n > 0 ? n : 0;
});

type Stage = 'checking' | 'login' | 'loading' | 'ready' | 'error';
const stage = ref<Stage>('checking');
const error = ref('');
const report = ref<AiInsightReport | null>(null);

// ---------- 登录 ----------
const form = reactive({ account: '', password: '' });
const companies = ref<AuthCompanyItem[]>([]);
const companyId = ref<number | undefined>(undefined);
const loginStep = ref<'credentials' | 'company'>('credentials');
const loginLoading = ref(false);

function errorMessage(e: unknown, fallback: string): string {
  const err = e as {
    response?: { status?: number; data?: { message?: string; errors?: Record<string, string[]> } };
    message?: string;
  };
  const data = err?.response?.data;
  if (data?.errors) {
    const first = Object.values(data.errors).flat()[0];
    if (first) return first;
  }
  return data?.message || err?.message || fallback;
}

async function submitCredentials() {
  if (!form.account.trim() || !form.password) {
    ElMessage.warning('请输入账号和密码');
    return;
  }
  loginLoading.value = true;
  try {
    const result = await fetchAuthCompanies(form.account, form.password);
    const list = result.companies ?? [];
    if (!list.length) {
      ElMessage.error(
        result.suspended_companies?.length ? '所属企业已停用，无法查看' : '该账号没有可登录的企业',
      );
      return;
    }
    companies.value = list;
    companyId.value = list[0]?.company_id;
    if (list.length === 1) {
      await loginWithCompany();
      return;
    }
    loginStep.value = 'company';
  } catch (e) {
    ElMessage.error(errorMessage(e, '登录失败'));
  } finally {
    loginLoading.value = false;
  }
}

async function loginWithCompany() {
  if (companyId.value === undefined) {
    ElMessage.warning('请选择企业');
    return;
  }
  loginLoading.value = true;
  try {
    const result = await fetchAuthLogin(form.account, form.password, companyId.value);
    const ok = await authStore.loginByToken(
      { token: result.token, refreshToken: '' },
      { userName: form.account, userId: String(result.user_id), companyId: result.company_id },
    );
    if (!ok) {
      ElMessage.error('登录失败，请重试');
      return;
    }
    form.password = '';
    await load();
  } catch (e) {
    ElMessage.error(errorMessage(e, '登录失败'));
  } finally {
    loginLoading.value = false;
  }
}

function backToCredentials() {
  loginStep.value = 'credentials';
  companies.value = [];
  companyId.value = undefined;
}

// ---------- 报告 ----------
async function load() {
  if (!reportId.value) {
    error.value = '链接不完整：缺少报告编号';
    stage.value = 'error';
    return;
  }
  if (!localStg.get('token')) {
    stage.value = 'login';
    return;
  }
  stage.value = 'loading';
  error.value = '';
  try {
    report.value = await fetchInsightReport(reportId.value);
    stage.value = 'ready';
  } catch (e) {
    const status = (e as { response?: { status?: number } })?.response?.status;
    if (status === 401) {
      // 登录态过期：清掉本地 token，回到登录
      localStg.remove('token');
      stage.value = 'login';
      return;
    }
    error.value =
      status === 404 ? '报告不存在，或当前账号所在企业无权查看' : errorMessage(e, '加载失败');
    stage.value = 'error';
  }
}

function switchAccount() {
  localStg.remove('token');
  report.value = null;
  backToCredentials();
  stage.value = 'login';
}

function fmtTime(iso: string | null | undefined): string {
  if (!iso) return '';
  const d = new Date(iso);
  if (Number.isNaN(d.getTime())) return iso;
  const p = (n: number) => String(n).padStart(2, '0');
  return `${d.getFullYear()}-${p(d.getMonth() + 1)}-${p(d.getDate())} ${p(d.getHours())}:${p(d.getMinutes())}`;
}

onMounted(load);
</script>

<template>
  <div class="report-view">
    <header class="report-view__bar">
      <span class="report-view__brand">数据报告</span>
      <ElButton
        v-if="stage === 'ready' || stage === 'error'"
        text
        size="small"
        @click="switchAccount"
      >
        切换账号
      </ElButton>
    </header>

    <!-- 登录 -->
    <section v-if="stage === 'login'" class="report-view__card">
      <h2 class="report-view__card-title">请先登录</h2>
      <p class="report-view__card-sub">登录后即可在手机上查看这份报告</p>

      <template v-if="loginStep === 'credentials'">
        <ElInput
          v-model="form.account"
          size="large"
          placeholder="手机号 / 账号"
          autocomplete="username"
          inputmode="tel"
          class="mb-12px"
        />
        <ElInput
          v-model="form.password"
          size="large"
          type="password"
          show-password
          placeholder="密码"
          autocomplete="current-password"
          class="mb-16px"
          @keyup.enter="submitCredentials"
        />
        <ElButton
          type="primary"
          size="large"
          class="w-full"
          :loading="loginLoading"
          @click="submitCredentials"
        >
          登录
        </ElButton>
      </template>

      <template v-else>
        <p class="report-view__hint">该账号在多个企业，请选择要查看的企业：</p>
        <ElRadioGroup v-model="companyId" class="report-view__companies">
          <ElRadio
            v-for="c in companies"
            :key="c.company_id"
            :value="c.company_id"
            size="large"
            border
          >
            {{ c.company_name || `企业 #${c.company_id}` }}
          </ElRadio>
        </ElRadioGroup>
        <ElButton
          type="primary"
          size="large"
          class="w-full mt-16px"
          :loading="loginLoading"
          @click="loginWithCompany"
        >
          进入
        </ElButton>
        <ElButton text size="small" class="w-full mt-8px" @click="backToCredentials">
          返回重新输入
        </ElButton>
      </template>
    </section>

    <!-- 加载中 -->
    <div v-else-if="stage === 'checking' || stage === 'loading'" class="report-view__state">
      <ElIcon class="is-loading" :size="22"><Loading /></ElIcon>
      正在加载报告…
    </div>

    <!-- 出错 -->
    <div v-else-if="stage === 'error'" class="report-view__state">
      <ElEmpty :description="error">
        <ElButton @click="load">重试</ElButton>
      </ElEmpty>
    </div>

    <!-- 报告 -->
    <article v-else-if="report" class="report-view__doc">
      <template v-if="report.status === 'done' && report.structure">
        <h1 class="report-view__title">{{ report.structure.title || report.title }}</h1>
        <p class="report-view__meta">
          <span v-if="report.structure.meta?.system">{{ report.structure.meta.system }} · </span>
          <span>{{ fmtTime(report.finished_at) }}</span>
          <span v-if="report.structure.meta?.scope"> · {{ report.structure.meta.scope }}</span>
        </p>
        <p v-if="report.structure.summary" class="report-view__summary">
          {{ report.structure.summary }}
        </p>

        <section
          v-for="(sec, i) in report.structure.sections"
          :key="i"
          class="report-view__section"
        >
          <h2>{{ sec.heading }}</h2>
          <p class="report-view__body">{{ sec.body }}</p>
          <div v-if="sec.table?.columns?.length" class="report-view__table-wrap">
            <table class="report-view__table">
              <thead>
                <tr>
                  <th v-for="(c, ci) in sec.table.columns" :key="ci">{{ c }}</th>
                </tr>
              </thead>
              <tbody>
                <tr v-for="(row, ri) in sec.table.rows" :key="ri">
                  <td v-for="(c, ci) in sec.table.columns" :key="ci">{{ row[ci] ?? '' }}</td>
                </tr>
              </tbody>
            </table>
          </div>
        </section>

        <section v-if="report.structure.conclusions?.length" class="report-view__section">
          <h2>结论</h2>
          <ul>
            <li v-for="(c, i) in report.structure.conclusions" :key="i">{{ c }}</li>
          </ul>
        </section>
        <section v-if="report.structure.suggestions?.length" class="report-view__section">
          <h2>建议</h2>
          <ul>
            <li v-for="(c, i) in report.structure.suggestions" :key="i">{{ c }}</li>
          </ul>
        </section>
        <section
          v-if="report.structure.caveats?.length"
          class="report-view__section report-view__section--muted"
        >
          <h2>口径说明</h2>
          <ul>
            <li v-for="(c, i) in report.structure.caveats" :key="i">{{ c }}</li>
          </ul>
        </section>
      </template>

      <div v-else-if="report.status === 'failed'" class="report-view__state">
        <ElEmpty :description="`报告生成失败：${report.error || '未知错误'}`" />
      </div>
      <div v-else class="report-view__state">
        <ElIcon class="is-loading" :size="22"><Loading /></ElIcon>
        报告正在生成，请稍后再扫码查看
        <ElButton size="small" class="mt-12px" @click="load">刷新</ElButton>
      </div>
    </article>
  </div>
</template>

<style scoped lang="scss">
.report-view {
  min-height: 100vh;
  background: var(--el-bg-color-page, #f5f6f8);
  color: var(--el-text-color-primary);
  -webkit-text-size-adjust: 100%;
}

.report-view__bar {
  position: sticky;
  top: 0;
  z-index: 1;
  display: flex;
  align-items: center;
  justify-content: space-between;
  height: 48px;
  padding: 0 16px;
  background: #fff;
  border-bottom: 1px solid var(--el-border-color-lighter);
}

.report-view__brand {
  font-size: 15px;
  font-weight: 600;
}

.report-view__card {
  max-width: 420px;
  margin: 32px auto 0;
  padding: 24px 20px;
  background: #fff;
  border-radius: 12px;
}

.report-view__card-title {
  margin: 0 0 4px;
  font-size: 20px;
  font-weight: 600;
}

.report-view__card-sub,
.report-view__hint {
  margin: 0 0 20px;
  font-size: 13px;
  color: var(--el-text-color-secondary);
}

.report-view__companies {
  display: flex;
  flex-direction: column;
  gap: 10px;
  width: 100%;

  :deep(.el-radio) {
    width: 100%;
    margin-right: 0;
  }
}

.report-view__state {
  display: flex;
  flex-direction: column;
  align-items: center;
  gap: 10px;
  padding: 64px 16px;
  font-size: 14px;
  color: var(--el-text-color-secondary);
}

.report-view__doc {
  max-width: 760px;
  margin: 0 auto;
  padding: 16px 16px 48px;
  background: #fff;

  @media (min-width: 760px) {
    margin-top: 16px;
    border-radius: 12px;
  }
}

.report-view__title {
  margin: 4px 0 6px;
  font-size: 20px;
  font-weight: 700;
  line-height: 1.4;
}

.report-view__meta {
  margin: 0 0 14px;
  font-size: 12px;
  color: var(--el-text-color-placeholder);
}

.report-view__summary {
  margin: 0 0 16px;
  padding: 10px 12px;
  border-left: 3px solid var(--el-color-primary);
  border-radius: 0 8px 8px 0;
  background: var(--el-color-primary-light-9);
  font-size: 14.5px;
  line-height: 1.7;
}

.report-view__section {
  margin-bottom: 18px;

  h2 {
    margin: 0 0 8px;
    font-size: 16px;
    font-weight: 600;
  }

  ul {
    margin: 0;
    padding-left: 20px;
    font-size: 14.5px;
    line-height: 1.8;
  }

  &--muted {
    color: var(--el-text-color-secondary);
  }
}

.report-view__body {
  margin: 0;
  font-size: 14.5px;
  line-height: 1.8;
  white-space: pre-wrap;
  word-break: break-word;
}

.report-view__table-wrap {
  margin-top: 10px;
  overflow-x: auto;
  -webkit-overflow-scrolling: touch;
}

.report-view__table {
  min-width: 100%;
  border-collapse: collapse;
  font-size: 13px;

  th,
  td {
    padding: 6px 10px;
    border: 1px solid var(--el-border-color-lighter);
    white-space: nowrap;
  }

  th {
    background: var(--el-fill-color-light);
    font-weight: 600;
  }
}
</style>
