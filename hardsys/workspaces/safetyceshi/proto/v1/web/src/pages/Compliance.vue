<script setup lang="ts">
import { reactive, ref, computed } from 'vue'
import { useRouter } from 'vue-router'
import { ElMessage, ElMessageBox, type FormInstance } from 'element-plus'
import { rows, pageOf, label, tagType, userName, update, type Row } from '@/proto/data'
import { useHsStore } from '@/hs'

const store = useHsStore()
const router = useRouter()

type TagT = 'success' | 'warning' | 'danger' | 'info' | 'primary'
interface CheckRow extends Row {
  element: string
  clause: string
  result: string
  issue: string
  rectify: string
  owner: string
}

const table = ref<{ reload: () => void } | null>(null)
const applied = reactive<{ status: string; keyword: string }>({ status: '', keyword: '' })

// 五要素定义
const elements = [
  { key: 'overall', name: '总体要求' },
  { key: 'risk', name: '风险管控' },
  { key: 'hidden', name: '隐患排查治理' },
  { key: 'emergency', name: '应急' },
  { key: 'improve', name: '总结改进' },
]
const resultOptions = ['符合', '部分符合', '不符合']

const personName = (v: unknown): string => {
  if (typeof v === 'number') return userName(v)
  return typeof v === 'string' && v ? v : '—'
}

const resultTag = (v: string): TagT =>
  v === '符合' ? 'success' : v === '部分符合' ? 'warning' : 'danger'
const rectifyTag = (v: string): TagT =>
  v === '无需整改' ? 'info' : v === '整改中' ? 'warning' : 'danger'

const resultOf = (score: number): string =>
  score >= 90 ? '符合' : score >= 80 ? '部分符合' : '不符合'

// 由责任制台账派生符合性核对条目（要素按条目轮转分配，覆盖五要素）
const buildRows = (): CheckRow[] => {
  const scope = store.scope('self.eval')
  return rows('duty')
    .filter((r) => {
      if (scope !== 'self' || !store.user) return true
      return r.person === store.user.name || r.person === store.user.user_id
    })
    .map((r) => {
      const score = Number(r.score) || 0
      const result = resultOf(score)
      return {
        ...r,
        element: elements[(Number(r.id) - 1) % elements.length].name,
        clause: r.duty_text || r.standard,
        result,
        issue:
          result === '符合'
            ? '—'
            : `「${r.standard}」执行存在偏差，自评得分 ${score} 分，未达核对要求`,
        rectify: result === '符合' ? '无需整改' : result === '部分符合' ? '整改中' : '待整改',
        owner: personName(r.person),
      }
    })
}

const fetch = async (q: Record<string, unknown>) => {
  let list = buildRows()
  if (applied.status) list = list.filter((r) => r.result === applied.status)
  const params: Record<string, unknown> = { page: q.page, page_size: q.page_size }
  if (applied.keyword) params.keyword = applied.keyword
  return pageOf(list, params)
}

const resetFilter = () => {
  applied.status = ''
  applied.keyword = ''
  table.value?.reload()
}

// 详情抽屉
const detail = ref<CheckRow | null>(null)
const detailVisible = ref(false)
const openDetail = (row: CheckRow) => {
  detail.value = row
  detailVisible.value = true
}

// 核对（单条）
const checkVisible = ref(false)
const checkRef = ref<FormInstance>()
const checkForm = reactive({
  dutyId: 0,
  post: '',
  clause: '',
  result: '符合',
  issue: '',
})
const checkRules = {
  result: [{ required: true, message: '请选择核对结果', trigger: 'change' }],
  issue: [
    {
      validator: (_rule: unknown, value: string, callback: (err?: Error) => void) => {
        if (checkForm.result !== '符合' && !value) {
          callback(new Error('存在不符合时必须填写不符合描述'))
        } else {
          callback()
        }
      },
      trigger: 'blur',
    },
  ],
}

const scoreFor = (result: string, original: number): number =>
  result === '符合'
    ? Math.max(original, 92)
    : result === '部分符合'
      ? Math.min(Math.max(original, 82), 88)
      : Math.min(original, 75)

