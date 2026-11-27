<script setup lang="ts">
/**
 * 需求列表页（按环节复用，样式与写法对齐问题列表页）。
 * stage 由路由 props 注入则按环节过滤；mine=true 时只看自己提交的。
 * - 顶部筛选：可折叠筛选面板（优先级 / 模块 / 状态 / 关键字）
 * - 列宽拖动记忆（colw）+ 列配置（colcfg，显隐与顺序），与问题列表一致
 * - 需求池默认按优先级排序（紧急 > 高 > 中 > 低，同级按提交先后）
 * - 任务池（需求池里已在排期池排过期的那部分）默认按预计上线时间正序（先到期先做）
 * - 评审池默认「先来先审」：按提交时间正序（先进池子的排最前），需要时可点表头改排序
 * - 需求池支持导出 Excel：导出列跟随当前展示的列（列配置的显隐与顺序），范围跟随当前筛选
 * - 行内操作按角色与状态动态渲染（文字按钮），操作列固定在最右
 */
import { computed, nextTick, onMounted, reactive, ref, watch } from 'vue'
import { useRoute, useRouter } from 'vue-router'
import { ElMessage, ElMessageBox } from 'element-plus'
import * as XLSX from 'xlsx'
import { useDictStore } from '@/stores/dict'
import { useAuthStore } from '@/stores/auth'
import { battlePublishDevRequest, devDoneDevRequest, drawTaskDevRequest, developDevRequest, fetchDevBranches, fetchDevRequests, fetchPingcodeOptions, setDevRequestAssignee, setDevRequestBranch, setDevRequestPriority, setScheduleDate } from '@/api/devreq'
import type { DrawTaskResult, PingcodeOption } from '@/api/devreq'
import { exportPoolLog, exportReleasedLog } from '@/api/log'
import {
  DEV_FLOW_CLASS,
  DEV_PRIORITY_CLASS,
  DEV_PRIORITY_OPTIONS,
  DEV_STATUS_OPTIONS,
  devFlowStageOf,
} from '@/constants/devreq'
import { canDevReq, canReviewReq, canScheduleReq, isAdmin, ROLE_PM, ROLE_SALES } from '@/constants/user'
import DevRequestActions from '@/components/DevRequestActions.vue'
import DevDrawDialog from '@/components/DevDrawDialog.vue'
import PingcodeSyncDialog from '@/components/PingcodeSyncDialog.vue'
import EmptyIllustration from '@/components/illustrations/EmptyIllustration.vue'
import ColumnConfig from '@/components/ColumnConfig.vue'
import { fileStamp, fmtDate, fmtDateTime } from '@/utils/format'
import { hasAnyQueryKey, isFromList, queryNumber, queryString, type RouteQuery } from '@/utils/listQuery'
import { useColumnWidths } from '@/composables/useColumnWidths'
import { useColumnConfig } from '@/composables/useColumnConfig'
import { useListQuerySync } from '@/composables/useListQuerySync'
import type { DevPriority, DevQuery, DevRequest, DevStatus } from '@/types'

/**
 * stage   —— 环节（评审池/需求池/开发中心）
 * mine    —— 我的需求
 * released—— 发布上线记录
 * scheduled —— 任务池：需求池里「已排期（在排期池设置过预计上线时间）」的那部分（开发人员在此领任务）
 */
const props = defineProps<{
  stage?: DevStatus
  mine?: boolean
  released?: boolean
  scheduled?: boolean
}>()

const auth = useAuthStore()

/**
 * 「我的需求」页的可见范围切换（管理员 + 销售员展示，记忆选择）：
 * all = 查看全部（默认），mine = 只看我的。
 * - 管理员：全部 = 全公司所有人的需求；
 * - 销售员：全部 = 所有销售员提交的需求（后端 scope 限定），他人的只读，只能改自己的。
 */
const ADMIN_VIEW_KEY = 'command_dev_reqs_admin_view'
const adminView = ref<'all' | 'mine'>(
  localStorage.getItem(ADMIN_VIEW_KEY) === 'mine' ? 'mine' : 'all',
)
/** 「我的需求」页显示范围切换：管理员看全公司，销售员看所有销售员提的（防重复提交） */
const showScopeSwitch = computed(
  () => props.mine === true && (auth.isAdmin || auth.hasRole([ROLE_SALES])),
)
/** 是否按「只看我的」过滤：管理员切到「只看我的」时为真，其余情况沿用路由的 mine 参数 */
const scopeMine = computed(() =>
  showScopeSwitch.value ? adminView.value === 'mine' : props.mine === true,
)

function onAdminViewChange(): void {
  localStorage.setItem(ADMIN_VIEW_KEY, adminView.value)
  page.value = 1
  void load()
}

/**
 * 本列表页的存储标识（列宽记忆 / 列配置共用）。
 * 本组件被 7 个环节页复用（我的需求/评审池/需求池/任务池/开发中心/验收中心/发布上线记录）：
 * 路由侧已给各页独立的组件实例（router-view 按 route.name 加 key），
 * 这里只需在实例创建时按当前页取一个固定标识，页与页之间互不影响。
 */
const tableId = (() => {
  if (props.released) return 'dev-released'
  if (props.mine) return 'dev-mine'
  // 任务池与需求池共用 stage='需求池'，但列宽/列配置要各自独立记忆
  if (props.scheduled) return 'dev-task'
  switch (props.stage) {
    case '评审池':
      return 'dev-review'
    case '需求池':
      return 'dev-pool'
    case '开发中心':
      return 'dev-battle'
    case '验收中心':
      return 'dev-accept'
    default:
      return 'dev-all'
  }
})()

/** 表格列宽记忆（按「用户 + 页面」隔离，拖动后自动记住） */
const colw = useColumnWidths(tableId)

/** 列配置（按「用户 + 页面」隔离）：控制列的显隐与顺序 */
const colcfg = useColumnConfig(tableId)

/**
 * 列定义表：key → 渲染属性。
 * 列宽记忆直接以列 key 为键（与 useColumnWidths 的列 prop 一一对应）。
 */
interface DevColDef {
  label: string
  width?: number
  minWidth?: number
  align?: 'left' | 'center' | 'right'
  sortable?: boolean
  overflow?: boolean
}

const DEV_COL_DEFS: Record<string, DevColDef> = {
  reqNo: { label: '需求编号', width: 200 },
  title: { label: '需求标题', minWidth: 180 },
  pingcodeTask: { label: 'PingCode', width: 110 },
  assigneeName: { label: '负责人', width: 100 },
  branch: { label: '开发分支', width: 130 },
  moduleName: { label: '模块', width: 80 },
  priority: { label: '优先级', width: 78, align: 'center', sortable: true },
  status: { label: '状态', width: 100, align: 'center' },
  submitterName: { label: '提交人', width: 96 },
  submitterDepartmentName: { label: '提交部门', width: 116 },
  createdAt: { label: '提交时间', width: 168, sortable: true, align: 'center' },
  planReleaseDate: { label: '预计上线时间', width: 130, sortable: true, align: 'center' },
  releasedAt: { label: '上线时间', width: 150, sortable: true, align: 'center' },
}

const dict = useDictStore()
const router = useRouter()
const route = useRoute()

/** URL 即状态：把筛选/页码同步进本页地址，浏览器「返回」落回带状态的地址 */
const { syncListQuery, isSelfSync } = useListQuerySync()

const loading = ref(false)
const items = ref<DevRequest[]>([])
const total = ref(0)
const page = ref(1)
const pageSize = ref(10)
const showStatusColumn = computed(() => !props.stage)
/** 开发中心页：展示 PingCode 列与「领取任务」/批量开发完成（其余页面不展示） */
const isBattleStage = computed(() => props.stage === '开发中心')
/** 验收中心页：展示负责人/分支列与批量上线 */
const isAcceptStage = computed(() => props.stage === '验收中心')
/** 需求池页：只等排期的需求（不再提供「开发」） */
const isPoolStage = computed(() => props.stage === '需求池' && props.scheduled !== true)
/** 任务池页：已在排期池排期的需求，管理员在这里指定开发；开发人员到开发中心抽奖领取 */
const isTaskPool = computed(() => props.scheduled === true)
/** 批量勾选适用于任务池（管理员）/开发中心/验收中心，且需具备对应权限 */
const canBatchDevelop = computed(() => isAdmin(auth.roles))
/** 选择列可选状态：任务池页=需求池状态（已排期），开发中心/验收中心页=对应状态 */
function isSelectable(r: DevRequest): boolean {
  if (isTaskPool.value) {
    return r.status === '需求池'
  }
  return r.status === props.stage
}
/** 发布上线记录页：展示上线时间列 + 时间筛选；操作列仅给管理员（撤回：发布上线 → 验收中心） */
const isReleasedStage = computed(() => props.released === true)
/** 发布上线页的撤回按钮：仅管理员（与后端 devreqs/withdraw 的权限一致） */
const canWithdrawReleased = computed(() => auth.isAdmin)
/** 可安排排期（产品经理 / 管理员）：需求池行内「加入排期」按钮的显隐条件 */
const canSchedule = computed(() => canScheduleReq(auth.user?.roles))

/**
 * 按「列配置」的顺序与显隐生成实际渲染的列。
 * 条件列：状态列只在「我的需求」等未按环节过滤的页面展示；
 * PingCode 列在「开发中心」与「发布上线」展示；上线时间列仅在「发布上线」记录页展示。
 */
