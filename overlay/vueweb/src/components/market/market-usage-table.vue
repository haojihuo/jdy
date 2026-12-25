<script setup lang="ts">
import { computed } from 'vue';
import { ElTag } from 'element-plus';

/** 装这个应用要用多少用量、还剩多少、够不够（安装预检回的 usage）。表单按「每个应用」算，单独写清楚，免得当成总数 */
defineOptions({ name: 'MarketUsageTable' });

const props = defineProps<{ usage: Api.Market.Usage }>();

const rows = computed(() =>
  props.usage.rows.map((r) => {
    const limited = r.limit >= 0;
    return {
      ...r,
      needText: `${r.need} ${r.unit}`,
      limitText: !limited ? '不限' : r.per_app ? `每个应用最多 ${r.limit} ${r.unit}` : `最多 ${r.limit} ${r.unit}，已用 ${r.used ?? '—'}`,
      leftText: !limited ? '不限' : r.per_app && !r.used ? `${r.limit} ${r.unit}` : r.remain === null ? '暂时查不到' : `${r.remain} ${r.unit}`,
      state: r.ok ? '够' : `差 ${r.short} ${r.unit}`,
    };
  }),
);
</script>

<template>
  <div class="mut">
    <table>
      <thead>
        <tr>
          <th>项目</th>
          <th>需要</th>
          <th>{{ usage.plan ? `「${usage.plan}」上限` : '上限' }}</th>
          <th>还剩</th>
          <th>够不够</th>
        </tr>
      </thead>
      <tbody>
        <tr v-for="r in rows" :key="r.key" :class="{ 'is-bad': !r.ok }">
          <td>{{ r.name }}</td>
          <td>{{ r.needText }}</td>
          <td>{{ r.limitText }}</td>
          <td>{{ r.leftText }}</td>
          <td>
            <ElTag size="small" :type="r.ok ? 'success' : 'danger'" effect="plain">{{ r.state }}</ElTag>
          </td>
        </tr>
        <tr v-for="m in usage.missing" :key="m.key" class="is-bad">
          <td>{{ m.name }}</td>
          <td>要用到</td>
          <td>当前套餐没有</td>
          <td>—</td>
          <td><ElTag size="small" type="danger" effect="plain">没有</ElTag></td>
        </tr>
      </tbody>
    </table>
    <p v-if="usage.advice" class="mut__advice">{{ usage.advice }}</p>
  </div>
</template>

<style scoped lang="scss">
.mut {
  margin-bottom: 10px;
  overflow-x: auto;

  table {
    width: 100%;
    border-collapse: collapse;
    font-size: 13px;
  }

  th,
  td {
    padding: 6px 8px;
    text-align: left;
    white-space: nowrap;
    border-bottom: 1px solid var(--el-border-color-lighter);
  }

  th {
    font-weight: normal;
    color: var(--el-text-color-secondary);
  }

  .is-bad td {
    color: var(--el-color-danger);
  }

  &__advice {
    margin: 8px 0 0;
    font-size: 13px;
    color: var(--el-color-danger);
  }
}
</style>
