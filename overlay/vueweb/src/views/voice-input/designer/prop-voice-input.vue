<script setup lang="ts">
import { computed, ref, watch } from 'vue';
import { type SpeechStatus, fetchSpeechStatus } from '@/service/api/voice-input';
import type { FieldSchema } from '@/views/form-designer/types/schema';
import PropertyRow from '@/views/form-designer/modules/properties/shared/property-row.vue';
import PropertySwitch from '@/views/form-designer/modules/properties/shared/property-switch.vue';
import { VOICE_INPUT_KEY, minutesText, voiceInputEnabled } from '../shared/voice';
import { extName } from '@/utils/ext-name';

/**
 * 设计器属性面板「语音输入」分组（单行文本、多行文本）：一个开关。
 * 配置存 specialSettings.voiceInput，forms-service 原样保存，不需要改后端。
 * 开着的时候顺带说一句现在的情况：本月用了多少分钟、平台有没有开通、企业有没有授权。
 */

defineOptions({ name: 'PropVoiceInput' });

const props = defineProps<{
  field: FieldSchema;
  updateValue: (path: string, value: unknown) => void;
}>();

const enabled = computed<boolean>({
  get: () => voiceInputEnabled(props.field),
  set: (value) => props.updateValue(`specialSettings.${VOICE_INPUT_KEY}`, value),
});

const status = ref<SpeechStatus | null>(null);

watch(
  enabled,
  async (on) => {
    if (!on || status.value) return;
    try {
      status.value = await fetchSpeechStatus();
    } catch {
      // 问不到就不显示这一行；能不能用以填表时为准
    }
  },
  { immediate: true },
);

interface Note {
  tone: 'plain' | 'warn';
  text: string;
}

const note = computed<Note | null>(() => {
  const s = status.value;
  if (!enabled.value || !s) return null;
  if (!s.configured) return { tone: 'warn', text: '平台还没有开通语音识别服务，开关可以先开着，开通以后填表时才能用。' };
  if (!s.consent_ok) return { tone: 'warn', text: `企业还没有授权使用语音识别：请企业管理员在「${extName.center} → 外部 AI 授权」里开启，否则填表时用不了。` };
  const q = s.quota;
  if (!q) return null;
  if (q.unlimited) return { tone: 'plain', text: '当前套餐的语音转文字不限时长。' };
  const pack = q.pack_remaining > 0 ? `，资源包还剩 ${minutesText(q.pack_remaining)} 分钟` : '';
  if (q.exhausted) {
    return {
      tone: 'warn',
      text: q.limit > 0 ? `本月的 ${minutesText(q.limit)} 分钟已经用完，升级套餐或购买资源包后才能继续用。` : '当前套餐不包含语音转文字，升级套餐或购买资源包后才能用。',
    };
  }
  return { tone: 'plain', text: `本月已用 ${minutesText(q.used)} / ${minutesText(q.limit)} 分钟${pack}。` };
});
</script>

<template>
  <div class="prop-voice-input">
    <PropertyRow label="语音转文字" variant="card">
      <PropertySwitch v-model="enabled" />
    </PropertyRow>
    <div class="prop-voice-input__tip">
      开启后，填表时这一项下方出现「语音输入」，点一下开始说话，说的话转成文字接在已有内容后面。按实际说话的时长计入套餐的「语音转文字」分钟数，停顿不计。
    </div>
    <div v-if="note" class="prop-voice-input__note" :class="{ 'prop-voice-input__note--warn': note.tone === 'warn' }">{{ note.text }}</div>
  </div>
</template>

<style scoped lang="scss">
.prop-voice-input {
  display: flex;
  flex-direction: column;
  gap: 8px;
}

.prop-voice-input__tip {
  font-size: 12px;
  line-height: 1.6;
  color: var(--el-text-color-placeholder);
}

.prop-voice-input__note {
  padding: 6px 10px;
  font-size: 12px;
  line-height: 1.6;
  color: var(--el-text-color-regular);
  background: var(--el-fill-color-light);
  border-radius: 6px;
}

.prop-voice-input__note--warn {
  color: var(--el-color-warning-dark-2);
  background: var(--el-color-warning-light-9);
}
</style>
