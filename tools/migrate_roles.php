<?php
declare(strict_types=1);

/**
 * 开发期脚本：补齐「角色管理」所需的表结构与角色种子（幂等）。
 *
 * 用法（本地）：php -d extension=pdo_mysql tools/migrate_roles.php
 * 用法（站点根，浏览器访问一次）：/tools/migrate_roles.php?token=<MIGRATE_TOKEN>
 * 执行完成后请用 FTP 删除该文件。
 *
 * 只做两件事：
 *   1) 建表 role（CREATE TABLE IF NOT EXISTS，已存在则跳过）；
 *   2) 写入 7 个角色的默认说明（pages 留 NULL = 未配置，可查看页面用
 *      site/inc/roles.php 里的内置默认；重复执行只更新 name，不会覆盖
 *      管理员在「角色管理」页面里改过的说明与页面）。
 * 不动任何现有表、不写入业务数据。
 */

$isCli = PHP_SAPI === 'cli';

if (!$isCli) {
    header('Content-Type: application/json; charset=utf-8');
    $token = (string) ($_GET['token'] ?? '');
    $expect = (string) (getenv('MIGRATE_TOKEN') ?: '');
    if ($expect === '' || $token === '' || !hash_equals($expect, $token)) {
        http_response_code(403);
        echo json_encode(['code' => 403, 'message' => '禁止访问：口令不正确'], JSON_UNESCAPED_UNICODE);
        exit;
    }
}

$root = dirname(__DIR__);
$siteDir = is_dir($root . '/site') ? $root . '/site' : $root;
require_once $siteDir . '/inc/config.php';

$cfg = qly_db_config();
$pdo = new PDO($cfg['dsn'], $cfg['user'], $cfg['pass'], [
    PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
    PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
]);

$pdo->exec("CREATE TABLE IF NOT EXISTS `role` (
  `code` VARCHAR(20) NOT NULL COMMENT '角色编码（与后端角色常量一致）',
  `name` VARCHAR(20) NOT NULL COMMENT '角色名称',
  `description` VARCHAR(255) NOT NULL DEFAULT '' COMMENT '角色说明（可在角色管理里编辑）',
  `pages` TEXT DEFAULT NULL COMMENT '可查看页面（JSON 数组，key=前端路由 name；NULL=未配置，用内置默认）',
  `sort` INT NOT NULL DEFAULT 0 COMMENT '展示排序（越小越靠前）',
  `created_at` DATETIME NOT NULL COMMENT '创建时间',
  `updated_at` DATETIME DEFAULT NULL COMMENT '最近修改时间',
  PRIMARY KEY (`code`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci COMMENT='角色（角色说明与可查看页面）'");

echo "role 表已就绪\n";

$seed = [
    ['管理员', '管理员', '系统全量权限：售后、需求、销售分析与系统配置全部可见可操作。管理员不受页面配置限制，始终可见全部页面。'],
    ['销售员', '销售员', '提单与跟单：提交/查看售后问题（仅本人可见），提交需求并跟踪「我的需求」，登记与查看输单、看输单分析。'],
    ['售后服务人员', '售后服务人员', '售后处理：处理与关闭售后问题、查看报表统计，同时可以提交需求并跟踪「我的需求」。'],
    ['销售经理', '销售经理', '销售管理：查看本部门售后问题与报表统计，提交需求，登记/查看输单与输单分析。'],
    ['评审委员', '评审委员', '需求评审：评审池审批需求、需求池查看、任务池/开发中心跟踪进度，并在「发布上线」确认上线。'],
    ['产品经理', '产品经理', '产品排期：需求池查看、排期池安排上线时间、任务池与开发中心跟踪进度（含指定负责人）。'],
    ['开发工程师', '开发工程师', '开发执行：需求池认领需求、任务池查看待开发任务、开发中心提交分支与发布。'],
];

$now = date('Y-m-d H:i:s');
$sql = 'INSERT INTO `role` (`code`, `name`, `description`, `pages`, `sort`, `created_at`, `updated_at`)'
    . ' VALUES (:c, :n, :d, NULL, :s, :t, NULL)'
    . ' ON DUPLICATE KEY UPDATE `name` = VALUES(`name`)';
$st = $pdo->prepare($sql);

foreach ($seed as $i => $row) {
    $st->execute([
        ':c' => $row[0],
        ':n' => $row[1],
        ':d' => $row[2],
        ':s' => $i,
        ':t' => $now,
    ]);
    echo '角色种子：' . $row[0] . "\n";
}

$total = (int) $pdo->query('SELECT COUNT(*) FROM `role`')->fetchColumn();
echo "完成，role 共 " . $total . " 行\n";
