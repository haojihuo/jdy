<script setup lang="ts">
defineProps<{
  widgetType: string;
}>();
</script>

<template>
  <span class="dashboard-palette-item-icon" aria-hidden="true">
    <span v-if="widgetType === 'metric'" class="dashboard-palette-item-icon__metric">123</span>
    <svg v-else viewBox="0 0 24 24" fill="none">
      <!-- 文本：文档 -->
      <template v-if="widgetType === 'text'">
        <path
          d="M7 3.8h7.2L19 8.6V20.2H7V3.8Z"
          stroke="currentColor"
          stroke-width="1.7"
          stroke-linejoin="round"
        />
        <path
          d="M14.1 3.8V8.6H19"
          stroke="currentColor"
          stroke-width="1.7"
          stroke-linejoin="round"
        />
        <path
          d="M9.4 12.1h5.6M9.4 15.4h5.6M9.4 18.6h3.4"
          stroke="currentColor"
          stroke-width="1.7"
          stroke-linecap="round"
        />
      </template>
      <!-- 时间：时钟（与筛选 kind=time 区分，组件类型为 clock） -->
      <template v-else-if="widgetType === 'clock'">
        <circle cx="12" cy="12" r="7.4" stroke="currentColor" stroke-width="1.7" />
        <path
          d="M12 8.2V12l2.8 2.2"
          stroke="currentColor"
          stroke-width="1.7"
          stroke-linecap="round"
          stroke-linejoin="round"
        />
      </template>
      <!-- 计时计数：翻牌式计数 -->
      <template v-else-if="widgetType === 'counter'">
        <rect
          x="4.2"
          y="6.2"
          width="6.8"
          height="11.6"
          rx="1.4"
          stroke="currentColor"
          stroke-width="1.7"
        />
        <rect
          x="13"
          y="6.2"
          width="6.8"
          height="11.6"
          rx="1.4"
          stroke="currentColor"
          stroke-width="1.7"
        />
        <path
          d="M4.2 12h6.8M13 12h6.8"
          stroke="currentColor"
          stroke-width="1.5"
          stroke-linecap="round"
        />
      </template>
      <!-- 筛选：漏斗 -->
      <template v-else-if="widgetType === 'filter'">
        <path
          d="M4.6 5.2h14.8l-5.4 6.6v5.4l-4 2.2v-7.6L4.6 5.2Z"
          stroke="currentColor"
          stroke-width="1.7"
          stroke-linejoin="round"
        />
      </template>
      <!-- 柱状图 -->
      <template v-else-if="widgetType === 'bar'">
        <path
          d="M5 19V12.2h3.4V19H5ZM10.3 19V8.4h3.4V19h-3.4ZM15.6 19V4.8H19V19h-3.4Z"
          fill="currentColor"
        />
      </template>
      <!-- 折线图 -->
      <template v-else-if="widgetType === 'line'">
        <path
          d="M4 16.4 8.6 9.8l4.2 4.6L20 6.4"
          stroke="currentColor"
          stroke-width="1.9"
          stroke-linecap="round"
          stroke-linejoin="round"
        />
      </template>
      <!-- 饼图 -->
      <template v-else-if="widgetType === 'pie'">
        <circle cx="12" cy="12" r="7.4" stroke="currentColor" stroke-width="1.7" />
        <path
          d="M12 4.6V12l6.2 3.4"
          stroke="currentColor"
          stroke-width="1.7"
          stroke-linecap="round"
        />
      </template>
      <!-- 排行榜 -->
      <template v-else-if="widgetType === 'ranking'">
        <circle cx="5.4" cy="7.2" r="1.15" fill="currentColor" />
        <circle cx="5.4" cy="12" r="1.15" fill="currentColor" />
        <circle cx="5.4" cy="16.8" r="1.15" fill="currentColor" />
        <path
          d="M8.6 7.2h10M8.6 12h10M8.6 16.8h7.2"
          stroke="currentColor"
          stroke-width="1.7"
          stroke-linecap="round"
        />
      </template>
      <!-- 明细表 -->
      <template v-else-if="widgetType === 'table'">
        <rect
          x="4.4"
          y="4.6"
          width="15.2"
          height="14.8"
          rx="1.4"
          stroke="currentColor"
          stroke-width="1.7"
        />
        <path
          d="M4.4 9.1h15.2M4.4 13.6h15.2M9.4 9.1v10.3M14.6 9.1v10.3"
          stroke="currentColor"
          stroke-width="1.5"
        />
      </template>
      <!-- 进度图 -->
      <template v-else-if="widgetType === 'progress'">
        <rect
          x="3.6"
          y="9.4"
          width="16.8"
          height="5.2"
          rx="2.6"
          stroke="currentColor"
          stroke-width="1.7"
        />
        <rect x="5" y="10.8" width="9.2" height="2.4" rx="1.2" fill="currentColor" />
      </template>
    </svg>
  </span>
</template>

<style scoped lang="scss">
.dashboard-palette-item-icon {
  display: grid;
  place-items: center;
  width: 28px;
  height: 28px;
  color: inherit;
}

.dashboard-palette-item-icon svg {
  width: 24px;
  height: 24px;
  display: block;
}

.dashboard-palette-item-icon__metric {
  font-size: 14px;
  font-weight: 700;
  letter-spacing: -0.04em;
  line-height: 1;
  color: inherit;
}
</style>
