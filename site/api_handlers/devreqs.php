<?php
declare(strict_types=1);

/**
 * 需求管理模块：需求研发流接口。
 * 流程：需求提交 → 评审池（评审委员，驳回即作废，误驳可由管理员撤回）→ 需求池（开发工程师点「开发」认领）→
 *       开发中心（开发完成）→ 验收中心（上线）→ 发布上线（终态）。
 * （原「设计中心」环节已移除：需求池不再经产品经理认领设计，而是由开发工程师“开发”直接进入开发中心；
 *   开发中心也不再展示设计文档/设计人/负责人字段。）
 * 可见范围：评审委员/管理员全量；开发工程师可见需求池（待开发）与开发中心；提交人可见自己的。
 * 方案见 docs/需求管理模块-需求方案.md。
 */

// PingCode 成员表用于负责人筛选/认领反查，模块内多处用到，统一在这里加载。
require_once __DIR__ . '/../inc/pingcode.php';

/** 需求编号：XQ + 年月日时分秒 + 3 位随机 */
function qly_devreq_no(): string
{
    return 'XQ' . date('YmdHis') . str_pad((string) random_int(0, 999), 3, '0', STR_PAD_LEFT);
}

/** 主任务允许的优先级（低/中/高/紧急） */
function qly_devreq_priorities(): array
{
    return ['低', '中', '高', '紧急'];
}

/** 主任务状态集合（与前端 DevStatus 常量保持一致） */
function qly_devreq_statuses(): array
{
    return ['评审池', '需求池', '开发中心', '验收中心', '发布上线', '已驳回', '已取消'];
}

/** 附件落库（scene：submit提交/reject驳回/done完成/release上线） */
function qly_devreq_save_attachments(int $requestId, string $scene, $attachments, int $uploaderId): int
{
    $n = 0;
    if (!is_array($attachments)) {
        return 0;
    }
    foreach ($attachments as $a) {
        if (!is_array($a) || empty($a['url'])) {
            continue;
        }
        qly_insert('dev_request_attachment', [
            'request_id' => $requestId,
            'scene' => $scene,
            'url' => (string) $a['url'],
            'name' => (string) ($a['name'] ?? ''),
            'size' => (int) ($a['size'] ?? 0),
            'mime_type' => (string) ($a['mime_type'] ?? ($a['mimeType'] ?? '')),
            'uploader_id' => $uploaderId,
            'created_at' => date('Y-m-d H:i:s'),
        ]);
        $n++;
    }
    return $n;
}

/** 附件读出 → 前端结构 */
function qly_devreq_attachments_public(array $rows): array
{
    return array_map(fn(array $a): array => [
        'id' => (int) $a['id'],
        'requestId' => (int) $a['request_id'],
        'scene' => (string) $a['scene'],
        'url' => $a['url'],
        'name' => $a['name'],
        'size' => (int) $a['size'],
        'mimeType' => $a['mime_type'],
        'createdAt' => $a['created_at'],
    ], $rows);
}

/** 主任务行 → 前端结构 */
function qly_devreq_row_public(array $r): array
{
    return [
        'id' => (int) $r['id'],
        'reqNo' => $r['req_no'],
        'title' => $r['title'],
        'description' => $r['description'],
        'moduleId' => $r['module_id'] !== null ? (int) $r['module_id'] : null,
        'moduleName' => $r['module_name'] ?? null,
        'priority' => (string) $r['priority'],
        'status' => (string) $r['status'],
        'submitterId' => (int) $r['submitter_id'],
        'submitterName' => $r['submitter_name'],
        'submitterAccount' => $r['submitter_account'],
        'submitterDepartmentName' => $r['department_name'] ?? null,
        'submitterPhone' => $r['submitter_phone'] ?? null,
        'reviewerName' => $r['reviewer_name'],
        'reviewComment' => $r['review_comment'],
        'reviewedAt' => $r['reviewed_at'],
        'reviewPending' => (int) ($r['review_pending'] ?? 0) === 1,
        'devDoneNote' => $r['dev_done_note'] ?? null,
        'devDoneAt' => $r['dev_done_at'] ?? null,
        'releasedAt' => $r['released_at'],
        'releasedBy' => $r['released_by'],
        // 开发排期：预计上线日期（NULL=未排期）
        'planReleaseDate' => $r['plan_release_date'] ?? null,
        'planReleaseBy' => $r['plan_release_by'] ?? null,
        'planReleaseAt' => $r['plan_release_at'] ?? null,
        'pingcodeTaskId' => $r['pingcode_task_id'] ?? null,
        'pingcodeTaskNo' => $r['pingcode_task_no'] ?? null,
        'pingcodeTaskUrl' => $r['pingcode_task_url'] ?? null,
        'pingcodeSyncedAt' => $r['pingcode_synced_at'] ?? null,
        'assigneeId' => $r['assignee_id'] ?? null,
        'assigneeName' => $r['assignee_name'] ?? null,
        'branch' => ((string) ($r['branch'] ?? '')) !== '' ? (string) $r['branch'] : null,
        'poolAt' => $r['pool_at'],
        'designAt' => $r['design_at'],
        'battleAt' => $r['battle_at'],
        'frontlineAt' => $r['frontline_at'],
        'createdAt' => $r['created_at'],
        'updatedAt' => $r['updated_at'],
    ];
}

/** 列表基础查询（JOIN 部门 + 提交人电话） */
function qly_devreq_base_select(): string
{
    return ' SELECT i.*, d.name AS department_name, su.phone AS submitter_phone';
}

function qly_devreq_base_from(): string
{
    return ' FROM `dev_request` i LEFT JOIN `department` d ON d.id = i.department_id'
        . ' LEFT JOIN `user` su ON su.id = i.submitter_id';
}

/** 列表筛选（不含权限范围） */
/**
 * PingCode 项目成员列表（走 1 小时缓存，取不到就返回空数组，绝不让列表因此报错）。
 * 负责人的 assignee_id 只有同步 PingCode 时才会补上；认领、行内改负责人要靠姓名反查 ID。
 */
function qly_devreq_members_cached(): array
{
    static $cache = null;
    if (is_array($cache)) {
        return $cache;
    }
    $cache = [];
    try {
        $projectId = qly_pingcode_resolve_project((string) qly_pingcode_env('PINGCODE_PROJECT_ID'));
        $typeId = qly_pingcode_task_type_id($projectId);
        $opts = qly_pingcode_task_options($projectId, $typeId);
        if (is_array($opts['members'] ?? null)) {
            $cache = $opts['members'];
        }
    } catch (Throwable $e) {
        $cache = [];
    }
    return $cache;
}

/** 按成员 ID 反查姓名；查不到返回空串 */
function qly_devreq_member_name_by_id(string $memberId): string
{
    if ($memberId === '') {
        return '';
    }
    foreach (qly_devreq_members_cached() as $m) {
        if ((string) ($m['id'] ?? '') === $memberId) {
            return trim((string) ($m['name'] ?? ''));
        }
    }
    return '';
}

/** 按姓名反查成员 ID；查不到返回空串 */
function qly_devreq_member_id_by_name(string $name): string
{
    $name = trim($name);
    if ($name === '') {
        return '';
    }
    foreach (qly_devreq_members_cached() as $m) {
        if (trim((string) ($m['name'] ?? '')) === $name) {
            return (string) ($m['id'] ?? '');
        }
    }
    return '';
}

function qly_devreq_filters(): array
{
    $where = '';
    $params = [];
    $status = (string) qly_input('status', '');
    if ($status !== '') {
        if (!in_array($status, qly_devreq_statuses(), true)) {
            qly_fail('无效的需求状态');
        }
        $where .= ' AND i.status = :st';
        $params[':st'] = $status;
    }
    // 排期状态筛选：
    //   scheduled   = 已加入开发排期（任务池：开发人员从这里领任务）
    //   unscheduled = 还没排期（需求池：只等排期，不再直接开发）
    $planState = (string) qly_input('planState', '');
    if ($planState === 'scheduled') {
        $where .= ' AND i.plan_release_date IS NOT NULL';
    } elseif ($planState === 'unscheduled') {
        $where .= ' AND i.plan_release_date IS NULL';
    }
    $priority = (string) qly_input('priority', '');
    if ($priority !== '') {
        $where .= ' AND i.priority = :pr';
        $params[':pr'] = $priority;
    }
    $moduleId = qly_input_int('moduleId', 0);
    if ($moduleId > 0) {
        $where .= ' AND i.module_id = :mid';
        $params[':mid'] = $moduleId;
    }
    if ((string) qly_input('mine', '') === '1') {
        $where .= ' AND i.submitter_id = :mine';
        $params[':mine'] = (int) qly_current_user()['id'];
    }
    // 提交人筛选（姓名/账号模糊匹配）：我的需求页管理员切「全部需求」时按人查
    $submitter = trim((string) qly_input('submitter', ''));
    if ($submitter !== '') {
        $where .= ' AND (i.submitter_name LIKE :sub1 OR i.submitter_account LIKE :sub2)';
        $params[':sub1'] = '%' . $submitter . '%';
        $params[':sub2'] = '%' . $submitter . '%';
    }
    // 隐藏评审待定的需求（我的需求/评审池开关，默认开启）
    if ((string) qly_input('hidePending', '') === '1') {
        $where .= ' AND i.review_pending = 0';
    }
    // 上线时间范围筛选（发布上线记录页）
    $releasedStart = (string) qly_input('releasedStart', '');
    if ($releasedStart !== '') {
        $where .= ' AND i.released_at >= :rls';
        $params[':rls'] = $releasedStart . ' 00:00:00';
    }
    $releasedEnd = (string) qly_input('releasedEnd', '');
    if ($releasedEnd !== '') {
        $where .= ' AND i.released_at <= :rle';
        $params[':rle'] = $releasedEnd . ' 23:59:59';
    }
    $keyword = (string) qly_input('keyword', '');
    if ($keyword !== '') {
        $where .= ' AND (i.req_no LIKE :kw1 OR i.title LIKE :kw2 OR i.description LIKE :kw3)';
        $kw = '%' . $keyword . '%';
        $params[':kw1'] = $kw;
        $params[':kw2'] = $kw;
        $params[':kw3'] = $kw;
    }
    // 负责人筛选（PingCode 成员 id）
    // 认领只写得出姓名、assignee_id 要等同步 PingCode 才补上，所以这里 id 与姓名都可以命中，
    // 否则「认领后没同步」的任务在按负责人筛选时会凭空消失。
    $assigneeId = (string) qly_input('assigneeId', '');
    if ($assigneeId !== '') {
        $assigneeName = qly_devreq_member_name_by_id($assigneeId);
        if ($assigneeName !== '') {
            $where .= ' AND (i.assignee_id = :asg OR i.assignee_name = :asgname)';
            $params[':asg'] = $assigneeId;
            $params[':asgname'] = $assigneeName;
        } else {
            $where .= ' AND i.assignee_id = :asg';
            $params[':asg'] = $assigneeId;
        }
    }
    // 开发分支筛选（开发中心 / 发布上线记录页）：精确匹配
    $branch = trim((string) qly_input('branch', ''));
    if ($branch !== '') {
        $where .= ' AND i.branch = :br';
        $params[':br'] = $branch;
    }
    // 开发中心「我的任务」：按负责人姓名匹配当前登录用户。
    // 负责人落库的是 PingCode 成员姓名（assignee_name），系统用户与该成员表没有绑定字段，
    // 所以这里用姓名比对；姓名为空时退回账号，避免空条件把结果放大成全量。
    if ((string) qly_input('assigneeSelf', '') === '1') {
        $self = qly_current_user();
        $selfName = trim((string) ($self['name'] ?? ''));
        if ($selfName === '') {
            $selfName = trim((string) ($self['account'] ?? ''));
        }
        if ($selfName === '') {
            $where .= ' AND 1=0';
        } else {
            $where .= ' AND i.assignee_name = :selfname';
            $params[':selfname'] = $selfName;
        }
    }
    return [$where, $params];
}

