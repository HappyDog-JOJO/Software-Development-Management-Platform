<script setup lang="ts">
/**
 * 需求操作组件：按「角色 + 需求状态」动态渲染操作按钮与弹窗。
 * 列表页与详情页共用；操作成功后 emit('refresh') 让父级重新拉数据。
 * 覆盖动作：评审通过（备注选填，可写验收标准/范围说明）/ 待定（备注必填，暂留评审池）/ 驳回（备注必填；误驳可由管理员撤回）、
 *           开发（任务池 → 开发中心，仅管理员指定）、领取任务（开发中心抽奖，见 DevDrawDialog）、
 *           开发完成（开发中心 → 验收中心，开发工程师/管理员）、上线（验收中心 → 发布上线终态）、
 *           修改/删除（提交人本人评审池 / 管理员未发布上线全部）。
 * link：列表内传 true → 文字按钮（与各列表页操作列一致）；详情页不传 → 实心按钮。
 */
import { computed, reactive, ref } from 'vue'
import { ElMessage, ElMessageBox } from 'element-plus'
import { useAuthStore } from '@/stores/auth'
import { useDictStore } from '@/stores/dict'
import {
  battlePublishDevRequest,
  deleteDevRequest,
  devDoneDevRequest,
  developDevRequest,
  getDevRequest,
  reviewDevRequest,
  updateDevRequest,
  withdrawDevRequest,
  type DevAttachmentPayload,
} from '@/api/devreq'
import { canDevReq, canReviewReq, isAdmin } from '@/constants/user'
import AttachmentUpload from '@/components/AttachmentUpload.vue'
import PingcodeSyncDialog from '@/components/PingcodeSyncDialog.vue'
import { DEV_PRIORITY_OPTIONS } from '@/constants/devreq'
import type { Attachment, DevPriority, DevRequest, DevStatus } from '@/types'

const props = defineProps<{ req: DevRequest; link?: boolean }>()
const emit = defineEmits<{ (e: 'refresh'): void }>()

const auth = useAuthStore()
const dict = useDictStore()

const admin = computed(() => isAdmin(auth.user?.roles))
const isSubmitter = computed(() => props.req.submitterId === auth.user?.id)

/**
 * 按钮形态两套；颜色统一为系统约定：常规动作 primary、销毁性动作 danger。
 * - 列表内（link=true）：文字按钮，同各列表页操作列的写法；
 * - 详情页（不传 link）：实心按钮，同问题详情页操作区。
 */
const btnPrimary = computed(() =>
  props.link
    ? { link: true, type: 'primary' as const }
    : { size: 'small' as const, type: 'primary' as const },
)
const btnDanger = computed(() =>
  props.link
    ? { link: true, type: 'danger' as const }
    : { size: 'small' as const, type: 'danger' as const, plain: true },
)

/* —— 按钮显隐 —— */
const showReview = computed(
  () => props.req.status === '评审池' && canReviewReq(auth.user?.roles),
)
/**
 * 开发（任务池指定开发进入开发中心）：仅管理员。
 * 普通开发工程师不再自行挑任务，改为在开发中心「领取任务」（抽奖，见 DevDrawDialog）。
 * 只有已在「排期池」排期的需求才在任务池里可指定；需求池（未排期）不出现该按钮，
 * 与后端 devreqs/develop 的校验保持一致。
 */
const showDevelop = computed(
  () =>
    props.req.status === '需求池' &&
    !!props.req.planReleaseDate &&
    admin.value,
)
/** 开发中心「开发完成」：送入验收中心（开发工程师 或 管理员） */
const showDevDone = computed(
  () => props.req.status === '开发中心' && canDevReq(auth.user?.roles),
)
/** 验收中心「上线」：正式发布（开发工程师 或 管理员） */
const showAcceptPublish = computed(
  () => props.req.status === '验收中心' && canDevReq(auth.user?.roles),
)
/** 同步任务到 PingCode：与开发完成同权限（开发工程师/管理员），仅开发中心且尚未同步。
 *  同步成功后操作栏不再显示同步相关内容（任务编号与链接由列表「PingCode」列承载）。 */
