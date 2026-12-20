<template>
  <HsPage title="隐患上报" description="随手拍、随手报：拍照自动叠加姓名 / 时间 / GPS 水印，提交后生成待受理隐患单。">
    <el-row justify="center">
      <el-col :xs="24" :md="16" :lg="13">
        <el-card>
          <template #header>
            <span>上报表单</span>
            <span class="hint">提交后自动推送提醒给安全管理员受理</span>
          </template>

          <el-form ref="formRef" :model="form" :rules="rules" label-width="120px">
            <el-form-item label="拍照上传" required>
              <div class="upload-wrap">
                <el-space>
                  <el-upload
                    :auto-upload="false"
                    :show-file-list="false"
                    accept="image/*"
                    multiple
                    :on-change="onFileChange"
                  >
                    <el-button type="primary" plain>
                      <IconCamera style="margin-right: 4px" />拍照 / 上传
                    </el-button>
                  </el-upload>
                  <el-button @click="addMockPhoto">
                    <IconPicture style="margin-right: 4px" />模拟拍照
                  </el-button>
                </el-space>
                <div class="tip">照片自动叠加水印：姓名 + 时间 + GPS 定位（模拟展示，最多 3 张）</div>
                <div v-if="photos.length" class="photo-grid">
                  <div v-for="p in photos" :key="p.id" class="photo-item">
                    <el-image
                      v-if="p.url"
                      :src="p.url"
                      fit="cover"
                      class="photo-img"
                      :preview-src-list="[p.url]"
                      preview-teleported
                    />
                    <div v-else class="photo-mock">
                      <IconPicture class="mock-icon" />
                    </div>
                    <div class="wm">
                      <div>{{ store.user?.name ?? '当前用户' }}</div>
                      <div>{{ p.time }}</div>
                      <div>GPS: {{ gps }}</div>
                    </div>
                    <div class="photo-del" title="删除" @click="removePhoto(p.id)">
                      <IconDelete />
                    </div>
                  </div>
                </div>
              </div>
            </el-form-item>

            <el-form-item label="区域部位" prop="area">
              <el-tree-select
                v-model="form.area"
                :data="areaTree"
                check-strictly
                default-expand-all
                :render-after-expand="false"
                placeholder="请选择隐患所在区域 / 部位（区域字典树）"
                style="width: 100%"
              />
            </el-form-item>

            <el-form-item label="分类" prop="category">
              <el-select v-model="form.category" placeholder="请选择隐患分类" style="width: 100%">
                <el-option
                  v-for="o in categoryOptions"
                  :key="o.value"
                  :value="o.value"
                  :label="o.label"
                />
              </el-select>
            </el-form-item>

            <el-form-item label="关联风险点">
              <el-select
                v-model="form.risk_point"
                filterable
                clearable
                placeholder="搜索并关联风险点清单（选填）"
                style="width: 100%"
              >
                <el-option v-for="p in riskPoints" :key="p.name" :value="p.name" :label="p.name" />
              </el-select>
              <div v-if="riskInfo" class="risk-preview">
                <div class="risk-name">关联风险点「{{ riskInfo.name }}」四色风险等级：</div>
                <el-space wrap>
                  <el-tag
                    v-for="lv in riskLevels"
                    :key="lv.value"
                    :type="tagType('hazard', 'risk_level', lv.value)"
                    :effect="lv.value === riskInfo.level ? 'dark' : 'light'"
                    :class="{ 'risk-dim': lv.value !== riskInfo.level }"
                  >
                    {{ lv.label }}
                  </el-tag>
                </el-space>
              </div>
            </el-form-item>

            <el-form-item label="隐患描述" prop="title">
              <el-input
                v-model="form.title"
                type="textarea"
                :rows="4"
                maxlength="200"
                show-word-limit
                placeholder="请描述隐患现象、位置、可能导致的后果等"
              />
            </el-form-item>

            <el-form-item label="来源">
              <el-select v-model="form.source" style="width: 100%">
                <el-option v-for="o in sourceOptions" :key="o.value" :value="o.value" :label="o.label" />
              </el-select>
            </el-form-item>

            <el-form-item>
              <el-button type="primary" v-can="'hazard.report'" @click="submit">提交上报</el-button>
              <el-button @click="reset">重置</el-button>
            </el-form-item>
          </el-form>
        </el-card>
      </el-col>
    </el-row>

    <el-row justify="center" style="margin-top: 16px">
      <el-col :xs="24" :md="16" :lg="13">
        <el-card>
          <template #header>
            <span>我的最近上报</span>
            <span class="hint">进度可在「我的待办 - 我的上报」中追踪</span>
          </template>
          <el-table v-if="myReports.length" :data="myReports" size="small">
            <el-table-column prop="no" label="单号" width="150" />
            <el-table-column prop="title" label="隐患描述" show-overflow-tooltip />
            <el-table-column prop="area" label="区域部位" width="170" show-overflow-tooltip />
            <el-table-column label="分类" width="100">
              <template #default="{ row }">
                {{ label('hazard', 'category', row.category) }}
              </template>
            </el-table-column>
            <el-table-column label="状态" width="100">
              <template #default="{ row }">
                <el-tag :type="tagType('hazard', 'status', row.status)">
                  {{ label('hazard', 'status', row.status) }}
                </el-tag>
              </template>
            </el-table-column>
          </el-table>
          <el-empty v-else description="暂无上报记录，拍下身边的隐患，完成第一次上报吧" :image-size="80" />
        </el-card>
      </el-col>
    </el-row>

    <el-dialog v-model="successVisible" width="420px" align-center :show-close="false">
      <el-result icon="success" title="上报成功" sub-title="隐患单已生成，等待安全管理员受理">
        <template #extra>
          <div class="no-box">
            <div class="no-label">隐患单号</div>
            <div class="no-value">{{ lastNo }}</div>
          </div>
          <div class="push-tip">已通过消息推送提醒安全管理员受理（NF-01）</div>
          <el-space>
            <el-button type="primary" @click="goTodo">查看我的上报</el-button>
            <el-button @click="again">继续上报</el-button>
          </el-space>
        </template>
      </el-result>
    </el-dialog>
  </HsPage>
