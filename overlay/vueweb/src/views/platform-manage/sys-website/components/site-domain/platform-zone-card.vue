<script setup lang="ts">
import { computed, ref, watch } from 'vue';
import { ElButton, ElCard, ElInput, ElMessage, ElMessageBox, ElOption, ElSelect, ElTag } from 'element-plus';
import { type BillingCompanyBrief, fetchCompanies } from '@/service/api/billing-admin';
import { type CdnSettings, type CdnSettingsPatch, cdnErrorMessage, isCancelled, saveCdnSettings } from '@/service/api/site-domain-admin';
import { toApiFailure } from '@/service/api/website-domain';

/** 平台自己的主域名：哪家是官方企业、哪些名字留着不给绑。两块分开保存；最后都由后端核对 */
defineOptions({ name: 'SiteDomainPlatformZone' });

const props = defineProps<{ s: CdnSettings }>();
const emit = defineEmits<{ (e: 'saved', s: CdnSettings): void; (e: 'conflict'): void }>();

const zone = computed(() => props.s.platform_zone || '');
const official = computed(() => props.s.official_company || null);
const saving = ref('');

async function save(block: string, patch: CdnSettingsPatch, done: string): Promise<unknown> {
  saving.value = block;
  try {
    emit('saved', await saveCdnSettings(props.s.revision, patch));
    ElMessage.success(done);
    return null;
  } catch (e) {
    if (isCancelled(e)) return e;
    const code = toApiFailure(e).code;
    if (code === 'OFFICIAL_COMPANY_NAME') return e;
    ElMessage.error({ message: cdnErrorMessage(e, '没有保存成功'), duration: 6000 });
    if (code === 'CDN_SETTINGS_CONFLICT') emit('conflict');
    return e;
  } finally {
    saving.value = '';
  }
}

// ------------------------------------------------------------------ 官方企业
const editing = ref(false);
const picked = ref<number | null>(null);
const options = ref<BillingCompanyBrief[]>([]);
const searching = ref(false);
const searchFailed = ref(false);
let turn = 0;

async function search(keyword: string): Promise<void> {
  const mine = ++turn;
  searching.value = true;
  searchFailed.value = false;
  try {
    const r = await fetchCompanies({ keyword: keyword.trim() || undefined, page: 1, per_page: 20 });
    if (mine === turn) options.value = r.items;
  } catch {
    if (mine === turn) {
      options.value = [];
      searchFailed.value = true;
    }
  } finally {
    if (mine === turn) searching.value = false;
  }
}

function startPick(): void {
  picked.value = null;
  editing.value = true;
}

const ask = (name: string, extra = ''): Promise<boolean> =>
  ElMessageBox.confirm(`${extra}以后只有「${name}」能把 ${zone.value} 和它下面的域名绑到自己的官网，别的企业都不行。确定是这家吗？`, `官方企业：${name}`, {
    type: 'warning',
    confirmButtonText: `确定，就是「${name}」`,
    cancelButtonText: '再看看',
  }).then(
    () => true,
    () => false,
  );

async function saveOfficial(): Promise<void> {
  const c = options.value.find((x) => x.company_id === picked.value);
  if (!c || !(await ask(c.company_name))) return;
  let name = c.company_name;
  for (let i = 0; i < 2; i++) {
    const e = await save('official', { official_company: { id: c.company_id, name } }, `已设「${name}」为官方企业`);
    if (!e) {
      editing.value = false;
      return;
    }
    const f = toApiFailure(e);
    if (f.code !== 'OFFICIAL_COMPANY_NAME') return;
    // 搜索列表里的名称旧了：换成现在的名称再问一次
    name = String(f.data.name || '');
    if (!name || !(await ask(name, '这家企业改过名。'))) return;
  }
}

async function clearOfficial(): Promise<void> {
  const ok = await ElMessageBox.confirm(`不设官方企业后，谁都不能绑 ${zone.value} 下的域名。确定吗？`, '不设官方企业', { type: 'warning', confirmButtonText: '确定', cancelButtonText: '取消' }).catch(() => null);
  if (ok) await save('official', { official_company: null }, '已改成不设官方企业');
}

// ------------------------------------------------------------------ 保留名单
const names = ref<string[]>([]);
const input = ref('');
const short = (d: string): string => (d.endsWith(`.${zone.value}`) ? d.slice(0, -zone.value.length - 1) : d);
const saved = computed(() => (props.s.reserved_domains || []).map(short));
const fixed = computed(() => (props.s.reserved_fixed || []).map(short));
const changed = computed(() => [...names.value].sort().join(',') !== [...saved.value].sort().join(','));
watch(
  () => saved.value.join(','),
  () => {
    names.value = [...saved.value];
  },
  { immediate: true },
);

