<script setup lang="ts">
/**
 * 需求详情页：环节步骤条 + 需求信息卡 + 流转时间线（样式与布局对齐问题详情页）。
 * - 顶部工具栏：上一条/下一条 + 返回列表 + 操作区（DevRequestActions 按角色与状态动态渲染）
 *   上一条/下一条跟随「从哪个列表进来」：列表页跳转时把筛选与排序写进 URL query，
 *   详情页据此在同一个列表里翻页（评审池=提交正序，其它=列表当时的分页顺序）
 * - 信息卡：头部标识区（编号/标签/时间戳）+ 左（元信息列表）+ 右（描述/附件）
 * - 时间线：系统流转记录 + 字段变更（改前→改后对比）+ 人工备注，最新在上
 */
import { computed, onMounted, ref, watch } from 'vue'
import { useRoute, useRouter } from 'vue-router'
import { ElMessage } from 'element-plus'
import { addDevRequestComment, fetchDevRequestNeighbors, getDevRequest, type DevNeighbors } from '@/api/devreq'
import {
  DEV_FLOW_STAGES,
  DEV_FLOW_TAG,
  DEV_PRIORITY_TAG,
  devFlowIndex,
  devFlowStageOf,
  type DevFlowStage,
  type DevTagType,
} from '@/constants/devreq'
import { logTypeClass } from '@/constants/issue'
import DevRequestActions from '@/components/DevRequestActions.vue'
import RoleTag from '@/components/RoleTag.vue'
import MoonLoader from '@/components/illustrations/MoonLoader.vue'
import { fmtDate, fmtDateTime, fmtSize, isImage } from '@/utils/format'
import { openAttachment } from '@/utils/attachment'
import type { DevAttachment, DevRequestDetail } from '@/types'

const route = useRoute()
const router = useRouter()

const loading = ref(false)
const detail = ref<DevRequestDetail | null>(null)
/** 上一条 / 下一条（跟随「从哪个列表进来」的顺序） */
const neighbors = ref<DevNeighbors | null>(null)
/** 已算过上下条的需求 id：详情内操作（评审、排期、认领…）会刷新详情，但不重算上下条 */
const neighborsForId = ref(0)

/** 列表口径：URL query 里带的筛选/排序参数（由列表页跳转时写入） */
const listScope = computed<Record<string, string>>(() => {
  const out: Record<string, string> = {}
  for (const [k, v] of Object.entries(route.query)) {
    if (typeof v === 'string' && v !== '') {
      out[k] = v
    }
  }
  return out
})

const reqId = computed(() => Number(route.params.id) || 0)

/**
 * 步骤条进度：按流转七站（评审池→需求池→排期池→任务池→开发中心→验收中心→发布上线）。
 * 已排期的需求池需求直接落在「任务池」；已驳回停在评审池；已取消（-1）不展示步骤条；
 * 发布上线 = 最后一站（devFlowIndex 返回 6，恰好越界一站 → 全站点亮）。
 */
const stepActive = computed(() => {
  if (!detail.value) return 0
  return devFlowIndex(detail.value)
})

/** 当前环节名：已排期待开发显示「任务池」，与列表状态列口径一致 */
const flowStage = computed<DevFlowStage>(() => (detail.value ? devFlowStageOf(detail.value) : '评审池'))
const isCancelled = computed(() => detail.value?.status === '已取消')
/** 评审驳回（作废；误驳可由管理员撤回）：时间线停在评审池，轨道高亮转为红色语义 */
const isRejected = computed(() => detail.value?.status === '已驳回')

/**
 * el-tag 属性助手：把「灰色哨兵」转成 info 类型 + 灰色覆盖类，
 * 其余类型原样传给 el-tag（避免直接在模板里做类型断言）。
 */
function tagProps(t: DevTagType): { type: 'primary' | 'success' | 'warning' | 'danger' | 'info'; class: string } {
  if (t === 'grey') {
    return { type: 'info', class: 'tag--grey' }
  }
  if (t === 'violet') {
    return { type: 'primary', class: 'tag--violet' }
  }
  return { type: t, class: '' }
}

