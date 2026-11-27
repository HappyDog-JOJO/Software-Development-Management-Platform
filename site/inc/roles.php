<?php
declare(strict_types=1);

/**
 * 角色与页面权限（「系统管理 - 角色管理」）。
 *
 * 设计要点：
 * - 页面目录 qly_page_catalog() 是唯一权威清单，key 与前端路由 name 一一对应，
 *   前端 MENU 也复用同一批 key，避免「后端能配、前端没这个页面」的错位；
 * - 角色的基础信息（名称、默认说明、默认可查看页面）内置在 qly_role_meta()，
 *   与 auth.php 里的 7 个角色常量保持一致；
 * - 可配置部分落在 role 表（description / pages）。pages 是 JSON 数组，
 *   列为 NULL 表示「从未配置」，此时按默认值走——这样新库、未执行迁移、
 *   或以后新增角色都不会因为没数据而把页面全挡死；
 * - 管理员不受页面配置限制，永远可见全部页面（避免把自己锁在门外）。
 */

require_once __DIR__ . '/auth.php';

/**
 * 页面目录：键 = 前端路由 name，group 与侧边栏分组一致。
 * 新增页面时同时改这里、前端 MENU 与路由，三处 key 必须一致。
 */
function qly_page_catalog(): array
{
    return [
        // 售后管理
        ['key' => 'IssueCreate', 'title' => '问题提交', 'group' => '售后管理'],
        ['key' => 'IssueList', 'title' => '问题列表', 'group' => '售后管理'],
        ['key' => 'Reports', 'title' => '报表统计', 'group' => '售后管理'],
        // 开发管理
        ['key' => 'DevCreate', 'title' => '需求提交', 'group' => '开发管理'],
        ['key' => 'DevMine', 'title' => '我的需求', 'group' => '开发管理'],
        ['key' => 'DevReviewPool', 'title' => '评审池', 'group' => '开发管理'],
        ['key' => 'DevPool', 'title' => '需求池', 'group' => '开发管理'],
        ['key' => 'DevSchedule', 'title' => '排期池', 'group' => '开发管理'],
        ['key' => 'DevTaskPool', 'title' => '任务池', 'group' => '开发管理'],
        ['key' => 'DevBattle', 'title' => '开发中心', 'group' => '开发管理'],
        ['key' => 'DevAccept', 'title' => '验收中心', 'group' => '开发管理'],
        ['key' => 'DevRelease', 'title' => '发布上线', 'group' => '开发管理'],
        // 销售分析
        ['key' => 'LossCreate', 'title' => '输单登记', 'group' => '销售分析'],
        ['key' => 'LossList', 'title' => '输单列表', 'group' => '销售分析'],
        ['key' => 'LossAnalysis', 'title' => '输单分析', 'group' => '销售分析'],
        // 系统管理
        ['key' => 'Duty', 'title' => '值班排班', 'group' => '系统管理'],
        ['key' => 'SystemNotices', 'title' => '公告管理', 'group' => '系统管理'],
        ['key' => 'SystemUsers', 'title' => '用户管理', 'group' => '系统管理'],
        ['key' => 'SystemDepartments', 'title' => '部门管理', 'group' => '系统管理'],
        ['key' => 'SystemDicts', 'title' => '字典管理', 'group' => '系统管理'],
        ['key' => 'SystemRoles', 'title' => '角色管理', 'group' => '系统管理'],
        ['key' => 'SystemLogs', 'title' => '操作日志', 'group' => '系统管理'],
    ];
}

/** 全部页面 key（管理员 = 这一份） */
function qly_page_keys(): array
{
    return array_values(array_map(static fn(array $p): string => $p['key'], qly_page_catalog()));
}

/**
 * 角色元信息：名称 + 默认说明 + 默认可查看页面。
 * 默认页面与上线前的 menu meta.roles 完全一致，升级后行为不变。
 */
