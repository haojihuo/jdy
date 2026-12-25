<script setup lang="ts">
import { computed, onMounted, ref } from 'vue';
import { ElButton, ElCheckbox, ElCheckboxGroup, ElMessage, ElSwitch } from 'element-plus';
import { type AiConsentMeta, type AiConsentState, fetchAiConsent, saveAiConsent, toolErrorMessage } from '@/service/api/ai-tools';
import { extName } from '@/utils/ext-name';

/**
 * 企业外部 AI 授权面板（业务方案 §7.2 五项授权）：
 * 允许把数据交给外部 AI / 图片 / 文件 / 个人信息 / 允许哪些服务商 + 阅读并同意数据说明。
 * 只有企业超管能改；其他成员只看状态。没授权时所有小工具运行都会被服务端 403 拦下。
 */

defineOptions({ name: 'AiConsentPanel' });

const props = defineProps<{
  /** 单独一页显示：一直展开，不给收起 */
  full?: boolean;
}>();

const emit = defineEmits<{
  (e: 'changed', state: AiConsentState): void;
}>();

const loading = ref(true);
const saving = ref(false);
const expanded = ref(false);
const state = ref<AiConsentState | null>(null);
const meta = ref<AiConsentMeta | null>(null);

const form = ref({
  allow_external_ai: false,
  allow_images: false,
  allow_files: false,
  allow_personal_data: false,
  providers: [] as string[],
  terms_acknowledged: false,
});

const open = computed(() => props.full || expanded.value);
const canGrant = computed(() => Boolean(meta.value?.can_grant));
const granted = computed(() => Boolean(state.value?.allow_external_ai));
/** 没有授权记录但环境默认放行（测试环境） */
const defaultAllow = computed(() => Boolean(state.value && !state.value.exists && state.value.default_allow));

const statusTag = computed<{ tone: 'ok' | 'warn' | 'danger'; text: string }>(() => {
  if (granted.value) return { tone: 'ok', text: '已授权' };
  if (defaultAllow.value) return { tone: 'warn', text: '默认放行' };
  return { tone: 'danger', text: '未授权' };
});

const toggleText = computed(() => {
  if (expanded.value) return '收起';
  if (!canGrant.value) return '查看详情';
  return granted.value ? '管理授权' : '去授权';
});

/** 状态右边的一句话：授权了哪几项（限定了服务商才提服务商） */
const summary = computed(() => {
  const s = state.value;
  if (!s) return '';
  if (!s.allow_external_ai) return defaultAllow.value ? '企业尚未正式授权，当前环境默认放行' : `企业尚未授权使用外部 AI，${extName.item}暂时不能运行`;
  const parts = ['外部 AI'];
  if (s.allow_images) parts.push('图片');
  if (s.allow_files) parts.push('文件');
  if (s.allow_personal_data) parts.push('个人信息');
  if (s.providers.length) parts.push(`仅 ${s.providers.map((p) => meta.value?.providers.find((x) => x.key === p)?.label ?? p).join('、')}`);
  return parts.join(' · ');
});

function fill(s: AiConsentState) {
  form.value = {
    allow_external_ai: s.allow_external_ai,
    allow_images: s.allow_images,
    allow_files: s.allow_files,
    allow_personal_data: s.allow_personal_data,
    providers: [...s.providers],
    terms_acknowledged: s.terms_acknowledged,
  };
}

async function load() {
  loading.value = true;
  try {
    const r = await fetchAiConsent();
    state.value = r.consent;
    meta.value = r.meta;
    fill(r.consent);
    // 没授权时默认展开，让超管一眼看到
    expanded.value = !r.consent.allow_external_ai && Boolean(r.meta.can_grant);
  } catch (error) {
    ElMessage.error(toolErrorMessage(error, '加载授权状态失败'));
  } finally {
    loading.value = false;
  }
}

async function save() {
  if (form.value.allow_external_ai && !form.value.terms_acknowledged) {
    ElMessage.warning('请先阅读并勾选数据处理说明');
    return;
  }
  saving.value = true;
  try {
    const r = await saveAiConsent({ ...form.value });
    state.value = r.consent;
    meta.value = r.meta;
    fill(r.consent);
    emit('changed', r.consent);
    ElMessage.success(r.consent.allow_external_ai ? '授权已保存' : '已关闭外部 AI 授权');
    expanded.value = false;
  } catch (error) {
    ElMessage.error(toolErrorMessage(error, '保存失败'));
  } finally {
    saving.value = false;
  }
}

onMounted(load);
</script>

