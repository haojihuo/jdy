/**
 * 语音输入（语音转文字）的前端锚点补丁。由 overlay/patch-upstream.mjs 的分文件加载器加载。
 *
 * 做两件事（组件、接口、录音分句全是 overlay 新增文件 views/voice-input/**、service/api/voice-input.ts）：
 *   1. 运行态：单行文本 / 多行文本下方挂 VoiceInputBar（字段没开 specialSettings.voiceInput 时不渲染任何东西）。
 *      锚在「未知字段类型」那一行后面，和 AI 小工具的 AiBindingBar 同一个锚点、排在它前面（紧挨输入框）。
 *   2. 设计器：组件属性面板加「语音输入」分组（只对单行文本、多行文本显示），放在「字段关联」之前。
 *
 * 改动清单（「语音输入动了上游哪里」的权威答案）：
 *   vueweb/src/views/form-designer/modules/runtime/runtime-field.vue                              +1 行 import、+1 行模板
 *   vueweb/src/views/form-designer/modules/properties/panels/component-properties-panel.vue      +2 行 import、+1 个 PropertySection
 *
 * 后端没有动上游：接口在 ai-service（/api/v1/ai/speech/*），经网关原有的 /api/v1/ai-generator 透传。
 */
export default function ({ vueweb, path, patch }) {
  if (!vueweb) return;

  const runtimeField = path.join(vueweb, 'src/views/form-designer/modules/runtime/runtime-field.vue');
  patch({
    file: runtimeField,
    marker: 'voice-input-bar.vue',
    anchor: "import { runtimeRegistry } from './runtime-registry';",
    insert: "\nimport VoiceInputBar from '@/views/voice-input/runtime/voice-input-bar.vue';",
  });
  patch({
    file: runtimeField,
    marker: '<VoiceInputBar',
    anchor: '<span v-else class="form-runtime-field--unknown">未知字段类型：{{ field.type }}</span>',
    insert:
      '\n  <VoiceInputBar v-if="runtimeComponent" :field="field" :mode="mode" :value="resolvedModel" :readonly="runtimeReadonly" :disabled="runtimeDisabled" @update="resolvedModel = $event" />',
  });

  const propsPanel = path.join(vueweb, 'src/views/form-designer/modules/properties/panels/component-properties-panel.vue');
  patch({
    file: propsPanel,
    marker: 'prop-voice-input.vue',
    anchor: "import PropSubformWidth from '../common/prop-subform-width.vue';",
    insert: "\nimport PropVoiceInput from '@/views/voice-input/designer/prop-voice-input.vue';\nimport { fieldSupportsVoiceInput } from '@/views/voice-input/shared/voice';",
  });
  patch({
    file: propsPanel,
    marker: '<PropVoiceInput',
    anchor: '    <PropertySection v-if="showRelationSection" title="字段关联">',
    insert:
      '    <PropertySection v-if="fieldSupportsVoiceInput(props.selectedField)" title="语音输入">\n' +
      '      <PropVoiceInput :field="props.selectedField" :update-value="updateValue" />\n' +
      '    </PropertySection>\n\n',
    before: true,
  });
}
