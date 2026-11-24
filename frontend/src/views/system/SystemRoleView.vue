<script setup lang="ts">
/**
 * 角色管理（仅管理员）：维护角色说明与「可查看页面」。
 * 页面目录由后端 qly_page_catalog() 下发，key 即前端路由 name；
 * 保存后该角色的用户刷新页面（或重新登录）即按新配置显示菜单。
 * 管理员不受限制，始终可见全部页面。
 */
import { computed, onMounted, reactive, ref } from 'vue'
import { ElMessage } from 'element-plus'
import { fetchRoles, saveRole } from '@/api/role'
import { fmtDateTime } from '@/utils/format'
import EmptyIllustration from '@/components/illustrations/EmptyIllustration.vue'
import type { PageNode, RoleInfo } from '@/types'
import { useColumnWidths } from '@/composables/useColumnWidths'

const colw = useColumnWidths('system-roles')

const loading = ref(false)
const roles = ref<RoleInfo[]>([])
const catalog = ref<PageNode[]>([])

/** 页面 key → 名称（表格里展示中文名而不是路由 name） */
const titleMap = computed<Record<string, string>>(() => {
  const map: Record<string, string> = {}
  catalog.value.forEach((p) => {
    map[p.key] = p.title
  })
  return map
})

/** 页面目录按分组归并（弹窗里分组勾选） */
const catalogGroups = computed<Array<{ name: string; items: PageNode[] }>>(() => {
  const groups: Array<{ name: string; items: PageNode[] }> = []
  catalog.value.forEach((p) => {
    let g = groups.find((x) => x.name === p.group)
    if (!g) {
      g = { name: p.group, items: [] }
      groups.push(g)
    }
    g.items.push(p)
  })
  return groups
})

function pageTitles(keys: string[]): string {
  return keys.map((k) => titleMap.value[k] || k).join('、')
}

const dialogVisible = ref(false)
const submitting = ref(false)
const editing = ref<RoleInfo | null>(null)
const form = reactive({ code: '', description: '', pages: [] as string[] })

const dialogTitle = computed(() => (editing.value ? `配置角色 · ${editing.value.name}` : '配置角色'))

async function load(): Promise<void> {
  loading.value = true
  try {
    const data = await fetchRoles()
    roles.value = data.roles
    catalog.value = data.catalog
  } finally {
    loading.value = false
  }
}

function openEdit(row: RoleInfo): void {
  editing.value = row
  form.code = row.code
  form.description = row.description
  form.pages = [...row.pages]
  dialogVisible.value = true
}

function groupAll(group: { name: string; items: PageNode[] }): string[] {
  return group.items.map((i) => i.key)
}

function isGroupAllChecked(group: { name: string; items: PageNode[] }): boolean {
  return groupAll(group).every((k) => form.pages.includes(k))
}

function toggleGroup(group: { name: string; items: PageNode[] }): void {
  const keys = groupAll(group)
  if (isGroupAllChecked(group)) {
    form.pages = form.pages.filter((k) => !keys.includes(k))
  } else {
    const merged = new Set([...form.pages, ...keys])
    form.pages = Array.from(merged)
  }
}

async function submitForm(): Promise<void> {
  if (!editing.value) {
    return
  }
  const desc = form.description.trim()
  if (desc.length > 255) {
    ElMessage.warning('角色说明不能超过 255 字')
    return
  }
  if (form.pages.length === 0) {
    ElMessage.warning('请至少勾选一个可查看页面')
    return
  }
  submitting.value = true
  try {
    await saveRole({ code: form.code, description: desc, pages: form.pages })
    ElMessage.success('角色已保存，该角色用户刷新页面后生效')
    dialogVisible.value = false
    await load()
  } finally {
    submitting.value = false
  }
}

onMounted(load)
</script>

