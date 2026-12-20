<script setup lang="ts">
import { computed, inject, ref } from 'vue';
import type { UploadRequestOptions } from 'element-plus';
import {
  ElButton,
  ElCheckbox,
  ElDivider,
  ElForm,
  ElFormItem,
  ElInput,
  ElInputNumber,
  ElMessage,
  ElOption,
  ElRadioButton,
  ElRadioGroup,
  ElSelect,
  ElSwitch,
  ElUpload,
} from 'element-plus';
import { Delete, Plus } from '@element-plus/icons-vue';
import { uploadOssFile } from '@/service/api/oss';
import { jdy2ErrorMessage } from '@/utils/jdy2-error-message';
import { DESIGNER_KEY, uid } from '../model';
import FieldsEditor from './fields-editor.vue';

/**
 * 企业办理类节点的配置面板：提交表单 / 上传文件 / 自查确认 / 考试培训，以及共用的「时限与超时」（P2 §3.3、§4.5）。
 * 企业端页面布局是固定的，这里只配参数。
 */
defineOptions({ name: 'PartnerConfigEnterprise' });

const props = defineProps<{ node: Api.PartnerFlow.GraphNode }>();
const ctx = inject(DESIGNER_KEY)!;
const ro = computed(() => ctx.readonly.value);
const c = computed(() => props.node.config);

// ---- upload ----
function addSlot() {
  c.value.slots = [...(c.value.slots ?? []), { key: uid('s'), name: '新文件', required: true, accept: '.pdf,.jpg,.png', max_mb: 20, multiple: false }];
}
function removeSlot(i: number) {
  c.value.slots.splice(i, 1);
}
const uploadingSlot = ref<string | null>(null);
async function uploadTemplate(slot: Api.PartnerFlow.UploadSlot, opts: UploadRequestOptions) {
  uploadingSlot.value = slot.key;
  try {
    const rec = await uploadOssFile(opts.file, 'partner-template', { visibility: 'private' });
    slot.template_file_id = rec.id;
    slot.template_name = rec.origin_filename || opts.file.name;
    ElMessage.success('模板已上传');
  } catch (e) {
    ElMessage.error(jdy2ErrorMessage(e, '上传模板失败'));
  } finally {
    uploadingSlot.value = null;
  }
}

// ---- self_check ----
function addItem() {
  c.value.items = [...(c.value.items ?? []), { key: uid('c'), text: '', required: true, allow_note: false }];
}
/** 引擎只认单份协议 config.agreement（阅读时长以服务端节点进入时间为准） */
function addAgreement() {
  c.value.agreement = { title: '合作协议', content: '', url: '', min_read_seconds: 30 };
}
</script>