function qly_api_devreqs_list(): void
{
    $user = qly_auth_user();
    [$filterWhere, $filterParams] = qly_devreq_filters();
    [$scopeWhere, $scopeParams] = qly_devreq_scope_where($user, 'i');

    $page = max(1, qly_input_int('page', 1));
    $pageSize = min(200, max(1, qly_input_int('pageSize', 10)));
    $offset = ($page - 1) * $pageSize;

    $base = qly_devreq_base_from() . ' WHERE 1=1' . $filterWhere;
    $total = (int) qly_val('SELECT COUNT(*)' . $base . $scopeWhere, array_merge($filterParams, $scopeParams));

    // priority 排序固定为：紧急 > 高 > 中 > 低，同级按提交先后（先到先做）
    $sortField = (string) qly_input('sortField', 'createdAt');
    if ($sortField === 'priority') {
        $order = "FIELD(i.priority, '紧急', '高', '中', '低')";
        $dir = 'ASC';
    } elseif ($sortField === 'releasedAt') {
        // 发布上线记录页：按上线时间倒序（最近上线在前）
        $order = 'i.released_at';
        $dir = strtoupper((string) qly_input('sortOrder', 'DESC')) === 'ASC' ? 'ASC' : 'DESC';
    } elseif ($sortField === 'planReleaseDate') {
        // 任务池：按预计上线时间排序（默认先到期先做）
        $order = 'i.plan_release_date';
        $dir = strtoupper((string) qly_input('sortOrder', 'ASC')) === 'DESC' ? 'DESC' : 'ASC';
    } else {
        $order = 'i.created_at';
        // 排序方向：显式传 sortOrder 就听调用方的；
        // 没传时按环节取默认——评审池是「待办队列」，先进池子的先审（ASC，先来先审），
        // 其它环节默认最新在前（DESC）。
        $explicitDir = strtoupper((string) qly_input('sortOrder', ''));
        if ($explicitDir === 'ASC' || $explicitDir === 'DESC') {
            $dir = $explicitDir;
        } else {
            $dir = ((string) qly_input('status', '') === '评审池') ? 'ASC' : 'DESC';
        }
    }

    // 次级排序跟随主排序方向：ASC 时同一秒内按 id 正序，保证「先来的在前」稳定可预期
    $rows = qly_all(
        qly_devreq_base_select() . $base . $scopeWhere
        . ' ORDER BY ' . $order . ' ' . $dir . ', i.id ' . $dir . ' LIMIT ' . $pageSize . ' OFFSET ' . $offset,
        array_merge($filterParams, $scopeParams)
    );
    qly_ok([
        'items' => array_map('qly_devreq_row_public', $rows),
        'total' => $total,
        'page' => $page,
        'pageSize' => $pageSize,
    ]);
}

/**
 * 相邻需求（详情页「上一条 / 下一条」用）。
 * 走的是「进入详情时所在列表」的口径：把列表的筛选与排序参数原样传过来
 * （status / mine / hidePending / keyword / priority / moduleId / assigneeId /
 *  releasedStart / releasedEnd / sortField / sortOrder），
 * 这样从评审池进来就翻评审池、从我的需求进来就翻我的需求，顺序与列表完全一致。
 * 若当前需求不在该筛选集合里（例如直接打开链接、或状态已变），
 * 自动退回「同状态 + 同可见范围」集合，保证按钮仍可用。
 */
function qly_api_devreqs_neighbors(): void
{
    $user = qly_auth_user();
    $id = qly_input_int('id', 0);
    if ($id <= 0) {
        qly_fail('需求不存在');
    }
    $row = qly_one('SELECT id, req_no, title, status FROM `dev_request` WHERE id = :id', [':id' => $id]);
    if (!$row) {
        qly_fail('需求不存在');
    }
    if (!qly_devreq_visible($user, $row)) {
        qly_forbidden('该需求不在您的可见范围');
    }

    [$scopeWhere, $scopeParams] = qly_devreq_scope_where($user, 'i');

    // 列表口径：与列表页同一套筛选
    [$filterWhere, $filterParams] = qly_devreq_filters();
    $statusFilter = (string) qly_input('status', '');
    // 没有任何列表口径、且不是从列表页进来的（直接打开链接 / 站内通知）→ 自动按当前需求所处环节翻，
    // 避免「上一条」跳到别的环节去。列表页跳转时会带 from=list，一律以列表口径为准。
    $fromList = (string) qly_input('from', '') === 'list';
    if ($filterWhere === '' && !$fromList) {
        $statusFilter = (string) $row['status'];
        $filterWhere = ' AND i.status = :auto_st';
        $filterParams = [':auto_st' => $statusFilter];
    }

    // 页面级口径：排期池列表自带「已排期 + 需求池/开发中心 + 上线时间区间」三层约束，
    // 这些不在通用筛选里，由列表页用 scope=schedule 传进来，否则上下条会跑到排期池以外去。
    $listScopeKind = (string) qly_input('scope', '');
    $planRangeParams = [];
    if ($listScopeKind === 'schedule') {
        $filterWhere .= " AND i.plan_release_date IS NOT NULL AND i.status IN ('需求池', '开发中心', '验收中心')";
        $planStart = qly_plan_bound('planStart');
        $planEnd = qly_plan_bound('planEnd');
        if ($planStart !== '' || $planEnd !== '') {
            $filterWhere .= ' AND i.plan_release_date BETWEEN :nb_plan_start AND :nb_plan_end';
            $planRangeParams = [
                ':nb_plan_start' => $planStart !== '' ? $planStart : '1970-01-01',
                ':nb_plan_end' => $planEnd !== '' ? $planEnd : '2999-12-31',
            ];
        }
    }

    // 排序规则与列表保持同一套（列表改了这里要跟着改）
    $sortField = (string) qly_input('sortField', 'createdAt');
    if ($listScopeKind === 'schedule') {
        $dir = strtoupper((string) qly_input('sortOrder', 'ASC')) === 'DESC' ? 'DESC' : 'ASC';
        $orderBy = 'i.plan_release_date ' . $dir . ", FIELD(i.priority, '紧急', '高', '中', '低') ASC, i.id ASC";
    } elseif ($sortField === 'priority') {
        $orderBy = "FIELD(i.priority, '紧急', '高', '中', '低') ASC, i.id ASC";
    } elseif ($sortField === 'releasedAt') {
        $dir = strtoupper((string) qly_input('sortOrder', 'DESC')) === 'ASC' ? 'ASC' : 'DESC';
        $orderBy = 'i.released_at ' . $dir . ', i.id ' . $dir;
    } elseif ($sortField === 'planReleaseDate') {
        $dir = strtoupper((string) qly_input('sortOrder', 'ASC')) === 'DESC' ? 'DESC' : 'ASC';
        $orderBy = 'i.plan_release_date ' . $dir . ', i.id ' . $dir;
    } else {
        $explicit = strtoupper((string) qly_input('sortOrder', ''));
        if ($explicit === 'ASC' || $explicit === 'DESC') {
            $dir = $explicit;
        } else {
            $dir = $statusFilter === '评审池' ? 'ASC' : 'DESC';
        }
        $orderBy = 'i.created_at ' . $dir . ', i.id ' . $dir;
    }

    // 1) 先用「列表筛选 + 可见范围」取整段顺序（只取 id/标题等轻字段）
    $rows = qly_all(
        'SELECT i.id, i.req_no, i.title, i.status FROM `dev_request` i'
        . ' WHERE 1=1' . $filterWhere . $scopeWhere
        . ' ORDER BY ' . $orderBy . ' LIMIT 5000',
        array_merge($filterParams, $planRangeParams, $scopeParams)
    );
    $pos = false;
    foreach ($rows as $i => $r) {
        if ((int) $r['id'] === $id) {
            $pos = $i;
            break;
        }
    }

    // 2) 兜底：只给「没有列表口径」的入口用（直接打开链接 / 站内通知）→ 按当前需求所处环节翻。
    //    从列表进来的若当前需求已不在该列表（如刚评审通过、刚排期、刚撤回），不能再切成
    //    「同状态集合」——那会让上一条/下一条跟着这条需求的变动跑出原列表；此时宁可置灰。
    if ($pos === false && !$fromList) {
        $rows = qly_all(
            'SELECT i.id, i.req_no, i.title, i.status FROM `dev_request` i'
            . ' WHERE i.status = :fb_st' . $scopeWhere
            . ' ORDER BY i.created_at ' . ($statusFilter === '评审池' ? 'ASC' : 'DESC')
            . ', i.id ' . ($statusFilter === '评审池' ? 'ASC' : 'DESC') . ' LIMIT 5000',
            array_merge([':fb_st' => (string) $row['status']], $scopeParams)
        );
        foreach ($rows as $i => $r) {
            if ((int) $r['id'] === $id) {
                $pos = $i;
                break;
            }
        }
    }

    $toPublic = static function (?array $r): ?array {
        if (!is_array($r)) {
            return null;
        }
        return [
            'id' => (int) $r['id'],
            'reqNo' => (string) $r['req_no'],
            'title' => (string) $r['title'],
            'status' => (string) $r['status'],
        ];
    };

    $total = count($rows);
    $prev = ($pos !== false && $pos > 0) ? $toPublic($rows[$pos - 1]) : null;
    $next = ($pos !== false && $pos + 1 < $total) ? $toPublic($rows[$pos + 1]) : null;

    qly_ok([
        'index' => $pos === false ? 0 : $pos + 1,
        'total' => $total,
        'prev' => $prev,
        'next' => $next,
    ]);
}

/** 需求详情：主任务 + 需求级附件（按场景）+ 时间线日志 */
function qly_api_devreqs_detail(): void
{
    $user = qly_auth_user();
    $id = qly_input_int('id', 0);
    $row = qly_one(qly_devreq_base_select() . qly_devreq_base_from() . ' WHERE i.id = :id', [':id' => $id]);
    if (!$row) {
        qly_fail('需求不存在');
    }
    if (!qly_devreq_visible($user, $row)) {
        qly_forbidden('该需求不在您的可见范围');
    }
    $data = qly_devreq_row_public($row);

    // 需求级附件（提交/驳回/完成/上线）
    $data['attachments'] = qly_devreq_attachments_public(
        qly_all('SELECT * FROM `dev_request_attachment` WHERE request_id = :rid ORDER BY id ASC', [':rid' => $id])
    );

    // 时间线日志（该需求相关的全部需求流日志）
    $logs = [];
    $types = ['提交需求', '需求评审', '需求开发', '需求发布', '需求撤回'];
    $in = [];
    $params = [':t' => '%' . $row['req_no'] . '%'];
    foreach ($types as $k => $t) {
        $in[] = ':lg' . $k;
        $params[':lg' . $k] = $t;
    }
    foreach (qly_all(
        'SELECT * FROM `operation_log` WHERE target LIKE :t AND type IN (' . implode(',', $in) . ') ORDER BY created_at DESC, id DESC LIMIT 100',
        $params
    ) as $l) {
        $logs[] = [
            'id' => (int) $l['id'],
            'account' => $l['account'],
            'role' => $l['role'],
            'type' => $l['type'],
            'content' => $l['content'],
            'createdAt' => $l['created_at'],
        ];
    }
    $data['logs'] = $logs;

    // 流转备注（人工留言）：与系统日志一起按时间倒序展示，方便就需求细节沟通留痕
    $comments = [];
    foreach (qly_all(
        'SELECT * FROM `dev_request_comment` WHERE request_id = :rid ORDER BY created_at DESC, id DESC LIMIT 200',
        [':rid' => $id]
    ) as $cm) {
        $comments[] = [
            'id' => (int) $cm['id'],
            'account' => (string) $cm['account'],
            'userName' => (string) $cm['user_name'],
            'role' => (string) $cm['role'],
            'content' => (string) $cm['content'],
            'createdAt' => (string) $cm['created_at'],
        ];
    }
    $data['comments'] = $comments;

    // 字段级变更历史（修改需求时保存的改前/改后）
    $changes = [];
    foreach (qly_all(
        'SELECT * FROM `dev_request_change` WHERE request_id = :rid ORDER BY created_at DESC, id DESC LIMIT 200',
        [':rid' => $id]
    ) as $ch) {
        $items = json_decode((string) $ch['changes_json'], true);
        $changes[] = [
            'id' => (int) $ch['id'],
            'account' => (string) $ch['account'],
            'userName' => (string) $ch['user_name'],
            'role' => (string) $ch['role'],
            'fields' => (string) $ch['fields'],
            'items' => is_array($items) ? $items : [],
            'createdAt' => (string) $ch['created_at'],
        ];
    }
    $data['changes'] = $changes;

    qly_ok($data);
}

