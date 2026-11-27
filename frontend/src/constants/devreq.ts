/** 需求管理模块 · 需求状态/优先级语义（颜色只在 token 层派生） */

import type { DevPriority, DevStatus } from '@/types'

/** 主流程四站（时间线顺序；已驳回/已取消为分支终态） */
export const DEV_STAGES: DevStatus[] = ['评审池', '需求池', '开发中心', '发布上线']

/**
 * 流转七站（时间线顺序）：评审池 → 需求池（等排期）→ 排期池（已定上线时间）
 * → 任务池（等领取）→ 开发中心（开发/领取任务）→ 验收中心（验收）→ 发布上线（终态）。
 *
 * 说明：排期池与任务池展示的是同一批「已排期」需求的两个视角
 * （排期池管上线时间，任务池给开发领任务），因此列表状态显示为「任务池」，
 * 「排期池」作为流程中的动作站点出现在详情页轨道上。
 * 「发布上线」即终态：验收中心点「上线」后需求处于该状态，不再有其它节点。
 */
export const DEV_FLOW_STAGES = [
  '评审池',
  '需求池',
  '排期池',
  '任务池',
  '开发中心',
  '验收中心',
  '发布上线',
] as const

/** 流转站点名（含分支终态与历史状态） */
export type DevFlowStage = (typeof DEV_FLOW_STAGES)[number] | '待发布' | '已驳回' | '已取消'

/**
 * 需求当前在第几站（-1 = 已取消，不展示轨道；已驳回停在第 0 站）。
 * 判据：需求池里有预计上线时间 = 已排期 → 直接落在「任务池」，排期池视为已完成。
 * 发布上线 = 最后一站（index 6）。
 */
export function devFlowIndex(r: { status: DevStatus; planReleaseDate?: string | null }): number {
  if (r.status === '已取消') return -1
  if (r.status === '已驳回' || r.status === '评审池') return 0
  if (r.status === '需求池') return r.planReleaseDate ? 3 : 1
  if (r.status === '开发中心') return 4
  if (r.status === '验收中心') return 5
  if (r.status === '发布上线') return 6
  // 历史状态（待发布）按已到验收中心处理，避免轨道回退
  if (r.status === '待发布') return 5
  return 0
}

/** 需求当前环节名（列表状态列、详情标签用） */
export function devFlowStageOf(r: { status: DevStatus; planReleaseDate?: string | null }): DevFlowStage {
  if (r.status === '已驳回' || r.status === '已取消') return r.status
  const i = devFlowIndex(r)
  return DEV_FLOW_STAGES[i] ?? r.status
}

/** 环节 → pill 样式类 */
export const DEV_FLOW_CLASS: Record<DevFlowStage, string> = {
  评审池: 'pill pill--yellow',
  需求池: 'pill pill--primary',
  排期池: 'pill pill--primary',
  任务池: 'pill pill--violet',
  开发中心: 'pill pill--pink',
  验收中心: 'pill pill--violet',
  待发布: 'pill pill--primary',
  发布上线: 'pill pill--green',
  已驳回: 'pill pill--red',
  已取消: 'pill pill--grey',
}

/** 环节 → el-tag 类型（详情页头部标签） */
export const DEV_FLOW_TAG: Record<DevFlowStage, DevTagType> = {
  评审池: 'warning',
  需求池: 'primary',
  排期池: 'primary',
  任务池: 'violet',
  开发中心: 'danger',
  验收中心: 'violet',
  待发布: 'primary',
  发布上线: 'success',
  已驳回: 'danger',
  已取消: 'grey',
}

/** 全部状态（列表筛选用；「待发布」仅历史数据保留，不再作为筛选入口） */
export const DEV_STATUS_OPTIONS: DevStatus[] = [
  '评审池',
  '需求池',
  '开发中心',
  '验收中心',
  '发布上线',
  '已驳回',
  '已取消',
]

/** 状态 → pill 样式类 */
export const DEV_STATUS_CLASS: Record<DevStatus, string> = {
  评审池: 'pill pill--yellow',
  需求池: 'pill pill--primary',
  开发中心: 'pill pill--pink',
  验收中心: 'pill pill--violet',
  待发布: 'pill pill--primary',
  发布上线: 'pill pill--green',
  已驳回: 'pill pill--red',
  已取消: 'pill pill--grey',
}

/** el-tag 类型；'grey' 为自定义哨兵（el-tag 无灰色类型，渲染时搭配 .tag--grey 覆盖保持灰色语义） */
export type DevTagType = 'primary' | 'success' | 'warning' | 'danger' | 'info' | 'grey' | 'violet'

/** 状态 → el-tag 类型（详情页头部标签等） */
export const DEV_STATUS_TAG: Record<DevStatus, DevTagType> = {
  评审池: 'warning',
  需求池: 'primary',
  开发中心: 'danger',
  验收中心: 'violet',
  待发布: 'primary',
  发布上线: 'success',
  已驳回: 'danger',
  已取消: 'grey',
}

/** 优先级 → el-tag 类型（详情页头部标签等） */
export const DEV_PRIORITY_TAG: Record<DevPriority, DevTagType> = {
  紧急: 'danger',
  高: 'warning',
  中: 'primary',
  低: 'grey',
}

/** 优先级 → pill 样式类（紧急红 / 高橙 / 中蓝 / 低灰，对齐方案语义色） */
export const DEV_PRIORITY_CLASS: Record<DevPriority, string> = {
  紧急: 'pill pill--red',
  高: 'pill pill--pink',
  中: 'pill pill--primary',
  低: 'pill pill--grey',
}

/** 优先级选项（提交页与筛选用） */
export const DEV_PRIORITY_OPTIONS: DevPriority[] = ['紧急', '高', '中', '低']

/** 主流程进行到第几站（已驳回/已取消由调用方单独处理） */
export function devStageIndex(status: DevStatus): number {
  return DEV_STAGES.indexOf(status)
}

/** 需求是否处于分支终态（详情页用） */
export function isDevBranchStatus(status: DevStatus): boolean {
  return status === '已驳回' || status === '已取消'
}
