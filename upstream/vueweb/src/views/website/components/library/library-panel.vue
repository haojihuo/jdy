<script setup lang="ts">
import { computed, h, onMounted, ref, watch } from 'vue';
import { ElEmpty, ElInput, ElMessage, ElMessageBox, ElOption, ElPagination, ElRadioButton, ElRadioGroup, ElSelect, vLoading } from 'element-plus';
import {
  type LibraryFacets,
  type LibraryItemDto,
  type LibrarySetDto,
  extractWebsiteErrorMessage,
  websiteApi,
} from '@/service/api/website';
import { rememberLibrary } from '../schema-form/asset-cache';
import { httpLink } from './library-view';

/**
 * 平台素材浏览（product/50）：按风格、行业、颜色、文字深浅筛选 + 分页。
 * mode = item 选一张；mode = set 选一套轮播。点中就抛事件，怎么写进参数由用的地方决定。
 */
defineOptions({ name: 'WebsiteLibraryPanel' });

const props = withDefaults(defineProps<{ mode: 'item' | 'set'; selected?: string; defaultText?: '' | 'light' }>(), { selected: '', defaultText: '' });
const emit = defineEmits<{ pick: [item: LibraryItemDto]; pickSet: [set: LibrarySetDto] }>();

const facets = ref<LibraryFacets | null>(null);
const filter = ref({ style: '', industry: '', color: '', text: props.defaultText as string, kind: '', q: '' });
const page = ref(1);
const total = ref(0);
const items = ref<LibraryItemDto[]>([]);
const sets = ref<LibrarySetDto[]>([]);
const loading = ref(false);
const failed = ref('');
const perPage = computed(() => (props.mode === 'set' ? 12 : 24));
const count = (f: { items: number; sets: number }): number => (props.mode === 'set' ? f.sets : f.items);
const options = (list: LibraryFacets['styles'] | undefined) => (list || []).filter((f) => count(f) > 0);
const empty = computed(() => (props.mode === 'set' ? sets.value : items.value).length === 0);

let seq = 0;
async function load(): Promise<void> {
  const my = ++seq;
  loading.value = true;
  failed.value = '';
  try {
    const api = await websiteApi();
    const q = { ...filter.value, q: filter.value.q.trim(), page: page.value, per_page: perPage.value };
    if (props.mode === 'set') {
      const r = await api.librarySets(q);
      if (my !== seq) return;
      sets.value = r.items;
      total.value = r.total;
      r.items.forEach((s) => rememberLibrary(s.items));
    } else {
      const r = await api.libraryItems(q);
      if (my !== seq) return;
      items.value = r.items;
      total.value = r.total;
      rememberLibrary(r.items);
    }
  } catch (error) {
    if (my !== seq) return;
    items.value = [];
    sets.value = [];
    total.value = 0;
    failed.value = extractWebsiteErrorMessage(error, '平台素材没有加载出来');
  } finally {
    if (my === seq) loading.value = false;
  }
}

let timer: ReturnType<typeof setTimeout> | null = null;
watch(
  filter,
  () => {
    page.value = 1;
    if (timer) clearTimeout(timer);
    timer = setTimeout(load, 200);
  },
  { deep: true },
);

onMounted(async () => {
  load();
  try {
    facets.value = await (await websiteApi()).libraryFacets();
  } catch {
    // 筛选项拿不到不影响浏览
  }
});

const TYPES: Record<string, string> = { own: '平台自制', cc0: 'CC0（可自由使用）', pd: '公有领域' };
async function showSource(item: LibraryItemDto): Promise<void> {
  try {
    const s = await (await websiteApi()).librarySource(item.id);
    const link = (url: string, text: string) => (httpLink(url) ? h('a', { href: httpLink(url), target: '_blank', rel: 'noopener noreferrer', class: 'text-primary' }, text) : text);
    const rows: [string, unknown][] = [['编号', item.id], ['类型', TYPES[s.type] || s.type || '—']];
    if (s.author) rows.push(['作者', s.author]);
    if (s.license) rows.push(['许可', link(s.license_url, s.license)]);
    if (httpLink(s.page)) rows.push(['来源', link(s.page, '打开来源页面')]);
    await ElMessageBox.alert(h('div', rows.map(([k, v]) => h('p', { style: 'margin:4px 0' }, [`${k}：`, v as string]))), `图片来源 · ${item.name}`, { confirmButtonText: '知道了' });
  } catch (error) {
    if (error instanceof Error) ElMessage.error(extractWebsiteErrorMessage(error, '来源没有加载出来'));
  }
}
</script>

