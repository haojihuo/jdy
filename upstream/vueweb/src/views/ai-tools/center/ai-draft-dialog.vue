<script setup lang="ts">
import { computed, ref, watch } from 'vue';
import { ElAlert, ElButton, ElDialog, ElIcon, ElInput, ElMessage, ElUpload, type UploadFile } from 'element-plus';
import { Close, MagicStick, Plus } from '@element-plus/icons-vue';
import { type AiToolDraftResult, draftAiTool, toolErrorMessage } from '@/service/api/ai-tools';
import { sendKeyHint, trySend } from '@/utils/jdy2-send-key';
import { extName } from '@/utils/ext-name';
import NoSecret from '../shared/no-secret.vue';
import { SAMPLE_ACCEPT, SAMPLE_MAX_COUNT, useSamplePhotos } from '../shared/sample-image';

/**
 * 「AI 生成」小工具：说一句话（可附 1～3 张样例图）→ 后端生成一份定义 → 交给搭建器让人改完再保存。
 * 这里不落库：生成只是把入参 / 出参 / 处理说明三块填好，保存、发布仍走搭建器原有路径。
 */

defineOptions({ name: 'AiToolDraftDialog' });

const props = defineProps<{ visible: boolean }>();

const emit = defineEmits<{
  (e: 'update:visible', v: boolean): void;
  (e: 'drafted', result: AiToolDraftResult): void;
}>();

const brief = ref('');
const outputsHint = ref('');
/** 样例图先传文件，只把地址发给后台（整张图的编码后台不收） */
const { photos: images, add: addImages, upload: retryImage, remove: removeImage, clear: clearImages } = useSamplePhotos(() => SAMPLE_MAX_COUNT);
const generating = ref(false);
const errorText = ref('');

const EXAMPLES = [
  '拍灭火器铭牌和压力表，读出规格型号、有效期，判断压力是否正常',
  '上传特种作业证照片，识别姓名、证件编号、作业类别、有效期',
  '根据隐患描述和风险等级，生成整改措施、临时管控措施和整改期限',
  '上传现场照片，描述隐患、判断类别和风险等级、给出整改建议',
];

const canGo = computed(() => brief.value.trim().length >= 4 && !generating.value && images.value.every((i) => i.state === 'done'));

watch(
  () => props.visible,
  (v) => {
    if (v) {
      errorText.value = '';
      generating.value = false;
    }
  },
);

function onPick(file: UploadFile) {
  const problem = file.raw ? addImages([file.raw]) : '';
  if (problem) ElMessage.warning(problem);
}

async function generate() {
  if (!canGo.value) return;
  generating.value = true;
  errorText.value = '';
  try {
    const result = await draftAiTool({
      brief: brief.value.trim(),
      sample_images: images.value.map((i) => i.url),
      outputs_hint: outputsHint.value.trim() || undefined,
    });
    emit('drafted', result);
    emit('update:visible', false);
    brief.value = '';
    outputsHint.value = '';
    clearImages();
  } catch (error) {
    errorText.value = toolErrorMessage(error, '生成失败');
  } finally {
    generating.value = false;
  }
}
</script>

<template>
  <ElDialog :model-value="visible" :title="extName.talk" width="640px" :close-on-click-modal="!generating" destroy-on-close @update:model-value="emit('update:visible', $event)">
    <p class="ad-tip">
      说清楚三件事：使用者会<b>给什么</b>（拍什么照片、填什么文字）、AI 要<b>做什么</b>、结果要<b>填到哪些字段</b>。生成的是一份草稿，打开搭建器后还能调整字段、对话修改，确认无误再发布。
    </p>

    <ElInput
      v-model="brief"
      type="textarea"
      :rows="4"
      maxlength="2000"
      show-word-limit
      :disabled="generating"
      placeholder="例如：拍灭火器铭牌和压力表，读出规格型号、有效期，判断压力是否正常"
      @keydown="(e: Event) => trySend(e, generate)"
    />
    <div class="ad-under">
      <NoSecret />
      <div class="ad-keytip">{{ sendKeyHint() }}</div>
    </div>

    <div class="ad-examples">
      <span class="ad-examples__label">试试：</span>
      <button v-for="e in EXAMPLES" :key="e" type="button" class="ad-example" :disabled="generating" @click="brief = e">{{ e }}</button>
    </div>

    <div class="ad-row">
      <div class="ad-row__label">希望回填的字段<span>（选填）</span></div>
      <ElInput v-model="outputsHint" maxlength="500" :disabled="generating" placeholder="例如：设备名称、规格型号、出厂编号、出厂日期" />
    </div>

    <div class="ad-row">
      <div class="ad-row__label">样例图<span>（选填，最多 3 张；给了图，字段就按图上实际有的来定）</span></div>
      <div class="ad-images">
        <div v-for="img in images" :key="img.uid" class="ad-image">
          <img :src="img.preview" :alt="img.name" />
          <span v-if="img.state === 'uploading'" class="ad-image__state" role="status">上传中…</span>
          <button v-else-if="img.state === 'failed'" type="button" class="ad-image__state" @click="retryImage(img.uid)">没传上，点这里重传</button>
          <button type="button" class="ad-image__rm" :disabled="generating" :aria-label="`移除「${img.name}」`" @click="removeImage(img.uid)"><ElIcon><Close /></ElIcon></button>
        </div>
        <ElUpload v-if="images.length < SAMPLE_MAX_COUNT" :auto-upload="false" :show-file-list="false" :accept="SAMPLE_ACCEPT" :disabled="generating" :on-change="onPick">
          <div class="ad-image ad-image--add">
            <ElIcon><Plus /></ElIcon>
            选择图片
          </div>
        </ElUpload>
      </div>
    </div>

    <ElAlert v-if="errorText" type="error" :closable="false" show-icon class="ad-status" :title="errorText" />
    <ElAlert v-else-if="generating" type="info" :closable="false" show-icon class="ad-status" title="AI 正在设计输入、输出和任务说明，通常需要 10～30 秒；带图会慢一些。" />

    <template #footer>
      <ElButton :disabled="generating" @click="emit('update:visible', false)">取消</ElButton>
      <ElButton type="primary" :icon="MagicStick" :loading="generating" :disabled="!canGo" @click="generate">生成并打开搭建器</ElButton>
    </template>
  </ElDialog>