const devColumns = computed(() =>
  colcfg
    .ordered()
    .filter((c) => {
      if (!c.visible || !DEV_COL_DEFS[c.key]) {
        return false
      }
      if (c.key === 'status' && !showStatusColumn.value) {
        return false
      }
      // PingCode 同步列：开发中心 + 发布上线记录页展示
      if (c.key === 'pingcodeTask' && !isBattleStage.value && !isReleasedStage.value) {
        return false
      }
      // 负责人列：开发中心 + 发布上线记录页展示
      if (c.key === 'assigneeName' && !isBattleStage.value && !isReleasedStage.value) {
        return false
      }
      // 开发分支列：开发中心 + 发布上线记录页展示
      if (c.key === 'branch' && !isBattleStage.value && !isReleasedStage.value) {
        return false
      }
      if (c.key === 'releasedAt' && !isReleasedStage.value) {
        return false
      }
      // 预计上线时间列：任务池（领任务时按到期先后挑）
      if (c.key === 'planReleaseDate' && !isTaskPool.value) {
        return false
      }
      // 任务池：提交人与提交部门信息重复，且列多会横向溢出把「预计上线时间」挤到操作列下面
      if (c.key === 'submitterDepartmentName' && isTaskPool.value) {
        return false
      }
      return true
    })
    .map((c) => ({ key: c.key, ...DEV_COL_DEFS[c.key] })),
)

const stageLabel = computed(() => {
  if (showScopeSwitch.value && adminView.value === 'all') {
    return '全部需求'
  }
  if (isTaskPool.value) {
    return '任务池'
  }
  return props.mine ? '我的需求' : (props.stage ?? '全部需求')
})
const stageDesc = computed(() => {
  if (showScopeSwitch.value && adminView.value === 'all') {
    return auth.isAdmin
      ? '管理员视角：全公司所有人的需求与最新进度（可切换为「只看我的」）。'
      : '全部销售员提交的需求与最新进度（可查看别人提过的需求，避免重复提交；他人的只能看，修改/删除仍限本人）。'
  }
  // 任务池与需求池共用 stage='需求池'，说明文案不同，故先于 switch 判断
  if (isTaskPool.value) {
    return '已在「排期池」排好上线时间的需求（按预计上线时间先后排序）；管理员在这里指定开发，开发工程师请到「开发中心」点「领取任务」抽奖领取。'
  }
  switch (props.stage) {
    case '评审池':
      return '所有新需求在此排队等待评审：按提交先后排列（先来先审），通过即进入需求池，待定暂留本池（可再改判）；驳回后如属误驳，管理员可撤回，需求回到本池重新评审。'
    case '需求池':
      return '评审通过的需求在此集结（按优先级排序），等待产品经理在「排期池」安排上线时间；已排期的需求会移到「任务池」。'
    case '开发中心':
      return '点「领取任务」由系统抽奖分配（优先级高的先派完才轮到下一层，不能挑任务）；开发完成后点「开发完成」送入验收中心。'
    case '验收中心':
      return '开发完成的任务在此等待验收；验收通过点「上线」即正式发布（开发工程师或管理员，可批量）。'
    case '发布上线':
      return props.released
        ? '已发布上线的需求记录（按上线时间倒序）：支持按上线时间筛选。'
        : '已发布上线的需求。'
    default:
      return '您提交的全部需求与最新进度。'
  }
})

const filters = reactive({
  keyword: '',
  priority: '' as DevPriority | '',
  /** 任务池是派生环节（需求池 + 已排期），筛选时映射为 status=需求池 & planState=scheduled */
  status: '' as DevStatus | '任务池' | '',
  moduleId: undefined as number | undefined,
  /** 负责人筛选（PingCode 成员 id） */
  assigneeId: '' as string,
  /** 提交人筛选（姓名/账号）：我的需求页管理员查看全部时可用 */
  submitter: '',
  /** 开发分支筛选（开发中心/发布上线记录页） */
  branch: '',
  /** 上线时间范围（发布上线记录页） */
  releasedStart: '',
  releasedEnd: '',
})

/** PingCode 项目成员（用于「负责人」筛选下拉；开发中心/发布上线记录页） */
const assigneeOptions = ref<PingcodeOption[]>([])
/**
 * 是否展示「提交人」筛选：我的需求页在「查看全部」口径下可用。
 * 「只看我的」时提交人必然是自己，筛选无意义，直接隐藏。
 */
const showSubmitter = computed(() => props.mine === true && !scopeMine.value)
/** 当前页是否展示「负责人」筛选与列：开发中心 + 验收中心 + 发布上线记录页 */
const showAssignee = computed(() => isBattleStage.value || isAcceptStage.value || isReleasedStage.value)
async function loadAssigneeOptions(): Promise<void> {
  if (assigneeOptions.value.length) return
  try {
    const res = await fetchPingcodeOptions()
    assigneeOptions.value = res.members
  } catch {
    assigneeOptions.value = []
  }
}

/**
 * 开发中心：行内指定负责人（产品经理 / 管理员，与后端 qly_can_schedule_req 一致）。
 * 负责人是 PingCode 项目成员，选中即写 assignee_id + assignee_name，「我的任务」按姓名匹配。
 */
const canEditAssignee = computed(() => isBattleStage.value && canSchedule.value)
const assigneeDialogVisible = ref(false)
const assigneeSaving = ref(false)
const assigneeRow = ref<DevRequest | null>(null)
const assigneeValue = ref('')
/** 当前负责人不在 PingCode 成员列表里时的兜底选项（如认领时写入的平台用户姓名） */
const assigneeExtra = ref<{ name: string } | null>(null)

async function openAssignee(row: DevRequest): Promise<void> {
  assigneeRow.value = row
  assigneeValue.value = row.assigneeId ?? ''
  assigneeExtra.value = null
  assigneeDialogVisible.value = true
  await loadAssigneeOptions()
  const name = (row.assigneeName ?? '').trim()
  if (name === '') return
  // 认领时只写了姓名（没有 PingCode 成员 id）→ 用同名成员补上 id，避免弹窗空着、误保存把负责人清掉
  const hit = assigneeOptions.value.find((m) => m.name === name)
  if (hit) {
    assigneeValue.value = hit.id
  } else {
    assigneeExtra.value = { name }
    assigneeValue.value = 'local:' + name
  }
}

async function onAssigneeSubmit(): Promise<void> {
  const row = assigneeRow.value
  if (!row) return
  const v = assigneeValue.value || ''
  // 负责人必填：不允许清空（清空会让任务从「我的任务」口径里消失，无人认领）
  if (v === '') {
    ElMessage.warning('负责人不能为空，请选择一个负责人')
    return
  }
  let memberId = ''
  let memberName = ''
  if (v.startsWith('local:')) {
    memberName = v.slice(6)
  } else {
    const hit = assigneeOptions.value.find((m) => m.id === v)
    if (!hit) {
      ElMessage.warning('请选择负责人')
      return
    }
    memberId = hit.id
    memberName = hit.name
  }
  if ((row.assigneeName ?? '') === memberName && (row.assigneeId ?? '') === memberId) {
    assigneeDialogVisible.value = false
    return
  }
  assigneeSaving.value = true
  try {
    await setDevRequestAssignee(row.id, memberId, memberName)
    ElMessage.success('负责人已改为 ' + memberName)
    assigneeDialogVisible.value = false
    await load()
  } catch {
    /* 错误提示由 http 拦截器统一弹出 */
  } finally {
    assigneeSaving.value = false
  }
}

/** 当前页是否展示「开发分支」筛选与列：开发中心 + 验收中心 + 发布上线记录页 */
const showBranch = computed(() => isBattleStage.value || isAcceptStage.value || isReleasedStage.value)
/** 可维护开发分支的角色：开发工程师 / 管理员（与后端 qly_can_develop_req 一致） */
const canEditBranch = computed(() => canDevReq(auth.roles))
/** 开发分支选项（筛选下拉：库里已有分支去重） */
const branchOptions = ref<Array<{ name: string; count: number }>>([])
let branchOptionsLoaded = false
async function loadBranchOptions(): Promise<void> {
  if (branchOptionsLoaded) return
  try {
    branchOptions.value = await fetchDevBranches()
    branchOptionsLoaded = true
  } catch {
    branchOptions.value = []
  }
}

/**
 * 行内维护开发分支（开发工程师 / 管理员）。
 * PingCode Open API 没有分支字段，分支由平台维护在需求上，同步时同挂为 PingCode 标签。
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
  try {
    await setDevRequestBranch(row.id, value)
  } catch {
    return
  }
  ElMessage.success(value ? '开发分支已保存' : '开发分支已清除')
  branchOptionsLoaded = false
  void loadBranchOptions()
  await load()
}


/** 任务池可批量「开发」的勾选行 */
const developableSelected = computed(() => selectedRows.value.filter((r) => r.status === '需求池'))

