import { ref } from 'vue'
import { useRoute, useRouter } from 'vue-router'
import { toRouteQuery, type RouteQuery } from '@/utils/listQuery'

/**
 * 列表页「URL 即状态」同步器。
 *
 * 背景：列表筛选/页码只存在组件内部，而列表页无 keep-alive（离开即销毁），
 * 浏览器「返回」落回的是不带参数的列表地址，重建后筛选与页码全部丢失。
 * 做法：load() 成功后把当前口径（筛选 / 排序 / 页码 / 每页条数）用
 * router.replace 写进本页自身的 query——不产生历史记录，但浏览器返回
 * 会落在这个带状态的地址上，挂载时 hydrate 即可原样还原。
 *
 * 配合 watch(route.query) 使用时的回声守卫：本页 replace 自己的 query 也会
 * 触发 watch，若不做区分会形成 load → replace → watch → load 的重复加载循环。
 * isSelfSync() 通过「上次同步内容的稳定序列化」比对来识别回声。
 */

/** 按键排序的稳定序列化：与键序无关，query 解析顺序不影响比较结果 */
function stableStringify(obj: Record<string, string>): string {
  const keys = Object.keys(obj).sort()
  return JSON.stringify(keys.map((k) => [k, obj[k]]))
}

/** query 值归一化为 Record<string, string>（数组取第一个字符串，其余丢弃） */
function queryToStringRecord(q: RouteQuery): Record<string, string> {
  const out: Record<string, string> = {}
  for (const [k, v] of Object.entries(q)) {
    if (typeof v === 'string') {
      out[k] = v
    } else if (Array.isArray(v)) {
      const first = v.find((x) => typeof x === 'string')
      if (typeof first === 'string') {
        out[k] = first
      }
    }
  }
  return out
}

export function useListQuerySync() {
  const route = useRoute()
  const router = useRouter()
  /** 上次本页同步出去的 query（稳定序列化）；'' = 尚未同步过 */
  const lastSynced = ref('')

  /**
   * 把列表当前状态写进本页 URL（跳过空值；与上次相同则不写）。
   * 在 load() 成功后调用：只在用户点查询/翻页/排序等触发加载时同步，
   * 输入过程中不同步，避免高频 replace。
   */
  function syncListQuery(state: Record<string, unknown>): void {
    const q = toRouteQuery(state)
    const flat = stableStringify(q)
    if (flat === lastSynced.value) {
      return
    }
    lastSynced.value = flat
    void router.replace({ query: q })
  }

  /**
   * watch(route.query) 的回声守卫：query 变化是否是本页自己 replace 的回声。
   * 是回声时调用方应跳过 hydrate + load（状态已是最新，无需重复加载）。
   */
  function isSelfSync(q: RouteQuery): boolean {
    return lastSynced.value !== '' && stableStringify(queryToStringRecord(q)) === lastSynced.value
  }

  return { syncListQuery, isSelfSync }
}