const openCheck = (row: CheckRow) => {
  checkForm.dutyId = row.id
  checkForm.post = row.post
  checkForm.clause = row.clause
  checkForm.result = row.result
  checkForm.issue = row.issue === '—' ? '' : row.issue
  checkVisible.value = true
}

const submitCheck = () => {
  checkRef.value?.validate((ok) => {
    if (!ok) return
    const row = rows('duty').find((r) => r.id === checkForm.dutyId)
    if (!row) return
    const score = scoreFor(checkForm.result, Number(row.score) || 0)
    update('duty', checkForm.dutyId, {
      score,
      status: 'public',
      reward:
        checkForm.result === '符合'
          ? '核对符合，要素达标'
          : `不符合：${checkForm.issue}，转入整改跟踪`,
    })
    checkVisible.value = false
    if (checkForm.result === '符合') {
      ElMessage.success(`核对完成：符合，得分 ${score} 分`)
    } else {
      ElMessage.warning(`核对完成：${checkForm.result}，可通过“转整改”转入整改跟踪`)
    }
    table.value?.reload()
  })
}

// 不符合项转整改
const transfer = (row: CheckRow) => {
  ElMessageBox.confirm(
    `确认将条款「${row.clause}」的${row.result}项转入整改跟踪？转入后请在隐患管理中跟踪整改进度并验证闭环。`,
    '转入整改跟踪',
    { confirmButtonText: '确认转整改', cancelButtonText: '取消', type: 'warning' },
  )
    .then(() => {
      update('duty', row.id, { reward: `${row.issue}，已转入整改跟踪` })
      ElMessage.success('已转入整改跟踪，请到隐患管理页面跟踪整改并验证闭环')
      table.value?.reload()
    })
    .catch(() => undefined)
}

// 年度自评
const evalVisible = ref(false)
const evalRef = ref<FormInstance>()
const evalForm = reactive({
  dutyId: null as number | null,
  date: new Date().toISOString().slice(0, 10),
  items: elements.map((e) => ({ ...e, result: '' })),
  remark: '',
})
const evalRules = {
  dutyId: [{ required: true, message: '请选择被评岗位/责任人', trigger: 'change' }],
}

const dutyList = computed(() => rows('duty'))

const openEval = () => {
  evalForm.dutyId = null
  evalForm.date = new Date().toISOString().slice(0, 10)
  evalForm.items = elements.map((e) => ({ ...e, result: '' }))
  evalForm.remark = ''
  evalVisible.value = true
}

const scorePreview = computed(() =>
  evalForm.items.reduce(
    (s, i) => s + (i.result === '符合' ? 20 : i.result === '部分符合' ? 8 : 0),
    0,
  ),
)
const badCount = computed(() => evalForm.items.filter((i) => i.result === '不符合').length)

const submitEval = () => {
  evalRef.value?.validate((ok) => {
    if (!ok) return
    if (evalForm.items.some((i) => !i.result)) {
      ElMessage.warning('请完成全部五要素评定')
      return
    }
    if (!evalForm.dutyId) return
    update('duty', evalForm.dutyId, {
      score: scorePreview.value,
      status: 'public',
      reward:
        badCount.value > 0
          ? `存在${badCount.value}项不符合，转入整改跟踪`
          : '五要素核对全部符合',
    })
    evalVisible.value = false
    if (badCount.value > 0) {
      ElMessage.warning(`自评完成，得分 ${scorePreview.value} 分；${badCount.value} 项不符合已转入整改跟踪`)
    } else {
      ElMessage.success(`年度自评完成，得分 ${scorePreview.value} 分，五要素全部符合`)
    }
    table.value?.reload()
  })
}

// 不符合项跟踪（跳隐患管理）
const openTrack = () => {
  ElMessageBox.confirm('将跳转到隐患管理查看不符合项的整改跟踪与闭环验证，是否继续？', '不符合项跟踪', {
    confirmButtonText: '继续',
    cancelButtonText: '取消',
    type: 'info',
  })
    .then(() => router.push('/hazards'))
    .catch(() => undefined)
}
</script>

