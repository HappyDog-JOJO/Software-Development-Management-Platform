import { http } from './request'
import type {
  Attachment,
  DevPriority,
  DevQuery,
  DevRequest,
  DevRequestDetail,
  DevScheduleResult,
  PageResult,
  UploadResult,
} from '@/types'

/** 需求管理模块 · 需求研发流接口（方案见 docs/需求管理模块-需求方案.md） */

export interface DevAttachmentPayload {
  url: string
  name: string
  size: number
  mimeType: string
}

export function fetchDevRequests(params: DevQuery = {}): Promise<PageResult<DevRequest>> {
  return http.get<PageResult<DevRequest>>('/api.php?r=devreqs', params)
}

export function getDevRequest(id: number): Promise<DevRequestDetail> {
  return http.get<DevRequestDetail>('/api.php?r=devreqs/detail', { id })
}

export interface CreateDevRequestPayload {
  title: string
  description: string
  moduleId: number
  /** 提交时不再选择；修改接口显式传入才会更新（列表内调整由 priority 接口负责） */
  priority?: string
  attachments?: DevAttachmentPayload[]
}

export function createDevRequest(payload: CreateDevRequestPayload): Promise<{ id: number; reqNo: string }> {
  return http.post<{ id: number; reqNo: string }>('/api.php?r=devreqs/create', payload)
}

/** 修改需求（提交人本人/管理员；仅评审池阶段） */
export function updateDevRequest(id: number, payload: CreateDevRequestPayload): Promise<null> {
  return http.post<null>('/api.php?r=devreqs/update', { id, ...payload })
}

/** 调整优先级（评审委员/产品经理/管理员；各列表行内直接修改，任意环节可调） */
export function setDevRequestPriority(id: number, priority: string): Promise<{ priority: string }> {
  return http.post<{ priority: string }>('/api.php?r=devreqs/priority', { id, priority })
}

/** 删除需求（提交人本人删自己的/管理员删全部；仅评审池阶段） */
export function deleteDevRequest(id: number): Promise<null> {
  return http.post<null>('/api.php?r=devreqs/delete', { id })
}

/** 评审（评审委员）：action = 通过（备注选填）| 待定（备注必填，暂留评审池）| 驳回（备注必填；误驳可由管理员撤回） */
export function reviewDevRequest(
  id: number,
  action: '通过' | '待定' | '驳回',
  payload: { comment?: string; attachments?: DevAttachmentPayload[]; priority?: DevPriority } = {},
): Promise<null> {
  return http.post<null>('/api.php?r=devreqs/review', { id, action, ...payload })
}

/** 开发（管理员在任务池指定开发）：任务池 → 开发中心（仅管理员；开发人员请用「领取任务」） */
export function developDevRequest(id: number): Promise<null> {
  return http.post<null>('/api.php?r=devreqs/develop', { id })
}

/** 抽奖领任务（开发中心「领取任务」）：服务端按优先级层先派完再轮下一层、层内随机，
 *  返回抽中的需求摘要（前端滚动动画定格展示用）。 */
export interface DrawTaskResult {
  id: number
  reqNo: string
  title: string
  priority: DevPriority | string
  moduleName: string
  planReleaseDate: string
}

export function drawTaskDevRequest(): Promise<DrawTaskResult> {
  return http.post<DrawTaskResult>('/api.php?r=devreqs/draw-task')
}

/** 开发完成（开发中心 → 验收中心；开发工程师/管理员，支持批量）：验收中心里点「上线」才正式发布 */
export function devDoneDevRequest(ids: number[]): Promise<{ affected: number; skipped: number }> {
  return http.post<{ affected: number; skipped: number }>('/api.php?r=devreqs/dev-done', { ids })
}

/** 验收中心发布上线（开发工程师/管理员，支持批量）：验收中心 → 发布上线终态（记录上线时间与操作人） */
export function battlePublishDevRequest(ids: number[]): Promise<{ affected: number; skipped: number }> {
  return http.post<{ affected: number; skipped: number }>('/api.php?r=devreqs/battle-publish', { ids })
}

/** 相邻需求（详情页「上一条 / 下一条」）：同状态 + 同可见范围内的前后一条 */
export interface DevNeighbors {
  index: number
  total: number
  prev: { id: number; reqNo: string; title: string; status: string } | null
  next: { id: number; reqNo: string; title: string; status: string } | null
}

/**
 * 取相邻需求：把「进入详情时所在列表」的筛选与排序原样带过去，
 * 保证从评审池进来就翻评审池、从我的需求进来就翻我的需求。
 */
export function fetchDevRequestNeighbors(
  id: number,
  scope: Record<string, string> = {},
): Promise<DevNeighbors> {
  return http.get<DevNeighbors>('/api.php?r=devreqs/neighbors', { id, ...scope }, true)
}

/** 添加流转备注（能看该需求的人都可以留言，纯沟通留痕） */
export function addDevRequestComment(id: number, content: string): Promise<{ id: number }> {
  return http.post<{ id: number }>('/api.php?r=devreqs/comment', { id, content })
}

/* ==================== 排期池 ==================== */

/** 候选需求（「添加排期」弹窗）：评审通过且尚未上线、且还没排期的需求 */
export function fetchScheduleCandidates(params: DevQuery = {}): Promise<PageResult<DevRequest>> {
  return http.get<PageResult<DevRequest>>('/api.php?r=devreqs/schedule-candidates', params)
}

/** 排期列表（已排期且未上线）：附概览 summary（已排期 / 本周内 / 已逾期） */
export function fetchSchedule(params: DevQuery = {}): Promise<DevScheduleResult> {
  return http.get<DevScheduleResult>('/api.php?r=devreqs/schedule', params)
}

