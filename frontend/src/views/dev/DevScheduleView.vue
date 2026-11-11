<script setup lang="ts">
/**
 * 排期池页（开发管理新增，原名「开发排期」）：
 * - 排期对象只能来自「评审通过」的需求（需求池 / 开发中心），已上线的需求不能选、也不会出现在这里
 * - 排好期的需求会出现在「任务池」，由开发工程师在那里领任务进入开发中心
 * - 一条需求只能排一次：已排期的需求不再出现在「添加排期」的候选里（plan_release_date 非空即已排期）
 * - 列表内可直接改 / 清空预计上线时间，也支持勾选后批量设置同一天
 * - 操作栏可直接「开发」（进入开发中心），无需再跳任务池；列表内也能设置「开发分支」
 *   （分支是平台自维护字段，同步 PingCode 时会默认带出并挂成工作项标签）
 * - 已上线的需求自动移出排期（改由「发布上线」页承接）
 */
import { computed, onMounted, reactive, ref, watch } from 'vue'
import { useRoute, useRouter } from 'vue-router'
import { ElMessage, ElMessageBox } from 'element-plus'
import {
  developDevRequest,
  fetchSchedule,
  fetchScheduleCandidates,
  insertDevTask,
  setDevRequestBranch,
  setScheduleDate,
} from '@/api/devreq'
import { DEV_FLOW_CLASS, DEV_PRIORITY_CLASS, DEV_PRIORITY_OPTIONS, devFlowStageOf } from '@/constants/devreq'
import { canDevReq, canScheduleReq } from '@/constants/user'
import { useAuthStore } from '@/stores/auth'
import { useDictStore } from '@/stores/dict'
import ColumnConfig from '@/components/ColumnConfig.vue'
import EmptyIllustration from '@/components/illustrations/EmptyIllustration.vue'
import { useColumnConfig } from '@/composables/useColumnConfig'
import { useColumnWidths } from '@/composables/useColumnWidths'
import { useListQuerySync } from '@/composables/useListQuerySync'
import { fmtDate } from '@/utils/format'
import { hasAnyQueryKey, isFromList, queryNumber, queryString, type RouteQuery } from '@/utils/listQuery'
import type { DevPriority, DevRequest } from '@/types'

const router = useRouter()
const route = useRoute()
const dict = useDictStore()
const auth = useAuthStore()

/** URL 即状态：把筛选/页码同步进本页地址，浏览器「返回」落回带状态的地址 */
const { syncListQuery, isSelfSync } = useListQuerySync()

/** 可「开发」（认领开发，进入开发中心）：开发工程师 / 管理员 */
const canDevelop = computed(() => canDevReq(auth.roles))
/** 可编排排期（添加 / 批量设置 / 取消）：产品经理 / 管理员 */
const canSchedule = computed(() => canScheduleReq(auth.roles))

const today = fmtDate(new Date())
/** 本周 = 今天起 7 天内（含今天），用于概览卡与行内标签 */
const weekEnd = (() => {
  const d = new Date()
  d.setDate(d.getDate() + 6)
  return fmtDate(d)
})()

const thisMonth = today.slice(0, 7)

/** 某月的最后一天（YYYY-MM-DD）：上线时间快捷筛选用 */
function lastDayOfMonth(monthKey: string): string {
  const [y, m] = monthKey.split('-').map(Number)
  return fmtDate(new Date(y, m, 0))
}

/** 单元格里给 picker 的值（YYYY-MM-DD） */
function planCellValue(row: DevRequest): string {
  const d = row.planReleaseDate ?? ''
  return d ? d.slice(0, 10) : ''
}

const loading = ref(false)
const saving = ref(false)
const rows = ref<DevRequest[]>([])
const total = ref(0)
const page = ref(1)
const pageSize = ref(20)
const sortOrder = ref<'ASC' | 'DESC'>('ASC')

/**
 * 列表标识：列宽记忆与列配置按「用户 + 页面」隔离，与其它列表页共用同一套机制。
 */
const tableId = 'dev-schedule'

/** 表格列宽记忆（拖动后自动记住） */
const colw = useColumnWidths(tableId)

/** 列配置：控制列的显隐与顺序 */
const colcfg = useColumnConfig(tableId)

interface ScheduleColDef {
  label: string
  width?: number
  minWidth?: number
  align?: 'left' | 'center' | 'right'
}

/** 各列默认标题 / 宽度 / 对齐：与问题列表、需求列表同一套观感（15px 正文、带边框、可拖列宽） */
const SCHEDULE_COL_DEFS: Record<string, ScheduleColDef> = {
  reqNo: { label: '需求编号', width: 200 },
  title: { label: '需求标题', minWidth: 198 },
  moduleName: { label: '模块', width: 86 },
  priority: { label: '优先级', width: 86, align: 'center' },
  status: { label: '状态', width: 102, align: 'center' },
  branch: { label: '开发分支', width: 130 },
  planReleaseDate: { label: '预计上线时间', width: 226, align: 'center' },
}