/** 批量开发（任务池）：勾选后逐条「开发」（进入开发中心，仅管理员） */
const batchDevelopBusy = ref(false)
async function onBatchDevelop(): Promise<void> {
  const ids = developableSelected.value.map((r) => r.id)
  if (!ids.length) {
    ElMessage.warning('请先勾选要开发的需求（仅任务池）')
    return
  }
  await ElMessageBox.confirm(
    `确定将勾选的 ${ids.length} 条需求指定给开发吗？确认后它们将进入开发中心。`,
    '批量指定开发',
    { confirmButtonText: '确定', cancelButtonText: '取消', type: 'info' },
  )
  batchDevelopBusy.value = true
  try {
    let ok = 0
    let fail = 0
    for (const id of ids) {
      try {
        await developDevRequest(id)
        ok += 1
      } catch {
        fail += 1
      }
    }
    ElMessage.success(`已进入开发中心 ${ok} 条${fail > 0 ? `，${fail} 条失败` : ''}`)
    selectedRows.value = []
    await load()
  } finally {
    batchDevelopBusy.value = false
  }
}

/** 批量开发完成（开发中心）：勾选后送入验收中心 */
const batchDevDoneBusy = ref(false)
async function onBatchDevDone(): Promise<void> {
  const ids = selectedRows.value.filter((r) => r.status === '开发中心').map((r) => r.id)
  if (!ids.length) {
    ElMessage.warning('请先勾选要提交验收的需求（仅开发中心状态）')
    return
  }
  await ElMessageBox.confirm(
    `确定将勾选的 ${ids.length} 条需求提交开发完成吗？确认后进入「验收中心」。`,
    '批量开发完成',
    { confirmButtonText: '确定完成', cancelButtonText: '取消', type: 'info' },
  )
  batchDevDoneBusy.value = true
  try {
    const res = await devDoneDevRequest(ids)
    ElMessage.success(`已提交验收 ${res.affected} 条${res.skipped > 0 ? `，${res.skipped} 条已跳过` : ''}`)
    selectedRows.value = []
    await load()
  } finally {
    batchDevDoneBusy.value = false
  }
}

/** 批量上线（验收中心）：勾选后一次性发布上线（终态「发布上线」） */
const selectedRows = ref<DevRequest[]>([])
const batchBusy = ref(false)
function onSelectionChange(rows: DevRequest[]): void {
  selectedRows.value = rows
}
/** 只有「验收中心」状态的行参与批量上线（选择列已限制在本页，这里再兜底） */
const publishableSelected = computed(() => selectedRows.value.filter((r) => r.status === '验收中心'))
async function onBatchPublish(): Promise<void> {
  const ids = publishableSelected.value.map((r) => r.id)
  if (!ids.length) {
    ElMessage.warning('请先勾选要发布的需求（仅验收中心状态）')
    return
  }
  await ElMessageBox.confirm(
    `确定将勾选的 ${ids.length} 条需求发布上线吗？发布后立即生效（记录上线时间），管理员可撤回。`,
    '批量发布上线',
    { confirmButtonText: '确定上线', cancelButtonText: '取消', type: 'warning' },
  )
  batchBusy.value = true
  try {
    const res = await battlePublishDevRequest(ids)
    ElMessage.success(`已上线 ${res.affected} 条${res.skipped > 0 ? `，${res.skipped} 条已跳过` : ''}`)
    selectedRows.value = []
    await load()
  } finally {
    batchBusy.value = false
  }
}

/** 批量同步任务到 PingCode（开发中心）：弹窗填写关键字段后一次同步；已同步的自动跳过 */
const syncBusy = ref(false)
const syncDialogVisible = ref(false)
/** 可同步的行：开发中心且尚未同步（开发完成送验后不能再同步） */
const syncableSelected = computed(() =>
  selectedRows.value.filter((r) => r.status === '开发中心' && !r.pingcodeTaskId && !r.devDoneAt),
)
/** 可批量开发完成的行：开发中心状态 */
const devDoneSelected = computed(() => selectedRows.value.filter((r) => r.status === '开发中心'))

/* —— 领取任务（抽奖）：先调接口确定结果，成功后开红包动画 —— */
const drawing = ref(false)
const drawVisible = ref(false)
const drawResult = ref<DrawTaskResult | null>(null)
const drawDialogRef = ref<InstanceType<typeof DevDrawDialog> | null>(null)

/** 抽奖核心：调接口 → 换结果 → 开弹窗播动画（按钮点击与「再抽一个」共用） */
async function drawOnce(): Promise<void> {
  drawResult.value = await drawTaskDevRequest()
  drawVisible.value = true
  await nextTick()
  drawDialogRef.value?.start()
}

async function onDrawTask(): Promise<void> {
  drawing.value = true
  try {
    // 1) 服务端先确定结果（优先级层先派完再轮下一层、层内随机）；无任务直接报错不开动画
    await drawOnce()
  } catch {
    /* 错误提示由请求层统一弹出（如「任务池当前没有可领取的任务」） */
  } finally {
    drawing.value = false
  }
}

/** 结果卡「再抽一个」：重新抽奖并重播动画；无任务时请求层报错，弹窗停在当前结果卡 */
async function onDrawAgain(): Promise<void> {
  try {
    await drawOnce()
    // 领取已生效 → 静默刷新列表数据（不关弹窗，让用户继续抽或关闭）
    void load()
  } catch {
    /* 抽不到新任务：提示已由请求层弹出，弹窗保持当前结果卡 */
  }
}

/** 结果卡「关闭」：领取已生效，刷新列表 */
function onDrawClose(): void {
  void load()
}
function onBatchSync(): void {
  const ids = syncableSelected.value.map((r) => r.id)
  if (!ids.length) {
    ElMessage.warning('请先勾选要同步的需求（仅开发中心且未同步的）')
    return
  }
  if (syncBusy.value) return
  syncDialogVisible.value = true
}

/**
 * 批量同步时的默认「开发分支」：勾选的需求分支一致（且非空）就带出，
 * 这样在列表里设置好的分支同步时不会丢、也不用重填。
 */
const syncDefaultBranch = computed(() => {
  const list = syncableSelected.value
  if (!list.length) return ''
  const first = (list[0].branch ?? '').trim()
  if (!first) return ''
  return list.every((r) => (r.branch ?? '').trim() === first) ? first : ''
})

/** 勾选的需求里是否同时存在不同的开发分支（弹窗据此提示「留空则各自保持原分支」） */
const syncBranchMixed = computed(() => {
  const set = new Set(syncableSelected.value.map((r) => (r.branch ?? '').trim()))
  return set.size > 1
})

function onSyncDone(): void {
  selectedRows.value = []
  void load()
}

/**
 * 开发中心快捷筛选：我的任务 / 全部任务。
 * 默认「我的任务」（负责人 = 当前登录用户）；选择会记忆，下次进来沿用。
 * 同一页还有「负责人」下拉（PingCode 成员），两者互斥：
 * 选「我的任务」时以当前登录用户为准，手选具体负责人时自动切到「全部任务」。
 */
const BATTLE_SCOPE_KEY = 'command_dev_battle_scope'
const battleScope = ref<'mine' | 'all'>(
  localStorage.getItem(BATTLE_SCOPE_KEY) === 'all' ? 'all' : 'mine',
)
/** 仅开发中心/验收中心页展示该快捷筛选（我的任务 = 负责人是自己） */
const showBattleScope = computed(() => isBattleStage.value || isAcceptStage.value)
function onBattleScopeChange(): void {
  localStorage.setItem(BATTLE_SCOPE_KEY, battleScope.value)
  // 切到「我的任务」时清掉手选的负责人，避免两个条件叠加出空结果
  if (battleScope.value === 'mine') {
    filters.assigneeId = ''
  }
  page.value = 1
  void load()
}
/** 手选负责人时自动切回「全部任务」（否则两个条件会互相抵消） */
function onAssigneeChange(): void {
  if (filters.assigneeId && battleScope.value === 'mine') {
    battleScope.value = 'all'
    localStorage.setItem(BATTLE_SCOPE_KEY, 'all')
  }
  page.value = 1
  void load()
}

/** 开发中心快捷筛选下的空数据文案：区分「我的任务」与「全部任务」 */
const emptyText = computed(() => {
  if (showBattleScope.value && battleScope.value === 'mine') {
    return '我的任务暂无数据'
  }
  if (isTaskPool.value) {
    return '任务池暂无数据'
  }
  return '暂无需求数据'
})
const emptySubText = computed(() => {
  if (showBattleScope.value && battleScope.value === 'mine') {
    return '可切换到「全部任务」查看全部开发任务'
  }
  if (isTaskPool.value) {
    return '需求在「排期池」设置预计上线时间后，就会出现在任务池里'
  }
  if (isPoolStage.value) {
    return '评审通过的需求会先进入需求池，排期后移到任务池'
  }
  return '可以调整筛选条件，或先去提交一条需求'
})

/** 筛选区折叠（记忆用户选择，与问题列表一致） */
const FILTER_COLLAPSE_KEY = 'command_dev_reqs_filter_collapsed'
const filterCollapsed = ref(localStorage.getItem(FILTER_COLLAPSE_KEY) === '1')
function toggleFilter(): void {
  filterCollapsed.value = !filterCollapsed.value
  localStorage.setItem(FILTER_COLLAPSE_KEY, filterCollapsed.value ? '1' : '0')
}

