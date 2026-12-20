<script setup lang="ts">
import { computed, ref, watch } from 'vue';
import { useRouter } from 'vue-router';
import { VueDraggable } from 'vue-draggable-plus';
import {
  ElAlert,
  ElButton,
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
} from 'element-plus';
import {
  type AnalyticsProvider,
  type LeadFormConfig,
  type LeadMapKey,
  type NavItem,
  type SeoConfig,
  type SiteInfoConfig,
  emptyInfo,
  extractWebsiteErrorMessage,
  websiteFieldErrors,
} from '@/service/api/website';
import { type SystemAppDto, fetchAccessibleSystemApps } from '@/service/api/system-app';
import {
  type FormDesignerDataSourceItem,
  type FormDesignerDisplayFieldItem,
  getFormDesignerDataSources,
  getFormDesignerDisplayFields,
} from '@/service/api/form-designer';
import SiteGate from '../components/site-gate.vue';
import LinkInput from '../components/schema-form/link-input.vue';
import ImageInput from '../components/schema-form/image-input.vue';
import { isSafeLink } from '../components/schema-form/schema-utils';
import { useWebsite } from '../components/use-website';
import {
  ANALYTICS_OPTIONS,
  LEAD_FIELDS,
  WEBSITE_ROUTES,
  analyticsIdError,
  icpError,
  navDeadPages,
  navErrors,
  pageNodes,
  policeError,
} from '../components/website-view';

/**
 * 企业官网 S3：站点设置 —— 导航、公司信息与备案（ICP 必填）、SEO、统计代码（只收白名单 ID）、留言表单绑定。
 * 一次保存 = PATCH /website/site/settings {nav, info, seo, analytics, lead_form, revision}。
 * 页头 / 页脚区块的样式与参数在「页面编辑」里点导航栏 / 页脚改（全站共用）。
 */
defineOptions({ name: 'WebsiteSettings' });

const router = useRouter();
const { state, patchSettings, pageKeys } = useWebsite();

interface Form {
  nav: NavItem[];
  info: SiteInfoConfig;
  seo: SeoConfig;
  analyticsProvider: AnalyticsProvider | 'none';
  analyticsId: string;
  leadOn: boolean;
  lead: LeadFormConfig;
}

function blankLead(): LeadFormConfig {
  return { system_id: 0, column_id: 0, map: {}, daily_limit: 200 };
}

const form = ref<Form>({
  nav: [],
  info: emptyInfo(),
  seo: { title: '', keywords: '', description: '' },
  analyticsProvider: 'none',
  analyticsId: '',
  leadOn: false,
  lead: blankLead(),
});
const loadedKey = ref('');
const tab = ref('nav');
const saving = ref(false);
const serverErrors = ref<Record<string, string>>({});

const dirty = computed(() => Boolean(loadedKey.value) && JSON.stringify(form.value) !== loadedKey.value);

function load(): void {
  const c = state.config;
  if (!c) return;
  form.value = {
    nav: JSON.parse(JSON.stringify(c.nav || [])),
    info: { ...emptyInfo(), ...c.info },
    seo: { ...c.seo },
    analyticsProvider: c.analytics?.provider || 'none',
    analyticsId: c.analytics?.id || '',
    leadOn: Boolean(c.lead_form && c.lead_form.system_id),
    lead: c.lead_form ? { ...blankLead(), ...JSON.parse(JSON.stringify(c.lead_form)) } : blankLead(),
  };
  loadedKey.value = JSON.stringify(form.value);
  serverErrors.value = {};
}

const pages = computed(() => (state.config ? pageNodes(state.config.pages) : []));

const lat = computed<number | undefined>({
  get: () => (typeof form.value.info.lat === 'number' ? form.value.info.lat : undefined),
  set: (v) => {
    form.value.info.lat = typeof v === 'number' ? v : null;
  },
});
const lng = computed<number | undefined>({
  get: () => (typeof form.value.info.lng === 'number' ? form.value.info.lng : undefined),
  set: (v) => {
    form.value.info.lng = typeof v === 'number' ? v : null;
  },
});