async function load(): Promise<void> {
  if (!reqId.value) return
  loading.value = true
  try {
    detail.value = await getDevRequest(reqId.value)
    // 相邻需求：只在「进入详情 / 点了上一条下一条」时按列表口径算一次。
    // 需求在详情里被评审、排期、认领、撤回后状态会变，若跟着重算，
    // 上下条就会跳出进来时的那个列表——那不是用户要的。
    if (neighborsForId.value !== reqId.value) {
      neighbors.value = await fetchDevRequestNeighbors(reqId.value, listScope.value).catch(() => null)
      neighborsForId.value = reqId.value
    }
  } catch {
    detail.value = null
    neighbors.value = null
    neighborsForId.value = 0
  } finally {
    loading.value = false
  }
}

/**
 * 跳到上一条 / 下一条（同一状态内的相邻需求）。
 * 用 replace 而非 push：详情之间来回翻不加深历史，「返回列表」一步就能回到原列表。
 */
function goNeighbor(target: 'prev' | 'next'): void {
  const hit = neighbors.value?.[target]
  if (!hit) return
  // 保留列表口径，翻页后仍在同一个列表里
  void router.replace({ path: '/dev/reqs/' + hit.id, query: listScope.value })
}

/** 列表口径（去掉 listPath：那是本页用的，不该带回列表地址） */
function listQueryForList(): Record<string, string> {
  const out: Record<string, string> = {}
  for (const [k, v] of Object.entries(listScope.value)) {
    if (k !== 'listPath') {
      out[k] = v
    }
  }
  return out
}

/**
 * 返回列表：从列表进来的，直接把口径带回列表地址。
 * 不能只靠 router.back()：历史里存的是「点开前的列表地址」，本就没有参数，
 * 回退等于回到一个空筛选的列表；带上 query 跳回去，列表才能还原筛选与页码。
 */
function goBack(): void {
  const listPath = typeof route.query.listPath === 'string' ? route.query.listPath : ''
  if (route.query.from === 'list' && listPath) {
    void router.push({ path: listPath, query: listQueryForList() })
    return
  }
  // 非列表进入（如消息通知 / 新标签页直接打开详情）
  const state = window.history.state as { back?: string | null } | null
  if (state?.back) {
    router.back()
    return
  }
  void router.replace({ path: listPath || '/dev/mine', query: listQueryForList() })
}

/* —— 附件按场景分组 —— */
const sceneTitle: Record<string, string> = {
  submit: '需求附件',
  reject: '驳回说明附件',
  done: '完成凭证',
  release: '上线材料',
}

const groupedAtts = computed(() => {
  const groups: Array<{ scene: string; title: string; items: DevAttachment[] }> = []
  if (!detail.value) return groups
  const atts = detail.value.attachments
  for (const scene of ['submit', 'reject', 'done', 'release']) {
    const items = atts.filter((a) => a.scene === scene)
    if (items.length) {
      groups.push({ scene, title: sceneTitle[scene] ?? scene, items })
    }
  }
  return groups
})

/** 附件点击：图片弹窗预览（同组图片可切换），其他文档下载 */
function onAttachmentClick(att: DevAttachment, siblings: DevAttachment[]): void {
  void openAttachment(
    att.url,
    att.mimeType,
    att.name,
    siblings.filter((s2) => isImage(s2.mimeType, s2.name)).map((s2) => ({ url: s2.url, name: s2.name })),
  )
}

/* —— 流转时间线：系统日志 + 人工备注合并（最新在上） —— */
type TimelineRow = {
  key: string
  kind: 'log' | 'comment' | 'change'
  type: string
  account: string
  role: string
  content: string
  createdAt: string
  /** kind=change 时的字段差异 */
  diff?: Array<{ field: string; label: string; before: string; after: string }>
}

