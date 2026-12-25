<script setup lang="ts">
import { computed, nextTick, onMounted, ref } from 'vue';
import { ElMessage } from 'element-plus';
import {
  type BindMenuDto,
  BindProblem,
  type WeixinBindDto,
  fetchBindMenu,
  publishBindMenu,
} from '@/service/api/weixin-bind';
import { reveal, useBindAction } from '../bind-flow';
import CopyRow from '../copy-row.vue';
import MenuPhone from '../menu-phone.vue';
import OpenPlatformButton from '../open-platform-button.vue';
import ProblemBox from '../problem-box.vue';
import RestoreMenuButton from '../restore-menu-button.vue';
import StepFrame from '../step-frame.vue';

defineOptions({ name: 'BindStepMenu' });

const props = defineProps<{ bind: WeixinBindDto; refresh: () => Promise<void> }>();
const emit = defineEmits<{ update: [WeixinBindDto]; next: []; back: [] }>();

const menu = ref<BindMenuDto | null>(null);
const manual = ref(false);
const confirmed = ref(false);
/** 已经做过这一步：先显示结果，点「重新发布」才再来一遍 */
const redo = ref(!props.bind.steps.menu);
const phones = ref<HTMLElement>();
const loader = useBindAction(props.refresh);
const { busy, problem, run } = useBindAction(props.refresh);

const hasOld = computed(() => Boolean(menu.value?.current.length) && !menu.value?.is_ours);
/** 读不到现在的菜单就没法备份，后台也不会发布：只能重新读取，或者选「不动菜单」 */
const unread = computed(() => {
  if (loader.problem.value) return loader.problem.value;
  if (!menu.value || menu.value.readable) return null;
  const error = menu.value.error;
  if (!error) {
    return new BindProblem({ message: '没能读到公众号现在的菜单', action: '等一分钟再试一次。' });
  }
  // 后台的说明按「发布」写；这时页面上只有「重新读取菜单」，按钮名要对得上
  return new BindProblem({
    message: error.message,
    action: error.action.replaceAll('「发布菜单」', '「重新读取菜单」'),
    code: error.code,
    ip: error.ip,
  });
});

const links = computed(() => {
  const flat = (menu.value?.preview ?? []).flatMap((item) =>
    item.children.length ? item.children : [item],
  );
  const usable = flat.filter((item) => item.url);
  return usable.length
    ? usable
    : [{ name: '手机端首页', url: props.bind.h5_url, children: [] }];
});

async function load() {
  await loader.run(async () => {
    menu.value = await fetchBindMenu();
  });
  // 菜单画在手机示意图的最下面，屏幕矮时要滚一下才看得到新旧区别
  await nextTick();
  if (hasOld.value) reveal(phones.value);
}

async function publish() {
  if (unread.value || (hasOld.value && !confirmed.value)) return;
  const ok = await run(async () => {
    const dto = await publishBindMenu({
      mode: 'default',
      confirm_replace: confirmed.value,
      version: props.bind.version,
    });
    emit('update', dto);
  });
  if (ok) {
    ElMessage.success('菜单已经发布');
    emit('next');
  } else if (problem.value?.code === 'MENU_EXISTS') {
    // 打开页面之后别人又加了菜单：重新读一遍，让用户看着新旧对比再确认
    confirmed.value = false;
    await load();
  }
}

async function useManual() {
  const ok = await run(async () => {
    const dto = await publishBindMenu({
      mode: 'manual',
      confirm_replace: false,
      version: props.bind.version,
    });
    emit('update', dto);
  });
  if (ok) emit('next');
}

function startRedo() {
  redo.value = true;
  load();
}

function switchManual(value: boolean) {
  manual.value = value;
  problem.value = null;
}

onMounted(() => {
  if (redo.value) load();
});
</script>