/** 按列配置的顺序与显隐渲染（操作列固定在最右，不参与配置） */
const scheduleColumns = computed(() =>
  colcfg
    .ordered()
    .filter((c) => c.visible && SCHEDULE_COL_DEFS[c.key])
    .map((c) => ({ key: c.key, ...SCHEDULE_COL_DEFS[c.key] })),
)

function registerColumns(): void {
  colcfg.register([
    ...Object.keys(SCHEDULE_COL_DEFS).map((key) => ({ key, label: SCHEDULE_COL_DEFS[key].label })),
    { key: '操作', label: '操作', fixed: true },
  ])
}

/** 上线时间筛选：今天 / 本周 / 本月 三个快捷区间 + 自定义日期区间（默认本月） */
type QuickRangeKey = 'today' | 'week' | 'month'

/** 本周区间：本周一 ~ 本周日 */
function weekRangeBounds(): [string, string] {
  const d = new Date()
  const wd = d.getDay() === 0 ? 7 : d.getDay()
  const mon = new Date(d.getFullYear(), d.getMonth(), d.getDate() - (wd - 1))
  const sun = new Date(mon.getFullYear(), mon.getMonth(), mon.getDate() + 6)
  return [fmtDate(mon), fmtDate(sun)]
}

/** 本月区间：当月 1 号 ~ 当月最后一天 */
function monthRangeBounds(): [string, string] {
  return [thisMonth + '-01', lastDayOfMonth(thisMonth)]
}

/** 快捷按钮对应的区间 */
function rangeOfQuick(key: QuickRangeKey): [string, string] {
  if (key === 'today') return [today, today]
  if (key === 'week') return weekRangeBounds()
  return monthRangeBounds()
}

/** 当前生效的上线时间区间（null = 不限时间） */
const upRange = ref<[string, string] | null>(monthRangeBounds())
/** 快捷按钮高亮：跟着区间自动识别；手选日期落在三者之外时三个都不亮 */
const quickRange = ref<QuickRangeKey | ''>('month')

function sameRange(a: [string, string] | null, b: [string, string]): boolean {
  return !!a && a[0] === b[0] && a[1] === b[1]
}

function detectQuick(r: [string, string] | null): QuickRangeKey | '' {
  if (!r || !r[0] || !r[1]) return ''
  const keys: QuickRangeKey[] = ['today', 'week', 'month']
  return keys.find((k) => sameRange(r, rangeOfQuick(k))) ?? ''
}

/** 点快捷按钮：写入区间并查询 */
function onQuickRangeChange(v: string | number | boolean | undefined): void {
  const key = v === 'today' || v === 'week' || v === 'month' ? (v as QuickRangeKey) : ''
  if (!key) return
  upRange.value = rangeOfQuick(key)
  quickRange.value = key
  onSearch()
}

/** 手选 / 清空日期区间：反推按钮高亮后查询（清空 = 不限时间） */
function onUpRangeChange(): void {
  quickRange.value = detectQuick(upRange.value)
  onSearch()
}

/** 有任意筛选条件时，空态文案换成「当前筛选下没有排期」 */
const hasFilter = computed(
  () =>
    !!filters.keyword.trim() ||
    !!filters.priority ||
    !!filters.status ||
    filters.moduleId !== '' ||
    !!upRange.value,
)

const filters = reactive<{
  keyword: string
  priority: DevPriority | ''
  status: string
  moduleId: number | ''
}>({
  keyword: '',
  priority: '',
  status: '',
  moduleId: '',
})

/** 已勾选（批量设置用；仅本页） */
const selectedIds = ref<number[]>([])
/** 批量设置的日期（与行内编辑分开，避免误改） */
const batchDate = ref('')

function buildQuery(): Record<string, string | number> {
  const q: Record<string, string | number> = {
    page: page.value,
    pageSize: pageSize.value,
    sortOrder: sortOrder.value,
  }
  if (filters.keyword.trim()) q.keyword = filters.keyword.trim()
  if (filters.priority) q.priority = filters.priority
  if (filters.status) q.status = filters.status
  if (filters.moduleId !== '') q.moduleId = filters.moduleId
  const r = upRange.value
  if (r && r[0] && r[1]) {
    q.planStart = r[0]
    q.planEnd = r[1]
  }
  return q
}

async function load(): Promise<void> {
  loading.value = true
  try {
    const res = await fetchSchedule(buildQuery())
    rows.value = res.items
    total.value = res.total
    // 口径同步进本页 URL（第 1 页不写 page，保持地址干净）；
    // 浏览器「返回」/F5 都落在这个地址上，挂载时 hydrate 即原样还原
    syncListQuery({ ...buildQuery(), page: page.value > 1 ? page.value : undefined })
  } finally {
    loading.value = false
  }
}

function onSearch(): void {
  page.value = 1
  void load()
}

