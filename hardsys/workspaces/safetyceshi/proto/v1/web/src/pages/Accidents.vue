<script setup lang="ts">
import { ref, reactive, computed } from 'vue'
import { ElMessage, ElMessageBox } from 'element-plus'
import { rows, pageOf, label, tagType, userName, insert, update, options } from '@/proto/data'
import { useHsStore, fmtDateTime } from '@/hs'
import type { Row } from '@/proto/data'

const store = useHsStore()
const table = ref<{ reload: () => void } | null>(null)

const statusOptions = options('accident', 'status')

const form = reactive<{ status: string; time: [string, string] | null }>({ status: '', time: null })
const applied = ref<Record<string, unknown>>({})

const applyFilter = () => {
  applied.value = { status: form.status || undefined, time: form.time || undefined }
  table.value?.reload()
}
const resetFilter = () => {
  form.status = ''
  form.time = null
  applyFilter()
}

const fetch = async (q: Record<string, unknown>) => {
  const { page, page_size, keyword, status, time } = q as Record<string, any>
  let list = rows('accident').slice().sort((a, b) => b.id - a.id)
  if (status) list = list.filter(r => r.status === status)
  if (Array.isArray(time) && time.length === 2 && time[0] && time[1]) {
    list = list.filter(r => r.time >= time[0] && r.time <= time[1] + ' 23:59:59')
  }
  const res = await pageOf(list, { page, page_size, keyword })
  return { items: res.items, total: res.total }
}

/* ---- 报告事故 ---- */
const reportVisible = ref(false)
const reportRef = ref()
const reportForm = reactive({ time: '', location: '', brief: '', injured: 0, loss: 0 })
const reportRules = {
  time: [{ required: true, message: '请选择发生时间', trigger: 'change' }],
  location: [{ required: true, message: '请填写发生地点', trigger: 'blur' }],
  brief: [{ required: true, message: '请填写简要经过', trigger: 'blur' }]
}
const openReport = () => {
  reportForm.time = ''
  reportForm.location = ''
  reportForm.brief = ''
  reportForm.injured = 0
  reportForm.loss = 0
  reportVisible.value = true
}
const submitReport = async () => {
  await reportRef.value.validate()
  const n = rows('accident').length + 1
  const year = reportForm.time.slice(0, 4)
  insert('accident', {
    no: `SG-${year}-${String(n).padStart(3, '0')}`,
    time: reportForm.time,
    location: reportForm.location,
    brief: reportForm.brief,
    injured: reportForm.injured,
    loss: reportForm.loss,
    handler: store.user?.user_id ?? null,
    status: 'reported'
  })
  ElMessage.success('事故已上报，请于1小时内完成书面报告')
  reportVisible.value = false
  table.value?.reload()
}

/* ---- 详情抽屉 ---- */
const detail = ref<Row | null>(null)
const detailVisible = ref(false)
const openDetail = (row: Row) => {
  detail.value = row
  detailVisible.value = true
}

/* ---- 5W1H 调查 ---- */
const invVisible = ref(false)
const invRef = ref()
const invTarget = ref<Row | null>(null)
const invForm = reactive({ what: '', when: '', where: '', who: '', why: '', how: '' })
const invRules = {
  what: [{ required: true, message: '请填写发生何事', trigger: 'blur' }],
  why: [{ required: true, message: '请填写原因分析', trigger: 'blur' }],
  how: [{ required: true, message: '请填写处置措施', trigger: 'blur' }]
}
const openInvestigate = (row: Row) => {
  invTarget.value = row
  invForm.what = row.w1_what || row.brief || ''
  invForm.when = row.w2_when || row.time || ''
  invForm.where = row.w3_where || row.location || ''
  invForm.who = row.w4_who || userName(row.handler) || ''
  invForm.why = row.w5_why || ''
  invForm.how = row.w6_how || ''
  invVisible.value = true
}
const submitInvestigate = async () => {
  await invRef.value.validate()
  if (!invTarget.value) return
  update('accident', invTarget.value.id, {
    w1_what: invForm.what,
    w2_when: invForm.when,
    w3_where: invForm.where,
    w4_who: invForm.who,
    w5_why: invForm.why,
    w6_how: invForm.how,
    handler: store.user?.user_id ?? null,
    status: 'investigating'
  })
  ElMessage.success('5W1H调查表已保存，可一键生成调查报告')
  invVisible.value = false
  detailVisible.value = false
  table.value?.reload()
}

/* ---- 生成报告 ---- */
const genReport = (row: Row) => {
  ElMessageBox.confirm(
    `确认为事故 ${row.no} 一键生成调查报告？生成后将进入整改跟踪阶段。`,
    '生成调查报告',
    { confirmButtonText: '生成', cancelButtonText: '取消', type: 'info' }
  ).then(() => {
    update('accident', row.id, { status: 'report_done', handler: store.user?.user_id ?? row.handler })
    ElMessage.success(`事故 ${row.no} 调查报告已生成`)
    table.value?.reload()
  }).catch(() => undefined)
}

