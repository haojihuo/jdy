<script setup lang="ts">
import { type SourceWords, fieldTypeText } from './manifest-words';

/**
 * 一个数据源说成人话的样子：读哪张表单 / 哪个数据流、谁看得到多少、哪些字段、带什么条件。
 * 「清单」页和发布前的授权清单都用它（compact = 授权清单里的紧凑样子，不列页面参数）。
 */
defineOptions({ name: 'CustomPageSourceWords' });

withDefaults(defineProps<{ item: SourceWords; compact?: boolean }>(), { compact: false });
</script>

<template>
  <section class="pg-source" :class="{ 'is-risky': item.risky, 'is-compact': compact }">
    <header class="pg-source__head">
      <h4 class="pg-source__title">{{ item.fromText }}</h4>
      <span v-if="!compact" class="pg-source__key">
        页面里叫 <code class="atx-key">{{ item.key }}</code>
      </span>
      <span v-if="item.personal" class="atx-tag atx-tag--green">只给本人看</span>
      <span v-else-if="item.risky" class="pg-source__flag">所有能打开的人都看得到</span>
    </header>

    <dl class="pg-source__rows">
      <div class="pg-source__row">
        <dt>看得到多少</dt>
        <dd>
          {{ item.scopeText }}
          <p v-if="item.risky" class="pg-source__risk">
            里面有成员信息（{{ item.memberFields.join('、') }}）。这个数据流如果是分组汇总过的，能打开页面的人都会看到这些人的名字和对应的数。
          </p>
        </dd>
      </div>
      <div class="pg-source__row">
        <dt>字段</dt>
        <dd>
          <ul v-if="item.fields.length" class="pg-source__fields">
            <li
              v-for="f in item.fields"
              :key="f.name"
              class="pg-source__field"
              :class="{ 'is-member': f.type === 'member' && item.risky }"
              :title="fieldTypeText(f.type) ? `${fieldTypeText(f.type)} · ${f.name}` : f.name"
            >
              {{ f.label }}
            </li>
          </ul>
          <span v-else class="atx-hint">没有列字段</span>
        </dd>
      </div>
      <div v-if="item.conditions.length" class="pg-source__row">
        <dt>固定条件</dt>
        <dd>
          <ul class="pg-source__lines">
            <li v-for="(line, index) in item.conditions" :key="index">{{ line }}</li>
          </ul>
        </dd>
      </div>
      <div v-if="!compact && (item.params.length || item.sortText)" class="pg-source__row">
        <dt>页面上可以</dt>
        <dd>
          <ul class="pg-source__lines">
            <li v-for="(line, index) in item.params" :key="index">{{ line }}</li>
            <li v-if="item.sortText">默认{{ item.sortText }}排，一次取 {{ item.pageSize }} 条</li>
          </ul>
        </dd>
      </div>
    </dl>
  </section>
</template>

<style lang="scss">
.pg-source {
  padding: 16px 20px;
  background: #fff;
  border: 1px solid #e3e7ee;
  border-radius: 12px;

  &.is-risky {
    border-color: var(--el-color-danger-light-5);
  }

  &.is-compact {
    padding: 12px 16px;
    border-radius: 8px;
  }
}

.pg-source__head {
  display: flex;
  flex-wrap: wrap;
  gap: 6px 12px;
  align-items: center;
}

.pg-source__title {
  margin: 0;
  font-size: 15px;
  font-weight: 600;
  line-height: 1.5;
  color: #1a2233;
}

.pg-source__key {
  font-size: 12px;
  color: #6b7483;
}

.pg-source__flag {
  display: inline-flex;
  align-items: center;
  height: 22px;
  padding: 0 8px;
  font-size: 12px;
  color: var(--el-color-danger-dark-2);
  background: var(--el-color-danger-light-9);
  border-radius: 6px;
}

.pg-source__rows {
  display: grid;
  gap: 8px;
  margin: 12px 0 0;
}

.pg-source__row {
  display: grid;
  grid-template-columns: 84px minmax(0, 1fr);
  gap: 12px;
  font-size: 13px;
  line-height: 1.7;

  dt {
    color: #6b7483;
  }

  dd {
    min-width: 0;
    margin: 0;
    color: #364152;
  }
}

.pg-source__risk {
  max-width: 640px;
  margin: 2px 0 0;
  color: var(--el-color-danger-dark-2);
}

.pg-source__fields {
  display: flex;
  flex-wrap: wrap;
  gap: 6px;
  margin: 0;
  padding: 0;
  list-style: none;
}

.pg-source__field {
  display: inline-flex;
  align-items: center;
  height: 24px;
  padding: 0 8px;
  font-size: 12px;
  color: #364152;
  background: #f4f6fa;
  border-radius: 6px;

  &.is-member {
    color: var(--el-color-danger-dark-2);
    background: var(--el-color-danger-light-9);
  }
}

.pg-source__lines {
  margin: 0;
  padding: 0;
  list-style: none;
}
</style>