const timeline = computed<TimelineRow[]>(() => {
  if (!detail.value) return []
  const logs: TimelineRow[] = detail.value.logs.map((l) => ({
    key: 'log-' + l.id,
    kind: 'log',
    type: l.type,
    account: l.account,
    role: l.role,
    content: l.content,
    createdAt: l.createdAt,
  }))
  const comments: TimelineRow[] = (detail.value.comments ?? []).map((c) => ({
    key: 'cm-' + c.id,
    kind: 'comment',
    type: '备注',
    account: c.userName || c.account,
    role: c.role,
    content: c.content,
    createdAt: c.createdAt,
  }))

  // 字段变更：有新变更记录时，把它同一秒写入的那条「修改需求」日志隐藏，避免重复展示
  const changes = detail.value.changes ?? []
  const changeTimes = new Set(changes.map((c) => c.createdAt))
  const keptLogs = logs.filter((l) => !(l.type === '提交需求' && l.content.startsWith('修改需求') && changeTimes.has(l.createdAt)))
  const changeRows: TimelineRow[] = changes.map((c) => ({
    key: 'ch-' + c.id,
    kind: 'change',
    type: '修改需求',
    account: c.userName || c.account,
    role: c.role,
    content: c.fields,
    createdAt: c.createdAt,
    diff: c.items,
  }))
  // createdAt 是「Y-m-d H:i:s」字符串，字典序即时间序；同一秒内备注 > 变更 > 系统日志
  const weight = (k: TimelineRow['kind']): number => (k === 'comment' ? 0 : k === 'change' ? 1 : 2)
  return [...keptLogs, ...comments, ...changeRows].sort((a, b) => {
    if (a.createdAt === b.createdAt) {
      const w = weight(a.kind) - weight(b.kind)
      return w !== 0 ? w : a.key < b.key ? 1 : -1
    }
    return a.createdAt < b.createdAt ? 1 : -1
  })
})

/* —— 添加备注（任何能看这条需求的人都可以留言） —— */
const commentText = ref('')
const commentSubmitting = ref(false)

async function onAddComment(): Promise<void> {
  const text = commentText.value.trim()
  if (!text) {
    ElMessage.warning('请先写点内容')
    return
  }
  if (!reqId.value) return
  commentSubmitting.value = true
  try {
    await addDevRequestComment(reqId.value, text)
    commentText.value = ''
    ElMessage.success('备注已添加')
    await load()
  } finally {
    commentSubmitting.value = false
  }
}

onMounted(load)
watch(reqId, load)
</script>