function qly_role_meta(): array
{
    $all = qly_page_keys();
    return [
        QLY_ROLE_ADMIN => [
            'name' => QLY_ROLE_ADMIN,
            'description' => '系统全量权限：售后、需求、销售分析与系统配置全部可见可操作。管理员不受页面配置限制，始终可见全部页面。',
            'pages' => $all,
        ],
        QLY_ROLE_SALES => [
            'name' => QLY_ROLE_SALES,
            'description' => '提单与跟单：提交/查看售后问题（仅本人可见），提交需求并跟踪「我的需求」，登记与查看输单、看输单分析。',
            'pages' => ['IssueCreate', 'IssueList', 'DevCreate', 'DevMine', 'LossCreate', 'LossList', 'LossAnalysis'],
        ],
        QLY_ROLE_SERVICE => [
            'name' => QLY_ROLE_SERVICE,
            'description' => '售后处理：处理与关闭售后问题、查看报表统计，同时可以提交需求并跟踪「我的需求」。',
            'pages' => ['IssueCreate', 'IssueList', 'Reports', 'DevCreate', 'DevMine'],
        ],
        QLY_ROLE_MANAGER => [
            'name' => QLY_ROLE_MANAGER,
            'description' => '销售管理：查看本部门售后问题与报表统计，提交需求，登记/查看输单与输单分析。',
            'pages' => ['IssueCreate', 'IssueList', 'Reports', 'DevCreate', 'DevMine', 'LossCreate', 'LossList', 'LossAnalysis'],
        ],
        QLY_ROLE_COMMITTEE => [
            'name' => QLY_ROLE_COMMITTEE,
            'description' => '需求评审：评审池审批需求、需求池查看、任务池/开发中心/验收中心跟踪进度，并在「发布上线」确认上线。',
            'pages' => ['DevReviewPool', 'DevPool', 'DevTaskPool', 'DevBattle', 'DevAccept', 'DevRelease'],
        ],
        QLY_ROLE_PM => [
            'name' => QLY_ROLE_PM,
            'description' => '产品排期：需求池查看、排期池安排上线时间、任务池/开发中心/验收中心跟踪进度（含指定负责人）。',
            'pages' => ['DevPool', 'DevSchedule', 'DevTaskPool', 'DevBattle', 'DevAccept'],
        ],
        QLY_ROLE_DEV => [
            'name' => QLY_ROLE_DEV,
            'description' => '开发执行：开发中心「领取任务」抽奖领需求、提交分支与开发完成，在验收中心发布上线。',
            'pages' => ['DevPool', 'DevTaskPool', 'DevBattle', 'DevAccept'],
        ],
    ];
}

/** 读 role 表；表还没建/查询异常时返回空数组（走默认值） */
function qly_role_rows(): array
{
    static $cache = null;
    if ($cache !== null) {
        return $cache;
    }
    $cache = [];
    try {
        foreach (qly_all('SELECT * FROM `role`') as $r) {
            $cache[(string) $r['code']] = $r;
        }
    } catch (Throwable $e) {
        $cache = [];
    }
    return $cache;
}

/** 解码 pages JSON，失败返回 null（= 未配置） */
function qly_role_pages_decode($raw): ?array
{
    if ($raw === null) {
        return null;
    }
    $raw = trim((string) $raw);
    if ($raw === '') {
        return null;
    }
    $arr = json_decode($raw, true);
    if (!is_array($arr)) {
        return null;
    }
    $valid = array_flip(qly_page_keys());
    $out = [];
    foreach ($arr as $k) {
        if (is_string($k) && isset($valid[$k]) && !in_array($k, $out, true)) {
            $out[] = $k;
        }
    }
    return $out;
}

/** 某角色可查看的页面 key（未配置时取默认） */
function qly_role_pages(string $code): array
{
    $meta = qly_role_meta();
    if (!isset($meta[$code])) {
        return [];
    }
    $rows = qly_role_rows();
    if (isset($rows[$code])) {
        $decoded = qly_role_pages_decode($rows[$code]['pages'] ?? null);
        if ($decoded !== null) {
            return $decoded;
        }
    }
    return $meta[$code]['pages'];
}

