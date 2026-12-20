<script setup lang="ts">
import { ref, watch } from 'vue';
import {
  type ExternalConnection,
  createConnection,
  testConnection,
  updateConnection,
} from '../../../api/connections';

const props = defineProps<{
  visible: boolean;
  appId: number;
  editing?: ExternalConnection | null;
}>();

const emit = defineEmits<{
  (e: 'close'): void;
  (e: 'saved', row: ExternalConnection): void;
}>();

const connectionName = ref('');
const host = ref('');
const port = ref(3306);
const defaultDatabase = ref('');
const username = ref('');
const password = ref('');
const testing = ref(false);
const saving = ref(false);
const error = ref('');
const testOk = ref(false);

watch(
  () => props.visible,
  (v) => {
    if (!v) return;
    error.value = '';
    testOk.value = false;
    const ed = props.editing;
    if (ed) {
      connectionName.value = ed.connection_name;
      host.value = ed.host;
      port.value = ed.port || 3306;
      defaultDatabase.value = ed.default_database || '';
      username.value = ed.username;
      password.value = '';
    } else {
      connectionName.value = '';
      host.value = '';
      port.value = 3306;
      defaultDatabase.value = '';
      username.value = '';
      password.value = '';
    }
  },
);

async function onTest(): Promise<void> {
  error.value = '';
  testOk.value = false;
  testing.value = true;
  try {
    const payload = {
      host: host.value.trim(),
      port: port.value,
      database_name: defaultDatabase.value.trim() || undefined,
      username: username.value.trim(),
      password: password.value,
    };
    if (props.editing) {
      await testConnection(props.appId, {
        connection_id: props.editing.id,
        database_name: payload.database_name,
        ...(password.value ? payload : {}),
      });
    } else {
      if (!password.value) throw new Error('新建连接请填写密码');
      await testConnection(props.appId, payload);
    }
    testOk.value = true;
  } catch (e: unknown) {
    error.value = e instanceof Error ? e.message : '连接测试失败';
  } finally {
    testing.value = false;
  }
}

async function onSave(): Promise<void> {
  error.value = '';
  if (!connectionName.value.trim() || !host.value.trim() || !username.value.trim()) {
    error.value = '请填写连接名称、主机与用户名';
    return;
  }
  if (!props.editing && !password.value) {
    error.value = '新建连接请填写密码';
    return;
  }
  saving.value = true;
  try {
    await onTest();
    if (!testOk.value) return;

    let row: ExternalConnection;
    if (props.editing) {
      row = await updateConnection(props.appId, props.editing.id, {
        connection_name: connectionName.value.trim(),
        host: host.value.trim(),
        port: port.value,
        default_database: defaultDatabase.value.trim(),
        username: username.value.trim(),
        ...(password.value ? { password: password.value } : {}),
      });
    } else {
      row = await createConnection(props.appId, {
        connection_name: connectionName.value.trim(),
        host: host.value.trim(),
        port: port.value,
        default_database: defaultDatabase.value.trim() || undefined,
        username: username.value.trim(),
        password: password.value,
      });
    }
    emit('saved', row);
    emit('close');
  } catch (e: unknown) {
    error.value = e instanceof Error ? e.message : '保存失败';
  } finally {
    saving.value = false;
  }
}
</script>

<template>
  <Teleport to="body">
    <div v-if="visible" class="sub-mask" @click.self="emit('close')">
      <div class="panel" role="dialog" aria-modal="true">
        <header class="panel__header">
          <h3>{{ editing ? '编辑数据库连接' : '新建数据库连接' }}</h3>
          <button type="button" class="icon-btn" aria-label="关闭" @click="emit('close')">×</button>
        </header>
        <div class="panel__body">
          <div class="form-row">
            <label>连接名称</label>
            <input v-model.trim="connectionName" type="text" placeholder="如：MySQL销售库" />
          </div>
          <div class="form-row">
            <label>主机</label>
            <input v-model.trim="host" type="text" placeholder="127.0.0.1" />
          </div>
          <div class="form-row form-row--half">
            <div>
              <label>端口</label>
              <input v-model.number="port" type="number" min="1" max="65535" />
            </div>
            <div>
              <label>默认数据库（可选）</label>
              <input v-model.trim="defaultDatabase" type="text" placeholder="sales" />
            </div>
          </div>
          <div class="form-row">
            <label>用户名</label>
            <input v-model.trim="username" type="text" autocomplete="off" />
          </div>
          <div class="form-row">
            <label>{{ editing ? '密码（留空则不修改）' : '密码' }}</label>
            <input v-model="password" type="password" autocomplete="new-password" />
          </div>
          <p v-if="testOk" class="ok">连接测试成功</p>
          <p v-if="error" class="err">{{ error }}</p>
        </div>
        <footer class="panel__footer">
          <button type="button" class="btn ghost" @click="emit('close')">取消</button>
          <button type="button" class="btn ghost" :disabled="testing" @click="onTest">
            {{ testing ? '测试中...' : '测试连接' }}
          </button>
          <button type="button" class="btn primary" :disabled="saving" @click="onSave">
            {{ saving ? '保存中...' : '保存' }}
          </button>
        </footer>
      </div>
    </div>
  </Teleport>
</template>

<style scoped>
.sub-mask {
  position: fixed;
  inset: 0;
  z-index: 70;
  display: flex;
  align-items: center;
  justify-content: center;
  background: rgba(15, 23, 42, 0.35);
}
.panel {
  width: min(480px, 92vw);
  background: #fff;
  border-radius: 12px;
  box-shadow: 0 20px 50px rgba(15, 23, 42, 0.2);
  overflow: hidden;
}
.panel__header {
  display: flex;
  align-items: center;
  justify-content: space-between;
  padding: 16px 18px;
  border-bottom: 1px solid #e5e7eb;
}
.panel__header h3 {
  margin: 0;
  font-size: 16px;
}
.icon-btn {
  width: 32px;
  height: 32px;
  border: 1px solid #dbe2ea;
  border-radius: 8px;
  background: #fff;
  cursor: pointer;
  font-size: 20px;
  color: #64748b;
}
.panel__body {
  padding: 16px 18px;
}
.form-row {
  margin-bottom: 12px;
}
.form-row label {
  display: block;
  margin-bottom: 6px;
  font-size: 12px;
  color: #64748b;
  font-weight: 600;
}
.form-row input {
  width: 100%;
  height: 36px;
  border: 1px solid #dbe2ea;
  border-radius: 8px;
  padding: 0 10px;
  box-sizing: border-box;
}
.form-row--half {
  display: grid;
  grid-template-columns: 1fr 1fr;
  gap: 10px;
}
.err {
  color: #dc2626;
  font-size: 12px;
  margin: 0;
}
.ok {
  color: #16a34a;
  font-size: 12px;
  margin: 0;
}
.panel__footer {
  display: flex;
  justify-content: flex-end;
  gap: 8px;
  padding: 12px 18px;
  border-top: 1px solid #e5e7eb;
}
.btn {
  height: 34px;
  padding: 0 14px;
  border-radius: 8px;
  font-size: 13px;
  cursor: pointer;
  border: 1px solid transparent;
}
.btn.primary {
  background: #1677ff;
  color: #fff;
  border-color: #1677ff;
}
.btn.ghost {
  background: #fff;
  border-color: #dbe2ea;
  color: #475569;
}
.btn:disabled {
  opacity: 0.5;
  cursor: not-allowed;
}
</style>
