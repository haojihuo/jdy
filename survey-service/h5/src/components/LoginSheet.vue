<script setup lang="ts">
import { reactive, ref } from 'vue';
import { ApiError, authCompanies, authLogin, type CompanyChoice } from '../api';

/**
 * 需登录问卷的页内登录（底部弹层）：账号密码 → 多企业时选企业 → 拿 token。
 * 不跳平台登录页（平台登录页登录后固定进工作台，手机扫码会迷路）。
 */
const props = defineProps<{ surveyTitle: string }>();
const emit = defineEmits<{ (e: 'done'): void }>();

const form = reactive({ username: '', password: '' });
const step = ref<'cred' | 'company'>('cred');
const companies = ref<CompanyChoice[]>([]);
const companyId = ref<number | null>(null);
const loading = ref(false);
const error = ref('');

async function submitCred() {
  error.value = '';
  if (!form.username.trim() || !form.password) {
    error.value = '请输入账号和密码';
    return;
  }
  loading.value = true;
  try {
    const r = await authCompanies(form.username.trim(), form.password);
    const list = r.companies ?? [];
    if (!list.length) {
      error.value = r.suspended_companies?.length ? '账号所属企业已停用' : '该账号未加入任何企业';
      return;
    }
    if (list.length === 1) {
      await doLogin(list[0].company_id);
      return;
    }
    companies.value = list;
    companyId.value = list[0].company_id;
    step.value = 'company';
  } catch (e) {
    error.value = e instanceof ApiError ? e.message : '登录失败';
  } finally {
    loading.value = false;
  }
}

async function doLogin(cid: number) {
  loading.value = true;
  error.value = '';
  try {
    await authLogin(form.username.trim(), form.password, cid);
    emit('done');
  } catch (e) {
    error.value = e instanceof ApiError ? e.message : '登录失败';
  } finally {
    loading.value = false;
  }
}
</script>

<template>
  <div class="login">
    <div class="login__sheet fade-up">
      <div class="login__grip" />
      <div class="login__icon">
        <svg viewBox="0 0 24 24" width="26" height="26"><rect x="4" y="10" width="16" height="11" rx="2.5" fill="none" stroke="currentColor" stroke-width="1.8" /><path d="M8 10V7a4 4 0 018 0v3" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" /><circle cx="12" cy="15.5" r="1.4" fill="currentColor" /></svg>
      </div>
      <h2 class="login__title">登录后填写</h2>
      <p class="login__desc">「{{ props.surveyTitle }}」仅限企业成员填写，请使用平台账号登录</p>

      <form v-if="step === 'cred'" class="login__form" @submit.prevent="submitCred">
        <input v-model="form.username" type="text" inputmode="text" autocomplete="username" placeholder="手机号 / 账号" />
        <input v-model="form.password" type="password" autocomplete="current-password" placeholder="密码" />
        <p v-if="error" class="err">{{ error }}</p>
        <button type="submit" class="btn btn--primary btn--block" :disabled="loading">
          <span v-if="loading" class="spinner" style="width: 18px; height: 18px; border-width: 2px; border-top-color: #fff" />
          登录
        </button>
      </form>

      <div v-else class="login__form">
        <p class="login__sub">该账号属于多个企业，请选择：</p>
        <button
          v-for="c in companies"
          :key="c.company_id"
          type="button"
          class="login__company"
          :class="{ 'is-on': companyId === c.company_id }"
          @click="companyId = c.company_id"
        >
          <span>{{ c.company_name }}</span>
          <svg v-if="companyId === c.company_id" viewBox="0 0 16 16" width="16" height="16"><path d="M3 8.5l3 3 7-7" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" /></svg>
        </button>
        <p v-if="error" class="err">{{ error }}</p>
        <button type="button" class="btn btn--primary btn--block" :disabled="loading || !companyId" @click="companyId && doLogin(companyId)">进入填写</button>
        <button type="button" class="btn btn--ghost btn--block" @click="step = 'cred'">返回</button>
      </div>
    </div>
  </div>
</template>

<style scoped>
.login {
  position: fixed;
  inset: 0;
  display: flex;
  align-items: flex-end;
  background: rgb(10 12 20 / 45%);
  backdrop-filter: blur(3px);
  z-index: 50;
}
.login__sheet {
  width: 100%;
  max-height: 92vh;
  overflow: auto;
  padding: 10px 22px calc(26px + var(--safe-b));
  border-radius: 24px 24px 0 0;
  background: var(--card);
  text-align: center;
}
.login__grip {
  width: 40px;
  height: 4px;
  margin: 0 auto 16px;
  border-radius: 999px;
  background: var(--line-2);
}
.login__icon {
  display: flex;
  width: 56px;
  height: 56px;
  align-items: center;
  justify-content: center;
  margin: 0 auto 12px;
  border-radius: 50%;
  background: var(--c-soft);
  color: var(--c);
}
.login__title {
  margin: 0 0 6px;
  font-size: 20px;
  font-weight: 700;
}
.login__desc {
  margin: 0 0 20px;
  font-size: 13.5px;
  color: var(--text-2);
}
.login__form {
  display: flex;
  flex-direction: column;
  gap: 12px;
  text-align: left;
}
.login__sub {
  margin: 0;
  font-size: 13.5px;
  color: var(--text-2);
}
.login__company {
  display: flex;
  align-items: center;
  justify-content: space-between;
  padding: 14px 16px;
  border: 1.5px solid var(--line);
  border-radius: var(--radius-sm);
  background: var(--card);
  font-size: 15px;
  text-align: left;
}
.login__company.is-on {
  border-color: var(--c);
  background: var(--c-soft);
  color: var(--c);
}
</style>