/**
 * 需求流转备注（人工留言）。
 * 谁能看这条需求，谁就能留言：提交人、评审委员、产品经理、开发、管理员都可在时间线上补一句，
 * 用于补充说明 / 答疑 / 结论留痕。系统日志仍只由业务动作写入，两者在时间线上混排展示。
 */
function qly_api_devreqs_comment(): void
{
    $user = qly_auth_user();
    $id = qly_input_int('id', 0);
    $content = trim((string) qly_input('content', ''));
    $row = qly_one('SELECT * FROM `dev_request` WHERE id = :id', [':id' => $id]);
    if (!$row) {
        qly_fail('需求不存在');
    }
    if (!qly_devreq_visible($user, $row)) {
        qly_forbidden('该需求不在您的可见范围');
    }
    if ($content === '') {
        qly_fail('备注内容不能为空');
    }
    if (mb_strlen($content) > 1000) {
        qly_fail('备注最多 1000 个字');
    }
    $roles = qly_parse_roles(isset($user['roles']) ? (string) $user['roles'] : null);
    $commentId = qly_insert('dev_request_comment', [
        'request_id' => $id,
        'user_id' => (int) $user['id'],
        'account' => (string) $user['account'],
        'user_name' => ($user['name'] !== null && $user['name'] !== '') ? (string) $user['name'] : (string) $user['account'],
        'role' => $roles ? implode('、', $roles) : '未分配',
        'content' => $content,
        'created_at' => date('Y-m-d H:i:s'),
    ]);
    qly_ok(['id' => $commentId], '备注已添加');
}

/** 提交需求：所有登录用户 → 进入评审池（优先级提交时不选，统一默认「中」，后续由评审委员/产品经理在列表调整） */
function qly_api_devreqs_create(): void
{
    $user = qly_auth_user();
    $title = (string) qly_input('title', '');
    $description = (string) qly_input('description', '');
    $moduleId = qly_input_int('moduleId', 0);
    // 提交阶段不选优先级：固定默认「中」（传入值忽略，防止旧前端或接口直调绕过）
    $priority = '中';
    $attachments = qly_input('attachments', []);

    if (mb_strlen(trim($title)) < 4) {
        qly_fail('需求标题至少 4 个字');
    }
    if (trim($description) === '') {
        qly_fail('请填写需求描述');
    }
    if ($moduleId <= 0) {
        qly_fail('请选择所属模块');
    }
    $module = qly_one('SELECT * FROM `dict_item` WHERE id = :id AND type = :t', [':id' => $moduleId, ':t' => 'module']);
    if (!$module) {
        qly_fail('所属模块不存在');
    }
    if ((int) $module['status'] !== 1) {
        qly_fail('该模块已停用，请选择其他模块');
    }
    if (!in_array($priority, qly_devreq_priorities(), true)) {
        $priority = '中';
    }
    if (is_array($attachments) && count($attachments) > 9) {
        qly_fail('附件最多 9 个');
    }

    $reqNo = qly_devreq_no();
    $now = date('Y-m-d H:i:s');
    $id = qly_insert('dev_request', [
        'req_no' => $reqNo,
        'title' => trim($title),
        'description' => $description,
        'module_id' => $moduleId,
        'module_name' => (string) $module['name'],
        'priority' => $priority,
        'status' => '评审池',
        'submitter_id' => (int) $user['id'],
        'submitter_account' => (string) $user['account'],
        'submitter_name' => $user['name'] !== '' ? (string) $user['name'] : (string) $user['account'],
        'department_id' => $user['department_id'] !== null ? (int) $user['department_id'] : null,
        'created_at' => $now,
    ]);
    qly_devreq_save_attachments($id, 'submit', $attachments, (int) $user['id']);

    qly_log($user, '提交需求', $reqNo, '提交需求：' . trim($title) . '（模块：' . $module['name'] . '，优先级：' . $priority . '，附件 ' . count((array) $attachments) . ' 个）');
    // 说明：新需求进入评审池不再给评审委员发站内消息（评审池列表即可看到），此处仅保留操作日志。
    qly_ok(['id' => $id, 'reqNo' => $reqNo], '需求已提交，等待评审委员会评审');
}

/** 修改需求（提交人本人改自己的 / 管理员改全部；仅评审池阶段，评审开始后不可改） */
/**
 * 计算需求字段级变更：返回 [{field,label,before,after}]，只含有变化的字段。
 * 目的：修改需求时把「改前 / 改后」都存下来，时间线上能直接看差异，
 * 也避免上次那种「描述被覆盖后无法还原」的情况。
 */
function qly_devreq_diff(array $row, array $update): array
{
    $labels = [
        'title' => '需求标题',
        'description' => '需求描述',
        'module_name' => '所属模块',
        'priority' => '优先级',
    ];
    $out = [];
    foreach ($labels as $field => $label) {
        if (!array_key_exists($field, $update)) {
            continue;
        }
        $before = (string) ($row[$field] ?? '');
        $after = (string) ($update[$field] ?? '');
        if ($before === $after) {
            continue;
        }
        $out[] = ['field' => $field, 'label' => $label, 'before' => $before, 'after' => $after];
    }
    return $out;
}

/** 写一条需求变更历史（含完整改前/改后，描述这类长文本也完整保留） */
function qly_devreq_save_change(array $user, int $requestId, array $diff): void
{
    if (!$diff) {
        return;
    }
    $roles = qly_parse_roles(isset($user['roles']) ? (string) $user['roles'] : null);
    $names = array_map(static fn(array $d): string => (string) $d['label'], $diff);
    qly_insert('dev_request_change', [
        'request_id' => $requestId,
        'user_id' => (int) $user['id'],
        'account' => (string) $user['account'],
        'user_name' => ($user['name'] !== null && $user['name'] !== '') ? (string) $user['name'] : (string) $user['account'],
        'role' => $roles ? implode('、', $roles) : '未分配',
        'fields' => mb_substr(implode('、', $names), 0, 250),
        'changes_json' => json_encode($diff, JSON_UNESCAPED_UNICODE),
        'created_at' => date('Y-m-d H:i:s'),
    ]);
}

function qly_api_devreqs_update(): void
{
    $user = qly_auth_user();
    $id = qly_input_int('id', 0);
    $title = trim((string) qly_input('title', ''));
    $description = (string) qly_input('description', '');
    $moduleId = qly_input_int('moduleId', 0);
    $priority = (string) qly_input('priority', '中');
    $attachments = qly_input('attachments', []);

    $row = qly_one('SELECT * FROM `dev_request` WHERE id = :id', [':id' => $id]);
    if (!$row) {
        qly_fail('需求不存在');
    }
    $isAdmin = qly_has_role($user, [QLY_ROLE_ADMIN]);
    if (!$isAdmin && (int) $row['submitter_id'] !== (int) $user['id']) {
        qly_forbidden('仅提交人本人可修改需求');
    }
    if ((string) $row['status'] !== '评审池') {
        qly_fail('需求已进入评审，不可修改');
    }
    if (mb_strlen($title) < 4) {
        qly_fail('需求标题至少 4 个字');
    }
    if (trim($description) === '') {
        qly_fail('请填写需求描述');
    }
    if ($moduleId <= 0) {
        qly_fail('请选择所属模块');
    }
    $module = qly_one('SELECT * FROM `dict_item` WHERE id = :id AND type = :t', [':id' => $moduleId, ':t' => 'module']);
    if (!$module) {
        qly_fail('所属模块不存在');
    }
    if ((int) $module['status'] !== 1) {
        qly_fail('该模块已停用，请选择其他模块');
    }
    // 优先级：修改表单已不含该字段；仅当显式传入合法值时才更新，否则保留列表内已调整的值
    $hasPriority = array_key_exists('priority', (array) qly_body());
    $priority = $hasPriority ? (string) qly_input('priority', '') : '';
    if ($hasPriority && !in_array($priority, qly_devreq_priorities(), true)) {
        qly_fail('无效的优先级');
    }
    if (is_array($attachments) && count($attachments) > 9) {
        qly_fail('附件最多 9 个');
    }

    $now = date('Y-m-d H:i:s');
    $update = [
        'title' => $title,
        'description' => $description,
        'module_id' => $moduleId,
        'module_name' => (string) $module['name'],
        'updated_at' => $now,
    ];
    if ($hasPriority) {
        $update['priority'] = $priority;
    }
    // 先算变更（要用修改前的旧值），再落库
    $diff = qly_devreq_diff($row, $update);
    qly_update('dev_request', $id, $update);
    // 提交附件整体替换：仅在请求携带 attachments 数组时执行（回填失败时前端不传，保持原附件不动）
    if (is_array($attachments)) {
        qly_exec('DELETE FROM `dev_request_attachment` WHERE request_id = :rid AND scene = :sc', [':rid' => $id, ':sc' => 'submit']);
        qly_devreq_save_attachments($id, 'submit', $attachments, (int) $user['id']);
    }
    // 字段级变更留痕（改前/改后完整保存，时间线可对比）
    qly_devreq_save_change($user, $id, $diff);
    $changedLabels = $diff ? implode('、', array_map(static fn(array $d): string => (string) $d['label'], $diff)) : '无内容变化';
    qly_log($user, '提交需求', (string) $row['req_no'], '修改需求：' . $title . '（变更字段：' . $changedLabels . '）');
    qly_ok(null, '需求已修改');
}

/**
 * 删除需求。
 * 权限与状态规则（2026-11 用户拍板）：
 * - 管理员：可删「未发布上线」的全部需求（评审池/需求池/开发中心/验收中心/已驳回/已取消）；
 *   发布上线（终态）不可删——历史成果要留痕。
 * - 提交人本人：仍只能删自己「评审池」里的需求（评审开始后不可改删）。
 * 已同步到 PingCode 的需求：先删除对应工作项（删失败/未配置则中止删除），保证两边一致。
 * 连同附件记录与落盘文件一起删除。
 */
function qly_api_devreqs_delete(): void
{
    $user = qly_auth_user();
    $id = qly_input_int('id', 0);
    $row = qly_one('SELECT * FROM `dev_request` WHERE id = :id', [':id' => $id]);
    if (!$row) {
        qly_fail('需求不存在');
    }
    $isAdmin = qly_has_role($user, [QLY_ROLE_ADMIN]);
    $status = (string) $row['status'];
    if (!$isAdmin && (int) $row['submitter_id'] !== (int) $user['id']) {
        qly_forbidden('仅提交人本人可删除需求');
    }
    if ($isAdmin) {
        if ($status === '发布上线') {
            qly_fail('需求已发布上线，不可删除（历史成果留痕；如需下架请联系管理员另行处理）');
        }
    } else {
        if ($status !== '评审池') {
            qly_fail('需求已进入评审，不可删除');
        }
    }

    // 已同步到 PingCode：先删工作项（删失败/未配置则中止，保持两边一致）
    $pcTaskId = trim((string) ($row['pingcode_task_id'] ?? ''));
    $pcTaskNo = trim((string) ($row['pingcode_task_no'] ?? ''));
    if ($pcTaskId !== '') {
        require_once __DIR__ . '/../inc/pingcode.php';
        if (!qly_pingcode_configured()) {
            qly_fail('该需求已同步到 PingCode，但 PingCode 未配置（缺少 PINGCODE_CLIENT_ID / PINGCODE_CLIENT_SECRET / PINGCODE_PROJECT_ID），无法删除；请先在 .env 补充配置');
        }
        try {
            qly_pingcode_delete_task($pcTaskId);
        } catch (Throwable $e) {
            qly_fail('删除中止：删除 PingCode 工作项失败（' . ($pcTaskNo !== '' ? $pcTaskNo . '，' : '') . $e->getMessage() . '）。请先在 PingCode 处理或稍后重试，期间需求未被删除');
        }
    }

    // 先收集待删除的上传文件路径（数据库删掉后就查不到了）
    $files = [];
    foreach (qly_all('SELECT url FROM `dev_request_attachment` WHERE request_id = :rid', [':rid' => $id]) as $r) {
        $files[] = (string) $r['url'];
    }

    $pdo = qly_db();
    $pdo->beginTransaction();
    try {
        qly_exec('DELETE FROM `dev_request_attachment` WHERE request_id = :rid', [':rid' => $id]);
        qly_exec('DELETE FROM `dev_request` WHERE id = :id', [':id' => $id]);
        $pdo->commit();
    } catch (Throwable $e) {
        $pdo->rollBack();
        qly_fail('删除失败，请重试');
    }

    // 落盘文件清理：只删本站 uploads 目录下的文件，失败不影响主流程（与问题删除同规则）
    $uploadRoot = realpath((string) qly_app_config()['upload_dir']);
    if ($uploadRoot !== false) {
        foreach (array_unique($files) as $url) {
            $rel = parse_url($url, PHP_URL_PATH);
            if (!is_string($rel) || strpos($rel, '/uploads/') !== 0) {
                continue;
            }
            $path = realpath($uploadRoot . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, substr($rel, strlen('/uploads/'))));
            // 路径必须落在 uploads 目录内，防止 ../ 穿越
            if ($path !== false && strpos($path, $uploadRoot) === 0 && is_file($path)) {
                @unlink($path);
            }
        }
    }

    qly_log($user, '提交需求', (string) $row['req_no'], '删除需求（' . $status . '）：' . $row['title'] . ($pcTaskId !== '' ? '；已删除 PingCode 工作项' . ($pcTaskNo !== '' ? '（' . $pcTaskNo . '）' : '') : ''));
    qly_ok(null, '需求已删除');
}