// ------------------------------------------------------------------ 导航

function addNav(list: NavItem[]): void {
  if (list.length >= 12) return;
  list.push({ title: '', link: '' });
}
function removeNav(list: NavItem[], i: number): void {
  list.splice(i, 1);
}
function addChild(n: NavItem): void {
  n.children = n.children || [];
  addNav(n.children);
}
function navFromPages(): void {
  if (!state.config) return;
  form.value.nav = state.config.pages
    .filter((p) => p.visible)
    .slice(0, 12)
    .map((p) => ({ title: Array.from(p.title).slice(0, 12).join(''), link: `page:${p.key}` }));
}

// ------------------------------------------------------------------ 留言表单

const systems = ref<SystemAppDto[]>([]);
const forms = ref<FormDesignerDataSourceItem[]>([]);
const fields = ref<FormDesignerDisplayFieldItem[]>([]);
const formsError = ref('');
async function loadSystems(): Promise<void> {
  if (systems.value.length) return;
  try {
    systems.value = await fetchAccessibleSystemApps();
  } catch {
    formsError.value = '系统列表加载失败';
  }
}
watch(
  () => form.value.lead.system_id,
  async (sid) => {
    forms.value = [];
    if (!sid) return;
    try {
      forms.value = ((await getFormDesignerDataSources({ system_id: sid })).items || []).filter((i) => i.has_definition);
    } catch {
      formsError.value = '表单列表加载失败（可能没有这个系统的搭建权限）';
    }
  },
);
watch(
  () => [form.value.lead.system_id, form.value.lead.column_id] as const,
  async ([sid, cid]) => {
    fields.value = [];
    if (!sid || !cid) return;
    try {
      fields.value = ((await getFormDesignerDisplayFields({ system_id: sid, column_id: cid })).items || []).filter(
        (f) => f.selectable && !f.is_subform_container && f.depth === 0,
      );
    } catch {
      formsError.value = '表单字段加载失败';
    }
  },
);
watch(
  () => form.value.leadOn,
  (on) => {
    if (on) loadSystems();
  },
  { immediate: true },
);
function setSystem(v: number | undefined): void {
  form.value.lead = { ...form.value.lead, system_id: v || 0, column_id: 0, map: {} };
}
function setColumn(v: number | undefined): void {
  form.value.lead = { ...form.value.lead, column_id: v || 0, map: {} };
}
function setMap(k: LeadMapKey, v: string): void {
  const map = { ...form.value.lead.map };
  if (v) map[k] = v;
  else delete map[k];
  form.value.lead = { ...form.value.lead, map };
}
/** 按字段名猜一遍对应关系（姓名 / 电话 / 公司…） */
function autoMap(): void {
  const guess: Record<LeadMapKey, RegExp> = {
    name: /姓名|联系人|称呼/,
    phone: /电话|手机|联系方式/,
    company: /公司|单位|企业/,
    email: /邮箱|email/i,
    need: /服务|需求类型|业务/,
    message: /留言|描述|内容|备注/,
    source: /来源|渠道/,
  };
  const map: LeadFormConfig['map'] = {};
  (Object.keys(guess) as LeadMapKey[]).forEach((k) => {
    const f = fields.value.find((x) => guess[k].test(x.label) && !Object.values(map).includes(x.field_id));
    if (f) map[k] = f.field_id;
  });
  form.value.lead = { ...form.value.lead, map };
}

// ------------------------------------------------------------------ 校验与保存

