<script setup lang="ts">
import { computed, nextTick, onBeforeUnmount, ref, watch } from 'vue';
import { ElAlert, ElButton, ElDrawer, ElEmpty, ElInput, ElMessage, ElMessageBox, ElTag, ElUpload } from 'element-plus';
import type { UploadRequestOptions } from 'element-plus';
import { handlePartnerError, partnerErrorText } from '@/components/partner';
import { uploadOssFile } from '@/service/api/oss';
import type { Message, MessagePage } from '@/service/api/partner-coop';
import { companyOutreachAct, companyReport, fetchMessages, fmtTime, markRead, partnerReport, sendMessage } from '@/service/api/partner-coop';
import PartnerAuthImage from '@/components/partner/auth-image.vue';
import { openAuthFile } from '@/components/partner/auth-file';

/**
 * 轻量对话（P3 §5；企业端、伙伴端共用）。轮询拉新消息：抽屉打开时每 5 秒一次，关掉即停。
 * 合作建立前后端会把电话、微信、邮箱等打码（masking=true 时顶部提示）；企业在邀约会话里可直接点「有意向 / 暂不需要」。
 * 能不能发、发什么都以后端为准（未回复前只能发 1 条、连发上限、只读会话），这里只做展示与提示。
 */
defineOptions({ name: 'CoopChatDrawer' });

const props = defineProps<{ conversationId: number | null; title?: string; outreachId?: number | null }>();
const emit = defineEmits<{ (e: 'closed'): void; (e: 'changed'): void }>();

const visible = ref(false);
const page = ref<MessagePage | null>(null);
const items = ref<Message[]>([]);
const text = ref('');
const sending = ref(false);
const listRef = ref<HTMLElement | null>(null);
let timer: ReturnType<typeof setInterval> | null = null;

const conv = computed(() => page.value?.conversation ?? null);
const lastId = computed(() => (items.value.length ? items.value[items.value.length - 1].id : 0));

async function load(initial = false) {
  if (!props.conversationId) return;
  try {
    const res = await fetchMessages(props.conversationId, initial ? {} : { after_id: lastId.value });
    page.value = res;
    if (initial) {
      items.value = res.items;
    } else if (res.items.length) {
      const known = new Set(items.value.map(m => m.id));
      items.value.push(...res.items.filter(m => !known.has(m.id)));
    }
    // 已读回执：对方读到哪条
    const otherRead = res.conversation.other_read_id;
    items.value.forEach(m => {
      if (m.mine) m.read = m.id <= otherRead;
    });
    if (initial || res.items.length) {
      await markRead(props.conversationId).catch(() => undefined);
      await nextTick();
      if (listRef.value) listRef.value.scrollTop = listRef.value.scrollHeight;
    }
  } catch (e) {
    if (initial) handlePartnerError(e, '加载对话失败');
  }
}

function start() {
  stop();
  timer = setInterval(() => load(false), 5000);
}

function stop() {
  if (timer) clearInterval(timer);
  timer = null;
}

watch(
  () => props.conversationId,
  async id => {
    visible.value = Boolean(id);
    items.value = [];
    page.value = null;
    if (id) {
      await load(true);
      start();
    } else {
      stop();
    }
  },
  { immediate: true },
);

onBeforeUnmount(stop);

function onClose() {
  stop();
  emit('closed');
}

async function send() {
  const body = text.value.trim();
  if (!body || !props.conversationId) return;
  sending.value = true;
  try {
    const r = await sendMessage(props.conversationId, { kind: 'text', body });
    text.value = '';
    if (r.masked && r.hint) ElMessage.warning(r.hint);
    await load(false);
  } catch (e) {
    handlePartnerError(e, '发送失败');
  } finally {
    sending.value = false;
  }
}

async function upload(opts: UploadRequestOptions) {
  if (!props.conversationId) return;
  try {
    const rec = await uploadOssFile(opts.file, 'partner-chat', { visibility: 'private' });
    const isImage = (opts.file.type || '').startsWith('image/');
    const r = await sendMessage(props.conversationId, { kind: isImage ? 'image' : 'file', file_id: String(rec.id), file_name: opts.file.name });
    if (r.file_hint) ElMessage.info(r.file_hint);
    await load(false);
  } catch (e) {
    handlePartnerError(e, '发送文件失败');
  }
}

async function report(m: Message) {
  try {
    const { value } = await ElMessageBox.prompt('请简要说明（骚扰、诱导线下交易、辱骂等），平台会保存前后消息作为证据', '举报这条消息', {
      inputPlaceholder: '举报说明',
    });
    const body = { target_type: 'message' as const, target_id: m.id, category: 'other', description: value || '' };
    await (conv.value?.my_side === 'partner' ? partnerReport(body) : companyReport(body));
    ElMessage.success('已提交举报，平台会尽快处理');
  } catch (e) {
    if (e !== 'cancel' && e !== 'close') handlePartnerError(e, '举报失败');
  }
}

