<script setup lang="ts">
/**
 * 领取任务 · 滚动抽奖机（开发中心）。
 * 流程：父组件先调 draw-task 接口确定结果（无任务时父级提示，不打开本弹窗）→
 *       打开全屏弹窗：候选标题快速滚动约 2.5s 减速 → 定格抽中标题（放大高亮 + 彩带粒子）
 *       → 结果卡（编号/标题/优先级/预计上线）→「开始开发」关闭并让父级刷新列表。
 * 说明：结果由服务端在点按钮时就已确定（优先级层先派完再轮下一层、层内随机），
 *       滚动只是展示层的情绪价值；接口失败直接报错、绝不播放假动画。
 *       prefers-reduced-motion 用户跳过动画直接出结果卡。
 */
import { computed, onBeforeUnmount, ref } from 'vue'
import { DEV_PRIORITY_CLASS } from '@/constants/devreq'
import type { DrawTaskResult } from '@/api/devreq'

const props = defineProps<{ result: DrawTaskResult }>()
const emit = defineEmits<{ (e: 'confirm'): void }>()

const visible = defineModel<boolean>({ required: true })

/** 滚动中的候选标题（素材：任务池当前标题；拉不到时用占位词） */
const reelItems = ref<string[]>([])
/** 阶段：rolling 滚动 / done 出结果卡 */
const phase = ref<'rolling' | 'done'>('rolling')
/** 滚动窗口当前偏移（px，向上滚动） */
const offset = ref(0)

/** 彩带粒子（定格时生成一次，纯 CSS 动画） */
interface Confetti {
  id: number
  left: number
  delay: number
  duration: number
  color: string
  size: number
  rotate: number
}
const confetti = ref<Confetti[]>([])

const CONFETTI_COLORS = ['#f56c6c', '#e6a23c', '#67c23a', '#409eff', '#9b59f6', '#f2c14e']

function makeConfetti(): void {
  confetti.value = Array.from({ length: 26 }, (_, i) => ({
    id: i,
    left: Math.random() * 100,
    delay: Math.random() * 0.6,
    duration: 1.6 + Math.random() * 1.4,
    color: CONFETTI_COLORS[i % CONFETTI_COLORS.length],
    size: 6 + Math.random() * 6,
    rotate: Math.random() * 360,
  }))
}

/** 开播：prefers-reduced-motion 或素材不足时直接出结果卡 */
function start(): void {
  const reduced = window.matchMedia('(prefers-reduced-motion: reduce)').matches
  if (reduced || reelItems.value.length < 3) {
    phase.value = 'done'
    makeConfetti()
    return
  }
  phase.value = 'rolling'
  offset.value = 0
  // 减速滚动：总时长 2.5s，用 rAF 逐步收敛步长
  const DURATION = 2500
  const startAt = performance.now()
  const rowH = 44
  const step = () => {
    const t = Math.min(1, (performance.now() - startAt) / DURATION)
    // easeOutQuart：起步快、结尾缓停
    const eased = 1 - Math.pow(1 - t, 4)
    offset.value = eased * 1400 + t * 60
    if (t < 1) {
      rafId = requestAnimationFrame(step)
    } else {
      stopAtTarget()
    }
  }
  rafId = requestAnimationFrame(step)
}

/** 停在与抽中标题对齐的位置：把素材轮播成「…结果…」再滚到中点 */
function stopAtTarget(): void {
  // 把结果标题放进滚动序列中点，最终窗口停在该行
  const list = reelItems.value
  const mid = Math.floor(list.length / 2)
  reelItems.value = [...list.slice(0, mid), props.result.title, ...list.slice(mid)]
  offset.value = 0
  // 静止对齐：窗口显示第 mid 行（滚动容器 translateY = -mid * rowH）
  offsetTarget.value = mid * ROW_H
  phase.value = 'done'
  makeConfetti()
}

const ROW_H = 44
const offsetTarget = ref(0)

let rafId = 0
onBeforeUnmount(() => {
  if (rafId) {
    cancelAnimationFrame(rafId)
  }
})

/** 由父组件在打开前喂素材（任务池当前标题；失败时给占位词） */
function feed(items: string[]): void {
  reelItems.value = items.length >= 3 ? items : ['品质保障', '使命必达', '好运连连', '一次通过', '顺利上线']
}

function onConfirm(): void {
  visible.value = false
  emit('confirm')
}

defineExpose({ feed, start })

const priorityClass = computed(() => DEV_PRIORITY_CLASS[(props.result.priority as never) in DEV_PRIORITY_CLASS ? (props.result.priority as keyof typeof DEV_PRIORITY_CLASS) : '中'])
</script>