/** 某角色的完整信息（说明/页面缺失时用默认值补） */
function qly_role_detail(string $code): array
{
    $meta = qly_role_meta();
    $rows = qly_role_rows();
    $row = $rows[$code] ?? [];
    $decoded = isset($row['pages']) ? qly_role_pages_decode($row['pages']) : null;
    return [
        'code' => $code,
        'name' => (string) ($meta[$code]['name'] ?? $code),
        'description' => trim((string) ($row['description'] ?? '')) !== ''
            ? (string) $row['description']
            : (string) ($meta[$code]['description'] ?? ''),
        'pages' => $decoded !== null ? $decoded : (array) ($meta[$code]['pages'] ?? []),
        'customized' => $decoded !== null,
        'updatedAt' => $row['updated_at'] ?? null,
    ];
}

/** 角色列表（管理员用）：附每个角色的人数 */
function qly_role_all(): array
{
    $meta = qly_role_meta();
    $counts = [];
    try {
        foreach (qly_all('SELECT roles FROM `user` WHERE deleted_at IS NULL') as $r) {
            foreach (qly_parse_roles($r['roles'] ?? null) as $rc) {
                $counts[$rc] = ($counts[$rc] ?? 0) + 1;
            }
        }
    } catch (Throwable $e) {
        $counts = [];
    }
    $out = [];
    foreach (array_keys($meta) as $code) {
        $d = qly_role_detail((string) $code);
        $d['userCount'] = $counts[$code] ?? 0;
        $out[] = $d;
    }
    return $out;
}

/** 保存某角色的说明与页面（空数组 = 明确一个页面都不给） */
function qly_role_save(string $code, array $pages, string $description): void
{
    $meta = qly_role_meta();
    if (!isset($meta[$code])) {
        qly_fail('角色不存在：' . $code);
    }
    $valid = array_flip(qly_page_keys());
    $clean = [];
    foreach ($pages as $p) {
        if (is_string($p) && isset($valid[$p]) && !in_array($p, $clean, true)) {
            $clean[] = $p;
        }
    }
    $now = date('Y-m-d H:i:s');
    $json = json_encode(array_values($clean), JSON_UNESCAPED_UNICODE);
    $sort = (int) array_search($code, array_keys($meta), true);
    $exists = (int) qly_val('SELECT COUNT(*) FROM `role` WHERE `code` = :c', [':c' => $code]);
    if ($exists > 0) {
        qly_exec(
            'UPDATE `role` SET `name` = :n, `description` = :d, `pages` = :p, `updated_at` = :u WHERE `code` = :c',
            [':n' => $meta[$code]['name'], ':d' => $description, ':p' => $json, ':u' => $now, ':c' => $code]
        );
    } else {
        qly_exec(
            'INSERT INTO `role` (`code`, `name`, `description`, `pages`, `sort`, `created_at`, `updated_at`)'
            . ' VALUES (:c, :n, :d, :p, :s, :u, :u)',
            [
                ':c' => $code,
                ':n' => $meta[$code]['name'],
                ':d' => $description,
                ':p' => $json,
                ':s' => $sort,
                ':u' => $now,
            ]
        );
    }
}

/** 当前用户可查看的页面 key（多角色取并集；管理员=全部） */
function qly_user_page_keys(array $user): array
{
    $roles = qly_parse_roles(isset($user['roles']) ? (string) $user['roles'] : null);
    if (in_array(QLY_ROLE_ADMIN, $roles, true)) {
        return qly_page_keys();
    }
    $out = [];
    foreach ($roles as $code) {
        foreach (qly_role_pages($code) as $k) {
            if (!in_array($k, $out, true)) {
                $out[] = $k;
            }
        }
    }
    return $out;
}

/** 登录态返回体里附带的页面权限（login / profile / bootstrap 用） */
function qly_user_page_payload(array $user): array
{
    $roles = qly_parse_roles(isset($user['roles']) ? (string) $user['roles'] : null);
    return [
        'pageKeys' => qly_user_page_keys($user),
        'isAdmin' => in_array(QLY_ROLE_ADMIN, $roles, true),
    ];
}

/** user_public + 页面权限（登录/资料接口统一用这个） */
function qly_user_with_pages(array $user): array
{
    return array_merge(qly_user_public($user), qly_user_page_payload($user));
}
