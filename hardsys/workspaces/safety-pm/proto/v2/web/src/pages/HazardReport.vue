<script setup lang="ts">
import { computed, reactive, ref, shallowRef } from 'vue'
import { useRouter } from 'vue-router'
import { ElMessage, type FormInstance, type FormRules } from 'element-plus'
import { useHsStore, fmtDateTime } from '@/hs'
import { rows, options, label, tagType, insert } from '@/proto/data'

interface Hazard {
  id: number
  no: string
  title: string
  area: string
  source: string
  category: string
  level: string
  status: string
  reporter: string
  resp_dept: string
  resp_user: string
  deadline: string
  overdue: boolean
  photos: string
  risk_point: string
}

interface AreaDict { id: number; name: string; parent?: number | null }
interface AreaNode { value: string; label: string; children: AreaNode[] }

const router = useRouter()
const store = useHsStore()
const me = computed(() => store.user?.name ?? '当前用户')

/* ---------- 区域字典树（来自 proto/data） ---------- */
const areaTree = shallowRef<AreaNode[]>([])
const buildAreaTree = () => {
  const list = rows('area') as AreaDict[]
  const map = new Map<number, AreaNode>()
  const roots: AreaNode[] = []
  list.forEach((a) => map.set(a.id, { value: a.name, label: a.name, children: [] }))
  list.forEach((a) => {
    const node = map.get(a.id)
    if (!node) return
    const parent = a.parent != null ? map.get(a.parent) : undefined
    if (parent) parent.children.push(node)
    else roots.push(node)
  })
  areaTree.value = roots
}
buildAreaTree()

/* ---------- 枚举选项 ---------- */
const categoryOptions = options('hazard', 'category')
const sourceOptions = options('hazard', 'source')

/* ---------- 表单 ---------- */
const formRef = ref<FormInstance>()
const form = reactive({
  area: '',
  category: '',
  title: '',
  source: 'self_report',
})
const rules: FormRules = {
  area: [{ required: true, message: '请选择区域部位', trigger: 'change' }],
  category: [{ required: true, message: '请选择隐患分类', trigger: 'change' }],
  title: [
    { required: true, message: '请填写隐患描述', trigger: 'blur' },
    { min: 5, message: '描述至少 5 个字，便于安管员判断', trigger: 'blur' },
  ],
}

/* ---------- 拍照 + 水印（模拟展示） ---------- */
interface PhotoItem { name: string; time: string; gps: string }
const photos = ref<PhotoItem[]>([])
const takePhoto = () => {
  const now = new Date()
  photos.value.push({
    name: `IMG_${now.getTime()}.jpg`,
    time: fmtDateTime(now.toISOString()),
    gps: '31.2304°N, 121.4737°E（模拟GPS定位）',
  })
  ElMessage.success('已拍摄，照片已叠加姓名/时间/GPS水印')
}
const removePhoto = (i: number) => {
  photos.value.splice(i, 1)
}

/* ---------- 提交上报 ---------- */
const submitting = ref(false)
const successVisible = ref(false)
const successNo = ref('')
const submitReport = async () => {
  const valid = await formRef.value?.validate().catch(() => false)
  if (!valid) return
  submitting.value = true
  const no = `YH-2026-${String((rows('hazard') as Hazard[]).length + 1).padStart(4, '0')}`
  insert('hazard', {
    no,
    title: form.title.trim(),
    area: form.area,
    source: 'self_report',
    category: form.category,
    level: 'general',
    status: 'pending',
    reporter: me.value,
    resp_dept: '',
    resp_user: '',
    deadline: '',
    overdue: false,
    photos: photos.value.map((p) => p.name).join(','),
    risk_point: '',
  } as Partial<Hazard>)
  tick.value++
  submitting.value = false
  successNo.value = no
  successVisible.value = true
}
const resetForm = () => {
  form.area = ''
  form.category = ''
  form.title = ''
  form.source = 'self_report'
  photos.value = []
  formRef.value?.resetFields()
}
const goTodo = () => {
  successVisible.value = false
  router.push('/todo')
}
const goLedger = () => router.push('/hazards')
const goDetail = (row: Hazard) => router.push(`/hazards/${row.id}`)

/* ---------- 我的上报（最近记录） ---------- */
const tick = ref(0)
const myReports = computed(() => {
  tick.value
  return (rows('hazard') as Hazard[])
    .filter((h) => h.reporter === me.value && h.source === 'self_report')
    .sort((a, b) => b.id - a.id)
    .slice(0, 8)
})
</script>

