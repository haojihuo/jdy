<template>
  <HsPage title="隐患上报" description="移动端优先 · 全员随手拍，提交后生成待受理隐患单并提醒安全管理员">
    <template #actions>
      <el-button v-can="'hazard.report'" type="primary" :icon="undefined" @click="submit">
        <IconPlus style="margin-right:4px" />提交上报
      </el-button>
      <el-button @click="router.push('/todo')">我的待办</el-button>
    </template>

    <el-alert
      type="info"
      :closable="false"
      show-icon
      title="提交后生成『待受理』隐患单，系统将推送提醒给安全管理员（NF-01）；您可在『我的待办-我的上报』中追踪处理进度。"
      style="margin-bottom:16px"
    />

    <el-row :gutter="16">
      <el-col :xs="24" :md="14">
        <el-card shadow="never">
          <template #header>上报信息</template>
          <el-form
            ref="formRef"
            :model="form"
            :rules="rules"
            label-width="120px"
            label-position="top"
          >
            <el-form-item label="拍照上传（自动叠加水印：姓名 + 时间 + GPS 定位）">
              <el-upload
                v-model:file-list="fileList"
                accept="image/*"
                :auto-upload="false"
                :limit="3"
                :on-change="onPhoto"
              >
                <el-button type="primary" plain>
                  <IconCamera style="margin-right:4px" />拍照 / 选择照片
                </el-button>
              </el-upload>
            </el-form-item>

            <div v-if="photoUrl" class="photo-preview">
              <img :src="photoUrl" alt="现场照片水印预览" />
              <div class="wm">
                <div>{{ store.user?.name }} {{ wmTime }}</div>
                <div>GPS {{ gps }}</div>
              </div>
            </div>

            <el-form-item label="区域部位" prop="areaId">
              <el-tree-select
                v-model="form.areaId"
                :data="depts"
                node-key="id"
                :props="{ label: 'name', children: 'children' }"
                check-strictly
                placeholder="请选择区域 / 部位"
                style="width:100%"
              />
            </el-form-item>

            <el-form-item label="分类" prop="category">
              <el-select v-model="form.category" placeholder="请选择隐患分类" style="width:100%">
                <el-option
                  v-for="o in options('hazard', 'category')"
                  :key="o.value"
                  :value="o.value"
                  :label="o.label"
                />
              </el-select>
            </el-form-item>

            <el-form-item label="关联风险点">
              <el-select
                v-model="form.riskPoint"
                filterable
                clearable
                placeholder="搜索并选择关联风险点"
                style="width:100%"
              >
                <el-option
                  v-for="rp in riskPoints"
                  :key="rp.name"
                  :value="rp.name"
                  :label="rp.name"
                />
              </el-select>
              <div v-if="selectedLv" class="risk-preview">
                <span class="risk-tip">四色风险等级预览：</span>
                <span
                  v-for="c in colorMeta"
                  :key="c.k"
                  class="risk-cell"
                  :class="{ active: selectedLv === c.k }"
                  :style="selectedLv === c.k ? { background: c.var } : {}"
                >{{ label('hazard', 'risk_level', c.k) }}</span>
              </div>
            </el-form-item>

            <el-form-item label="隐患描述" prop="title">
              <el-input
                v-model="form.title"
                type="textarea"
                :rows="4"
                maxlength="200"
                show-word-limit
                placeholder="请描述隐患具体情况，如位置、现象、可能后果等"
              />
            </el-form-item>

            <el-form-item label="来源">
              <el-select v-model="form.source" disabled style="width:100%">
                <el-option
                  v-for="o in options('hazard', 'source')"
                  :key="o.value"
                  :value="o.value"
                  :label="o.label"
                />
              </el-select>
            </el-form-item>

            <el-form-item>
              <el-space>
                <el-button type="primary" v-can="'hazard.report'" @click="submit">提交上报</el-button>
                <el-button @click="reset">重置</el-button>
              </el-space>
            </el-form-item>
          </el-form>
        </el-card>
      </el-col>

      <el-col :xs="24" :md="10">
        <el-card shadow="never" style="margin-bottom:16px">
          <template #header>
            <el-space>
              <IconLocation />
              定位信息（模拟）
            </el-space>
          </template>
          <div class="gps-line">GPS {{ gps }}</div>
          <div class="gps-line sub">定位时间 {{ wmTime || '—' }}</div>
          <el-button size="small" style="margin-top:8px" @click="refreshGps">
            <IconRefresh style="margin-right:4px" />刷新定位
          </el-button>
        </el-card>

        <el-card shadow="never">
          <template #header>上报须知</template>
          <ul class="tips">
            <li>照片将自动叠加「姓名 + 时间 + GPS」水印，用于现场取证。</li>
            <li>关联风险点后，系统将带出该风险点的四色风险等级辅助定级。</li>
            <li>重大风险点关联的隐患将直接按重大隐患受理。</li>
            <li>提交后状态为「待受理」，由安全管理员指派责任部门与整改责任人。</li>
            <li>处理进度可在「我的待办 → 我的上报」中查看。</li>
          </ul>
        </el-card>
      </el-col>

      <el-col :span="24">
        <el-card shadow="never">
          <template #header>
            <el-space>
              我的上报记录
              <el-button link type="primary" @click="router.push('/todo')">去我的待办追踪进度</el-button>
            </el-space>
          </template>
          <el-table :data="myReports" empty-text="暂无上报记录，提交上方表单后在此查看">
            <el-table-column prop="no" label="单号" width="150" />
            <el-table-column prop="title" label="隐患描述" min-width="240" show-overflow-tooltip />
            <el-table-column prop="area" label="区域部位" width="180" />
            <el-table-column label="分类" width="110">
              <template #default="{ row }">{{ label('hazard', 'category', row.category) }}</template>
            </el-table-column>
            <el-table-column label="状态" width="110">
              <template #default="{ row }">
                <el-tag :type="tagType('hazard', 'status', row.status)">
                  {{ label('hazard', 'status', row.status) }}
                </el-tag>
              </template>
            </el-table-column>
          </el-table>
        </el-card>
      </el-col>
    </el-row>

    <el-dialog v-model="successVisible" title="上报成功" width="420px" @closed="reset">
      <el-result icon="success" title="隐患单已提交">
        <template #sub-title>
          <div>单号：<b>{{ createdNo }}</b></div>
          <div class="sub-tip">状态：待受理，已推送提醒给安全管理员（NF-01）。</div>
        </template>
        <template #extra>
          <el-space>
            <el-button type="primary" @click="goTodo">查看我的待办</el-button>
            <el-button @click="successVisible = false">继续上报</el-button>
          </el-space>
        </template>
      </el-result>
    </el-dialog>
  </HsPage>
