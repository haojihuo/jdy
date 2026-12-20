<script setup lang="ts">
import { computed, inject } from 'vue';
import {
  ElAlert,
  ElButton,
  ElCheckbox,
  ElCheckboxGroup,
  ElForm,
  ElFormItem,
  ElInput,
  ElInputNumber,
  ElOption,
  ElRadioButton,
  ElRadioGroup,
  ElSelect,
  ElSwitch,
} from 'element-plus';
import { Delete, Plus } from '@element-plus/icons-vue';
import { PURPOSES } from '@/service/api/partner-flow';
import { DESIGNER_KEY } from '../model';

/**
 * 自动类节点与结束节点配置：自动动作 / 通知 / 结束（通过）/ 结束（驳回）（P2 §3.3、§3.5 C10）。
 * 用途的内置终态效果（开通角色、改档位、注销…）由引擎在「结束（通过）」时自动执行，不需要在这里放动作；
 * 自动动作只做额外的事（发礼包、上名录、打标签、发消息…）。
 */
defineOptions({ name: 'PartnerConfigAuto' });

const props = defineProps<{ node: Api.PartnerFlow.GraphNode }>();
const ctx = inject(DESIGNER_KEY)!;
const ro = computed(() => ctx.readonly.value);
const c = computed(() => props.node.config);
(c.value.actions ?? []).forEach((a: { params?: Record<string, unknown> }) => {
  if (!a.params) a.params = {};
});

/** 动作类型与参数以引擎 ActionRunner 为准；参数直接放在动作对象上（如 {type:'set_flag', flag, on}） */
const ACTIONS: { value: string; label: string; reserved?: boolean; param?: 'notify' | 'todo' | 'event' | 'flag' | 'plan' | 'tag' }[] = [
  { value: 'notify', label: '发消息', param: 'notify' },
  { value: 'todo', label: '给企业发待办', param: 'todo' },
  { value: 'grant_gift', label: '发档位礼包 / 赠送权益' },
  { value: 'directory_on', label: '上名录' },
  { value: 'directory_off', label: '下名录' },
  { value: 'homepage_draft', label: '生成主页草稿' },
  { value: 'tag', label: '打标签', param: 'tag' },
  { value: 'set_flag', label: '设置限制标记', param: 'flag' },
  { value: 'activate_role', label: '开通角色（加身份流程用）' },
  { value: 'set_plan', label: '设档位', param: 'plan' },
  { value: 'emit_event', label: '发事件', param: 'event' },
  { value: 'coupon', label: '发券（预留）', reserved: true },
  { value: 'webhook', label: '调 Webhook（二期）', reserved: true },
];

const actionMeta = (t: string) => ACTIONS.find((a) => a.value === t);

function addAction() {
  c.value.actions = [...(c.value.actions ?? []), { type: 'grant_gift', params: {} }];
}

/** 接收方：applicant / super_admin / partner_admin / post:<岗位编码> / user:<平台人员 id> */
const RECEIVERS = [
  { value: 'applicant', label: '申请人' },
  { value: 'super_admin', label: '企业超管' },
  { value: 'partner_admin', label: '企业伙伴管理员' },
];
function splitTo(list: string[] | undefined) {
  const to = list ?? [];
  return {
    simple: to.filter((t) => !t.includes(':')),
    posts: to.filter((t) => t.startsWith('post:')).map((t) => t.slice(5)),
    users: to.filter((t) => t.startsWith('user:')).map((t) => t.slice(5)),
  };
}
function joinTo(p: { simple: string[]; posts: string[]; users: (string | number)[] }) {
  return [...p.simple, ...p.posts.map((x) => `post:${x}`), ...p.users.map((x) => `user:${x}`)];
}
/** 给「通知节点 config.to」或「notify 动作 a.to」生成三个双向绑定 */
function toModel(target: Record<string, any>) {
  return {
    get simple() {
      return splitTo(target.to).simple;
    },
    set simple(v: string[]) {
      target.to = joinTo({ ...splitTo(target.to), simple: v });
    },
    get posts() {
      return splitTo(target.to).posts;
    },
    set posts(v: string[]) {
      target.to = joinTo({ ...splitTo(target.to), posts: v });
    },
    get users() {
      return splitTo(target.to).users;
    },
    set users(v: string[]) {
      target.to = joinTo({ ...splitTo(target.to), users: v.map(String) });
    },
  };
}
const nodeTo = computed(() => toModel(c.value));

