<script setup lang="ts">
import { computed, nextTick, ref } from 'vue';
import { ElMessage } from 'element-plus';
import { type DocgenAutomationMeta, type DocgenField, docgenIsMemberField } from '@/service/api/docgen';
import { openDepartmentPicker } from '@/features/department-picker/composables/use-department-picker';
import { openMemberPicker } from '@/features/member-picker/composables/use-member-picker';
import type { PickerMember } from '@/features/member-picker/types';
import type { NotifyForm } from './notify-form';
import { tokenLabels } from './automation-text';

defineOptions({ name: 'DocgenNotifyEditor' });

/** 「发站内通知」的设置：通知谁、写什么、点开看哪张。字段在界面上按名称写，保存时由外面换成字段 id。 */
const props = defineProps<{
  limits: DocgenAutomationMeta['notify'];
  sourceFields: DocgenField[];
  sourceName: string;
  targetName: string;
  /** 同时生成单据时才能选「点开看生成出来的单据」 */
  canLinkTarget: boolean;
  /** 按明细每行生成一张：一次可能生成好几张 */
  manyTargets: boolean;
}>();

const model = defineModel<NotifyForm>({ required: true });

const memberFields = computed(() => props.sourceFields.filter((f) => docgenIsMemberField(f.type)));
const labels = computed(() => tokenLabels(props.sourceFields));

async function pickUsers() {
  const seeds = model.value.users.filter((u) => u.member).map((u) => u.member as PickerMember);
  try {
    const { members } = await openMemberPicker({
      title: '通知哪些成员',
      selectedIds: seeds.map((m) => m.id),
      selectedMembers: seeds,
      maxSelection: props.limits.max_users,
      blockFrozenSelection: true,
    });
    const skipped = members.filter((m) => !m.platformUserId).map((m) => m.name);
    if (skipped.length) ElMessage.warning(`${skipped.join('、')} 还没有登录账号，收不到通知，已跳过`);
    // 名册里已经找不到的人（离职、被移出）选人框里看不到，留着让设置的人自己决定去不去掉
    const gone = model.value.users.filter((u) => !u.member);
    model.value.users = [...gone, ...members.filter((m) => m.platformUserId).map((m) => ({ id: m.platformUserId as number, name: m.name, member: m }))];
  } catch {
    // 取消选择
  }
}

async function pickDepts() {
  try {
    const { departments } = await openDepartmentPicker({
      title: '通知哪些部门',
      multiple: true,
      maxSelection: props.limits.max_depts,
      selectedIds: model.value.depts.map((d) => String(d.id)),
      selectedDepartments: model.value.depts.map((d) => ({ id: String(d.id), name: d.name })),
    });
    // 组织架构接口取不到时，选择框里是示例部门，编号不是数字：不能存
    model.value.depts = departments.map((d) => ({ id: Number(d.id), name: d.name })).filter((d) => Number.isInteger(d.id) && d.id > 0);
  } catch {
    // 取消选择
  }
}

// ---------- 往标题、正文里插字段 ----------

type TextInput = { input?: HTMLInputElement; textarea?: HTMLTextAreaElement };
const titleRef = ref<TextInput | null>(null);
const contentRef = ref<TextInput | null>(null);

async function insertField(where: 'title' | 'content', id: string) {
  const token = `{{${labels.value.get(id) ?? ''}}}`;
  const el = where === 'title' ? titleRef.value?.input : contentRef.value?.textarea;
  const text = model.value[where];
  const from = el?.selectionStart ?? text.length;
  const to = el?.selectionEnd ?? from;
  const next = text.slice(0, from) + token + text.slice(to);
  if (next.length > (where === 'title' ? props.limits.title_max : props.limits.content_max)) {
    ElMessage.warning(where === 'title' ? '标题放不下了，请先删掉一些字' : '正文放不下了，请先删掉一些字');
    return;
  }
  model.value[where] = next;
  await nextTick();
  el?.focus();
  el?.setSelectionRange(from + token.length, from + token.length);
}
</script>

