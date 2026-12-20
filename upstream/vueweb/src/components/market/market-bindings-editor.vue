<script setup lang="ts">
import { computed, watch } from 'vue';
import { ElButton, ElEmpty, ElMessage, ElOption, ElRadio, ElRadioGroup, ElSelect, ElTag, ElTooltip } from 'element-plus';
import { MemberPickerCancelledError, openMemberPicker } from '@/features/member-picker';
import type { PickerMember } from '@/features/member-picker';
import { DepartmentPickerCancelledError, openDepartmentPicker } from '@/features/department-picker';

/**
 * 人员与部门绑定（安装向导第 2 步；我的应用「角色绑定」复用）。M3 §4.4 + 总控第 2 波新增「部门占位 + 安装向导绑定部门」。
 *
 *   角色：manifest.roles[]（带 used_by：哪些对象用到它）→ 绑「安装人」或「指定成员」（member-picker；成员 id 用选人弹框的 id，
 *         一般是 iam_user_id，与 M3 §4.4 一致；同时带 platform_user_id 供后端换算）；未绑定的默认绑给安装人。
 *   部门：上架包里的部门引用转成逻辑占位 dept:dN（MI DeptPlaceholders），这里逐个选本企业的真实部门（可多选）；
 *         有 companyDepartments（MI 向导返回的本企业部门列表）就直接下拉选，没有就退回 department-picker；
 *         不绑也能装，对应位置留空，装好后在待办里补（MI 安装结果 todo kind=department）。
 * v-model 是页面形状 Api.Market.Bindings，提交前用 market-utils toInstallerBindings 转成 MI 形状。
 * section：all / roles / departments（安装向导把「人员与角色」「绑定部门」拆成两步）。
 */
defineOptions({ name: 'MarketBindingsEditor' });

const props = withDefaults(
  defineProps<{
    roles: { key: string; name: string; hint?: string | null; used_by?: unknown[] }[];
    departments: Api.Market.InvDepartment[];
    /** 本企业部门（MI wizard.company_departments）；为空时用部门选择弹框 */
    companyDepartments?: Api.Market.InstallWizard['company_departments'];
    section?: 'all' | 'roles' | 'departments';
    /** used_by 里的对象键 → 可读名称（表单名等） */
    objectName?: (key: string) => string;
  }>(),
  { companyDepartments: () => [], section: 'all', objectName: undefined },
);

const model = defineModel<Api.Market.Bindings>({ required: true });

watch(
  () => [props.roles, props.departments],
  () => {
    const roles = { ...(model.value.roles ?? {}) };
    props.roles.forEach((r) => {
      if (!roles[r.key]) roles[r.key] = { mode: 'installer', user_ids: [] };
    });
    model.value = { roles, departments: { ...(model.value.departments ?? {}) } };
  },
  { immediate: true },
);

function usedBy(keys: unknown[] | undefined): string {
  if (!keys?.length) return '';
  const names = keys.map((k) => {
    if (k && typeof k === 'object') {
      const o = k as { object?: string; name?: string };
      return o.name ?? (o.object ? props.objectName?.(o.object) ?? o.object : '');
    }
    const key = String(k);
    return props.objectName?.(key) ?? key.replace(/^[a-z_]+:/, '');
  });
  return names.slice(0, 4).join('、') + (names.length > 4 ? ` 等 ${names.length} 处` : '');
}

function setMode(key: string, mode: 'installer' | 'members') {
  const cur = model.value.roles[key] ?? { mode, user_ids: [] };
  model.value = { ...model.value, roles: { ...model.value.roles, [key]: { ...cur, mode } } };
}

async function pickMembers(role: { key: string; name: string }) {
  const cur = model.value.roles[role.key];
  const selected: PickerMember[] = (cur?.members ?? []).map((m) => ({
    id: m.id,
    name: m.name,
    jobNo: '',
    department: '',
    orgId: '',
    permissionRole: 'employee',
    status: 'normal',
    platformUserId: m.platform_user_id ?? undefined,
  }));
  try {
    const { members } = await openMemberPicker({
      title: `给「${role.name}」选择成员`,
      selectedIds: selected.map((m) => m.id),
      selectedMembers: selected,
      params: { scene: 'market-install-role' },
    });
    model.value = {
      ...model.value,
      roles: {
        ...model.value.roles,
        [role.key]: {
          mode: members.length ? 'members' : 'installer',
          user_ids: members.map((m) => m.id),
          members: members.map((m) => ({ id: String(m.id), name: m.name, platform_user_id: m.platformUserId ?? null })),
        },
      },
    };
  } catch (e) {
    if (e instanceof MemberPickerCancelledError) return;
    ElMessage.error('选人失败，请稍后重试');
  }
}

async function pickDepts(d: Api.Market.InvDepartment) {
  const cur = model.value.departments[d.key];
  try {
    const { departments } = await openDepartmentPicker({
      title: `给「${d.name}」选择本企业的部门`,
      multiple: true,
      selectedIds: (cur?.dept_ids ?? []).map(String),
      selectedDepartments: (cur?.dept_ids ?? []).map((id, i) => ({ id: String(id), name: cur?.names?.[i] ?? String(id) })),
    });
    model.value = {
      ...model.value,
      departments: { ...model.value.departments, [d.key]: { dept_ids: departments.map((x) => x.id), names: departments.map((x) => x.name) } },
    };
  } catch (e) {
    if (e instanceof DepartmentPickerCancelledError) return;
    ElMessage.error('选部门失败，请稍后重试');
  }
}

const deptOptions = computed(() => props.companyDepartments.map((d) => ({ value: d.id, label: d.path || d.name })));
const deptNameOf = computed(() => new Map(props.companyDepartments.map((d) => [String(d.id), d.name])));