<template>
  <div class="page">
    <!-- 顶部工具栏：返回列表 + 操作区（与问题详情页一致） -->
    <div class="page__actions page__actions--toolbar">
      <!-- 上一条 / 下一条：按当前所在环节的顺序翻（评审池=提交正序，其它=最新在前） -->
      <el-button-group v-if="detail" class="neighbor-group">
        <el-tooltip
          :content="neighbors?.prev ? '上一条：' + neighbors.prev.title : '已经是第一条'"
          placement="bottom"
          effect="light"
          :show-after="200"
        >
          <el-button :disabled="!neighbors?.prev" @click="goNeighbor('prev')">
            <el-icon><ArrowLeft /></el-icon>上一条
          </el-button>
        </el-tooltip>
        <el-tooltip
          :content="neighbors?.next ? '下一条：' + neighbors.next.title : '已经是最后一条'"
          placement="bottom"
          effect="light"
          :show-after="200"
        >
          <el-button :disabled="!neighbors?.next" @click="goNeighbor('next')">
            下一条<el-icon><ArrowRight /></el-icon>
          </el-button>
        </el-tooltip>
      </el-button-group>
      <span v-if="neighbors && neighbors.index > 0" class="neighbor-group__pos">第 {{ neighbors.index }} / {{ neighbors.total }} 条</span>

      <el-button @click="goBack">返回列表</el-button>
      <DevRequestActions v-if="detail" :req="detail" @refresh="load" />
    </div>

    <MoonLoader v-if="loading" text="正在加载需求详情…" />

    <template v-else-if="detail">
      <!-- 环节进度：轻量阶段轨道（小圆点 + 细连线，当前环节高亮；替代默认 el-steps 的大图标样式） -->
      <div v-if="!isCancelled" class="moon-card steps-card">
        <div class="stage-rail">
          <template v-for="(s, i) in DEV_FLOW_STAGES" :key="s">
            <div
              class="stage-rail__stop"
              :class="{
                'is-done': i < stepActive,
                'is-current': i === stepActive && !isRejected,
                'is-rejected': i === stepActive && isRejected,
              }"
            >
              <span class="stage-rail__dot" aria-hidden="true" />
              <span class="stage-rail__name">{{ s }}</span>
            </div>
            <span
              v-if="i < DEV_FLOW_STAGES.length - 1"
              class="stage-rail__line"
              :class="{ 'is-done': i < stepActive }"
              aria-hidden="true"
            />
          </template>
          <span v-if="isRejected" class="pill pill--red stage-rail__rejected">已驳回</span>
        </div>
        <div v-if="isRejected" class="stage-rail__hint">需求未通过评审，如仍需要可重新提交新需求；如属误驳，管理员可点「撤回」撤销驳回</div>
      </div>
      <el-alert v-else type="info" :closable="false" title="该需求已被提交人取消" />

      <!-- 需求信息卡：头部标识区 + 左（元信息）+ 右（描述/附件） -->
      <div class="moon-card moon-card--moonlit issue-card">
        <div class="issue-head">
          <div class="issue-head__main">
            <div class="issue-head__titleline">
              <span class="issue-head__title">{{ detail.title }}</span>
              <span class="issue-head__no">{{ detail.reqNo }}</span>
            </div>
            <div class="issue-head__tags">
              <el-tag v-bind="tagProps(DEV_FLOW_TAG[flowStage])" effect="light" size="small">
                {{ flowStage }}
              </el-tag>
              <el-tag v-bind="tagProps(DEV_PRIORITY_TAG[detail.priority])" effect="light" size="small">
                {{ detail.priority }}
              </el-tag>
              <el-tag type="primary" effect="light" size="small">{{ detail.moduleName || '未分类' }}</el-tag>
              <el-tooltip
                v-if="detail.reviewPending"
                :content="`待定备注：${detail.reviewComment || ''}`"
                placement="top"
                effect="light"
                :show-after="200"
              >
                <el-tag type="warning" effect="light" size="small">待定</el-tag>
              </el-tooltip>
            </div>
          </div>
          <div class="issue-head__aside">
            <div class="issue-head__stamp">
              <span class="issue-head__stamp-label">提交时间</span>
              <span class="issue-head__stamp-value">{{ fmtDateTime(detail.createdAt) }}</span>
            </div>
            <div class="issue-head__stamp">
              <span class="issue-head__stamp-label">最近更新</span>
              <span class="issue-head__stamp-value">{{ detail.updatedAt ? fmtDateTime(detail.updatedAt) : '—' }}</span>
            </div>
          </div>
        </div>

        <div class="issue-body">
          <aside class="issue-body__side">
            <div class="meta-list">
              <div class="meta-row">
                <span class="meta-row__label">提交人</span>
                <span class="meta-row__value">{{ detail.submitterName }}<template v-if="detail.submitterPhone">（{{ detail.submitterPhone }}）</template><span v-if="detail.submitterAccount && detail.submitterAccount !== detail.submitterName" class="meta-row__sub">{{ detail.submitterAccount }}</span></span>
              </div>
              <div class="meta-row">
                <span class="meta-row__label">提交部门</span>
                <span class="meta-row__value">{{ detail.submitterDepartmentName || '未分配部门' }}</span>
              </div>
              <div class="meta-row">
                <span class="meta-row__label">所属模块</span>
                <span class="meta-row__value">{{ detail.moduleName || '—' }}</span>
              </div>
              <div class="meta-row">
                <span class="meta-row__label">进入开发</span>
                <span class="meta-row__value">{{ detail.battleAt ? fmtDateTime(detail.battleAt) : '待开发' }}</span>
              </div>
              <div class="meta-row">
                <span class="meta-row__label">评审人</span>
                <span class="meta-row__value">{{ detail.reviewerName || '待评审' }}</span>
              </div>
              <div v-if="detail.reviewedAt" class="meta-row">
                <span class="meta-row__label">评审时间</span>
                <span class="meta-row__value">{{ fmtDateTime(detail.reviewedAt) }}</span>
              </div>
              <div v-if="detail.reviewComment" class="meta-row">
                <span class="meta-row__label">评审意见</span>
                <span class="meta-row__value">{{ detail.reviewComment }}</span>
              </div>
              <!-- 预计上线时间：在排期池排期后才有值；撤回时会一并清空 -->
              <div v-if="detail.planReleaseDate" class="meta-row">
                <span class="meta-row__label">预计上线</span>
                <span class="meta-row__value">{{ fmtDate(detail.planReleaseDate) }}<span v-if="detail.planReleaseBy" class="meta-row__sub">排期人：{{ detail.planReleaseBy }}</span></span>
              </div>
              <!-- 开发完成时间：开发中心点「开发完成」送验后才有值 -->
              <div v-if="detail.devDoneAt" class="meta-row">
                <span class="meta-row__label">开发完成</span>
                <span class="meta-row__value">{{ fmtDateTime(detail.devDoneAt) }}</span>
              </div>
              <div class="meta-row">
                <span class="meta-row__label">上线时间</span>
                <span class="meta-row__value">{{ detail.releasedAt ? fmtDateTime(detail.releasedAt) : '未上线' }}</span>
              </div>
              <div v-if="detail.releasedBy" class="meta-row">
                <span class="meta-row__label">发布人</span>
                <span class="meta-row__value">{{ detail.releasedBy }}</span>
              </div>
            </div>
          </aside>

          <div class="issue-body__main">
            <div class="info-desc">
              <div class="info-desc__label">需求描述</div>
              <div class="info-desc__body">{{ detail.description }}</div>
            </div>

            <!-- 附件（按场景分组，chip 样式与问题详情一致） -->
            <div v-for="g in groupedAtts" :key="g.scene" class="info-attachments">
              <div class="info-attachments__label">{{ g.title }}（{{ g.items.length }} 个）</div>
              <div class="attachment-list">
                <a
                  v-for="a in g.items"
                  :key="a.id"
                  class="attachment-chip"
                  :href="a.url"
                  :class="{ 'is-image': isImage(a.mimeType, a.name) }"
                  :title="isImage(a.mimeType, a.name) ? '点击查看图片' : '点击下载文件'"
                  @click.prevent="onAttachmentClick(a, g.items)"
                >
                  <span class="attachment-chip__icon" aria-hidden="true">{{ isImage(a.mimeType, a.name) ? 'IMG' : 'FILE' }}</span>
                  <span class="attachment-chip__name cell-ellipsis">{{ a.name }}</span>
                  <span class="attachment-chip__size">{{ fmtSize(a.size) }}</span>
                  <span class="attachment-chip__act">{{ isImage(a.mimeType, a.name) ? '查看' : '下载' }}</span>
                </a>
              </div>
            </div>
          </div>
        </div>
      </div>

      <!-- 流转时间线（最新在上，样式与问题详情的处理记录一致） -->
      <div class="moon-card">
        <div class="section-title">
          流转时间线
          <span class="section-title__hint">系统流转记录 + 人工备注，最新在上</span>
        </div>

        <!-- 添加备注：随时补充说明 / 答疑 / 结论，所有人可见（沟通留痕） -->
        <div class="comment-box">
          <el-input
            v-model="commentText"
            type="textarea"
            :rows="3"
            maxlength="1000"
            show-word-limit
            placeholder="补充说明、答疑、结论都可以写在这里（如：这个需求先按方案 A 做，细节已和客户确认）"
            @keydown.ctrl.enter="onAddComment"
          />
          <div class="comment-box__actions">
            <span class="comment-box__tip">Ctrl + Enter 快速发送；备注会出现在下方时间线，提交人与开发都能看到</span>
            <el-button type="primary" :loading="commentSubmitting" @click="onAddComment">发送备注</el-button>
          </div>
        </div>

        <el-timeline v-if="timeline.length" class="record-timeline">
          <el-timeline-item
            v-for="(l, idx) in timeline"
            :key="l.key"
            :timestamp="fmtDateTime(l.createdAt)"
            placement="top"
            :hollow="idx !== 0"
          >
            <div
              class="record"
              :class="{ 'is-latest': idx === 0, 'is-comment': l.kind === 'comment', 'is-change': l.kind === 'change' }"
            >
              <div class="record__head">
                <span :class="l.kind === 'comment' ? 'pill pill--green' : logTypeClass(l.type)">{{ l.type }}</span>
                <span class="num-strong">{{ l.account }}</span>
                <RoleTag :role="l.role" />
                <span v-if="l.kind === 'change'" class="pill pill--yellow">变更了 {{ l.diff?.length }} 个字段</span>
              </div>

              <!-- 字段变更：逐字段展示 改前 → 改后 -->
              <div v-if="l.kind === 'change' && l.diff?.length" class="diff">
                <div v-for="d in l.diff" :key="d.field" class="diff__row">
                  <div class="diff__label">{{ d.label }}</div>
                  <div class="diff__body">
                    <div class="diff__before">
                      <span class="diff__tag diff__tag--before">改前</span>
                      <span class="diff__text">{{ d.before || '（空）' }}</span>
                    </div>
                    <div class="diff__after">
                      <span class="diff__tag diff__tag--after">改后</span>
                      <span class="diff__text">{{ d.after || '（空）' }}</span>
                    </div>
                  </div>
                </div>
              </div>
              <div v-else class="record__body">{{ l.content }}</div>
            </div>
          </el-timeline-item>
        </el-timeline>
        <div v-else class="subs-empty">暂无流转记录</div>
      </div>
    </template>

    <div v-else-if="!loading" class="subs-empty">需求不存在或不在您的可见范围</div>
  </div>
