<script setup lang="ts">
import { ref, watch } from 'vue';
import { UploadFilled } from '@element-plus/icons-vue';
import { BindProblem, type WeixinBindDto, saveBindDomainFile } from '@/service/api/weixin-bind';
import { readDraft, saveDraft, useBindAction } from '../bind-flow';
import CopyRow from '../copy-row.vue';
import GuideSketch from '../guide-sketch.vue';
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

const NAV = [{ text: '首页' }, { text: '内容与互动' }, { text: '设置与开发', no: 1 }];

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
    lead="微信用这个文件确认网址是你们同意用的。"
  >
    <ol class="wxb-todo">
      <li>
        <p>在微信后台左侧找到“设置与开发”，进入“公众号设置”或“账号设置”，再点上方的“功能设置”。</p>
        <p class="wxb-todo__hint">找不到时，可在微信后台搜索“网页授权域名”。</p>
        <OpenPlatformButton />
      </li>
      <li><p>找到“网页授权域名”，点右边的“设置”。</p></li>
      <li>
        <p>在弹窗里点下载文件，存到电脑上。文件名以 MP_verify_ 开头。</p>
        <p class="wxb-todo__hint">弹窗先别关，等会儿还要用。</p>
      </li>
    </ol>
    <template #side>
      <GuideSketch
        :nav="NAV"
        title="功能设置"
        :rows="[
          { label: '业务域名', button: '设置' },
          { label: 'JS接口安全域名', button: '设置' },
          { label: '网页授权域名', button: '设置', no: 2 },
        ]"
      />
    </template>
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
    lead="放进来就自动保存和检查，不用点别的。"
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
    title="文件没问题，回微信点一下保存"
    lead="还是刚才“网页授权域名”那个弹窗。"
  >
    <ol class="wxb-todo">
      <li>
        <p>复制这个网址，粘到弹窗的输入框里。前面不要加 http。</p>
        <CopyRow :text="bind.auth_domain" />
      </li>
      <li>
        <p>点弹窗里的“保存”，看到保存成功就好了。</p>
        <p class="wxb-todo__hint">如果微信说没有检查到文件，等一分钟再点一次“保存”。</p>
      </li>
    </ol>
    <template #side>
      <GuideSketch
        popup
        :nav="[{ text: '首页' }, { text: '内容与互动' }, { text: '设置与开发' }]"
        title="网页授权域名"
        :rows="[
          { label: '域名1', value: bind.auth_domain, no: 1 },
          { label: '', button: '保存', no: 2 },
        ]"
      />
    </template>
    <template #footer>
      <ElButton type="primary" size="large" data-test="primary" @click="emit('next')">
        微信里已经保存，下一步
      </ElButton>
      <ElButton size="large" text @click="part = 2">重新放文件</ElButton>
    </template>
  </StepFrame>
</template>