function setDepts(key: string, ids: (number | string)[]) {
  const next = { ...model.value.departments };
  if (ids.length) next[key] = { dept_ids: ids, names: ids.map((id) => deptNameOf.value.get(String(id)) ?? String(id)) };
  else delete next[key];
  model.value = { ...model.value, departments: next };
}

function clearDept(key: string) {
  const next = { ...model.value.departments };
  delete next[key];
  model.value = { ...model.value, departments: next };
}

const unboundDepts = computed(() => props.departments.filter((d) => !model.value.departments[d.key]?.dept_ids?.length).length);
</script>

<template>
  <div class="mbe">
    <section v-if="section !== 'departments'" class="mbe__block">
      <h4>角色 <small>包里的审批人、发布范围、消息接收人按角色引用，装好后由这里绑定的人承担</small></h4>
      <ElEmpty v-if="!roles.length" description="这个应用没有需要绑定的角色，默认由安装人负责" :image-size="56" />
      <div v-for="r in roles" :key="r.key" class="mbe__row">
        <div class="mbe__name">
          <b>{{ r.name }}</b>
          <small v-if="r.hint" class="mbe__hint-inline">{{ r.hint }}</small>
          <ElTooltip v-if="r.used_by?.length" :content="`用在：${usedBy(r.used_by)}`" placement="top">
            <small>用在 {{ r.used_by.length }} 处</small>
          </ElTooltip>
        </div>
        <ElRadioGroup :model-value="model.roles[r.key]?.mode ?? 'installer'" size="small" @change="(v) => setMode(r.key, v as 'installer' | 'members')">
          <ElRadio value="installer">安装人</ElRadio>
          <ElRadio value="members">指定成员</ElRadio>
        </ElRadioGroup>
        <div v-if="model.roles[r.key]?.mode === 'members'" class="mbe__picked">
          <ElTag v-for="m in model.roles[r.key]?.members ?? []" :key="m.id" size="small" effect="plain" disable-transitions>{{ m.name }}</ElTag>
          <ElButton link type="primary" size="small" @click="pickMembers(r)">{{ model.roles[r.key]?.members?.length ? '修改' : '选择成员' }}</ElButton>
        </div>
      </div>
    </section>

    <section v-if="section !== 'roles'" class="mbe__block">
      <h4>
        部门
        <small>包里按部门设置的默认值、数据范围和审批条件，上架时已转成占位；在这里换成你企业的部门</small>
      </h4>
      <ElEmpty v-if="!departments.length" description="这个应用不需要绑定部门" :image-size="56" />
      <div v-for="d in departments" :key="d.key" class="mbe__row">
        <div class="mbe__name">
          <b>{{ d.name }}</b>
          <small v-if="d.hint" class="mbe__hint-inline">{{ d.hint }}</small>
          <ElTooltip v-if="d.used_by?.length" :content="`用在：${usedBy(d.used_by)}`" placement="top">
            <small>用在 {{ d.used_by.length }} 处</small>
          </ElTooltip>
        </div>
        <ElSelect
          v-if="companyDepartments.length"
          :model-value="model.departments[d.key]?.dept_ids ?? []"
          multiple
          filterable
          clearable
          collapse-tags
          collapse-tags-tooltip
          placeholder="选本企业的部门（可多选，可不选）"
          class="mbe__dept-select"
          @update:model-value="(v: (number | string)[]) => setDepts(d.key, v)"
        >
          <ElOption v-for="o in deptOptions" :key="o.value" :value="o.value" :label="o.label" />
        </ElSelect>
        <div v-else class="mbe__picked">
          <template v-if="model.departments[d.key]?.dept_ids?.length">
            <ElTag v-for="(n, i) in model.departments[d.key]?.names ?? model.departments[d.key]?.dept_ids" :key="i" size="small" effect="plain" disable-transitions>
              {{ n }}
            </ElTag>
            <ElButton link size="small" @click="clearDept(d.key)">清空</ElButton>
          </template>
          <span v-else class="mbe__empty">未绑定（装好后到待办里补）</span>
          <ElButton link type="primary" size="small" @click="pickDepts(d)">选择部门</ElButton>
        </div>
      </div>
      <p v-if="departments.length && unboundDepts" class="mbe__hint">还有 {{ unboundDepts }} 个部门没绑定：不影响安装，对应位置先留空，装好后到待办里补。</p>
    </section>
  </div>
</template>

<style scoped lang="scss">
.mbe {
  display: flex;
  flex-direction: column;
  gap: 18px;

  &__block h4 {
    margin: 0 0 10px;
    font-size: 14px;

    small {
      margin-left: 6px;
      font-size: 12px;
      font-weight: 400;
      color: var(--el-text-color-secondary);
    }
  }

  &__row {
    display: grid;
    grid-template-columns: 200px 200px 1fr;
    align-items: center;
    gap: 12px;
    padding: 10px 12px;
    border-bottom: 1px solid var(--el-border-color-extra-light);

    @media (max-width: 900px) {
      grid-template-columns: 1fr;
    }
  }

  &__name {
    display: flex;
    flex-direction: column;

    small {
      font-size: 12px;
      color: var(--el-text-color-secondary);
      cursor: help;
    }
  }

  &__picked {
    display: flex;
    flex-wrap: wrap;
    align-items: center;
    gap: 6px;
  }

  &__empty {
    font-size: 12px;
    color: var(--el-color-warning);
  }

  &__dept-select {
    grid-column: span 2;
    width: 100%;
  }

  &__hint-inline {
    color: var(--el-text-color-placeholder) !important;
  }

  &__hint {
    margin: 8px 0 0;
    font-size: 12px;
    color: var(--el-text-color-secondary);
  }
}
</style>