<template>
  <div class="dg-notify">
    <p class="dg-notify__where">只在系统消息里能看到，不会发微信和短信。</p>
    <div class="dg-notify__row">
      <span class="dg-notify__label">通知谁</span>
      <div class="dg-notify__body">
        <div class="dg-notify__checks">
          <ElCheckbox v-model="model.submitter">提交这张单的人</ElCheckbox>
          <ElCheckboxGroup v-model="model.roles" class="dg-notify__roles">
            <ElCheckbox v-for="r in limits.roles" :key="r.value" :value="r.value">全部{{ r.label }}</ElCheckbox>
          </ElCheckboxGroup>
        </div>
        <p v-if="model.submitter" class="dg-field-note">单子是用分享链接填的，通知到的是生成链接的人，不是外面填表的人。</p>
        <div class="dg-notify__picks">
          <ElButton size="small" @click="pickUsers">选择成员</ElButton>
          <ElTag v-for="u in model.users" :key="u.id" closable :type="u.member ? undefined : 'warning'" @close="model.users = model.users.filter((x) => x.id !== u.id)">
            {{ u.member ? u.name : `${u.name || `成员 #${u.id}`}（已不在企业里）` }}
          </ElTag>
          <span v-if="!model.users.length" class="dg-muted">没有指定成员</span>
        </div>
        <div class="dg-notify__picks">
          <ElButton size="small" @click="pickDepts">选择部门</ElButton>
          <ElTag v-for="d in model.depts" :key="d.id" closable @close="model.depts = model.depts.filter((x) => x.id !== d.id)">{{ d.name || `部门 #${d.id}` }}</ElTag>
          <span class="dg-muted">{{ model.depts.length ? '含下级部门' : '没有指定部门' }}</span>
        </div>
        <ElSelect
          v-if="memberFields.length"
          v-model="model.fields"
          multiple
          :multiple-limit="limits.max_fields"
          clearable
          placeholder="单据里填的人：选一个成员字段（可以不选）"
          class="dg-select-wide"
        >
          <ElOption v-for="f in memberFields" :key="f.id" :value="f.id" :label="`「${f.label}」里选的人`" />
        </ElSelect>
      </div>
    </div>

    <div class="dg-notify__row">
      <span class="dg-notify__label">标题</span>
      <div class="dg-notify__body">
        <ElInput ref="titleRef" v-model="model.title" :maxlength="limits.title_max" show-word-limit placeholder="如：有新的单据待处理" />
        <ElDropdown trigger="click" max-height="260px" @command="(id: string) => insertField('title', id)">
          <ElButton link type="primary">插入单据里的内容</ElButton>
          <template #dropdown>
            <ElDropdownMenu>
              <ElDropdownItem v-for="f in sourceFields" :key="f.id" :command="f.id">{{ labels.get(f.id) }}</ElDropdownItem>
            </ElDropdownMenu>
          </template>
        </ElDropdown>
      </div>
    </div>
    <div class="dg-notify__row">
      <span class="dg-notify__label">正文</span>
      <div class="dg-notify__body">
        <ElInput ref="contentRef" v-model="model.content" type="textarea" :rows="4" :maxlength="limits.content_max" show-word-limit placeholder="想让收到的人看到什么" />
        <ElDropdown trigger="click" max-height="260px" @command="(id: string) => insertField('content', id)">
          <ElButton link type="primary">插入单据里的内容</ElButton>
          <template #dropdown>
            <ElDropdownMenu>
              <ElDropdownItem v-for="f in sourceFields" :key="f.id" :command="f.id">{{ labels.get(f.id) }}</ElDropdownItem>
            </ElDropdownMenu>
          </template>
        </ElDropdown>
        <p class="dg-field-note">双大括号里的名称会换成这张单据填的内容。收到的人没有权限看这张单据时，那一处显示「（无权查看）」。<template v-if="limits.max_recipients">一次最多通知 {{ limits.max_recipients }} 人。</template></p>
      </div>
    </div>
    <div class="dg-notify__row">
      <span class="dg-notify__label">点开看</span>
      <div class="dg-notify__body">
        <ElRadioGroup v-model="model.link">
          <ElRadio value="source">提交的这张「{{ sourceName }}」</ElRadio>
          <ElRadio v-if="canLinkTarget" value="target">生成出来的「{{ targetName || '单据' }}」</ElRadio>
        </ElRadioGroup>
        <p v-if="manyTargets && model.link === 'target'" class="dg-field-note">明细有好几行、生成了不止一张时，点开的是提交的这张「{{ sourceName }}」。</p>
      </div>
    </div>
  </div>
</template>