const showSyncTask = computed(
  () =>
    props.req.status === '开发中心' &&
    canDevReq(auth.user?.roles) &&
    !props.req.pingcodeTaskId,
)
/**
 * 修改/删除：管理员可删「未发布上线」的全部（含已驳回/已取消）；提交人本人仅限自己的评审池需求。
 * （v2.24.0 放宽：此前仅评审池可删；发布上线终态始终不可删——历史成果留痕。）
 */
const showEdit = computed(
  () => props.req.status === '评审池' && (admin.value || isSubmitter.value),
)
const showDelete = computed(
  () =>
    (admin.value && props.req.status !== '发布上线') ||
    (isSubmitter.value && props.req.status === '评审池'),
)

/* —— 撤回（仅管理员）：把处理进度退回上一步（正向流程退一步；已驳回可撤销回到评审池；已取消不可撤回） —— */
/** 当前状态 → 撤回后退回的目标环节（不在映射内表示不可撤回） */
const WITHDRAW_TARGET: Partial<Record<DevStatus, DevStatus>> = {
  需求池: '评审池',
  开发中心: '需求池',
  验收中心: '开发中心',
  发布上线: '验收中心',
  已驳回: '评审池',
}
const withdrawTarget = computed(() => WITHDRAW_TARGET[props.req.status])
/** 管理员可见撤回按钮：状态存在可退回的目标环节（含已驳回 → 评审池） */
const showWithdraw = computed(() => admin.value && !!withdrawTarget.value)
const hasActions = computed(
  () =>
    showReview.value ||
    showDevelop.value ||
    showDevDone.value ||
    showAcceptPublish.value ||
    showSyncTask.value ||
    showEdit.value ||
    showWithdraw.value,
)

/* —— 简单确认类动作 —— */
const busy = ref(false)

async function onDevelop(): Promise<void> {
  await ElMessageBox.confirm(
    `确定将需求「${props.req.title}」指定给开发吗？确认后进入开发中心。`,
    '指定开发',
    { confirmButtonText: '确定', cancelButtonText: '取消', type: 'info' },
  )
  busy.value = true
  try {
    await developDevRequest(props.req.id)
    ElMessage.success('已进入开发中心')
    emit('refresh')
  } finally {
    busy.value = false
  }
}

async function onDelete(): Promise<void> {
  // 已同步到 PingCode：删除会一并删除工作项（删失败则整个删除中止）
  const pcHint = props.req.pingcodeTaskId
    ? `该需求已同步到 PingCode（${props.req.pingcodeTaskNo || '工作项'}），删除会一并删除该 PingCode 工作项（不可恢复）。`
    : ''
  await ElMessageBox.confirm(
    `确定删除需求「${props.req.title}」吗？附件会一并删除，且无法恢复。${pcHint}`,
    '删除需求',
    { confirmButtonText: '确定删除', cancelButtonText: '再想想', type: 'warning' },
  )
  busy.value = true
  try {
    await deleteDevRequest(props.req.id)
    ElMessage.success('需求已删除')
    emit('refresh')
  } finally {
    busy.value = false
  }
}

/* —— 弹窗通用 —— */
const dialogVisible = ref(false)
const submitting = ref(false)
/** 当前打开的弹窗：修改 / 驳回 */
const dialogKind = ref<'edit' | 'reject'>('reject')
const toPayload = (list: Attachment[]): DevAttachmentPayload[] =>
  list.map((a) => ({ url: a.url, name: a.name, size: a.size, mimeType: a.mimeType }))

/* —— 修改需求（评审前；表单与需求提交页一致，附件回填原提交附件） —— */
/** 说明：不包含优先级（提交后由评审委员/产品经理在列表调整，修改保存不覆盖） */
const editForm = reactive({
  title: '',
  moduleId: undefined as number | undefined,
  description: '',
  attachments: [] as Attachment[],
})
/** 编辑期间模块字典停用了原模块时，仍要能显示原模块名 */
const editModuleFallback = ref('')
/** 原提交附件是否已回填：回填失败时提交不带 attachments，后端保持原附件不动 */
const editAttsLoaded = ref(true)