/** 隐藏待定开关（我的需求 / 评审池；记忆用户选择，默认开启=隐藏） */
const HIDE_PENDING_KEY = 'command_dev_reqs_hide_pending'
const hidePending = ref(localStorage.getItem(HIDE_PENDING_KEY) !== '0')
/** 开关适用的页面：我的需求 + 评审池（评审池待办以未评审的为主，待定默认收起） */
const showHidePending = computed(() => props.mine === true || props.stage === '评审池')
function onToggleHidePending(): void {
  localStorage.setItem(HIDE_PENDING_KEY, hidePending.value ? '1' : '0')
  page.value = 1
  void load()
}

/** 已选筛选条件数量（折叠时提示用） */
const activeFilterCount = computed(() => {
  let n = 0
  if (filters.priority) n += 1
  if (filters.status) n += 1
  if (filters.moduleId) n += 1
  if (filters.assigneeId) n += 1
  if (filters.releasedStart || filters.releasedEnd) n += 1
  if (filters.keyword) n += 1
  if (showSubmitter.value && filters.submitter.trim()) n += 1
  return n
})

/**
 * 默认排序：
 *   发布上线记录 → 上线时间倒序；任务池 → 预计上线时间正序（先到期先做）；
 *   需求池 → 优先级；其余 → 提交时间倒序。
 * 提取成函数：「干净地址」重置（侧边栏菜单重进）时也回到这里。
 */
function defaultSortField(): 'createdAt' | 'priority' | 'releasedAt' | 'planReleaseDate' {
  if (props.released) return 'releasedAt'
  if (props.scheduled) return 'planReleaseDate'
  if (props.stage === '需求池') return 'priority'
  return 'createdAt'
}

/** 评审池是待办队列 → 默认正序（先来先审）；任务池按预计上线时间正序；其它页默认最新在前 */
function defaultSortOrder(): 'ASC' | 'DESC' {
  return props.stage === '评审池' || props.scheduled ? 'ASC' : 'DESC'
}

const sortField = ref<'createdAt' | 'priority' | 'releasedAt' | 'planReleaseDate'>(defaultSortField())
const sortOrder = ref<'ASC' | 'DESC'>(defaultSortOrder())

/** 列表查询参数（列表加载与导出共用，保证导出范围与当前筛选一致） */
function buildQuery(): DevQuery {
  return {
    status: props.stage ?? (filters.status === '任务池' ? '需求池' : filters.status || undefined),
    // 任务池/需求池按「是否已排期」拆分（同一批需求，两处不重复）；筛选选「任务池」时也按已排期过滤
    planState: isTaskPool.value
      ? 'scheduled'
      : isPoolStage.value
        ? 'unscheduled'
        : filters.status === '任务池'
          ? 'scheduled'
          : undefined,
    mine: scopeMine.value ? '1' : undefined,
    hidePending: showHidePending.value && hidePending.value ? '1' : undefined,
    keyword: filters.keyword.trim() || undefined,
    submitter: showSubmitter.value ? filters.submitter.trim() || undefined : undefined,
    priority: filters.priority || undefined,
    moduleId: filters.moduleId,
    assigneeId: showAssignee.value ? filters.assigneeId || undefined : undefined,
    branch: showBranch.value ? filters.branch || undefined : undefined,
    assigneeSelf: showBattleScope.value && battleScope.value === 'mine' ? '1' : undefined,
    releasedStart: isReleasedStage.value ? filters.releasedStart || undefined : undefined,
    releasedEnd: isReleasedStage.value ? filters.releasedEnd || undefined : undefined,
    sortField: sortField.value,
    sortOrder: sortOrder.value,
  }
}

async function load(): Promise<void> {
  loading.value = true
  try {
    const built = buildQuery()
    const res = await fetchDevRequests({ ...built, page: page.value, pageSize: pageSize.value })
    items.value = res.items
    total.value = res.total
    // 口径同步进本页 URL（第 1 页不写 page，保持地址干净）；
    // 浏览器「返回」/F5 都落在这个地址上，挂载时 hydrate 即原样还原
    syncListQuery({ ...built, page: page.value > 1 ? page.value : undefined, pageSize: pageSize.value })
  } catch {
    items.value = []
    total.value = 0
  } finally {
    loading.value = false
  }
}

/**
 * 导出 Excel（发布上线记录页）：按当前筛选导出全部记录（不只当前页），
 * 导出动作写操作日志（与问题列表导出同模式）。
 */
const exporting = ref(false)
async function onExport(): Promise<void> {
  if (!items.value.length && total.value === 0) {
    ElMessage.warning('当前筛选没有可导出的数据')
    return
  }
  exporting.value = true
  try {
    // 循环拉取全部页（每页 200，上限保护 50 页 = 1 万条）
    const all: DevRequest[] = []
    let p = 1
    for (; p <= 50; p += 1) {
      const res = await fetchDevRequests({ ...buildQuery(), page: p, pageSize: 200 })
      all.push(...res.items)
      if (all.length >= res.total || res.items.length === 0) {
        break
      }
    }
    const rows = all.map((r) => ({
      需求编号: r.reqNo,
      需求标题: r.title,
      模块: r.moduleName || '—',
      优先级: r.priority,
      负责人: r.assigneeName || '—',
      提交人: r.submitterName,
      提交部门: r.submitterDepartmentName || '未分配部门',
      提交时间: fmtDateTime(r.createdAt),
      上线时间: fmtDateTime(r.releasedAt),
      发布人: r.releasedBy || '—',
    }))
    if (!rows.length) {
      ElMessage.warning('当前筛选没有可导出的数据')
      return
    }
    const sheet = XLSX.utils.json_to_sheet(rows)
    sheet['!cols'] = [
      { wch: 20 }, { wch: 28 }, { wch: 10 }, { wch: 8 }, { wch: 10 }, { wch: 10 },
      { wch: 14 }, { wch: 18 }, { wch: 18 }, { wch: 10 },
    ]
    const book = XLSX.utils.book_new()
    XLSX.utils.book_append_sheet(book, sheet, '发布上线记录')
    XLSX.writeFile(book, `发布上线记录_${fileStamp()}.xlsx`)
    await exportReleasedLog(rows.length)
    ElMessage.success(`导出完成（共 ${rows.length} 条），导出动作已记入操作日志`)
  } catch {
    ElMessage.error('导出失败，请重试')
  } finally {
    exporting.value = false
  }
}

/**
 * 导出 Excel 的列取值：与表格渲染保持一致（空值统一为「—」），
 * 表头文案与顺序直接取当前展示的列（列配置的显隐/顺序会同步生效）。
 */
const EXPORT_CELL: Record<string, (r: DevRequest) => string | number> = {
  reqNo: (r) => (r.reviewPending ? `${r.reqNo}（待定）` : r.reqNo),
  title: (r) => r.title,
  moduleName: (r) => r.moduleName || '—',
  priority: (r) => r.priority,
  status: (r) => devFlowStageOf(r),
  assigneeName: (r) => r.assigneeName || '—',
  branch: (r) => r.branch || '—',
  pingcodeTask: (r) => r.pingcodeTaskNo || (r.pingcodeTaskId ? '已同步' : '未同步'),
  submitterName: (r) => r.submitterName,
  submitterDepartmentName: (r) => r.submitterDepartmentName || '未分配部门',
  createdAt: (r) => fmtDateTime(r.createdAt),
  planReleaseDate: (r) => planText(r),
  releasedAt: (r) => fmtDateTime(r.releasedAt),
}

/** 预计上线时间展示（精确到日）：2026-11-17 */
function planText(r: DevRequest): string {
  const d = r.planReleaseDate ?? ''
  return d ? fmtDateTime(d).slice(0, 10) : '—'
}

/** 导出列宽（按列 key）：编号/标题宽一些，其余按内容常规宽度 */
const EXPORT_COL_WIDTH: Record<string, number> = {
  reqNo: 24,
  title: 40,
  moduleName: 12,
  priority: 8,
  status: 10,
  assigneeName: 10,
  branch: 14,
  pingcodeTask: 14,
  submitterName: 10,
  submitterDepartmentName: 16,
  createdAt: 18,
  planReleaseDate: 18,
  releasedAt: 18,
}

/**
 * 导出 Excel（需求池 / 任务池）：按当前筛选导出全部记录（不只当前页），
 * 导出列＝列表当前展示的列（顺序、显隐跟随列配置），导出动作写操作日志。
 */
const poolExporting = ref(false)
async function onExportPool(): Promise<void> {
  const cols = devColumns.value
  if (!cols.length) {
    ElMessage.warning('当前没有可导出的列，请先在「列配置」里勾选')
    return
  }
  poolExporting.value = true
  try {
    // 循环拉取全部页（每页 200，上限保护 50 页 = 1 万条），与列表口径共用 buildQuery
    const all: DevRequest[] = []
    for (let p = 1; p <= 50; p += 1) {
      const res = await fetchDevRequests({ ...buildQuery(), page: p, pageSize: 200 })
      all.push(...res.items)
      if (all.length >= res.total || res.items.length === 0) {
        break
      }
    }
    if (!all.length) {
      ElMessage.warning('当前筛选没有可导出的数据')
      return
    }
    const rows = all.map((r) => {
      const row: Record<string, string | number> = {}
      cols.forEach((c) => {
        const pick = EXPORT_CELL[c.key]
        row[c.label] = pick ? pick(r) : ''
      })
      return row
    })
    const sheet = XLSX.utils.json_to_sheet(rows)
    sheet['!cols'] = cols.map((c) => ({ wch: EXPORT_COL_WIDTH[c.key] ?? 14 }))
    const sheetName = isTaskPool.value ? '任务池' : '需求池'
    const book = XLSX.utils.book_new()
    XLSX.utils.book_append_sheet(book, sheet, sheetName)
    XLSX.writeFile(book, `${sheetName}_${fileStamp()}.xlsx`)
    await exportPoolLog(all.length, isTaskPool.value ? 'task' : 'pool')
    ElMessage.success(`导出完成（共 ${all.length} 条），导出动作已记入操作日志`)
  } catch {
    ElMessage.error('导出失败，请重试')
  } finally {
    poolExporting.value = false
  }
}