</template>

<style scoped>
/* 上一条 / 下一条 + 位置提示 */
.neighbor-group {
  margin-right: 4px;
}

.neighbor-group__pos {
  margin-right: 12px;
  font-size: 12px;
  color: var(--color-text-secondary);
  font-variant-numeric: tabular-nums;
}

/* 环节进度轨道：小圆点 + 细连线（与页面 pill 体系同风格）
 * 已过的环节实心主色圆点 + 主色连线；当前环节圆点带光晕；未到环节灰色空心点 */
.steps-card {
  padding: 16px 24px;
}

.stage-rail {
  display: flex;
  align-items: center;
  gap: 0;
  flex-wrap: wrap;
  row-gap: 10px;
}

.stage-rail__stop {
  display: inline-flex;
  align-items: center;
  gap: 8px;
  flex: 0 0 auto;
}

.stage-rail__dot {
  width: 9px;
  height: 9px;
  border-radius: 50%;
  background: var(--color-bg-container);
  border: 2px solid var(--color-border);
  box-sizing: border-box;
  transition: all var(--transition-base);
}

.stage-rail__name {
  font-size: 13.5px;
  color: var(--color-text-secondary);
  white-space: nowrap;
  transition: color var(--transition-base);
}

/* 已走过的环节：实心主色 + 深色文字 */
.stage-rail__stop.is-done .stage-rail__dot {
  background: var(--color-primary);
  border-color: var(--color-primary);
}