function openEdit(): void {
  editForm.title = props.req.title
  editForm.moduleId = props.req.moduleId ?? undefined
  editForm.description = props.req.description
  editForm.attachments = []
  editModuleFallback.value = props.req.moduleName || ''
  dialogKind.value = 'edit'
  dialogVisible.value = true
  void dict.load()
  // 回填原提交附件（列表接口不带附件明细，按需拉详情）
  editAttsLoaded.value = false
  void getDevRequest(props.req.id)
    .then((detail) => {
      if (dialogKind.value !== 'edit' || !dialogVisible.value) {
        return
      }
      editForm.attachments = detail.attachments
        .filter((a) => a.scene === 'submit')
        .map((a) => ({ id: a.id, url: a.url, name: a.name, size: a.size, mimeType: a.mimeType }))
      editAttsLoaded.value = true
    })
    .catch(() => {
      // 拉取失败：保持未回填，提交时不带 attachments，原附件不会被误删
      editAttsLoaded.value = false
    })
}

async function onEditSubmit(): Promise<void> {
  if (editForm.title.trim().length < 4) {
    ElMessage.warning('需求标题至少 4 个字')
    return
  }
  if (!editForm.moduleId) {
    ElMessage.warning('请选择所属模块')
    return
  }
  if (!editForm.description.trim()) {
    ElMessage.warning('请填写需求描述')
    return
  }
  submitting.value = true
  try {
    await updateDevRequest(props.req.id, {
      title: editForm.title.trim(),
      description: editForm.description.trim(),
      moduleId: editForm.moduleId,
      // 编辑表单不含优先级：不传该字段，后端保留列表内已调整的值
      // 回填失败时不传 attachments，后端保持原附件不动
      attachments: editAttsLoaded.value ? toPayload(editForm.attachments) : undefined,
    })
    ElMessage.success('需求已修改')
    dialogVisible.value = false
    emit('refresh')
  } finally {
    submitting.value = false
  }
}

/* —— 评审弹窗：通过（备注选填）/ 待定 / 驳回（后两者备注必填）
 *    通过也要能写备注：验收标准、范围说明、需要开发注意的点，都记在 review_comment 上，
 *    详情页「评审意见」会展示，提交人与开发也能看到。 —— */
/** 评审通过时可同时定优先级（进需求池按优先级排序，评审时定更顺手） */
const rejectForm = reactive({
  comment: '',
  attachments: [] as Attachment[],
  priority: props.req.priority as DevPriority,
})
/** 当前弹窗是评审通过 / 评审驳回 / 评审待定 */
const rejectMode = ref<'pass' | 'reject' | 'pending'>('reject')

function openReview(mode: 'pass' | 'reject' | 'pending'): void {
  rejectMode.value = mode
  rejectForm.comment = ''
  rejectForm.attachments = []
  // 默认沿用当前优先级（列表里调过的值也带过来）
  rejectForm.priority = props.req.priority
  dialogKind.value = 'reject'
  dialogVisible.value = true
}

/** 弹窗确定按钮统一分发 */
function onDialogSubmit(): void {
  if (dialogKind.value === 'edit') {
    void onEditSubmit()
  } else {
    void onRejectSubmit()
  }
}

async function onRejectSubmit(): Promise<void> {
  // 通过：备注选填；待定/驳回：备注必填
  if (rejectMode.value !== 'pass' && !rejectForm.comment.trim()) {
    ElMessage.warning(rejectMode.value === 'pending' ? '请填写待定备注' : '请填写驳回原因')
    return
  }
  submitting.value = true
  try {
    if (rejectMode.value === 'pass') {
      await reviewDevRequest(props.req.id, '通过', {
        comment: rejectForm.comment.trim(),
        priority: rejectForm.priority,
      })
      ElMessage.success('评审通过，需求已进入需求池')
    } else if (rejectMode.value === 'pending') {
      await reviewDevRequest(props.req.id, '待定', { comment: rejectForm.comment.trim() })
      ElMessage.success('已标记待定，需求保留在评审池')
    } else {
      await reviewDevRequest(props.req.id, '驳回', {
        comment: rejectForm.comment.trim(),
        attachments: toPayload(rejectForm.attachments),
      })
      ElMessage.success('已驳回，该需求已作废（如误驳，管理员可撤回）')
    }
    dialogVisible.value = false
    emit('refresh')
  } finally {
    submitting.value = false
  }
}

