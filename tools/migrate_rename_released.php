<?php
declare(strict_types=1);

/**
 * 幂等迁移：需求终态改名「已上线」→「发布上线」（v2.24.0 验收中心流程）。
 * 依据 2026-11 用户拍板：验收中心点「上线」后需求即处于「发布上线」终态，
 * 系统内不再保留「已上线」叫法，存量数据一并改名。
 * 可重复执行：没有旧值时无任何写入。
 * 用法：php -d extension=pdo_mysql tools/migrate_rename_released.php
 */

$root = dirname(__DIR__);
require_once $root . '/site/inc/config.php';

$cfg = qly_db_config();
$pdo = new PDO($cfg['dsn'], $cfg['user'], $cfg['pass'], [
    PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
    PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
]);

$n = (int) $pdo->query(
    "SELECT COUNT(*) FROM `dev_request` WHERE `status` = '已上线'"
)->fetchColumn();
echo "rows with status='已上线': {$n}\n";
if ($n === 0) {
    echo "nothing to rename (already migrated)\n";
    exit(0);
}

$pdo->beginTransaction();
try {
    $st = $pdo->prepare("UPDATE `dev_request` SET `status` = '发布上线', `updated_at` = `updated_at` WHERE `status` = '已上线'");
    $st->execute();
    $pdo->commit();
    echo "renamed {$n} rows: 已上线 → 发布上线\n";
} catch (Throwable $e) {
    $pdo->rollBack();
    fwrite(STDERR, 'rename failed: ' . $e->getMessage() . "\n");
    exit(1);
}

// 操作日志类型是自由字符串，不需要迁移；历史日志里仍会显示旧名（时间线留痕，符合预期）
echo "done\n";
