<template>
  <HsPage title="安全工作台" description="全员安全首页：待办任务、超期预警与整体安全指标概览">
    <template #actions>
      <el-space>
        <el-button v-can="'hazard.report'" type="primary" @click="go('/hazards', '隐患管理')">
          <IconPlus style="margin-right:4px" />隐患上报
        </el-button>
        <el-button v-can="'report.export'" @click="go('/reports', '统计报表')">统计报表</el-button>
      </el-space>
    </template>

    <el-row :gutter="16">
      <el-col v-for="m in metrics" :key="m.title" :span="6">
        <el-card shadow="never" class="metric-card" @click="go(m.to, m.title)">
          <div class="metric-title">{{ m.title }}</div>
          <el-statistic :value="m.value" :suffix="m.suffix" />
          <div class="metric-sub">{{ m.sub }}</div>
        </el-card>
      </el-col>
    </el-row>

    <el-row :gutter="16" style="margin-top:16px">
      <el-col :span="16">
        <el-card shadow="never">
          <template #header>待办任务</template>
          <el-tabs v-model="tab">
            <el-tab-pane label="隐患整改" name="rectify">
              <el-table :data="todoRectify" size="small" empty-text="暂无待整改隐患">
                <el-table-column prop="no" label="单号" width="120" />
                <el-table-column prop="title" label="隐患描述" show-overflow-tooltip />
                <el-table-column label="等级" width="90">
                  <template #default="{ row }"><el-tag :type="tagType('hazard','level',row.level)" size="small">{{ label('hazard','level',row.level) }}</el-tag></template>
                </el-table-column>
                <el-table-column label="责任人" width="110">
                  <template #default="{ row }">
                    <el-text v-if="personName(row.owner) === '--'" type="info" size="small">--</el-text>
                    <span v-else>{{ personName(row.owner) }}</span>
                  </template>
                </el-table-column>
                <el-table-column label="期限" width="110">
                  <template #default="{ row }">{{ fmtDate(row.deadline) }}</template>
                </el-table-column>
              </el-table>
            </el-tab-pane>
            <el-tab-pane label="隐患验收" name="verify">
              <el-table :data="todoVerify" size="small" empty-text="暂无待验收隐患">
                <el-table-column prop="no" label="单号" width="120" />
                <el-table-column prop="title" label="隐患描述" show-overflow-tooltip />
                <el-table-column label="等级" width="90">
                  <template #default="{ row }"><el-tag :type="tagType('hazard','level',row.level)" size="small">{{ label('hazard','level',row.level) }}</el-tag></template>
                </el-table-column>
                <el-table-column label="责任人" width="110">
                  <template #default="{ row }">
                    <el-text v-if="personName(row.owner) === '--'" type="info" size="small">--</el-text>
                    <span v-else>{{ personName(row.owner) }}</span>
                  </template>
                </el-table-column>
                <el-table-column label="期限" width="110">
                  <template #default="{ row }">{{ fmtDate(row.deadline) }}</template>
                </el-table-column>
              </el-table>
            </el-tab-pane>
            <el-tab-pane label="排查任务" name="inspect">
              <el-table :data="todoInspections" size="small" empty-text="暂无待执行排查任务">
                <el-table-column prop="no" label="任务号" width="120" />
                <el-table-column prop="item" label="排查项" show-overflow-tooltip />
                <el-table-column label="执行人" width="110">
                  <template #default="{ row }">
                    <el-text v-if="personName(row.executor) === '--'" type="info" size="small">--</el-text>
                    <span v-else>{{ personName(row.executor) }}</span>
                  </template>
                </el-table-column>
                <el-table-column label="计划日期" width="110">
                  <template #default="{ row }">{{ fmtDate(row.plan_date) }}</template>
                </el-table-column>
                <el-table-column label="状态" width="90">
                  <template #default="{ row }"><el-tag :type="tagType('inspection_task','status',row.status)" size="small">{{ label('inspection_task','status',row.status) }}</el-tag></template>
                </el-table-column>
              </el-table>
            </el-tab-pane>
            <el-tab-pane label="培训考核" name="train">
              <el-table :data="todoTrainings" size="small" empty-text="暂无待完成培训">
                <el-table-column prop="plan_name" label="培训计划" show-overflow-tooltip />
                <el-table-column label="类型" width="110">
                  <template #default="{ row }">{{ label('training','type',row.type) }}</template>
                </el-table-column>
                <el-table-column label="讲师" width="110">
                  <template #default="{ row }">
                    <el-text v-if="personName(row.trainer) === '--'" type="info" size="small">--</el-text>
                    <span v-else>{{ personName(row.trainer) }}</span>
                  </template>
                </el-table-column>
                <el-table-column label="培训日期" width="110">
                  <template #default="{ row }">{{ fmtDate(row.train_date) }}</template>
                </el-table-column>
                <el-table-column label="状态" width="90">
                  <template #default="{ row }"><el-tag :type="tagType('training','status',row.status)" size="small">{{ label('training','status',row.status) }}</el-tag></template>
                </el-table-column>
              </el-table>
            </el-tab-pane>
          </el-tabs>
        </el-card>
      </el-col>
      <el-col :span="8">
        <el-card shadow="never">
          <template #header>
            <div class="card-head">
              <span>风险四色分布</span>
              <el-button link type="primary" @click="go('/risks', '风险管控')">进入风险管控</el-button>
            </div>
          </template>
          <div v-if="!riskLevels.length" class="empty-line">暂无风险点数据</div>
          <div v-for="r in riskLevels" :key="r.value" class="bar-row">
            <span class="bar-label">{{ r.label }}</span>
            <el-progress
              class="bar-body"
              :percentage="riskPct(r.count)"
              :color="riskColor(r.label)"
              :stroke-width="14"
            />
            <span class="bar-count">{{ r.count }}</span>
          </div>
        </el-card>
      </el-col>
    </el-row>

    <el-card shadow="never" style="margin-top:16px">
      <template #header>
        <div class="card-head">
          <span>超期未闭环隐患预警</span>
          <el-button link type="primary" @click="go('/hazards', '隐患管理')">查看全部隐患</el-button>
        </div>
      </template>
      <el-scrollbar max-height="280px">
        <el-table :data="overdueHazards" size="small" empty-text="当前无超期隐患">
          <el-table-column prop="no" label="单号" width="130" />
          <el-table-column label="隐患描述">
            <template #default="{ row }">
              <el-link type="primary" @click="go('/hazards', '隐患管理')">{{ row.title }}</el-link>
            </template>
          </el-table-column>
          <el-table-column label="所属部门" width="130">
            <template #default="{ row }">
              <el-text v-if="!deptName(row.dept)" type="info" size="small">--</el-text>
              <span v-else>{{ deptName(row.dept) }}</span>
            </template>
          </el-table-column>
          <el-table-column label="责任人" width="110">
            <template #default="{ row }">
              <el-text v-if="personName(row.owner) === '--'" type="info" size="small">--</el-text>
              <span v-else>{{ personName(row.owner) }}</span>
            </template>
          </el-table-column>
          <el-table-column label="整改期限" width="120">
            <template #default="{ row }"><span class="danger-text">{{ fmtDate(row.deadline) }}</span></template>
          </el-table-column>
          <el-table-column label="状态" width="100">
            <template #default="{ row }"><el-tag :type="tagType('hazard','status',row.status)" size="small">{{ label('hazard','status',row.status) }}</el-tag></template>
          </el-table-column>
        </el-table>
      </el-scrollbar>
    </el-card>
  </HsPage>
