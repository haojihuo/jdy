<script setup lang="ts">
import { computed, reactive } from 'vue';
import { ElIcon } from 'element-plus';
import { WarningFilled } from '@element-plus/icons-vue';
import AttachmentChip from './attachment-chip.vue';
import type { UserItem } from './thread';
import { type Person, segments, settleName } from './capability/mention-text';
import {
  forgetUnsure,
  markPlain,
  marksOf,
  remember,
  tagsOf,
  unsureOf,
} from './capability/mention-store';

/** 我说的一句话，靠右；带的附件在气泡下面；没发出去的就地给「重新发送」。 */
defineOptions({ name: 'AiStudioUserMessage' });

const props = defineProps<{ item: UserItem; busy: boolean }>();
const emit = defineEmits<{ resend: []; edit: []; discard: []; settle: [text: string] }>();

const parts = computed(() => segments(props.item.text, marksOf(props.item.id, props.item.text)));

/** 话里写了名字没用 @：服务端把候选列回来，在这里点一下是哪位 */
const unsure = computed(() => (props.item.state === 'failed' ? unsureOf(props.item.text) : []));
const chosen = reactive<Record<string, Person>>({});

function choose(name: string, person: Person) {
  chosen[name] = person;
  if (unsure.value.some((u) => !chosen[u.name])) return;
  let said = { text: props.item.text, tags: tagsOf(props.item.text) };
  unsure.value.forEach((u) => {
    said = settleName(said.text, said.tags, u.name, chosen[u.name]);
  });
  forgetUnsure(props.item.text);
  remember(said.text, said.tags);
  emit('settle', said.text);
}

function notPeople() {
  markPlain(props.item.text, true);
  emit('resend');
}
</script>

<template>
  <div class="mine" :class="`is-${item.state}`">
    <div v-if="item.selection" class="mine__scope">针对选中的{{ item.selection }}</div>
    <div v-if="item.text" class="mine__bubble">
      <template v-for="(p, i) in parts" :key="i"
        ><b v-if="p.person" class="mine__person">{{ p.text }}</b
        ><template v-else>{{ p.text }}</template></template
      >
    </div>
    <div v-if="item.attachments.length" class="mine__files">
      <AttachmentChip v-for="a in item.attachments" :key="a.id" :attachment="a" />
    </div>
    <div v-if="unsure.length" class="mine__who" role="alert">
      <div v-for="u in unsure" :key="u.name" class="mine__row">
        <span>「{{ u.name }}」是哪位？</span>
        <button
          v-for="p in u.candidates"
          :key="p.iam_user_id"
          type="button"
          :class="{ 'is-on': chosen[u.name]?.iam_user_id === p.iam_user_id }"
          :disabled="busy"
          @click="choose(u.name, p)"
        >
          {{ p.name
          }}<small
            >{{ p.department || '没有部门'
            }}{{ p.label.split('·').length > 2 ? ` · ${p.label.split('·').pop()}` : '' }}</small
          >
        </button>
      </div>
      <div class="mine__row">
        <button type="button" class="is-plain" :disabled="busy" @click="notPeople">
          不是指同事，照原话发
        </button>
        <button type="button" class="is-plain" @click="emit('edit')">改一改</button>
      </div>
    </div>
    <div v-else-if="item.state === 'failed'" class="mine__failed" role="alert">
      <ElIcon :size="14"><WarningFilled /></ElIcon>
      <span class="mine__reason">{{ item.error || '没有发出去' }}</span>
      <button type="button" class="mine__act is-main" :disabled="busy" @click="emit('resend')">
        重新发送
      </button>
      <button type="button" class="mine__act" @click="emit('edit')">改一改</button>
      <button type="button" class="mine__act" @click="emit('discard')">删除</button>
    </div>
  </div>
</template>

<style scoped lang="scss">
.mine {
  display: flex;
  flex-direction: column;
  align-items: flex-end;
  gap: 6px;
  padding-left: 40px;
}

.mine__scope {
  font-size: 12px;
  color: var(--el-text-color-secondary);
}

.mine__bubble {
  max-width: 100%;
  padding: 9px 13px;
  border-radius: 14px 14px 4px;
  background: var(--el-color-primary-light-9);
  color: var(--el-text-color-primary);
  font-size: 14px;
  line-height: 1.65;
  white-space: pre-wrap;
  overflow-wrap: anywhere;
}

.mine__person {
  color: var(--el-color-primary);
  font-weight: 500;
}

.mine__who {
  display: flex;
  flex-direction: column;
  align-items: flex-end;
  gap: 6px;
  font-size: 13px;
}

.mine__row {
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  justify-content: flex-end;
  gap: 6px;

  button {
    padding: 4px 10px;
    border: 1px solid var(--el-border-color);
    border-radius: 8px;
    background: var(--el-bg-color);
    color: var(--el-text-color-primary);
    font: inherit;
    cursor: pointer;

    &:hover:not(:disabled),
    &.is-on {
      border-color: var(--el-color-primary);
      color: var(--el-color-primary);
    }

    &.is-plain {
      padding: 0 4px;
      border: 0;
      background: none;
      color: var(--el-text-color-secondary);
    }
  }

  small {
    margin-left: 6px;
    color: var(--el-text-color-secondary);
  }
}

.mine__files {
  display: flex;
  max-width: 100%;
  flex-wrap: wrap;
  justify-content: flex-end;
  gap: 6px;
}

.mine__failed {
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  justify-content: flex-end;
  gap: 2px 8px;
  font-size: 13px;
  color: var(--el-color-danger);
}

.mine__reason {
  margin-left: -2px;
  overflow-wrap: anywhere;
}

.mine__act {
  padding: 0;
  border: 0;
  background: none;
  color: var(--el-text-color-secondary);
  font: inherit;
  cursor: pointer;

  &:hover {
    color: var(--el-text-color-primary);
  }

  &.is-main {
    color: var(--el-color-primary);
  }

  &:disabled {
    cursor: not-allowed;
    opacity: 0.5;
  }
}
</style>
