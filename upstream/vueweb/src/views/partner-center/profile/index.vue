<script setup lang="ts">
import { computed, onMounted, reactive, ref } from 'vue';
import {
  ElAlert,
  ElButton,
  ElDatePicker,
  ElForm,
  ElFormItem,
  ElInput,
  ElInputNumber,
  ElMessage,
  ElOption,
  ElSelect,
  ElSwitch,
  ElTabPane,
  ElTabs,
  ElTag,
  ElUpload,
} from 'element-plus';
import type { UploadRequestOptions } from 'element-plus';
import { handlePartnerError, partnerErrorText } from '@/components/partner';
import { uploadOssFile } from '@/service/api/oss';
import type { CaseItem, Dicts, ListingStatus, ProfileView, Qualification } from '@/service/api/partner-coop';
import {
  fetchDicts,
  fetchListingStatus,
  fetchMyProfile,
  fmtTime,
  saveProfileDraft,
  saveProfileFree,
  sendProfileVerifyEmail,
  submitProfile,
} from '@/service/api/partner-coop';
import PartnerAuthImage from '@/components/partner/auth-image.vue';

/**
 * 伙伴：资料与主页（契约 §8 partner-center_profile；P3 §1.3、§1.5）。
 *   名录状态：五个上名录条件逐条显示是否满足、不满足的原因（任一不满足自动下架，每天全量重算）
 *   主页内容（需审核）：logo、简介、资质、案例。审核期间名录继续显示旧版本；驳回原因逐字段显示
 *   免审资料：能力标签、行业、地区、报价、团队、服务承诺、合作联系人与邮箱（邮箱验证后才发合作邮件）
 * 主页任何字段都不能出现电话、微信、邮箱、网址（后端拦截并指出位置）；联系人信息只在合作建立后给企业。
 * 上传的文件先只有本企业能看，审核通过后才对名录访客公开（带水印）。
 */
defineOptions({ name: 'PartnerCenterProfile' });

const tab = ref<'status' | 'home' | 'free'>('status');
const dicts = ref<Dicts | null>(null);
const view = ref<ProfileView | null>(null);
const status = ref<ListingStatus | null>(null);
const notPartner = ref('');
const saving = ref(false);

const draft = reactive({
  brand_name: '',
  logo_file_id: '' as string,
  logo_url: '' as string,
  slogan: '',
  intro: '',
  qualifications: [] as Partial<Qualification>[],
  cases: [] as Partial<CaseItem>[],
});

const free = reactive({
  tags: [] as string[],
  industries: [] as string[],
  regions: [] as string[],
  remote_ok: false,
  price_band: undefined as string | undefined,
  team_size_band: undefined as string | undefined,
  founded_year: undefined as number | undefined,
  response_hours: undefined as number | undefined,
  promise_text: '',
  contact_name: '',
  contact_mobile: '',
  contact_email: '',
  contact_email_verified: false,
});

const editing = computed(() => view.value?.draft ?? view.value?.last_rejected ?? view.value?.live ?? null);
const rejectReasons = computed(() => {
  const r = view.value?.last_rejected?.reject_reasons;
  if (!r) return [] as string[];
  return Array.isArray(r) ? r.map(String) : Object.entries(r).map(([k, v]) => `${k}：${v}`);
});

function fillFromView() {
  const v = view.value;
  if (!v) return;
  const e = editing.value;
  draft.brand_name = e?.brand_name || '';
  draft.logo_file_id = e?.logo_file_id || '';
  draft.logo_url = e?.logo_url || '';
  draft.slogan = e?.slogan || '';
  draft.intro = e?.intro || '';
  draft.qualifications = (e?.qualifications ?? []).map(q => ({ ...q }));
  draft.cases = (e?.cases ?? []).map(c => ({ ...c }));
  const f = v.free;
  free.tags = [...f.tags];
  free.industries = [...f.industries];
  free.regions = [...f.regions];
  free.remote_ok = f.remote_ok;
  free.price_band = f.price_band ?? undefined;
  free.team_size_band = f.team_size_band ?? undefined;
  free.founded_year = f.founded_year ?? undefined;
  const p = (Array.isArray(f.promise) ? {} : f.promise) as Record<string, unknown>;
  free.response_hours = p.response_hours ? Number(p.response_hours) : undefined;
  free.promise_text = String(p.text ?? '');
  free.contact_name = f.contact_name || '';
  free.contact_mobile = f.contact_mobile || '';
  free.contact_email = f.contact_email || '';
  free.contact_email_verified = f.contact_email_verified;
}

async function load() {
  try {
    view.value = await fetchMyProfile();
    fillFromView();
    status.value = await fetchListingStatus();
  } catch (e) {
    notPartner.value = partnerErrorText(e, '加载失败');
  }
}