</template>

<script setup lang="ts">
import { computed, ref } from 'vue'
import { useRouter } from 'vue-router'
import { ElMessage } from 'element-plus'
import { rows, countBy, label, tagType, userName, deptName, type Row } from '@/proto/data'
import { useHsStore, fmtDate } from '@/hs'

const store = useHsStore()
const router = useRouter()
const tab = ref('rectify')

const hazards = rows('hazard')
const inspections = rows('inspection_task')
const trainings = rows('training')
const accidents = rows('accident')
const riskLevels = countBy('risk_point', 'level')

const today = new Date().toISOString().slice(0, 10)

/** 人员字段统一转数字 id 再查姓名，查不到显示 -- */
function personName(id: unknown): string {
  if (id === null || id === undefined || id === '') return '--'
  const n = userName(Number(id))
  return n || '--'
}

function cntOf(entity: string, re: RegExp): number {
  return countBy(entity, 'status').filter((x) => re.test(x.label)).reduce((s, x) => s + x.count, 0)
}
function pct(n: number, d: number): number {
  return d > 0 ? Math.round((n / d) * 100) : 0
}

const totalHazard = hazards.length
const closedCnt = cntOf('hazard', /闭环/)
const checkingCnt = cntOf('hazard', /验收/)
const inspDone = cntOf('inspection_task', /完成/)