/** 评审：评审委员 通过→需求池 / 驳回→需求作废（终态；误驳可由管理员撤回到评审池，见 #20） */
function qly_api_devreqs_review(): void
{
    $user = qly_auth_user();
    if (!qly_can_review_req($user)) {
        qly_forbidden('仅评审委员或管理员可评审需求');
    }
    $id = qly_input_int('id', 0);
    $action = (string) qly_input('action', '');
    $comment = trim((string) qly_input('comment', ''));
    // 评审通过时可顺手定优先级（不传则保持原值）
    $priorityInput = trim((string) qly_input('priority', ''));
    $attachments = qly_input('attachments', []);
    $row = qly_one('SELECT * FROM `dev_request` WHERE id = :id', [':id' => $id]);
    if (!$row) {
        qly_fail('需求不存在');
    }
    if ((string) $row['status'] !== '评审池') {
        qly_fail('该需求不在评审池');
    }
    $name = $user['name'] !== '' ? (string) $user['name'] : (string) $user['account'];
    $now = date('Y-m-d H:i:s');

    if ($action === '通过') {
        // 优先级：评审通过时可以定档（进需求池后按优先级排序，所以这里定比列表里改更顺手）
        $newPriority = $priorityInput !== '' ? $priorityInput : (string) $row['priority'];
        if (!in_array($newPriority, qly_devreq_priorities(), true)) {
            qly_fail('优先级不合法');
        }
        $update = [
            'status' => '需求池',
            'review_pending' => 0,
            'reviewer_id' => (int) $user['id'],
            'reviewer_name' => $name,
            'review_comment' => $comment !== '' ? $comment : null,
            'reviewed_at' => $now,
            'pool_at' => $now,
            'updated_at' => $now,
        ];
        if ($newPriority !== (string) $row['priority']) {
            $update['priority'] = $newPriority;
        }
        qly_update('dev_request', $id, $update);
        // 优先级有变化 → 记一条字段级变更（时间线可看改前/改后）
        if ($newPriority !== (string) $row['priority']) {
            qly_devreq_save_change($user, $id, [[
                'field' => 'priority',
                'label' => '优先级',
                'before' => (string) $row['priority'],
                'after' => $newPriority,
            ]]);
        }
        $priorityNote = $newPriority !== (string) $row['priority']
            ? '，优先级：' . $row['priority'] . ' → ' . $newPriority
            : '';
        qly_log($user, '需求评审', (string) $row['req_no'], '评审通过：' . $row['title'] . $priorityNote . ($comment !== '' ? '，意见：' . mb_substr($comment, 0, 80) : ''));
        qly_notify([(int) $row['submitter_id']], '您的需求已评审通过', '需求 ' . $row['req_no'] . ' 已进入需求池，等待开发工程师认领开发', '/dev/reqs/' . $id, (int) $user['id']);
        qly_notify(
            qly_notify_user_ids_by_roles([QLY_ROLE_PM]),
            '需求池有新任务',
            '【' . $row['module_name'] . '】' . $row['title'],
            '/dev/reqs/' . $id,
            (int) $user['id']
        );
        qly_ok(null, '评审通过，需求已进入需求池');
    }

    if ($action === '待定') {
        if (trim($comment) === '') {
            qly_fail('请填写待定备注');
        }
        // 待定：需求暂留评审池并标记，之后仍可评审通过或驳回
        qly_update('dev_request', $id, [
            'review_pending' => 1,
            'reviewer_id' => (int) $user['id'],
            'reviewer_name' => $name,
            'review_comment' => $comment,
            'reviewed_at' => $now,
            'updated_at' => $now,
        ]);
        qly_log($user, '需求评审', (string) $row['req_no'], '评审待定：' . $row['title'] . '，备注：' . mb_substr($comment, 0, 80));
        qly_ok(null, '已标记待定，需求保留在评审池');
    }

    if ($action === '驳回') {
        if (trim($comment) === '') {
            qly_fail('请填写驳回原因');
        }
        // 评审驳回 = 需求作废（终态；误驳可由管理员撤回到评审池重新评审，见 #20）
        qly_update('dev_request', $id, [
            'status' => '已驳回',
            'review_pending' => 0,
            'reviewer_id' => (int) $user['id'],
            'reviewer_name' => $name,
            'review_comment' => $comment,
            'reviewed_at' => $now,
            'updated_at' => $now,
        ]);
        qly_devreq_save_attachments($id, 'reject', $attachments, (int) $user['id']);
        qly_log($user, '需求评审', (string) $row['req_no'], '评审驳回（作废）：' . $row['title'] . '，原因：' . mb_substr($comment, 0, 80));
        qly_notify([(int) $row['submitter_id']], '您的需求未通过评审', '需求 ' . $row['req_no'] . ' 已作废。驳回原因：' . mb_substr($comment, 0, 80), '/dev/reqs/' . $id, (int) $user['id']);
        qly_ok(null, '已驳回，该需求已作废（如误驳，管理员可撤回）');
    }

    qly_fail('无效的评审操作');
}

/**
 * 修改需求优先级（评审委员 / 产品经理 / 管理员；各列表行内直接调整）。
 * 说明：提交需求时不选优先级（默认「中」），优先级由上述角色按实际情况调整；
 * 任意环节均可调整（含发布上线，用于事后修正登记），操作写入流转日志。
 */
function qly_api_devreqs_priority(): void
{
    $user = qly_auth_user();
    $roles = qly_parse_roles(isset($user['roles']) ? (string) $user['roles'] : null);
    $allowed = [QLY_ROLE_ADMIN, QLY_ROLE_COMMITTEE, QLY_ROLE_PM];
    if (count(array_intersect($roles, $allowed)) === 0) {
        qly_forbidden('仅评审委员、产品经理或管理员可调整优先级');
    }
    $id = qly_input_int('id', 0);
    $priority = (string) qly_input('priority', '');
    if (!in_array($priority, qly_devreq_priorities(), true)) {
        qly_fail('无效的优先级');
    }
    $row = qly_one('SELECT * FROM `dev_request` WHERE id = :id', [':id' => $id]);
    if (!$row) {
        qly_fail('需求不存在');
    }
    if ((string) $row['priority'] === $priority) {
        qly_ok(['priority' => $priority], '优先级未变化');
    }
    $now = date('Y-m-d H:i:s');
    qly_update('dev_request', $id, [
        'priority' => $priority,
        'updated_at' => $now,
    ]);
    qly_log($user, '需求评审', (string) $row['req_no'], '调整优先级：' . $row['title'] . '（' . (string) $row['priority'] . ' → ' . $priority . '）');
    qly_ok(['priority' => $priority], '优先级已调整');
}

/* ==================== 排期池（原「开发排期」） ==================== */

/** 能否编排开发排期：产品经理 / 管理员（排期属于计划工作，评审委员只负责评审） */
function qly_can_schedule_req(array $user): bool
{
    return qly_has_role($user, [QLY_ROLE_PM, QLY_ROLE_ADMIN]);
}

/** 可参与排期的需求：已评审通过（需求池 / 开发中心）、尚未上线，且还没有排期 */
function qly_devreq_schedulable_where(string $alias = 'i'): string
{
    return " AND {$alias}.status IN ('需求池', '开发中心') AND {$alias}.plan_release_date IS NULL";
}

/**
 * 开发排期 · 候选需求（「添加排期」弹窗用）。
 * 只给：已评审通过（需求池 / 开发中心）、尚未上线、且还没有排期的需求。
 * 排序与需求池一致：紧急 > 高 > 中 > 低，同级按提交先后（先来先排）。
 */
function qly_api_devreqs_schedule_candidates(): void
{
    $user = qly_auth_user();
    if (!qly_can_schedule_req($user)) {
        qly_forbidden('仅产品经理或管理员可编排排期');
    }
    [$filterWhere, $filterParams] = qly_devreq_filters();
    [$scopeWhere, $scopeParams] = qly_devreq_scope_where($user, 'i');
    $page = max(1, qly_input_int('page', 1));
    $pageSize = min(200, max(1, qly_input_int('pageSize', 20)));
    $offset = ($page - 1) * $pageSize;
    $base = qly_devreq_base_from() . ' WHERE 1=1' . $filterWhere . qly_devreq_schedulable_where('i');
    $params = array_merge($filterParams, $scopeParams);
    $total = (int) qly_val('SELECT COUNT(*)' . $base . $scopeWhere, $params);
    $rows = qly_all(
        qly_devreq_base_select() . $base . $scopeWhere
        . " ORDER BY FIELD(i.priority, '紧急', '高', '中', '低') ASC, i.created_at ASC, i.id ASC"
        . ' LIMIT ' . $pageSize . ' OFFSET ' . $offset,
        $params
    );
    qly_ok([
        'items' => array_map('qly_devreq_row_public', $rows),
        'total' => $total,
        'page' => $page,
        'pageSize' => $pageSize,
    ]);
}

/** 读取一个预计上线时间区间端点（YYYY-MM-DD），不合法直接报错；空返回 ''。 */
function qly_plan_bound(string $key): string
{
    $v = trim((string) qly_input($key, ''));
    if ($v === '') {
        return '';
    }
    if (preg_match('/^([0-9]{4})-([0-9]{2})-([0-9]{2})$/', $v, $m) !== 1 || !checkdate((int) $m[2], (int) $m[3], (int) $m[1])) {
        qly_fail('预计上线时间区间格式应为 YYYY-MM-DD');
    }
    return $v;
}

/**
 * 开发排期 · 排期列表（已排期且未上线；上线后自动移出）。
 * 排序：预计上线日期近的在前（同一天按优先级），sortOrder=DESC 可反向。
 * 另附概览：已排期总数 / 本周内（含今天 7 天）/ 已逾期。
 */
function qly_api_devreqs_schedule(): void
{
    $user = qly_auth_user();
    if (!qly_can_schedule_req($user)) {
        qly_forbidden('仅产品经理或管理员可查看排期池');
    }
    [$filterWhere, $filterParams] = qly_devreq_filters();
    [$scopeWhere, $scopeParams] = qly_devreq_scope_where($user, 'i');
    $page = max(1, qly_input_int('page', 1));
    $pageSize = min(200, max(1, qly_input_int('pageSize', 20)));
    $offset = ($page - 1) * $pageSize;
    // 已发布上线的需求不再出现在排期里（上线后由「发布上线」记录页承接）
    $scheduled = " AND i.plan_release_date IS NOT NULL AND i.status IN ('需求池', '开发中心', '验收中心')";
    // 预计上线时间区间筛选（planStart / planEnd，YYYY-MM-DD）
    $rangeWhere = '';
    $rangeParams = [];
    $planStart = qly_plan_bound('planStart');
    $planEnd = qly_plan_bound('planEnd');
    if ($planStart !== '' || $planEnd !== '') {
        $rangeWhere = ' AND i.plan_release_date BETWEEN :plan_start AND :plan_end';
        $rangeParams = [
            ':plan_start' => $planStart !== '' ? $planStart : '1970-01-01',
            ':plan_end' => $planEnd !== '' ? $planEnd : '2999-12-31',
        ];
    }
    $base = qly_devreq_base_from() . ' WHERE 1=1' . $filterWhere . $scheduled . $rangeWhere;
    $params = array_merge($filterParams, $scopeParams, $rangeParams);
    $total = (int) qly_val('SELECT COUNT(*)' . $base . $scopeWhere, $params);
    $dir = strtoupper((string) qly_input('sortOrder', 'ASC')) === 'DESC' ? 'DESC' : 'ASC';
    $rows = qly_all(
        qly_devreq_base_select() . $base . $scopeWhere
        . ' ORDER BY i.plan_release_date ' . $dir . ", FIELD(i.priority, '紧急', '高', '中', '低') ASC, i.id ASC"
        . ' LIMIT ' . $pageSize . ' OFFSET ' . $offset,
        $params
    );
    $sum = qly_one(
        'SELECT COUNT(*) AS total,'
        // 逾期 = 预计上线日已过；本周 = 今天起 7 天内到期
        . ' SUM(CASE WHEN i.plan_release_date < CURDATE() THEN 1 ELSE 0 END) AS overdue,'
        . ' SUM(CASE WHEN i.plan_release_date >= CURDATE() AND i.plan_release_date <= DATE_ADD(CURDATE(), INTERVAL 6 DAY) THEN 1 ELSE 0 END) AS thisWeek'
        . $base . $scopeWhere,
        $params
    );
    qly_ok([
        'items' => array_map('qly_devreq_row_public', $rows),
        'total' => $total,
        'page' => $page,
        'pageSize' => $pageSize,
        'summary' => [
            'total' => (int) ($sum['total'] ?? 0),
            'overdue' => (int) ($sum['overdue'] ?? 0),
            'thisWeek' => (int) ($sum['thisWeek'] ?? 0),
        ],
    ]);
}

