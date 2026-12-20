<template>
  <HsPage title='隐患上报' description='移动端优先的快捷上报入口：拍照上传自动叠加水印（姓名 / 时间 / GPS 定位），提交后生成待受理隐患单并提醒安全管理员。'>
    <template #actions>
      <el-button v-can="'hazard.report'" @click='goTodo'>
        <IconTickets style='margin-right:6px' />我的上报
      </el-button>
    </template>
    <el-row :gutter='16'>
      <el-col :xs='24' :lg='15'>
        <el-card shadow='never'>
          <template #header><b>隐患信息</b></template>
          <el-alert
            type='info'
            show-icon
            :closable='false'
            title='提交后将生成待受理隐患单，并推送提醒给安全管理员（NF-01）；可在「我的待办-我的上报」中追踪处理进度。'
            style='margin-bottom:16px'
          />
          <el-form ref='formRef' :model='form' :rules='rules' label-width='120px'>
            <el-form-item label='现场拍照'>
              <div class='photo-grid'>
                <div v-for='(p, i) in photos' :key='i' class='photo-item'>
                  <img :src='p.url' alt='现场照片' />
                  <div class='watermark'>
                    <div>{{ myName }}</div>
                    <div>{{ p.time }}</div>
                    <div>{{ GPS_TEXT }}</div>
                  </div>
                  <el-button class='photo-del' size='small' circle type='danger' plain @click='removePhoto(i)'>
                    <IconClose />
                  </el-button>
                </div>
                <el-upload
                  v-if='photos.length < 3'
                  :auto-upload='false'
                  :show-file-list='false'
                  accept='image/*'
                  :on-change='handlePhoto'
                >
                  <div class='upload-trigger'>
                    <IconCamera style='font-size:22px;color:var(--el-text-color-secondary)' />
                    <span>拍照 / 上传</span>
                    <span class='hint'>最多3张 · 自动叠加水印</span>
                  </div>
                </el-upload>
              </div>
            </el-form-item>
            <el-form-item label='区域部位' prop='area'>
              <el-tree-select
                v-model='form.area'
                :data='areaTree'
                check-strictly
                clearable
                placeholder='请选择隐患所在区域 / 部位'
                style='width:100%'
              />
            </el-form-item>
            <el-form-item label='分类' prop='category'>
              <el-select v-model='form.category' clearable placeholder='请选择隐患分类' style='width:100%'>
                <el-option v-for='o in categoryOptions' :key='o.value' :value='o.value' :label='o.label' />
              </el-select>
            </el-form-item>
            <el-form-item label='等级'>
              <el-radio-group v-model='form.level'>
                <el-radio v-for='o in levelOptions' :key='o.value' :value='o.value'>{{ o.label }}</el-radio>
              </el-radio-group>
            </el-form-item>
            <el-form-item label='隐患描述' prop='title'>
              <el-input
                v-model='form.title'
                type='textarea'
                :rows='4'
                maxlength='200'
                show-word-limit
                placeholder="一句话描述隐患现象、位置及可能后果，如：×车间×设备防护罩缺失"
              />
            </el-form-item>
            <el-form-item label='来源'>
              <el-input model-value='员工上报' disabled />
            </el-form-item>
            <el-form-item>
              <el-button v-can="'hazard.report'" type='primary' :loading='submitting' @click='submit'>
                <IconPromotion style='margin-right:6px' />提交上报
              </el-button>
              <el-button @click='reset'>清空重填</el-button>
            </el-form-item>
          </el-form>
        </el-card>
      </el-col>
      <el-col :xs='24' :lg='9'>
        <el-card shadow='never'>
          <template #header>
            <div class='card-head'>
              <b>我的上报</b>
              <el-tag size='small' type='info'>最近 {{ myReports.length }} 条</el-tag>
            </div>
          </template>
          <el-empty v-if='!myReports.length' description='暂无上报记录' :image-size='80' />
          <template v-else>
            <el-table :data='myReports' size='small' class='click-table' @row-click='goDetail'>
              <el-table-column prop='no' label='单号' width='116' />
              <el-table-column prop='title' label='隐患描述' show-overflow-tooltip />
              <el-table-column prop='area' label='区域' width='120' show-overflow-tooltip />
              <el-table-column label='状态' width='88'>
                <template #default='{ row }'>
                  <el-tag size='small' :type='statusTag(row).type'>{{ statusTag(row).text }}</el-tag>
                </template>
              </el-table-column>
            </el-table>
            <div class='tip'>点击任意一行可跳转至隐患详情查看受理与整改进度。</div>
          </template>
        </el-card>
        <el-card shadow='never' style='margin-top:16px'>
          <template #header><b>上报须知</b></template>
          <div class='notice'>
            <div>1. 照片上传后自动叠加姓名、时间与 GPS 定位水印，作为现场证据。</div>
            <div>2. 重大隐患请在描述中明确说明，安管员会优先受理。</div>
            <div>3. 提交后单据进入「待受理」状态，由安全管理员指派责任部门与整改责任人。</div>
            <div>4. 处理进度变化将通过待办消息推送提醒。</div>
          </div>
        </el-card>
      </el-col>
    </el-row>
  </HsPage>
</template>

<script setup lang='ts'>
import { computed, reactive, ref } from 'vue'
import { useRouter } from 'vue-router'
import { ElMessage, ElMessageBox } from 'element-plus'
import type { FormInstance, FormRules, UploadFile } from 'element-plus'
import { useHsStore, fmtDateTime } from '@/hs'
import { rows, options, label, tagType, userName, insert } from '@/proto/data'

const router = useRouter()
const store = useHsStore()