<template>
  <StepFrame
    v-if="!redo"
    :title="bind.menu_mode === 'manual' ? '菜单由你们自己加' : '菜单已经发布'"
    :lead="
      bind.menu_mode === 'manual'
        ? '公众号的菜单由你们自己管理，我们不会改动。'
        : '员工在公众号底部就能看到。微信更新菜单要几分钟，没看到时重新进一次公众号。'
    "
  >
    <div class="wxb-inline-actions">
      <ElButton data-test="menu-redo" @click="startRedo">
        {{ bind.menu_mode === 'manual' ? '改用默认菜单' : '重新发布' }}
      </ElButton>
      <RestoreMenuButton
        v-if="bind.has_menu_backup"
        :refresh="refresh"
        @update="emit('update', $event)"
      />
    </div>
    <template #footer>
      <ElButton type="primary" size="large" data-test="primary" @click="emit('next')">
        下一步
      </ElButton>
      <ElButton size="large" text @click="emit('back')">上一步</ElButton>
    </template>
  </StepFrame>

  <StepFrame
    v-else-if="manual"
    title="自己在公众号里加链接"
    lead="公众号原来的菜单我们不动。把需要的链接加到你们自己的菜单里就行。"
  >
    <ol class="wxb-todo">
      <li>
        <p>登录微信公众平台，在左侧找到“内容与互动”，进入“自定义菜单”。</p>
        <p class="wxb-todo__hint">找不到时，可在微信公众平台里搜索“自定义菜单”。</p>
        <OpenPlatformButton site="mp" />
      </li>
      <li>
        <p>添加一个菜单，类型选“跳转网页”，把下面的链接粘进去。用得上哪个就加哪个。</p>
        <p class="wxb-todo__hint">原来的菜单不要删，只在后面加。</p>
        <CopyRow v-for="item in links" :key="item.url" :label="item.name" :text="item.url" />
      </li>
      <li><p>在微信里点“保存并发布”。</p></li>
    </ol>
    <ProblemBox v-if="problem" :problem="problem" retry="链接加好了，下一步" />
    <template #footer>
      <ElButton type="primary" size="large" :loading="busy" data-test="primary" @click="useManual">
        链接加好了，下一步
      </ElButton>
      <ElButton size="large" text :disabled="busy" @click="switchManual(false)">
        还是用默认菜单
      </ElButton>
    </template>
  </StepFrame>

  <StepFrame
    v-else
    :title="hasOld ? '换成新菜单，还是保留原来的？' : '给公众号加上这三个菜单'"
    :lead="
      hasOld
        ? '你们的公众号已经有菜单了，请看一下区别。'
        : '员工打开公众号，点底部菜单就能进来办公。'
    "
  >
    <ProblemBox v-if="unread" :problem="unread" retry="重新读取菜单" />
    <div v-else-if="!menu" v-loading="true" class="wxb-menu-loading">
      <p>正在读取公众号现在的菜单…</p>
    </div>
    <template v-else>
      <div v-if="hasOld" class="wxb-note wxb-note--alert" data-test="menu-warning">
        <p><b>先看清楚再点“发布菜单”：所有关注的人看到的菜单都会换成新的，客户也会看到。</b></p>
        <p>先问负责人要不要换。不换，就点“不动菜单，我自己加链接”。</p>
      </div>
      <div ref="phones" class="wxb-phones">
        <template v-if="hasOld">
          <MenuPhone title="现在的菜单" :items="menu.current" muted />
          <span class="wxb-phones__arrow" aria-hidden="true">→</span>
        </template>
        <MenuPhone title="新菜单" :items="menu.preview" />
      </div>
    </template>
    <ProblemBox v-if="problem" :problem="problem" retry="发布菜单" />
    <template #footer>
      <label v-if="hasOld && !unread" class="wxb-confirm" data-test="menu-confirm">
        <ElCheckbox v-model="confirmed" :disabled="busy" />
        <span>
          <b>请先勾选：我知道会替换现有菜单。</b>
          旧菜单会自动备份，随时可以一键恢复。
        </span>
      </label>
      <ElButton
        v-if="unread"
        type="primary"
        size="large"
        :loading="loader.busy.value"
        data-test="menu-reload"
        @click="load"
      >
        重新读取菜单
      </ElButton>
      <ElButton
        v-else
        type="primary"
        size="large"
        :loading="busy"
        :disabled="!menu || (hasOld && !confirmed)"
        data-test="primary"
        @click="publish"
      >
        发布菜单
      </ElButton>
      <ElButton size="large" :disabled="busy" data-test="menu-manual" @click="switchManual(true)">
        不动菜单，我自己加链接
      </ElButton>
      <ElButton size="large" text :disabled="busy" @click="emit('back')">上一步</ElButton>
    </template>
  </StepFrame>
</template>
