<script setup lang="ts">
import { computed } from 'vue';
import type { SiteConfig } from '@/service/api/website';
import { thumbBlocks, thumbPalette } from './wizard-model';

/**
 * 企业官网 S4：方案缩略图 —— 按配置画首页的示意（导航 + 每个可见区块一块），用主题底色和方案的主色辅色。
 * 不用 iframe、不跑区块模板：三套并排时快，且没开通站点也能看。真实效果在「预览」里看（S1 预览接口）。
 * 所有文字都是 Vue 插值（转义），不用 v-html。
 */
defineOptions({ name: 'WebsiteWizardPlanThumb' });

const props = withDefaults(defineProps<{ config: SiteConfig; scale?: number; height?: number }>(), { scale: 0.32, height: 300 });

const pal = computed(() => thumbPalette(props.config));
const blocks = computed(() => thumbBlocks(props.config));
const nav = computed(() => (props.config.nav || []).slice(0, 6).map((n) => n.title));
const name = computed(() => props.config.brand?.name || props.config.info?.company || '');

const vars = computed(() => ({
  '--t-bg': pal.value.bg,
  '--t-bg2': pal.value.bg2,
  '--t-tx': pal.value.text,
  '--t-tx2': pal.value.text2,
  '--t-p': pal.value.primary,
  '--t-a': pal.value.accent,
  '--t-r': pal.value.radius,
  '--t-hf': pal.value.serif ? '"Songti SC","STSong",serif' : '-apple-system,"PingFang SC",sans-serif',
  transform: `scale(${props.scale})`,
}));
</script>

<template>
  <div class="pt-box" :style="{ height: `${props.height}px` }">
    <div class="pt" :style="vars">
      <div class="pt-nav">
        <span class="pt-logo"><i>{{ name.slice(0, 1) }}</i>{{ name }}</span>
        <span class="flex-1" />
        <span v-for="(n, i) in nav" :key="i" class="pt-nav-i" :class="{ on: i === 0 }">{{ n }}</span>
      </div>
      <template v-for="b in blocks" :key="b.id">
        <div v-if="b.kind === 'hero'" class="pt-hero">
          <div class="pt-wrap">
            <h1>{{ b.title }}</h1>
            <p>{{ b.subtitle }}</p>
            <span class="pt-btn">了解更多</span>
          </div>
        </div>
        <div v-else-if="b.kind === 'stats'" class="pt-sec pt-alt">
          <div class="pt-wrap pt-stats">
            <div v-for="(it, i) in (b.items.length ? b.items : ['—', '—', '—', '—'])" :key="i" class="pt-stat">
              <b>{{ it.split(' ')[1] || '10+' }}</b>
              <span>{{ it.split(' ')[0] }}</span>
            </div>
          </div>
        </div>
        <div v-else-if="b.kind === 'grid'" class="pt-sec">
          <div class="pt-wrap">
            <h2>{{ b.title }}</h2>
            <div class="pt-grid">
              <div v-for="(it, i) in (b.items.length ? b.items.slice(0, 4) : ['', '', '', ''])" :key="i" class="pt-card">
                <i class="pt-ico" />
                <b>{{ it }}</b>
                <span class="pt-line" />
                <span class="pt-line short" />
              </div>
            </div>
          </div>
        </div>
        <div v-else-if="b.kind === 'media'" class="pt-sec pt-alt">
          <div class="pt-wrap pt-media">
            <div class="pt-img" />
            <div class="flex-1">
              <h2>{{ b.title }}</h2>
              <span class="pt-line" />
              <span class="pt-line" />
              <span class="pt-line short" />
            </div>
          </div>
        </div>
        <div v-else-if="b.kind === 'cards'" class="pt-sec">
          <div class="pt-wrap">
            <h2>{{ b.title }}</h2>
            <div class="pt-grid three">
              <div v-for="i in 3" :key="i" class="pt-card">
                <div class="pt-img small" />
                <span class="pt-line" />
                <span class="pt-line short" />
              </div>
            </div>
          </div>
        </div>
        <div v-else-if="b.kind === 'table'" class="pt-sec">
          <div class="pt-wrap">
            <h2>{{ b.title }}</h2>
            <div v-for="i in 4" :key="i" class="pt-row"><span /><span /><span /><span /></div>
          </div>
        </div>
        <div v-else-if="b.kind === 'band'" class="pt-band">
          <div class="pt-wrap">
            <h2>{{ b.title }}</h2>
            <span class="pt-btn alt">立即咨询</span>
          </div>
        </div>
        <div v-else-if="b.kind === 'form'" class="pt-sec pt-alt">
          <div class="pt-wrap pt-media">
            <div class="flex-1">
              <h2>{{ b.title }}</h2>
              <span class="pt-line" />
              <span class="pt-line short" />
            </div>
            <div class="flex-1">
              <div v-for="i in 3" :key="i" class="pt-input" />
              <span class="pt-btn">提交</span>
            </div>
          </div>
        </div>
        <div v-else-if="b.kind === 'timeline'" class="pt-sec">
          <div class="pt-wrap">
            <h2>{{ b.title }}</h2>
            <div class="pt-tl">
              <span v-for="(it, i) in (b.items.length ? b.items.slice(0, 5) : ['', '', ''])" :key="i"><i />{{ it }}</span>
            </div>
          </div>
        </div>
        <div v-else class="pt-sec">
          <div class="pt-wrap">
            <h2>{{ b.title || b.type }}</h2>
            <span class="pt-line" />
          </div>
        </div>
      </template>
      <div class="pt-foot">
        <div class="pt-wrap">© {{ name }}</div>
      </div>
    </div>
  </div>
