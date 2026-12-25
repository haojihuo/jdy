<script setup lang="ts">
import { ref } from 'vue';
import { ElButton, ElCollapse, ElCollapseItem, ElMessage, ElTag } from 'element-plus';
import type { DomainRecord } from '@/service/api/website-domain';
import { DNS_GUIDES } from './domain-view';

/** 一条要加的解析记录：类型 / 主机记录 / 记录值，逐项可复制；下面附「在哪里加」 */
defineOptions({ name: 'SiteDomainDnsRecord' });

const props = defineProps<{ record: DomainRecord; compact?: boolean }>();

const guide = ref('');
const copied = ref('');

async function copy(text: string, key: string): Promise<void> {
  try {
    await navigator.clipboard.writeText(text);
  } catch {
    // 非 https 或旧浏览器没有剪贴板权限：退回选中复制
    const el = document.createElement('textarea');
    el.value = text;
    el.style.position = 'fixed';
    el.style.opacity = '0';
    document.body.appendChild(el);
    el.select();
    const ok = document.execCommand('copy');
    el.remove();
    if (!ok) {
      ElMessage.warning('没能自动复制，请手动选中后复制');
      return;
    }
  }
  copied.value = key;
  setTimeout(() => {
    if (copied.value === key) copied.value = '';
  }, 2000);
}
</script>

<template>
  <div class="dr">
    <div class="dr-row">
      <span class="dr-k">记录类型</span>
      <code class="dr-v">{{ props.record.type }}</code>
      <span class="dr-tip">在下拉里选 {{ props.record.type }}</span>
    </div>
    <div class="dr-row">
      <span class="dr-k">主机记录</span>
      <code class="dr-v">{{ props.record.host_record }}</code>
      <ElButton size="small" @click="copy(props.record.host_record, 'name')">{{ copied === 'name' ? '已复制' : '复制' }}</ElButton>
    </div>
    <div class="dr-row">
      <span class="dr-k">记录值</span>
      <template v-if="props.record.value">
        <code class="dr-v">{{ props.record.value }}</code>
        <ElButton size="small" @click="copy(props.record.value, 'value')">{{ copied === 'value' ? '已复制' : '复制' }}</ElButton>
      </template>
      <span v-else class="dr-v dr-wait">开通后自动生成，请稍等</span>
    </div>
    <p class="dr-note">
      其他选项（线路、TTL 等）保持默认就行。有的服务商「主机记录」要填完整的名字，那就填：
      <code>{{ props.record.host }}</code>
      <ElButton link type="primary" size="small" @click="copy(props.record.host, 'host')">{{ copied === 'host' ? '已复制' : '复制' }}</ElButton>
    </p>
    <div class="dr-seen">
      <ElTag size="small" :type="props.record.ok ? 'success' : props.record.ok === null ? 'info' : 'warning'">{{ props.record.ok ? '已经查到，正确' : props.record.ok === null ? '还没检查过' : props.record.seen.length ? '查到了，但内容不对' : '还没查到这条记录' }}</ElTag>
      <span v-if="props.record.ok === false && props.record.seen.length" class="dr-note">我们查到的是：<code v-for="s in props.record.seen" :key="s">{{ s }}</code>，请改成上面的记录值。</span>
    </div>
    <p v-if="props.record.note" class="dr-note">{{ props.record.note }}</p>
    <ElCollapse v-if="!props.compact" v-model="guide" accordion class="dr-guide">
      <ElCollapseItem v-for="g in DNS_GUIDES" :key="g.key" :name="g.key" :title="`在哪里加？${g.name}`">
        <ol>
          <li v-for="s in g.steps" :key="s">{{ s }}</li>
        </ol>
        <p class="dr-note">服务商的页面可能改版，名字略有不同，意思一样即可。</p>
      </ElCollapseItem>
    </ElCollapse>
  </div>
</template>

<style scoped lang="scss">
.dr-row {
  display: flex;
  align-items: center;
  gap: 10px;
  padding: 10px 12px;
  background: var(--el-fill-color-lighter);
  border-bottom: 1px solid var(--el-border-color-lighter);
}
.dr-k {
  flex: 0 0 64px;
  font-size: 13px;
  color: var(--el-text-color-secondary);
}
.dr-v {
  flex: 1;
  min-width: 0;
  font-size: 14px;
  word-break: break-all;
  user-select: all;
}
.dr-wait {
  color: var(--el-text-color-placeholder);
}
.dr-tip,
.dr-note {
  font-size: 12px;
  line-height: 1.8;
  color: var(--el-text-color-secondary);
}
.dr-note code {
  padding: 0 4px;
  margin-right: 4px;
  word-break: break-all;
  background: var(--el-fill-color);
  border-radius: 3px;
}
.dr-note {
  margin: 8px 0;
}
.dr-seen {
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  gap: 8px;
}
.dr-guide {
  margin-top: 12px;
  ol {
    padding-left: 20px;
    list-style: decimal;
    line-height: 2;
  }
}
@media (max-width: 640px) {
  .dr-row {
    flex-wrap: wrap;
  }
  .dr-v {
    flex: 1 1 100%;
    order: 3;
  }
  .dr-k {
    flex: 1;
  }
}
</style>