/**
 * 开发排期 · 设置 / 修改 / 取消预计上线时间。
 * 参数：id 或 ids[]（批量，供「添加排期」一次选多条）；planReleaseDate（YYYY-MM-DD，空=取消排期）。
 * 只有评审通过（需求池 / 开发中心）的需求能排期：发布上线、评审池、已驳回、已取消一律拒绝；
 * 已排期的需求再次设置视为修改（列表里直接改日期），不会产生重复排期。
 */
function qly_api_devreqs_schedule_set(): void
{
    $user = qly_auth_user();
    if (!qly_can_schedule_req($user)) {
        qly_forbidden('仅产品经理或管理员可编排排期');
    }
    $dateInput = trim((string) qly_input('planReleaseDate', ''));
    $date = '';
    if ($dateInput !== '') {
        if (preg_match('/^([0-9]{4})-([0-9]{2})-([0-9]{2})$/', $dateInput, $dd) !== 1) {
            qly_fail('预计上线时间格式应为 YYYY-MM-DD');
        }
        $date = $dateInput;
        $y = (int) $dd[1];
        $m = (int) $dd[2];
        $d = (int) $dd[3];
        if (!checkdate($m, $d, $y)) {
            qly_fail('预计上线时间不是有效日期');
        }
        if ($date < date('Y-m-d')) {
            qly_fail('预计上线时间不能早于今天');
        }
    }
    $ids = qly_input('ids', null);
    if (!is_array($ids)) {
        $ids = [qly_input_int('id', 0)];
    }
    $ids = array_values(array_unique(array_filter(array_map('intval', $ids), static fn(int $v): bool => $v > 0)));
    if (!$ids) {
        qly_fail('请先选择需求');
    }
    if (count($ids) > 200) {
        qly_fail('一次最多处理 200 条需求');
    }
    // 先整批校验：任何一条不合法就整体拒绝，避免改一半
    $rows = [];
    foreach ($ids as $id) {
        $row = qly_one('SELECT * FROM `dev_request` WHERE id = :id', [':id' => $id]);
        if (!$row) {
            qly_fail('需求不存在（ID ' . $id . '）');
        }
        $status = (string) $row['status'];
        if (!in_array($status, ['需求池', '开发中心'], true)) {
            $reason = $status === '发布上线' ? '已发布上线的需求不能排期' : '只有评审通过的需求才能排期';
            qly_fail($reason . '：' . (string) $row['req_no']);
        }
        $rows[] = $row;
    }
    $name = ($user['name'] !== null && $user['name'] !== '') ? (string) $user['name'] : (string) $user['account'];
    $now = date('Y-m-d H:i:s');
    $changed = 0;
    foreach ($rows as $row) {
        $id = (int) $row['id'];
        $before = (string) ($row['plan_release_date'] ?? '');
        if ($before === $date) {
            continue;
        }
        qly_update('dev_request', $id, [
            'plan_release_date' => $date !== '' ? $date : null,
            'plan_release_by' => $date !== '' ? $name : null,
            'plan_release_at' => $date !== '' ? $now : null,
            'updated_at' => $now,
        ]);
        $beforeText = $before;
        $afterText = $date;
        qly_devreq_save_change($user, $id, [[
            'field' => 'plan_release_date',
            'label' => '预计上线时间',
            'before' => $beforeText,
            'after' => $afterText,
        ]]);
        qly_log(
            $user,
            '排期池',
            (string) $row['req_no'],
            ($date !== '' ? '设置预计上线时间：' : '取消排期：') . $row['title']
                . '（' . ($beforeText !== '' ? $beforeText : '未排期') . ' → ' . ($afterText !== '' ? $afterText : '未排期') . '）'
        );
        $changed++;
    }
    if ($changed === 0) {
        qly_ok(['updated' => 0], '预计上线时间未变化');
    }
    qly_ok(['updated' => $changed], $date !== '' ? '预计上线时间已保存' : '已取消排期');
}

/**
 * 任务插入：产品经理 / 管理员把一条「紧急插队任务」直接放进排期池（跳过评审排队）。
 * 与普通需求的差别：不经评审池，创建即带预计上线时间 —— 排期池看得到、任务池可直接认领。
 */
function qly_api_devreqs_insert_task(): void
{
    $user = qly_auth_user();
    if (!qly_can_schedule_req($user)) {
        qly_forbidden('仅产品经理或管理员可插入任务');
    }
    $title = trim((string) qly_input('title', ''));
    $description = trim((string) qly_input('description', ''));
    $moduleId = qly_input_int('moduleId', 0);
    $priority = trim((string) qly_input('priority', '紧急'));
    if (!in_array($priority, qly_devreq_priorities(), true)) {
        $priority = '紧急';
    }
    $date = trim((string) qly_input('planReleaseDate', ''));

    if (mb_strlen($title) < 4) {
        qly_fail('任务标题至少 4 个字');
    }
    if ($description === '') {
        qly_fail('请填写任务说明（开发同学照着做）');
    }
    if ($moduleId <= 0) {
        qly_fail('请选择所属模块');
    }
    $module = qly_one('SELECT * FROM `dict_item` WHERE id = :id AND type = :t', [':id' => $moduleId, ':t' => 'module']);
    if (!$module) {
        qly_fail('所属模块不存在');
    }
    if ((int) $module['status'] !== 1) {
        qly_fail('该模块已停用，请选择其他模块');
    }
    if (preg_match('/^([0-9]{4})-([0-9]{2})-([0-9]{2})$/', $date, $dd) !== 1
        || !checkdate((int) $dd[2], (int) $dd[3], (int) $dd[1])) {
        qly_fail('预计上线时间格式应为 YYYY-MM-DD');
    }
    if ($date < date('Y-m-d')) {
        qly_fail('预计上线时间不能早于今天');
    }

    $name = $user['name'] !== '' ? (string) $user['name'] : (string) $user['account'];
    $now = date('Y-m-d H:i:s');
    $reqNo = qly_devreq_no();
    $id = qly_insert('dev_request', [
        'req_no' => $reqNo,
        'title' => $title,
        'description' => $description,
        'module_id' => $moduleId,
        'module_name' => (string) $module['name'],
        'priority' => $priority,
        // 跳过评审池：直接落成「评审通过 + 已排期」，流程上就是任务池里的任务
        'status' => '需求池',
        'submitter_id' => (int) $user['id'],
        'submitter_account' => (string) $user['account'],
        'submitter_name' => $name,
        'department_id' => $user['department_id'] !== null ? (int) $user['department_id'] : null,
        'review_pending' => 0,
        'reviewer_id' => (int) $user['id'],
        'reviewer_name' => $name,
        'review_comment' => '紧急插入任务（跳过评审）',
        'reviewed_at' => $now,
        'pool_at' => $now,
        'plan_release_date' => $date,
        'plan_release_by' => $name,
        'plan_release_at' => $now,
        'created_at' => $now,
        'updated_at' => $now,
    ]);
    // 日志类型用「需求评审」：插入即视为一次自动通过的评审（时间线会显示，且不污染评审池队列）
    qly_log(
        $user,
        '需求评审',
        $reqNo,
        '插入紧急任务（跳过评审）：' . $title . '（模块：' . $module['name'] . '，优先级：' . $priority . '，预计上线：' . $date . '）'
    );
    qly_ok(['id' => $id, 'reqNo' => $reqNo], '任务已插入排期池，可到任务池认领开发');
}

/** 开发（管理员在任务池指定开发）：需求池 → 开发中心。
 * 权限说明：普通开发工程师不再自行挑任务，改为在开发中心「领取任务」（抽奖）；
 * 任务池的「开发」按钮只对管理员开放（服务端同样只认管理员）。 */
function qly_api_devreqs_develop(): void
{
    $user = qly_auth_user();
    if (!qly_has_role($user, [QLY_ROLE_ADMIN])) {
        qly_forbidden('仅管理员可在任务池指定开发；开发工程师请到开发中心「领取任务」');
    }
    $id = qly_input_int('id', 0);
    $row = qly_one('SELECT * FROM `dev_request` WHERE id = :id', [':id' => $id]);
    if (!$row) {
        qly_fail('需求不存在');
    }
    if ((string) $row['status'] !== '需求池') {
        qly_fail('该需求不在任务池');
    }
    // 只有「已加入开发排期」的需求才在任务池里，开发人员从这里领任务；
    // 需求池只负责等排期，不再直接开发（否则排期与实际开工就脱节了）。
    if ((string) ($row['plan_release_date'] ?? '') === '') {
        qly_fail('该需求还没排期，请先在「排期池」设置预计上线时间');
    }
    $name = $user['name'] !== '' ? (string) $user['name'] : (string) $user['account'];
    $now = date('Y-m-d H:i:s');
    // 认领即成为负责人：姓名写进 assignee_name（「我的任务」按姓名匹配），
    // 同时按姓名反查 PingCode 成员 id 一起落库 —— 否则负责人筛选（按 id）会漏掉这条，
    // 必须等同步 PingCode 才能筛出来。反查不到（非项目成员/外网不通）就留空，不影响认领。
    $memberId = qly_devreq_member_id_by_name($name);
    qly_update('dev_request', $id, [
        'status' => '开发中心',
        'battle_at' => $now,
        'assignee_id' => $memberId !== '' ? $memberId : null,
        'assignee_name' => $name,
        'updated_at' => $now,
    ]);
    qly_log($user, '需求开发', (string) $row['req_no'], '管理员指定开发，进入开发中心：' . $row['title'] . '（负责人：' . $name . '）');
    qly_notify([(int) $row['submitter_id']], '您的需求已进入开发', '开发工程师 ' . $name . ' 已认领需求 ' . $row['req_no'] . '，正在开发中', '/dev/reqs/' . $id, (int) $user['id']);
    qly_ok(null, '开发任务已创建，需求进入开发中心');
}

/**
 * 抽奖领任务（开发中心「领取任务」按钮；开发工程师 / 管理员）。
 * 分配规则：服务端强制「最高优先级层派完才轮到下一层」——先取候选里可用优先级最高的一层
 * （紧急 > 高 > 中 > 低），同层内随机抽一条，防止开发人员挑任务。
 * 事务 + SELECT ... FOR UPDATE 锁定候选行，避免两人并发抽到同一条。
 * 返回抽中需求摘要，前端抽奖动画用它展示结果。
 */