const navIssues = computed(() => navErrors(form.value.nav, isSafeLink));
const deadPages = computed(() => navDeadPages(form.value.nav, pageKeys.value));
const icpErr = computed(() => icpError(form.value.info.icp));
const policeErr = computed(() => policeError(form.value.info.police));
const analyticsErr = computed(() => analyticsIdError(form.value.analyticsProvider, form.value.analyticsId));
const infoIssues = computed(() => {
  const out: string[] = [];
  const i = form.value.info;
  (['company', 'address', 'phone', 'email', 'copyright'] as const).forEach((k) => {
    if (Array.from(i[k] || '').length > 200) out.push(`${k} 最多 200 字`);
  });
  if (i.email && !/^[^\s@]+@[^\s@]+\.[^\s@]+$/.test(i.email)) out.push('邮箱格式不对');
  if (i.phone && !/^[0-9+\-() ]{3,30}$/.test(i.phone)) out.push('电话只能含数字、空格和 + - ( )');
  return out;
});
const seoIssues = computed(() => {
  const out: string[] = [];
  const s = form.value.seo;
  if (Array.from(s.title).length > 60) out.push('SEO 标题最多 60 字');
  if (Array.from(s.keywords).length > 100) out.push('关键词最多 100 字');
  if (Array.from(s.description).length > 200) out.push('描述最多 200 字');
  if (/[<>]/.test(s.title + s.keywords + s.description)) out.push('SEO 内容不能含 < >');
  return out;
});
const leadIssues = computed(() => {
  if (!form.value.leadOn) return [];
  const l = form.value.lead;
  const out: string[] = [];
  if (!l.system_id || !l.column_id) out.push('请选择接收留言的表单');
  else if (!l.map.name || !l.map.phone) out.push('至少要对应「姓名」和「电话」两个字段');
  return out;
});
/** 挡保存的问题（ICP 不挡：S1 规定保存草稿可空、发布时必填） */
const blocking = computed(() => [
  ...navIssues.value,
  ...(policeErr.value ? [policeErr.value] : []),
  ...(form.value.info.icp.trim() && icpErr.value ? [icpErr.value] : []),
  ...infoIssues.value,
  ...seoIssues.value,
  ...(analyticsErr.value && !analyticsErr.value.includes('请核对') ? [analyticsErr.value] : []),
  ...leadIssues.value,
]);

async function save(): Promise<void> {
  if (blocking.value.length) {
    ElMessage.warning(blocking.value[0]);
    return;
  }
  const f = form.value;
  saving.value = true;
  try {
    await patchSettings({
      nav: f.nav.map((n) => ({
        title: n.title.trim(),
        link: (n.link || '').trim(),
        ...(n.children && n.children.length ? { children: n.children.map((c) => ({ title: c.title.trim(), link: (c.link || '').trim() })) } : {}),
      })),
      // lat / lng 没填就不带（S1：只能是数字）
      info: Object.fromEntries(
        Object.entries(f.info)
          .filter(([, v]) => v !== null && v !== undefined)
          .map(([k, v]) => [k, typeof v === 'string' ? v.trim() : v]),
      ) as unknown as SiteInfoConfig,
      seo: { title: f.seo.title.trim(), keywords: f.seo.keywords.trim(), description: f.seo.description.trim() },
      analytics: f.analyticsProvider === 'none' ? null : { provider: f.analyticsProvider, id: f.analyticsId.trim() },
      lead_form: f.leadOn ? { ...f.lead } : null,
    });
    loadedKey.value = '';
    load();
    ElMessage.success('站点设置已保存，发布后对外生效');
  } catch (error) {
    const errs = websiteFieldErrors(error);
    serverErrors.value = Object.fromEntries(errs.map((e) => [e.path, e.message]));
    ElMessage.error(extractWebsiteErrorMessage(error, '保存失败'));
  } finally {
    saving.value = false;
  }
}

watch(
  () => [state.phase, state.config] as const,
  ([phase]) => {
    if (phase === 'ready' && !dirty.value) load();
  },
  { immediate: true },
);

function err(path: string): string {
  return serverErrors.value[path] || '';
}
</script>