.stage-rail__stop.is-done .stage-rail__name {
  color: var(--color-text-regular);
}

/* 当前环节：圆点放大带光晕 + 主色加粗文字 */
.stage-rail__stop.is-current .stage-rail__dot {
  background: var(--color-primary);
  border-color: var(--color-primary);
  box-shadow: 0 0 0 4px var(--color-primary-tint);
}

.stage-rail__stop.is-current .stage-rail__name {
  color: var(--color-primary);
  font-weight: 600;
}

/* 评审驳回：当前环节转红色语义 */
.stage-rail__stop.is-rejected .stage-rail__dot {
  background: var(--color-danger);
  border-color: var(--color-danger);
  box-shadow: 0 0 0 4px var(--color-danger-tint);
}

.stage-rail__stop.is-rejected .stage-rail__name {
  color: var(--color-danger);
  font-weight: 600;
}

.stage-rail__rejected {
  margin-left: 12px;
}

.stage-rail__hint {
  margin-top: 10px;
  padding-top: 10px;
  border-top: 1px dashed var(--color-border-light);
  font-size: 12px;
  color: var(--color-danger);
}

/* 连线：细线 + 圆角，未走过与已走过两种色 */
.stage-rail__line {
  flex: 1 1 24px;
  min-width: 24px;
  height: 2px;
  margin: 0 10px;
  border-radius: 2px;
  background: var(--color-border-light);
}

.stage-rail__line.is-done {
  background: var(--color-primary-soft);
}

/* 信息卡：头部标识区（与问题详情页一致） */
.issue-card {
  padding: 0;
  overflow: hidden;
}

.issue-head {
  display: flex;
  align-items: flex-start;
  justify-content: space-between;
  gap: 16px;
  padding: 20px 24px;
  background: linear-gradient(135deg, var(--color-moonlight) 0%, var(--color-bg-container) 78%);
  border-bottom: 1px solid var(--color-border-divider);
}

.issue-head__main {
  min-width: 0;
}

.issue-head__titleline {
  display: flex;
  align-items: baseline;
  gap: 10px;
  flex-wrap: wrap;
  min-width: 0;
}

.issue-head__title {
  font-size: 20px;
  font-weight: 600;
  line-height: 1.3;
  color: var(--color-text-primary);
  word-break: break-word;
}