</template>

<style scoped lang="scss">
.pt-box {
  position: relative;
  overflow: hidden;
  border-radius: 6px;
  background: #f2f3f5;
}
.pt {
  width: 1000px;
  transform-origin: 0 0;
  background: var(--t-bg);
  color: var(--t-tx);
  font-size: 14px;
  pointer-events: none;
  user-select: none;
}
.pt-wrap {
  max-width: 920px;
  margin: 0 auto;
  padding: 0 24px;
}
.flex-1 {
  flex: 1;
  min-width: 0;
}
.pt h1,
.pt h2 {
  font-family: var(--t-hf);
  margin: 0 0 12px;
}
.pt h1 {
  font-size: 40px;
}
.pt h2 {
  font-size: 24px;
  text-align: center;
}
.pt-nav {
  display: flex;
  align-items: center;
  gap: 22px;
  height: 64px;
  padding: 0 40px;
  border-bottom: 1px solid rgba(127, 127, 127, 0.18);
}
.pt-logo {
  display: flex;
  align-items: center;
  gap: 8px;
  font-family: var(--t-hf);
  font-weight: 700;
  font-size: 17px;
  i {
    width: 32px;
    height: 32px;
    border-radius: var(--t-r);
    background: var(--t-p);
    color: #fff;
    font-style: normal;
    display: flex;
    align-items: center;
    justify-content: center;
  }
}
.pt-nav-i {
  font-size: 14px;
  color: var(--t-tx2);
  &.on {
    color: var(--t-p);
    font-weight: 600;
  }
}
.pt-hero {
  padding: 90px 0;
  color: #fff;
  background: linear-gradient(120deg, var(--t-p), color-mix(in srgb, var(--t-p) 55%, #000));
  p {
    font-size: 18px;
    opacity: 0.88;
    margin: 0 0 22px;
  }
}
.pt-btn {
  display: inline-block;
  padding: 10px 26px;
  background: var(--t-a);
  color: #fff;
  border-radius: var(--t-r);
  &.alt {
    background: #fff;
    color: var(--t-p);
  }
}
.pt-sec {
  padding: 44px 0;
}
.pt-alt {
  background: var(--t-bg2);
}
.pt-stats {
  display: flex;
  justify-content: space-around;
  text-align: center;
  b {
    display: block;
    font-size: 32px;
    color: var(--t-p);
  }
  span {
    color: var(--t-tx2);
  }
}
.pt-grid {
  display: grid;
  grid-template-columns: repeat(4, 1fr);
  gap: 16px;
  &.three {
    grid-template-columns: repeat(3, 1fr);
  }
}
.pt-card {
  border: 1px solid rgba(127, 127, 127, 0.2);
  border-radius: var(--t-r);
  padding: 16px;
  display: flex;
  flex-direction: column;
  gap: 8px;
  b {
    font-size: 16px;
  }
}
.pt-ico {
  width: 40px;
  height: 40px;
  border-radius: 50%;
  background: color-mix(in srgb, var(--t-p) 18%, transparent);
}
.pt-line {
  display: block;
  height: 8px;
  border-radius: 4px;
  background: rgba(127, 127, 127, 0.22);
  margin: 6px 0;
  &.short {
    width: 60%;
  }
}
.pt-media {
  display: flex;
  gap: 32px;
  align-items: center;
  h2 {
    text-align: left;
  }
}
.pt-img {
  width: 380px;
  height: 220px;
  border-radius: var(--t-r);
  background: linear-gradient(135deg, color-mix(in srgb, var(--t-p) 30%, #ccc), color-mix(in srgb, var(--t-a) 25%, #ddd));
  &.small {
    width: 100%;
    height: 120px;
  }
}
.pt-row {
  display: grid;
  grid-template-columns: 3fr 2fr 1fr 1fr;
  gap: 12px;
  padding: 10px 0;
  border-bottom: 1px solid rgba(127, 127, 127, 0.2);
  span {
    height: 8px;
    border-radius: 4px;
    background: rgba(127, 127, 127, 0.22);
  }
}
.pt-band {
  padding: 50px 0;
  text-align: center;
  color: #fff;
  background: var(--t-p);
}
.pt-input {
  height: 34px;
  margin-bottom: 10px;
  border: 1px solid rgba(127, 127, 127, 0.3);
  border-radius: var(--t-r);
  background: var(--t-bg);
}
.pt-tl {
  display: flex;
  justify-content: space-between;
  border-top: 2px solid var(--t-p);
  padding-top: 12px;
  span {
    position: relative;
    font-size: 13px;
    color: var(--t-tx2);
  }
  i {
    position: absolute;
    top: -19px;
    left: 0;
    width: 12px;
    height: 12px;
    border-radius: 50%;
    background: var(--t-p);
  }
}
.pt-foot {
  padding: 26px 0;
  font-size: 13px;
  color: var(--t-tx2);
  background: var(--t-bg2);
}
</style>