<template>
  <SiteGate title="站点设置">
    <template #tags>
      <ElTag v-if="dirty" type="warning" size="small" effect="plain">有未保存的修改</ElTag>
      <ElTag v-if="!form.info.icp.trim()" type="danger" size="small" effect="plain">ICP 备案号未填，不能发布</ElTag>
    </template>
    <template #actions>
      <ElButton :disabled="!dirty" @click="load">放弃修改</ElButton>
      <ElButton type="primary" :loading="saving" :disabled="!dirty" @click="save">保存</ElButton>
    </template>

    <div class="ss">
      <ElAlert v-if="Object.keys(serverErrors).length" type="error" :closable="false" class="mb-12px" :title="`保存被拒：${Object.values(serverErrors)[0]}`" />
      <ElTabs v-model="tab">
        <!-- 导航 -->
        <ElTabPane label="导航" name="nav">
          <p class="ss-tip">顶部菜单。最多 12 项、两级；每项选本站页面或填 http(s) 外链。导航栏的样式、电话、按钮在「页面编辑 → 导航栏」里改。</p>
          <div class="mb-10px flex gap-8px">
            <ElButton size="small" :disabled="form.nav.length >= 12" @click="addNav(form.nav)">+ 加菜单</ElButton>
            <ElButton size="small" @click="navFromPages">按现有页面重新生成</ElButton>
          </div>
          <VueDraggable v-model="form.nav" :animation="150" handle=".ss-drag" class="ss-nav">
            <div v-for="(n, i) in form.nav" :key="i" class="ss-nav__item">
              <div class="ss-nav__row">
                <span class="ss-drag" title="拖动排序">⋮⋮</span>
                <ElInput v-model="n.title" class="w-140px" maxlength="12" placeholder="菜单名称" />
                <LinkInput v-model="n.link" :pages="pages" />
                <ElButton size="small" text :disabled="(n.children?.length || 0) >= 12" @click="addChild(n)">+ 子菜单</ElButton>
                <ElButton size="small" text type="danger" @click="removeNav(form.nav, i)">删除</ElButton>
              </div>
              <VueDraggable v-if="n.children && n.children.length" v-model="n.children" :animation="150" handle=".ss-drag" class="ss-nav__children">
                <div v-for="(c, j) in n.children" :key="j" class="ss-nav__row">
                  <span class="ss-drag">⋮⋮</span>
                  <ElInput v-model="c.title" class="w-140px" maxlength="12" placeholder="子菜单名称" />
                  <LinkInput v-model="c.link" :pages="pages" />
                  <ElButton size="small" text type="danger" @click="removeNav(n.children!, j)">删除</ElButton>
                </div>
              </VueDraggable>
            </div>
          </VueDraggable>
          <p v-for="e in navIssues" :key="e" class="ss-err">{{ e }}</p>
          <p v-if="deadPages.length" class="ss-warn">这些菜单指向的页面已删除：{{ deadPages.join('、') }}</p>
          <p v-if="err('nav')" class="ss-err">{{ err('nav') }}</p>
        </ElTabPane>

        <!-- 公司信息与备案 -->
        <ElTabPane name="info">
          <template #label>公司信息与备案<span v-if="icpErr" class="ss-dot" /></template>
          <ElForm label-width="110px" class="ss-form" @submit.prevent>
            <ElFormItem label="ICP 备案号" required :error="icpErr || err('info.icp')">
              <ElInput v-model="form.info.icp" maxlength="40" placeholder="例如：津ICP备12345678号-1" />
            </ElFormItem>
            <ElFormItem label="公安备案号" :error="policeErr || err('info.police')">
              <ElInput v-model="form.info.police" maxlength="40" placeholder="例如：津公网安备12010000000000号（没有可不填）" />
            </ElFormItem>
            <ElFormItem label="公司全称" :error="err('info.company')">
              <ElInput v-model="form.info.company" maxlength="200" />
            </ElFormItem>
            <ElFormItem label="地址" :error="err('info.address')">
              <ElInput v-model="form.info.address" maxlength="200" />
            </ElFormItem>
            <ElFormItem label="电话" :error="err('info.phone')">
              <ElInput v-model="form.info.phone" maxlength="30" />
            </ElFormItem>
            <ElFormItem label="邮箱" :error="err('info.email')">
              <ElInput v-model="form.info.email" maxlength="200" />
            </ElFormItem>
            <ElFormItem label="公众号二维码">
              <ImageInput v-model="form.info.wechat_qr" />
            </ElFormItem>
            <ElFormItem label="地图坐标">
              <div class="flex items-center gap-8px">
                 <ElInputNumber v-model="lat" :min="-90" :max="90" :precision="6" :controls="false" placeholder="纬度" class="w-140px" />
                 <ElInputNumber v-model="lng" :min="-180" :max="180" :precision="6" :controls="false" placeholder="经度" class="w-140px" />
              </div>
            </ElFormItem>
            <ElFormItem label="版权文字">
              <ElInput v-model="form.info.copyright" maxlength="200" placeholder="留空用「Copyright © 年份 公司名 版权所有」" />
            </ElFormItem>
          </ElForm>
          <p v-for="e in infoIssues" :key="e" class="ss-err">{{ e }}</p>
          <p class="ss-tip">这些信息用在页脚、「联系方式」区块里。ICP 备案号保存时可以先空着，但发布前必须填写。</p>
        </ElTabPane>

        <!-- SEO -->
        <ElTabPane label="SEO" name="seo">
          <ElForm label-width="110px" class="ss-form" @submit.prevent>
            <ElFormItem label="网站标题" :error="err('seo.title')">
              <ElInput v-model="form.seo.title" maxlength="60" show-word-limit placeholder="显示在搜索结果和浏览器标签上" />
            </ElFormItem>
            <ElFormItem label="关键词" :error="err('seo.keywords')">
              <ElInput v-model="form.seo.keywords" maxlength="100" show-word-limit placeholder="用逗号隔开，例如：安全评价,职业卫生检测" />
            </ElFormItem>
            <ElFormItem label="网站描述" :error="err('seo.description')">
              <ElInput v-model="form.seo.description" type="textarea" :rows="3" maxlength="200" show-word-limit />
            </ElFormItem>
          </ElForm>
          <p v-for="e in seoIssues" :key="e" class="ss-err">{{ e }}</p>
          <p class="ss-tip">每个页面可以在「页面编辑 → 页面设置」里单独填标题和描述，没填就用这里的。</p>
        </ElTabPane>

        <!-- 统计 -->
        <ElTabPane label="统计代码" name="analytics">
          <ElForm label-width="110px" class="ss-form" @submit.prevent>
            <ElFormItem label="统计服务">
              <ElSelect v-model="form.analyticsProvider" class="w-200px">
                <ElOption v-for="o in ANALYTICS_OPTIONS" :key="o.value" :value="o.value" :label="o.label" />
              </ElSelect>
            </ElFormItem>
            <ElFormItem v-if="form.analyticsProvider !== 'none'" label="统计 ID" :error="analyticsErr || err('analytics.id')">
              <ElInput v-model="form.analyticsId" maxlength="64" placeholder="只填 ID" />
            </ElFormItem>
          </ElForm>
          <p class="ss-tip">
            {{ ANALYTICS_OPTIONS.find((o) => o.value === form.analyticsProvider)?.hint }}
            出于安全，官网不允许粘贴任何脚本代码，只支持白名单里的统计服务。平台自带的访问统计在「概览」里看。
          </p>
        </ElTabPane>

        <!-- 留言 -->
        <ElTabPane name="lead">
          <template #label>留言表单<span v-if="leadIssues.length" class="ss-dot" /></template>
          <div class="mb-12px flex items-center gap-10px">
            <ElSwitch v-model="form.leadOn" />
            <span>访客在「留言 / 预约」区块提交的内容写进企业的低代码表单（官网线索）</span>
          </div>
          <template v-if="form.leadOn">
            <ElAlert v-if="formsError" type="warning" :title="formsError" :closable="false" class="mb-8px" />
            <ElForm label-width="110px" class="ss-form" @submit.prevent>
              <ElFormItem label="系统">
                <ElSelect :model-value="form.lead.system_id || undefined" class="w-260px" filterable placeholder="选择系统" @update:model-value="setSystem">
                  <ElOption v-for="s in systems" :key="s.id" :value="s.id" :label="s.name" />
                </ElSelect>
              </ElFormItem>
              <ElFormItem label="表单" :error="err('lead_form.column_id')">
                <ElSelect :model-value="form.lead.column_id || undefined" class="w-260px" filterable placeholder="选择表单（建议用「官网线索」）" :disabled="!form.lead.system_id" @update:model-value="setColumn">
                  <ElOption v-for="f in forms" :key="f.column_id" :value="f.column_id" :label="f.definition_title || f.name" />
                </ElSelect>
              </ElFormItem>
              <template v-if="form.lead.column_id">
                <ElFormItem label="字段对应">
                  <div class="ss-map">
                    <div v-for="lf in LEAD_FIELDS" :key="lf.key" class="ss-map__row">
                      <span class="ss-map__name">{{ lf.label }}<em v-if="lf.required">*</em></span>
                      <ElSelect :model-value="form.lead.map[lf.key] || ''" size="small" class="w-200px" clearable placeholder="不收集" @update:model-value="(v: string) => setMap(lf.key, v || '')">
                        <ElOption v-for="f in fields" :key="f.field_id" :value="f.field_id" :label="f.label" />
                      </ElSelect>
                    </div>
                    <ElButton size="small" text type="primary" @click="autoMap">按字段名自动对应</ElButton>
                  </div>
                </ElFormItem>
                <ElFormItem label="每天最多">
                  <ElInputNumber v-model="form.lead.daily_limit" :min="1" :max="1000" controls-position="right" />
                  <span class="ss-tip ml-8px">条（防刷，超过当天不再收）</span>
                </ElFormItem>
              </template>
            </ElForm>
          </template>
          <p v-for="e in leadIssues" :key="e" class="ss-err">{{ e }}</p>
          <p class="ss-tip">
            留言有频率限制和防机器人校验；提交成功后会出现在所选表单里（创建人为开通官网的管理员）。
            <a class="ss-link" @click="router.push({ name: WEBSITE_ROUTES.content as never })">查看本站用到的表单 →</a>
          </p>
        </ElTabPane>
      </ElTabs>
    </div>
  </SiteGate>