.issue-head__no {
  font-family: var(--font-mono, monospace);
  font-size: 13px;
  color: var(--color-text-secondary);
  font-variant-numeric: tabular-nums;
  white-space: nowrap;
}

.issue-head__tags {
  display: flex;
  align-items: center;
  flex-wrap: wrap;
  gap: 8px;
  margin-top: 10px;
}

/* 灰色语义 tag（el-tag 无 grey 类型，用 info 类型 + 本类覆盖为灰蓝色） */
.issue-head__tags :deep(.tag--grey) {
  --el-tag-bg-color: var(--color-greyblue-tint);
  --el-tag-border-color: transparent;
  --el-tag-text-color: #5d688e;
}

/* 紫色语义 tag（任务池：已排期待开发） */
.issue-head__tags :deep(.tag--violet) {
  --el-tag-bg-color: #f2eefb;
  --el-tag-border-color: transparent;
  --el-tag-text-color: #6b4fa8;
}

.issue-head__aside {
  display: flex;
  gap: 24px;
  flex: 0 0 auto;
}

.issue-head__stamp {
  display: flex;
  flex-direction: column;
  gap: 4px;
  text-align: right;
}

.issue-head__stamp-label {
  font-size: 12px;
  color: var(--color-text-placeholder);
}

.issue-head__stamp-value {
  font-size: 13px;
  color: var(--color-text-regular);
  font-variant-numeric: tabular-nums;
  white-space: nowrap;
}

/* 信息卡：主体两栏 */
.issue-body {
  display: flex;
  align-items: stretch;
  gap: 24px;
  padding: 20px 24px;
}

.issue-body__main {
  flex: 1 1 auto;
  min-width: 0;
}

.issue-body__side {
  flex: 0 0 264px;
  border-right: 1px solid var(--color-border-divider);
  padding-right: 24px;
}

.meta-list {
  display: flex;
  flex-direction: column;
}

.meta-row {
  display: flex;
  align-items: baseline;
  gap: 10px;
  padding: 8px 0;
  font-size: 13.5px;
}

.meta-row + .meta-row {
  border-top: 1px dashed var(--color-border-light);
}

.meta-row__label {
  flex: 0 0 auto;
  width: 4.5em;
  color: var(--color-text-secondary);
}

.meta-row__value {
  flex: 1 1 auto;
  min-width: 0;
  color: var(--color-text-primary);
  text-align: left;
  word-break: break-word;
}

.meta-row__sub {
  margin-left: 6px;
  font-size: 12px;
  color: var(--color-text-placeholder);
}

.mono {
  font-family: var(--font-mono, monospace);
  font-size: 12.5px;
}

/* 窄屏：侧栏折到下方，去掉分隔线 */
@media (max-width: 1180px) {
  .issue-body {
    flex-direction: column;
  }

  .issue-body__side {
    flex: 1 1 auto;
    border-right: none;
    border-bottom: 1px solid var(--color-border-divider);
    padding-right: 0;
    padding-bottom: 16px;
  }
}

/* 描述说明块 */
.info-desc__label {
  font-size: 13px;
  color: var(--color-text-secondary);
  margin-bottom: 6px;
}

.info-desc--spaced {
  margin-top: 16px;
}

.info-desc__body {
  padding: 12px 14px;
  border-radius: var(--radius-control);
  background: var(--color-bg-sub);
  font-size: 14px;
  line-height: 1.7;
  color: var(--color-text-primary);
  white-space: pre-wrap;
  word-break: break-word;
}

/* 附件分组 */
.info-attachments {
  margin-top: 16px;
}

.info-attachments__label {
  font-size: 13px;
  color: var(--color-text-secondary);
  margin-bottom: 8px;
}

.attachment-list {
  display: flex;
  flex-wrap: wrap;
  gap: 8px;
  margin-top: 8px;
}

.attachment-chip {
  display: inline-flex;
  align-items: center;
  gap: 6px;
  max-width: 300px;
  padding: 5px 10px;
  border: 1px solid var(--color-border);
  border-radius: var(--radius-pill);
  background: var(--color-bg-container);
  color: var(--color-text-regular);
  font-size: 12px;
  cursor: pointer;
  transition: all var(--transition-base);
}