function onSearch(): void {
  page.value = 1
  void load()
}

function onReset(): void {
  filters.keyword = ''
  filters.submitter = ''
  filters.priority = ''
  filters.status = ''
  filters.moduleId = undefined
  filters.assigneeId = ''
  filters.releasedStart = ''
  filters.releasedEnd = ''
  // 开发中心回到默认的「我的任务」
  if (showBattleScope.value) {
    battleScope.value = 'mine'
    localStorage.setItem(BATTLE_SCOPE_KEY, 'mine')
  }
  page.value = 1
  void load()
}

function onPageChange(p: number): void {
  page.value = p
  void load()
}

function onSizeChange(s: number): void {
  pageSize.value = s
  page.value = 1
  void load()
}

function onSortChange(payload: { prop: string; order: string | null }): void {
  if (!payload.order) {
    return
  }
  if (payload.prop === 'priority') {
    sortField.value = 'priority'
  } else if (payload.prop === 'releasedAt') {
    sortField.value = 'releasedAt'
  } else {
    sortField.value = 'createdAt'
  }
  sortOrder.value = payload.order === 'ascending' ? 'ASC' : 'DESC'
  void load()
}

/**
 * 打开详情：把当前列表的筛选、排序、页码一并带进 URL。
 * - 详情页的「上一条 / 下一条」据此在「同一个列表」里翻页
 * - 「返回列表」回退后，本页再从 URL 还原，筛选与页码不会被重置
 */
function goDetail(row: DevRequest): void {
  // from=list：告诉详情页「这是从列表进来的」，口径以列表为准（哪怕列表没有任何筛选）
  const query: Record<string, string> = { from: 'list', listPath: route.path }
  const built = buildQuery() as Record<string, unknown>
  for (const [k, v] of Object.entries(built)) {
    if (v !== undefined && v !== null && v !== '') {
      query[k] = String(v)
    }
  }
  query.page = String(page.value)
  query.pageSize = String(pageSize.value)
  void router.push({ path: `/dev/reqs/${row.id}`, query })
}

/* ==================== 需求池「加入排期」 ==================== */
/**
 * 需求池行内「加入排期」：弹窗里直接选预计上线时间（精确到日），
 * 保存走排期池同一个接口 devreqs/schedule-set，
 * 需求随即离开「需求池」（planState=unscheduled 不再命中），出现在「任务池」。
 */
const planToday = fmtDate(new Date())
const planDialogVisible = ref(false)
const planRow = ref<DevRequest | null>(null)
const planValue = ref('')
const planSaving = ref(false)

/** 需求池行是否展示「加入排期」：已排期的需求本就不在该页，这里只是双保险 */
function showAddPlan(row: DevRequest): boolean {
  return isPoolStage.value && canSchedule.value && row.status === '需求池' && !row.planReleaseDate
}

function openPlanDialog(row: DevRequest): void {
  planRow.value = row
  planValue.value = ''
  planDialogVisible.value = true
}

/** 日期不能早于今天（后端二次校验） */
function disabledPlanDate(d: Date): boolean {
  return fmtDate(d) < planToday
}

async function onPlanSubmit(): Promise<void> {
  if (!planRow.value) {
    return
  }
  if (!planValue.value) {
    ElMessage.warning('请选择预计上线时间')
    return
  }
  planSaving.value = true
  try {
    const res = await setScheduleDate([planRow.value.id], planValue.value)
    if (res.updated > 0) {
      ElMessage.success('已加入排期，需求已移到「任务池」')
    } else {
      ElMessage.info('预计上线时间没有变化')
    }
    planDialogVisible.value = false
    await load()
  } finally {
    planSaving.value = false
  }
}

/* —— 优先级行内调整（评审委员 / 产品经理 / 管理员；任意环节可调） —— */
/** 是否可调整优先级：与后端 devreqs/priority 接口权限保持一致（评审委员/产品经理/管理员） */
const canEditPriority = computed(() => canReviewReq(auth.roles) || auth.hasRole([ROLE_PM]))
const prioritySavingId = ref(0)

/** 优先级修改命令（下拉选中）；失败时提示并保持原值（load 重新拉取兜底） */
async function onPriorityChange(row: DevRequest, priority: string): Promise<void> {
  if (priority === row.priority) {
    return
  }
  prioritySavingId.value = row.id
  try {
    await setDevRequestPriority(row.id, priority)
    // 本地更新，避免整表刷新导致滚动位置丢失
    row.priority = priority as DevPriority
    ElMessage.success(`「${row.title}」优先级已调整为「${priority}」`)
  } catch {
    // 请求层已统一提示；重新拉取保证与服务端一致
    await load()
  } finally {
    prioritySavingId.value = 0
  }
}

/** 登记可配置列（顺序即默认顺序；fixed 列不参与配置）。页面切换（键变化）时需重新登记 */
function registerColumns(): void {
  const cols: Array<{ key: string; label: string; fixed?: boolean }> = [
    { key: 'reqNo', label: '需求编号' },
    { key: 'title', label: '需求标题' },
    { key: 'pingcodeTask', label: 'PingCode' },
    { key: 'assigneeName', label: '负责人' },
    { key: 'branch', label: '开发分支' },
    { key: 'moduleName', label: '模块' },
    { key: 'priority', label: '优先级' },
    { key: 'status', label: '状态' },
    { key: 'submitterName', label: '提交人' },
    { key: 'submitterDepartmentName', label: '提交部门' },
    { key: 'createdAt', label: '提交时间' },
    // 任务池专用列（其它页面在 devColumns 里过滤掉，但需登记才能出现在列配置里）
    { key: 'planReleaseDate', label: '预计上线时间' },
    { key: 'releasedAt', label: '上线时间' },
    { key: '操作', label: '操作', fixed: true },
  ]
  // 任务池不展示「提交部门」，列配置里也不列该选项（否则勾了也没反应）
  colcfg.register(isTaskPool.value ? cols.filter((c) => c.key !== 'submitterDepartmentName') : cols)
}

/**
 * 从 URL query 还原列表状态。
 * - from=list（详情「返回列表」）：完整还原筛选、排序、页码与每页条数；
 * - 其余来源（本页 syncListQuery 回写后浏览器「返回」/ F5 / 站内跳转带筛选）：按参数逐项还原。
 * 还原项：筛选条件、排序、页码 / 每页条数，以及三处记忆开关
 * （我的需求页的查看范围、开发中心的我的任务/全部任务、评审池的隐藏待定）。
 */
function hydrateFromQuery(q: RouteQuery): boolean {
  const full = isFromList(q)
  const s = (k: string): string => queryString(q, k)
  const n = (k: string): number | undefined => queryNumber(q, k)
  const has = (k: string): boolean => s(k) !== ''

  if (full || has('keyword')) filters.keyword = s('keyword')
  if (full || has('submitter')) filters.submitter = s('submitter')
  if (full || has('priority')) filters.priority = (s('priority') as DevPriority | '') || ''
  if (full || has('status')) {
    // 旧收藏/分享链接里可能还带「已上线」——统一映射为改名后的「发布上线」
    const st = s('status')
    filters.status = (st === '已上线' ? '发布上线' : st) as DevStatus | '任务池' | ''
  }
  if (full || has('moduleId')) filters.moduleId = n('moduleId')
  if (full || has('assigneeId')) filters.assigneeId = s('assigneeId')
  if (full || has('branch')) filters.branch = s('branch')
  if (full || has('releasedStart')) filters.releasedStart = s('releasedStart')
  if (full || has('releasedEnd')) filters.releasedEnd = s('releasedEnd')

  if (full || has('sortField')) {
    const sf = s('sortField')
    if (sf === 'priority' || sf === 'releasedAt' || sf === 'planReleaseDate' || sf === 'createdAt') {
      sortField.value = sf
    }
  }
  if (full || has('sortOrder')) {
    if (s('sortOrder') === 'ASC' || s('sortOrder') === 'DESC') {
      sortOrder.value = s('sortOrder') as 'ASC' | 'DESC'
    }
  }
  if (showBattleScope.value) {
    if (full || has('assigneeSelf')) {
      battleScope.value = s('assigneeSelf') === '1' ? 'mine' : 'all'
      localStorage.setItem(BATTLE_SCOPE_KEY, battleScope.value)
    }
  }
  if (showHidePending.value) {
    if (full || has('hidePending')) {
      hidePending.value = s('hidePending') === '1'
      localStorage.setItem(HIDE_PENDING_KEY, hidePending.value ? '1' : '0')
    }
  }
  if (showScopeSwitch.value) {
    if (full || has('mine')) {
      adminView.value = s('mine') === '1' ? 'mine' : 'all'
      localStorage.setItem(ADMIN_VIEW_KEY, adminView.value)
    }
  }
  if (full || has('page')) {
    page.value = n('page') ?? 1
  }
  if (full || has('pageSize')) {
    pageSize.value = n('pageSize') ?? pageSize.value
  }
  return true
}