</template>

<style scoped lang="scss">
.ss {
  padding: 12px 20px 24px;
}
.ss-form {
  max-width: 640px;
}
.ss-tip {
  font-size: 12px;
  color: var(--el-text-color-secondary);
  line-height: 1.7;
  margin-bottom: 8px;
}
.ss-err {
  font-size: 12px;
  color: var(--el-color-danger);
}
.ss-warn {
  font-size: 12px;
  color: var(--el-color-warning);
}
.ss-dot {
  display: inline-block;
  width: 6px;
  height: 6px;
  margin-left: 4px;
  border-radius: 50%;
  background: var(--el-color-danger);
  vertical-align: top;
}
.ss-link {
  color: var(--el-color-primary);
  cursor: pointer;
}
.ss-nav {
  display: flex;
  flex-direction: column;
  gap: 8px;
  max-width: 860px;
}
.ss-nav__item {
  border: 1px solid var(--el-border-color-lighter);
  border-radius: 8px;
  padding: 8px;
}
.ss-nav__row {
  display: flex;
  align-items: center;
  gap: 8px;
}
.ss-nav__children {
  margin: 8px 0 0 28px;
  display: flex;
  flex-direction: column;
  gap: 6px;
}
.ss-drag {
  cursor: grab;
  color: var(--el-text-color-placeholder);
  user-select: none;
}
.ss-map {
  display: flex;
  flex-direction: column;
  gap: 6px;
}
.ss-map__row {
  display: flex;
  align-items: center;
  gap: 8px;
}
.ss-map__name {
  width: 150px;
  font-size: 13px;
  em {
    color: var(--el-color-danger);
    font-style: normal;
  }
}
</style>