/* —— 撤回（仅管理员）：退回上一步（需要确认） —— */
async function onWithdraw(): Promise<void> {
  const target = withdrawTarget.value
  if (!target) return
  // 已同步到 PingCode：发布上线 → 验收中心 / 验收中心 → 开发中心 只退本地进度（工作项保留）；其它环节会一并删除（不可恢复）
  const pcHint = props.req.pingcodeTaskId
    ? target === '开发中心'
      ? `该需求已同步到 PingCode（${props.req.pingcodeTaskNo || '工作项'}），撤回只退回本地进度，PingCode 工作项会保留、不会删除。`
      : `该需求已同步到 PingCode（${props.req.pingcodeTaskNo || '工作项'}），撤回会一并删除该 PingCode 工作项（不可恢复）。`
    : ''
  // 撤回后不再是「评审通过」：已排期的需求会一并清空排期（后端同步处理）
  const planHint =
    props.req.planReleaseDate && (target === '需求池' || target === '评审池')
      ? `该需求已排期（预计上线 ${props.req.planReleaseDate}），撤回会一并清空排期。`
      : ''
  // 已驳回 → 评审池 = 撤销误驳回：原评审结果清空、回到评审池重新评审
  const rejectHint =
    props.req.status === '已驳回'
      ? `该需求当前为「已驳回」，撤回将撤销本次驳回：原评审结果清空，需求回到「评审池」等待重新评审，并通知提交人与评审委员。`
      : ''
  await ElMessageBox.confirm(
    rejectHint ||
      `确定将需求「${props.req.title}」的处理进度撤回到「${target}」吗？撤回后相关登记会同步回退，并通知提交人与开发工程师。${planHint}${pcHint}`,
    '撤回需求',
    { confirmButtonText: '确定撤回', cancelButtonText: '取消', type: 'warning' },
  )
  busy.value = true
  try {
    await withdrawDevRequest(props.req.id)
    ElMessage.success(`已撤回到「${target}」`)
    emit('refresh')
  } finally {
    busy.value = false
  }
}

/* —— 开发完成（开发中心 → 验收中心；开发工程师或管理员） —— */
async function onDevDone(): Promise<void> {
  await ElMessageBox.confirm(
    `确定将「${props.req.title}」提交开发完成吗？提交后进入「验收中心」，验收通过点「上线」即正式发布。`,
    '开发完成',
    { confirmButtonText: '确定完成', cancelButtonText: '取消', type: 'info' },
  )
  busy.value = true
  try {
    await devDoneDevRequest([props.req.id])
    ElMessage.success('已提交开发完成，进入验收中心')
    emit('refresh')
  } finally {
    busy.value = false
  }
}

/* —— 上线（验收中心 → 发布上线终态；开发工程师或管理员） —— */
async function onAcceptPublish(): Promise<void> {
  await ElMessageBox.confirm(
    `确定将「${props.req.title}」发布上线吗？上线后立即生效并记录上线时间；如误操作，管理员可在「发布上线」列表点「撤回」退回验收中心。`,
    '发布上线',
    { confirmButtonText: '确定上线', cancelButtonText: '取消', type: 'warning' },
  )
  busy.value = true
  try {
    await battlePublishDevRequest([props.req.id])
    ElMessage.success('已发布上线')
    emit('refresh')
  } finally {
    busy.value = false
  }
}

/* —— 同步任务到 PingCode（开发中心；弹窗填写关键字段） —— */
const syncDialogVisible = ref(false)
function onSyncTask(): void {
  syncDialogVisible.value = true
}

