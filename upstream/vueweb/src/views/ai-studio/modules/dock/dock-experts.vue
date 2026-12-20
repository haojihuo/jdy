<script setup lang="ts">
import { computed, ref, watch } from 'vue';
import { ElAlert, ElButton, ElOption, ElSelect, ElTag } from 'element-plus';
import { AI_EXPERT_MEMBER_MAX, type AiExpertChoice, type AiExpertTeam } from '@/service/api/ai-expert';
import type { AiStudioExpert } from '@/service/api/ai-studio';

/**
 * 参与专家：一位主专家定总体，子专家各管一块。
 * 目录确认之前可以整体换；确认之后只能再加子专家 —— 已经做好的表单是按原来的专家做的。
 */
defineOptions({ name: 'AiStudioDockExperts' });

const props = defineProps<{
  team: AiExpertTeam | null;
  available: AiExpertChoice[];
  /** 判断依据（把握、理由） */
  routing?: AiStudioExpert['routing'] | null;
  /** 目录还没确认：可以整体换 */
  switchable: boolean;
  busy: boolean;
  readonly?: boolean;
  saving?: boolean;
  /** 正在工作的专家 id */
  workingIds?: number[];
  /** 还没说需求：改了只是先定下来，不会触发重新分析 */
  blank?: boolean;
}>();

const emit = defineEmits<{ (e: 'save', payload: { lead_id: number | null; member_ids: number[] }): void }>();

/** 「不指定」用一个不可能的 id：下拉框不收 null */
const NO_EXPERT = 0;

const editing = ref(false);
const leadId = ref(NO_EXPERT);
const memberIds = ref<number[]>([]);

const lead = computed(() => props.team?.lead ?? null);
const members = computed(() => props.team?.members ?? []);
const nobody = computed(() => !lead.value && !members.value.length);

const confidence = computed(() => Math.round(Number(props.routing?.confidence ?? 0) * 100));
const manual = computed(() => props.routing?.source === 'manual');

/** 已经在团队里的专家可能被停用了，不在可选清单里：补回来，免得下拉框里显示成一串数字 */
const choices = computed<AiExpertChoice[]>(() => {
  const list = [...props.available];
  [lead.value, ...members.value].forEach((e) => {
    if (e && !list.some((c) => c.id === e.expert_id)) list.push({ id: e.expert_id, name: e.name });
  });
  return list;
});

const fixedIds = computed(() => (props.switchable ? [] : members.value.map((m) => m.expert_id)));
const memberChoices = computed(() => choices.value.filter((c) => c.id !== leadId.value));

const dirty = computed(() => {
  const before = members.value.map((m) => m.expert_id).sort().join(',');
  const after = [...memberIds.value].sort().join(',');
  return before !== after || leadId.value !== (lead.value?.expert_id ?? NO_EXPERT);
});

const lockedReason = computed(() => {
  if (props.readonly) return '';
  if (props.busy) return 'AI 正在工作，等这一步完成再调整专家。';
  return '';
});

function begin() {
  leadId.value = lead.value?.expert_id ?? NO_EXPERT;
  memberIds.value = members.value.map((m) => m.expert_id);
  editing.value = true;
}

watch(leadId, (id) => {
  memberIds.value = memberIds.value.filter((m) => m !== id);
});

// 保存成功后父级会换一份新的 team，这时收起编辑
watch(
  () => props.team,
  () => {
    editing.value = false;
  },
);

function save() {
  // 目录确认后原有的子专家不能去掉，前端先补齐，后端还会再判一次
  const ids = [...new Set([...fixedIds.value, ...memberIds.value])].slice(0, AI_EXPERT_MEMBER_MAX);
  emit('save', { lead_id: leadId.value === NO_EXPERT ? null : leadId.value, member_ids: ids });
}
</script>