function qly_api_devreqs_draw_task(): void
{
    $user = qly_auth_user();
    if (!qly_can_develop_req($user)) {
        qly_forbidden('仅开发工程师或管理员可领取任务');
    }
    $name = $user['name'] !== '' ? (string) $user['name'] : (string) $user['account'];
    $now = date('Y-m-d H:i:s');

    $pdo = qly_db();
    $pdo->beginTransaction();
    try {
        // 候选：任务池（已排期、未认领）的需求，行锁防并发重复抽取
        $rows = qly_all(
            'SELECT id, req_no, title, priority, module_name, plan_release_date, submitter_id'
            . " FROM `dev_request` WHERE status = '需求池' AND plan_release_date IS NOT NULL"
            . ' ORDER BY id ASC FOR UPDATE'
        );
        if (!$rows) {
            $pdo->rollBack();
            qly_fail('任务池当前没有可领取的任务（需已排期且未被认领）');
        }
        // 优先级层：紧急 > 高 > 中 > 低；取最高非空层，层内随机
        $layers = ['紧急', '高', '中', '低'];
        $picked = null;
        foreach ($layers as $layer) {
            $layerRows = array_values(array_filter($rows, fn(array $r): bool => (string) $r['priority'] === $layer));
            if ($layerRows) {
                $picked = $layerRows[random_int(0, count($layerRows) - 1)];
                break;
            }
        }
        if ($picked === null) {
            $pdo->rollBack();
            qly_fail('任务池当前没有可领取的任务（需已排期且未被认领）');
        }
        $id = (int) $picked['id'];
        // 认领即成为负责人：姓名写进 assignee_name（「我的任务」按姓名匹配），
        // 同时按姓名反查 PingCode 成员 id 一起落库（反查不到就留空，不影响领取）。
        $memberId = qly_devreq_member_id_by_name($name);
        qly_update('dev_request', $id, [
            'status' => '开发中心',
            'battle_at' => $now,
            'assignee_id' => $memberId !== '' ? $memberId : null,
            'assignee_name' => $name,
            'updated_at' => $now,
        ]);
        $pdo->commit();
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        // qly_fail 直接 exit 不会走到这里；能进 catch 的是 PDO/代码异常，兜底通用提示
        qly_fail('领取任务失败，请重试');
    }

    qly_log($user, '需求开发', (string) $picked['req_no'], '抽奖领取任务，进入开发中心：' . $picked['title'] . '（优先级：' . $picked['priority'] . '，负责人：' . $name . '）');
    qly_notify(
        [(int) $picked['submitter_id']],
        '您的需求已被领取开发',
        '【' . $picked['title'] . '】已被 ' . $name . ' 领取，正在开发中',
        '/dev/reqs/' . (int) $picked['id'],
        (int) $user['id']
    );
    qly_ok([
        'id' => (int) $picked['id'],
        'reqNo' => (string) $picked['req_no'],
        'title' => (string) $picked['title'],
        'priority' => (string) $picked['priority'],
        'moduleName' => (string) ($picked['module_name'] ?? ''),
        'planReleaseDate' => (string) ($picked['plan_release_date'] ?? ''),
    ], '领取成功，开始开发吧');
}

/** 开发完成（开发中心 → 验收中心；开发工程师 / 管理员，支持批量）。
 *  验收中心里点「上线」才正式发布；开发完成只标记 dev_done_at（此前历史遗留字段，正好复用）。 */
function qly_api_devreqs_dev_done(): void
{
    $user = qly_auth_user();
    if (!qly_has_role($user, [QLY_ROLE_DEV, QLY_ROLE_ADMIN])) {
        qly_forbidden('仅开发工程师或管理员可提交开发完成');
    }
    $ids = qly_input('ids');
    if (is_array($ids) && $ids) {
        $targets = array_values(array_unique(array_map('intval', $ids)));
    } else {
        // 兼容单选场景
        $one = qly_input_int('id', 0);
        $targets = $one > 0 ? [$one] : [];
    }
    if (!$targets) {
        qly_fail('请选择要提交验收的需求');
    }
    $name = $user['name'] !== '' ? (string) $user['name'] : (string) $user['account'];
    $now = date('Y-m-d H:i:s');
    $okCount = 0;
    $skipCount = 0;
    foreach ($targets as $tid) {
        if ($tid <= 0) {
            $skipCount++;
            continue;
        }
        $row = qly_one('SELECT * FROM `dev_request` WHERE id = :id', [':id' => $tid]);
        if (!$row || (string) $row['status'] !== '开发中心') {
            $skipCount++;
            continue;
        }
        qly_update('dev_request', $tid, [
            'status' => '验收中心',
            'dev_done_at' => $now,
            'updated_at' => $now,
        ]);
        qly_log($user, '需求完成', (string) $row['req_no'], '提交开发完成，进入验收中心：' . $row['title'] . '（开发工程师：' . $name . '）');
        $watchIds = array_values(array_unique(array_filter([
            (int) $row['submitter_id'],
        ])));
        qly_notify($watchIds, '您的需求已提交验收', '【' . $row['title'] . '】开发完成，已进入验收中心，验收通过后正式发布', '/dev/reqs/' . $tid, (int) $user['id']);
        $okCount++;
    }
    if ($okCount === 0) {
        qly_fail('没有可提交的需求（需处于开发中心）');
    }
    $msg = '已提交验收 ' . $okCount . ' 条' . ($skipCount > 0 ? '，另有 ' . $skipCount . ' 条已跳过（状态不符）' : '');
    qly_ok(['affected' => $okCount, 'skipped' => $skipCount], $msg);
}

/** 验收中心发布上线（开发工程师或管理员，支持批量）→ 直接上线（状态=发布上线，记录上线时间与操作人） */
function qly_api_devreqs_battle_publish(): void
{
    $user = qly_auth_user();
    if (!qly_has_role($user, [QLY_ROLE_DEV, QLY_ROLE_ADMIN])) {
        qly_forbidden('仅开发工程师或管理员可发布上线');
    }
    $ids = qly_input('ids');
    if (is_array($ids) && $ids) {
        $targets = array_values(array_unique(array_map('intval', $ids)));
    } else {
        // 兼容单选场景
        $one = qly_input_int('id', 0);
        $targets = $one > 0 ? [$one] : [];
    }
    if (!$targets) {
        qly_fail('请选择要发布的需求');
    }
    $name = $user['name'] !== '' ? (string) $user['name'] : (string) $user['account'];
    $now = date('Y-m-d H:i:s');
    $okCount = 0;
    $skipCount = 0;
    foreach ($targets as $tid) {
        if ($tid <= 0) {
            $skipCount++;
            continue;
        }
        $row = qly_one('SELECT * FROM `dev_request` WHERE id = :id', [':id' => $tid]);
        if (!$row || (string) $row['status'] !== '验收中心') {
            $skipCount++;
            continue;
        }
        qly_update('dev_request', $tid, [
            'status' => '发布上线',
            'released_at' => $now,
            'released_by' => $name,
            'updated_at' => $now,
        ]);
        qly_log($user, '需求发布', (string) $row['req_no'], '发布上线：' . $row['title'] . '（验收通过，开发工程师发布）');
        $watchIds = array_values(array_unique(array_filter([
            (int) $row['submitter_id'],
        ])));
        qly_notify($watchIds, '您的需求已上线', '【' . $row['title'] . '】已正式发布上线', '/dev/reqs/' . $tid, (int) $user['id']);
        $okCount++;
    }
    if ($okCount === 0) {
        qly_fail('没有可发布的需求（需处于验收中心）');
    }
    $msg = '已上线 ' . $okCount . ' 条' . ($skipCount > 0 ? '，另有 ' . $skipCount . ' 条已跳过（状态不符）' : '');
    qly_ok(['affected' => $okCount, 'skipped' => $skipCount], $msg);
}

/**
 * 撤回（仅管理员）：把需求的处理进度退回上一步（正向流程退一步；已驳回→评审池用于撤销误驳；已取消为终态不可撤回）。
 * 流转规则：需求池 → 评审池；开发中心 → 需求池；验收中心 → 开发中心；发布上线 → 验收中心；已驳回 → 评审池。
 * 回退时清理该环节产生的登记（评审结果/进入开发/开发完成/上线登记），保证状态与字段自洽；
 * 退回评审池时同时清除评审待定标记（等待重新评审）。操作写入流转日志并通知相关人。
 * PingCode 工作项：发布上线 → 验收中心、验收中心 → 开发中心（回退后任务仍在进行中）只退回本地进度，
 *   PingCode 上的工作项保留、不删除（开发还要继续跟进），同步记录与负责人一并保留；
 *   其它环节（开发中心 → 需求池、需求池 → 评审池）仍会删除对应 PingCode 工作项，
 *   删除失败则中止撤回（保持内外一致），由用户重试或先手动处理 PingCode。
 */
function qly_api_devreqs_withdraw(): void
{
    $user = qly_auth_user();
    if (!qly_has_role($user, [QLY_ROLE_ADMIN])) {
        qly_forbidden('仅管理员可撤回需求');
    }
    $id = qly_input_int('id', 0);
    $row = qly_one('SELECT * FROM `dev_request` WHERE id = :id', [':id' => $id]);
    if (!$row) {
        qly_fail('需求不存在');
    }
    $status = (string) $row['status'];
    // 正向流程退一步；已驳回 → 评审池 = 撤销误驳回（已取消/评审池不在映射内，不可撤回）
    $map = [
        '需求池' => '评审池',
        '开发中心' => '需求池',
        '验收中心' => '开发中心',
        '发布上线' => '验收中心',
        '已驳回' => '评审池',
    ];
    if (!isset($map[$status])) {
        if ($status === '评审池') {
            qly_fail('需求已在评审池，无法再撤回');
        }
        qly_fail('当前状态（' . $status . '）不可撤回');
    }
    $target = $map[$status];
    $name = $user['name'] !== '' ? (string) $user['name'] : (string) $user['account'];
    $now = date('Y-m-d H:i:s');

    // 已同步到 PingCode 时：先删对应工作项（删失败则中止撤回，保持内外一致）
    $pcTaskId = trim((string) ($row['pingcode_task_id'] ?? ''));
    $pcTaskNo = trim((string) ($row['pingcode_task_no'] ?? ''));
    $pingcodeDeleted = false;
    // 发布上线 → 验收中心、验收中心 → 开发中心：撤回只是把进度退回上一环节继续处理，
    // PingCode 上的工作项还要继续跟进，因此保留不删除（同步记录、负责人一并保留）。
    $keepPingcode = in_array($status, ['发布上线', '验收中心'], true);
    if ($pcTaskId !== '' && !$keepPingcode) {
        require_once __DIR__ . '/../inc/pingcode.php';
        if (!qly_pingcode_configured()) {
            qly_fail('该需求已同步到 PingCode，但 PingCode 未配置（缺少 PINGCODE_CLIENT_ID / PINGCODE_CLIENT_SECRET / PINGCODE_PROJECT_ID），无法撤回；请先在 .env 补充配置');
        }
        try {
            qly_pingcode_delete_task($pcTaskId);
            $pingcodeDeleted = true;
        } catch (Throwable $e) {
            qly_fail('撤回中止：删除 PingCode 工作项失败（' . ($pcTaskNo !== '' ? $pcTaskNo . '，' : '') . $e->getMessage() . '）。请先在 PingCode 处理或稍后重试，期间需求状态未变更');
        }
    }

    // 按目标环节回退登记字段，保证状态与字段自洽
    $update = [
        'status' => $target,
        'updated_at' => $now,
    ];
    if ($target === '评审池') {
        // 退回评审池：清除本次评审结果与待定标记，等待重新评审
        $update += [
            'reviewer_id' => null,
            'reviewer_name' => null,
            'review_comment' => null,
            'reviewed_at' => null,
            'review_pending' => 0,
            'pool_at' => null,
        ];
    } elseif ($target === '需求池') {
        // 退回需求池：清除进入开发与上线登记
        $update += [
            'battle_at' => null,
            'released_at' => null,
            'released_by' => null,
        ];
    } elseif ($target === '开发中心') {
        // 退回开发中心：清除开发完成登记与上线登记
        $update += [
            'dev_done_at' => null,
            'released_at' => null,
            'released_by' => null,
        ];
    } else {
        // 退回验收中心：清除上线登记（开发完成登记保留）
        $update += [
            'released_at' => null,
            'released_by' => null,
        ];
    }
    // 撤回后若已不再是「评审通过」状态（退回评审池 / 退回需求池），开发排期一并清空：
    // 从开发中心撤回＝这批活不做了，留着旧日期会让需求带着旧排期直接落进「任务池」，等于没撤回。
    $planDateBefore = (string) ($row['plan_release_date'] ?? '');
    $clearedPlanDate = '';
    if ($planDateBefore !== '' && ($target === '评审池' || $target === '需求池')) {
        $update += [
            'plan_release_date' => null,
            'plan_release_by' => null,
            'plan_release_at' => null,
        ];
        $clearedPlanDate = $planDateBefore;
    }
    // 已删除 PingCode 工作项时，一并清除同步记录与负责人（与「未同步」状态一致）
    if ($pingcodeDeleted) {
        $update += [
            'pingcode_task_id' => null,
            'pingcode_task_no' => null,
            'pingcode_task_url' => null,
            'pingcode_synced_at' => null,
            'assignee_id' => null,
            'assignee_name' => null,
        ];
    }
    qly_update('dev_request', $id, $update);

    // 撤回时清空了排期 → 记一条字段级变更，时间线上能看到「预计上线时间 2026-11-17 → 空」
    if ($clearedPlanDate !== '') {
        qly_devreq_save_change($user, $id, [[
            'field' => 'plan_release_date',
            'label' => '预计上线时间',
            'before' => $clearedPlanDate,
            'after' => '',
        ]]);
    }

    $logContent = '撤回需求：' . $row['title'] . '（' . $status . ' → ' . $target . '，操作人：' . $name . '）';
    // 撤销驳回：本次评审结果已被清除，把原评审人与原因写进日志留痕（时间线可查）
    if ($status === '已驳回') {
        $logContent .= '；撤销驳回，原评审人：' . ((string) ($row['reviewer_name'] ?? '') !== '' ? (string) $row['reviewer_name'] : '未知')
            . '，原驳回原因：' . ($row['review_comment'] !== null && (string) $row['review_comment'] !== '' ? (string) $row['review_comment'] : '未填写');
    }
    if ($clearedPlanDate !== '') {
        $logContent .= '；已清空排期（原预计上线：' . $clearedPlanDate . '）';
    }
    if ($pingcodeDeleted) {
        $logContent .= '；已删除 PingCode 工作项' . ($pcTaskNo !== '' ? '（' . $pcTaskNo . '）' : '');
    } elseif ($pcTaskId !== '') {
        $logContent .= $keepPingcode
            ? '；PingCode 工作项已保留未删除（' . ($pcTaskNo !== '' ? $pcTaskNo : '已同步') . '）'
            : '；PingCode 工作项未删除（已保留同步记录）';
    }
    qly_log($user, '需求撤回', (string) $row['req_no'], $logContent);
    // 通知提交人（进度被退回）
    $submitterIds = array_values(array_filter([(int) $row['submitter_id']]));
    if ($submitterIds) {
        qly_notify($submitterIds, '需求进度已撤回', '需求 ' . $row['req_no'] . ' 的进度已被管理员撤回：' . $status . ' → ' . $target, '/dev/reqs/' . $id, (int) $user['id']);
    }
    // 撤销驳回 → 回到评审池：通知评审委员重新评审
    if ($status === '已驳回') {
        qly_notify(
            qly_notify_user_ids_by_roles([QLY_ROLE_COMMITTEE]),
            '需求已撤销驳回，等待重新评审',
            '【' . ((string) ($row['module_name'] ?? '') !== '' ? (string) $row['module_name'] : '未分类') . '】' . $row['title'] . '（管理员已撤销驳回，已回到评审池）',
            '/dev/reqs/' . $id,
            (int) $user['id']
        );
    } else {
        // 通知开发工程师（退回后重新出现在待处理环节）
        qly_notify(
            qly_notify_user_ids_by_roles([QLY_ROLE_DEV]),
            '需求被撤回到待处理环节',
            '【' . ((string) ($row['module_name'] ?? '') !== '' ? (string) $row['module_name'] : '未分类') . '】' . $row['title'] . '（现处于' . $target . '）',
            '/dev/reqs/' . $id,
            (int) $user['id']
        );
    }
    qly_ok(
        [
            'status' => $target,
            'pingcodeDeleted' => $pingcodeDeleted,
            'pingcodeKept' => $keepPingcode && $pcTaskId !== '',
            'planCleared' => $clearedPlanDate !== '',
        ],
        '已撤回到「' . $target . '」'
        . ($clearedPlanDate !== '' ? '，并清空了排期（原预计上线：' . $clearedPlanDate . '）' : '')
        . ($pingcodeDeleted ? '，并删除了 PingCode 工作项' : '')
        . ($keepPingcode && $pcTaskId !== '' ? '，PingCode 工作项已保留（未删除）' : '')
    );
}