<template>
  <HsPage
    title="隐患上报"
    description="随手拍、随手报，全员参与隐患排查治理（移动端优先）"
  >
    <template #actions>
      <el-button v-can="'hazard.view'" @click="goLedger">
        <IconTickets style="margin-right: 6px" />隐患台账
      </el-button>
    </template>

    <el-row :gutter="16">
      <!-- 上报表单 -->
      <el-col :xs="24" :md="15">
        <el-card shadow="never">
          <template #header>
            <span style="font-weight: 600">新建隐患上报</span>
            <el-tag type="info" size="small" style="margin-left: 8px">来源：员工上报</el-tag>
          </template>
          <el-form
            ref="formRef"
            :model="form"
            :rules="rules"
            label-width="120px"
            label-position="top"
            class="report-form"
          >
            <el-form-item label="现场拍照（自动叠加姓名+时间+GPS水印）">
              <div class="photo-list">
                <div v-for="(p, i) in photos" :key="p.name" class="photo-card">
                  <div class="photo-body"><IconCamera /></div>
                  <div class="watermark">
                    <div>姓名：{{ me }}</div>
                    <div>时间：{{ p.time }}</div>
                    <div>GPS：{{ p.gps }}</div>
                  </div>
                  <el-button
                    class="photo-remove"
                    link
                    type="danger"
                    @click="removePhoto(i)"
                  >
                    <IconDelete />
                  </el-button>
                </div>
                <el-button class="photo-add" @click="takePhoto">
                  <IconCamera style="margin-right: 6px" />拍照上传
                </el-button>
              </div>
            </el-form-item>

            <el-form-item label="区域部位" prop="area">
              <el-tree-select
                v-model="form.area"
                :data="areaTree"
                check-strictly
                clearable
                placeholder="请选择隐患所在区域/部位"
                style="width: 100%"
              />
            </el-form-item>

            <el-form-item label="隐患分类" prop="category">
              <el-select v-model="form.category" placeholder="请选择分类" style="width: 100%">
                <el-option
                  v-for="o in categoryOptions"
                  :key="o.value"
                  :label="o.label"
                  :value="o.value"
                />
              </el-select>
            </el-form-item>

            <el-form-item label="隐患描述" prop="title">
              <el-input
                v-model="form.title"
                type="textarea"
                :rows="4"
                maxlength="200"
                show-word-limit
                placeholder="请描述隐患具体情况，如位置、现象、可能造成的后果"
              />
            </el-form-item>

            <el-form-item label="来源">
              <el-select v-model="form.source" disabled style="width: 100%">
                <el-option
                  v-for="o in sourceOptions"
                  :key="o.value"
                  :label="o.label"
                  :value="o.value"
                />
              </el-select>
            </el-form-item>

            <el-form-item>
              <el-button
                v-can="'hazard.report'"
                type="primary"
                :loading="submitting"
                @click="submitReport"
              >
                <IconPromotion style="margin-right: 6px" />提交上报
              </el-button>
              <el-button @click="resetForm">重置</el-button>
            </el-form-item>
          </el-form>
        </el-card>
      </el-col>

      <!-- 右侧：上报须知 + 我的上报 -->
      <el-col :xs="24" :md="9">
        <el-card shadow="never" style="margin-bottom: 16px">
          <template #header><span style="font-weight: 600">上报须知</span></template>
          <div class="tip-item">
            <IconInfoFilled style="margin-right: 6px; vertical-align: -2px" />提交后隐患单进入「待受理」，系统将自动推送提醒给安全管理员（NF-01）。
          </div>
          <div class="tip-item">建议现场拍照并叠加水印，便于受理人核实隐患位置与时间。</div>
          <div class="tip-item">提交后可在「我的待办 → 我的上报」中追踪受理与整改进度。</div>
        </el-card>

        <el-card shadow="never">
          <template #header><span style="font-weight: 600">我的上报</span></template>
          <el-table :data="myReports" size="small" @row-click="goDetail">
            <el-table-column prop="no" label="单号" width="130" />
            <el-table-column prop="title" label="隐患描述" show-overflow-tooltip />
            <el-table-column prop="area" label="区域" width="110" show-overflow-tooltip />
            <el-table-column label="状态" width="90">
              <template #default="{ row }">
                <el-tag :type="tagType('hazard', 'status', row.status)" size="small">
                  {{ label('hazard', 'status', row.status) }}
                </el-tag>
              </template>
            </el-table-column>
          </el-table>
          <el-empty v-if="myReports.length === 0" description="暂无上报记录" :image-size="60" />
          <div class="link-more" @click="goTodo">进入我的待办查看全部进度 →</div>
        </el-card>
      </el-col>
    </el-row>

    <!-- 提交成功弹窗 -->
    <el-dialog v-model="successVisible" title="上报成功" width="420px" align-center>
      <el-result icon="success" title="隐患单已提交">
        <template #sub-title>
          <p>
            单号：<span class="success-no">{{ successNo }}</span>
          </p>
          <p>当前状态：待受理，已推送提醒给安全管理员（NF-01）。</p>
          <p class="sub-hint">可在「我的待办 → 我的上报」中追踪受理与整改进度。</p>
        </template>
      </el-result>
      <template #footer>
        <el-button @click="successVisible = false; resetForm()">继续上报</el-button>
        <el-button type="primary" @click="goTodo">查看我的待办</el-button>
      </template>
    </el-dialog>
  </HsPage>
</template>

<style scoped>
.report-form {
  max-width: 640px;
}
.photo-list {
  display: flex;
  flex-wrap: wrap;
  gap: 12px;
}
.photo-card {
  position: relative;
  width: 132px;
  border: 1px solid var(--el-border-color);
  border-radius: 6px;
  overflow: hidden;
}
.photo-body {
  height: 96px;
  display: flex;
  align-items: center;
  justify-content: center;
  font-size: 28px;
  color: var(--el-text-color-placeholder);
  background: var(--el-fill-color-light);
}
.watermark {
  position: absolute;
  left: 0;
  right: 0;
  bottom: 0;
  padding: 4px 6px;
  font-size: 11px;
  line-height: 1.5;
  color: var(--el-color-white);
  background: var(--el-overlay-color-lighter);
}
.photo-remove {
  position: absolute;
  top: 2px;
  right: 2px;
  background: var(--el-overlay-color-lighter);
  border-radius: 4px;
}
.photo-add {
  width: 132px;
  height: 96px;
  border-style: dashed;
}
.tip-item {
  font-size: 13px;
  color: var(--el-text-color-secondary);
  line-height: 1.8;
  margin-bottom: 6px;
}
.link-more {
  margin-top: 10px;
  font-size: 13px;
  color: var(--el-color-primary);
  cursor: pointer;
  text-align: center;
}
.success-no {
  font-weight: 600;
  color: var(--el-color-primary);
}
.sub-hint {
  color: var(--el-text-color-secondary);
}
.el-table :deep(tr) {
  cursor: pointer;
}
</style>
