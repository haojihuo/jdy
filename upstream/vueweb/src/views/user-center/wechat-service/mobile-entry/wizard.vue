<script setup lang="ts">
import { computed, ref, watch } from 'vue';
import { Check } from '@element-plus/icons-vue';
import type { WeixinBindDto } from '@/service/api/weixin-bind';
import {
  BIND_STEPS,
  type WizardView,
  clearDraft,
  readDraft,
  saveDraft,
  stepNumber,
  toStep,
} from './bind-flow';
import StepAccount from './steps/step-account.vue';
import StepCredentials from './steps/step-credentials.vue';
import StepDomain from './steps/step-domain.vue';
import StepDone from './steps/step-done.vue';
import StepLogin from './steps/step-login.vue';
import StepMenu from './steps/step-menu.vue';

defineOptions({ name: 'WeixinBindWizard' });

const props = defineProps<{ bind: WeixinBindDto; refresh: () => Promise<void> }>();
const emit = defineEmits<{ update: [WeixinBindDto]; exit: [] }>();

/** 刷新页面回到刚才看的那一屏；但不能超过后台认可的进度（订阅号跳过第 3 步的除外） */
function initialView(): WizardView {
  const saved = readDraft(props.bind.company_id).view;
  const skippable = props.bind.step === 3 && props.bind.account_kind !== 'service';
  const limit = skippable ? 5 : stepNumber(props.bind.step);
  if (saved && stepNumber(saved) <= limit) return saved;
  return props.bind.step;
}

const view = ref<WizardView>(initialView());
/** 跳过第 3 步时，后台进度还停在 3，但后面的步骤要能点 */
const reached = ref(Math.max(stepNumber(view.value), stepNumber(props.bind.step)));

const viewNo = computed(() => stepNumber(view.value));

const STEP_VIEWS = {
  1: StepAccount,
  2: StepCredentials,
  3: StepDomain,
  4: StepMenu,
  5: StepLogin,
  done: StepDone,
};
const current = computed(() => STEP_VIEWS[view.value]);

function goto(step: WizardView) {
  if (step === view.value) return;
  // 换步就从那一步的开头看起；同一步里刷新才回到原来的小步
  saveDraft(props.bind.company_id, { view: step, part: undefined });
  view.value = step;
  reached.value = Math.max(reached.value, stepNumber(step));
}

/** 这一步做完：后面已经做过的直接跳过，去第一个没做完的 */
function next() {
  goto(toStep(Math.max(viewNo.value + 1, stepNumber(props.bind.step))));
}

function exit() {
  clearDraft(props.bind.company_id);
  emit('exit');
}

// 换了公众号、被别人解绑时后台进度会倒退，跟着退回去，不能停在一个做不了的步骤上
watch(
  () => [props.bind.steps.account, props.bind.steps.credentials, props.bind.appid] as const,
  ([account, credentials]) => {
    const limit = credentials ? 6 : account ? 2 : 1;
    reached.value = Math.min(reached.value, Math.max(limit, stepNumber(props.bind.step)));
    if (viewNo.value > reached.value) goto(toStep(reached.value));
  },
);
</script>

<template>
  <div class="wxb-wizard" data-test="bind-wizard">
    <header class="wxb-wizard__head">
      <h2>绑定公众号</h2>
      <ElButton v-if="view !== 'done'" text data-test="wizard-exit" @click="exit">
        先退出，下次接着做
      </ElButton>
    </header>

    <ol class="wxb-steps">
      <li
        v-for="item in BIND_STEPS"
        :key="item.no"
        :class="{ 'is-current': viewNo === item.no, 'is-done': bind.steps[item.key] }"
      >
        <button
          type="button"
          :disabled="item.no > reached"
          :aria-current="viewNo === item.no ? 'step' : undefined"
          :data-test="`step-${item.no}`"
          @click="goto(item.no)"
        >
          <i>
            <ElIcon v-if="bind.steps[item.key]"><Check /></ElIcon>
            <template v-else>{{ item.no }}</template>
          </i>
          <span>{{ item.label }}</span>
        </button>
      </li>
    </ol>

    <component
      :is="current"
      :key="view"
      :bind="bind"
      :refresh="refresh"
      @update="emit('update', $event)"
      @next="next"
      @back="goto(toStep(viewNo - 1))"
      @goto="goto"
      @exit="exit"
    />
  </div>
</template>