<template>
  <section v-if="!loading && state" class="ai-consent" :class="{ 'is-granted': granted, 'is-missing': !granted && !defaultAllow }">
    <div class="ai-consent__bar">
      <span class="atx-status" :class="`is-${statusTag.tone}`">{{ statusTag.text }}</span>
      <span class="ai-consent__summary">{{ summary }}</span>
      <span v-if="state.granted_at" class="ai-consent__who">授权于 {{ String(state.granted_at).slice(0, 10) }}</span>
      <button v-if="!full" type="button" class="atx-link" :aria-expanded="expanded" @click="expanded = !expanded">{{ toggleText }}</button>
    </div>

    <div v-if="open" class="ai-consent__body">
      <p class="ai-consent__intro">
        {{ extName.item }}会把填表人提供的照片 / 文字交给企业外部的大模型服务处理。平台不会用这些数据训练模型；是否允许由企业自己决定。
        <template v-if="!canGrant"><b>只有企业超级管理员可以修改。</b></template>
      </p>
      <p v-if="extName.enabled" class="ai-consent__intro">在「用对话做」里拿来试的照片，存在本企业的文件里，对话里能看到。</p>

      <div class="ai-consent__row">
        <ElSwitch v-model="form.allow_external_ai" :disabled="!canGrant" />
        <div>
          <div class="ai-consent__label">{{ meta?.labels.allow_external_ai ?? '允许使用外部 AI' }}</div>
          <div class="ai-consent__hint">总开关。关掉后所有{{ extName.one }}都不能运行、不能 AI 生成</div>
        </div>
      </div>
      <div class="ai-consent__sub" :class="{ 'is-off': !form.allow_external_ai }">
        <div class="ai-consent__row">
          <ElSwitch v-model="form.allow_images" :disabled="!canGrant || !form.allow_external_ai" />
          <div>
            <div class="ai-consent__label">{{ meta?.labels.allow_images ?? '允许上传图片' }}</div>
            <div class="ai-consent__hint">铭牌、证书、隐患照片等要看图的{{ extName.tool }}</div>
          </div>
        </div>
        <div class="ai-consent__row">
          <ElSwitch v-model="form.allow_files" :disabled="!canGrant || !form.allow_external_ai" />
          <div>
            <div class="ai-consent__label">{{ meta?.labels.allow_files ?? '允许上传文件' }}</div>
            <div class="ai-consent__hint">PDF / Word 等附件类入参</div>
          </div>
        </div>
        <div class="ai-consent__row">
          <ElSwitch v-model="form.allow_personal_data" :disabled="!canGrant || !form.allow_external_ai" />
          <div>
            <div class="ai-consent__label">{{ meta?.labels.allow_personal_data ?? '允许处理个人信息' }}</div>
            <div class="ai-consent__hint">姓名、证件号、电话等；证书识别这类标了「涉及个人信息」的{{ extName.tool }}需要它</div>
          </div>
        </div>
        <div class="ai-consent__row">
          <div class="ai-consent__label-col">
            <div class="ai-consent__label">{{ meta?.labels.provider ?? '允许的服务商' }}</div>
            <div class="ai-consent__hint">不勾 = 全部允许；勾了就只允许这些</div>
          </div>
          <ElCheckboxGroup v-model="form.providers" :disabled="!canGrant || !form.allow_external_ai">
            <ElCheckbox v-for="p in meta?.providers ?? []" :key="p.key" :value="p.key" :label="p.key">{{ p.label }}</ElCheckbox>
          </ElCheckboxGroup>
        </div>
      </div>

      <div class="ai-consent__terms">
        <div class="ai-consent__label">数据处理说明</div>
        <ul>
          <li v-for="(t, i) in meta?.terms ?? []" :key="i">{{ t }}</li>
        </ul>
        <ElCheckbox v-model="form.terms_acknowledged" :disabled="!canGrant">我已阅读并同意以上说明，代表企业作出授权</ElCheckbox>
      </div>

      <div v-if="canGrant" class="ai-consent__actions">
        <ElButton v-if="!full" @click="expanded = false">取消</ElButton>
        <ElButton type="primary" :loading="saving" @click="save">保存授权</ElButton>
      </div>
    </div>
  </section>
</template>

<style scoped lang="scss">
.ai-consent {
  margin-bottom: 20px;
  background: var(--at-surface);
  border: 1px solid var(--at-line);
  border-radius: var(--at-radius);

  &.is-missing {
    border-color: var(--el-color-danger-light-7);
  }
}

.ai-consent__bar {
  display: flex;
  gap: 12px;
  align-items: center;
  min-height: 44px;
  padding: 0 16px;
  border-radius: var(--at-radius);

  /* 没授权只把这一条提示染红；展开的设置区保持白底，开关和说明才读得清 */
  .is-missing & {
    background: var(--el-color-danger-light-9);
  }

  &:has(+ .ai-consent__body) {
    border-radius: var(--at-radius) var(--at-radius) 0 0;
  }
}

.ai-consent__summary {
  flex: 1;
  min-width: 0;
  padding-left: 12px;
  overflow: hidden;
  font-size: 13px;
  color: var(--at-muted);
  text-overflow: ellipsis;
  white-space: nowrap;
  border-left: 1px solid var(--at-line);
}

.ai-consent__who {
  font-size: 12px;
  color: var(--at-faint);
}

.ai-consent__body {
  padding: 4px 16px 16px;
  border-top: 1px solid var(--at-line-soft);
}

.ai-consent__intro {
  max-width: 760px;
  margin: 12px 0;
  font-size: 13px;
  line-height: 1.7;
  color: var(--at-muted);
}

.ai-consent__row {
  display: flex;
  gap: 12px;
  align-items: flex-start;
  padding: 8px 0;
}

.ai-consent__label-col {
  flex: 0 0 220px;
}

/* 四个子项缩进到总开关的文字下面，靠缩进表达从属 */
.ai-consent__sub {
  padding-left: 52px;

  &.is-off {
    opacity: 0.55;
  }
}

.ai-consent__label {
  font-size: 14px;
  font-weight: 500;
  color: var(--at-ink);
}

.ai-consent__hint {
  font-size: 12px;
  color: var(--at-faint);
}

.ai-consent__terms {
  padding: 12px 16px;
  margin-top: 12px;
  background: var(--at-fill);
  border-radius: var(--at-radius-sm);

  ul {
    padding-left: 18px;
    margin: 6px 0 8px;
    font-size: 13px;
    line-height: 1.8;
    color: var(--at-muted);
  }
}

.ai-consent__actions {
  display: flex;
  justify-content: flex-end;
  margin-top: 16px;
}
</style>
