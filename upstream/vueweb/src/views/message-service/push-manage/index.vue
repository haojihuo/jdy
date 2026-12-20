<script setup lang="ts">
import { type Component, computed, provide, ref } from 'vue';
import AutoTrigger from './auto-trigger/page.vue';
import PushMessagePage from './push-message/page.vue';

defineOptions({ name: 'MessageServicePushManage' });

type MessagePushTabKey = 'record' | 'auto-trigger';

interface MessagePushAutoEditPayload {
  ruleId: string;
  sourceRecordId: string;
}

interface MessagePushTabItem {
  key: MessagePushTabKey;
  label: string;
  component: Component;
}

const MESSAGE_PUSH_NAVIGATION_KEY = 'messagePushNavigation';

const activeTab = ref<MessagePushTabKey>('record');
const pendingAutoEdit = ref<MessagePushAutoEditPayload | null>(null);
const manualTabToken = ref(0);

function selectTabManually(key: MessagePushTabKey) {
  pendingAutoEdit.value = null;
  manualTabToken.value += 1;
  activeTab.value = key;
}

function navigateAutoEdit(payload: MessagePushAutoEditPayload) {
  pendingAutoEdit.value = payload;
  activeTab.value = 'auto-trigger';
}

function consumeAutoEdit() {
  const payload = pendingAutoEdit.value;
  pendingAutoEdit.value = null;
  return payload;
}

provide(MESSAGE_PUSH_NAVIGATION_KEY, {
  manualTabToken,
  selectTabManually,
  navigateAutoEdit,
  consumeAutoEdit,
});

const messagePushTabs: MessagePushTabItem[] = [
  { key: 'record', label: '推送清单', component: PushMessagePage },
  { key: 'auto-trigger', label: '自动消息', component: AutoTrigger },
];

const activeComponent = computed(
  () =>
    messagePushTabs.find((tab) => tab.key === activeTab.value)?.component ??
    messagePushTabs[0].component,
);
</script>

<template>
  <div class="message-push-layout h-full min-h-0">
    <div class="message-push-layout__panel h-full min-h-0 card-wrapper">
      <header class="message-push-layout__header flex-shrink-0">
        <nav class="message-push-tabs" role="tablist">
          <button
            v-for="tab in messagePushTabs"
            :key="tab.key"
            type="button"
            role="tab"
            class="message-push-tabs__item"
            :class="{ 'message-push-tabs__item--active': activeTab === tab.key }"
            :aria-selected="activeTab === tab.key"
            @click="selectTabManually(tab.key)"
          >
            {{ tab.label }}
          </button>
        </nav>
      </header>
      <main class="message-push-layout__content min-h-0 flex-1 overflow-hidden">
        <KeepAlive>
          <component :is="activeComponent" :key="activeTab" />
        </KeepAlive>
      </main>
    </div>
  </div>
</template>

<style scoped lang="scss">
@use './styles.scss';
</style>