function onReset(): void {
  filters.keyword = ''
  filters.priority = ''
  filters.status = ''
  filters.moduleId = ''
  upRange.value = monthRangeBounds()
  quickRange.value = 'month'
  sortOrder.value = 'ASC'
  page.value = 1
  void load()
}

function onPageChange(v: number): void {
  page.value = v
  void load()
}

function onSizeChange(v: number): void {
  pageSize.value = v
  page.value = 1
  void load()
}

function onSelectionChange(list: DevRequest[]): void {
  selectedIds.value = list.map((r) => r.id)
}

function goDetail(row: DevRequest): void {
  // 带上列表口径（筛选 + 上线时间区间 + 页码）与新页面路径：
  // 详情页「返回列表」回退后，本页从 URL 还原，不会被重置成默认的「本月」
  // scope=schedule：告诉详情页的上下条「这是个只有已排期需求的列表」，
  // 列表的页面级约束（已排期 + 需求池/开发中心 + 上线时间区间）不在通用筛选里
  const query: Record<string, string> = { from: 'list', listPath: route.path, scope: 'schedule' }
  for (const [k, v] of Object.entries(buildQuery())) {
    if (v !== undefined && v !== null && v !== '') {
      query[k] = String(v)
    }
  }
  void router.push({ path: '/dev/reqs/' + row.id, query })
}

/**
 * 从 URL query 还原列表状态。
 * - from=list（详情「返回列表」）：完整还原；
 * - 其余来源（本页 syncListQuery 回写后浏览器「返回」/ F5）：按参数逐项还原。
 * 上线时间区间是「权威字段」：URL 带 planStart/planEnd 即该区间，不带即「不限时间」
 * （默认「本月」只在完全干净的地址上生效，由挂载守卫与 watch 的干净重置保证）。
 */
function hydrateFromQuery(q: RouteQuery): void {
  const full = isFromList(q)
  const has = (k: string): boolean => queryString(q, k) !== ''

  if (full || has('keyword')) filters.keyword = queryString(q, 'keyword')
  if (full || has('priority')) filters.priority = (queryString(q, 'priority') as DevPriority | '') || ''
  if (full || has('status')) filters.status = queryString(q, 'status')
  if (full || has('moduleId')) filters.moduleId = queryNumber(q, 'moduleId') ?? ''
  const ps = queryString(q, 'planStart')
  const pe = queryString(q, 'planEnd')
  upRange.value = ps && pe ? ([ps, pe] as [string, string]) : null
  quickRange.value = detectQuick(upRange.value)
  if (full || has('sortOrder')) sortOrder.value = queryString(q, 'sortOrder') === 'DESC' ? 'DESC' : 'ASC'
  if (full || has('page')) page.value = queryNumber(q, 'page') ?? 1
  if (full || has('pageSize')) pageSize.value = queryNumber(q, 'pageSize') ?? pageSize.value
}

function isOverdue(row: DevRequest): boolean {
  const d = row.planReleaseDate ?? ''
  return !!d && d.slice(0, 10) < today
}

function isThisWeek(row: DevRequest): boolean {
  const d = (row.planReleaseDate ?? '').slice(0, 10)
  return !!d && d >= today && d <= weekEnd
}

function rowClass({ row }: { row: DevRequest }): string {
  return isOverdue(row) ? 'row-overdue' : ''
}

/** 预期日期不能早于今天（后端二次校验） */
function disabledDate(d: Date): boolean {
  return fmtDate(d) < today
}

/** 统一提交：date 为空字符串 = 取消排期 */
async function saveDates(ids: number[], date: string, okTip: string): Promise<void> {
  if (!ids.length) {
    ElMessage.warning('请先勾选需求')
    return
  }
  saving.value = true
  try {
    const res = await setScheduleDate(ids, date)
    if (res.updated > 0) {
      ElMessage.success(okTip + '（' + res.updated + ' 条）')
    } else {
      ElMessage.info('预计上线时间没有变化')
    }
    await load()
  } finally {
    saving.value = false
  }
}

/** 行内改日期 */
async function onRowDate(row: DevRequest, v: string | null): Promise<void> {
  const date = v ?? ''
  // 与当前值比，没变就不提交
  if (date === planCellValue(row)) return
  if (!date) {
    await ElMessageBox.confirm(
      '清空后这条需求会回到「可排期」候选里，之后可以重新安排。确定取消这条排期吗？',
      '取消排期',
      { confirmButtonText: '确定取消', cancelButtonText: '再想想', type: 'warning' },
    )
    await saveDates([row.id], '', '已取消排期')
    return
  }
  await saveDates([row.id], date, '预计上线时间已保存')
}

/**
 * 行内维护开发分支（开发工程师 / 管理员）。
 * 分支是平台自维护字段（PingCode Open API 没有分支字段），同步 PingCode 时会默认带出。
 */