onMounted(() => {
  registerColumns()
  hydrateFromQuery(route.query)
  void dict.load()
  void load()
})

/** 本页 URL 状态键（watch 判断「干净地址」用；与 syncListQuery 写入的字段一致） */
const DEV_LIST_STATE_KEYS = [
  'status', 'planState', 'mine', 'hidePending', 'keyword', 'submitter', 'priority', 'moduleId',
  'assigneeId', 'branch', 'assigneeSelf', 'releasedStart', 'releasedEnd', 'sortField', 'sortOrder',
  'page', 'pageSize',
]

/**
 * 干净地址重置（侧边栏菜单重进本页）：筛选清空、排序与三处记忆开关回到挂载默认。
 * 与用户点「清空筛选」（onReset）不同：这里连排序一起还原，
 * 让「点菜单重新进列表」的体验与首次进入完全一致。
 */
function resetFromMenu(): void {
  filters.keyword = ''
  filters.submitter = ''
  filters.priority = ''
  filters.status = ''
  filters.moduleId = undefined
  filters.assigneeId = ''
  filters.branch = ''
  filters.releasedStart = ''
  filters.releasedEnd = ''
  sortField.value = defaultSortField()
  sortOrder.value = defaultSortOrder()
  if (showBattleScope.value) {
    battleScope.value = localStorage.getItem(BATTLE_SCOPE_KEY) === 'all' ? 'all' : 'mine'
  }
  if (showHidePending.value) {
    hidePending.value = localStorage.getItem(HIDE_PENDING_KEY) !== '0'
  }
  if (showScopeSwitch.value) {
    adminView.value = localStorage.getItem(ADMIN_VIEW_KEY) === 'mine' ? 'mine' : 'all'
  }
  page.value = 1
  void load()
}

watch(
  () => route.query,
  (q) => {
    // 本页 syncListQuery 自己 replace 的回声：状态已是最新，跳过避免重复加载
    if (isSelfSync(q)) {
      return
    }
    // 干净地址（侧边栏菜单重进本页）：回到挂载默认
    if (!isFromList(q) && !hasAnyQueryKey(q, DEV_LIST_STATE_KEYS)) {
      resetFromMenu()
      return
    }
    // 含口径参数（浏览器「返回」/ 站内跳转带筛选，如我的需求页通知跳转带状态）：按参数还原后重载
    hydrateFromQuery(q)
    void load()
  },
)
</script>

