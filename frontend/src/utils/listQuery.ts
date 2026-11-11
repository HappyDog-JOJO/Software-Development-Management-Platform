/**
 * 列表页状态 ↔ URL query 的读写工具。
 *
 * 背景：列表点进详情后，详情页的「返回列表」走浏览器历史回退；若列表状态只存在组件内部，
 * 组件重新挂载就会把筛选、排序和页码重置成默认值。
 * 做法：列表跳详情时把「本次列表口径」一起写进详情 URL（带 from=list + listPath），
 * 返回时列表页再从 query 还原（各列表页的 hydrateFromQuery）。
 */
export type RouteQuery = Record<string, unknown>

/** 读字符串参数（数组取第一个；空串按未提供处理） */
export function queryString(q: RouteQuery, key: string): string {
  const v = q[key]
  if (typeof v === 'string') {
    return v.trim()
  }
  if (Array.isArray(v)) {
    const first = v.find((x) => typeof x === 'string')
    return typeof first === 'string' ? first.trim() : ''
  }
  return ''
}

/** 读正整数参数（非正数/非法值按未提供处理） */
export function queryNumber(q: RouteQuery, key: string): number | undefined {
  const s = queryString(q, key)
  if (!s) {
    return undefined
  }
  const n = Number(s)
  return Number.isFinite(n) && n > 0 ? Math.floor(n) : undefined
}

/** 是否「从列表进入详情」：列表页据此决定要不要完整还原口径 */
export function isFromList(q: RouteQuery): boolean {
  return queryString(q, 'from') === 'list'
}

/** query 里是否含指定键中任一非空值（列表页判断「干净地址 = 菜单重进要重置」用） */
export function hasAnyQueryKey(q: RouteQuery, keys: readonly string[]): boolean {
  return keys.some((k) => queryString(q, k) !== '')
}

/** 把对象压成合法 query（跳过空值），供 router.push 使用 */
export function toRouteQuery(obj: Record<string, unknown>): Record<string, string> {
  const out: Record<string, string> = {}
  for (const [k, v] of Object.entries(obj)) {
    if (v === undefined || v === null || v === '') {
      continue
    }
    out[k] = String(v)
  }
  return out
}
