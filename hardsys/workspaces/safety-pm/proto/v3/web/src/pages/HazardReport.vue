<template>
  <HsPage
    title="隐患上报"
    description="移动端优先：拍照取证自动叠加姓名、时间与 GPS 定位水印，提交后生成待受理隐患单并推送提醒给安全管理员。"
  >
    <el-row :gutter="16">
      <el-col :xs="24" :md="16">
        <el-card shadow="never">
          <template #header><b>上报信息</b></template>
          <el-form
            ref="formRef"
            :model="form"
            :rules="rules"
            label-width="120px"
            :disabled="!store.can('hazard.report')"
          >
            <el-form-item label="现场照片">
              <div class="photo-wrap">
                <div class="photo-list">
                  <div v-for="(p, i) in photos" :key="p.id" class="photo-tile">
                    <div class="photo-canvas">
                      <el-image
                        :src="p.url"
                        :preview-src-list="photoUrls"
                        :initial-index="i"
                        fit="cover"
                        class="photo-img"
                      />
                      <div class="photo-wm">
                        <div>{{ store.user?.name ?? '当前用户' }}</div>
                        <div>{{ p.time }}</div>
                        <div>GPS {{ p.gps }}</div>
                      </div>
                      <el-button
                        class="photo-del"
                        type="danger"
                        circle
                        size="small"
                        :icon="void 0"
                        @click="removePhoto(i)"
                      >
                        <IconClose />
                      </el-button>
                    </div>
                    <div class="photo-name" :title="p.name">{{ p.name }}</div>
                  </div>
                  <el-upload
                    action="#"
                    accept="image/*"
                    capture="environment"
                    :auto-upload="false"
                    :show-file-list="false"
                    :on-change="onPhotoChange"
                  >
                    <div class="photo-trigger">
                      <IconCamera class="photo-trigger-icon" />
                      <div>拍照上传</div>
                      <div class="photo-tip">叠加姓名 / 时间 / 定位水印</div>
                    </div>
                  </el-upload>
                </div>
              </div>
            </el-form-item>
            <el-form-item label="区域部位" prop="area">
              <el-tree-select
                v-model="form.area"
                :data="areaTree"
                check-strictly
                :render-after-expand="false"
                default-expand-all
                placeholder="请选择区域 / 部位"
                style="width: 100%"
              />
            </el-form-item>
            <el-form-item label="隐患分类" prop="category">
              <el-select v-model="form.category" placeholder="请选择隐患分类" style="width: 100%">
                <el-option v-for="o in categoryOptions" :key="o.value" :label="o.label" :value="o.value" />
              </el-select>
            </el-form-item>
            <el-form-item label="来源">
              <el-select v-model="form.source" style="width: 100%">
                <el-option v-for="o in sourceOptions" :key="o.value" :label="o.label" :value="o.value" />
              </el-select>
            </el-form-item>
            <el-form-item label="隐患描述" prop="title">
              <el-input
                v-model="form.title"
                type="textarea"
                :rows="4"
                maxlength="200"
                show-word-limit
                placeholder="请描述隐患的具体情况，如位置、现象、可能造成的后果"
              />
            </el-form-item>
            <el-form-item>
              <el-button type="primary" :loading="submitting" @click="submitForm">提交上报</el-button>
              <el-button @click="resetForm">重置</el-button>
            </el-form-item>
          </el-form>
        </el-card>
      </el-col>
      <el-col :xs="24" :md="8">
        <el-card shadow="never">
          <template #header><b>流程说明</b></template>
          <el-space direction="vertical" alignment="flex-start" :size="12" style="width: 100%">
            <div class="step"><el-tag size="small">1</el-tag><span>提交后生成待受理隐患单</span></div>
            <div class="step"><el-tag size="small" type="warning">2</el-tag><span>安全管理员受理并指派责任人，系统推送提醒</span></div>
            <div class="step"><el-tag size="small" type="success">3</el-tag><span>可在「我的待办 - 我的上报」追踪整改进度</span></div>
          </el-space>
        </el-card>
      </el-col>
    </el-row>

    <el-card shadow="never" style="margin-top: 16px">
      <template #header><b>我的最近上报</b></template>
      <template v-if="myReports.length > 0">
        <el-table :data="myReports" size="small">
          <el-table-column prop="no" label="单号" width="140" />
          <el-table-column prop="title" label="隐患描述" min-width="220" show-overflow-tooltip />
          <el-table-column prop="area" label="区域部位" width="160" show-overflow-tooltip />
          <el-table-column label="分类" width="110">
            <template #default="{ row }">
              <el-tag size="small" :type="tagType('hazard', 'category', row.category)">{{
                label('hazard', 'category', row.category)
              }}</el-tag>
            </template>
          </el-table-column>
          <el-table-column label="状态" width="110">
            <template #default="{ row }">
              <el-tag size="small" :type="tagType('hazard', 'status', row.status)">{{
                label('hazard', 'status', row.status)
              }}</el-tag>
            </template>
          </el-table-column>
          <el-table-column label="操作" width="90">
            <template #default="{ row }">
              <el-button link type="primary" size="small" @click="goDetail(row)">查看</el-button>
            </template>
          </el-table-column>
        </el-table>
      </template>
      <el-empty v-else description="暂无上报记录，发现隐患请及时上报">
        <el-button type="primary" v-can="'hazard.report'" @click="goReport">去上报</el-button>
      </el-empty>
    </el-card>
  </HsPage>