async function decide(action: 'intent' | 'decline') {
  if (!props.outreachId) return;
  try {
    await companyOutreachAct(props.outreachId, action);
    ElMessage.success(action === 'intent' ? '已告知服务商你有意向，双方现在可以自由沟通' : '已回复暂不需要');
    emit('changed');
    await load(true);
  } catch (e) {
    ElMessage.error(partnerErrorText(e));
  }
}
</script>

<template>
  <ElDrawer :model-value="visible" :title="title || '对话'" size="520px" destroy-on-close @close="onClose">
    <div class="cd-wrap">
      <ElAlert
        v-if="conv?.masking"
        type="info"
        :closable="false"
        show-icon
        title="合作建立前请在平台内沟通，电话、微信、邮箱等联系方式会被自动隐藏。"
      />
      <div v-if="conv?.show_intent_bar && outreachId && conv?.status === 'restricted'" class="cd-intent">
        <span>服务商向你发来邀约，是否感兴趣？</span>
        <ElButton type="primary" size="small" @click="decide('intent')">有意向</ElButton>
        <ElButton size="small" @click="decide('decline')">暂不需要</ElButton>
      </div>
      <div ref="listRef" class="cd-list">
        <ElEmpty v-if="!items.length" description="还没有消息" :image-size="60" />
        <div v-for="m in items" :key="m.id" class="cd-msg" :class="{ 'is-mine': m.mine, 'is-system': m.side === 'system' }">
          <div class="cd-bubble">
            <template v-if="m.kind === 'image' && m.file">
              <a href="#" @click.prevent="openAuthFile(m.file.url)"><PartnerAuthImage :src="m.file.url" class="cd-img" alt="图片" /></a>
            </template>
            <template v-else-if="m.kind === 'file' && m.file">
              <a href="#" @click.prevent="openAuthFile(m.file.url)">📎 {{ m.file.name || '附件' }}</a>
            </template>
            <template v-else>{{ m.body }}</template>
          </div>
          <div class="cd-meta">
            <span>{{ fmtTime(m.created_at) }}</span>
            <ElTag v-if="m.masked" size="small" type="warning">已隐藏联系方式</ElTag>
            <span v-if="m.mine">{{ m.read ? '已读' : '未读' }}</span>
            <ElButton v-if="!m.mine && m.side !== 'system'" link size="small" @click="report(m)">举报</ElButton>
          </div>
        </div>
      </div>
      <div v-if="conv && !conv.can_send" class="cd-tip">
        {{ conv.status === 'readonly' || conv.status === 'archived' ? '会话已只读' : '企业回复前只能发送这 1 条邀约' }}
      </div>
      <div v-else class="cd-input">
        <ElInput v-model="text" type="textarea" :rows="3" maxlength="2000" placeholder="输入消息，Ctrl+Enter 发送" @keydown.ctrl.enter="send" />
        <div class="cd-input__bar">
          <ElUpload :show-file-list="false" :http-request="upload">
            <ElButton size="small">发送文件</ElButton>
          </ElUpload>
          <ElButton type="primary" size="small" :loading="sending" @click="send">发送</ElButton>
        </div>
      </div>
    </div>
  </ElDrawer>
</template>

<style scoped lang="scss">
.cd-wrap {
  display: flex;
  flex-direction: column;
  gap: 10px;
  height: 100%;
}

.cd-intent {
  display: flex;
  align-items: center;
  gap: 8px;
  padding: 8px 12px;
  border-radius: 6px;
  background: var(--el-color-primary-light-9);
  font-size: 13px;
}

.cd-list {
  flex: 1;
  overflow-y: auto;
  padding: 4px;
}

.cd-msg {
  display: flex;
  flex-direction: column;
  align-items: flex-start;
  margin-bottom: 12px;

  &.is-mine {
    align-items: flex-end;

    .cd-bubble {
      background: var(--el-color-primary-light-8);
    }
  }

  &.is-system {
    align-items: center;

    .cd-bubble {
      background: transparent;
      color: var(--el-text-color-secondary);
      font-size: 12px;
    }
  }
}

.cd-bubble {
  max-width: 80%;
  padding: 8px 12px;
  border-radius: 8px;
  background: var(--el-fill-color-light);
  white-space: pre-wrap;
  word-break: break-all;
  font-size: 14px;
}

.cd-img {
  max-width: 220px;
  max-height: 220px;
  border-radius: 4px;
}

.cd-meta {
  display: flex;
  align-items: center;
  gap: 6px;
  margin-top: 2px;
  font-size: 12px;
  color: var(--el-text-color-secondary);
}

.cd-tip {
  padding: 8px;
  text-align: center;
  font-size: 13px;
  color: var(--el-text-color-secondary);
}

.cd-input__bar {
  display: flex;
  justify-content: space-between;
  margin-top: 6px;
}
</style>