async function uploadTo(opts: UploadRequestOptions, done: (id: string, url: string) => void) {
  try {
    const rec = await uploadOssFile(opts.file, 'partner-profile', { visibility: 'private' });
    done(String(rec.id), URL.createObjectURL(opts.file));
  } catch (e) {
    handlePartnerError(e, '上传失败');
  }
}

function addQual() {
  draft.qualifications.push({ type_code: '', name: '', cert_no: '', valid_from: undefined, valid_to: undefined, file_ids: [] });
}

function addCase() {
  if (view.value && draft.cases.length >= view.value.case_limit) {
    ElMessage.warning(`当前套餐最多展示 ${view.value.case_limit} 个案例`);
    return;
  }
  draft.cases.push({ title: '', client_industry: undefined, client_name: '', client_name_authorized: false, period: '', summary: '', image_file_ids: [] });
}

function draftBody() {
  return {
    brand_name: draft.brand_name || null,
    logo_file_id: draft.logo_file_id || null,
    slogan: draft.slogan || null,
    intro: draft.intro || null,
    qualifications: draft.qualifications.map(q => ({
      type_code: q.type_code,
      name: q.name,
      cert_no: q.cert_no,
      valid_from: q.valid_from,
      valid_to: q.valid_to,
      file_ids: q.file_ids ?? [],
    })),
    cases: draft.cases.map(c => ({
      title: c.title,
      client_industry: c.client_industry,
      client_name: c.client_name,
      client_name_authorized: c.client_name_authorized,
      period: c.period,
      summary: c.summary,
      image_file_ids: c.image_file_ids ?? [],
      cooperation_id: c.cooperation_id ?? null,
    })),
  };
}

async function saveDraft(andSubmit = false) {
  saving.value = true;
  try {
    view.value = await saveProfileDraft(draftBody());
    if (andSubmit) {
      await submitProfile();
      view.value = await fetchMyProfile();
      ElMessage.success('已提交审核，平台会在 2 个工作日内处理；审核期间名录继续显示旧版本');
    } else {
      ElMessage.success('草稿已保存');
    }
    fillFromView();
  } catch (e) {
    handlePartnerError(e, '保存失败');
  } finally {
    saving.value = false;
  }
}

async function saveFree() {
  saving.value = true;
  try {
    const promise: Record<string, unknown> = {};
    if (free.response_hours) promise.response_hours = free.response_hours;
    if (free.promise_text.trim()) promise.text = free.promise_text.trim();
    view.value = await saveProfileFree({
      tags: free.tags,
      industries: free.industries,
      regions: free.regions,
      remote_ok: free.remote_ok,
      price_band: free.price_band,
      team_size_band: free.team_size_band,
      founded_year: free.founded_year,
      promise,
      contact_name: free.contact_name,
      contact_mobile: free.contact_mobile,
      contact_email: free.contact_email,
    });
    fillFromView();
    status.value = await fetchListingStatus();
    ElMessage.success('已保存，立即生效');
  } catch (e) {
    handlePartnerError(e, '保存失败');
  } finally {
    saving.value = false;
  }
}

async function verifyEmail() {
  try {
    await sendProfileVerifyEmail();
    ElMessage.success('验证邮件已发送');
  } catch (e) {
    handlePartnerError(e, '发送失败');
  }
}

onMounted(async () => {
  dicts.value = await fetchDicts().catch(() => null);
  load();
});
</script>