async function onEditBranch(row: DevRequest): Promise<void> {
  const current = (row.branch ?? '').trim()
  let value = ''
  try {
    const res = await ElMessageBox.prompt('', current ? '修改开发分支' : '设置开发分支', {
      confirmButtonText: '保存',
      cancelButtonText: '取消',
      inputValue: current,
      inputPlaceholder: '如 fix108、release_20261103（留空=清除）',
      inputValidator: (v: string) => (v ?? '').trim().length <= 100 || '最多 100 个字',
    })
    value = (res.value ?? '').trim()
  } catch {
    return
  }
  if (value === current) return
  const res = await setDevRequestBranch(row.id, value)
  ElMessage.success(res?.branch ? '开发分支已保存' : '开发分支已清除')
  await load()
}

/** 正在「开发」的行（按钮 loading 用） */
const developingId = ref(0)
/** 排期池直接开发：确认后进入开发中心（与任务池「开发」同一接口） */
async function onDevelop(row: DevRequest): Promise<void> {
  await ElMessageBox.confirm(
    `确定开发需求「${row.title}」吗？确认后需求进入开发中心。`,
    '开发需求',
    { confirmButtonText: '开发', cancelButtonText: '取消', type: 'info' },
  )
  developingId.value = row.id
  try {
    await developDevRequest(row.id)
    ElMessage.success('已进入开发中心')
    await load()
  } finally {
    developingId.value = 0
  }
}

/** 列表「取消排期」 */
async function onClear(row: DevRequest): Promise<void> {
  await ElMessageBox.confirm(
    '确定取消「' + row.title + '」的排期吗？取消后它会重新出现在「添加排期」的候选里。',
    '取消排期',
    { confirmButtonText: '确定取消', cancelButtonText: '再想想', type: 'warning' },
  )
  await saveDates([row.id], '', '已取消排期')
}

/** 批量设置：勾选后统一写入同一天 */
async function onBatchSet(): Promise<void> {
  if (!selectedIds.value.length) {
    ElMessage.warning('请先勾选要排期的需求')
    return
  }
  if (!batchDate.value) {
    ElMessage.warning('请先选择预计上线时间')
    return
  }
  const batchText = batchDate.value
  await ElMessageBox.confirm(
    '把勾选的 ' + selectedIds.value.length + ' 条需求的预计上线时间统一设为 ' + batchText + '？',
    '批量设置上线时间',
    { confirmButtonText: '确定', cancelButtonText: '取消', type: 'info' },
  )
  await saveDates(selectedIds.value, batchDate.value, '预计上线时间已保存')
}

/* ==================== 添加排期（候选弹窗）==================== */

const addVisible = ref(false)
const candLoading = ref(false)
const candRows = ref<DevRequest[]>([])
const candTotal = ref(0)
const candPage = ref(1)
const candPageSize = ref(10)
const candSelection = ref<DevRequest[]>([])
const newDate = ref('')
const candFilters = reactive<{ keyword: string; priority: DevPriority | '' }>({
  keyword: '',
  priority: '',
})

async function loadCandidates(): Promise<void> {
  candLoading.value = true
  try {
    const params: Record<string, string | number> = {
      page: candPage.value,
      pageSize: candPageSize.value,
    }
    if (candFilters.keyword.trim()) params.keyword = candFilters.keyword.trim()
    if (candFilters.priority) params.priority = candFilters.priority
    const res = await fetchScheduleCandidates(params)
    candRows.value = res.items
    candTotal.value = res.total
  } finally {
    candLoading.value = false
  }
}

function openAdd(): void {
  addVisible.value = true
  candPage.value = 1
  candPageSize.value = 10
  candSelection.value = []
  newDate.value = ''
  candFilters.keyword = ''
  candFilters.priority = ''
  void loadCandidates()
}

function onCandSearch(): void {
  candPage.value = 1
  void loadCandidates()
}

function onCandPage(v: number): void {
  candPage.value = v
  void loadCandidates()
}

function onCandSelection(list: DevRequest[]): void {
  candSelection.value = list
}

async function onConfirmAdd(): Promise<void> {
  const ids = candSelection.value.map((r) => r.id)
  if (!ids.length) {
    ElMessage.warning('请先勾选要排期的需求')
    return
  }
  if (!newDate.value) {
    ElMessage.warning('请选择预计上线时间')
    return
  }
  await saveDates(ids, newDate.value, '已加入排期')
  addVisible.value = false
  page.value = 1
  await load()
}

/* ==================== 任务插入（跳过评审，直接进排期池）==================== */

const insertVisible = ref(false)
const insertSaving = ref(false)
const insertForm = reactive<{
  title: string
  moduleId: number | ''
  priority: DevPriority
  planReleaseDate: string
  description: string
}>({
  title: '',
  moduleId: '',
  priority: '紧急',
  planReleaseDate: today,
  description: '',
})

function openInsert(): void {
  insertForm.title = ''
  insertForm.moduleId = ''
  insertForm.priority = '紧急'
  insertForm.planReleaseDate = today
  insertForm.description = ''
  insertVisible.value = true
}