</template>

<script setup lang="ts">
import { computed, reactive, ref } from 'vue'
import { useRouter } from 'vue-router'
import { ElMessage, ElMessageBox, type FormInstance, type FormRules, type UploadFile } from 'element-plus'
import { insert, label, options, rows, tagType } from '@/proto/data'
import { fmtDateTime, useHsStore } from '@/hs'

const router = useRouter()
const store = useHsStore()

const formRef = ref<FormInstance | null>(null)
const submitting = ref(false)

const form = reactive({ title: '', area: '', category: '', source: 'self_report' })

const rules: FormRules = {
  title: [{ required: true, message: '请填写隐患描述', trigger: 'blur' }],
  area: [{ required: true, message: '请选择区域部位', trigger: 'change' }],
  category: [{ required: true, message: '请选择隐患分类', trigger: 'change' }],
}

const sourceOptions = options('hazard', 'source')
const categoryOptions = options('hazard', 'category')

interface AreaNode {
  value: string
  label: string
  children?: AreaNode[]
}

const areaTree = computed<AreaNode[]>(() => {
  const root: Record<string, AreaNode> = {}
  for (const r of rows('hazard')) {
    const area = String(r.area ?? '')
    if (!area) continue
    const parts = area.split('·')
    const top = (root[parts[0]] ??= { value: parts[0], label: parts[0] })
    if (parts[1]) {
      top.children ??= []
      if (!top.children.some((c) => c.value === area)) {
        top.children.push({ value: area, label: parts[1] })
      }
    }
  }
  return Object.values(root)
})

interface PhotoItem {
  id: number
  name: string
  url: string
  time: string
  gps: string
}

const photos = ref<PhotoItem[]>([])
const photoUrls = computed(() => photos.value.map((p) => p.url))

function onPhotoChange(file: UploadFile) {
  const raw = file.raw
  if (!raw) return
  const ts = Date.now()
  photos.value.push({
    id: ts,
    name: raw.name || `IMG_${ts}.jpg`,
    url: URL.createObjectURL(raw),
    time: fmtDateTime(new Date().toISOString()),
    gps: '31.2304°N, 121.4737°E（模拟定位）',
  })
  ElMessage.success('拍照成功，已叠加姓名、时间与定位水印')
}

function removePhoto(i: number) {
  const [p] = photos.value.splice(i, 1)
  if (p) URL.revokeObjectURL(p.url)
  ElMessage.info('已删除该张照片')
}