<template>
  <HsPage
    title="符合性核对"
    description="五要素（总体要求/风险管控/隐患排查治理/应急/总结改进）核对表，厂长/安全员年度自评≥1次，不符合项转入整改跟踪并验证闭环"
  >
    <template #actions>
      <el-button v-can="'self.eval'" @click="openTrack">不符合项跟踪</el-button>
      <el-button v-can="'self.eval'" type="primary" @click="openEval">年度自评</el-button>
    </template>

    <el-card shadow="never">
      <el-form inline @submit.prevent>
        <el-form-item label="自评结果">
          <el-select
            v-model="applied.status"
            clearable
            placeholder="全部"
            style="width: 160px"
            @change="table?.reload()"
          >
            <el-option v-for="r in resultOptions" :key="r" :label="r" :value="r" />
          </el-select>
        </el-form-item>
        <el-form-item label="关键词">
          <el-input
            v-model="applied.keyword"
            placeholder="输入要素名称或核对条款"
            style="width: 240px"
            clearable
            @keyup.enter="table?.reload()"
            @clear="table?.reload()"
          />
        </el-form-item>
        <el-form-item>
          <el-button type="primary" @click="table?.reload()">查询</el-button>
          <el-button @click="resetFilter">重置</el-button>
        </el-form-item>
      </el-form>

      <HsTable ref="table" :fetch="fetch" :params="applied">
        <el-table-column label="要素分类" prop="element" width="130" />
        <el-table-column label="核对条款" min-width="220" show-overflow-tooltip>
          <template #default="{ row }">
            <el-link type="primary" :underline="false" @click="openDetail(row)">{{ row.clause }}</el-link>
          </template>
        </el-table-column>
        <el-table-column label="评价标准" prop="standard" min-width="160" show-overflow-tooltip />
        <el-table-column label="核对人" min-width="100">
          <template #default="{ row }">{{ row.owner }}</template>
        </el-table-column>
        <el-table-column label="自评结果" width="100" align="center">
          <template #default="{ row }">
            <el-tag :type="resultTag(row.result)">{{ row.result }}</el-tag>
          </template>
        </el-table-column>
        <el-table-column label="不符合描述" min-width="220" show-overflow-tooltip>
          <template #default="{ row }">{{ row.issue }}</template>
        </el-table-column>
        <el-table-column label="整改状态" width="100" align="center">
          <template #default="{ row }">
            <el-tag :type="rectifyTag(row.rectify)">{{ row.rectify }}</el-tag>
          </template>
        </el-table-column>
        <el-table-column label="操作" width="150" align="center" fixed="right">
          <template #default="{ row }">
            <el-button v-can="'self.eval'" link type="primary" @click="openCheck(row)">核对</el-button>
            <el-button
              v-if="row.result !== '符合'"
              v-can="'self.eval'"
              link
              type="danger"
              @click="transfer(row)"
            >转整改</el-button>
          </template>
        </el-table-column>
      </HsTable>
    </el-card>

    <!-- 详情抽屉 -->
    <el-drawer v-model="detailVisible" size="440px" title="符合性核对详情">
      <el-descriptions v-if="detail" :column="1" border>
        <el-descriptions-item label="要素分类">{{ detail.element }}</el-descriptions-item>
        <el-descriptions-item label="核对条款">{{ detail.clause }}</el-descriptions-item>
        <el-descriptions-item label="评价标准">{{ detail.standard }}</el-descriptions-item>
        <el-descriptions-item label="核对人/责任人">{{ detail.owner }}</el-descriptions-item>
        <el-descriptions-item label="所属部门">{{ detail.dept }}</el-descriptions-item>
        <el-descriptions-item label="自评结果">
          <el-tag :type="resultTag(detail.result)">{{ detail.result }}</el-tag>
        </el-descriptions-item>
        <el-descriptions-item label="不符合描述">{{ detail.issue }}</el-descriptions-item>
        <el-descriptions-item label="整改状态">
          <el-tag :type="rectifyTag(detail.rectify)">{{ detail.rectify }}</el-tag>
        </el-descriptions-item>
        <el-descriptions-item label="考核得分">{{ detail.score }} 分</el-descriptions-item>
        <el-descriptions-item label="奖惩记录">{{ detail.reward }}</el-descriptions-item>
        <el-descriptions-item label="公示状态">
          <el-tag :type="tagType('duty', 'status', detail.status)">{{ label('duty', 'status', detail.status) }}</el-tag>
        </el-descriptions-item>
      </el-descriptions>
      <el-alert
        v-if="detail && detail.result !== '符合'"
        style="margin-top: 12px"
        type="warning"
        :closable="false"
        show-icon
        title="存在不符合项，已纳入整改跟踪，请到隐患管理验证闭环"
      />
    </el-drawer>

    <!-- 单条核对弹窗 -->
    <el-dialog v-model="checkVisible" title="条款核对" width="560px" destroy-on-close>
      <el-form ref="checkRef" :model="checkForm" :rules="checkRules" label-width="120px">
        <el-form-item label="岗位">{{ checkForm.post }}</el-form-item>
        <el-form-item label="核对条款">{{ checkForm.clause }}</el-form-item>
        <el-form-item label="核对人">{{ store.user?.name || '—' }}</el-form-item>
        <el-form-item label="核对结果" prop="result">
          <el-radio-group v-model="checkForm.result">
            <el-radio-button v-for="r in resultOptions" :key="r" :value="r">{{ r }}</el-radio-button>
          </el-radio-group>
        </el-form-item>
        <el-form-item v-if="checkForm.result !== '符合'" label="不符合描述" prop="issue">
          <el-input
            v-model="checkForm.issue"
            type="textarea"
            :rows="3"
            placeholder="说明不符合事实、依据条款及整改要求"
          />
        </el-form-item>
      </el-form>
      <template #footer>
        <el-button @click="checkVisible = false">取消</el-button>
        <el-button type="primary" @click="submitCheck">保存核对结果</el-button>
      </template>
    </el-dialog>

    <!-- 年度自评弹窗 -->
    <el-dialog v-model="evalVisible" title="年度自评（五要素核对）" width="640px" destroy-on-close>
      <el-form ref="evalRef" :model="evalForm" :rules="evalRules" label-width="120px">
        <el-form-item label="被评岗位/责任人" prop="dutyId">
          <el-select v-model="evalForm.dutyId" placeholder="请选择" style="width: 100%">
            <el-option
              v-for="d in dutyList"
              :key="d.id"
              :value="d.id"
              :label="d.post + ' — ' + personName(d.person)"
            />
          </el-select>
        </el-form-item>
        <el-form-item label="自评日期">
          <el-date-picker
            v-model="evalForm.date"
            type="date"
            value-format="YYYY-MM-DD"
            style="width: 100%"
            disabled
          />
        </el-form-item>
        <el-divider content-position="left">五要素评定（符合 20 分 / 部分符合 8 分 / 不符合 0 分）</el-divider>
        <el-form-item v-for="item in evalForm.items" :key="item.key" :label="item.name">
          <el-radio-group v-model="item.result">
            <el-radio-button v-for="r in resultOptions" :key="r" :value="r">{{ r }}</el-radio-button>
          </el-radio-group>
        </el-form-item>
        <el-form-item label="备注">
          <el-input v-model="evalForm.remark" type="textarea" :rows="2" placeholder="不符合项说明、整改要求等" />
        </el-form-item>
        <el-form-item label="评定结果">
          <el-space>
            <el-tag type="primary">得分：{{ scorePreview }} 分</el-tag>
            <el-tag v-if="badCount > 0" type="danger">不符合 {{ badCount }} 项，将转入整改跟踪</el-tag>
            <el-tag v-else-if="scorePreview >= 90" type="success">五要素全部符合</el-tag>
          </el-space>
        </el-form-item>
      </el-form>
      <template #footer>
        <el-button @click="evalVisible = false">取消</el-button>
        <el-button type="primary" @click="submitEval">提交自评</el-button>
      </template>
    </el-dialog>
  </HsPage>
</template>