/**
 * PingCode 同步表单选项（开发中心「同步任务」弹窗用；开发工程师/管理员）。
 * 返回：优先级 / 状态 / 项目成员 三组下拉数据；另附未配置时的明确提示。
 */
function qly_api_devreqs_pingcode_options(): void
{
    $user = qly_auth_user();
    if (!qly_has_role($user, [QLY_ROLE_DEV, QLY_ROLE_ADMIN])) {
        qly_forbidden('仅开发工程师或管理员可查看同步选项');
    }
    require_once __DIR__ . '/../inc/pingcode.php';
    if (!qly_pingcode_configured()) {
        qly_fail('PingCode 未配置：请在 .env 中补充 PINGCODE_CLIENT_ID / PINGCODE_CLIENT_SECRET / PINGCODE_PROJECT_ID');
    }
    $projectRef = qly_pingcode_env('PINGCODE_PROJECT_ID');
    try {
        $projectId = qly_pingcode_resolve_project($projectRef);
        if ($projectId === '') {
            qly_fail('未找到 PingCode 项目「' . $projectRef . '」，请检查 PINGCODE_PROJECT_ID 配置');
        }
        $typeId = qly_pingcode_task_type_id($projectId);
        if ($typeId === '') {
            qly_fail('未在 PingCode 项目「' . $projectRef . '」中找到「史诗」类型');
        }
        $opts = qly_pingcode_task_options($projectId, $typeId);
    } catch (Throwable $e) {
        qly_fail('连接 PingCode 失败：' . $e->getMessage());
    }
    qly_ok([
        'projectName' => $projectRef,
        'typeName' => '史诗',
        'priorities' => $opts['priorities'],
        'states' => $opts['states'],
        'members' => $opts['members'],
    ]);
}

/**
 * 搜索 PingCode 标签库（同步弹窗「标签」远程搜索用；开发工程师/管理员）。
 * GET 参数：keyword（必填，空则返回空数组，避免拉全量）
 * 返回：[['id'=>, 'name'=>], ...]
 */
function qly_api_devreqs_pingcode_tags(): void
{
    $user = qly_auth_user();
    if (!qly_has_role($user, [QLY_ROLE_DEV, QLY_ROLE_ADMIN])) {
        qly_forbidden('仅开发工程师或管理员可搜索标签');
    }
    require_once __DIR__ . '/../inc/pingcode.php';
    if (!qly_pingcode_configured()) {
        qly_fail('PingCode 未配置：请在 .env 中补充 PINGCODE_CLIENT_ID / PINGCODE_CLIENT_SECRET / PINGCODE_PROJECT_ID');
    }
    $keyword = (string) ($_GET['keyword'] ?? $_GET['name'] ?? '');
    $projectRef = qly_pingcode_env('PINGCODE_PROJECT_ID');
    try {
        $projectId = qly_pingcode_resolve_project($projectRef);
        if ($projectId === '') {
            qly_fail('未找到 PingCode 项目「' . $projectRef . '」，请检查 PINGCODE_PROJECT_ID 配置');
        }
        $tags = qly_pingcode_search_tags($keyword, $projectId);
    } catch (Throwable $e) {
        qly_fail('搜索 PingCode 标签失败：' . $e->getMessage());
    }
    qly_ok($tags);
}

/**
 * 开发分支选项（列表筛选下拉）：取库里已有的分支去重，附带需求条数。
 * 分支不是 PingCode 的字段（Open API 只有 tags / properties，没有分支），
 * 由平台自己维护在 dev_request.branch 上，所以选项从本库里取。
 */
function qly_api_devreqs_branches(): void
{
    qly_auth_user();
    $rows = qly_all(
        'SELECT i.branch AS branch, COUNT(*) AS cnt FROM `dev_request` i'
        . " WHERE i.branch IS NOT NULL AND i.branch <> '' GROUP BY i.branch ORDER BY i.branch ASC LIMIT 300"
    );
    $out = [];
    foreach ($rows as $r) {
        $out[] = ['name' => (string) $r['branch'], 'count' => (int) $r['cnt']];
    }
    qly_ok($out);
}

/**
 * 设置开发分支（开发中心列表行内编辑；开发工程师 / 管理员）。
 * PingCode Open API 没有分支字段、也没有 Git/代码端点，分支无法「直接读取」，
 * 因此由平台维护：写 dev_request.branch，并在已同步时 best-effort 挂同名标签
 * （沿用历史约定：分支写在 PingCode 工作项的标签上）。
 */
function qly_api_devreqs_branch(): void
{
    $user = qly_auth_user();
    if (!qly_can_develop_req($user)) {
        qly_forbidden('仅开发工程师或管理员可维护开发分支');
    }
    $id = qly_input_int('id', 0);
    $branch = trim((string) qly_input('branch', ''));
    if (mb_strlen($branch) > 100) {
        qly_fail('开发分支最多 100 个字');
    }
    $row = qly_one('SELECT * FROM `dev_request` WHERE id = :id', [':id' => $id]);
    if (!$row) {
        qly_fail('需求不存在');
    }
    $before = trim((string) ($row['branch'] ?? ''));
    if ($before === $branch) {
        qly_ok(['branch' => $branch], '开发分支未变化');
    }
    $now = date('Y-m-d H:i:s');
    qly_update('dev_request', $id, [
        'branch' => $branch !== '' ? $branch : null,
        'updated_at' => $now,
    ]);
    qly_devreq_save_change($user, $id, [[
        'field' => 'branch',
        'label' => '开发分支',
        'before' => $before,
        'after' => $branch,
    ]]);
    qly_log(
        $user,
        '需求开发',
        (string) $row['req_no'],
        '更新开发分支：' . $row['title'] . '（' . ($before !== '' ? $before : '空') . ' → ' . ($branch !== '' ? $branch : '空') . '）'
    );
    // 已同步到 PingCode 的需求：把分支挂成标签，保持两边一致（失败不影响保存）
    $tagError = '';
    $taskId = (string) ($row['pingcode_task_id'] ?? '');
    if ($branch !== '' && $taskId !== '') {
        require_once __DIR__ . '/../inc/pingcode.php';
        if (qly_pingcode_configured()) {
            try {
                $projectId = qly_pingcode_resolve_project(qly_pingcode_env('PINGCODE_PROJECT_ID'));
                if ($projectId !== '') {
                    // 工作项上已有同名标签就不再重复挂（重复挂会报错，也没有意义）
                    [, $wiJson] = qly_pingcode_http('GET', '/v1/project/work_items/' . $taskId, null, qly_pingcode_token());
                    $wi = is_array($wiJson) ? ($wiJson['data'] ?? $wiJson) : [];
                    $hasTag = false;
                    foreach (($wi['tags'] ?? []) as $t) {
                        $tagName = is_array($t) ? (string) ($t['name'] ?? '') : (string) $t;
                        if ($tagName === $branch) {
                            $hasTag = true;
                            break;
                        }
                    }
                    if (!$hasTag) {
                        $tagId = qly_pingcode_ensure_tag($branch, $projectId);
                        if ($tagId !== '') {
                            qly_pingcode_attach_tag($taskId, $tagId);
                        }
                    }
                }
            } catch (Throwable $e) {
                $tagError = $e->getMessage();
            }
        }
    }
    $msg = '开发分支已保存';
    if ($tagError !== '') {
        $msg .= '（PingCode 标签未同步：' . $tagError . '）';
    }
    qly_ok(['branch' => $branch], $msg);
}

/**
 * 指定负责人（开发中心列表行内编辑；产品经理 / 管理员）。
 * 负责人取 PingCode 项目成员：assignee_id 存成员 ID、assignee_name 存成员姓名，
 * 与「负责人」筛选、开发中心「我的任务」（按姓名匹配当前登录人）口径一致；memberId 传空 = 清除负责人。
 * 已同步到 PingCode 的需求只改平台记录，工作项上的负责人不会跟着变（Open API 未封装更新接口）。
 */