<template>
  <div class="wlib">
    <div class="wlib__styles">
      <button type="button" class="wlib__chip" :class="{ on: !filter.style }" @click="filter.style = ''">全部风格{{ facets ? ` ${count(facets.total)}` : '' }}</button>
      <button v-for="s in options(facets?.styles)" :key="s.key" type="button" class="wlib__chip" :class="{ on: filter.style === s.key }" @click="filter.style = s.key">{{ s.title }} {{ count(s) }}</button>
    </div>
    <div class="wlib__filters">
      <ElSelect v-model="filter.industry" clearable placeholder="行业" class="w-130px" size="small" aria-label="行业">
        <ElOption v-for="f in options(facets?.industries)" :key="f.key" :value="f.key" :label="`${f.title}（${count(f)}）`" />
      </ElSelect>
      <ElSelect v-model="filter.color" clearable placeholder="颜色" class="w-110px" size="small" aria-label="颜色">
        <ElOption v-for="f in options(facets?.colors)" :key="f.key" :value="f.key" :label="`${f.title}（${count(f)}）`" />
      </ElSelect>
      <ElRadioGroup v-model="filter.text" size="small">
        <ElRadioButton value="">深浅不限</ElRadioButton>
        <ElRadioButton value="light">深色图配白字</ElRadioButton>
        <ElRadioButton value="dark">浅色图配深字</ElRadioButton>
      </ElRadioGroup>
      <ElInput v-model="filter.q" clearable placeholder="搜名称" class="w-140px" size="small" maxlength="40" />
      <span class="wlib__total">共 {{ total }} {{ props.mode === 'set' ? '套' : '张' }}</span>
    </div>

    <div v-loading="loading" class="wlib__body">
      <ElEmpty v-if="!loading && empty" :description="failed || (facets && count(facets.total) === 0 ? '平台素材还没有上架' : '没有符合条件的，换个筛选试试')" :image-size="80" />
      <div v-if="props.mode === 'item'" class="wlib__grid">
        <div v-for="i in items" :key="i.id" class="wlib-card" :class="{ on: i.id === props.selected }">
          <button type="button" class="wlib-card__pic" :title="i.alt" :data-lib="i.id" @click="emit('pick', i)"><img :src="i.urls.thumb" :alt="i.alt" loading="lazy" /></button>
          <div class="wlib-card__foot">
            <span class="wlib-card__name">{{ i.name }}</span>
            <button type="button" class="wlib-card__src" @click="showSource(i)">来源</button>
          </div>
        </div>
      </div>
      <div v-else class="wlib__grid wlib__grid--set">
        <div v-for="s in sets" :key="s.id" class="wlib-card" :class="{ on: s.id === props.selected }">
          <button type="button" class="wlib-card__set" :data-lib-set="s.id" @click="emit('pickSet', s)"><img v-for="i in s.items" :key="i.id" :src="i.urls.thumb" :alt="i.alt" loading="lazy" /></button>
          <div class="wlib-card__foot">
            <span class="wlib-card__name">{{ s.name }}</span>
            <span class="wlib-card__meta">{{ s.items.length }} 张 · {{ s.text === 'dark' ? '深色字' : s.text === 'light' ? '白字' : '深浅混合' }}</span>
          </div>
        </div>
      </div>
    </div>
    <ElPagination v-if="total > perPage" v-model:current-page="page" class="wlib__pager" small background layout="prev, pager, next" :page-size="perPage" :total="total" @current-change="load" />
  </div>
</template>

<style scoped lang="scss">
.wlib__styles,
.wlib__filters {
  display: flex;
  flex-wrap: wrap;
  gap: 8px;
  align-items: center;
  margin-bottom: 10px;
}
.wlib__chip {
  border: 1px solid var(--el-border-color);
  background: var(--el-bg-color);
  color: var(--el-text-color-regular);
  border-radius: 14px;
  padding: 3px 12px;
  font-size: 13px;
  cursor: pointer;
  &.on {
    border-color: var(--el-color-primary);
    color: var(--el-color-primary);
    background: var(--el-color-primary-light-9);
  }
}
.wlib__total {
  margin-left: auto;
  font-size: 12px;
  color: var(--el-text-color-secondary);
}
.wlib__body {
  min-height: 240px;
  max-height: 52vh;
  overflow-y: auto;
}
.wlib__grid {
  display: grid;
  grid-template-columns: repeat(auto-fill, minmax(200px, 1fr));
  gap: 12px;
}
.wlib__grid--set {
  grid-template-columns: repeat(auto-fill, minmax(270px, 1fr));
}
.wlib-card {
  border: 1px solid var(--el-border-color-lighter);
  border-radius: 6px;
  overflow: hidden;
  &:hover,
  &.on {
    border-color: var(--el-color-primary);
  }
}
.wlib-card__pic,
.wlib-card__set {
  display: block;
  width: 100%;
  padding: 0;
  border: 0;
  cursor: pointer;
  background: var(--el-fill-color-light);
}
.wlib-card__pic img {
  display: block;
  width: 100%;
  aspect-ratio: 5 / 2;
  object-fit: cover;
}
.wlib-card__set {
  display: grid;
  grid-template-columns: 1fr 1fr;
  gap: 2px;
  img {
    display: block;
    width: 100%;
    aspect-ratio: 5 / 2;
    object-fit: cover;
  }
  img:first-child {
    grid-column: 1 / -1;
  }
}
.wlib-card__foot {
  display: flex;
  justify-content: space-between;
  gap: 6px;
  padding: 5px 8px;
  font-size: 12px;
}
.wlib-card__name {
  overflow: hidden;
  text-overflow: ellipsis;
  white-space: nowrap;
}
.wlib-card__meta {
  flex-shrink: 0;
  color: var(--el-text-color-secondary);
}
.wlib-card__src {
  border: 0;
  background: none;
  padding: 0;
  flex-shrink: 0;
  font-size: 12px;
  color: var(--el-text-color-secondary);
  cursor: pointer;
  &:hover {
    color: var(--el-color-primary);
  }
}
.wlib__pager {
  margin-top: 10px;
  justify-content: flex-end;
}
</style>
