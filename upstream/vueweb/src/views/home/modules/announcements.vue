<script setup lang="ts">
import { computed, ref } from 'vue';
import { ElDialog, ElIcon } from 'element-plus';
import { ArrowRight, Bell } from '@element-plus/icons-vue';

/**
 * 公告与更新：紧凑列表，展示分类标签、标题、简短摘要与右对齐日期，支持「查看更多」弹窗浏览全部。
 */
defineOptions({ name: 'HomeAnnouncements' });

interface Notice {
  date: string;
  tag: '公告' | '新功能' | '优化';
  title: string;
  desc: string;
}

const NOTICES: Notice[] = [
  {
    date: '2026-11-01',
    tag: '公告',
    title: '津点云 AI 低代码平台开放公测',
    desc: '公测面向所有企业开放津点云 AI 生成系统、AI 问数与问卷。数据会保留，但请勿用于正式生产业务，遇到问题请通过页面右上角反馈。',
  },
  {
    date: '2026-10-28',
    tag: '新功能',
    title: '套餐 AI 额度上线',
    desc: '每个套餐包含每月 AI 额度（1 点 ≈ 1,000 token），覆盖 AI 生成、修改、问数与报告；工作台和问数页右上角可随时查看用量。',
  },
  {
    date: '2026-10-31',
    tag: '优化',
    title: 'AI 问数更稳定了',
    desc: '网络抖动或中间链路超时时自动续上进度，不再丢失答案；支持停止、追问与导出 Word 报告。',
  },
  {
    date: '2026-10-28',
    tag: '新功能',
    title: '问卷管理 + 手机扫码填写',
    desc: '从模板中心挑一张问卷、改两个题就能发布；手机扫码即可作答，结果实时汇总分析。',
  },
];

const previewList = computed(() => NOTICES.slice(0, 3));
const showAll = ref(false);

const TAG_CLASS: Record<Notice['tag'], string> = {
  公告: 'is-notice',
  新功能: 'is-feat',
  优化: 'is-opt',
};
</script>

<template>
  <section class="an">
    <header class="an__head">
      <div class="an__brand">
        <span class="an__mark">
          <ElIcon :size="15"><Bell /></ElIcon>
        </span>
        <h2 class="an__title">公告与更新</h2>
      </div>
      <button type="button" class="an__more" @click="showAll = true">
        <span>查看更多</span>
        <ElIcon :size="13"><ArrowRight /></ElIcon>
      </button>
    </header>

    <ol class="an__list">
      <li v-for="n in previewList" :key="`${n.date}-${n.title}`" class="an__item">
        <span class="an__tag" :class="TAG_CLASS[n.tag]">{{ n.tag }}</span>
        <div class="an__body">
          <div class="an__top">
            <h3 class="an__item-title truncate">{{ n.title }}</h3>
            <time class="an__date">{{ n.date }}</time>
          </div>
          <p class="an__desc">{{ n.desc }}</p>
        </div>
      </li>
    </ol>

    <ElDialog v-model="showAll" title="公告与更新" width="560px" append-to-body>
      <ol class="an__list an__list--dialog">
        <li v-for="n in NOTICES" :key="`all-${n.date}-${n.title}`" class="an__item">
          <span class="an__tag" :class="TAG_CLASS[n.tag]">{{ n.tag }}</span>
          <div class="an__body">
            <div class="an__top">
              <h3 class="an__item-title">{{ n.title }}</h3>
              <time class="an__date">{{ n.date }}</time>
            </div>
            <p class="an__desc an__desc--full">{{ n.desc }}</p>
          </div>
        </li>
      </ol>
    </ElDialog>
  </section>
</template>

<style scoped lang="scss">
.an {
  display: flex;
  flex-direction: column;
  padding: 22px 24px;
  border-radius: 12px;
  border: 1px solid #e6ebf5;
  background: #ffffff;
  box-shadow: 0 1px 4px rgba(15, 23, 42, 0.03);

  &__head {
    display: flex;
    align-items: center;
    justify-content: space-between;
    margin-bottom: 12px;
  }

  &__brand {
    display: flex;
    align-items: center;
    gap: 8px;
  }

  &__mark {
    display: inline-flex;
    align-items: center;
    justify-content: center;
    width: 26px;
    height: 26px;
    border-radius: 7px;
    color: #4f46e5;
    background: #eef2ff;
  }

  &__title {
    margin: 0;
    font-size: 16px;
    font-weight: 600;
    color: #1e293b;
  }

  &__more {
    display: inline-flex;
    align-items: center;
    gap: 3px;
    padding: 0;
    border: 0;
    background: transparent;
    font-size: 13px;
    font-weight: 500;
    color: #4f46e5;
    cursor: pointer;

    &:hover {
      color: #4338ca;
    }
  }

  &__list {
    margin: 0;
    padding: 0;
    list-style: none;
  }

  &__item {
    display: flex;
    align-items: flex-start;
    gap: 10px;
    padding: 11px 0;
    border-top: 1px solid #f1f5f9;

    &:first-child {
      padding-top: 2px;
      border-top: 0;
    }

    &:last-child {
      padding-bottom: 0;
    }
  }

  &__tag {
    flex-shrink: 0;
    margin-top: 1px;
    padding: 2px 8px;
    border-radius: 6px;
    font-size: 11px;
    font-weight: 600;
    line-height: 1.4;

    &.is-notice {
      color: #be123c; /* 审计 Z-181：浅红底上 #e11d48 不足 4.5:1 */
      background: #ffe4e6;
    }

    &.is-feat {
      color: #047857; /* 审计 Z-181：浅绿底上 #059669 不足 4.5:1 */
      background: #d1fae5;
    }

    &.is-opt {
      color: #4f46e5;
      background: #e0e7ff;
    }
  }

  &__body {
    flex: 1;
    min-width: 0;
  }

  &__top {
    display: flex;
    align-items: center;
    justify-content: space-between;
    gap: 8px;
  }

  &__item-title {
    margin: 0;
    font-size: 13px;
    font-weight: 600;
    color: #1e293b;
  }

  &__date {
    flex-shrink: 0;
    font-size: 12px;
    color: #64748b; /* 审计 Z-181：slate-400 在白底只有 2.56:1，提到 slate-500（4.76:1） */
    font-variant-numeric: tabular-nums;
  }

  &__desc {
    display: -webkit-box;
    margin: 3px 0 0;
    font-size: 12px;
    line-height: 1.55;
    color: #64748b;
    -webkit-line-clamp: 2;
    -webkit-box-orient: vertical;
    overflow: hidden;

    &--full {
      display: block;
      -webkit-line-clamp: unset;
    }
  }
}
</style>