const metrics = [
  { title: '隐患整改率', value: pct(closedCnt + checkingCnt, totalHazard), suffix: '%', sub: `已闭环 ${closedCnt} / 待验收 ${checkingCnt}`, to: '/hazards' },
  { title: '排查完成率', value: pct(inspDone, inspections.length), suffix: '%', sub: `已完成 ${inspDone} / 共 ${inspections.length} 项`, to: '/inspections' },
  { title: '隐患闭环率', value: pct(closedCnt, totalHazard), suffix: '%', sub: `闭环 ${closedCnt} / 总数 ${totalHazard}`, to: '/hazards' },
  { title: '事故记录', value: accidents.length, suffix: ' 起', sub: '累计上报事故总数', to: '/accidents' }
]

function isOverdue(r: Row): boolean {
  const dl = r.deadline ? String(r.deadline).slice(0, 10) : ''
  return !!dl && dl < today && !/闭环/.test(label('hazard', 'status', r.status))
}
const overdueHazards = computed(() =>
  hazards.filter(isOverdue).sort((a, b) => String(a.deadline).localeCompare(String(b.deadline)))
)

const todoRectify = computed(() => hazards.filter((h) => /整改/.test(label('hazard', 'status', h.status))))
const todoVerify = computed(() => hazards.filter((h) => /验收/.test(label('hazard', 'status', h.status))))
const todoInspections = computed(() => inspections.filter((t) => /待|未/.test(label('inspection_task', 'status', t.status))))
const todoTrainings = computed(() => trainings.filter((t) => /未|进行/.test(label('training', 'status', t.status))))

const maxRisk = riskLevels.reduce((m, r) => Math.max(m, r.count), 1)
function riskPct(c: number): number {
  return Math.max(Math.round((c / maxRisk) * 100), 4)
}
/** 四色标准：重大-红、较大-橙、一般-黄、低-蓝，与风险管控页保持一致 */
function riskColor(lb: string): string {
  if (/重大/.test(lb)) return 'var(--el-color-danger)'
  if (/较大/.test(lb)) return 'var(--el-color-warning)'
  if (/一般/.test(lb)) return 'var(--el-color-warning-light-3)'
  return 'var(--el-color-primary)'
}

function go(path: string, name: string) {
  router.push(path)
  ElMessage.success(`正在打开「${name}」`)
}
void store
</script>

<style scoped>
.metric-card { cursor: pointer; }
.metric-title { font-size: 13px; color: var(--el-text-color-secondary); margin-bottom: 8px; }
.metric-sub { font-size: 12px; color: var(--el-text-color-secondary); margin-top: 8px; }
.card-head { display: flex; justify-content: space-between; align-items: center; }
.bar-row { display: flex; align-items: center; margin-bottom: 12px; }
.bar-label { width: 56px; font-size: 13px; color: var(--el-text-color-regular); flex-shrink: 0; white-space: nowrap; }
.bar-body { flex: 1; }
.bar-count { width: 28px; text-align: right; font-size: 13px; color: var(--el-text-color-secondary); flex-shrink: 0; }
.danger-text { color: var(--el-color-danger); }
.empty-line { color: var(--el-text-color-secondary); font-size: 13px; padding: 8px 0; }
</style>