<template>
  <el-dialog
    v-model="visible"
    width="480px"
    align-center
    append-to-body
    :show-close="phase === 'done'"
    :close-on-click-modal="false"
    class="draw-dialog"
  >
    <template #header>
      <span class="draw-dialog__title">{{ phase === 'rolling' ? '任务抽取中…' : '🎉 恭喜抽中' }}</span>
    </template>

    <div class="draw">
      <!-- 滚动阶段：老虎机窗口 -->
      <div v-if="phase === 'rolling'" class="draw__reel" aria-hidden="true">
        <div class="draw__reel-mask" />
        <div class="draw__reel-track" :style="{ transform: `translateY(-${offset}px)` }">
          <div v-for="(t, i) in reelItems.concat(reelItems)" :key="i" class="draw__reel-row" :style="{ height: ROW_H + 'px' }">
            {{ t }}
          </div>
        </div>
        <div class="draw__reel-cursor" />
      </div>

      <!-- 结果阶段 -->
      <template v-else>
        <div class="draw__confetti" aria-hidden="true">
          <span
            v-for="c in confetti"
            :key="c.id"
            class="draw__confetti-piece"
            :style="{
              left: c.left + '%',
              background: c.color,
              width: c.size + 'px',
              height: c.size * 0.4 + 'px',
              animationDelay: c.delay + 's',
              animationDuration: c.duration + 's',
              transform: `rotate(${c.rotate}deg)`,
            }"
          />
        </div>

        <div class="draw__result">
          <div class="draw__result-title">{{ result.title }}</div>
          <div class="draw__result-meta">
            <span class="draw__result-no">{{ result.reqNo }}</span>
            <span :class="priorityClass">{{ result.priority }}</span>
            <span v-if="result.moduleName" class="draw__result-module">{{ result.moduleName }}</span>
          </div>
          <div class="draw__result-plan">预计上线：{{ result.planReleaseDate || '—' }}</div>
        </div>
      </template>
    </div>

    <template #footer>
      <template v-if="phase === 'rolling'">
        <el-button disabled>抽取中…</el-button>
      </template>
      <template v-else>
        <el-button @click="visible = false">先看看</el-button>
        <el-button type="primary" @click="onConfirm">开始开发</el-button>
      </template>
    </template>
  </el-dialog>
</template>

<style scoped>
.draw-dialog__title {
  font-weight: 600;
}

.draw {
  position: relative;
  min-height: 150px;
  display: flex;
  align-items: center;
  justify-content: center;
}

/* —— 滚动窗口（老虎机） —— */
.draw__reel {
  position: relative;
  width: 100%;
  height: 132px; /* 3 行可见 */
  overflow: hidden;
  border-radius: 10px;
  background: var(--color-bg-secondary, #f6f7fb);
}

.draw__reel-mask {
  position: absolute;
  inset: 0;
  background: linear-gradient(to bottom, var(--color-bg-secondary, #f6f7fb) 0%, transparent 22%, transparent 78%, var(--color-bg-secondary, #f6f7fb) 100%);
  pointer-events: none;
  z-index: 2;
}

.draw__reel-track {
  will-change: transform;
}

.draw__reel-row {
  display: flex;
  align-items: center;
  justify-content: center;
  font-size: 15px;
  color: var(--color-text-secondary, #8a90a6);
  white-space: nowrap;
  overflow: hidden;
  text-overflow: ellipsis;
  padding: 0 18px;
}

.draw__reel-cursor {
  position: absolute;
  left: 10px;
  right: 10px;
  top: 50%;
  height: 44px;
  transform: translateY(-50%);
  border: 2px solid var(--color-primary, #6a7bff);
  border-radius: 8px;
  pointer-events: none;
  z-index: 3;
}

/* —— 结果卡 —— */
.draw__result {
  position: relative;
  z-index: 2;
  text-align: center;
  padding: 8px 0 4px;
  animation: draw-pop 0.45s cubic-bezier(0.22, 1.4, 0.36, 1);
}

@keyframes draw-pop {
  from {
    transform: scale(0.6);
    opacity: 0;
  }
  to {
    transform: scale(1);
    opacity: 1;
  }
}

.draw__result-title {
  font-size: 19px;
  font-weight: 700;
  color: var(--color-text, #2b2f3e);
  margin-bottom: 10px;
}

.draw__result-meta {
  display: flex;
  align-items: center;
  justify-content: center;
  gap: 10px;
  margin-bottom: 8px;
}

.draw__result-no {
  font-family: var(--font-mono, monospace);
  font-size: 13px;
  color: var(--color-text-secondary, #8a90a6);
}

.draw__result-module {
  font-size: 13px;
  color: var(--color-text-secondary, #8a90a6);
}

.draw__result-plan {
  font-size: 13px;
  color: var(--color-text-secondary, #8a90a6);
}

/* —— 彩带粒子 —— */
.draw__confetti {
  position: absolute;
  inset: -40px 0 0 0;
  overflow: hidden;
  pointer-events: none;
  z-index: 1;
}

.draw__confetti-piece {
  position: absolute;
  top: -12px;
  border-radius: 2px;
  animation: confetti-fall linear forwards;
}

@keyframes confetti-fall {
  0% {
    transform: translateY(0) rotate(0deg);
    opacity: 1;
  }
  100% {
    transform: translateY(320px) rotate(540deg);
    opacity: 0;
  }
}

@media (prefers-reduced-motion: reduce) {
  .draw__result,
  .draw__confetti-piece {
    animation: none;
  }
}
</style>
