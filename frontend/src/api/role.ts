import { http } from './request'
import type { PageNode, RoleInfo } from '@/types'

/** 角色管理接口 */

export interface RoleListResult {
  roles: RoleInfo[]
  catalog: PageNode[]
}

/** 角色列表 + 可配置页面目录（管理员） */
export function fetchRoles(): Promise<RoleListResult> {
  return http.get<RoleListResult>('/api.php?r=roles/list')
}

export interface SaveRolePayload {
  code: string
  description: string
  pages: string[]
}

/** 保存角色说明与可查看页面（管理员） */
export function saveRole(payload: SaveRolePayload): Promise<null> {
  return http.post<null>('/api.php?r=roles/save', payload)
}

export interface MyPagesResult {
  pageKeys: string[]
  isAdmin: boolean
}

/** 当前登录用户的可查看页面（登录即可） */
export function fetchMyPages(): Promise<MyPagesResult> {
  return http.get<MyPagesResult>('/api.php?r=roles/mine')
}