function add(): void {
  const list = input.value
    .split(/[\s,，、;；]+/)
    .map((x) => short(x.trim().toLowerCase().replace(/\.+$/, '')))
    .filter(Boolean);
  for (const n of list) if (!names.value.includes(n) && !fixed.value.includes(n)) names.value.push(n);
  input.value = '';
}

async function saveNames(): Promise<void> {
  if (input.value.trim()) add();
  const gone = saved.value.filter((n) => !names.value.includes(n));
  if (gone.length) {
    const ok = await ElMessageBox.confirm(`拿掉以后，官方企业就能把 ${gone.map((n) => `${n}.${zone.value}`).join('、')} 绑成官网。要是还有别的系统在用这些地址，改了解析它们就打不开了。确定吗？`, '拿掉保留的名字', {
      type: 'warning',
      confirmButtonText: '确定拿掉',
      cancelButtonText: '取消',
    }).catch(() => null);
    if (!ok) return;
  }
  await save('names', { reserved_domains: [...names.value] }, '保留名单已保存');
}
</script>

<template>
  <ElCard shadow="never">
    <template #header
      ><b>平台自己的域名（{{ zone }}）</b></template
    >
    <div class="pz">
      <h4>哪家企业能用</h4>
      <p class="pz-tip">只有选定的「官方企业」能把 {{ zone }} 和它下面的域名绑到官网，绑的时候照样要加验证记录。没选就谁都不能绑。</p>
      <div v-if="!editing" class="pz-row">
        <b v-if="official" class="pz-name">{{ official.name }}</b>
        <ElTag v-else type="info">还没选</ElTag>
        <ElButton size="small" @click="startPick">{{ official ? '换一家' : '选一家企业' }}</ElButton>
        <ElButton v-if="official" size="small" text type="danger" :loading="saving === 'official'" @click="clearOfficial">不设了</ElButton>
      </div>
      <div v-else class="pz-row">
        <ElSelect v-model="picked" filterable remote :remote-method="search" :loading="searching" placeholder="输入企业名称搜索" class="pz-pick" :no-data-text="searchFailed ? '没搜成功，请再试一次' : '没有找到这个名称的企业'" @visible-change="(o: boolean) => o && !options.length && search('')">
          <ElOption v-for="c in options" :key="c.company_id" :label="c.company_name" :value="c.company_id">
            <span>{{ c.company_name }}</span><span class="pz-id">编号 {{ c.company_id }}</span>
          </ElOption>
        </ElSelect>
        <ElButton type="primary" :disabled="!picked" :loading="saving === 'official'" @click="saveOfficial">下一步，确认名称</ElButton>
        <ElButton @click="editing = false">取消</ElButton>
      </div>

      <h4>留着不给绑的名字</h4>
      <p class="pz-tip">下面这些平台正在用，谁都不能绑，这里也去不掉：</p>
      <div class="pz-tags"><ElTag v-for="n in fixed" :key="n" type="info" effect="plain">{{ n }}</ElTag></div>
      <p class="pz-tip">下面这些可以增减。只写 {{ zone }} 前面那一段，例如 api；它下面的名字也一起留着。</p>
      <div class="pz-tags">
        <ElTag v-for="n in names" :key="n" closable @close="names = names.filter((x) => x !== n)">{{ n }}</ElTag>
        <span v-if="!names.length" class="pz-tip">一个都没有</span>
      </div>
      <div class="pz-row">
        <ElInput v-model="input" class="pz-add" placeholder="加一个，例如 shop；多个用逗号隔开" maxlength="500" @keydown.enter.prevent="add" />
        <ElButton :disabled="!input.trim()" @click="add">加上</ElButton>
        <ElButton type="primary" :disabled="!changed && !input.trim()" :loading="saving === 'names'" @click="saveNames">保存名单</ElButton>
      </div>
    </div>
  </ElCard>
</template>

<style scoped lang="scss">
.pz {
  h4 {
    margin: 4px 0;
    font-size: 14px;
    font-weight: 600;
  }
  h4:not(:first-child) {
    margin-top: 20px;
  }
}
.pz-tip {
  font-size: 12px;
  line-height: 1.8;
  color: var(--el-text-color-secondary);
}
.pz-row {
  display: flex;
  flex-wrap: wrap;
  gap: 8px;
  align-items: center;
  margin-top: 8px;
}
.pz-name {
  min-width: 0;
  word-break: break-all;
}
.pz-pick,
.pz-add {
  flex: 1 1 240px;
  max-width: 360px;
}
.pz-id {
  float: right;
  margin-left: 12px;
  font-size: 12px;
  color: var(--el-text-color-secondary);
}
.pz-tags {
  display: flex;
  flex-wrap: wrap;
  gap: 6px;
  margin: 6px 0 10px;
}
</style>
