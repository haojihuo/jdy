<script setup lang="ts">
import { computed, ref, watch } from 'vue';
import { ElButton, ElDialog, ElEmpty, ElInput, ElTag } from 'element-plus';
import type { SectionDef } from '@/service/api/website';

/**
 * 企业官网 S3：添加区块 —— 列出区块目录（S2 的 18 个区块，按分类），选区块和变体后插到当前选中区块后面。
 * 站点级区块（导航 / 页脚）不进页面，在编辑器顶部 / 底部单独改；目录里 status 不是 listed 的（H10 草稿 / 审核中）不显示。
 */
defineOptions({ name: 'WebsiteAddSectionDialog' });

const visible = defineModel<boolean>({ default: false });
const props = defineProps<{ defs: SectionDef[] }>();
const emit = defineEmits<{ add: [type: string, variant: string] }>();

const keyword = ref('');
const picked = ref<SectionDef | null>(null);
const variant = ref('');

watch(visible, (v) => {
  if (v) {
    keyword.value = '';
    picked.value = null;
    variant.value = '';
  }
});

const usable = computed(() =>
  props.defs.filter((d) => {
    if (d.status && d.status !== 'listed') return false;
    if (d.siteLevel) return false;
    const k = keyword.value.trim();
    return !k || d.title.includes(k) || (d.description || '').includes(k) || d.type.includes(k);
  }),
);

const groups = computed(() => {
  const map = new Map<string, SectionDef[]>();
  usable.value.forEach((d) => {
    const c = d.category || '常用';
    if (!map.has(c)) map.set(c, []);
    map.get(c)!.push(d);
  });
  return [...map.entries()];
});

/** Q5：授权不可用（过期 / 撤销但草稿里在用）的服务商区块留在列表里提示，不能再添加（服务端 EditorGate 也会 403） */
function expired(d: SectionDef): boolean {
  return Boolean(d.marketLicense && !d.marketLicense.usable);
}

function pick(d: SectionDef): void {
  if (expired(d)) return;
  picked.value = d;
  variant.value = d.variants[0]?.key || '';
}

function confirm(): void {
  if (!picked.value || expired(picked.value)) return;
  emit('add', picked.value.type, variant.value || picked.value.variants[0]?.key || 'default');
  visible.value = false;
}
</script>

<template>
  <ElDialog v-model="visible" title="添加区块" width="760px" append-to-body>
    <ElInput v-model="keyword" placeholder="搜索区块，例如：新闻、案例、留言" clearable class="mb-12px" />
    <div class="asd">
      <div class="asd__list">
        <ElEmpty v-if="groups.length === 0" description="没有可添加的区块" :image-size="80" />
        <div v-for="[cat, list] in groups" :key="cat" class="asd__group">
          <h6>{{ cat }}</h6>
          <div class="asd__grid">
            <div
              v-for="d in list"
              :key="d.type"
              class="asd__card"
              :class="{ on: picked?.type === d.type, off: expired(d) }"
              :title="expired(d) ? '授权已过期：草稿里已有的这个区块还在，续费后才能再添加' : undefined"
              @click="pick(d)"
              @dblclick="pick(d); confirm()"
            >
              <b>{{ d.title }}</b>
              <span>{{ d.description || `${d.variants.length} 种样式` }}</span>
              <ElTag v-if="d.collection" size="small" type="success" effect="plain">可取表单数据</ElTag>
              <ElTag v-if="expired(d)" size="small" type="danger" effect="plain">授权已过期</ElTag>
              <ElTag v-else-if="d.marketLicense" size="small" type="warning" effect="plain">已购</ElTag>
            </div>
          </div>
        </div>
      </div>
      <div class="asd__side">
        <template v-if="picked">
          <h5>{{ picked.title }}</h5>
          <p class="asd__desc">{{ picked.description }}</p>
          <p class="asd__sub">选择样式</p>
          <div
            v-for="v in picked.variants"
            :key="v.key"
            class="asd__var"
            :class="{ on: variant === v.key }"
            @click="variant = v.key"
          >
            <img v-if="v.thumbnail" :src="v.thumbnail" alt="" />
            <span>{{ v.title }}</span>
          </div>
        </template>
        <p v-else class="asd__desc">先在左边选一个区块</p>
      </div>
    </div>
    <template #footer>
      <ElButton @click="visible = false">取消</ElButton>
      <ElButton type="primary" :disabled="!picked" @click="confirm">添加</ElButton>
    </template>
  </ElDialog>
</template>

<style scoped lang="scss">
.asd__card.off {
  cursor: not-allowed;
  opacity: 0.6;
}
.asd {
  display: flex;
  gap: 16px;
  height: 440px;
}
.asd__list {
  flex: 1;
  overflow-y: auto;
}
.asd__group h6 {
  font-size: 12px;
  color: var(--el-text-color-secondary);
  margin: 4px 0 8px;
  font-weight: 500;
}
.asd__grid {
  display: grid;
  grid-template-columns: repeat(3, 1fr);
  gap: 8px;
  margin-bottom: 12px;
}
.asd__card {
  border: 1px solid var(--el-border-color-lighter);
  border-radius: 8px;
  padding: 10px;
  cursor: pointer;
  display: flex;
  flex-direction: column;
  gap: 4px;
  font-size: 13px;
  span {
    font-size: 12px;
    color: var(--el-text-color-secondary);
    line-height: 1.5;
  }
  &.on {
    border-color: var(--el-color-primary);
    background: var(--el-color-primary-light-9);
  }
  .el-tag {
    align-self: flex-start;
  }
}
.asd__side {
  width: 220px;
  border-left: 1px solid var(--el-border-color-lighter);
  padding-left: 16px;
  overflow-y: auto;
  h5 {
    font-size: 15px;
    margin-bottom: 4px;
  }
}
.asd__desc {
  font-size: 12px;
  color: var(--el-text-color-secondary);
  line-height: 1.6;
}
.asd__sub {
  font-size: 12px;
  margin: 12px 0 6px;
}
.asd__var {
  border: 1px solid var(--el-border-color-lighter);
  border-radius: 6px;
  padding: 8px;
  margin-bottom: 6px;
  cursor: pointer;
  font-size: 13px;
  img {
    width: 100%;
    display: block;
    margin-bottom: 4px;
    border-radius: 4px;
  }
  &.on {
    border-color: var(--el-color-primary);
    color: var(--el-color-primary);
  }
}
</style>