const EFFECT_TEXT: Partial<Record<Api.PartnerFlow.Purpose, string>> = {
  onboard: '创建伙伴主体（如无）+ 开通角色 + 设初始档位 + 发档位礼包 + 按档位决定是否上名录',
  add_role: '开通该角色（主体复用）',
  upgrade: '改档位、补发差额权益、名录资格重算',
  downgrade: '改档位、回收超出权益',
  renew: '延长身份有效期、解除暂停',
  exit: '注销身份、下名录、保证金进入冻结期后转入企业余额',
  reactivate: '恢复身份状态',
  profile_change: '把变更写入伙伴档案',
  fragment: '无（片段）',
};
</script>

<template>
  <ElForm label-position="top" size="small" :disabled="ro">
    <!-- 自动动作 -->
    <template v-if="node.type === 'action'">
      <p class="pca-muted">按顺序执行；有副作用的动作（开通、发权益、上名录）请放在审核通过之后。</p>
      <div v-for="(a, i) in c.actions" :key="i" class="pca-card">
        <div class="pca-row">
          <ElSelect v-model="a.type" class="flex-1">
            <ElOption v-for="o in ACTIONS" :key="o.value" :value="o.value" :label="o.label" :disabled="o.reserved" />
          </ElSelect>
          <ElButton v-if="!ro" link type="danger" :icon="Delete" @click="c.actions.splice(i, 1)" />
        </div>
        <template v-if="actionMeta(a.type)?.param === 'notify'">
          <ElSelect :model-value="toModel(a).simple" multiple placeholder="接收方（默认申请人）" class="mt-6px w-full" @update:model-value="(v: string[]) => (toModel(a).simple = v)">
            <ElOption v-for="r in RECEIVERS" :key="r.value" :value="r.value" :label="r.label" />
          </ElSelect>
          <ElInput v-model="a.title" placeholder="标题（空 = 节点名）" class="mt-6px" />
          <ElInput v-model="a.content" type="textarea" :rows="2" placeholder="内容（可用 {company_name} 等变量）" class="mt-6px" />
        </template>
        <ElInput v-else-if="actionMeta(a.type)?.param === 'todo'" v-model="a.title" placeholder="待办标题（空 = 节点名）" class="mt-6px" />
        <ElInput v-else-if="actionMeta(a.type)?.param === 'event'" v-model="a.event_type" placeholder="事件类型，如 partner.custom.xxx" class="mt-6px" />
        <ElInput v-else-if="actionMeta(a.type)?.param === 'tag'" v-model="a.params.tag" placeholder="标签名" class="mt-6px" />
        <div v-else-if="actionMeta(a.type)?.param === 'flag'" class="pca-row mt-6px">
          <ElInput v-model="a.flag" placeholder="标记编码，如 NO_NEW_ORDER" />
          <ElSwitch :model-value="a.on !== false" active-text="设置" inactive-text="清除" @update:model-value="(v: string | number | boolean) => (a.on = Boolean(v))" />
        </div>
        <div v-else-if="actionMeta(a.type)?.param === 'plan'" class="pca-row mt-6px">
          <ElInput v-model="a.plan_code" placeholder="档位编码（空 = 申请的目标档位）" />
          <ElSelect v-model="a.when" placeholder="生效" class="w-120px">
            <ElOption value="NOW" label="立即" />
            <ElOption value="PERIOD_END" label="本期到期后" />
          </ElSelect>
        </div>
      </div>
      <ElButton v-if="!ro" :icon="Plus" class="w-full" @click="addAction">添加动作</ElButton>
      <ElFormItem label="失败重试次数（之后暂停实例并告警）" class="mt-12px">
        <ElInputNumber v-model="c.retry" :min="0" :max="10" controls-position="right" />
      </ElFormItem>
    </template>

    <!-- 通知 -->
    <template v-else-if="node.type === 'notify'">
      <ElFormItem label="接收方">
        <ElCheckboxGroup v-model="nodeTo.simple">
          <ElCheckbox v-for="r in RECEIVERS" :key="r.value" :value="r.value">{{ r.label }}</ElCheckbox>
        </ElCheckboxGroup>
      </ElFormItem>
      <ElFormItem label="平台岗位（岗位全部成员）">
        <ElSelect v-model="nodeTo.posts" multiple clearable>
          <ElOption v-for="p in ctx.options.posts" :key="p.id" :value="String(p.id)" :label="p.name" />
        </ElSelect>
      </ElFormItem>
      <ElFormItem label="指定平台人员">
        <ElSelect v-model="nodeTo.users" multiple filterable clearable>
          <ElOption v-for="u in ctx.options.reviewers" :key="u.id" :value="String(u.id)" :label="u.name" />
        </ElSelect>
      </ElFormItem>
      <ElFormItem label="渠道">
        <ElCheckboxGroup v-model="c.channels">
          <ElCheckbox value="inbox">站内信</ElCheckbox>
          <ElCheckbox value="sms">短信</ElCheckbox>
          <ElCheckbox value="email">邮件</ElCheckbox>
        </ElCheckboxGroup>
      </ElFormItem>
      <ElFormItem label="标题">
        <ElInput v-model="c.title" />
      </ElFormItem>
      <ElFormItem label="内容（可插变量：{company_name} {role_name} {tier_name} {instance_no}）">
        <ElInput v-model="c.content" type="textarea" :rows="4" />
      </ElFormItem>
      <p class="pca-muted">夜间（22:00–08:00）短信自动延后；平台系统通知短信不计企业额度。</p>
    </template>

    <!-- 结束（通过） -->
    <template v-else-if="node.type === 'end_pass'">
      <ElAlert v-if="ctx.purpose.value" type="success" :closable="false" show-icon class="mb-8px" :title="`到达这里时自动执行「${PURPOSES[ctx.purpose.value].label}」的内置效果`" :description="EFFECT_TEXT[ctx.purpose.value]" />
      <ElFormItem label="生效时间">
        <ElRadioGroup v-model="c.effect_when">
          <ElRadioButton value="">按用途默认</ElRadioButton>
          <ElRadioButton value="NOW">立即</ElRadioButton>
          <ElRadioButton value="PERIOD_END">本期到期后（降级默认）</ElRadioButton>
        </ElRadioGroup>
      </ElFormItem>
      <ElFormItem label="结果页文案">
        <ElInput v-model="c.message" type="textarea" :rows="3" placeholder="如：恭喜成为认证服务商！" />
      </ElFormItem>
      <ElFormItem label="结果页展示的权益（每行一条）">
        <ElInput
          :model-value="(c.benefits ?? []).join('\n')"
          type="textarea"
          :rows="3"
          @update:model-value="(v: string) => (c.benefits = v.split('\n').map((s) => s.trim()).filter(Boolean))"
        />
      </ElFormItem>
    </template>

    <!-- 结束（驳回） -->
    <template v-else-if="node.type === 'end_reject'">
      <ElFormItem label="驳回文案">
        <ElInput v-model="c.message" type="textarea" :rows="3" />
      </ElFormItem>
      <ElFormItem label="冷却期（天，空 = 按门槛默认，0 = 不冷却）">
        <ElInputNumber v-model="c.cooldown_days" :min="0" :max="365" controls-position="right" />
      </ElFormItem>
      <p class="pca-muted">已缴费用按各缴费节点配置的退款策略处理。</p>
    </template>

    <p v-else-if="node.type === 'start'" class="pca-muted">「开始」没有配置项：门槛在「门槛条件」页按角色 × 档位 × 用途配置，不在流程里。</p>
  </ElForm>
</template>

<style scoped>
.pca-muted {
  margin: 0 0 8px;
  font-size: 12px;
  color: var(--el-text-color-secondary);
}

.pca-card {
  padding: 8px;
  margin-bottom: 8px;
  border: 1px solid var(--el-border-color-lighter);
  border-radius: 6px;
}

.pca-row {
  display: flex;
  gap: 6px;
  align-items: center;
}
</style>
