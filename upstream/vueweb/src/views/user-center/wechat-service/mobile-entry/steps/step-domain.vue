<script setup lang="ts">
import { ref, watch } from 'vue';
import { UploadFilled } from '@element-plus/icons-vue';
import { BindProblem, type WeixinBindDto, saveBindDomainFile } from '@/service/api/weixin-bind';
import { readDraft, saveDraft, useBindAction } from '../bind-flow';
import BindAt from '../bind-at.vue';
import CopyRow from '../copy-row.vue';
import GuideShot from '../guide-shot.vue';
import OpenPlatformButton from '../open-platform-button.vue';
import ProblemBox from '../problem-box.vue';
import StepFrame from '../step-frame.vue';

defineOptions({ name: 'BindStepDomain' });

const props = defineProps<{ bind: WeixinBindDto; refresh: () => Promise<void> }>();
const emit = defineEmits<{ update: [WeixinBindDto]; next: []; back: [] }>();

function initialPart(): number {
  const draft = readDraft(props.bind.company_id);
  if (draft.view === 3 && draft.part) {
    return draft.part === 3 && !props.bind.steps.domain ? 2 : draft.part;
  }
  return props.bind.steps.domain ? 3 : 1;
}

const part = ref(initialPart());
const dragging = ref(false);
const fileInput = ref<HTMLInputElement | null>(null);
const { busy, problem, run } = useBindAction(props.refresh);

watch(part, (value) => {
  problem.value = null;
  saveDraft(props.bind.company_id, { view: 3, part: value });
});

/** 同一个文件下载两次，浏览器会起名「MP_verify_xxx (1).txt」，去掉尾巴就是原名 */
function originalName(name: string): string {
  return name.trim().replace(/\s*\(\d+\)(?=\.txt$)/i, '');
}

async function readFile(file: File): Promise<{ filename: string; content: string }> {
  const filename = originalName(file.name);
  if (!/^MP_verify_[A-Za-z0-9]{1,64}\.txt$/.test(filename)) {
    throw new BindProblem({
      message: `“${file.name.slice(0, 60)}”不是微信给的校验文件`,
      action: '要的是在“网页授权域名”弹窗里下载的文件，名字以 MP_verify_ 开头、以 .txt 结尾，不要改名。',
    });
  }
  const content = file.size <= 1024 ? (await file.text()).trim() : '';
  if (!/^[A-Za-z0-9]+$/.test(content)) {
    throw new BindProblem({
      message: '这个文件的内容不对，可能被打开修改过',
      action: '回到微信的“网页授权域名”弹窗，重新下载一次，不要打开编辑。',
    });
  }
  return { filename, content };
}

async function upload(file: File | undefined) {
  if (!file) return;
  const ok = await run(async () => {
    const { filename, content } = await readFile(file);
    emit('update', await saveBindDomainFile(filename, content));
  });
  if (ok) part.value = 3;
}

function onPick(event: Event) {
  const input = event.target as HTMLInputElement;
  const file = input.files?.[0];
  // 清空后再选同一个文件也能触发
  input.value = '';
  upload(file);
}

function onDrop(event: DragEvent) {
  dragging.value = false;
  upload(event.dataTransfer?.files?.[0]);
}
</script>