/* ---- 闭环 ---- */
const closeLoop = (row: Row) => {
  ElMessageBox.confirm(
    `确认事故 ${row.no} 整改措施已落实并通过验收，予以闭环？`,
    '整改闭环',
    { confirmButtonText: '确认闭环', cancelButtonText: '取消', type: 'warning' }
  ).then(() => {
    update('accident', row.id, { status: 'closed' })
    ElMessage.success(`事故 ${row.no} 已闭环`)
    detailVisible.value = false
    table.value?.reload()
  }).catch(() => undefined)
}

const money = (v: unknown) => (typeof v === 'number' ? v.toLocaleString('zh-CN') : '-')
const invItems = computed(() => {
  const r = detail.value
  if (!r) return []
  return [
    { k: 'What·何事', v: r.w1_what },
    { k: 'When·何时', v: r.w2_when },
    { k: 'Where·何地', v: r.w3_where },
    { k: 'Who·何人', v: r.w4_who },
    { k: 'Why·何因', v: r.w5_why },
    { k: 'How·如何处置', v: r.w6_how }
  ].filter(i => !!i.v)
})
</script>

<template>
  <HsPage title="事故管理" description="全员上报事故，安全员与厂长处置调查，一键生成调查报告并跟踪整改闭环">
    <template #actions>
      <el-button type="primary" v-can="'hazard.report'" @click="openReport">
        <IconPlus style="margin-right: 4px" />报告事故
      </el-button>
    </template>

    <el-alert
      type="warning"
      :closable="false"
      show-icon
      title="报告时限提醒：事故发生后应立即口头报告，1小时内完成系统上报；处置时先控制危险源、保护现场，杜绝盲目施救。"
      style="margin-bottom: 12px"
    />

    <el-card shadow="never">
      <el-form inline @submit.prevent>
        <el-form-item label="状态">
          <el-select v-model="form.status" placeholder="全部状态" clearable style="width: 160px">
            <el-option v-for="o in statusOptions" :key="o.value" :value="o.value" :label="o.label" />
          </el-select>
        </el-form-item>
        <el-form-item label="发生时间">
          <el-date-picker
            v-model="form.time"
            type="daterange"
            value-format="YYYY-MM-DD"
            range-separator="至"
            start-placeholder="开始日期"
            end-placeholder="结束日期"
            style="width: 260px"
          />
        </el-form-item>
        <el-form-item>
          <el-button type="primary" @click="applyFilter">查询</el-button>
          <el-button @click="resetFilter">重置</el-button>
        </el-form-item>
      </el-form>

      <HsTable :fetch="fetch" :params="applied" ref="table">
        <el-table-column prop="no" label="编号" width="130">
          <template #default="{ row }">
            <el-link type="primary" @click="openDetail(row)">{{ row.no }}</el-link>
          </template>
        </el-table-column>
        <el-table-column label="发生时间" width="150">
          <template #default="{ row }">{{ fmtDateTime(row.time) }}</template>
        </el-table-column>
        <el-table-column prop="location" label="地点" min-width="110" />
        <el-table-column prop="brief" label="简要经过" min-width="160" show-overflow-tooltip />
        <el-table-column label="伤/亡人数" width="90" align="center">
          <template #default="{ row }">{{ row.injured ?? 0 }}</template>
        </el-table-column>
        <el-table-column label="直接损失(元)" width="120" align="right">
          <template #default="{ row }">{{ money(row.loss) }}</template>
        </el-table-column>
        <el-table-column label="处理人" width="100">
          <template #default="{ row }">{{ row.handler ? userName(row.handler) : '-' }}</template>
        </el-table-column>
        <el-table-column label="状态" width="110">
          <template #default="{ row }">
            <el-tag :type="tagType('accident', 'status', row.status)">{{ label('accident', 'status', row.status) }}</el-tag>
          </template>
        </el-table-column>
        <el-table-column label="操作" width="210" fixed="right">
          <template #default="{ row }">
            <el-space :size="4">
              <el-button link type="primary" @click="openDetail(row)">详情</el-button>
              <el-button
                link
                type="primary"
                v-can="'accident.handle'"
                :disabled="['report_done', 'rectifying', 'closed'].includes(row.status)"
                @click="openInvestigate(row)"
              >5W1H调查</el-button>
              <el-button
                link
                type="primary"
                v-can="'accident.handle'"
                :disabled="!['investigating'].includes(row.status)"
                @click="genReport(row)"
              >生成报告</el-button>
            </el-space>
          </template>
        </el-table-column>
      </HsTable>
    </el-card>

    <!-- 报告事故 -->
    <el-dialog v-model="reportVisible" title="报告事故" width="560px">
      <el-alert type="info" :closable="false" show-icon title="发生事故请第一时间报告班组长并保护现场，切勿盲目施救。" style="margin-bottom: 16px" />
      <el-form ref="reportRef" :model="reportForm" :rules="reportRules" label-width="120px">
        <el-form-item label="发生时间" prop="time">
          <el-date-picker v-model="reportForm.time" type="datetime" value-format="YYYY-MM-DD HH:mm" placeholder="选择时间" style="width: 100%" />
        </el-form-item>
        <el-form-item label="发生地点" prop="location">
          <el-input v-model="reportForm.location" placeholder="如：冲压车间3号工位" />
        </el-form-item>
        <el-form-item label="简要经过" prop="brief">
          <el-input v-model="reportForm.brief" type="textarea" :rows="3" placeholder="简述事故经过" />
        </el-form-item>
        <el-form-item label="伤/亡人数">
          <el-input-number v-model="reportForm.injured" :min="0" :max="99" />
        </el-form-item>
        <el-form-item label="直接损失(元)">
          <el-input-number v-model="reportForm.loss" :min="0" :step="100" style="width: 200px" />
        </el-form-item>
      </el-form>
      <template #footer>
        <el-button @click="reportVisible = false">取消</el-button>
        <el-button type="primary" @click="submitReport">提交上报</el-button>
      </template>
    </el-dialog>

    <!-- 5W1H 调查 -->
    <el-dialog v-model="invVisible" title="5W1H事故调查" width="640px">
      <el-form ref="invRef" :model="invForm" :rules="invRules" label-width="120px">
        <el-divider content-position="left">何事 What</el-divider>
        <el-form-item label="发生何事" prop="what">
          <el-input v-model="invForm.what" type="textarea" :rows="2" />
        </el-form-item>
        <el-divider content-position="left">何时 / 何地 / 何人</el-divider>
        <el-form-item label="何时发生">
          <el-input v-model="invForm.when" />
        </el-form-item>
        <el-form-item label="何地发生">
          <el-input v-model="invForm.where" />
        </el-form-item>
        <el-form-item label="涉及何人">
          <el-input v-model="invForm.who" />
        </el-form-item>
        <el-divider content-position="left">原因与处置</el-divider>
        <el-form-item label="何因（原因分析）" prop="why">
          <el-input v-model="invForm.why" type="textarea" :rows="2" placeholder="直接原因 / 间接原因 / 管理原因" />
        </el-form-item>
        <el-form-item label="如何处置" prop="how">
          <el-input v-model="invForm.how" type="textarea" :rows="2" placeholder="应急处置、防范与整改措施" />
        </el-form-item>
      </el-form>
      <template #footer>
        <el-button @click="invVisible = false">取消</el-button>
        <el-button type="primary" @click="submitInvestigate">保存调查表</el-button>
      </template>
    </el-dialog>

    <!-- 详情抽屉 -->
    <el-drawer v-model="detailVisible" :title="detail ? `事故详情 ${detail.no}` : '事故详情'" size="520px">
      <template v-if="detail">
        <el-descriptions :column="1" border>
          <el-descriptions-item label="编号">{{ detail.no }}</el-descriptions-item>
          <el-descriptions-item label="发生时间">{{ fmtDateTime(detail.time) }}</el-descriptions-item>
          <el-descriptions-item label="地点">{{ detail.location }}</el-descriptions-item>
          <el-descriptions-item label="简要经过">{{ detail.brief }}</el-descriptions-item>
          <el-descriptions-item label="伤/亡人数">{{ detail.injured ?? 0 }}</el-descriptions-item>
          <el-descriptions-item label="直接损失(元)">{{ money(detail.loss) }}</el-descriptions-item>
          <el-descriptions-item label="处理人">{{ detail.handler ? userName(detail.handler) : '-' }}</el-descriptions-item>
          <el-descriptions-item label="状态">
            <el-tag :type="tagType('accident', 'status', detail.status)">{{ label('accident', 'status', detail.status) }}</el-tag>
          </el-descriptions-item>
        </el-descriptions>
        <template v-if="invItems.length">
          <el-divider content-position="left">5W1H 调查记录</el-divider>
          <el-descriptions :column="1" border>
            <el-descriptions-item v-for="i in invItems" :key="i.k" :label="i.k">{{ i.v }}</el-descriptions-item>
          </el-descriptions>
        </template>
        <div v-if="['report_done', 'rectifying'].includes(detail.status)" style="margin-top: 16px">
          <el-button type="primary" v-can="'accident.handle'" @click="closeLoop(detail)">整改闭环</el-button>
        </div>
      </template>
    </el-drawer>
  </HsPage>
</template>