<template>
  <div class="page">
    <div class="moon-card moon-card--tight">
      <div class="form-tip role-tip">
        配置每个角色「是什么角色」以及「能看哪些页面」。管理员始终可见全部页面，不受此处配置限制；其它角色需重新登录或刷新页面后生效。
      </div>

      <div class="moon-table">
        <el-table
          @header-dragend="colw.onDragend"
          border
          v-loading="loading"
          :data="roles"
          row-key="code"
          stripe
        >
          <template #empty>
            <EmptyIllustration :size="130" text="暂无角色" sub-text="角色由系统内置，暂未读取到配置" />
          </template>

          <el-table-column label="角色" :width="colw.bind('角色', { width: 150 }).width">
            <template #default="{ row }">
              <span class="pill pill--green">{{ row.name }}</span>
            </template>
          </el-table-column>

          <el-table-column label="角色说明" :min-width="colw.bind('角色说明', { minWidth: 300 }).minWidth">
            <template #default="{ row }">
              <span class="role-desc">{{ row.description || '—' }}</span>
            </template>
          </el-table-column>

          <el-table-column label="可查看页面" :min-width="colw.bind('可查看页面', { minWidth: 320 }).minWidth">
            <template #default="{ row }">
              <div class="page-cell">
                <span class="page-count">{{ row.pages.length }} 个</span>
                <span class="page-titles" :title="pageTitles(row.pages)">{{ pageTitles(row.pages) }}</span>
              </div>
            </template>
          </el-table-column>

          <el-table-column label="人数" :width="colw.bind('人数', { width: 90 }).width" align="right">
            <template #default="{ row }">
              <span class="num-strong">{{ row.userCount }}</span>
            </template>
          </el-table-column>

          <el-table-column label="更新时间" :width="colw.bind('更新时间', { width: 165 }).width" align="center">
            <template #default="{ row }">
              <span :class="row.updatedAt ? '' : 'muted'">{{ row.updatedAt ? fmtDateTime(row.updatedAt) : '内置默认' }}</span>
            </template>
          </el-table-column>

          <el-table-column label="操作" :width="colw.bind('操作', { width: 110 }).width" fixed="right" align="center">
            <template #default="{ row }">
              <el-button link type="primary" @click="openEdit(row)">配置</el-button>
            </template>
          </el-table-column>
        </el-table>
      </div>
    </div>

    <el-dialog v-model="dialogVisible" :title="dialogTitle" width="680px" :close-on-click-modal="false">
      <el-form label-width="90px">
        <el-form-item label="角色">
          <div class="readonly-field">{{ editing?.name }}</div>
        </el-form-item>
        <el-form-item label="角色说明">
          <el-input
            v-model="form.description"
            type="textarea"
            :rows="3"
            maxlength="255"
            show-word-limit
            placeholder="一句话说明这个角色是做什么的、负责哪些工作"
          />
        </el-form-item>
        <el-form-item label="可查看页面">
          <div class="page-picker">
            <div class="page-picker__hint">勾选该角色能看到的页面；未勾选的页面即使角色匹配也不会显示，直接访问会被拦到 403。</div>
            <div v-for="group in catalogGroups" :key="group.name" class="group">
              <div class="group__head">
                <span class="group__name">{{ group.name }}</span>
                <el-button link type="primary" @click="toggleGroup(group)">
                  {{ isGroupAllChecked(group) ? '取消全选' : '全选' }}
                </el-button>
              </div>
              <el-checkbox-group v-model="form.pages" class="group__items">
                <el-checkbox v-for="item in group.items" :key="item.key" :value="item.key">
                  {{ item.title }}
                </el-checkbox>
              </el-checkbox-group>
            </div>
          </div>
        </el-form-item>
      </el-form>
      <template #footer>
        <el-button @click="dialogVisible = false">取消</el-button>
        <el-button type="primary" :loading="submitting" @click="submitForm">保存</el-button>
      </template>
    </el-dialog>
  </div>
</template>

<style scoped>
.role-tip {
  margin: -6px 0 12px;
}

.role-desc {
  color: var(--color-text-secondary);
  line-height: 1.7;
}

.page-cell {
  display: flex;
  flex-direction: column;
  gap: 2px;
  min-width: 0;
}

.page-count {
  font-size: 12.5px;
  color: var(--color-text-placeholder);
}

.page-titles {
  overflow: hidden;
  text-overflow: ellipsis;
  white-space: nowrap;
  color: var(--color-text-secondary);
  font-size: 13px;
}

.muted {
  color: var(--color-text-placeholder);
}

.page-picker {
  width: 100%;
}

.page-picker__hint {
  margin-bottom: 10px;
  font-size: 12.5px;
  line-height: 1.7;
  color: var(--color-text-placeholder);
}

.group {
  padding: 10px 12px;
  margin-bottom: 10px;
  border: 1px solid var(--color-border-divider);
  border-radius: var(--radius-card);
  background: var(--color-bg-sub);
}

.group__head {
  display: flex;
  align-items: center;
  justify-content: space-between;
  margin-bottom: 6px;
}

.group__name {
  font-size: 13.5px;
  font-weight: 600;
  color: var(--color-text-primary);
}

.group__items {
  display: flex;
  flex-wrap: wrap;
  gap: 4px 16px;
}
</style>