<template>
  <StepFrame
    v-if="part === 1"
    part="第 1 小步，共 3 小步"
    title="在微信里下载一个小文件"
    lead="这一步换一个网站：微信公众平台。微信要用这个小文件（微信叫校验文件），确认域名是你们同意用的。域名就是网址。"
  >
    <ol class="wxb-todo">
      <li>
        <p><BindAt site="us" />点下面的按钮打开微信公众平台，用公众号管理员的微信扫码登录。看一眼登录的是不是要绑定的那个公众号。</p>
        <p class="wxb-todo__hint">微信开发者平台那边如果还开着 AppSecret 的窗口，现在可以点“完成”了。</p>
        <OpenPlatformButton site="mp" />
      </li>
      <li class="has-shot">
        <div>
          <p><BindAt site="mp" />左侧找到“设置与开发”，点它下面的“账号设置”，再点上方的“功能设置”。</p>
          <p>拉到最下面，找到“网页授权域名”，点右边的“设置”。</p>
          <p class="wxb-todo__hint">上面的“业务域名”“JS接口安全域名”不要点。真实页面的内容比图上多，往下找就能看到。</p>
        </div>
        <GuideShot name="10-mp-settings" />
      </li>
      <li class="has-shot">
        <div>
          <p><BindAt site="mp" />弹出的窗口里有一段文字，点其中的“点击下载”，把文件存到电脑上。文件名以 MP_verify_ 开头。</p>
          <p class="wxb-todo__hint">
            文件一般在电脑的“下载”文件夹里，不要打开修改。先不要点“保存”，窗口也别关，等会儿还要用。
          </p>
        </div>
        <GuideShot name="11-mp-domain" />
      </li>
    </ol>
    <div class="wxb-note" data-test="domain-missing">
      <p>
        找不到“网页授权域名”：先确认登录的是要绑定的公众号，已经点了“功能设置”，并且拉到了最下面。
      </p>
      <p v-if="bind.account_kind === 'service'">
        都对还是没有，先停下，截图问客服（不要把 AppSecret 截进去）。
      </p>
      <p v-else>
        都对还是没有，可能是微信没有给这个公众号开放，点“微信里没有这一项，先跳过”。已经认证过的服务号先别跳过，截图问客服（不要把
        AppSecret 截进去）。
      </p>
    </div>
    <template #footer>
      <ElButton type="primary" size="large" data-test="primary" @click="part = 2">
        文件下载好了，下一步
      </ElButton>
      <ElButton
        v-if="bind.account_kind !== 'service'"
        size="large"
        data-test="skip-domain"
        @click="emit('next')"
      >
        微信里没有这一项，先跳过
      </ElButton>
      <ElButton size="large" text @click="emit('back')">上一步</ElButton>
    </template>
  </StepFrame>

  <StepFrame
    v-else-if="part === 2"
    part="第 2 小步，共 3 小步"
    title="把刚下载的文件放到这里"
    lead="文件一般在电脑的“下载”文件夹里。放进来就自动保存和检查，不用点别的。"
  >
    <div
      class="wxb-drop"
      :class="{ 'is-dragging': dragging, 'is-busy': busy }"
      data-test="drop"
      @dragover.prevent="dragging = true"
      @dragleave.prevent="dragging = false"
      @drop.prevent="onDrop"
    >
      <ElIcon class="wxb-drop__icon"><UploadFilled /></ElIcon>
      <p>{{ busy ? '正在保存并检查…' : '把 MP_verify_ 开头的文件拖到这里，或者' }}</p>
      <ElButton
        type="primary"
        size="large"
        :loading="busy"
        data-test="primary"
        @click="fileInput?.click()"
      >
        选择文件
      </ElButton>
      <input
        ref="fileInput"
        type="file"
        accept=".txt,text/plain"
        hidden
        data-test="file"
        @change="onPick"
      />
    </div>
    <ProblemBox v-if="problem" :problem="problem" retry="选择文件" />
    <template #footer>
      <ElButton size="large" text :disabled="busy" @click="part = 1">上一步</ElButton>
    </template>
  </StepFrame>

  <StepFrame
    v-else
    part="第 3 小步，共 3 小步"
    title="文件没问题，回微信填域名并保存"
    lead="还是刚才“网页授权域名”那个窗口。"
  >
    <div class="wxb-note wxb-note--alert" data-test="domain-warning">
      <p><b>先看清楚再点“保存”：“域名1”里已经有内容的，不要删，也不要改。</b></p>
      <p>改了，别的系统可能会停。先截图留底。</p>
      <p>
        微信规定<b>一个月最多保存 5 次</b>。先看窗口里的“本月剩余保存次数”，是 0 就别点了，点右上方的“先退出，下次接着做”，下个月再来。
      </p>
    </div>
    <ol class="wxb-todo">
      <li>
        <p><BindAt site="us" />先点“复制”，这是要填到微信里的域名：</p>
        <CopyRow :text="bind.auth_domain" />
        <p class="wxb-todo__hint">原样粘贴就行，前面不要加 https://，后面不要加斜杠。</p>
      </li>
      <li class="has-shot">
        <div>
          <p><BindAt site="mp" />回到那个窗口，先看“域名1”。</p>
          <ul class="wxb-cases">
            <li><b>是空的：</b>粘到“域名1”里，跳过第 3 条。</li>
            <li><b>已经有内容：</b>不要动它，直接做第 3 条。</li>
          </ul>
          <p class="wxb-todo__hint">
            窗口关了，就点下面的按钮，像第 1 小步那样重新打开。窗口里的文件名如果和刚才下载的不一样，就重新下载，再点最下面的“重新放文件”。
          </p>
          <OpenPlatformButton site="mp" />
        </div>
        <GuideShot name="11b-mp-domain-save" />
      </li>
      <li class="has-shot">
        <div>
          <p><BindAt site="mp" /><b>“域名1”已经有内容的才做这一条：</b>点输入框右边的“+”，把我们的域名粘到新出来的框里。</p>
          <p class="wxb-todo__hint">
            没有“+”，或者两个框都有内容，就停下，点“取消”，截图问客服（不要把 AppSecret 截进去）。
          </p>
        </div>
        <GuideShot name="12-mp-domain-add" />
      </li>
      <li>
        <p><BindAt site="mp" />核对一遍：原来的没有变，我们的没有写错，剩余次数不是 0。都对了，点一次“保存”。</p>
        <p class="wxb-todo__hint">
          “强制https校验”保持原样，不用动。保存失败不要连着点：失败算不算一次，微信没有写明。等一分钟，看好剩余次数，只再试一次；还不行就截图问客服。
        </p>
      </li>
    </ol>
    <template #footer>
      <ElButton type="primary" size="large" data-test="primary" @click="emit('next')">
        微信里已经保存，下一步
      </ElButton>
      <ElButton size="large" text @click="part = 2">重新放文件</ElButton>
    </template>
  </StepFrame>
</template>