/** 插入后确保刚建的这条在当前筛选内（不然用户以为没成功） */
function focusOnDate(date: string): void {
  const r = upRange.value
  if (r && date >= r[0] && date <= r[1]) return
  const monthKey = date.slice(0, 7)
  upRange.value = [monthKey + '-01', lastDayOfMonth(monthKey)]
  quickRange.value = detectQuick(upRange.value)
}

async function onInsertSubmit(): Promise<void> {
  const title = insertForm.title.trim()
  const description = insertForm.description.trim()
  if (title.length < 4) {
    ElMessage.warning('任务标题至少 4 个字')
    return
  }
  if (insertForm.moduleId === '') {
    ElMessage.warning('请选择所属模块')
    return
  }
  if (!description) {
    ElMessage.warning('请填写任务说明（开发同学照着做）')
    return
  }
  const date = insertForm.planReleaseDate
  if (!date) {
    ElMessage.warning('请选择预计上线时间')
    return
  }
  insertSaving.value = true
  try {
    const res = await insertDevTask({
      title,
      description,
      moduleId: Number(insertForm.moduleId),
      priority: insertForm.priority,
      planReleaseDate: date,
    })
    insertVisible.value = false
    ElMessage.success('已插入排期池：' + res.reqNo)
    focusOnDate(date)
    page.value = 1
    await load()
  } finally {
    insertSaving.value = false
  }
}

const selectedCount = computed(() => selectedIds.value.length)

/** 本页 URL 状态键（挂载守卫与 watch 判断「干净地址」用；与 syncListQuery 写入的字段一致） */
const SCHEDULE_STATE_KEYS = [
  'keyword', 'priority', 'status', 'moduleId', 'planStart', 'planEnd', 'sortOrder', 'page', 'pageSize',
]

onMounted(() => {
  registerColumns()
  // 干净地址（首次进入/菜单点击）不 hydrate：走挂载默认（本月 + 正序）；
  // 带 from=list（详情返回）或带口径参数（浏览器返回/F5）才还原
  if (isFromList(route.query) || hasAnyQueryKey(route.query, SCHEDULE_STATE_KEYS)) {
    hydrateFromQuery(route.query)
  }
  void load()
})

watch(
  () => route.query,
  (q) => {
    // 本页 syncListQuery 自己 replace 的回声：状态已是最新，跳过避免重复加载
    if (isSelfSync(q)) {
      return
    }
    // 干净地址（侧边栏菜单重进本页）：回挂载默认（本月 + 正序），复用「清空筛选」逻辑
    if (!isFromList(q) && !hasAnyQueryKey(q, SCHEDULE_STATE_KEYS)) {
      onReset()
      return
    }
    hydrateFromQuery(q)
    void load()
  },
)
</script>


