<script setup lang="ts">
import { computed, ref } from 'vue';
import { CircleCheckFilled } from '@element-plus/icons-vue';
import { ElMessage, ElMessageBox } from 'element-plus';
import {
  type BindProblem,
  type WeixinBindDto,
  removeWeixinBind,
  saveBindLogin,
} from '@/service/api/weixin-bind';
import { BIND_STEPS, clearDraft, stepNumber, useBindAction } from './bind-flow';
import ProblemBox from './problem-box.vue';
import RestoreMenuButton from './restore-menu-button.vue';

/** 公众号状态：未绑定 / 进行中第 N 步 / 已绑定 */
defineOptions({ name: 'WeixinBindStatusCard' });

const props = defineProps<{
  bind: WeixinBindDto | null;
  loading: boolean;
  loadProblem: BindProblem | null;
  refresh: () => Promise<void>;
}>();
const emit = defineEmits<{ update: [WeixinBindDto]; open: [] }>();

const { busy, problem, run } = useBindAction(props.refresh);
const unbinding = ref(false);
/** 出错的是哪个动作：提示里要写对按钮名 */
const lastAction = ref('自动登录');

const state = computed<'none' | 'doing' | 'done'>(() => {
  if (props.bind?.step === 'done') return 'done';
  return props.bind?.steps.account || props.bind?.steps.credentials ? 'doing' : 'none';
});
const stepNo = computed(() => (props.bind ? stepNumber(props.bind.step) : 1));
const stepName = computed(() => BIND_STEPS[stepNo.value - 1]?.label ?? '');
/** 订阅号跳过第 3 步后的样子：能用，只是没有自动登录 */
const menuOnly = computed(
  () =>
    Boolean(props.bind?.steps.menu) &&
    !props.bind?.steps.domain &&
    props.bind?.account_kind !== 'service',
);
const menuText = computed(() => {
  if (!props.bind?.steps.menu) return '还没有发布';
  return props.bind.menu_mode === 'manual' ? '用你们自己的菜单' : '已发布默认菜单';
});

const unbindText = computed(() => (menuOnly.value ? '解绑' : '放弃绑定'));

/** 菜单恢复成功：上一个动作留下的报错不再相干 */
function onRestored(dto: WeixinBindDto) {
  problem.value = null;
  emit('update', dto);
}

/** 开关等后台确认后才变，失败就保持原样 */
async function toggleLogin(): Promise<boolean> {
  lastAction.value = '自动登录';
  const enabled = !props.bind?.login_enabled;
  const ok = await run(async () => emit('update', await saveBindLogin(enabled)));
  if (ok) ElMessage.success(enabled ? '自动登录已打开' : '自动登录已关闭，员工要自己登录');
  return false;
}

async function unbind() {
  if (busy.value) return;
  try {
    await ElMessageBox.confirm(
      '解绑后，员工从公众号进来要自己输手机号和密码；以后想再绑，要从头走一遍。' +
        '公众号底部的菜单不会自动消失，需要换回原来的菜单，请先取消，点「恢复旧菜单」，或在微信后台自己改。' +
        '二维码和手机端的使用不受影响。',
      '确定解绑公众号？',
      {
        confirmButtonText: '确定解绑',
        cancelButtonText: '取消',
        type: 'warning',
        confirmButtonClass: 'el-button--danger',
      },
    );
  } catch {
    return;
  }
  lastAction.value = state.value === 'done' ? '解绑' : unbindText.value;
  unbinding.value = true;
  const companyId = props.bind?.company_id ?? 0;
  const ok = await run(async () => emit('update', await removeWeixinBind()));
  unbinding.value = false;
  if (ok) {
    clearDraft(companyId);
    ElMessage.success('已经解绑，二维码照常能用');
  }
}
</script>