function resetForm() {
  formRef.value?.resetFields()
  form.source = 'self_report'
  photos.value.forEach((p) => URL.revokeObjectURL(p.url))
  photos.value = []
}

const myReports = computed(() => {
  const uid = store.user?.user_id
  if (uid == null) return []
  return rows('hazard')
    .filter((r) => r.reporter === uid)
    .sort((a, b) => b.id - a.id)
    .slice(0, 8)
})

function goDetail(row: { id: number }) {
  void router.push(`/hazards/${row.id}`)
}

function goReport() {
  formRef.value?.$el.scrollIntoView?.({ behavior: 'smooth' })
  ElMessage.info('请填写上方表单完成上报')
}

async function doSubmit() {
  submitting.value = true
  try {
    const list = rows('hazard')
    const seq =
      list.reduce((m, r) => {
        const matched = /^YH-\d{4}-(\d+)$/.exec(String(r.no ?? ''))
        return matched ? Math.max(m, Number(matched[1])) : m
      }, 0) + 1
    const row = insert('hazard', {
      no: `YH-2026-${String(seq).padStart(4, '0')}`,
      title: form.title.trim(),
      area: form.area,
      source: form.source,
      category: form.category,
      level: 'general',
      status: 'pending',
      reporter: store.user?.user_id ?? null,
      resp_dept: null,
      resp_user: null,
      deadline: null,
      overdue: false,
      photos: photos.value.map((p) => p.name).join(','),
      risk_point: null,
    })
    ElMessage.success('上报成功，已推送提醒给安全管理员')
    try {
      await ElMessageBox.confirm(
        `已生成待受理隐患单，单号：${row.no}。可在「我的待办 - 我的上报」追踪受理与整改进度。`,
        '提交成功',
        { confirmButtonText: '前往我的待办', cancelButtonText: '继续上报', type: 'success' },
      )
      void router.push('/todo')
    } catch {
      /* 继续上报 */
    }
    resetForm()
  } finally {
    submitting.value = false
  }
}

function submitForm() {
  formRef.value?.validate((ok) => {
    if (ok) void doSubmit()
    else ElMessage.warning('请完善必填项后再提交')
  })
}
</script>

<style scoped>
.photo-wrap {
  width: 100%;
}
.photo-list {
  display: flex;
  flex-wrap: wrap;
  gap: 12px;
}
.photo-tile {
  width: 148px;
}
.photo-canvas {
  position: relative;
  height: 110px;
  border: 1px solid var(--el-border-color);
  border-radius: 6px;
  overflow: hidden;
}
.photo-img {
  width: 100%;
  height: 100%;
  display: block;
}
.photo-wm {
  position: absolute;
  left: 0;
  right: 0;
  bottom: 0;
  padding: 4px 8px;
  background: var(--el-mask-color);
  color: var(--el-text-color-primary);
  font-size: 12px;
  line-height: 1.5;
}
.photo-del {
  position: absolute;
  top: 4px;
  right: 4px;
  padding: 4px;
}
.photo-name {
  margin-top: 4px;
  font-size: 12px;
  color: var(--el-text-color-secondary);
  overflow: hidden;
  text-overflow: ellipsis;
  white-space: nowrap;
}
.photo-trigger {
  display: flex;
  flex-direction: column;
  align-items: center;
  justify-content: center;
  gap: 4px;
  width: 148px;
  height: 110px;
  border: 1px dashed var(--el-border-color);
  border-radius: 6px;
  color: var(--el-text-color-secondary);
  font-size: 13px;
  cursor: pointer;
}
.photo-trigger:hover {
  border-color: var(--el-color-primary);
  color: var(--el-color-primary);
}
.photo-trigger-icon {
  font-size: 22px;
}
.photo-tip {
  font-size: 12px;
  color: var(--el-text-color-placeholder);
}
.step {
  display: flex;
  align-items: center;
  gap: 8px;
  font-size: 13px;
  color: var(--el-text-color-regular);
  line-height: 1.6;
}
</style>