.attachment-chip:hover {
  border-color: var(--color-primary-soft);
  background: var(--color-primary-tint);
  color: var(--color-primary);
}

.attachment-chip__icon {
  font-size: 9px;
  font-weight: 700;
  color: var(--color-primary);
  flex: 0 0 auto;
}

.attachment-chip__name {
  max-width: 180px;
}

.attachment-chip__size {
  color: var(--color-text-placeholder);
  flex: 0 0 auto;
}

.attachment-chip__act {
  flex: 0 0 auto;
  padding: 0 7px;
  border-radius: var(--radius-pill);
  background: var(--color-primary-tint);
  color: var(--color-primary);
  font-size: 11px;
  line-height: 17px;
}

.attachment-chip.is-image .attachment-chip__act {
  background: var(--color-accent-tint);
  color: #c4638b;
}

/* 时间线记录块（与问题详情的处理记录一致） */
.record {
  padding: 12px 14px;
  border-radius: var(--radius-control);
  background: var(--color-bg-sub);
  border: 1px solid transparent;
}

.record.is-latest {
  background: var(--color-primary-tint);
  border-color: rgba(124, 140, 228, 0.24);
}

/* 人工备注：与系统流转记录区分开（左侧一条淡绿竖线） */
.record.is-comment {
  background: rgba(122, 196, 152, 0.1);
  border-left: 3px solid rgba(122, 196, 152, 0.65);
}

/* 变更记录：逐字段 diff */
.record.is-change {
  background: rgba(255, 214, 122, 0.12);
  border-left: 3px solid rgba(232, 178, 64, 0.7);
}

.diff {
  margin-top: 8px;
  display: flex;
  flex-direction: column;
  gap: 8px;
}

.diff__row {
  display: flex;
  gap: 10px;
  font-size: 13px;
}

.diff__label {
  flex: 0 0 68px;
  color: var(--color-text-secondary);
  padding-top: 2px;
}

.diff__body {
  flex: 1;
  min-width: 0;
  display: flex;
  flex-direction: column;
  gap: 4px;
}

.diff__before,
.diff__after {
  display: flex;
  gap: 6px;
  align-items: flex-start;
  line-height: 1.65;
}

.diff__tag {
  flex: 0 0 auto;
  padding: 0 6px;
  border-radius: var(--radius-pill);
  font-size: 11px;
  line-height: 18px;
}

.diff__tag--before {
  background: rgba(232, 108, 108, 0.14);
  color: #c0504d;
  text-decoration: none;
}

.diff__tag--after {
  background: rgba(122, 196, 152, 0.18);
  color: #3d8f63;
}

.diff__text {
  flex: 1;
  min-width: 0;
  white-space: pre-wrap;
  word-break: break-word;
  color: var(--color-text-primary);
}

/* 改前：淡红底 + 删除线（长描述也能看出是旧内容） */
.diff__before .diff__text {
  color: #a94442;
  background: rgba(232, 108, 108, 0.08);
  text-decoration: line-through;
  text-decoration-color: rgba(169, 68, 66, 0.45);
  border-radius: 4px;
  padding: 0 4px;
}

/* 改后：淡绿底 */
.diff__after .diff__text {
  color: #2f7a52;
  background: rgba(122, 196, 152, 0.1);
  border-radius: 4px;
  padding: 0 4px;
}

/* 添加备注输入区 */
.comment-box {
  margin-bottom: 16px;
  padding: 12px;
  border-radius: var(--radius-control);
  background: var(--color-bg-sub);
  border: 1px dashed rgba(124, 140, 228, 0.3);
}

.comment-box__actions {
  display: flex;
  align-items: center;
  gap: 12px;
  margin-top: 8px;
}

.comment-box__tip {
  font-size: 12px;
  color: var(--color-text-secondary);
  flex: 1;
  min-width: 0;
}

.record__head {
  display: flex;
  align-items: center;
  flex-wrap: wrap;
  gap: 8px;
  font-size: 13px;
}

.record__body {
  margin-top: 8px;
  font-size: 13.5px;
  line-height: 1.7;
  color: var(--color-text-primary);
  white-space: pre-wrap;
  word-break: break-word;
}

.subs-empty {
  padding: 18px 0;
  text-align: center;
  font-size: 12.5px;
  color: var(--color-text-secondary);
}
</style>