<template>
  <ElForm label-position="top" size="small" :disabled="ro" class="pce">
    <ElFormItem v-if="node.type !== 'exam'" label="页面顶部说明">
      <ElInput v-model="c.description" type="textarea" :rows="3" placeholder="告诉企业这一步要做什么、注意什么" />
    </ElFormItem>

    <!-- 提交表单 -->
    <template v-if="node.type === 'form'">
      <FieldsEditor :fields="c.fields" :readonly="ro" title="表单字段" />
      <ElFormItem label="允许暂存" class="mt-12px">
        <ElSwitch v-model="c.allow_draft" />
      </ElFormItem>
    </template>

    <!-- 上传文件 -->
    <template v-else-if="node.type === 'upload'">
      <ElFormItem label="盖章要求说明（可空）">
        <ElInput v-model="c.stamp_hint" placeholder="如：请下载模板，加盖公章后扫描上传" />
      </ElFormItem>
      <div v-for="(s, i) in c.slots" :key="s.key" class="pce-card">
        <div class="pce-card__head">
          <ElInput v-model="s.name" placeholder="槽位名称，如：营业执照" />
          <ElButton v-if="!ro" link type="danger" :icon="Delete" @click="removeSlot(i)" />
        </div>
        <div class="pce-grid">
          <ElCheckbox v-model="s.required">必传</ElCheckbox>
          <ElCheckbox v-model="s.multiple">可多个</ElCheckbox>
          <ElInput v-model="s.accept" placeholder="允许格式 .pdf,.jpg" />
          <ElInputNumber v-model="s.max_mb" :min="1" :max="200" controls-position="right" placeholder="MB" />
        </div>
        <ElInput v-model="s.hint" placeholder="补充说明（可空）" class="mt-6px" />
        <div class="pce-tpl">
          <span class="pce-muted">模板文件：{{ s.template_name || (s.template_file_id ? `#${s.template_file_id}` : '无') }}</span>
          <ElUpload v-if="!ro" :show-file-list="false" :http-request="(o: UploadRequestOptions) => uploadTemplate(s, o)">
            <ElButton link type="primary" :loading="uploadingSlot === s.key">{{ s.template_file_id ? '替换' : '上传模板' }}</ElButton>
          </ElUpload>
          <ElButton v-if="s.template_file_id && !ro" link type="danger" @click="s.template_file_id = null; s.template_name = null">移除</ElButton>
        </div>
      </div>
      <ElButton v-if="!ro" :icon="Plus" class="w-full" @click="addSlot">添加文件槽位</ElButton>
    </template>

    <!-- 自查确认 -->
    <template v-else-if="node.type === 'self_check'">
      <ElDivider content-position="left">检查项</ElDivider>
      <div v-for="(it, i) in c.items" :key="it.key" class="pce-card">
        <div class="pce-card__head">
          <ElInput v-model="it.text" type="textarea" :rows="2" placeholder="如：已阅读并遵守《服务商行为规范》" />
          <ElButton v-if="!ro" link type="danger" :icon="Delete" @click="c.items.splice(i, 1)" />
        </div>
        <ElCheckbox v-model="it.required">必勾</ElCheckbox>
        <ElCheckbox v-model="it.allow_note">可附说明</ElCheckbox>
      </div>
      <ElButton v-if="!ro" :icon="Plus" class="w-full" @click="addItem">添加检查项</ElButton>
      <ElDivider content-position="left">协议</ElDivider>
      <div v-if="c.agreement" class="pce-card">
        <div class="pce-card__head">
          <ElInput v-model="c.agreement.title" placeholder="协议名称" />
          <ElButton v-if="!ro" link type="danger" :icon="Delete" @click="c.agreement = null" />
        </div>
        <ElInput v-model="c.agreement.content" type="textarea" :rows="4" placeholder="协议正文（支持简单 HTML），或下面填链接" class="mt-6px" />
        <ElInput v-model="c.agreement.url" placeholder="协议链接（https://…，可空）" class="mt-6px" />
        <div class="pce-inline mt-6px">
          <span class="pce-muted">至少阅读</span>
          <ElInputNumber v-model="c.agreement.min_read_seconds" :min="0" :max="600" controls-position="right" />
          <span class="pce-muted">秒才可勾选</span>
        </div>
      </div>
      <ElButton v-else-if="!ro" :icon="Plus" class="w-full" @click="addAgreement">添加协议</ElButton>
    </template>

    <!-- 考试 / 培训 -->
    <template v-else-if="node.type === 'exam'">
      <ElFormItem label="模式">
        <ElRadioGroup v-model="c.mode">
          <ElRadioButton value="exam">考试</ElRadioButton>
          <ElRadioButton value="training">培训</ElRadioButton>
        </ElRadioGroup>
      </ElFormItem>
      <template v-if="c.mode !== 'training'">
        <ElFormItem label="试卷" required>
          <ElSelect v-model="c.paper_code" filterable placeholder="选择试卷（在题库配置里维护）">
            <ElOption v-for="p in ctx.options.papers" :key="p.id" :value="p.id" :label="p.name" />
          </ElSelect>
        </ElFormItem>
        <div class="pce-grid3">
          <ElFormItem label="及格分">
            <ElInputNumber v-model="c.pass_score" :min="0" :max="100" controls-position="right" />
          </ElFormItem>
          <ElFormItem label="限时（分钟）">
            <ElInputNumber v-model="c.time_limit_minutes" :min="0" controls-position="right" />
          </ElFormItem>
          <ElFormItem label="可考次数">
            <ElInputNumber v-model="c.max_attempts" :min="1" :max="20" controls-position="right" />
          </ElFormItem>
        </div>
        <ElFormItem label="谁来考">
          <ElRadioGroup v-model="c.taker">
            <ElRadioButton value="admin">企业超管</ElRadioButton>
            <ElRadioButton value="members">指定人数的成员</ElRadioButton>
          </ElRadioGroup>
          <span v-if="c.taker === 'members'" class="pce-inline ml-8px">
            ≥ <ElInputNumber v-model="c.min_people" :min="1" :max="50" controls-position="right" class="w-90px" /> 人通过
          </span>
        </ElFormItem>
      </template>
      <ElFormItem v-else label="培训资料" required>
        <ElSelect v-model="c.training_code" filterable placeholder="选择培训资料">
          <ElOption v-for="t in ctx.options.trainings" :key="t.id" :value="t.id" :label="t.name" />
        </ElSelect>
      </ElFormItem>
    </template>

    <ElDivider content-position="left">时限与超时</ElDivider>
    <div class="pce-grid2">
      <ElFormItem label="办理时限（小时）">
        <ElInputNumber v-model="c.sla_hours" :min="0" controls-position="right" />
      </ElFormItem>
      <ElFormItem label="超时后">
        <ElSelect v-model="c.timeout_action">
          <ElOption value="close" label="关闭申请（默认）" />
          <ElOption value="remind" label="仅提醒（之后每 24 小时再提醒）" />
        </ElSelect>
      </ElFormItem>
    </div>
  </ElForm>
</template>

<style scoped>
.pce-card {
  padding: 8px;
  margin-bottom: 8px;
  border: 1px solid var(--el-border-color-lighter);
  border-radius: 6px;
}

.pce-card__head {
  display: flex;
  gap: 6px;
  align-items: flex-start;
  margin-bottom: 6px;
}

.pce-grid {
  display: grid;
  grid-template-columns: auto auto 1fr 90px;
  gap: 6px;
  align-items: center;
}

.pce-grid2 {
  display: grid;
  grid-template-columns: 1fr 1fr;
  gap: 8px;
}

.pce-grid3 {
  display: grid;
  grid-template-columns: 1fr 1fr 1fr;
  gap: 8px;
}

.pce-tpl,
.pce-inline {
  display: flex;
  gap: 6px;
  align-items: center;
}

.pce-tpl {
  margin-top: 6px;
}

.pce-muted {
  font-size: 12px;
  color: var(--el-text-color-secondary);
}
</style>
