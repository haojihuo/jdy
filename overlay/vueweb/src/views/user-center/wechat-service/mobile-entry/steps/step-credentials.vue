<script setup lang="ts">
import { computed, ref, watch } from 'vue';
import { ElMessage } from 'element-plus';
import { type WeixinBindDto, saveBindCredentials } from '@/service/api/weixin-bind';
import { readDraft, saveDraft, useBindAction } from '../bind-flow';
import BindAt from '../bind-at.vue';
import CopyRow from '../copy-row.vue';
import GuideShot from '../guide-shot.vue';
import OpenPlatformButton from '../open-platform-button.vue';
import ProblemBox from '../problem-box.vue';
import StepFrame from '../step-frame.vue';

defineOptions({ name: 'BindStepCredentials' });

const props = defineProps<{ bind: WeixinBindDto; refresh: () => Promise<void> }>();
const emit = defineEmits<{ update: [WeixinBindDto]; next: []; back: [] }>();

const draft = readDraft(props.bind.company_id);
/** 1 找到公众号，2 加 IP，3 复制 AppID，4 拿 AppSecret 并检查 */
const part = ref(draft.view === 2 ? Math.min(4, Math.max(1, Number(draft.part) || 1)) : 1);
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

function validateAppid(): boolean {
  const id = appid.value.trim();
  appidError.value = '';
  if (!id) appidError.value = '请把 AppID 粘到这里';
  else if (!/^wx[0-9a-zA-Z]{16}$/.test(id)) {
    appidError.value = 'AppID 是 wx 开头的 18 位字母和数字，请重新复制一次';
  }
  return !appidError.value;
}

function validateSecret(): boolean {
  const pwd = secret.value.trim();
  secretError.value = '';
  if (!pwd && !canKeepSecret.value) {
    secretError.value = props.bind.appsecret_set
      ? '换了 AppID，AppSecret 也要重新粘一次'
      : '请把 AppSecret 粘到这里';
  } else if (pwd && !/^[0-9a-z]{32}$/i.test(pwd)) {
    secretError.value = 'AppSecret 是 32 位字母和数字，请重新复制一次';
  }
  return !secretError.value;
}

function toSecret() {
  if (validateAppid()) part.value = 4;
}

async function check() {
  if (busy.value) return;
  if (!validateAppid()) {
    part.value = 3;
    return;
  }
  if (!validateSecret()) return;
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
  ElMessage.success('检查通过，AppID 和 AppSecret 没问题');
  emit('next');
}
</script>