const GPS_TEXT = '模拟定位：N31.2304° E121.4737°'

const user = computed(() => (store.user ?? {}) as { id?: number; name?: string })
const myName = computed(() => userName((user.value.id ?? 0) as any) || user.value.name || '当前用户')

const categoryOptions = options('hazard', 'category')
const levelOptions = options('hazard', 'level')

interface AreaNode { value: string; label: string; children?: AreaNode[] }
const areaTree = computed<AreaNode[]>(() => {
  const map = new Map<string, Set<string>>()
  for (const r of rows('hazard')) {
    const area = String((r as any).area ?? '')
    const i = area.indexOf('·')
    if (i > 0) {
      const parent = area.slice(0, i)
      const child = area.slice(i + 1)
      if (!map.has(parent)) map.set(parent, new Set())
      map.get(parent)!.add(child)
    } else if (area) {
      if (!map.has(area)) map.set(area, new Set())
    }
  }
  return Array.from(map.entries()).map(([parent, children]) => ({
    value: parent,
    label: parent,
    children: children.size
      ? Array.from(children).map((c) => ({ value: `${parent}·${c}`, label: c }))
      : undefined,
  }))
})

function nowText(): string {
  return new Date().toLocaleString('sv-SE').replace('T', ' ')
}

interface Photo { name: string; url: string; time: string }
const photos = ref<Photo[]>([])
function handlePhoto(file: UploadFile) {
  if (!file.raw || file.status !== 'ready') return
  if (photos.value.length >= 3) {
    ElMessage.warning('最多上传 3 张现场照片')
    return
  }
  const reader = new FileReader()
  reader.onload = () => {
    photos.value.push({ name: file.name, url: String(reader.result), time: fmtDateTime(nowText()) })
    ElMessage.success('照片已添加，并自动叠加姓名 / 时间 / GPS 水印')
  }
  reader.readAsDataURL(file.raw)
}
function removePhoto(i: number) {
  photos.value.splice(i, 1)
}

const formRef = ref<FormInstance>()
const form = reactive({ area: '', category: '', level: 'general', title: '' })
const rules: FormRules = {
  title: [{ required: true, message: '请填写隐患描述', trigger: 'blur' }],
  area: [{ required: true, message: '请选择区域部位', trigger: 'change' }],
  category: [{ required: true, message: '请选择隐患分类', trigger: 'change' }],
}

const submitting = ref(false)
async function submit() {
  const ok = await formRef.value?.validate().catch(() => false)
  if (!ok) return
  submitting.value = true
  const no = `YH-2026-${String(rows('hazard').length + 1).padStart(4, '0')}`
  insert('hazard', {
    no,
    title: form.title.trim(),
    area: form.area,
    source: 'self_report',
    category: form.category,
    level: form.level,
    status: 'pending',
    reporter: myName.value,
    photos: photos.value.map((p) => p.name).join(','),
  } as any)
  submitting.value = false
  ElMessageBox.alert(
    `隐患单已生成，单号：${no}。已推送提醒给安全管理员受理（NF-01），您可在「我的待办-我的上报」中追踪进度。`,
    '提交成功',
    { confirmButtonText: '查看我的上报', type: 'success' },
  )
    .then(() => router.push('/todo'))
    .catch(() => {})
  formRef.value?.resetFields()
  photos.value = []
}

function reset() {
  formRef.value?.resetFields()
  photos.value = []
  ElMessage.info('表单已清空')
}

const myReports = computed(() =>
  (rows('hazard') as any[])
    .filter((r) => r.reporter === myName.value)
    .sort((a, b) => b.id - a.id)
    .slice(0, 6),
)

function statusTag(row: Record<string, any>) {
  return { text: label('hazard', 'status', row.status), type: tagType('hazard', 'status', row.status) as any }
}

function goDetail(row: Record<string, any>) {
  router.push(`/hazards/${row.id}`)
}

function goTodo() {
  router.push('/todo')
}
</script>

<style scoped>
.photo-grid {
  display: flex;
  flex-wrap: wrap;
  gap: 12px;
}
.photo-item {
  position: relative;
  width: 132px;
  height: 132px;
  border-radius: 6px;
  overflow: hidden;
  border: 1px solid var(--el-border-color);
}
.photo-item img {
  width: 100%;
  height: 100%;
  object-fit: cover;
  display: block;
}
.watermark {
  position: absolute;
  left: 0;
  right: 0;
  bottom: 0;
  padding: 4px 8px;
  font-size: 10px;
  line-height: 1.6;
  color: var(--el-text-color-primary);
  background: var(--el-mask-color);
}
.photo-del {
  position: absolute;
  top: 6px;
  right: 6px;
}
.upload-trigger {
  width: 132px;
  height: 132px;
  border: 1px dashed var(--el-border-color);
  border-radius: 6px;
  display: flex;
  flex-direction: column;
  align-items: center;
  justify-content: center;
  gap: 4px;
  font-size: 13px;
  color: var(--el-text-color-regular);
  cursor: pointer;
}
.upload-trigger .hint {
  font-size: 11px;
  color: var(--el-text-color-secondary);
}
.upload-trigger:hover {
  border-color: var(--el-color-primary);
  color: var(--el-color-primary);
}
.card-head {
  display: flex;
  align-items: center;
  justify-content: space-between;
}
.tip {
  margin-top: 10px;
  font-size: 12px;
  color: var(--el-text-color-secondary);
}
.click-table {
  cursor: pointer;
}
.notice {
  font-size: 13px;
  line-height: 2;
  color: var(--el-text-color-regular);
}
</style>
