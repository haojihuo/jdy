<script setup lang="ts">
import { computed, ref, watch } from 'vue';
import { ElMessage } from 'element-plus';
import { type WeixinBindDto, saveBindCredentials } from '@/service/api/weixin-bind';
import { readDraft, saveDraft, useBindAction } from '../bind-flow';
import CopyRow from '../copy-row.vue';
import GuideSketch from '../guide-sketch.vue';
import OpenPlatformButton from '../open-platform-button.vue';
import ProblemBox from '../problem-box.vue';
import StepFrame from '../step-frame.vue';

defineOptions({ name: 'BindStepCredentials' });

const props = defineProps<{ bind: WeixinBindDto; refresh: () => Promise<void> }>();
const emit = defineEmits<{ update: [WeixinBindDto]; next: []; back: [] }>();

const draft = readDraft(props.bind.company_id);
const part = ref(draft.view === 2 && draft.part === 2 ? 2 : 1);
const appid = ref(draft.appid || props.bind.appid || '');
const secret = ref('');
const appidError = ref('');
const secretError = ref('');
const { busy, problem, run } = useBindAction(props.refresh);

const ipText = computed(() => props.bind.server_ips.join('\n'));
const checkText = computed(() => (problem.value ? '重新检查' : '检查'));
/** 已经存过密码、AppID 也没换，可以不重填 */
const canKeepSecret = computed(
  () => props.bind.appsecret_set && appid.value.trim() === (props.bind.appid ?? ''),
);

watch([part, appid], () => {
  saveDraft(props.bind.company_id, { view: 2, part: part.value, appid: appid.value.trim() });
});

function validate(): boolean {
  const id = appid.value.trim();
  const pwd = secret.value.trim();
  appidError.value = '';
  secretError.value = '';
  if (!id) appidError.value = '请把开发者ID(AppID)粘到这里';
  else if (!/^wx[0-9a-zA-Z]{16}$/.test(id)) {
    appidError.value = '开发者ID(AppID)是 wx 开头的 18 位字母和数字，请重新复制一次';
  }
  if (!pwd && !canKeepSecret.value) {
    secretError.value = props.bind.appsecret_set
      ? '换了开发者ID(AppID)，密码也要重新粘一次'
      : '请把开发者密码(AppSecret)粘到这里';
  } else if (pwd && !/^[0-9a-z]{32}$/i.test(pwd)) {
    secretError.value = '开发者密码(AppSecret)是 32 位字母和数字，请重新复制一次';
  }
  return !appidError.value && !secretError.value;
}

async function check() {
  if (busy.value || !validate()) return;
  const pwd = secret.value.trim();
  const ok = await run(async () => {
    const dto = await saveBindCredentials({
      appid: appid.value.trim(),
      ...(pwd ? { appsecret: pwd } : {}),
      version: props.bind.version,
    });
    emit('update', dto);
  });
  if (!ok) return;
  ElMessage.success('检查通过，开发者信息没问题');
  emit('next');
}
</script>

<template>
  <StepFrame
    v-if="part === 1"
    part="第 1 小步，共 2 小步"
    title="把我们的服务器地址加到微信里"
    lead="复制一串数字，粘到微信后台，微信才允许我们连接你们的公众号。"
  >
    <ol class="wxb-todo">
      <li>
        <p>点下面的按钮，用公众号管理员的微信扫码登录。</p>
        <OpenPlatformButton />
      </li>
      <li>
        <p>在左侧找到“设置与开发”，进入“基本配置”或“开发接口管理”。</p>
        <p class="wxb-todo__hint">
          找不到时，可在微信后台搜索“IP白名单”。如果微信提示搬到了“微信开发者平台”，按提示点过去就行。
        </p>
      </li>
      <li>
        <p>找到“IP白名单”，点右边的“查看”或“修改”，把这串数字粘进去。原来有别的内容不要删，另起一行。</p>
        <CopyRow v-if="ipText" :text="ipText" />
        <p v-else class="wxb-todo__error">暂时没有拿到地址，请刷新页面；还是没有就联系客服。</p>
      </li>
      <li><p>在微信里点“确认修改”。</p></li>
    </ol>
    <template #side>
      <GuideSketch
        :nav="[
          { text: '首页' },
          { text: '内容与互动' },
          { text: '设置与开发', no: 2 },
        ]"
        title="基本配置"
        :rows="[
          { label: '开发者ID', value: 'wx··········' },
          { label: '开发者密码', button: '重置' },
          { label: 'IP白名单', button: '查看', no: 3 },
        ]"
      />
    </template>
    <template #footer>
      <ElButton type="primary" size="large" data-test="primary" @click="part = 2">
        已经加好了，下一步
      </ElButton>
      <ElButton size="large" text @click="emit('back')">上一步</ElButton>
    </template>
  </StepFrame>

  <StepFrame
    v-else
    part="第 2 小步，共 2 小步"
    title="把两串开发者信息粘过来"
    lead="还是刚才微信后台的那个页面，复制两次、粘两次。"
  >
    <ol class="wxb-todo">
      <li>
        <p>找到“开发者ID(AppID)”，复制，粘到这里：</p>
        <ElInput
          v-model="appid"
          size="large"
          maxlength="64"
          placeholder="wx 开头的 18 位"
          aria-label="开发者ID(AppID)"
          autocomplete="off"
          :class="{ 'wxb-input-error': appidError }"
          data-test="appid"
          @input="appidError = ''"
        />
        <p v-if="appidError" class="wxb-todo__error">{{ appidError }}</p>
      </li>
      <li>
        <p>找到“开发者密码(AppSecret)”，点“启用”或“重置”，按微信提示扫码后复制，粘到这里：</p>
        <ElInput
          v-model="secret"
          size="large"
          type="password"
          show-password
          maxlength="128"
          :placeholder="canKeepSecret ? '已经保存过，不改就留空' : '32 位字母和数字'"
          aria-label="开发者密码(AppSecret)"
          autocomplete="new-password"
          :class="{ 'wxb-input-error': secretError }"
          data-test="secret"
          @input="secretError = ''"
          @keyup.enter="check"
        />
        <p v-if="secretError" class="wxb-todo__error">{{ secretError }}</p>
        <p class="wxb-todo__hint">
          点“重置”后旧密码马上作废。如果商城、会员等别的系统也在用这个公众号，请先向对方要现在的密码，不要重置。
        </p>
      </li>
    </ol>
    <ProblemBox v-if="problem" :problem="problem" retry="重新检查" />
    <template #side>
      <GuideSketch
        :nav="[{ text: '首页' }, { text: '内容与互动' }, { text: '设置与开发' }]"
        title="基本配置"
        :rows="[
          { label: '开发者ID(AppID)', value: 'wx··········', no: 1 },
          { label: '开发者密码(AppSecret)', button: '重置', no: 2 },
          { label: 'IP白名单', button: '查看' },
        ]"
      />
    </template>
    <template #footer>
      <ElButton type="primary" size="large" :loading="busy" data-test="primary" @click="check">
        {{ busy ? '正在向微信核对…' : checkText }}
      </ElButton>
      <ElButton size="large" text :disabled="busy" data-test="back" @click="part = 1">
        上一步
      </ElButton>
    </template>
  </StepFrame>
</template>
