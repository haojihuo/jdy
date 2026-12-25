<script setup lang="ts">
import { computed, nextTick, ref } from 'vue';
import {
  type BindAccountKind,
  type WeixinBindDto,
  saveBindAccount,
} from '@/service/api/weixin-bind';
import { reveal, useBindAction } from '../bind-flow';
import OpenPlatformButton from '../open-platform-button.vue';
import ProblemBox from '../problem-box.vue';
import StepFrame from '../step-frame.vue';

defineOptions({ name: 'BindStepAccount' });

const props = defineProps<{ bind: WeixinBindDto; refresh: () => Promise<void> }>();
const emit = defineEmits<{ update: [WeixinBindDto]; next: []; exit: [] }>();

type Choice = BindAccountKind | 'none';

const OPTIONS: Array<{ value: Choice; title: string; desc: string }> = [
  {
    value: 'service',
    title: '有，是已认证的服务号',
    desc: '最合适，员工点菜单进来能自动登录',
  },
  {
    value: 'subscription',
    title: '有，是订阅号',
    desc: '还没认证的服务号也选这个',
  },
  { value: 'unsure', title: '有，但不确定是哪种', desc: '告诉您在哪里看' },
  { value: 'none', title: '没有公众号', desc: '不用专门去申请，直接用二维码' },
];

const choice = ref<Choice | ''>(props.bind.account_kind ?? '');
const { busy, problem, run } = useBindAction(props.refresh);

const primaryText = computed(() => {
  if (choice.value === 'none') return '好的，直接用二维码';
  if (choice.value === 'subscription') return '知道了，继续绑定';
  return '下一步';
});

const notes = ref<HTMLElement>();
/** 选完以后说明出现在选项下面，屏幕矮时滚到眼前 */
async function choose(value: Choice) {
  choice.value = value;
  await nextTick();
  reveal(notes.value?.querySelector('.wxb-note'));
}

async function submit() {
  const kind = choice.value;
  if (!kind) return;
  if (kind === 'none') {
    emit('exit');
    return;
  }
  const ok = await run(async () => emit('update', await saveBindAccount(kind)));
  if (ok) emit('next');
}
</script>

<template>
  <StepFrame
    title="你们有微信公众号吗？"
    lead="选一个最接近的。绑不绑公众号，手机端的功能都一样能用。"
  >
    <div class="wxb-choices" role="radiogroup" aria-label="公众号类型">
      <button
        v-for="item in OPTIONS"
        :key="item.value"
        type="button"
        role="radio"
        class="wxb-choice"
        :class="{ 'is-active': choice === item.value }"
        :aria-checked="choice === item.value"
        :data-test="`kind-${item.value}`"
        @click="choose(item.value)"
      >
        <i class="wxb-choice__dot"></i>
        <span>
          <b>{{ item.title }}</b>
          <small>{{ item.desc }}</small>
        </span>
      </button>
    </div>

    <div ref="notes">
      <div v-if="choice === 'subscription'" class="wxb-note wxb-note--warn">
        <p>
          订阅号也能绑，但微信不给订阅号开放自动登录，员工每次可能要自己输手机号和密码。后面有的步骤在微信里会找不到，可以跳过。
        </p>
        <p>如果嫌麻烦，直接把二维码发给员工，效果差不多。</p>
      </div>
      <div v-else-if="choice === 'unsure'" class="wxb-note">
        <p>
          点下面的按钮，用公众号管理员的微信扫码登录微信公众平台。在左侧找到“设置与开发”，点它下面的“账号设置”，看“类型”和“认证情况”两行。
        </p>
        <p>写着“服务号”并且已经认证，就回来选第一个。实在看不明白，也可以直接点“下一步”。</p>
        <OpenPlatformButton site="mp" />
      </div>
      <div v-else-if="choice === 'none'" class="wxb-note wxb-note--ok" data-test="none-tip">
        <p>没有公众号完全不影响使用。把本企业的二维码或链接发给员工，扫码就能登录办公。</p>
      </div>
    </div>

    <ProblemBox v-if="problem" :problem="problem" :retry="primaryText" />
    <template #footer>
      <ElButton
        type="primary"
        size="large"
        :disabled="!choice"
        :loading="busy"
        data-test="primary"
        @click="submit"
      >
        {{ primaryText }}
      </ElButton>
      <ElButton v-if="choice === 'subscription'" size="large" text @click="emit('exit')">
        不绑了，直接用二维码
      </ElButton>
    </template>
  </StepFrame>
</template>