</template>

<script setup lang="ts">
import { computed, reactive, ref } from 'vue'
import { useRouter } from 'vue-router'
import type { FormInstance, FormRules, UploadFile } from 'element-plus'
import { ElMessage } from 'element-plus'
import { useHsStore, fmtDateTime } from '@/hs'
import { rows, insert, options, label, tagType } from '@/proto/data'

const router = useRouter()
const store = useHsStore()

const formRef = ref<FormInstance | null>(null)
const successVisible = ref(false)
const lastNo = ref('')

interface Photo {
  id: number
  name: string
  url: string | null
  time: string
}

let photoSeq = 0
const photos = ref<Photo[]>([])

const form = reactive({
  area: '',
  category: '',
  risk_point: '',
  title: '',
  source: 'self_report',
})

const rules: FormRules = {
  area: [{ required: true, message: '请选择区域部位', trigger: 'change' }],
  category: [{ required: true, message: '请选择隐患分类', trigger: 'change' }],
  title: [{ required: true, message: '请填写隐患描述', trigger: 'blur' }],
}

const categoryOptions = options('hazard', 'category')
const sourceOptions = options('hazard', 'source')
const riskLevels = options('hazard', 'risk_level')

const areaTree = [
  {
    value: '一号厂房',
    label: '一号厂房',
    children: [
      { value: '一号厂房·配电室', label: '配电室' },
      { value: '一号厂房·焊接工位', label: '焊接工位' },
      { value: '一号厂房·原料暂存区', label: '原料暂存区' },
    ],
  },
  {
    value: '二号车间',
    label: '二号车间',
    children: [
      { value: '二号车间·行车轨道', label: '行车轨道' },
      { value: '二号车间·装配线', label: '装配线' },
    ],
  },
  { value: '危化品仓库', label: '危化品仓库' },
  { value: '厂区道路', label: '厂区道路' },
  { value: '办公区', label: '办公区' },
]

const riskPoints = [
  { name: '配电室电气火灾', level: 'yellow' },
  { name: '起重作业物体打击', level: 'red' },
  { name: '危化品泄漏中毒', level: 'red' },
  { name: '高处坠落', level: 'orange' },
  { name: '有限空间作业窒息', level: 'orange' },
  { name: '机械伤害', level: 'yellow' },
  { name: '临时用电触电', level: 'blue' },
  { name: '车辆伤害', level: 'blue' },
]

const riskInfo = computed(() => riskPoints.find((p) => p.name === form.risk_point))

const gps = '31.2304°N, 121.4737°E'

const now = () => fmtDateTime(new Date().toISOString())

const addPhoto = (name: string, url: string | null) => {
  if (photos.value.length >= 3) {
    ElMessage.warning('最多上传 3 张现场照片')
    return false
  }
  photos.value.push({ id: ++photoSeq, name, url, time: now() })
  return true
}

const onFileChange = (file: UploadFile) => {
  if (!file.raw) return
  if (addPhoto(file.name, URL.createObjectURL(file.raw))) {
    ElMessage.success(`已叠加水印：${store.user?.name ?? '当前用户'} / ${gps}`)
  }
}

const addMockPhoto = () => {
  if (addPhoto(`IMG_${Date.now()}.jpg`, null)) {
    ElMessage.success('模拟拍照成功，已叠加姓名 / 时间 / GPS 水印')
  }
}