<template>
  <div class="page">
    <!-- 环节说明提示条（样式同问题列表的 scope-notice） -->
    <div class="scope-notice">
      <span aria-hidden="true">i</span>
      {{ stageLabel }}：{{ stageDesc }}
    </div>

    <!-- 筛选区：字段网格（每项「标签 + 控件」横排）+ 底部操作行，可折叠 -->
    <div class="moon-card moon-card--tight filter-panel">
      <div class="filter-panel__head">
        <span class="filter-panel__title">筛选条件</span>
        <span v-if="filterCollapsed && activeFilterCount" class="filter-panel__summary">已选 {{ activeFilterCount }} 项</span>
        <el-button text class="filter-panel__toggle" @click="toggleFilter">
          {{ filterCollapsed ? '展开' : '收起' }}
          <el-icon><component :is="filterCollapsed ? 'ArrowDown' : 'ArrowUp'" /></el-icon>
        </el-button>
      </div>

      <div v-show="!filterCollapsed" class="filter-inline">
        <!-- 我的需求页（管理员查看全部时）：按提交人筛选 -->
        <div v-if="showSubmitter" class="filter-inline__item">
          <span class="filter-inline__label">提交人</span>
          <el-input
            v-model="filters.submitter"
            placeholder="姓名/账号"
            style="width: 150px"
            clearable
            @keyup.enter="load"
            @change="load"
          />
        </div>
        <div class="filter-inline__item">
          <span class="filter-inline__label">优先级</span>
          <el-select v-model="filters.priority" placeholder="全部优先级" clearable style="width: 132px" @change="load">
            <el-option v-for="p in DEV_PRIORITY_OPTIONS" :key="p" :label="p" :value="p" />
          </el-select>
        </div>
        <div class="filter-inline__item">
          <span class="filter-inline__label">模块</span>
          <el-select v-model="filters.moduleId" placeholder="全部模块" clearable style="width: 140px" @change="load">
            <el-option v-for="it in dict.allOf('module')" :key="it.id" :label="it.name" :value="it.id" />
          </el-select>
        </div>
        <!-- 开发中心 / 发布上线记录页：按负责人筛选（PingCode 成员） -->
        <div v-if="showAssignee" class="filter-inline__item">
          <span class="filter-inline__label">负责人</span>
          <el-select
            v-model="filters.assigneeId"
            placeholder="全部负责人"
            clearable
            filterable
            style="width: 150px"
            @change="onAssigneeChange"
            @visible-change="(v: boolean) => v && loadAssigneeOptions()"
          >
            <el-option v-for="m in assigneeOptions" :key="m.id" :label="m.name" :value="m.id" />
          </el-select>
        </div>
        <!-- 开发中心 / 发布上线：按开发分支筛选（分支由平台维护，选项取自库里已有值） -->
        <div v-if="showBranch" class="filter-inline__item">
          <span class="filter-inline__label">开发分支</span>
          <el-select
            v-model="filters.branch"
            placeholder="全部分支"
            clearable
            filterable
            style="width: 150px"
            @change="load"
            @visible-change="(v: boolean) => v && loadBranchOptions()"
          >
            <el-option v-for="b in branchOptions" :key="b.name" :label="b.name" :value="b.name">
              <span class="branch-opt">
                <span class="cell-nowrap">{{ b.name }}</span>
                <span class="branch-opt__count">{{ b.count }}</span>
              </span>
            </el-option>
          </el-select>
        </div>
        <!-- 开发中心 / 需求池等：按状态筛选 -->
        <div v-if="showStatusColumn" class="filter-inline__item">
          <span class="filter-inline__label">状态</span>
          <el-select v-model="filters.status" placeholder="全部状态" clearable style="width: 132px" @change="load">
            <el-option v-for="s in DEV_STATUS_OPTIONS" :key="s" :label="s" :value="s" />
            <!-- 派生环节：需求池里已排期的部分，与「任务池」页同口径 -->
            <el-option label="任务池" value="任务池" />
          </el-select>
        </div>
        <!-- 发布上线记录页：按上线时间范围筛选 -->
        <template v-if="isReleasedStage">
          <div class="filter-inline__item">
            <span class="filter-inline__label">上线时间</span>
            <el-date-picker
              v-model="filters.releasedStart"
              type="date"
              placeholder="开始日期"
              value-format="YYYY-MM-DD"
              style="width: 148px"
              @change="load"
            />
            <span class="filter-inline__label">至</span>
            <el-date-picker
              v-model="filters.releasedEnd"
              type="date"
              placeholder="结束日期"
              value-format="YYYY-MM-DD"
              style="width: 148px"
              @change="load"
            />
          </div>
        </template>
        <div class="filter-inline__item filter-inline__item--keyword">
          <el-input
            v-model="filters.keyword"
            placeholder="关键字（编号 / 标题 / 描述）"
            style="width: 220px"
            clearable
            @keyup.enter="load"
            @change="load"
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

    <!-- 表格 -->
    <div class="moon-card moon-card--tight">
      <div class="toolbar toolbar--split">
        <!-- 左栏：领取任务（开发中心最高频动作，与表格左对齐） -->
        <div class="toolbar__actions">
          <!-- 开发中心：领取任务（抽奖分配）——最高频动作，固定在最左 + 大按钮突出 -->
          <el-button
            v-if="isBattleStage && canDevReq(auth.roles)"
            class="draw-btn"
            type="primary"
            size="large"
            :loading="drawing"
            @click="onDrawTask"
          ><span class="draw-btn__icon" aria-hidden="true">🧧</span>领取任务</el-button>
        </div>
        <!-- 右栏：口径切换 / 批量动作 / 列配置 / 刷新 -->
        <div class="toolbar__actions">
          <!-- 开发中心快捷筛选：我的任务（默认）/ 全部任务；负责人按当前登录用户姓名匹配 -->
          <el-radio-group
            v-if="showBattleScope"
            v-model="battleScope"
            @change="onBattleScopeChange"
          >
            <el-radio-button value="mine">我的任务</el-radio-button>
            <el-radio-button value="all">全部任务</el-radio-button>
          </el-radio-group>
          <!-- 我的需求（管理员）：查看全部 / 只看我的（默认查看全部，记忆选择） -->
          <el-radio-group
            v-if="showScopeSwitch"
            v-model="adminView"
            @change="onAdminViewChange"
          >
            <el-radio-button value="all">查看全部</el-radio-button>
            <el-radio-button value="mine">只看我的</el-radio-button>
          </el-radio-group>
          <!-- 我的需求 / 评审池：隐藏评审待定的需求（默认开启，记忆选择） -->
          <el-switch
            v-if="showHidePending"
            v-model="hidePending"
            active-text="隐藏待定"
            :width="36"
            @change="onToggleHidePending"
          />
          <!-- 任务池：批量指定开发（仅管理员，进入开发中心；开发人员用「领取任务」抽奖） -->
          <el-button
            v-if="isTaskPool && canBatchDevelop"
            type="primary"
            :disabled="!developableSelected.length"
            :loading="batchDevelopBusy"
            @click="onBatchDevelop"
          >批量开发{{ developableSelected.length ? `（${developableSelected.length}）` : '' }}</el-button>
          <!-- 需求池 / 任务池：导出 Excel（按当前筛选导出全部，列跟随当前展示） -->
          <el-button
            v-if="isPoolStage || isTaskPool"
            type="default"
            :loading="poolExporting"
            @click="onExportPool"
          >导出 Excel</el-button>
          <!-- 开发中心：批量同步任务到 PingCode（弹窗填写关键字段） -->
          <el-button
            v-if="isBattleStage"
            :disabled="!syncableSelected.length"
            :loading="syncBusy"
            @click="onBatchSync"
          >批量同步任务{{ syncableSelected.length ? `（${syncableSelected.length}）` : '' }}</el-button>
          <!-- 开发中心：批量开发完成（送入验收中心） -->
          <el-button
            v-if="isBattleStage"
            type="primary"
            :disabled="!devDoneSelected.length"
            :loading="batchDevDoneBusy"
            @click="onBatchDevDone"
          >批量开发完成{{ devDoneSelected.length ? `（${devDoneSelected.length}）` : '' }}</el-button>
          <!-- 验收中心：批量发布上线（终态「发布上线」） -->
          <el-button
            v-if="isAcceptStage && canDevReq(auth.roles)"
            type="primary"
            :disabled="!publishableSelected.length"
            :loading="batchBusy"
            @click="onBatchPublish"
          >批量发布上线{{ publishableSelected.length ? `（${publishableSelected.length}）` : '' }}</el-button>
          <!-- 发布上线记录页：导出 Excel（按当前筛选导出全部） -->
          <el-button
            v-if="isReleasedStage"
            type="default"
            :loading="exporting"
            @click="onExport"
          >导出 Excel</el-button>
          <ColumnConfig :config="colcfg" title="需求列表" />
          <el-button @click="load">刷新</el-button>
        </div>
      </div>

      <div class="moon-table">
        <el-table
          @header-dragend="colw.onDragend"
          border
          stripe
          v-loading="loading"
          :data="items"
          row-key="id"
          @sort-change="onSortChange"
          @selection-change="onSelectionChange"
        >
          <el-table-column v-if="isTaskPool || isBattleStage || isAcceptStage" type="selection" width="40" :selectable="isSelectable" />

          <template #empty>
            <EmptyIllustration :size="130" :text="emptyText" :sub-text="emptySubText" />
          </template>

          <!-- 列按「列配置」的顺序与显隐动态渲染，因此调整顺序能真正作用到表格。
               注：操作列固定在最右，不参与配置。 -->
          <el-table-column
            v-for="c in devColumns"
            :key="c.key"
            :prop="c.key"
            :label="c.label"
            v-bind="colw.bind(c.key, c.width !== undefined ? { width: c.width } : { minWidth: c.minWidth })"
            :align="c.align || 'left'"
            :sortable="c.sortable ? 'custom' : false"
            :show-overflow-tooltip="!!c.overflow"
          >
            <template #default="{ row }">
              <template v-if="c.key === 'reqNo'">
                <span class="reqno-cell">
                  <el-tooltip content="点击查看详情" placement="top" effect="light" :show-after="200">
                    <a class="cell-code cell-code--link cell-nowrap" @click="goDetail(row)">{{ row.reqNo }}</a>
                  </el-tooltip>
                  <!-- 评审待定标记：紧随需求编号展示（tag 样式，悬停看备注） -->
                  <el-tooltip
                    v-if="row.reviewPending"
                    :content="`待定备注：${row.reviewComment || ''}`"
                    placement="top"
                    effect="light"
                    :show-after="200"
                  >
                    <el-tag type="warning" effect="light" size="small" class="pending-tag">待定</el-tag>
                  </el-tooltip>
                </span>
              </template>

              <template v-else-if="c.key === 'title'">
                <span class="title-cell">
                  <el-tooltip :content="row.title" placement="top" effect="light" :show-after="200">
                    <span class="cell-ellipsis">{{ row.title }}</span>
                  </el-tooltip>
                </span>
              </template>

              <template v-else-if="c.key === 'moduleName'">
                <span class="cell-nowrap">{{ row.moduleName || '—' }}</span>
              </template>

              <!-- 负责人（PingCode 成员）：开发中心里产品经理/管理员可点击修改 -->
              <template v-else-if="c.key === 'assigneeName'">
                <el-tooltip
                  v-if="row.assigneeName"
                  :content="canEditAssignee ? `点击修改（当前：${row.assigneeName}）` : row.assigneeName"
                  placement="top"
                  effect="light"
                  :show-after="200"
                >
                  <span
                    :class="['cell-nowrap', canEditAssignee ? 'assignee-edit' : '']"
                    @click="canEditAssignee && openAssignee(row)"
                  >{{ row.assigneeName }}</span>
                </el-tooltip>
                <a v-else-if="canEditAssignee" class="branch-empty" @click="openAssignee(row)">设置负责人</a>
                <span v-else class="text-placeholder">—</span>
              </template>

              <!-- 开发分支（开发中心/发布上线）：开发工程师或管理员可点击维护 -->
              <template v-else-if="c.key === 'branch'">
                <el-tooltip
                  v-if="row.branch"
                  :content="canEditBranch ? `点击修改（当前：${row.branch}）` : row.branch"
                  placement="top"
                  effect="light"
                  :show-after="200"
                >
                  <a
                    class="cell-code cell-code--link cell-nowrap"
                    @click="canEditBranch && onEditBranch(row)"
                  >{{ row.branch }}</a>
                </el-tooltip>
                <a v-else-if="canEditBranch" class="branch-empty" @click="onEditBranch(row)">设置分支</a>
                <span v-else class="text-placeholder">—</span>
              </template>

              <!-- PingCode 同步状态（开发中心/发布上线展示：已同步显示工作项编号链接，未同步显示「未同步」） -->
              <template v-else-if="c.key === 'pingcodeTask'">
                <el-tooltip
                  v-if="row.pingcodeTaskId"
                  :content="row.pingcodeSyncedAt ? `同步时间：${fmtDateTime(row.pingcodeSyncedAt)}` : '已同步到 PingCode'"
                  placement="top"
                  effect="light"
                  :show-after="200"
                >
                  <a
                    v-if="row.pingcodeTaskUrl"
                    class="cell-code cell-code--link cell-nowrap"
                    :href="row.pingcodeTaskUrl"
                    target="_blank"
                    rel="noopener noreferrer"
                  >{{ row.pingcodeTaskNo || '查看任务' }}</a>
                  <span v-else class="cell-nowrap">{{ row.pingcodeTaskNo || '已同步' }}</span>
                </el-tooltip>
                <span v-else class="text-placeholder">未同步</span>
              </template>

              <template v-else-if="c.key === 'priority'">
                <!-- 可调整角色（评审委员/产品经理/管理员）：点击优先级下拉直接修改；其余角色只读展示 -->
                <el-dropdown
                  v-if="canEditPriority"
                  trigger="click"
                  :disabled="prioritySavingId === row.id"
                  @command="(v: string) => onPriorityChange(row, v)"
                >
                  <span class="priority-edit">
                    <span :class="DEV_PRIORITY_CLASS[row.priority as keyof typeof DEV_PRIORITY_CLASS]">{{ row.priority }}</span>
                    <el-icon class="priority-edit__caret"><ArrowDown /></el-icon>
                  </span>
                  <template #dropdown>
                    <el-dropdown-menu>
                      <el-dropdown-item
                        v-for="p in DEV_PRIORITY_OPTIONS"
                        :key="p"
                        :command="p"
                        :class="{ 'is-active-priority': p === row.priority }"
                      >
                        <span :class="DEV_PRIORITY_CLASS[p]">{{ p }}</span>
                      </el-dropdown-item>
                    </el-dropdown-menu>
                  </template>
                </el-dropdown>
                <span v-else :class="DEV_PRIORITY_CLASS[row.priority as keyof typeof DEV_PRIORITY_CLASS]">{{ row.priority }}</span>
              </template>

              <template v-else-if="c.key === 'status'">
                <span :class="DEV_FLOW_CLASS[devFlowStageOf(row)]">{{ devFlowStageOf(row) }}</span>
              </template>

              <template v-else-if="c.key === 'submitterName'">
                <span class="cell-nowrap">{{ row.submitterName }}</span>
              </template>

              <template v-else-if="c.key === 'submitterDepartmentName'">
                <span class="cell-nowrap">{{ row.submitterDepartmentName || '未分配部门' }}</span>
              </template>

              <template v-else-if="c.key === 'createdAt'">
                <span class="cell-nowrap">{{ fmtDateTime(row.createdAt) }}</span>
              </template>

              <!-- 任务池：预计上线时间（排期池里设置的日期） -->
              <template v-else-if="c.key === 'planReleaseDate'">
                <span v-if="row.planReleaseDate" class="cell-nowrap">{{ planText(row) }}</span>
                <span v-else class="text-placeholder">未排期</span>
              </template>

              <!-- 发布上线记录页：上线时间（含操作人悬停提示） -->
              <template v-else-if="c.key === 'releasedAt'">
                <el-tooltip
                  v-if="row.releasedAt"
                  :content="`发布人：${row.releasedBy || '—'}`"
                  placement="top"
                  effect="light"
                  :show-after="200"
                >
                  <span class="cell-nowrap">{{ fmtDateTime(row.releasedAt) }}</span>
                </el-tooltip>
                <span v-else class="text-placeholder">—</span>
              </template>
            </template>
          </el-table-column>

          <!-- 操作列：编号列可点击进详情，不再重复放「详情」按钮。
               发布上线记录页只给管理员展示「撤回」（发布上线 → 验收中心，PingCode 工作项保留）；
               「我的需求」里的已驳回需求，管理员可点「撤回」撤销驳回（回到评审池重新评审）。 -->
          <el-table-column
            v-if="!isReleasedStage || canWithdrawReleased"
            label="操作"
            :width="colw.bind('操作', { width: isReleasedStage ? 110 : isTaskPool ? 160 : 220 }).width"
            fixed="right"
            align="center"
          >
            <template #default="{ row }">
              <div class="cell--actions">
                <el-button v-if="showAddPlan(row)" link type="primary" @click="openPlanDialog(row)">
                  加入排期
                </el-button>
                <DevRequestActions :req="row" link @refresh="load" />
              </div>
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

    <PingcodeSyncDialog
      v-model="syncDialogVisible"
      :ids="syncableSelected.map((r) => r.id)"
      :default-branch="syncDefaultBranch"
      :branch-mixed="syncBranchMixed"
      @done="onSyncDone"
    />

    <!-- 领取任务 · 红包开箱抽奖：结果已在点按钮时由服务端确定，这里只做展示 -->
    <DevDrawDialog
      v-if="drawResult"
      ref="drawDialogRef"
      v-model="drawVisible"
      :result="drawResult"
      @again="onDrawAgain"
      @close="onDrawClose"
    />

    <!-- 开发中心「指定负责人」：负责人必填（清空会让任务无人认领，不允许） -->
    <el-dialog v-model="assigneeDialogVisible" title="指定负责人" width="460px" append-to-body>
      <div class="plan-form">
        <div class="plan-form__row">
          <span class="plan-form__label">需求</span>
          <span class="plan-form__val">{{ assigneeRow?.reqNo }} {{ assigneeRow?.title }}</span>
        </div>
        <div class="plan-form__row">
          <span class="plan-form__label">负责人</span>
          <el-select
            v-model="assigneeValue"
            filterable
            placeholder="请选择负责人（必选）"
            style="width: 260px"
          >
            <el-option
              v-if="assigneeExtra"
              :label="assigneeExtra.name + '（当前）'"
              :value="'local:' + assigneeExtra.name"
            />
            <el-option v-for="m in assigneeOptions" :key="m.id" :label="m.name" :value="m.id" />
          </el-select>
        </div>
        <div class="plan-form__tip">
          负责人不能为空：换人请直接选择新的负责人。已同步 PingCode 的需求，这里只改平台记录，工作项上的负责人需到 PingCode 调整。
        </div>
      </div>
      <template #footer>
        <el-button @click="assigneeDialogVisible = false">取消</el-button>
        <el-button type="primary" :loading="assigneeSaving" @click="onAssigneeSubmit">保存</el-button>
      </template>
    </el-dialog>

    <!-- 需求池「加入排期」：只选预计上线时间，保存即移入任务池 -->
    <el-dialog v-model="planDialogVisible" title="加入排期" width="480px" append-to-body>
      <div class="plan-form">
        <div class="plan-form__row">
          <span class="plan-form__label">需求</span>
          <span class="plan-form__val">{{ planRow?.reqNo }} {{ planRow?.title }}</span>
        </div>
        <div class="plan-form__row">
          <span class="plan-form__label">预计上线</span>
          <el-date-picker
            v-model="planValue"
            type="date"
            value-format="YYYY-MM-DD"
            placeholder="选择日期"
            :disabled-date="disabledPlanDate"
            style="width: 200px"
          />
        </div>
        <div class="plan-form__tip">
          确定后该需求会离开「需求池」，进入「任务池」，由开发工程师领任务。
        </div>
      </div>
      <template #footer>
        <el-button @click="planDialogVisible = false">取消</el-button>
        <el-button type="primary" :loading="planSaving" @click="onPlanSubmit">确定</el-button>
      </template>
    </el-dialog>
  </div>
