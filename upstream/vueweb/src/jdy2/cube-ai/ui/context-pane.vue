<script setup lang="ts">
import { computed, onMounted, ref, watch } from 'vue';
import { ElMessage } from 'element-plus';
import { type AiSessionExperts, fetchSessionExperts, saveSessionExperts } from '@/service/api/ai-expert';
import { type AiMemory, fetchMemories, memoryErrorMessage } from '@/service/api/ai-memory';
import { type AiCompanyRulesView, fetchCompanyRules } from '@/service/api/ai-rules';
import DockAttachments from '@/views/ai-studio/modules/dock/dock-attachments.vue';
import DockContext from '@/views/ai-studio/modules/dock/dock-context.vue';
import DockExperts from '@/views/ai-studio/modules/dock/dock-experts.vue';
import DockMemory from '@/views/ai-studio/modules/dock/dock-memory.vue';
import DockRules from '@/views/ai-studio/modules/dock/dock-rules.vue';
import DockSources from '@/views/ai-studio/modules/dock/dock-sources.vue';
import type { StudioApi } from '@/views/ai-studio/composables/use-studio';

/** 专家、对话上下文、附件、规则、记忆、联网资料：和 AI 工作台是同一份，这里翻着看、当场改 */
defineOptions({ name: 'CubeAiContextPane' });

const props = defineProps<{ studio: StudioApi }>();
const emit = defineEmits<{ close: []; quote: [filename: string] }>();

const TABS = [
  { key: 'experts', label: '专家' },
  { key: 'context', label: '对话上下文' },
  { key: 'attachments', label: '附件' },
  { key: 'rules', label: '规则' },
  { key: 'memory', label: '记忆' },
  { key: 'sources', label: '联网资料' },
] as const;
type Tab = (typeof TABS)[number]['key'];

/* eslint-disable-next-line vue/no-setup-props-reactivity-loss -- 同一个会话，不会换 */
const { session, caps, attachments, research, busy, viewOnly, agents, isBlank } = props.studio;
const tab = ref<Tab>('experts');
const experts = ref<AiSessionExperts | null>(null);
const rules = ref<AiCompanyRulesView | null>(null);
const memories = ref<AiMemory[] | null>(null);
const failed = ref<Partial<Record<Tab, boolean>>>({});
const saving = ref(false);
/** 对话上下文那一页自己取数：翻到它、每跑完一轮就加一 */
const contextKey = ref(0);
watch(busy, (now, before) => {
  if (before && !now) contextKey.value += 1;
});

const id = computed(() => session.value?.id ?? 0);
const switchable = computed(() => (experts.value?.locked === undefined ? ['intent', 'clarify'].includes(session.value?.stage ?? '') : !experts.value.locked));
const working = computed(() => agents.value.filter((a) => a.state === 'working' && a.expert_id !== null).map((a) => Number(a.expert_id)));

async function load(key: Tab) {
  if (!id.value) return;
  if (key === 'context') {
    contextKey.value += 1;
    return;
  }
  try {
    if (key === 'experts') experts.value = await fetchSessionExperts(id.value);
    else if (key === 'rules') rules.value = await fetchCompanyRules();
    else if (key === 'memory') memories.value = await fetchMemories(id.value);
    else await props.studio.reloadContext();
    failed.value = { ...failed.value, [key]: false };
  } catch {
    failed.value = { ...failed.value, [key]: true };
  }
}

function pick(key: Tab) {
  tab.value = key;
  void load(key);
}

function onKeydown(e: KeyboardEvent) {
  const step = e.key === 'ArrowRight' ? 1 : e.key === 'ArrowLeft' ? -1 : 0;
  if (!step) return;
  e.preventDefault();
  const at = TABS.findIndex((t) => t.key === tab.value);
  const next = TABS[(at + step + TABS.length) % TABS.length].key;
  pick(next);
  document.getElementById(`cai-tab-${next}`)?.focus();
}

async function saveExperts(payload: { lead_id: number | null; member_ids: number[] }) {
  if (saving.value) return;
  const rerun = switchable.value && !isBlank.value;
  saving.value = true;
  try {
    await saveSessionExperts(id.value, payload);
    await Promise.all([load('experts'), props.studio.reloadAll()]);
  } catch (e) {
    ElMessage.error(memoryErrorMessage(e, '专家没换成，请稍后再试'));
    return;
  } finally {
    saving.value = false;
  }
  if (rerun) {
    emit('close');
    await props.studio.runClarify();
  }
}

onMounted(() => load('experts'));
</script>

<template>
  <div class="cai-pane">
    <div class="cai-pane__bar">
      <div role="tablist" aria-label="资料" class="cai-tabs" @keydown="onKeydown">
        <button
          v-for="t in TABS"
          :id="`cai-tab-${t.key}`"
          :key="t.key"
          type="button"
          role="tab"
          :aria-selected="t.key === tab"
          :tabindex="t.key === tab ? 0 : -1"
          :class="{ 'is-on': t.key === tab }"
          @click="pick(t.key)"
        >
          {{ t.label }}
        </button>
      </div>
    </div>
    <div class="cai-pane__body" role="tabpanel" :aria-labelledby="`cai-tab-${tab}`">
      <div v-if="failed[tab]" class="cai-m">
        这一页没读出来，可能是网络不稳。
        <button type="button" class="cai-link" @click="load(tab)">再试一次</button>
      </div>
      <DockExperts
        v-else-if="tab === 'experts' && experts"
        :team="experts.team"
        :available="experts.available"
        :routing="session?.expert?.routing ?? null"
        :switchable="switchable"
        :busy="busy"
        :readonly="viewOnly"
        :saving="saving"
        :working-ids="working"
        :blank="isBlank"
        @save="saveExperts"
      />
      <DockContext v-else-if="tab === 'context'" kind="studio" :session-id="id" :readonly="viewOnly" :busy="busy" :refresh-key="contextKey" />
      <DockAttachments v-else-if="tab === 'attachments'" :session-id="id" :attachments="attachments" :readonly="viewOnly" @changed="studio.reloadContext()" @quote="(a) => emit('quote', a.filename)" />
      <DockRules v-else-if="tab === 'rules' && rules" :view="rules" :can-manage="caps?.rules.can_manage === true" />
      <DockMemory v-else-if="tab === 'memory' && memories" :session-id="id" :memories="memories" :can-manage="caps?.memory.can_manage === true" :readonly="viewOnly" @changed="load('memory')" />
      <DockSources v-else-if="tab === 'sources'" :notes="research" />
      <div v-else class="cai-m is-think">正在读取…</div>
    </div>
  </div>
</template>