const removePhoto = (id: number) => {
  const idx = photos.value.findIndex((p) => p.id === id)
  if (idx >= 0) {
    const p = photos.value[idx]
    if (p.url) URL.revokeObjectURL(p.url)
    photos.value.splice(idx, 1)
  }
}

const myReports = computed(() => {
  const me = store.user
  if (!me) return []
  return rows('hazard')
    .filter((r) => r.reporter === me.user_id || r.reporter === me.name)
    .slice(-5)
    .reverse()
})

const reset = () => {
  formRef.value?.resetFields()
  photos.value.forEach((p) => {
    if (p.url) URL.revokeObjectURL(p.url)
  })
  photos.value = []
}

const submit = async () => {
  if (!store.can('hazard.report')) {
    ElMessage.warning('您当前没有隐患上报权限')
    return
  }
  const valid = await formRef.value?.validate().catch(() => false)
  if (!valid) return
  if (!photos.value.length) {
    ElMessage.warning('请至少拍摄上传 1 张现场照片')
    return
  }
  const max = rows('hazard').reduce((m, r) => {
    const n = Number(String(r.no).split('-').pop())
    return Number.isFinite(n) && n > m ? n : m
  }, 0)
  const no = `YH-2026-${String(max + 1).padStart(4, '0')}`
  insert('hazard', {
    no,
    title: form.title,
    area: form.area,
    source: form.source,
    category: form.category,
    level: riskInfo.value && riskInfo.value.level === 'red' ? 'major' : 'general',
    risk_level: riskInfo.value?.level ?? '',
    status: 'pending',
    reporter: store.user?.user_id ?? null,
    resp_dept: null,
    resp_user: null,
    deadline: '',
    overdue: false,
    photos: photos.value.map((p) => p.name).join(','),
    risk_point: form.risk_point,
  })
  lastNo.value = no
  successVisible.value = true
  ElMessage.success(`隐患单 ${no} 已提交，等待受理`)
}

const goTodo = () => {
  successVisible.value = false
  reset()
  router.push('/todo')
}

const again = () => {
  successVisible.value = false
  reset()
}
</script>

<style scoped>
.hint {
  float: right;
  font-size: 12px;
  color: var(--el-text-color-secondary);
}
.upload-wrap {
  width: 100%;
}
.tip {
  margin-top: 6px;
  font-size: 12px;
  color: var(--el-text-color-secondary);
  line-height: 1.6;
}
.photo-grid {
  margin-top: 10px;
  display: flex;
  flex-wrap: wrap;
  gap: 12px;
}
.photo-item {
  position: relative;
  width: 148px;
  height: 148px;
  border-radius: 6px;
  overflow: hidden;
  border: 1px solid var(--el-border-color);
}
.photo-img {
  width: 100%;
  height: 100%;
  display: block;
}
.photo-mock {
  width: 100%;
  height: 100%;
  display: flex;
  align-items: center;
  justify-content: center;
  background: linear-gradient(150deg, var(--el-fill-color-dark), var(--el-fill-color-light));
}
.mock-icon {
  width: 32px;
  height: 32px;
  color: var(--el-text-color-secondary);
}
.wm {
  position: absolute;
  top: 0;
  left: 0;
  right: 0;
  padding: 4px 8px;
  background: var(--el-mask-color);
  color: var(--el-color-white);
  font-size: 12px;
  line-height: 1.6;
}
.photo-del {
  position: absolute;
  right: 4px;
  bottom: 4px;
  width: 24px;
  height: 24px;
  display: flex;
  align-items: center;
  justify-content: center;
  border-radius: 50%;
  background: var(--el-mask-color);
  color: var(--el-color-white);
  cursor: pointer;
}
.photo-del svg {
  width: 14px;
  height: 14px;
}
.risk-preview {
  margin-top: 8px;
  padding: 8px 12px;
  border: 1px solid var(--el-border-color-lighter);
  border-radius: 6px;
  background: var(--el-fill-color-lighter);
}
.risk-name {
  font-size: 12px;
  color: var(--el-text-color-secondary);
  margin-bottom: 6px;
}
.risk-dim {
  opacity: 0.45;
}
.no-box {
  margin-bottom: 12px;
  padding: 12px 16px;
  border: 1px solid var(--el-border-color);
  border-radius: 6px;
}
.no-label {
  font-size: 12px;
  color: var(--el-text-color-secondary);
}
.no-value {
  font-size: 20px;
  font-weight: 600;
  color: var(--el-color-primary);
}
.push-tip {
  font-size: 12px;
  color: var(--el-text-color-secondary);
  margin-bottom: 16px;
}
</style>