/** 任务插入：跳过评审排队，直接建一条带预计上线时间的紧急任务（产品经理 / 管理员） */
export interface InsertTaskPayload {
  title: string
  description: string
  moduleId: number
  /** 默认「紧急」 */
  priority?: DevPriority
  /** 预计上线时间 YYYY-MM-DD（必填，不能早于今天） */
  planReleaseDate: string
}

export function insertDevTask(payload: InsertTaskPayload): Promise<{ id: number; reqNo: string }> {
  return http.post<{ id: number; reqNo: string }>('/api.php?r=devreqs/insert-task', payload)
}

/** 设置 / 修改 / 取消预计上线时间（传空字符串=取消排期；支持批量传 ids） */
export function setScheduleDate(
  ids: number[],
  planReleaseDate: string,
): Promise<{ updated: number }> {
  return http.post<{ updated: number }>('/api.php?r=devreqs/schedule-set', { ids, planReleaseDate })
}

/** 撤回需求（仅管理员）：把处理进度退回上一步（需求池→评审池 / 开发中心→需求池 / 验收中心→开发中心 / 发布上线→验收中心） */
export function withdrawDevRequest(id: number): Promise<{ status: string }> {
  return http.post<{ status: string }>('/api.php?r=devreqs/withdraw', { id })
}

/** PingCode 同步弹窗需要的选项（优先级 / 状态 / 项目成员） */
export interface PingcodeOption {
  id: string
  name: string
  type?: string
  account?: string
}

export interface PingcodeOptions {
  projectName: string
  typeName: string
  priorities: PingcodeOption[]
  states: PingcodeOption[]
  members: PingcodeOption[]
}

/** 同步任务到 PingCode 的弹窗字段（可选；标题/描述缺省用需求内容） */
export interface PingcodeSyncFields {
  title?: string
  description?: string
  priorityId?: string
  assigneeId?: string
  stateId?: string
  startAt?: string
  dueAt?: string
  tags?: string[]
  /** 开发分支：写入需求 dev_request.branch，并作为标签挂到 PingCode 工作项 */
  branch?: string
  /**
   * 分支是否在同步弹窗里被改过：
   * true = 以本次同步填写的值为准反写需求（留空即清除）；false/缺省 = 只在填了值时才写入。
   */
  branchTouched?: boolean
  /** 问题同步专用：auto=按 BUG 排班顺位（默认），manual=手动指定负责人（不推进顺位） */
  rosterMode?: 'auto' | 'manual'
}

/** 拉取 PingCode 同步弹窗的选项（带会话内记忆：同一页面会话内复用，避免重复请求） */
let pingcodeOptionsCache: PingcodeOptions | null = null
let pingcodeOptionsInflight: Promise<PingcodeOptions> | null = null

export function fetchPingcodeOptions(force = false): Promise<PingcodeOptions> {
  if (!force && pingcodeOptionsCache) {
    return Promise.resolve(pingcodeOptionsCache)
  }
  if (!force && pingcodeOptionsInflight) {
    return pingcodeOptionsInflight
  }
  const p = http
    .get<PingcodeOptions>('/api.php?r=devreqs/pingcode-options')
    .then((res) => {
      pingcodeOptionsCache = res
      pingcodeOptionsInflight = null
      return res
    })
    .catch((e) => {
      pingcodeOptionsInflight = null
      throw e
    })
  pingcodeOptionsInflight = p
  return p
}

/** 清空 PingCode 选项记忆（如同步完成后需要强制刷新时调用） */
export function clearPingcodeOptionsCache(): void {
  pingcodeOptionsCache = null
  pingcodeOptionsInflight = null
}

/** 搜索 PingCode 标签库（远程搜索，带 id 采用现有标签；查不到由后端按名建标签） */
export function searchPingcodeTags(keyword: string): Promise<PingcodeOption[]> {
  return http.get<PingcodeOption[]>('/api.php?r=devreqs/pingcode-tags', { keyword }, true)
}

/** 开发分支选项（列表筛选下拉：库里已有分支去重 + 各自需求条数） */
export function fetchDevBranches(): Promise<Array<{ name: string; count: number }>> {
  return http.get<Array<{ name: string; count: number }>>('/api.php?r=devreqs/branches', {}, true)
}

/** 设置开发分支（开发工程师/管理员；传空字符串=清除；已同步时同挂 PingCode 标签） */
export function setDevRequestBranch(id: number, branch: string): Promise<{ branch: string }> {
  return http.post<{ branch: string }>('/api.php?r=devreqs/branch', { id, branch })
}

/**
 * 指定负责人（开发中心列表行内编辑；产品经理/管理员）。
 * memberId 为空且 memberName 为空 = 清除负责人；已同步 PingCode 的需求只改平台记录。
 */
export function setDevRequestAssignee(
  id: number,
  memberId: string,
  memberName: string,
): Promise<{ assigneeId: string; assigneeName: string; pingcodeSynced: boolean }> {
  return http.post<{ assigneeId: string; assigneeName: string; pingcodeSynced: boolean }>(
    '/api.php?r=devreqs/assignee',
    { id, memberId, memberName },
  )
}

/** 同步任务到 PingCode（开发工程师/管理员，支持批量；已同步的自动跳过）；可带弹窗字段 */
export function syncTaskDevRequest(
  ids: number[],
  fields?: PingcodeSyncFields,
): Promise<{ affected: number; skipped: number }> {
  return http.post<{ affected: number; skipped: number }>('/api.php?r=devreqs/sync-task', { ids, fields })
}

export type { Attachment, UploadResult }