<template>
  <div class="page">
    <div class="scope-notice">
      <span aria-hidden="true">i</span>
      排期池：只从「评审通过」的需求里安排上线时间；已上线的需求不能排期、也不会出现在这里，同一条需求只会排一次。设置后需求会进入「任务池」，开发人员在那里领任务。
    </div>


    <!-- 筛选 -->
    <div class="moon-card moon-card--tight">
      <div class="filter-inline">
        <div class="filter-inline__item">
          <span class="filter-inline__label">优先级</span>
          <el-select v-model="filters.priority" placeholder="全部优先级" clearable style="width: 132px" @change="onSearch">
            <el-option v-for="p in DEV_PRIORITY_OPTIONS" :key="p" :label="p" :value="p" />
          </el-select>
        </div>
        <div class="filter-inline__item">
          <span class="filter-inline__label">模块</span>
          <el-select v-model="filters.moduleId" placeholder="全部模块" clearable style="width: 140px" @change="onSearch">
            <el-option v-for="it in dict.allOf('module')" :key="it.id" :label="it.name" :value="it.id" />
          </el-select>
        </div>
        <div class="filter-inline__item">
          <span class="filter-inline__label">状态</span>
          <el-select v-model="filters.status" placeholder="全部状态" clearable style="width: 132px" @change="onSearch">
            <!-- 本页的「需求池」状态都已在排期池定好上线时间 → 流程上属于任务池 -->
            <el-option label="任务池" value="需求池" />
            <el-option label="开发中心" value="开发中心" />
          </el-select>
        </div>
        <div class="filter-inline__item filter-inline__item--range">
          <span class="filter-inline__label">上线时间</span>
          <!-- 快捷区间（今天 / 本周 / 本月）+ 常显日期区间：默认本月，清空日期即不限时间 -->
          <el-radio-group :model-value="quickRange" @change="onQuickRangeChange">
            <el-radio-button value="today">今天</el-radio-button>
            <el-radio-button value="week">本周</el-radio-button>
            <el-radio-button value="month">本月</el-radio-button>
          </el-radio-group>
          <el-date-picker
            v-model="upRange"
            type="daterange"
            start-placeholder="开始日期"
            end-placeholder="结束日期"
            value-format="YYYY-MM-DD"
            unlink-panels
            class="range-picker"
            @change="onUpRangeChange"
          />
        </div>
        <div class="filter-inline__item">
          <span class="filter-inline__label">排序</span>
          <el-select v-model="sortOrder" style="width: 150px" @change="onSearch">
            <el-option label="上线时间近→远" value="ASC" />
            <el-option label="上线时间远→近" value="DESC" />
          </el-select>
        </div>
        <div class="filter-inline__item filter-inline__item--keyword">
          <el-input
            v-model="filters.keyword"
            placeholder="关键字（编号 / 标题 / 描述）"
            style="width: 220px"
            clearable
            @keyup.enter="onSearch"
            @change="onSearch"
          >
            <template #prefix><el-icon><Search /></el-icon></template>
          </el-input>
        </div>
        <div class="filter-inline__item filter-inline__actions">
          <el-button @click="onReset">重置</el-button>
          <el-button type="primary" @click="onSearch">查询</el-button>
        </div>
      </div>
    </div>

    <!-- 排期表 -->
    <div class="moon-card moon-card--tight">
      <div class="toolbar toolbar--actions-only">
        <div class="toolbar__actions">
          <el-button v-if="canSchedule" type="primary" @click="openAdd">添加排期</el-button>
          <el-button v-if="canSchedule" type="warning" plain @click="openInsert">任务插入</el-button>
          <el-date-picker
            v-model="batchDate"
            type="date"
            placeholder="批量设置上线时间"
            value-format="YYYY-MM-DD"
            :disabled-date="disabledDate"
            style="width: 176px"
          />
          <el-button :disabled="!selectedCount || !batchDate" :loading="saving" @click="onBatchSet">
            批量设置
          </el-button>
          <span v-if="selectedCount" class="select-hint">已选 {{ selectedCount }} 条</span>
          <ColumnConfig :config="colcfg" title="排期池" />
          <el-button @click="load">刷新</el-button>
        </div>
      </div>

      <!-- 与问题列表 / 需求列表同一套表格观感：带边框、斑马纹、列宽可拖、列可配置 -->
      <div class="moon-table">
        <el-table
          @header-dragend="colw.onDragend"
          border
          stripe
          v-loading="loading"
          :data="rows"
          row-key="id"
          :row-class-name="rowClass"
          @selection-change="onSelectionChange"
        >
          <el-table-column type="selection" width="40" />

          <template #empty>
            <EmptyIllustration
              :size="130"
              :text="hasFilter ? '当前筛选下没有排期' : '还没有排期'"
              :sub-text="
                hasFilter
                  ? '换个「上线时间」区间，或点「重置」清空筛选条件'
                  : '点左上角「添加排期」，从评审通过的需求里挑选并设定预计上线时间'
              "
            />
          </template>

          <!-- 列按「列配置」的顺序与显隐动态渲染；操作列固定在最右，不参与配置 -->
          <el-table-column
            v-for="c in scheduleColumns"
            :key="c.key"
            :prop="c.key"
            :label="c.label"
            v-bind="colw.bind(c.key, c.width !== undefined ? { width: c.width } : { minWidth: c.minWidth })"
            :align="c.align || 'left'"
          >
            <template #default="{ row }">
              <template v-if="c.key === 'reqNo'">
                <el-tooltip content="点击查看详情" placement="top" effect="light" :show-after="200">
                  <a class="cell-code cell-code--link cell-nowrap" @click="goDetail(row)">{{ row.reqNo }}</a>
                </el-tooltip>
              </template>

              <template v-else-if="c.key === 'title'">
                <el-tooltip :content="row.title" placement="top" effect="light" :show-after="200">
                  <span class="cell-ellipsis">{{ row.title }}</span>
                </el-tooltip>
              </template>

              <template v-else-if="c.key === 'moduleName'">
                <el-tooltip :content="row.moduleName || '—'" placement="top" effect="light" :show-after="200">
                  <span class="cell-nowrap">{{ row.moduleName || '—' }}</span>
                </el-tooltip>
              </template>

              <template v-else-if="c.key === 'priority'">
                <span :class="DEV_PRIORITY_CLASS[row.priority as DevPriority]">{{ row.priority }}</span>
              </template>

              <template v-else-if="c.key === 'status'">
                <span :class="DEV_FLOW_CLASS[devFlowStageOf(row)]">{{ devFlowStageOf(row) }}</span>
              </template>

              <!-- 预计上线时间：单元格内可直接改日期 -->
              <template v-else-if="c.key === 'planReleaseDate'">
                <div class="plan-cell">
                  <el-date-picker
                    :model-value="planCellValue(row)"
                    type="date"
                    placeholder="设置日期"
                    value-format="YYYY-MM-DD"
                    :disabled-date="disabledDate"
                    style="width: 140px"
                    @update:model-value="(v: string | null) => onRowDate(row, v)"
                  />
                  <el-tag v-if="isOverdue(row)" type="danger" size="small" effect="plain">逾期</el-tag>
                  <el-tag v-else-if="isThisWeek(row)" type="warning" size="small" effect="plain">本周</el-tag>
                </div>
              </template>

              <!-- 开发分支：点一下即可改（分支会作为标签同步到 PingCode） -->
              <template v-else-if="c.key === 'branch'">
                <el-tooltip
                  v-if="row.branch"
                  :content="canDevelop ? `点击修改（当前：${row.branch}）` : row.branch"
                  placement="top"
                  effect="light"
                  :show-after="200"
                >
                  <a
                    class="cell-code cell-code--link cell-nowrap"
                    :class="{ 'branch-readonly': !canDevelop }"
                    @click="canDevelop && onEditBranch(row)"
                  >{{ row.branch }}</a>
                </el-tooltip>
                <a v-else-if="canDevelop" class="branch-empty" @click="onEditBranch(row)">设置分支</a>
                <span v-else class="text-placeholder">—</span>
              </template>
            </template>
          </el-table-column>

          <el-table-column label="操作" width="124" fixed="right" align="center">
            <template #default="{ row }">
              <el-button
                v-if="canDevelop && row.status === '需求池'"
                link
                type="primary"
                :loading="developingId === row.id"
                @click="onDevelop(row)"
              >开发</el-button>
              <el-button v-if="canSchedule" link type="danger" @click="onClear(row)">取消排期</el-button>
            </template>
          </el-table-column>
        </el-table>
      </div>

      <div class="pager">
        <el-pagination
          background
          layout="total, sizes, prev, pager, next, jumper"
          :total="total"
          :current-page="page"
          :page-size="pageSize"
          :page-sizes="[10, 20, 50, 100]"
          @current-change="onPageChange"
          @size-change="onSizeChange"
        />
      </div>
    </div>

    <!-- 添加排期：候选 = 评审通过 + 未上线 + 未排期 -->
    <el-dialog v-model="addVisible" title="添加排期" width="960px" destroy-on-close>
      <div class="add-tip">
        只显示「评审通过、尚未上线、且还没有排期」的需求（同一条需求只能排一次）。
      </div>

      <div class="add-filter">
        <el-input
          v-model="candFilters.keyword"
          placeholder="搜索编号 / 标题"
          style="width: 240px"
          clearable
          @keyup.enter="onCandSearch"
          @change="onCandSearch"
        >
          <template #prefix><el-icon><Search /></el-icon></template>
        </el-input>
        <el-select
          v-model="candFilters.priority"
          placeholder="全部优先级"
          clearable
          style="width: 132px"
          @change="onCandSearch"
        >
          <el-option v-for="p in DEV_PRIORITY_OPTIONS" :key="p" :label="p" :value="p" />
        </el-select>
        <span class="add-filter__count">共 {{ candTotal }} 条可排期</span>
      </div>

      <el-table
        v-loading="candLoading"
        :data="candRows"
        height="320"
        row-key="id"
        @selection-change="onCandSelection"
      >
        <el-table-column type="selection" width="44" />
        <el-table-column label="需求编号" width="180" prop="reqNo" />
        <el-table-column label="需求标题" min-width="240" show-overflow-tooltip prop="title" />
        <el-table-column label="模块" width="120">
          <template #default="{ row }">{{ row.moduleName || '—' }}</template>
        </el-table-column>
        <el-table-column label="优先级" width="90" align="center">
          <template #default="{ row }">
            <span :class="DEV_PRIORITY_CLASS[row.priority as DevPriority]">{{ row.priority }}</span>
          </template>
        </el-table-column>
        <el-table-column label="状态" width="100" align="center">
          <template #default="{ row }">
            <span :class="DEV_FLOW_CLASS[devFlowStageOf(row)]">{{ devFlowStageOf(row) }}</span>
          </template>
        </el-table-column>
        <template #empty>
          <EmptyIllustration
            :size="110"
            text="没有可排期的需求"
            sub-text="评审通过且尚未上线的需求会出现在这里"
          />
        </template>
      </el-table>

      <div class="add-pager">
        <el-pagination
          small
          background
          layout="total, prev, pager, next"
          :total="candTotal"
          :current-page="candPage"
          :page-size="candPageSize"
          @current-change="onCandPage"
        />
      </div>

      <div class="add-date">
        <span class="add-date__label">预计上线时间</span>
        <el-date-picker
          v-model="newDate"
          type="date"
          placeholder="选择预计上线日期"
          value-format="YYYY-MM-DD"
          :disabled-date="disabledDate"
          style="width: 180px"
        />
        <span class="add-date__hint">
          已选 {{ candSelection.length }} 条，确定后统一写入同一天
        </span>
      </div>

      <template #footer>
        <el-button @click="addVisible = false">取消</el-button>
        <el-button type="primary" :loading="saving" @click="onConfirmAdd">确定排期</el-button>
      </template>
    </el-dialog>

    <!-- 任务插入：紧急任务跳过评审池排队，直接以「紧急」进排期池 / 任务池 -->
    <el-dialog v-model="insertVisible" title="任务插入" width="620px" destroy-on-close>
      <div class="add-tip">
        紧急插入：跳过评审池排队，直接进排期池（状态为「任务池」），优先级默认「紧急」；评审意见记「紧急插入任务（跳过评审）」，后续在任务池由开发认领。
      </div>
      <el-form label-width="96px" @submit.prevent>
        <el-form-item label="任务标题" required>
          <el-input
            v-model="insertForm.title"
            maxlength="200"
            show-word-limit
            placeholder="一句话说清要做什么，如：客户导出报表时页面卡死"
          />
        </el-form-item>
        <el-form-item label="所属模块" required>
          <el-select v-model="insertForm.moduleId" placeholder="请选择模块" style="width: 100%">
            <el-option v-for="it in dict.allOf('module')" :key="it.id" :label="it.name" :value="it.id" />
          </el-select>
        </el-form-item>
        <el-form-item label="优先级">
          <el-select v-model="insertForm.priority" style="width: 160px">
            <el-option v-for="p in DEV_PRIORITY_OPTIONS" :key="p" :label="p" :value="p" />
          </el-select>
        </el-form-item>
        <el-form-item label="预计上线" required>
          <el-date-picker
            v-model="insertForm.planReleaseDate"
            type="date"
            placeholder="预计上线时间"
            value-format="YYYY-MM-DD"
            :disabled-date="disabledDate"
            style="width: 100%"
          />
        </el-form-item>
        <el-form-item label="任务说明" required>
          <el-input
            v-model="insertForm.description"
            type="textarea"
            :rows="4"
            maxlength="2000"
            show-word-limit
            placeholder="背景 / 要改成什么样 / 怎么算完成（开发同学照着做）"
          />
        </el-form-item>
      </el-form>
      <template #footer>
        <el-button @click="insertVisible = false">取消</el-button>
        <el-button type="warning" :loading="insertSaving" @click="onInsertSubmit">插入任务</el-button>
      </template>
    </el-dialog>
  </div>