/** 同步弹窗默认描述：需求描述 + 来源信息（编号/模块/提交人/提交部门/联系电话） */
const syncDefaultDescription = computed(() => {
  const r = props.req
  const lines: string[] = [r.description]
  lines.push('')
  lines.push('—— 由软件开发管理平台同步 ——')
  lines.push(`需求编号：${r.reqNo}`)
  if (r.moduleName) lines.push(`所属模块：${r.moduleName}`)
  lines.push(`提交人：${r.submitterName || '—'}`)
  lines.push(`提交部门：${r.submitterDepartmentName || '未分配部门'}`)
  lines.push(`联系电话：${r.submitterPhone || '未填写'}`)
  return lines.join('\n')
})
</script>

<template>
  <div v-if="hasActions" class="dev-actions" :class="{ 'dev-actions--link': link }">
    <!-- 评审池：通过（备注选填）/ 待定（备注必填，暂留评审池）/ 驳回（备注必填；误驳可撤回） -->
    <template v-if="showReview">
      <el-button v-bind="btnPrimary" @click="openReview('pass')">评审通过</el-button>
      <el-button v-bind="btnPrimary" @click="openReview('pending')">待定</el-button>
      <el-button v-bind="btnDanger" @click="openReview('reject')">驳回</el-button>
    </template>

    <!-- 任务池（已排期需求）：开发（仅管理员指定；开发工程师请到开发中心「领取任务」抽奖） -->
    <el-button v-if="showDevelop" v-bind="btnPrimary" :loading="busy" @click="onDevelop">开发</el-button>

    <!-- 开发中心：开发完成（进入验收中心，验收通过后点「上线」正式发布） -->
    <el-button v-if="showDevDone" v-bind="btnPrimary" :loading="busy" @click="onDevDone">开发完成</el-button>

    <!-- 验收中心：上线（正式发布，状态变为「发布上线」终态） -->
    <el-button v-if="showAcceptPublish" v-bind="btnPrimary" :loading="busy" @click="onAcceptPublish">上线</el-button>

    <!-- 开发中心：同步任务到 PingCode（仅未同步时显示按钮；同步成功后操作栏不再显示相关内容） -->
    <el-button v-if="showSyncTask" v-bind="btnPrimary" :loading="busy" @click="onSyncTask">同步任务</el-button>
    <!-- 修改 / 删除（提交人本人限评审池；管理员可删未发布上线的全部） -->
    <el-button v-if="showEdit" v-bind="btnPrimary" @click="openEdit">修改</el-button>
    <el-button v-if="showDelete" v-bind="btnDanger" :loading="busy" @click="onDelete">删除</el-button>
    <!-- 撤回（仅管理员）：退回上一步（需求池→评审池 / 开发中心→需求池 / 验收中心→开发中心 / 发布上线→验收中心 / 已驳回→评审池） -->
    <el-button v-if="showWithdraw" v-bind="btnDanger" :loading="busy" @click="onWithdraw">撤回</el-button>

    <el-dialog
      v-model="dialogVisible"
      :title="
        dialogKind === 'edit' ? '修改需求（评审前）'
        : rejectMode === 'pass' ? '评审通过'
        : rejectMode === 'pending' ? '评审待定（暂留评审池）'
        : '评审驳回'
      "
      width="560px"
      append-to-body
      destroy-on-close
    >
      <!-- 修改表单（与需求提交页一致） -->
      <template v-if="dialogKind === 'edit'">
        <el-form label-width="92px">
          <el-form-item label="需求标题" required>
            <el-input v-model="editForm.title" maxlength="100" show-word-limit placeholder="一句话说清要做什么" />
          </el-form-item>
          <el-form-item label="所属模块" required>
            <el-select v-model="editForm.moduleId" placeholder="选择所属模块" style="width: 100%">
              <el-option
                v-for="it in dict.allOf('module')"
                :key="it.id"
                :label="it.name"
                :value="it.id"
              />
            </el-select>
            <div v-if="editModuleFallback && !editForm.moduleId" class="form-tip">原模块「{{ editModuleFallback }}」已不可选，请重新选择</div>
          </el-form-item>
          <el-form-item label="需求描述" required>
            <el-input
              v-model="editForm.description"
              type="textarea"
              :rows="6"
              maxlength="1000"
              show-word-limit
              placeholder="请描述：业务背景、期望的功能效果、涉及的客户与场景、不做的影响"
            />
          </el-form-item>
          <el-form-item label="附件">
            <AttachmentUpload v-model="editForm.attachments" :max="9" tip="选填，需求材料/截图均可，最多 9 个，单个不超过 50MB" />
          </el-form-item>
        </el-form>
      </template>

      <!-- 驳回 / 待定表单 -->
      <template v-else>
        <el-alert
          :type="rejectMode === 'pass' ? 'info' : 'warning'"
          :closable="false"
          :title="rejectMode === 'pass'
            ? '通过后需求进入需求池，等待产品经理在「排期池」安排上线时间。备注选填，会记入需求详情的「评审意见」，提交人与开发都能看到。'
            : rejectMode === 'pending'
              ? '待定的需求将保留在评审池并标记「待定」，之后仍可评审通过或驳回。'
              : '评审驳回后该需求将作废，提交人如仍需要请重新提交新需求；如属误驳，管理员可撤回，需求回到评审池重新评审。'"
          style="margin-bottom: 12px"
        />
        <!-- 评审通过：可顺手定优先级（默认沿用当前值） -->
        <div v-if="rejectMode === 'pass'" class="review-priority">
          <div class="comment-label">优先级</div>
          <el-select v-model="rejectForm.priority" style="width: 160px">
            <el-option v-for="p in DEV_PRIORITY_OPTIONS" :key="p" :label="p" :value="p" />
          </el-select>
          <span class="review-priority__tip">不改则保持原值</span>
        </div>

        <div class="comment-label">
          {{ rejectMode === 'pass' ? '评审备注（选填）' : rejectMode === 'pending' ? '待定备注（必填）' : '驳回原因（必填）' }}
        </div>
        <el-input
          v-model="rejectForm.comment"
          type="textarea"
          :rows="4"
          maxlength="500"
          show-word-limit
          :placeholder="rejectMode === 'pass'
            ? '选填：验收标准、实现范围、需要注意的点（如：需支持同一工单多道投料工序）'
            : rejectMode === 'pending'
              ? '请填写待定备注（必填）：为什么暂缓、需要补充什么信息'
              : '请填写驳回原因，提交人会看到'"
        />
        <div v-if="rejectMode === 'reject'" class="dialog-atts">
          <AttachmentUpload v-model="rejectForm.attachments" :max="9" tip="选填，驳回说明附件，最多 9 个" />
        </div>
      </template>

      <template #footer>
        <el-button @click="dialogVisible = false">取消</el-button>
        <el-button type="primary" :loading="submitting" @click="onDialogSubmit">确定</el-button>
      </template>
    </el-dialog>

    <PingcodeSyncDialog
      v-model="syncDialogVisible"
      :ids="[props.req.id]"
      single
      :default-title="props.req.title"
      :default-description="syncDefaultDescription"
      :default-priority="props.req.priority"
      :default-branch="props.req.branch ?? ''"
      @done="emit('refresh')"
    />
  </div>
</template>

<style scoped>
/* 评审通过时的优先级选择行（标签不折行，说明保持单行） */
.review-priority {
  display: flex;
  align-items: center;
  gap: 10px;
  margin-bottom: 12px;
  white-space: nowrap;
}

.review-priority .comment-label {
  margin-bottom: 0;
  flex: 0 0 auto;
}

.review-priority__tip {
  font-size: 12px;
  color: var(--color-text-secondary);
  flex: 0 1 auto;
  overflow: hidden;
  text-overflow: ellipsis;
}

.comment-label {
  margin-bottom: 6px;
  font-size: 13px;
  color: var(--color-text-secondary);
}

.dev-actions {
  display: inline-flex;
  flex-wrap: wrap;
  gap: 6px;
}

/* link 模式（列表内）：容器不参与布局，让按钮直接作为操作列的子项排布，
   间距规则与各列表页操作列一致（间距由 .cell--actions 统一控制） */
.dev-actions--link {
  display: contents;
}

.dialog-atts {
  margin-top: 12px;
}
</style>
