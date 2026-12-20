<script setup lang="ts">
import { computed, reactive, ref, watch } from 'vue';
import {
  ElAlert,
  ElButton,
  ElCheckbox,
  ElCheckboxGroup,
  ElDescriptions,
  ElDescriptionsItem,
  ElDrawer,
  ElForm,
  ElFormItem,
  ElInput,
  ElInputNumber,
  ElMessage,
  ElMessageBox,
  ElOption,
  ElSelect,
  ElTabPane,
  ElTabs,
  ElTag,
} from 'element-plus';
import {
  type HsSystem,
  type HsWorkspace,
  deployHsSystem,
  fetchHsSystem,
  fetchHsWorkspaces,
  hsErrorMessage,
  putHsScopes,
  undeployHsSystem,
  updateHsSystem,
} from '@/service/api/hardsys';
import AuditList from './audit-list.vue';
import RoleMappingEditor from './role-mapping-editor.vue';
import VisibilityForm from './visibility-form.vue';

const props = defineProps<{ modelValue: boolean; systemId: number | null }>();
const emit = defineEmits<{ (e: 'update:modelValue', v: boolean): void; (e: 'changed'): void }>();

const visible = computed({ get: () => props.modelValue, set: (v) => emit('update:modelValue', v) });

const loading = ref(false);
const system = ref<HsSystem | null>(null);
const activeTab = ref('overview');

async function load() {
  if (!props.systemId) return;
  loading.value = true;
  try {
    system.value = await fetchHsSystem(props.systemId);
    basic.name = system.value.name;
    basic.description = system.value.description ?? '';
    scopes.value = (system.value.scopes ?? []).filter((s) => s.enabled).map((s) => s.scope);
  } catch (err) {
    ElMessage.error(hsErrorMessage(err, '加载失败'));
  } finally {
    loading.value = false;
  }
}

watch(
  () => [props.modelValue, props.systemId],
  ([open]) => {
    if (open) {
      activeTab.value = 'overview';
      void load();
      void loadWorkspaces();
    } else {
      system.value = null;
    }
  },
  { immediate: true },
);

// ---------- 基本信息 ----------

const basic = reactive({ name: '', description: '' });
const savingBasic = ref(false);

async function saveBasic() {
  if (!system.value) return;
  savingBasic.value = true;
  try {
    await updateHsSystem(system.value.id, { name: basic.name, description: basic.description || null });
    ElMessage.success('已保存');
    await load();
    emit('changed');
  } catch (err) {
    ElMessage.error(hsErrorMessage(err, '保存失败'));
  } finally {
    savingBasic.value = false;
  }
}

// ---------- 部署 ----------

const workspaces = ref<HsWorkspace[]>([]);
const deployForm = reactive<{ source: string; cpus: number; memory_mb: number }>({ source: '', cpus: 1, memory_mb: 1024 });
const deploying = ref(false);

async function loadWorkspaces() {
  try {
    workspaces.value = (await fetchHsWorkspaces()).items;
  } catch {
    workspaces.value = [];
  }
}

watch(
  () => [system.value?.slug, workspaces.value.length],
  () => {
    if (!system.value) return;
    if (!deployForm.source) {
      const match = workspaces.value.find((w) => w.slug === system.value?.slug);
      deployForm.source = match?.slug ?? workspaces.value[0]?.slug ?? '';
    }
    if (system.value.deployment) {
      deployForm.cpus = Number(system.value.deployment.cpus ?? 1) || 1;
      deployForm.memory_mb = system.value.deployment.memory_mb ?? 1024;
    }
  },
);

async function deploy() {
  if (!system.value) return;
  if (!deployForm.source) {
    ElMessage.warning('请选择要部署的工作区');
    return;
  }
  deploying.value = true;
  try {
    await deployHsSystem(system.value.id, {
      source: deployForm.source,
      cpus: deployForm.cpus,
      memory_mb: deployForm.memory_mb,
    });
    ElMessage.success('部署成功');
    await load();
    emit('changed');
  } catch (err) {
    ElMessage.error(hsErrorMessage(err, '部署失败'));
    await load();
  } finally {
    deploying.value = false;
  }
}

async function undeploy() {
  if (!system.value) return;
  try {
    await ElMessageBox.confirm('停掉沙箱？数据保留，可随时重新部署。', '确认下线', { type: 'warning' });
  } catch {
    return;
  }
  try {
    await undeployHsSystem(system.value.id);
    ElMessage.success('已下线');
    await load();
    emit('changed');
  } catch (err) {
    ElMessage.error(hsErrorMessage(err, '下线失败'));
  }
}

// ---------- 平台权限 scope ----------

const scopes = ref<string[]>([]);
const savingScopes = ref(false);

async function saveScopes() {
  if (!system.value) return;
  savingScopes.value = true;
  try {
    await putHsScopes(system.value.id, scopes.value);
    ElMessage.success('已保存，沙箱内下一次调用即生效');
    await load();
  } catch (err) {
    ElMessage.error(hsErrorMessage(err, '保存失败'));
  } finally {
    savingScopes.value = false;
  }
}

const sandbox = computed(() => system.value?.deployment?.sandbox ?? null);
const stats = computed(() => (sandbox.value?.last_stats ?? null) as Record<string, unknown> | null);
</script>

