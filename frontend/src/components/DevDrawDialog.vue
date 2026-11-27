<script setup lang="ts">
/**
 * 领取任务 · 红包开箱抽奖（开发中心）。
 * 流程：父组件先调 draw-task 接口确定结果（无任务时父级提示，不打开本弹窗）→
 *       打开弹窗：大红包浮动约 0.9s → 自动开盒（上下分离 + 金光迸发 + 彩带）→ 任务卡弹出。
 *       结果卡 footer 只有两个动作：「再抽一个」（emit again，父组件重新抽奖重播动画）/「关闭」。
 *       领取在点按钮瞬间已由服务端生效（优先级层先派完再轮下一层、层内随机），
 *       动画只是展示层的情绪价值；接口失败直接报错、绝不播放假动画。
 *       prefers-reduced-motion 用户跳过动画直接出结果卡。
 */
import { computed, onBeforeUnmount, ref } from 'vue'
import { DEV_PRIORITY_CLASS } from '@/constants/devreq'
import type { DrawTaskResult } from '@/api/devreq'

const props = defineProps<{ result: DrawTaskResult }>()
const emit = defineEmits<{ (e: 'again'): void; (e: 'close'): void }>()

const visible = defineModel<boolean>({ required: true })

/** 阶段：idle 红包浮动 / opening 开盒瞬间 / done 结果卡 */
const phase = ref<'idle' | 'opening' | 'done'>('idle')

/** 彩带粒子（开盒瞬间生成一次，纯 CSS 动画；金红喜庆配色） */
interface Confetti {
  id: number
  left: number
  delay: number
  duration: number
  color: string
  size: number
  rotate: number
  drift: number
}
const confetti = ref<Confetti[]>([])

const CONFETTI_COLORS = ['#f2c14e', '#ffd700', '#f56c6c', '#ff9a62', '#9b59f6', '#67c23a']

function makeConfetti(): void {
  confetti.value = Array.from({ length: 42 }, (_, i) => ({
    id: i,
    left: 8 + Math.random() * 84,
    delay: Math.random() * 0.5,
    duration: 1.5 + Math.random() * 1.3,
    color: CONFETTI_COLORS[i % CONFETTI_COLORS.length],
    size: 7 + Math.random() * 7,
    rotate: Math.random() * 360,
    drift: (Math.random() - 0.5) * 160,
  }))
}

let openTimer = 0
let doneTimer = 0
function clearTimers(): void {
  if (openTimer) clearTimeout(openTimer)
  if (doneTimer) clearTimeout(doneTimer)
  openTimer = 0
  doneTimer = 0
}
onBeforeUnmount(clearTimers)

/** 开播：红包浮动 0.9s → 开盒 0.35s → 结果卡；reduced-motion 直接出结果卡 */
function start(): void {
  clearTimers()
  confetti.value = []
  const reduced = window.matchMedia('(prefers-reduced-motion: reduce)').matches
  if (reduced) {
    phase.value = 'done'
    makeConfetti()
    return
  }
  phase.value = 'idle'
  // 开盒：红包轻微上抬 → 封口条断开、上下两半分离、金光迸发
  openTimer = window.setTimeout(() => {
    phase.value = 'opening'
    makeConfetti()
    // 开盒动作完成后切结果卡（任务卡从盒中弹出）
    doneTimer = window.setTimeout(() => {
      phase.value = 'done'
    }, 520)
  }, 900)
}

function onAgain(): void {
  // 交给父组件重新抽奖；成功后父组件会换 result 并重新 start
  emit('again')
}

function onClose(): void {
  visible.value = false
  emit('close')
}

defineExpose({ start })

const priorityClass = computed(() => DEV_PRIORITY_CLASS[(props.result.priority as never) in DEV_PRIORITY_CLASS ? (props.result.priority as keyof typeof DEV_PRIORITY_CLASS) : '中'])
</script>

