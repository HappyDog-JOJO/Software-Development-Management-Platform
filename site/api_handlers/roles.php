<?php
declare(strict_types=1);

/**
 * 角色管理（仅管理员）：角色说明 + 可查看页面配置。
 * 页面清单与默认值见 site/inc/roles.php；前端菜单与路由守卫按同一批 key 判断。
 */

require_once __DIR__ . '/../inc/roles.php';

/** 标题字典：key => 页面名（日志里用中文，便于回溯） */
function qly_role_page_titles(): array
{
    $out = [];
    foreach (qly_page_catalog() as $p) {
        $out[$p['key']] = $p['title'];
    }
    return $out;
}

/** 角色列表 + 页面目录（管理员配置界面） */
function qly_api_roles_list(): void
{
    qly_admin_user();
    qly_ok([
        'roles' => qly_role_all(),
        'catalog' => qly_page_catalog(),
    ]);
}

/** 保存角色说明与可查看页面 */
function qly_api_roles_save(): void
{
    $admin = qly_admin_user();
    $code = trim((string) qly_input('code', ''));
    $description = trim((string) qly_input('description', ''));
    $pages = qly_input('pages', []);

    if ($code === '') {
        qly_fail('缺少角色编码');
    }
    if (!array_key_exists($code, qly_role_meta())) {
        qly_fail('角色不存在：' . $code);
    }
    if (!is_array($pages)) {
        qly_fail('页面列表格式不正确');
    }
    // 至少留一个页面：避免误操作把整个角色锁在门外
    $picked = [];
    foreach ($pages as $key) {
        if (is_string($key)) {
            $key = trim($key);
            if ($key !== '') {
                $picked[] = $key;
            }
        }
    }
    if (!$picked) {
        qly_fail('请至少勾选一个可查看页面');
    }
    if (mb_strlen($description, 'UTF-8') > 255) {
        qly_fail('角色说明不能超过 255 个字');
    }

    $before = qly_role_detail($code);
    qly_role_save($code, $picked, $description);
    $afterPages = qly_role_pages($code);

    $titles = qly_role_page_titles();
    $fmt = static function (array $keys) use ($titles): string {
        if (!$keys) {
            return '无';
        }
        return implode('、', array_map(static fn(string $k): string => (string) ($titles[$k] ?? $k), $keys));
    };
    $added = array_values(array_diff($afterPages, $before['pages']));
    $removed = array_values(array_diff($before['pages'], $afterPages));
    $parts = ['可查看页面：' . $fmt($afterPages) . '（共 ' . count($afterPages) . ' 个）'];
    if ($added) {
        $parts[] = '新增：' . $fmt($added);
    }
    if ($removed) {
        $parts[] = '移除：' . $fmt($removed);
    }
    if ($description !== (string) $before['description']) {
        $parts[] = '说明已更新';
    }
    qly_log($admin, '角色管理', '角色 / ' . $code, implode('；', $parts));

    qly_ok(qly_role_detail($code), '角色配置已保存');
}

/** 当前用户可查看的页面（登录即可，供前端菜单/守卫刷新） */
function qly_api_roles_mine(): void
{
    $user = qly_auth_user();
    qly_ok(qly_user_page_payload($user));
}