<template>
  <ElDrawer v-model="visible" :title="system ? `${system.name}（${system.slug}）` : '写死系统'" size="720px" destroy-on-close>
    <div v-loading="loading" class="h-full">
      <ElTabs v-if="system" v-model="activeTab">
        <ElTabPane label="概览与部署" name="overview">
          <ElDescriptions :column="2" border size="small" class="mb-16px">
            <ElDescriptionsItem label="状态">
              <ElTag v-if="system.deployed" type="success" size="small">运行中</ElTag>
              <ElTag v-else-if="system.status === 'failed'" type="danger" size="small">部署失败</ElTag>
              <ElTag v-else type="info" size="small">{{ system.status === 'stopped' ? '已下线' : '未部署' }}</ElTag>
            </ElDescriptionsItem>
            <ElDescriptionsItem label="入口">{{ system.entry_path }}</ElDescriptionsItem>
            <ElDescriptionsItem label="沙箱">{{ sandbox?.name ?? '-' }}</ElDescriptionsItem>
            <ElDescriptionsItem label="沙箱状态">{{ sandbox?.status ?? '-' }}</ElDescriptionsItem>
            <ElDescriptionsItem label="资源">
              <span v-if="system.deployment">{{ system.deployment.cpus }} 核 / {{ system.deployment.memory_mb }} MB</span>
              <span v-else>-</span>
            </ElDescriptionsItem>
            <ElDescriptionsItem label="最近部署">
              {{ system.deployment?.deployed_at ? String(system.deployment.deployed_at).slice(0, 19).replace('T', ' ') : '-' }}
            </ElDescriptionsItem>
            <ElDescriptionsItem label="服务账号">
              <span v-if="system.service_account">{{ system.service_account.account }}（{{ system.service_account.token_prefix }}…）</span>
              <span v-else>-</span>
            </ElDescriptionsItem>
            <ElDescriptionsItem label="最近用量">
              <span v-if="stats">
                {{ stats.cpu_percent !== undefined ? `CPU ${stats.cpu_percent}%` : '' }}
                {{ stats.mem_mb !== undefined ? ` 内存 ${stats.mem_mb} MB` : '' }}
              </span>
              <span v-else>-</span>
            </ElDescriptionsItem>
          </ElDescriptions>

          <ElForm label-width="80px" class="mb-16px">
            <ElFormItem label="名称">
              <ElInput v-model="basic.name" maxlength="64" />
            </ElFormItem>
            <ElFormItem label="说明">
              <ElInput v-model="basic.description" type="textarea" :rows="2" maxlength="2000" />
            </ElFormItem>
            <ElFormItem>
              <ElButton :loading="savingBasic" @click="saveBasic">保存基本信息</ElButton>
            </ElFormItem>
          </ElForm>

          <div class="mb-8px text-14px font-600">部署</div>
          <ElAlert
            v-if="!workspaces.length"
            type="warning"
            :closable="false"
            show-icon
            class="mb-12px"
            title="服务器上还没有装配好的工作区（/opt/jdy2/hardsys/workspaces/{slug}）。先用 assemble.ps1 -Push 把系统推上去。"
          />
          <ElForm label-width="80px" :disabled="deploying">
            <ElFormItem label="工作区">
              <ElSelect v-model="deployForm.source" placeholder="选择要部署的代码" style="width: 100%">
                <ElOption v-for="w in workspaces" :key="w.slug" :label="`${w.name}（${w.slug}）`" :value="w.slug">
                  <div class="flex items-center justify-between gap-12px">
                    <span>{{ w.name }}（{{ w.slug }}）</span>
                    <span class="text-12px text-#909399">{{ w.permissions }} 个权限点 · {{ w.menus }} 个菜单</span>
                  </div>
                </ElOption>
              </ElSelect>
            </ElFormItem>
            <ElFormItem label="CPU（核）">
              <ElInputNumber v-model="deployForm.cpus" :min="0.25" :max="8" :step="0.25" />
            </ElFormItem>
            <ElFormItem label="内存（MB）">
              <ElInputNumber v-model="deployForm.memory_mb" :min="256" :max="8192" :step="256" />
            </ElFormItem>
            <ElFormItem>
              <ElButton type="primary" :loading="deploying" @click="deploy">
                {{ system.deployed ? '重新部署' : '部署' }}
              </ElButton>
              <ElButton v-if="system.deployed" type="danger" plain :disabled="deploying" @click="undeploy">下线</ElButton>
              <span v-if="deploying" class="ml-12px text-12px text-#909399">正在建库、起沙箱、跑迁移并等待健康检查，最长约 2 分钟…</span>
            </ElFormItem>
          </ElForm>
        </ElTabPane>

        <ElTabPane label="可见范围" name="visibility">
          <VisibilityForm :system="system" @saved="load(); emit('changed')" />
        </ElTabPane>

        <ElTabPane label="平台权限" name="scopes">
          <ElAlert
            type="info"
            :closable="false"
            show-icon
            class="mb-12px"
            title="沙箱里的系统没有网络，只能通过平台 SDK 通道访问这里勾选的能力；没勾的调用一律 403 并记审计。"
          />
          <ElCheckboxGroup v-model="scopes" class="flex flex-col gap-8px">
            <ElCheckbox v-for="s in system.scopes ?? []" :key="s.scope" :value="s.scope">
              <span class="font-mono text-12px">{{ s.scope }}</span>
              <span class="ml-8px text-#606266">{{ s.label }}</span>
              <ElTag v-if="s.pending" size="small" type="info" effect="plain" class="ml-6px">即将开通</ElTag>
            </ElCheckbox>
          </ElCheckboxGroup>
          <div class="mt-16px">
            <ElButton type="primary" :loading="savingScopes" @click="saveScopes">保存</ElButton>
          </div>
        </ElTabPane>

        <ElTabPane label="角色映射" name="roles">
          <RoleMappingEditor :system="system" />
        </ElTabPane>

        <ElTabPane label="审计" name="audit" lazy>
          <AuditList :system-id="system.id" />
        </ElTabPane>
      </ElTabs>
    </div>
  </ElDrawer>
</template>
