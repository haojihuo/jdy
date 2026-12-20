<script setup lang="ts">
import { ref } from 'vue';
import { ElButton, ElDialog, ElIcon } from 'element-plus';
import { CircleCloseFilled, Lock, WarningFilled } from '@element-plus/icons-vue';
import { router } from '@/router';
import { handleBillingError } from '@/components/billing/billing-guard';
import type { MarketDialogView } from './use-market-error';

/**
 * 市场统一错误对话框（由 use-market-error.ts 用独立的小 app 挂到 body 上，所以直接用 router 单例跳转）。
 * 覆盖：运行时授权闸门（APP_LICENSE_READONLY / SUSPENDED）、托管锁（MARKET_MANAGED_LOCKED）、席位（SEAT_LIMIT）、
 * 安装预检不过（INSTALL_PRECHECK_FAILED，逐项列出，额度项点了直接弹已上线的「额度不足」对话框）、已拥有（ALREADY_OWNED）。
 */
defineOptions({ name: 'MarketErrorDialog' });

const props = defineProps<{ view: MarketDialogView }>();
const emit = defineEmits<{ closed: [] }>();

const visible = ref(true);

function go(to: MarketDialogView['actions'][number]['to']) {
  visible.value = false;
  if (!to) return;
  if (typeof to === 'string') {
    router.push(to).catch(() => undefined);
  } else {
    router.push(to as never).catch(() => undefined);
  }
}

function fix(item: MarketDialogView['items'][number]) {
  if (item.billing) {
    visible.value = false;
    handleBillingError(item.billing);
    return;
  }
  go(item.fix_url ?? undefined);
}
</script>

<template>
  <ElDialog v-model="visible" width="460px" align-center append-to-body class="market-error-dialog" @closed="emit('closed')">
    <template #header>
      <div class="me-head">
        <span class="me-head__icon" :class="`is-${props.view.tone}`">
          <ElIcon>
            <Lock v-if="props.view.icon === 'lock'" />
            <CircleCloseFilled v-else-if="props.view.tone === 'bad'" />
            <WarningFilled v-else />
          </ElIcon>
        </span>
        <span class="me-head__title">{{ props.view.title }}</span>
      </div>
    </template>

    <p class="me-text">{{ props.view.text }}</p>
    <ul v-if="props.view.items.length" class="me-items">
      <li v-for="(it, i) in props.view.items" :key="i" :class="`is-${it.level}`">
        <span class="me-items__dot" />
        <span class="me-items__msg">{{ it.msg }}</span>
        <ElButton v-if="it.fix_url || it.billing" link type="primary" size="small" @click="fix(it)">
          {{ it.billing ? '去处理' : '去解决' }}
        </ElButton>
      </li>
    </ul>
    <p v-if="props.view.sub" class="me-sub">{{ props.view.sub }}</p>

    <template #footer>
      <div class="me-foot">
        <ElButton
          v-for="(a, i) in props.view.actions"
          :key="i"
          :type="a.primary ? 'primary' : 'default'"
          @click="go(a.to)"
        >
          {{ a.label }}
        </ElButton>
        <ElButton :type="props.view.actions.some((a) => a.primary) ? 'default' : 'primary'" @click="visible = false">我知道了</ElButton>
      </div>
    </template>
  </ElDialog>
</template>

<style scoped lang="scss">
.me-head {
  display: flex;
  align-items: center;
  gap: 10px;

  &__icon {
    display: grid;
    place-items: center;
    width: 34px;
    height: 34px;
    border-radius: 10px;
    font-size: 18px;

    &.is-warn {
      background: var(--el-color-warning-light-9);
      color: var(--el-color-warning);
    }

    &.is-bad {
      background: var(--el-color-danger-light-9);
      color: var(--el-color-danger);
    }

    &.is-info {
      background: var(--el-color-primary-light-9);
      color: var(--el-color-primary);
    }
  }

  &__title {
    font-size: 16px;
    font-weight: 600;
    color: var(--el-text-color-primary);
  }
}

.me-text {
  margin: 0;
  line-height: 1.7;
  color: var(--el-text-color-regular);
}

.me-items {
  margin: 12px 0 0;
  padding: 10px 12px;
  list-style: none;
  border-radius: 8px;
  background: var(--el-fill-color-lighter);

  li {
    display: flex;
    align-items: center;
    gap: 8px;
    padding: 4px 0;
    font-size: 13px;
  }

  &__dot {
    flex: none;
    width: 6px;
    height: 6px;
    border-radius: 50%;
    background: var(--el-color-warning);
  }

  .is-error &__dot {
    background: var(--el-color-danger);
  }

  &__msg {
    flex: 1;
    color: var(--el-text-color-regular);
  }
}

.me-sub {
  margin: 10px 0 0;
  font-size: 12px;
  color: var(--el-text-color-secondary);
}

.me-foot {
  display: flex;
  justify-content: flex-end;
  gap: 8px;

  .el-button + .el-button {
    margin-left: 0;
  }
}
</style>