</template>

<script setup lang="ts">
import { computed, ref } from 'vue'
import { useRouter } from 'vue-router'
import type { FormInstance, FormRules, UploadFile, UploadUserFile } from 'element-plus'
import { rows, options, label, insert, depts } from '@/proto/data'
import { useHsStore, fmtDateTime } from '@/hs'

const router = useRouter()
const store = useHsStore()

const formRef = ref<FormInstance>()
const form = ref({ areaId: null as number | null, category: '', riskPoint: '', title: '', source: 'self_report' })
const rules: FormRules = {
  areaId: [{ required: true, message: '请选择区域部位', trigger: 'change' }],
  category: [{ required: true, message: '请选择隐患分类', trigger: 'change' }],
  title: [{ required: true, message: '请填写隐患描述', trigger: 'blur' }],
}

const fileList = ref<UploadUserFile[]>([])
const photoUrl = ref('')
const photoName = ref('')
const wmTime = ref('')
const gps = ref('31.2304°N, 121.4737°E')

const onPhoto = (file: UploadFile) => {
  if (!file.raw) return
  if (photoUrl.value) URL.revokeObjectURL(photoUrl.value)
  photoUrl.value = URL.createObjectURL(file.raw)
  photoName.value = file.name
  wmTime.value = fmtDateTime(new Date().toISOString())
}