</template>


<style scoped>

/* 筛选行：与需求列表同一套写法 */
.filter-inline {
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  gap: 12px 20px;
}

.filter-inline__item {
  display: flex;
  align-items: center;
  gap: 8px;
}

.filter-inline__label {
  font-size: 13px;
  color: var(--color-text-secondary);
  white-space: nowrap;
}

.filter-inline__actions {
  margin-left: auto;
}

.select-hint {
  font-size: 12px;
  color: var(--color-text-secondary);
}

.cell-nowrap {
  white-space: nowrap;
}

.branch-empty {
  color: var(--color-text-secondary);
  font-size: 13px;
  border-bottom: 1px dashed currentColor;
  cursor: pointer;
}

.branch-empty:hover {
  color: var(--color-primary);
}

.branch-readonly {
  cursor: default;
}

.plan-cell {
  display: flex;
  align-items: center;
  justify-content: center;
  gap: 6px;
}

/* 日期选择器吃掉剩余宽度：要放得下 2026-11-04 十个字符 */
.plan-cell :deep(.el-date-editor) {
  flex: 1 1 auto;
  min-width: 0;
}

/* 逾期行：浅红底，一眼能扫到 */
:deep(.row-overdue) td {
  background: rgba(220, 84, 84, 0.06);
}