</template>

<style scoped lang="scss">
/* 颜色直接写（和 shared/ui.scss 同一套值），不依赖外层变量 */
.ad-tip {
  margin: 0 0 12px;
  font-size: 13px;
  line-height: 1.7;
  color: #566072;

  b {
    font-weight: 500;
    color: #1a2233;
  }
}

.ad-under {
  display: flex;
  flex-wrap: wrap;
  gap: 0 12px;
  justify-content: space-between;
}

.ad-keytip {
  margin-top: 4px;
  font-size: 12px;
  color: #a8abb2;
  text-align: right;
}

.ad-examples {
  display: flex;
  flex-wrap: wrap;
  gap: 8px;
  align-items: center;
  margin-top: 10px;
}

.ad-examples__label {
  font-size: 12px;
  color: #6b7483;
}

.ad-example {
  padding: 4px 10px;
  font: inherit;
  font-size: 12px;
  color: #364152;
  text-align: left;
  cursor: pointer;
  background: #fff;
  border: 1px solid #e3e7ee;
  border-radius: 6px;
  transition:
    color 0.15s,
    border-color 0.15s,
    background-color 0.15s;

  &:hover:not(:disabled) {
    color: var(--el-color-primary-dark-2);
    background: var(--el-color-primary-light-9);
    border-color: var(--el-color-primary-light-7);
  }

  &:focus-visible {
    outline: 2px solid var(--el-color-primary);
    outline-offset: 1px;
  }

  &:disabled {
    cursor: not-allowed;
    opacity: 0.6;
  }
}

.ad-row {
  margin-top: 16px;
}

.ad-row__label {
  margin-bottom: 6px;
  font-size: 13px;
  font-weight: 500;
  color: #364152;

  span {
    margin-left: 4px;
    font-size: 12px;
    font-weight: 400;
    color: #6b7483;
  }
}

.ad-images {
  display: flex;
  flex-wrap: wrap;
  gap: 12px;
}

.ad-image {
  position: relative;
  width: 88px;
  height: 88px;
  overflow: hidden;
  border: 1px solid #e3e7ee;
  border-radius: 8px;

  img {
    width: 100%;
    height: 100%;
    object-fit: cover;
  }

  &--add {
    display: flex;
    flex-direction: column;
    gap: 4px;
    align-items: center;
    justify-content: center;
    font-size: 12px;
    color: #566072;
    cursor: pointer;
    background: #f4f6fa;
    border: 1px dashed #c3cad5;
    transition:
      color 0.15s,
      border-color 0.15s;

    .el-icon {
      font-size: 16px;
    }

    &:hover {
      color: var(--el-color-primary-dark-2);
      border-color: var(--el-color-primary);
    }
  }
}

.ad-image__state {
  position: absolute;
  inset: 0;
  display: flex;
  align-items: center;
  justify-content: center;
  padding: 4px;
  font: inherit;
  font-size: 12px;
  color: #fff;
  background: rgb(16 24 40 / 55%);
  border: none;
}

.ad-image__rm {
  z-index: 1;
  position: absolute;
  top: 4px;
  right: 4px;
  display: flex;
  align-items: center;
  justify-content: center;
  width: 22px;
  height: 22px;
  padding: 0;
  color: #fff;
  cursor: pointer;
  background: rgb(16 24 40 / 62%);
  border: none;
  border-radius: 50%;
}

.ad-status {
  margin-top: 12px;
}
</style>