</template>

<style scoped>
/* 领取任务：最高频动作，大按钮 + 🧧 图标 + 呼吸光晕，与普通按钮拉开层次 */
.draw-btn {
  font-weight: 700;
  border-radius: 10px;
  padding-left: 14px;
  padding-right: 16px;
  animation: pulse-glow 2.4s ease-in-out infinite;
}

.draw-btn__icon {
  margin-right: 6px;
  font-size: 16px;
  line-height: 1;
}

@keyframes pulse-glow {
  0%, 100% { box-shadow: 0 0 0 0 rgba(106, 123, 255, 0.45); }
  50% { box-shadow: 0 0 0 8px rgba(106, 123, 255, 0); }
}

@media (prefers-reduced-motion: reduce) {
  .draw-btn {
    animation: none;
  }
}

/* 负责人：可点修改的单元格（悬停变主色 + 下划线，提示可点） */
.assignee-edit {
  cursor: pointer;
}

.assignee-edit:hover {
  color: var(--color-primary);
  text-decoration: underline;
}

/* 开发分支：空值时的「设置分支」入口 + 筛选下拉的条数 */
.branch-empty {
  font-size: 12px;
  color: var(--color-primary);
  cursor: pointer;
  white-space: nowrap;
}

.branch-empty:hover {
  text-decoration: underline;
}

.branch-opt {
  display: flex;
  align-items: center;
  gap: 8px;
}

.branch-opt__count {
  margin-left: auto;
  font-size: 12px;
  color: var(--color-text-secondary);
}

/* 筛选面板：头部（标题 + 折叠开关）+ 内联字段行（与问题列表一致） */
.filter-panel {
  display: flex;
  flex-direction: column;
  gap: 12px;
}

.filter-panel__head {
  display: flex;
  align-items: center;
  gap: 10px;
}

.filter-panel__title {
  font-size: 14px;
  font-weight: 600;
  color: var(--color-text-primary);
}

.filter-panel__summary {
  padding: 1px 8px;
  border-radius: var(--radius-pill);
  background: var(--color-primary-tint);
  color: var(--color-primary);
  font-size: 12px;
}

.filter-panel__toggle {
  margin-left: auto;
}

.filter-inline {
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  gap: 8px 16px;
}

.filter-inline__item {
  display: flex;
  align-items: center;
  gap: 6px;
}

.filter-inline__label {
  font-size: 13px;
  color: var(--color-text-secondary);
  white-space: nowrap;
}

/* 操作按钮：推到行尾 */
.filter-inline__actions {
  margin-left: auto;
}

.pager {
  display: flex;
  justify-content: flex-end;
  margin-top: 12px;
}

.cell-code {
  font-variant-numeric: tabular-nums;
  white-space: nowrap;
}

/* 空值占位（与各列表页一致） */
.text-placeholder {
  color: var(--color-text-placeholder);
}

/* 需求编号单元格：编号 + 待定 tag 并排（待定备注在 tag 的 tooltip 中展示） */
.reqno-cell {
  display: inline-flex;
  align-items: center;
  gap: 6px;
  white-space: nowrap;
}

.reqno-cell .pending-tag {
  cursor: help;
}

/* 标题单元格：标题（超出省略，悬停看全文） */
.title-cell {
  display: flex;
  align-items: center;
  gap: 6px;
  min-width: 0;
}

.title-cell .cell-ellipsis {
  flex: 1;
  min-width: 0;
}

/* 优先级列：可调整角色点击胶囊下拉修改（与问题列表状态下拉同写法） */
.priority-edit {
  display: inline-flex;
  align-items: center;
  gap: 4px;
  cursor: pointer;
  outline: none;
}

.priority-edit__caret {
  font-size: 12px;
  color: var(--color-text-placeholder);
}

.priority-edit:hover .priority-edit__caret {
  color: var(--color-primary);
}

/* 下拉项内直接展示胶囊，当前优先级高亮 */
.is-active-priority {
  background: var(--color-primary-tint);
}

/* 需求池「加入排期」弹窗 */
.plan-form__row {
  display: flex;
  align-items: center;
  gap: 12px;
  margin-bottom: 14px;
}

.plan-form__label {
  flex: 0 0 68px;
  font-size: 13px;
  color: var(--color-text-secondary);
}

.plan-form__val {
  flex: 1;
  min-width: 0;
  font-size: 13px;
  color: var(--color-text-primary);
  overflow: hidden;
  text-overflow: ellipsis;
  white-space: nowrap;
}

.plan-form__tip {
  margin-top: 4px;
  font-size: 12px;
  color: var(--color-text-secondary);
}
</style>