<template>
  <div class="flex flex-col gap-3">
    <template v-if="!editing">
      <section v-if="nobody" class="dock-card rd-8px p-4">
        <div class="text-14px font-600">{{ blank ? '由 AI 自动匹配专家' : '没有匹配到专家，按通用方式生成' }}</div>
        <p class="mb-0 mt-1 text-13px text-[var(--el-text-color-secondary)] leading-relaxed">
          {{
            blank
              ? '说完需求后，AI 会挑一位主专家定总体，再按涉及的业务配上子专家。你也可以现在就指定。'
              : '如果这是某个行业的专业系统，指定一位专家能把栏目和字段做得更细。'
          }}
        </p>
      </section>

      <section v-if="lead" class="dock-card rd-8px p-3">
        <div class="flex flex-wrap items-center gap-1.5">
          <ElTag size="small" type="primary" effect="dark">主专家</ElTag>
          <span class="text-14px font-600">{{ lead.name }}</span>
          <span v-if="workingIds?.includes(lead.expert_id)" class="dock-working text-12px">正在工作</span>
          <span class="ml-auto text-12px text-[var(--el-text-color-secondary)]">
            {{ manual ? '你指定的' : confidence ? `匹配把握 ${confidence}%` : '' }}
          </span>
        </div>
        <p v-if="routing?.system_type || routing?.reason" class="mb-0 mt-1.5 text-13px text-[var(--el-text-color-secondary)] leading-relaxed">
          <template v-if="routing?.system_type">判断这是一套{{ routing.system_type }}。</template>{{ routing?.reason }}
        </p>
        <p class="mb-0 mt-1 text-12px text-[var(--el-text-color-secondary)]">负责总体规划和目录</p>
      </section>

      <section v-for="m in members" :key="m.expert_id" class="dock-card rd-8px p-3">
        <div class="flex flex-wrap items-center gap-1.5">
          <ElTag size="small" type="info" effect="plain">子专家</ElTag>
          <span class="text-14px font-600">{{ m.name }}</span>
          <span v-if="workingIds?.includes(m.expert_id)" class="dock-working text-12px">正在工作</span>
        </div>
        <p v-if="m.scope && m.scope !== m.name" class="mb-0 mt-1 text-13px">负责：{{ m.scope }}</p>
        <p v-if="m.reason" class="mb-0 mt-0.5 text-13px text-[var(--el-text-color-secondary)] leading-relaxed">{{ m.reason }}</p>
      </section>

      <div v-if="!readonly && available.length" class="flex flex-wrap items-center gap-2">
        <ElButton size="small" :disabled="busy || (!switchable && members.length >= AI_EXPERT_MEMBER_MAX)" @click="begin">
          {{ switchable ? (nobody ? '指定专家' : '调整专家') : '添加子专家' }}
        </ElButton>
        <span class="min-w-0 flex-1 text-12px text-[var(--el-text-color-secondary)] leading-relaxed">
          {{ lockedReason || (switchable ? '' : '目录已经确认，主专家不能再换，可以再加子专家。') }}
        </span>
      </div>
    </template>

    <section v-else class="dock-card flex flex-col gap-3 rd-8px p-3">
      <label class="flex flex-col gap-1.5 text-13px">
        <span class="font-600">主专家</span>
        <ElSelect v-model="leadId" :disabled="!switchable" filterable>
          <ElOption :value="NO_EXPERT" :label="blank ? '由 AI 自动匹配' : '不用专家，通用生成'" />
          <ElOption v-for="c in choices" :key="c.id" :value="c.id" :label="c.name">
            <span>{{ c.name }}</span>
            <span v-if="c.description" class="ml-2 text-12px text-[var(--el-text-color-secondary)]">{{ c.description }}</span>
          </ElOption>
        </ElSelect>
      </label>
      <label class="flex flex-col gap-1.5 text-13px">
        <span class="font-600">子专家（最多 {{ AI_EXPERT_MEMBER_MAX }} 位）</span>
        <ElSelect v-model="memberIds" multiple filterable :multiple-limit="AI_EXPERT_MEMBER_MAX" placeholder="可以不选">
          <ElOption v-for="c in memberChoices" :key="c.id" :value="c.id" :label="c.name" :disabled="fixedIds.includes(c.id)">
            <span>{{ c.name }}</span>
            <span v-if="c.description" class="ml-2 text-12px text-[var(--el-text-color-secondary)]">{{ c.description }}</span>
          </ElOption>
        </ElSelect>
      </label>
      <ElAlert
        v-if="switchable && !blank"
        type="info"
        :closable="false"
        title="保存后会按新的专家重新分析一遍需求，之前答过的问题要重新确认。"
      />
      <div class="flex justify-end gap-1">
        <ElButton size="small" @click="editing = false">取消</ElButton>
        <ElButton size="small" type="primary" :loading="saving" :disabled="busy || !dirty" @click="save">保存</ElButton>
      </div>
    </section>
  </div>
</template>

<style scoped>
.dock-card {
  border: 1px solid var(--el-border-color-lighter);
  background: var(--el-bg-color);
}
.dock-working {
  color: var(--el-color-success);
}
</style>