.pager {
  display: flex;
  justify-content: flex-end;
  margin-top: 12px;
}

/* 添加排期弹窗 */
.add-tip {
  margin-bottom: 12px;
  padding: 8px 12px;
  border-radius: var(--radius-control);
  background: var(--color-bg-sub);
  font-size: 13px;
  color: var(--color-text-secondary);
}

.add-filter {
  display: flex;
  align-items: center;
  gap: 12px;
  margin-bottom: 12px;
}

.add-filter__count {
  margin-left: auto;
  font-size: 13px;
  color: var(--color-text-secondary);
}

.add-pager {
  display: flex;
  justify-content: flex-end;
  margin-top: 8px;
}

.add-date {
  display: flex;
  align-items: center;
  gap: 10px;
  margin-top: 16px;
  padding-top: 14px;
  border-top: 1px dashed var(--color-border-soft);
}

.add-date__label {
  font-size: 13px;
  font-weight: 600;
  color: var(--color-text-primary);
}

.add-date__hint {
  font-size: 12px;
  color: var(--color-text-secondary);
}

/* 上线时间筛选：日期区间收窄到 260px，与分段按钮同高（36px 由主题统一）。
   el-date-picker 的 class 不会带上本组件的 scoped 标记，所以要用 :deep 才生效。 */
.filter-inline__item--range :deep(.range-picker) {
  flex: 0 0 auto;
  width: 260px;
}
</style>