const refreshGps = () => {
  gps.value = `31.${2300 + Math.floor(Math.random() * 90)}°N, 121.${4700 + Math.floor(Math.random() * 90)}°E`
  wmTime.value = fmtDateTime(new Date().toISOString())
  ElMessage.success('定位已刷新')
}

const riskPoints = computed(() => {
  const map = new Map<string, string>()
  for (const h of rows('hazard')) {
    if (h.risk_point && !map.has(h.risk_point)) map.set(h.risk_point, h.risk_level)
  }
  return Array.from(map, ([name, lv]) => ({ name, lv }))
})

const selectedLv = computed(
  () => riskPoints.value.find((r) => r.name === form.value.riskPoint)?.lv ?? '',
)

const colorMeta = [
  { k: 'major_risk', var: 'var(--el-color-danger)' },
  { k: 'larger_risk', var: 'var(--el-color-warning)' },
  { k: 'general_risk', var: 'var(--el-color-warning-light-3)' },
  { k: 'low_risk', var: 'var(--el-color-primary)' },
]

const myReports = computed(() =>
  rows('hazard')
    .filter((h) => h.reporter === store.user?.user_id)
    .slice(0, 6),
)

const successVisible = ref(false)
const createdNo = ref('')

const submit = () => {
  formRef.value?.validate((ok) => {
    if (!ok) return
    if (!store.can('hazard.report')) {
      ElMessage.warning('当前角色无上报权限')
      return
    }
    const no = 'YH-2026-' + String(rows('hazard').length + 1).padStart(4, '0')
    const row = insert('hazard', {
      no,
      title: form.value.title,
      area: form.value.areaId ? String(form.value.areaId) : '',
      source: 'self_report',
      category: form.value.category,
      level: selectedLv.value === 'major_risk' ? 'major' : 'general',
      risk_level: selectedLv.value || 'general_risk',
      status: 'pending',
      reporter: store.user?.user_id ?? null,
      resp_dept: null,
      resp_user: null,
      deadline: null,
      overdue: false,
      photos: photoName.value,
      risk_point: form.value.riskPoint,
    })
    createdNo.value = row.no
    successVisible.value = true
  })
}

const reset = () => {
  form.value = { areaId: null, category: '', riskPoint: '', title: '', source: 'self_report' }
  formRef.value?.clearValidate()
}

const goTodo = () => {
  successVisible.value = false
  router.push('/todo')
}
</script>

<style scoped>
.photo-preview {
  position: relative;
  width: 260px;
  margin: 0 0 18px 120px;
  border-radius: 6px;
  overflow: hidden;
  border: 1px solid var(--el-border-color);
}
.photo-preview img {
  display: block;
  width: 100%;
  height: 180px;
  object-fit: cover;
}
.photo-preview .wm {
  position: absolute;
  left: 0;
  right: 0;
  bottom: 0;
  padding: 6px 8px;
  background: var(--el-mask-color);
  color: var(--el-color-white);
  font-size: 12px;
  line-height: 1.6;
}
.risk-preview {
  margin-top: 8px;
  display: flex;
  align-items: center;
  gap: 6px;
  flex-wrap: wrap;
}
.risk-tip {
  font-size: 12px;
  color: var(--el-text-color-secondary);
}
.risk-cell {
  font-size: 12px;
  padding: 2px 10px;
  border-radius: 4px;
  border: 1px solid var(--el-border-color);
  color: var(--el-text-color-secondary);
}
.risk-cell.active {
  border-color: transparent;
  color: var(--el-color-white);
}
.gps-line {
  font-size: 14px;
}
.gps-line.sub {
  margin-top: 4px;
  font-size: 12px;
  color: var(--el-text-color-secondary);
}
.tips {
  margin: 0;
  padding-left: 18px;
  color: var(--el-text-color-regular);
  font-size: 13px;
  line-height: 2;
}
.sub-tip {
  margin-top: 6px;
  font-size: 12px;
  color: var(--el-text-color-secondary);
}
@media (max-width: 768px) {
  .photo-preview {
    margin-left: 0;
  }
}
</style>