<template>
  <el-dialog
    v-model="visible"
    width="440px"
    align-center
    append-to-body
    :show-close="phase === 'done'"
    :close-on-click-modal="false"
    class="draw-dialog"
    @closed="clearTimers"
  >
    <template #header>
      <span class="draw-dialog__title">{{ phase === 'done' ? '🎉 恭喜抽中任务' : '准备开红包…' }}</span>
    </template>

    <div class="draw">
      <!-- 彩带层（开盒后出现，覆盖全弹窗） -->
      <div v-if="phase !== 'idle'" class="draw__confetti" aria-hidden="true">
        <span
          v-for="c in confetti"
          :key="c.id"
          class="draw__confetti-piece"
          :style="{
            left: c.left + '%',
            background: c.color,
            width: c.size + 'px',
            height: c.size * 0.45 + 'px',
            animationDelay: c.delay + 's',
            animationDuration: c.duration + 's',
            '--drift': c.drift + 'px',
          }"
        />
      </div>

      <!-- 阶段 a：红包浮动（轻微上下 + 封口微光） -->
      <div v-if="phase === 'idle'" class="draw__hongbao" aria-hidden="true">
        <div class="draw__hongbao-body">
          <span class="draw__hongbao-flap" />
          <span class="draw__hongbao-seal">開</span>
          <span class="draw__hongbao-glow" />
        </div>
        <div class="draw__hongbao-hint">好运马上揭晓…</div>
      </div>

      <!-- 阶段 b：开盒瞬间（上下两半分离 + 金光） -->
      <div v-else-if="phase === 'opening'" class="draw__opening" aria-hidden="true">
        <span class="draw__flash" />
        <div class="draw__hongbao-top" />
        <div class="draw__hongbao-bottom" />
      </div>

      <!-- 阶段 c：结果卡（从红包位置弹出放大） -->
      <div v-else class="draw__result">
        <div class="draw__result-title">{{ result.title }}</div>
        <div class="draw__result-meta">
          <span class="draw__result-no">{{ result.reqNo }}</span>
          <span :class="priorityClass">{{ result.priority }}</span>
          <span v-if="result.moduleName" class="draw__result-module">{{ result.moduleName }}</span>
        </div>
        <div class="draw__result-plan">预计上线：{{ result.planReleaseDate || '—' }}</div>
        <div class="draw__result-note">任务已进入你的开发中心，可以直接开工</div>
      </div>
    </div>

    <template #footer>
      <template v-if="phase === 'done'">
        <el-button type="primary" plain @click="onAgain">🎲 再抽一个</el-button>
        <el-button type="primary" @click="onClose">关 闭</el-button>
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
  min-height: 240px;
  display: flex;
  align-items: center;
  justify-content: center;
  overflow: hidden;
}

/* —— 阶段 a：红包 —— */
.draw__hongbao {
  display: flex;
  flex-direction: column;
  align-items: center;
  gap: 14px;
  animation: hb-float 1.6s ease-in-out infinite;
}

@keyframes hb-float {
  0%, 100% { transform: translateY(0); }
  50% { transform: translateY(-8px); }
}