<template>
  <StepFrame
    v-if="part === 1"
    part="第 1 小步，共 4 小步"
    title="登录微信开发者平台，找到你们的公众号"
    lead="要用的几样东西都在这个网站里。请公众号管理员带着手机在旁边，等会儿要扫几次码。"
  >
    <ol class="wxb-todo">
      <li class="has-shot">
        <div>
          <p><BindAt site="us" />点下面的按钮，会打开一个新网页。在新网页里点“前往使用”。</p>
          <OpenPlatformButton site="developer" />
          <p class="wxb-todo__hint">没看到“前往使用”，就点右上角的“登录”。三个网站各占浏览器最上面的一个标签，都不要关。</p>
        </div>
        <GuideShot name="01-home" />
      </li>
      <li class="has-shot">
        <div>
          <p><BindAt site="developer" />出现二维码后，让公众号管理员用自己的微信扫一扫，在手机上确认登录。</p>
        </div>
        <GuideShot name="02-login-scan" />
      </li>
      <li class="has-shot">
        <div>
          <p><BindAt site="developer" />登录后往下找到“我的业务”，点“服务号”。</p>
          <p class="wxb-todo__hint">你们的是订阅号，就点“公众号”。</p>
        </div>
        <GuideShot name="03-pick-service" />
      </li>
      <li class="has-shot">
        <div>
          <p><BindAt site="developer" />看右上角的名字，是不是要绑定的那个公众号。不是的话，点它换成对的。</p>
          <p class="wxb-todo__hint">能看到“基础信息”和“AppID”，就说明找对地方了。这个网页先别关，后面还要用。</p>
        </div>
        <GuideShot name="04a-switch" />
      </li>
    </ol>
    <template #footer>
      <ElButton type="primary" size="large" data-test="primary" @click="part = 2">
        找到了，下一步
      </ElButton>
      <ElButton size="large" text @click="emit('back')">上一步</ElButton>
    </template>
  </StepFrame>

  <StepFrame
    v-else-if="part === 2"
    part="第 2 小步，共 4 小步"
    title="告诉微信：允许我们的服务器连接"
    lead="把下面这串数字（我们服务器的地址，叫 IP）加进微信的允许名单，微信叫它“IP白名单”。加进去，微信才让我们的系统连接。"
  >
    <div class="wxb-note wxb-note--alert" data-test="ip-warning">
      <p><b>先看清楚再点“确定”：输入框里原来有内容的，一个字都不要删。</b></p>
      <p>删了，别的系统可能会停。先截图留底，再把我们的加在最后。</p>
    </div>
    <ol class="wxb-todo">
      <li>
        <p><BindAt site="us" />先点“复制”：</p>
        <CopyRow v-if="ipText" :text="ipText" />
        <p v-else class="wxb-todo__error">暂时没有拿到地址，请刷新页面；还是没有就联系客服。</p>
      </li>
      <li class="has-shot">
        <div>
          <p><BindAt site="developer" />回到刚才的“基础信息”页，往下找到“开发密钥”，在“API IP白名单”这一行点“编辑”。</p>
          <p class="wxb-todo__hint">
            网页关掉了，就点下面的按钮重新登录，再像第 1 小步那样找到公众号。
          </p>
          <OpenPlatformButton site="developer" />
        </div>
        <GuideShot name="04b-ip-edit" />
      </li>
      <li class="has-shot">
        <div><p><BindAt site="developer" />又会出现一个二维码，让公众号管理员用微信扫一扫，同意修改。</p></div>
        <GuideShot name="05-ip-scan" />
      </li>
      <li class="has-shot">
        <div>
          <p><BindAt site="developer" />先看输入框里有没有原来的内容，下面几种只做一种：</p>
          <ul class="wxb-cases">
            <li><b>是空的：</b>直接粘贴，点“确定”。</li>
            <li><b>已经有我们这一串：</b>不用再加，点“取消”。</li>
            <li><b>已经有好几个别的：</b>照它们原来的隔开方式，把我们的加在最后，核对后点“确定”。</li>
            <li><b>只有一个别的，或者看不出怎么隔开：</b>点“取消”，截图问客服。</li>
          </ul>
          <p class="wxb-todo__hint">
            截图时不要把 AppSecret 截进去。
          </p>
        </div>
        <GuideShot name="06-ip-fill" />
      </li>
    </ol>
    <template #footer>
      <ElButton type="primary" size="large" data-test="primary" @click="part = 3">
        已经加好了，下一步
      </ElButton>
      <ElButton size="large" text data-test="back" @click="part = 1">上一步</ElButton>
    </template>
  </StepFrame>

  <StepFrame
    v-else-if="part === 3"
    part="第 3 小步，共 4 小步"
    title="把 AppID 复制过来"
    lead="AppID 是公众号的编号，我们靠它认出是哪个公众号。"
  >
    <ol class="wxb-todo">
      <li class="has-shot">
        <div>
          <p><BindAt site="developer" />还是“基础信息”那个网页，找到“AppID”，点它右边的小图标，就复制好了。</p>
          <OpenPlatformButton site="developer" />
        </div>
        <GuideShot name="04-base-info" />
      </li>
      <li>
        <p><BindAt site="us" />粘到这里：</p>
        <ElInput
          v-model="appid"
          size="large"
          maxlength="64"
          placeholder="wx 开头的 18 位"
          aria-label="AppID"
          autocomplete="off"
          :class="{ 'wxb-input-error': appidError }"
          data-test="appid"
          @input="appidError = ''"
          @keyup.enter="toSecret"
        />
        <p v-if="appidError" class="wxb-todo__error">{{ appidError }}</p>
      </li>
    </ol>
    <template #footer>
      <ElButton type="primary" size="large" data-test="primary" @click="toSecret">
        粘好了，下一步
      </ElButton>
      <ElButton size="large" text data-test="back" @click="part = 2">上一步</ElButton>
    </template>
  </StepFrame>

  <StepFrame
    v-else
    part="第 4 小步，共 4 小步"
    title="把 AppSecret 复制过来"
    lead="AppSecret 相当于公众号的密码，有了它我们才能连上。不要发给别人。"
  >
    <div class="wxb-note wxb-note--alert" data-test="secret-warning">
      <p><b>先看清楚再点“重置”：点了以后，旧的 AppSecret 就不能用了。</b></p>
      <p>商城、小程序后台、客服等别的系统如果在用旧的，会停掉。动手前先选一种：</p>
      <ul class="wxb-cases">
        <li><b>① 手里有正在用的 AppSecret：</b>不要重置，跳过 1～4，直接做第 5 条。</li>
        <li>
          <b>② 确定没有接别的系统：</b>从第 1 条开始。点了“重置”以后，要一口气做到“检查通过”。
        </li>
        <li>
          <b>③ 接着别的系统但找不到 AppSecret，或者不清楚有没有接：先停下，不要点“重置”。</b>
          点右上方的“先退出，下次接着做”，去问做那个系统的公司或同事要。要不到，就约好两边同时换新的，再动手。
        </li>
      </ul>
    </div>
    <ol class="wxb-todo">
      <li class="has-shot">
        <div>
          <p><BindAt site="developer" />还是“基础信息”那个网页，在“AppSecret”这一行点“重置”。</p>
          <p class="wxb-todo__hint">旁边的“冻结”不要点。</p>
          <OpenPlatformButton site="developer" />
        </div>
        <GuideShot name="04c-secret-reset" />
      </li>
      <li class="has-shot">
        <div><p><BindAt site="developer" />微信会再问一次，点绿色的“重置”。</p></div>
        <GuideShot name="07-secret-confirm" />
      </li>
      <li class="has-shot">
        <div><p><BindAt site="developer" />出现二维码，让公众号管理员用微信扫一扫，同意重置。</p></div>
        <GuideShot name="08-secret-scan" />
      </li>
      <li class="has-shot">
        <div>
          <p><BindAt site="developer" />新的 AppSecret 出来了，<b>它只显示这一次</b>。只复制 AppSecret 这一行，AppID 不用再复制。</p>
          <p><b>先别点“完成”，窗口也别关。</b></p>
        </div>
        <GuideShot name="09-secret-copy" />
      </li>
      <li>
        <p><BindAt site="us" />粘到这里，再点下面的“检查”。显示一串黑点是正常的。</p>
        <ElInput
          v-model="secret"
          size="large"
          type="password"
          show-password
          maxlength="128"
          :placeholder="canKeepSecret ? '已经保存过，不改就留空' : '32 位字母和数字'"
          aria-label="AppSecret"
          autocomplete="new-password"
          :class="{ 'wxb-input-error': secretError }"
          data-test="secret"
          @input="secretError = ''"
          @keyup.enter="check"
        />
        <p v-if="secretError" class="wxb-todo__error">{{ secretError }}</p>
        <p class="wxb-todo__hint">
          这次用的 AppID 是 {{ appid.trim() || '（还没有填）' }}
          <ElButton link type="primary" :disabled="busy" data-test="edit-appid" @click="part = 3">
            不对，去改
          </ElButton>
        </p>
      </li>
      <li>
        <p><BindAt site="developer" />看到“检查通过”以后，再回微信点“完成”。没通过就先别关微信的窗口，重新复制一次再检查。</p>
        <p class="wxb-todo__hint">选 ① 的没有这个窗口，不用做这一条；没通过就找给你 AppSecret 的人核对，不要自己点“重置”。</p>
      </li>
    </ol>
    <ProblemBox v-if="problem" :problem="problem" retry="重新检查" />
    <template #footer>
      <ElButton type="primary" size="large" :loading="busy" data-test="primary" @click="check">
        {{ busy ? '正在向微信核对…' : checkText }}
      </ElButton>
      <ElButton size="large" text :disabled="busy" data-test="back" @click="part = 3">
        上一步
      </ElButton>
    </template>
  </StepFrame>
</template>