<template>
  <div class="pp-page">
    <header class="pp-head">
      <div>
        <h2>资料与主页</h2>
        <p>主页内容需平台审核（2 个工作日），免审资料保存即生效。主页不能出现电话、微信、邮箱、网址等联系方式。</p>
      </div>
    </header>
    <ElAlert v-if="notPartner" type="warning" :closable="false" :title="notPartner" />

    <ElTabs v-else v-model="tab" class="pp-card">
      <ElTabPane label="名录状态" name="status">
        <template v-if="status">
          <ElAlert
            :type="status.listed ? 'success' : 'warning'"
            :closable="false"
            :title="status.listed ? '你已在服务商名录中展示' : '当前不在名录中，满足下列全部条件后会自动上名录（每天凌晨全量重算，资料变化时即时重算）'"
          />
          <ul class="pc-cond">
            <li v-for="c in status.conditions" :key="c.key">
              <ElTag :type="c.passed ? 'success' : 'danger'" size="small">{{ c.passed ? '满足' : '未满足' }}</ElTag>
              <strong>{{ c.name }}</strong>
              <span v-for="r in c.reasons" :key="r" class="pp-muted">{{ r }}</span>
            </li>
          </ul>
        </template>
      </ElTabPane>

      <ElTabPane label="主页内容（需审核）" name="home">
        <ElAlert v-if="view?.pending" type="info" :closable="false" :title="`新版本审核中（提交于 ${fmtTime(view.pending.submitted_at)}），名录仍显示已通过的版本；审核结束前不能再次提交。`" />
        <ElAlert v-if="rejectReasons.length && !view?.pending" type="error" :closable="false" title="上次提交被驳回，请按原因修改后重新提交">
          <div v-for="r in rejectReasons" :key="r">{{ r }}</div>
        </ElAlert>
        <ElForm label-width="110px" class="pc-form" :disabled="Boolean(view?.pending)">
          <ElFormItem label="品牌名">
            <ElInput v-model="draft.brand_name" maxlength="64" />
          </ElFormItem>
          <ElFormItem label="Logo" required>
            <PartnerAuthImage v-if="draft.logo_url" :src="draft.logo_url" class="pc-logo" alt="logo" />
            <ElUpload :show-file-list="false" accept="image/*" :http-request="o => uploadTo(o, (id, url) => { draft.logo_file_id = id; draft.logo_url = url; })">
              <ElButton size="small">上传</ElButton>
            </ElUpload>
          </ElFormItem>
          <ElFormItem label="一句话介绍">
            <ElInput v-model="draft.slogan" maxlength="60" show-word-limit />
          </ElFormItem>
          <ElFormItem label="公司简介" required>
            <ElInput v-model="draft.intro" type="textarea" :rows="6" maxlength="5000" show-word-limit placeholder="主营业务、团队、优势（不要留联系方式）" />
          </ElFormItem>
          <ElFormItem label="资质证书" required>
            <div class="pc-list">
              <div v-for="(q, i) in draft.qualifications" :key="i" class="pc-row">
                <ElSelect v-model="q.type_code" placeholder="类型" class="pc-w140">
                  <ElOption v-for="d in dicts?.qualification_type ?? []" :key="d.code" :label="d.name" :value="d.code" />
                </ElSelect>
                <ElInput v-model="q.name" placeholder="名称" class="pc-w160" />
                <ElInput v-model="q.cert_no" placeholder="证书编号" class="pc-w160" />
                <ElDatePicker v-model="q.valid_to" type="date" value-format="YYYY-MM-DD" placeholder="有效期至（空=长期）" class="pc-w160" />
                <ElUpload
                  :show-file-list="false"
                  accept="image/*,.pdf"
                  :http-request="o => uploadTo(o, id => { q.file_ids = [...(q.file_ids ?? []), id]; })"
                >
                  <ElButton size="small">上传证书（{{ q.file_ids?.length ?? 0 }}）</ElButton>
                </ElUpload>
                <ElButton link type="danger" @click="draft.qualifications.splice(i, 1)">删除</ElButton>
              </div>
              <ElButton size="small" @click="addQual">添加资质</ElButton>
              <div class="pp-muted">至少上传营业执照；证书对外展示时编号打码、图片加水印。</div>
            </div>
          </ElFormItem>
          <ElFormItem label="服务案例">
            <div class="pc-list">
              <div v-for="(c, i) in draft.cases" :key="i" class="pc-case">
                <div class="pc-row">
                  <ElInput v-model="c.title" placeholder="案例标题" class="pc-w240" />
                  <ElSelect v-model="c.client_industry" placeholder="客户行业" clearable class="pc-w140">
                    <ElOption v-for="d in dicts?.industry ?? []" :key="d.code" :label="d.name" :value="d.code" />
                  </ElSelect>
                  <ElInput v-model="c.client_name" placeholder="客户名称" class="pc-w160" />
                  <ElSwitch v-model="c.client_name_authorized" active-text="客户授权展示名称" />
                </div>
                <div class="pc-row">
                  <ElInput v-model="c.period" placeholder="项目周期，如 2026-03 ~ 2026-06" class="pc-w240" />
                  <ElUpload
                    :show-file-list="false"
                    accept="image/*"
                    :http-request="o => uploadTo(o, id => { c.image_file_ids = [...(c.image_file_ids ?? []), id]; })"
                  >
                    <ElButton size="small">上传截图（{{ c.image_file_ids?.length ?? 0 }}）</ElButton>
                  </ElUpload>
                  <ElTag v-if="c.verified" size="small" type="success">平台合作记录</ElTag>
                  <ElButton link type="danger" @click="draft.cases.splice(i, 1)">删除</ElButton>
                </div>
                <ElInput v-model="c.summary" type="textarea" :rows="2" placeholder="做了什么、效果如何" />
              </div>
              <ElButton size="small" @click="addCase">添加案例（最多 {{ view?.case_limit ?? 20 }} 个）</ElButton>
              <div class="pp-muted">未获客户授权的案例对外显示为「某 X 行业企业」。</div>
            </div>
          </ElFormItem>
          <ElFormItem>
            <ElButton :loading="saving" @click="saveDraft(false)">保存草稿</ElButton>
            <ElButton type="primary" :loading="saving" @click="saveDraft(true)">保存并提交审核</ElButton>
          </ElFormItem>
        </ElForm>
      </ElTabPane>

      <ElTabPane label="免审资料" name="free">
        <ElForm label-width="130px" class="pc-form">
          <ElFormItem label="能力标签" required>
            <ElSelect v-model="free.tags" multiple :multiple-limit="10" placeholder="1–10 个" class="pc-w480">
              <ElOption v-for="d in dicts?.capability_tag ?? []" :key="d.code" :label="d.name" :value="d.code" />
            </ElSelect>
          </ElFormItem>
          <ElFormItem label="服务行业">
            <ElSelect v-model="free.industries" multiple class="pc-w480">
              <ElOption v-for="d in dicts?.industry ?? []" :key="d.code" :label="d.name" :value="d.code" />
            </ElSelect>
          </ElFormItem>
          <ElFormItem label="服务地区">
            <ElSelect v-model="free.regions" multiple filterable class="pc-w480">
              <ElOption v-for="d in dicts?.region ?? []" :key="d.code" :label="d.name" :value="d.code" />
            </ElSelect>
            <ElSwitch v-model="free.remote_ok" active-text="支持远程" class="pc-ml" />
          </ElFormItem>
          <ElFormItem label="报价区间">
            <ElSelect v-model="free.price_band" clearable>
              <ElOption v-for="d in dicts?.price_band ?? []" :key="d.code" :label="d.name" :value="d.code" />
            </ElSelect>
          </ElFormItem>
          <ElFormItem label="团队规模">
            <ElSelect v-model="free.team_size_band" clearable>
              <ElOption v-for="d in dicts?.size_band ?? []" :key="d.code" :label="d.name" :value="d.code" />
            </ElSelect>
          </ElFormItem>
          <ElFormItem label="成立年份">
            <ElInputNumber v-model="free.founded_year" :min="1950" :max="2100" controls-position="right" />
          </ElFormItem>
          <ElFormItem label="答复承诺（小时）">
            <ElInputNumber v-model="free.response_hours" :min="1" :max="48" controls-position="right" />
            <span class="pp-muted pc-ml">不能长于平台规定的答复时限</span>
          </ElFormItem>
          <ElFormItem label="其他服务承诺">
            <ElInput v-model="free.promise_text" maxlength="200" placeholder="如：上线后免费维护 3 个月" class="pc-w480" />
          </ElFormItem>
          <ElFormItem label="合作联系人">
            <ElInput v-model="free.contact_name" placeholder="姓名" class="pc-w160" />
            <ElInput v-model="free.contact_mobile" placeholder="手机（合作建立后才给企业）" class="pc-w240 pc-ml" />
          </ElFormItem>
          <ElFormItem label="合作联系邮箱">
            <ElInput v-model="free.contact_email" class="pc-w240" placeholder="接收新申请与提醒邮件" />
            <ElTag v-if="free.contact_email_verified" type="success" size="small" class="pc-ml">已验证</ElTag>
            <ElButton v-else-if="free.contact_email" link type="primary" class="pc-ml" @click="verifyEmail">发送验证邮件</ElButton>
          </ElFormItem>
          <ElFormItem>
            <ElButton type="primary" :loading="saving" @click="saveFree">保存</ElButton>
          </ElFormItem>
        </ElForm>
      </ElTabPane>
    </ElTabs>
  </div>
</template>

<style scoped lang="scss">
@use '@/components/partner/partner-page.scss';

.pc-cond {
  margin: 12px 0 0;
  padding: 0;
  list-style: none;

  li {
    display: flex;
    flex-wrap: wrap;
    align-items: center;
    gap: 8px;
    padding: 8px 0;
    border-bottom: 1px solid var(--el-border-color-lighter);
  }
}

.pc-form {
  max-width: 980px;
  margin-top: 12px;
}

.pc-logo {
  width: 64px;
  height: 64px;
  margin-right: 10px;
  border-radius: 8px;
  object-fit: cover;
}

.pc-list {
  display: flex;
  flex-direction: column;
  gap: 8px;
  width: 100%;
}

.pc-row {
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  gap: 8px;
}

.pc-case {
  display: flex;
  flex-direction: column;
  gap: 6px;
  padding: 8px;
  border: 1px dashed var(--el-border-color);
  border-radius: 6px;
}

.pc-w140 {
  width: 140px;
}

.pc-w160 {
  width: 160px;
}

.pc-w240 {
  width: 240px;
}

.pc-w480 {
  width: 480px;
}

.pc-ml {
  margin-left: 8px;
}
</style>
