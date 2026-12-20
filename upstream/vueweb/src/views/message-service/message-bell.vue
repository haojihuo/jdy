<script setup lang="ts">
import { computed } from 'vue';
import { storeToRefs } from 'pinia';
import { Bell } from '@element-plus/icons-vue';
import { useAuthStore } from '@/store/modules/auth';
import { useRouterPush } from '@/hooks/common/router';
import { useMessageStore } from './stores/message';
import { mqttRuntimeHint, mqttRuntimeStatus } from './modules/mqtt';

defineOptions({ name: 'MessageBell' });

const authStore = useAuthStore();
const messageStore = useMessageStore();
const { badgeCount } = storeToRefs(messageStore);
const { routerPushByKey } = useRouterPush();

const badgeText = computed(() => (badgeCount.value > 99 ? '99+' : String(badgeCount.value)));

/** 铃铛红点 = attention：未读算；需确认则读了未确认也算；只要求读的点开即消 */
const tooltipContent = computed(() => {
  const n = badgeCount.value;
  const base = n > 0 ? `消息中心 · 待处理 ${n > 99 ? '99+' : n} 条` : '消息中心';
  const mqttHint = mqttRuntimeHint(mqttRuntimeStatus.value);
  if (!mqttHint || mqttRuntimeStatus.value === 'connected') {
    return base;
  }
  return `${base} · ${mqttHint}`;
});

function openMessageCenter() {
  routerPushByKey('message-service_message-center');
}
</script>

<template>
  <div v-if="authStore.isLogin" class="message-bell">
    <ButtonIcon
      class="message-bell__trigger"
      :tooltip-content="tooltipContent"
      @click="openMessageCenter"
    >
      <ElIcon class="message-bell__icon">
        <Bell />
      </ElIcon>
    </ButtonIcon>
    <span
      v-if="badgeCount > 0"
      class="message-bell__badge"
      :aria-label="`待处理消息 ${badgeText} 条`"
    >
      {{ badgeText }}
    </span>
  </div>
</template>

<style scoped lang="scss">
.message-bell {
  position: relative;
  display: inline-flex;
  flex-shrink: 0;
  align-items: center;
  justify-content: center;
  width: 36px;
  height: 36px;
}

.message-bell__trigger {
  width: 36px;
  height: 36px;
  border-radius: 8px;
  transition: background-color 0.15s ease;

  &:hover {
    background: rgb(22 119 255 / 8%);
  }
}

.message-bell__icon {
  font-size: 18px;
  color: #4e5969;
  transition: color 0.15s ease;

  .message-bell__trigger:hover & {
    color: #1677ff;
  }
}

.message-bell__badge {
  position: absolute;
  top: 1px;
  right: 1px;
  z-index: 1;
  min-width: 17px;
  height: 17px;
  padding: 0 5px;
  border: 2px solid #fff;
  border-radius: 999px;
  background: #f5222d;
  color: #fff;
  font-size: 10px;
  font-weight: 700;
  line-height: 13px;
  text-align: center;
  pointer-events: none;
  box-sizing: border-box;
  box-shadow: 0 1px 2px rgb(245 34 45 / 25%);
}
</style>