.draw__hongbao-body {
  position: relative;
  width: 132px;
  height: 168px;
  border-radius: 14px;
  background: linear-gradient(160deg, #e5484d 0%, #d93036 55%, #b62429 100%);
  box-shadow: 0 12px 28px rgba(217, 48, 54, 0.35), inset 0 2px 6px rgba(255, 255, 255, 0.18);
  overflow: hidden;
}

/* 封口条：金色横带 + 「開」字圆章 */
.draw__hongbao-flap {
  position: absolute;
  left: 0;
  right: 0;
  top: 52px;
  height: 12px;
  background: linear-gradient(to bottom, #ffd700, #f2c14e);
  box-shadow: 0 2px 6px rgba(0, 0, 0, 0.18);
}

.draw__hongbao-seal {
  position: absolute;
  left: 50%;
  top: 58px;
  transform: translate(-50%, -50%);
  width: 44px;
  height: 44px;
  border-radius: 50%;
  background: radial-gradient(circle at 30% 30%, #ffe27a, #f2c14e 70%);
  color: #b62429;
  font-size: 20px;
  font-weight: 700;
  display: flex;
  align-items: center;
  justify-content: center;
  box-shadow: 0 3px 8px rgba(0, 0, 0, 0.25);
}

/* 封口微光扫过 */
.draw__hongbao-glow {
  position: absolute;
  top: 0;
  bottom: 0;
  width: 46px;
  background: linear-gradient(105deg, transparent 0%, rgba(255, 255, 255, 0.35) 50%, transparent 100%);
  animation: hb-shine 1.6s linear infinite;
}

@keyframes hb-shine {
  from { left: -60px; }
  to { left: 140px; }
}

.draw__hongbao-hint {
  font-size: 13px;
  color: var(--color-text-secondary, #8a90a6);
}

/* —— 阶段 b：开盒 —— */
.draw__opening {
  position: relative;
  width: 132px;
  height: 168px;
}

/* 金光迸发：中心亮斑快速放大消隐 */
.draw__flash {
  position: absolute;
  left: 50%;
  top: 50%;
  width: 40px;
  height: 40px;
  transform: translate(-50%, -50%);
  border-radius: 50%;
  background: radial-gradient(circle, rgba(255, 224, 130, 0.95) 0%, rgba(255, 215, 0, 0.5) 40%, transparent 70%);
  animation: hb-flash 0.5s ease-out forwards;
  z-index: 2;
}

@keyframes hb-flash {
  0% { transform: translate(-50%, -50%) scale(0.4); opacity: 1; }
  100% { transform: translate(-50%, -50%) scale(7); opacity: 0; }
}

.draw__hongbao-top,
.draw__hongbao-bottom {
  position: absolute;
  left: 0;
  width: 132px;
  background: linear-gradient(160deg, #e5484d, #b62429);
  animation-duration: 0.55s;
  animation-timing-function: cubic-bezier(0.3, 0.6, 0.4, 1);
  animation-fill-mode: forwards;
}

.draw__hongbao-top {
  top: 0;
  height: 70px;
  border-radius: 14px 14px 0 0;
  animation-name: hb-top-fly;
}

.draw__hongbao-bottom {
  top: 70px;
  height: 98px;
  border-radius: 0 0 14px 14px;
  animation-name: hb-bottom-drop;
}

@keyframes hb-top-fly {
  to { transform: translateY(-70px) rotate(-9deg); opacity: 0; }
}

@keyframes hb-bottom-drop {
  to { transform: translateY(80px) rotate(4deg); opacity: 0; }
}

/* —— 阶段 c：结果卡 —— */
.draw__result {
  position: relative;
  z-index: 2;
  text-align: center;
  padding: 12px 0 6px;
  animation: draw-pop 0.5s cubic-bezier(0.22, 1.4, 0.36, 1);
}

@keyframes draw-pop {
  from {
    transform: translateY(26px) scale(0.5);
    opacity: 0;
  }
  to {
    transform: translateY(0) scale(1);
    opacity: 1;
  }
}

.draw__result-title {
  font-size: 20px;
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

.draw__result-note {
  margin-top: 12px;
  font-size: 12px;
  color: var(--color-text-secondary, #8a90a6);
  opacity: 0.85;
}

/* —— 彩带 —— */
.draw__confetti {
  position: absolute;
  inset: -30px 0 0 0;
  overflow: hidden;
  pointer-events: none;
  z-index: 3;
}

.draw__confetti-piece {
  position: absolute;
  top: -14px;
  border-radius: 2px;
  animation: confetti-fall linear forwards;
}

@keyframes confetti-fall {
  0% {
    transform: translate(0, 0) rotate(0deg);
    opacity: 1;
  }
  100% {
    transform: translate(var(--drift, 0px), 340px) rotate(560deg);
    opacity: 0;
  }
}

@media (prefers-reduced-motion: reduce) {
  .draw__hongbao,
  .draw__hongbao-glow,
  .draw__result,
  .draw__confetti-piece,
  .draw__flash {
    animation: none;
  }
}
</style>