<template>
  <article v-loading="loading && !bind" class="wxb-card" data-test="bind-card">
    <header class="wxb-card__head">
      <h3>公众号</h3>
      <ElTag v-if="state === 'done'" type="success" data-test="bind-state">已绑定</ElTag>
      <ElTag v-else-if="menuOnly" type="success" data-test="bind-state">菜单已能用</ElTag>
      <ElTag v-else-if="state === 'doing'" type="warning" data-test="bind-state">
        进行中，第 {{ stepNo }} 步
      </ElTag>
      <ElTag v-else-if="bind" type="info" data-test="bind-state">未绑定</ElTag>
    </header>

    <template v-if="loadProblem && !bind">
      <ProblemBox :problem="loadProblem" retry="重新加载" />
      <div class="wxb-card__foot">
        <ElButton type="primary" :loading="loading" data-test="bind-reload" @click="refresh">
          重新加载
        </ElButton>
        <span class="wxb-card__muted">左边的二维码照常能用。</span>
      </div>
    </template>

    <template v-else-if="bind && state === 'none'">
      <p class="wxb-card__lead">有公众号的企业，可以让员工从公众号菜单直接进来，不用每次登录。</p>
      <ul class="wxb-card__points">
        <li>一步一步带着点，复制、粘贴就能完成</li>
        <li>随时可以退出，下次从没做完的那步接着来</li>
        <li>没有公众号也没关系，用二维码就行，功能都一样</li>
      </ul>
      <div class="wxb-card__foot">
        <ElButton type="primary" size="large" data-test="bind-open" @click="emit('open')">
          开始绑定公众号
        </ElButton>
      </div>
    </template>

    <template v-else-if="bind && state === 'doing'">
      <p v-if="menuOnly" class="wxb-card__lead">
        公众号菜单已经能用了，员工点进来用手机号和密码登录。自动登录要已认证的服务号，没有也不影响使用。
      </p>
      <p v-else class="wxb-card__lead">下一步：{{ stepName }}</p>
      <ul v-if="!menuOnly" class="wxb-card__progress">
        <li v-for="item in BIND_STEPS" :key="item.no" :class="{ 'is-done': bind.steps[item.key] }">
          <ElIcon v-if="bind.steps[item.key]"><CircleCheckFilled /></ElIcon>
          <i v-else>{{ item.no }}</i>
          {{ item.label }}
        </li>
      </ul>
      <ProblemBox v-if="problem" :problem="problem" :retry="lastAction" />
      <div class="wxb-card__foot">
        <ElButton v-if="menuOnly" data-test="bind-open" @click="emit('open')">
          换成服务号了，去开自动登录
        </ElButton>
        <ElButton v-else type="primary" size="large" data-test="bind-open" @click="emit('open')">
          接着绑定
        </ElButton>
        <RestoreMenuButton
          v-if="bind.has_menu_backup"
          :refresh="refresh"
          @update="onRestored"
        />
        <ElButton text :loading="unbinding" data-test="bind-remove" @click="unbind">
          {{ unbindText }}
        </ElButton>
      </div>
    </template>

    <template v-else-if="bind">
      <dl class="wxb-card__facts">
        <div>
          <dt>开发者ID(AppID)</dt>
          <dd>{{ bind.appid }}</dd>
        </div>
        <div>
          <dt>公众号菜单</dt>
          <dd>{{ menuText }}</dd>
        </div>
        <div>
          <dt>自动登录</dt>
          <dd>
            <ElSwitch
              :model-value="bind.login_enabled"
              :before-change="toggleLogin"
              :loading="busy && !unbinding"
              aria-label="自动登录"
              data-test="login-switch"
            />
            <span>{{ bind.login_enabled ? '已打开' : '已关闭，员工要自己登录' }}</span>
          </dd>
        </div>
      </dl>
      <p class="wxb-card__muted">
        员工第一次从公众号进入，要输一次手机号和密码，之后自动登录。
      </p>
      <ProblemBox v-if="problem" :problem="problem" :retry="lastAction" />
      <div class="wxb-card__foot">
        <ElButton data-test="bind-open" @click="emit('open')">查看或修改各步骤</ElButton>
        <RestoreMenuButton
          v-if="bind.has_menu_backup"
          :refresh="refresh"
          @update="onRestored"
        />
        <ElButton type="danger" text :loading="unbinding" data-test="bind-remove" @click="unbind">
          解绑
        </ElButton>
      </div>
    </template>
  </article>
</template>