function qly_api_devreqs_assignee(): void
{
    $user = qly_auth_user();
    if (!qly_can_schedule_req($user)) {
        qly_forbidden('仅产品经理或管理员可指定负责人');
    }
    $id = qly_input_int('id', 0);
    $memberId = trim((string) qly_input('memberId', ''));
    $memberName = trim((string) qly_input('memberName', ''));
    // 负责人必填（2026-11 用户拍板）：清空会让任务从「我的任务」口径里消失，无人认领；
    // 需求所属的需求（已认领的）必须始终有人负责，换人只能「改为另一个人」。
    if ($memberName === '') {
        qly_fail('负责人不能为空，请选择一个负责人（换人请直接选择新人，不允许清空）');
    }
    if (mb_strlen($memberName) > 60) {
        qly_fail('负责人姓名过长');
    }
    $row = qly_one('SELECT * FROM `dev_request` WHERE id = :id', [':id' => $id]);
    if (!$row) {
        qly_fail('需求不存在');
    }
    $beforeName = trim((string) ($row['assignee_name'] ?? ''));
    $beforeId = trim((string) ($row['assignee_id'] ?? ''));
    if ($beforeName === $memberName && $beforeId === $memberId) {
        qly_ok(['assigneeId' => $memberId, 'assigneeName' => $memberName], '负责人未变化');
    }
    $now = date('Y-m-d H:i:s');
    qly_update('dev_request', $id, [
        'assignee_id' => $memberId !== '' ? $memberId : null,
        'assignee_name' => $memberName !== '' ? $memberName : null,
        'updated_at' => $now,
    ]);
    qly_devreq_save_change($user, $id, [[
        'field' => 'assignee',
        'label' => '负责人',
        'before' => $beforeName,
        'after' => $memberName,
    ]]);
    qly_log(
        $user,
        '需求开发',
        (string) $row['req_no'],
        '更新负责人：' . $row['title'] . '（' . ($beforeName !== '' ? $beforeName : '空') . ' → ' . ($memberName !== '' ? $memberName : '空') . '）'
    );
    $synced = trim((string) ($row['pingcode_task_id'] ?? '')) !== '';
    $msg = '负责人已改为 ' . $memberName;
    if ($synced) {
        $msg .= '（已同步 PingCode 的需求，此处只改平台记录）';
    }
    qly_ok([
        'assigneeId' => $memberId,
        'assigneeName' => $memberName,
        'pingcodeSynced' => $synced,
    ], $msg);
}

/**
 * 同步任务到 PingCode（开发中心操作；开发工程师/管理员，支持批量）。
 * 在 PingCode「快工单」项目创建「史诗」类型工作项。支持弹窗传入的关键字段：
 * - 单条：fields.title / fields.description（可改），其余同批量
 * - 批量/单条公共：fields.priorityId / assigneeId / stateId / startAt / dueAt / tags[]
 * 标题缺省取值需求标题；描述缺省用「需求描述 + 来源信息（编号/模块）」。
 * 成功后记录任务 ID/编号/链接，重复同步自动跳过（已同步的需求不重复创建）。
 * 字段契约（实测 2026-10-13）：priority_id/assignee_id/state_id 直传；start_at/end_at 传 Unix 秒时间戳；
 *   标签需先 ensure_tag 再 attach_tag。
 */
function qly_api_devreqs_sync_task(): void
{
    $user = qly_auth_user();
    if (!qly_has_role($user, [QLY_ROLE_DEV, QLY_ROLE_ADMIN])) {
        qly_forbidden('仅开发工程师或管理员可同步任务');
    }
    require_once __DIR__ . '/../inc/pingcode.php';

    if (!qly_pingcode_configured()) {
        qly_fail('PingCode 未配置：请在 .env 中补充 PINGCODE_CLIENT_ID / PINGCODE_CLIENT_SECRET / PINGCODE_PROJECT_ID');
    }
    $ids = qly_input('ids');
    if (is_array($ids) && $ids) {
        $targets = array_values(array_unique(array_map('intval', $ids)));
    } else {
        $one = qly_input_int('id', 0);
        $targets = $one > 0 ? [$one] : [];
    }
    if (!$targets) {
        qly_fail('请选择要同步的需求');
    }
    // 弹窗字段（可选）
    $fields = qly_input('fields', []);
    if (!is_array($fields)) {
        $fields = [];
    }
    $fTitle = trim((string) ($fields['title'] ?? ''));
    $fDesc = (string) ($fields['description'] ?? '');
    $fPriorityId = trim((string) ($fields['priorityId'] ?? ''));
    $fAssigneeId = trim((string) ($fields['assigneeId'] ?? ''));
    $fStateId = trim((string) ($fields['stateId'] ?? ''));
    $fStart = trim((string) ($fields['startAt'] ?? ''));
    $fDue = trim((string) ($fields['dueAt'] ?? ''));
    $fTags = is_array($fields['tags'] ?? null) ? array_values(array_filter(array_map(static function ($t) {
        return trim((string) $t);
    }, $fields['tags']), static function ($t) {
        return $t !== '';
    })) : [];
    // 开发分支（平台自维护字段）：同步时一并落库；填了会作为标签挂到工作项
    $fBranch = trim((string) ($fields['branch'] ?? ''));
    // 弹窗里是否改过分支：改过则以本次填写的值为准反写需求（留空 = 清除）
    $fBranchTouched = !empty($fields['branchTouched']);
    $startTs = $fStart !== '' ? (int) strtotime($fStart . ' 00:00:00') : 0;
    $dueTs = $fDue !== '' ? (int) strtotime($fDue . ' 23:59:59') : 0;

    // 项目引用：支持填项目 ID 或项目名称（如「快工单」），自动解析为 ID
    $projectRef = qly_pingcode_env('PINGCODE_PROJECT_ID');
    try {
        $projectId = qly_pingcode_resolve_project($projectRef);
        if ($projectId === '') {
            qly_fail('未找到 PingCode 项目「' . $projectRef . '」，请检查 PINGCODE_PROJECT_ID 配置（可填项目 ID 或项目名称）');
        }
        $typeId = qly_pingcode_task_type_id($projectId);
    } catch (Throwable $e) {
        qly_fail('连接 PingCode 失败：' . $e->getMessage());
    }
    if ($typeId === '') {
        qly_fail('未在 PingCode 项目「' . $projectRef . '」中找到「史诗」类型，请检查项目的工作项类型配置');
    }
    // 负责人姓名（弹窗选的是 PingCode 成员 id）：同步时一并落库，便于列表展示
    $fAssigneeName = '';
    if ($fAssigneeId !== '') {
        try {
            $opts = qly_pingcode_task_options($projectId, $typeId);
            foreach (($opts['members'] ?? []) as $m) {
                if ((string) ($m['id'] ?? '') === $fAssigneeId) {
                    $fAssigneeName = (string) ($m['name'] ?? '');
                    break;
                }
            }
        } catch (Throwable $e) {
            $fAssigneeName = '';
        }
    }
    $single = count($targets) === 1;
    $now = date('Y-m-d H:i:s');
    $okCount = 0;
    $skipCount = 0;
    $errors = [];
    foreach ($targets as $tid) {
        if ($tid <= 0) {
            $skipCount++;
            continue;
        }
        $row = qly_one(qly_devreq_base_select() . qly_devreq_base_from() . ' WHERE i.id = :id', [':id' => $tid]);
        if (!$row || (string) $row['status'] !== '开发中心') {
            $skipCount++;
            continue;
        }
        // 开发完成（进入验收中心）后不能再同步：工作项应反映开发中的任务
        if ((string) ($row['dev_done_at'] ?? '') !== '') {
            $skipCount++;
            continue;
        }
        if ((string) ($row['pingcode_task_id'] ?? '') !== '') {
            // 已同步过：不重复创建
            $skipCount++;
            continue;
        }
        // 改前的开发分支（用于写字段级变更记录）
        $beforeBranch = trim((string) ($row['branch'] ?? ''));
        // 标题：单条且弹窗填写时用弹窗值，否则用需求标题
        $title = ($single && $fTitle !== '') ? $fTitle : (string) $row['title'];
        // 描述：单条且弹窗填写时用弹窗值，否则用「需求描述 + 来源信息」
        if ($single && $fDesc !== '') {
            $desc = $fDesc;
        } else {
            $lines = [(string) $row['description']];
            $lines[] = '';
            $lines[] = '—— 由软件开发管理平台同步 ——';
            $lines[] = '需求编号：' . (string) $row['req_no'];
            if ((string) ($row['module_name'] ?? '') !== '') {
                $lines[] = '所属模块：' . (string) $row['module_name'];
            }
            $lines[] = '提交人：' . (string) ($row['submitter_name'] ?? '');
            $lines[] = '提交部门：' . ((string) ($row['department_name'] ?? '') !== '' ? (string) $row['department_name'] : '未分配部门');
            $lines[] = '联系电话：' . ((string) ($row['submitter_phone'] ?? '') !== '' ? (string) $row['submitter_phone'] : '未填写');
            $desc = implode("\n", $lines);
        }
        $extra = [
            'assignee_id' => $fAssigneeId,
            'state_id' => $fStateId,
            'start_at' => $startTs,
            'end_at' => $dueTs,
        ];
        try {
            [$taskId, $taskNo, $taskUrl] = qly_pingcode_create_task($title, $desc, $projectId, $typeId, $fPriorityId, $extra);
            // 标签：逐个建/挂（失败不阻塞主体，记入错误提示）
            // 开发分支按历史约定也写在 PingCode 标签上，去重后一并挂
            $rowTags = $fTags;
            if ($fBranch !== '' && !in_array($fBranch, $rowTags, true)) {
                $rowTags[] = $fBranch;
            }
            foreach ($rowTags as $tagName) {
                try {
                    $tagId = qly_pingcode_ensure_tag($tagName, $projectId);
                    if ($tagId !== '') {
                        qly_pingcode_attach_tag($taskId, $tagId);
                    }
                } catch (Throwable $te) {
                    $errors[] = (string) $row['req_no'] . ' 标签「' . $tagName . '」：' . $te->getMessage();
                }
            }
        } catch (Throwable $e) {
            $errors[] = (string) $row['req_no'] . '：' . $e->getMessage();
            $skipCount++;
            continue;
        }
        $syncUpdate = [
            'pingcode_task_id' => $taskId,
            'pingcode_task_no' => $taskNo !== '' ? $taskNo : null,
            'pingcode_task_url' => $taskUrl !== '' ? $taskUrl : null,
            'pingcode_synced_at' => $now,
            'assignee_id' => $fAssigneeId !== '' ? $fAssigneeId : null,
            'assignee_name' => $fAssigneeName !== '' ? $fAssigneeName : null,
            'updated_at' => $now,
        ];
        // 分支写回规则（以本次同步填写的为准）：
        //   弹窗里改过 → 直接以填写的值覆盖需求（留空 = 清除分支）
        //   没改过   → 只在填了值且与库里不同时写入，避免批量同步把各需求已维护的分支覆盖成空
        $branchChanged = false;
        if ($fBranchTouched ? ($beforeBranch !== $fBranch) : ($fBranch !== '' && $beforeBranch !== $fBranch)) {
            $syncUpdate['branch'] = $fBranch !== '' ? $fBranch : null;
            $branchChanged = true;
        }
        qly_update('dev_request', $tid, $syncUpdate);
        if ($branchChanged) {
            qly_devreq_save_change($user, $tid, [[
                'field' => 'branch',
                'label' => '开发分支',
                'before' => $beforeBranch,
                'after' => $fBranch,
            ]]);
        }
        $branchLog = '';
        if ($branchChanged) {
            $branchLog = '，开发分支：' . ($beforeBranch !== '' ? $beforeBranch : '空') . ' → ' . ($fBranch !== '' ? $fBranch : '空');
        } elseif ($fBranch !== '') {
            $branchLog = '，开发分支：' . $fBranch;
        }
        qly_log($user, '需求开发', (string) $row['req_no'], '同步到 PingCode：' . $title . ($taskNo !== '' ? '（' . $taskNo . '）' : '') . $branchLog);
        $okCount++;
    }
    if ($okCount === 0) {
        if ($errors) {
            qly_fail('同步失败：' . implode('；', array_slice($errors, 0, 3)));
        }
        qly_fail('没有可同步的需求（需处于开发中心且尚未同步）');
    }
    $msg = '已同步 ' . $okCount . ' 条到 PingCode' . ($skipCount > 0 ? '，另有 ' . $skipCount . ' 条已跳过（状态不符/已同步）' : '');
    if ($errors) {
        $msg .= '；部分标签未生效：' . implode('；', array_slice($errors, 0, 2));
    }
    qly_ok(['affected' => $okCount, 'skipped' => $skipCount], $msg);
}
