<?php
/**
 * 通用函数：设置项、转义、跳转、flash、CSRF、次数变动、随机码
 */
require_once __DIR__ . '/config.php';
require_once __DIR__ . '/db.php';

/* ---------- 设置项（全量缓存） ---------- */
function settings_all(bool $reload = false): array
{
    static $all = null;
    if ($all === null || $reload) {
        $all = [];
        try {
            foreach (db()->query('SELECT k, v FROM settings') as $row) {
                $all[$row['k']] = $row['v'];
            }
        } catch (Throwable $e) {
            $all = [];
        }
    }
    return $all;
}

function setting(string $key, string $default = ''): string
{
    $all = settings_all();
    if (array_key_exists($key, $all) && $all[$key] !== null) {
        return (string)$all[$key];
    }
    return $default;
}

function setting_int(string $key, int $default = 0): int
{
    $v = setting($key, (string)$default);
    return is_numeric($v) ? (int)$v : $default;
}

function setting_save(string $key, string $value): void
{
    db()->prepare('INSERT INTO settings (k, v) VALUES (?, ?) ON DUPLICATE KEY UPDATE v = VALUES(v)')
        ->execute([$key, $value]);
    settings_all(true);
}

function settings_save_many(array $kv): void
{
    $st = db()->prepare('INSERT INTO settings (k, v) VALUES (?, ?) ON DUPLICATE KEY UPDATE v = VALUES(v)');
    foreach ($kv as $k => $v) {
        $st->execute([$k, (string)$v]);
    }
    settings_all(true);
}

/* ---------- 网站图标 ----------
 * 后台可上传替换，也存在 setting 里手填路径/外链。
 * 返回带 mtime 版本号的地址，换图标后能立刻破掉浏览器缓存。
 */
function site_favicon_url(): string
{
    $p = trim((string)setting('site_favicon', ''));
    if ($p === '') {
        $p = '/assets/images/logo-ico.png';
    }
    // 外链原样返回
    if (preg_match('~^(https?:)?//~i', $p) || stripos($p, 'data:') === 0) {
        return $p;
    }
    // 站内相对路径，存在就加版本号
    if ($p[0] === '/') {
        $abs = dirname(__DIR__) . $p;
        if (is_file($abs)) {
            return $p . '?v=' . filemtime($abs);
        }
    }
    return $p;
}

/* ---------- 网站图标上传 ---------- */
function favicon_upload(array $file): string
{
    $err = (int)($file['error'] ?? UPLOAD_ERR_NO_FILE);
    if ($err === UPLOAD_ERR_NO_FILE) {
        throw new RuntimeException('没有选择文件');
    }
    if ($err !== UPLOAD_ERR_OK) {
        $map = [
            UPLOAD_ERR_INI_SIZE   => '文件超过服务器限制',
            UPLOAD_ERR_FORM_SIZE  => '文件太大',
            UPLOAD_ERR_PARTIAL    => '上传中断，请重试',
            UPLOAD_ERR_NO_TMP_DIR => '服务器缺少临时目录',
            UPLOAD_ERR_CANT_WRITE => '服务器写入失败',
            UPLOAD_ERR_EXTENSION  => '被 PHP 扩展拦截',
        ];
        throw new RuntimeException($map[$err] ?? ('上传失败（错误码 ' . $err . '）'));
    }
    if ((int)$file['size'] > 512 * 1024) {
        throw new RuntimeException('图标不能超过 512KB');
    }

    $ext = strtolower(pathinfo((string)$file['name'], PATHINFO_EXTENSION));
    $typeMap = [
        'png'  => IMAGETYPE_PNG,
        'jpg'  => IMAGETYPE_JPEG,
        'jpeg' => IMAGETYPE_JPEG,
        'gif'  => IMAGETYPE_GIF,
        'webp' => IMAGETYPE_WEBP,
        'ico'  => defined('IMAGETYPE_ICO') ? IMAGETYPE_ICO : 17,
    ];
    if (!isset($typeMap[$ext])) {
        throw new RuntimeException('只支持 png / jpg / gif / webp / ico');
    }
    // ico 在部分 PHP 版本的 getimagesize 支持不好，只校验扩展名
    if ($ext !== 'ico') {
        $info = @getimagesize((string)$file['tmp_name']);
        if (!$info || (int)$info[2] !== $typeMap[$ext]) {
            throw new RuntimeException('文件内容不是有效的 ' . $ext . ' 图片');
        }
    }

    $dir = dirname(__DIR__) . '/assets/images';
    if (!is_dir($dir)) {
        throw new RuntimeException('缺少 assets/images 目录');
    }
    $target = $dir . '/site-favicon.' . $ext;
    foreach (glob($dir . '/site-favicon.*') ?: [] as $old) {
        if ($old !== $target) {
            @unlink($old);   // 换格式时清掉旧文件，避免目录里堆垃圾
        }
    }
    if (!@move_uploaded_file((string)$file['tmp_name'], $target)) {
        throw new RuntimeException('写入失败，请检查 assets/images 目录权限');
    }
    @chmod($target, 0644);
    return '/assets/images/site-favicon.' . $ext;
}

/* ---------- 充值套餐 ----------
 * 后台一个编辑框，每行一条，例如：
 *   [5-2000-适合 1-2 门课程]
 *   [10-5000-适合 3-5 门课程\n适合备考周期较长的同学]
 * 含义：5 元 2000 次，第三段是简介（可省略）。
 * 方括号可省略；前两个分隔符支持 - , ， : ：；简介里的 \n 会转成换行。
 */
function recharge_plans(): array
{
    $raw = (string)setting('recharge_plans', '');
    if (trim($raw) === '') {
        return [];
    }
    $out = [];
    foreach (preg_split('/\R/u', $raw) as $line) {
        $line = trim($line);
        // 剥首尾方括号。这里不能用 trim($line, "[]【】")——trim 按字节匹配字符集，
        // 「餐」这类汉字的末字节（E9 A4 90）会撞上「【」的尾字节 90，把中文啃掉一截。
        $line = preg_replace('/^[\[【]\s*/u', '', $line);
        $line = preg_replace('/\s*[\]】]$/u', '', $line);
        $line = trim($line);
        if ($line === '') {
            continue;
        }
        // 第三段起全部算简介，所以简介里可以带 - 号（例如「适合 1-2 门课程」）
        if (!preg_match('/^([0-9]+(?:\.[0-9]+)?)\s*[-,，:：]\s*([0-9]+)\s*(?:[-,，:：]\s*(.*))?$/us', $line, $m)) {
            continue;   // 格式不对的行直接忽略，不影响其它套餐
        }
        $price = (float)$m[1];
        $times = (int)$m[2];
        $desc  = isset($m[3]) ? trim($m[3]) : '';
        // 一行只能写一个套餐，没法用真回车断行，所以字面 \n 当作换行
        $desc  = str_replace('\n', "\n", $desc);
        if ($price <= 0 || $times <= 0) {
            continue;
        }
        $out[] = [
            'price' => $price,
            'times' => $times,
            'unit'  => $price / $times,   // 每次单价，用于展示性价比
            'desc'  => $desc,             // 套餐简介，可空
        ];
    }
    return $out;
}

/* ---------- 批量操作 ----------
 * 从 POST 取选中的 id 列表，兼容 ids[] 与 ids_json（JS 侧写的 JSON 字符串），
 * 去重 + 过滤成正整数，非法值直接丢掉。
 */
function post_ids(): array
{
    $raw = $_POST['ids'] ?? [];
    if (!is_array($raw)) {
        $raw = ($raw === '' || $raw === null) ? [] : [$raw];
    }
    $json = post_str('ids_json');
    if ($json !== '') {
        $dec = json_decode($json, true);
        if (is_array($dec)) {
            $raw = array_merge($raw, $dec);
        }
    }
    $out = [];
    foreach ($raw as $v) {
        $n = (int)$v;
        if ($n > 0) {
            $out[$n] = true;   // 用键去重
        }
    }
    return array_keys($out);
}

/* 占位符串：post_ids() 得到 3 个 id → "?,?,?"，配合 PDO 预处理使用 */

/* ---------- 分页每页条数 ----------
 * 允许的条数写死白名单，避免 ?per_page=999999 拖垮数据库。
 * 选择结果记进 cookie（一年），下次进列表页自动沿用。
 */
function per_page_allow(): array
{
    return [10, 20, 50, 100];
}

function per_page(int $default = 20): int
{
    $allow = per_page_allow();
    if (isset($_GET['per_page'])) {
        $v = (int)$_GET['per_page'];
        if (in_array($v, $allow, true)) {
            if (!headers_sent()) {
                setcookie('tiku_per_page', (string)$v, [
                    'expires'  => time() + 86400 * 365,
                    'path'     => '/',
                    'httponly' => false,
                    'samesite' => 'Lax',
                ]);
            }
            return $v;
        }
    }
    if (isset($_COOKIE['tiku_per_page'])) {
        $c = (int)$_COOKIE['tiku_per_page'];
        if (in_array($c, $allow, true)) {
            return $c;
        }
    }
    return $default;
}

/* 渲染「每页 N 条」下拉。切换交给 app.js 的 [data-perpage] 处理，
   这样不用每页自己拼筛选参数。 */
function per_page_select(int $current): string
{
    $html = '<div class="per-page"><select class="form-select form-select-sm" data-perpage aria-label="每页显示条数">';
    foreach (per_page_allow() as $n) {
        $html .= '<option value="' . $n . '"' . ($n === $current ? ' selected' : '') . '>' . $n . ' 条/页</option>';
    }
    return $html . '</select></div>';
}

function id_placeholders(int $n): string
{
    return implode(',', array_fill(0, max(1, $n), '?'));
}

/* ---------- 输出 ---------- */
function e($s): string
{
    return htmlspecialchars((string)$s, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

function redirect(string $to): void
{
    header('Location: ' . $to);
    exit;
}

function json_out($data, int $code = 200): void
{
    http_response_code($code);
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode($data, JSON_UNESCAPED_UNICODE);
    exit;
}

function fmt_dt(?string $dt): string
{
    if (!$dt) {
        return '—';
    }
    $ts = strtotime($dt);
    return $ts ? date('Y-m-d H:i', $ts) : '—';
}

function is_post(): bool
{
    return strtoupper($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST';
}

function post_str(string $key, string $default = ''): string
{
    $v = $_POST[$key] ?? $default;
    return is_string($v) ? trim($v) : $default;
}

/* ---------- Flash 提示 ---------- */
function flash_set(string $msg, string $type = 'ok'): void
{
    $_SESSION['_flash'] = ['m' => $msg, 't' => $type];
}

function flash_get(): ?array
{
    if (empty($_SESSION['_flash'])) {
        return null;
    }
    $f = $_SESSION['_flash'];
    unset($_SESSION['_flash']);
    return $f;
}

/* ---------- CSRF ---------- */
function csrf_token(): string
{
    if (empty($_SESSION['_csrf'])) {
        $_SESSION['_csrf'] = bin2hex(random_bytes(16));
    }
    return $_SESSION['_csrf'];
}

function csrf_field(): string
{
    return '<input type="hidden" name="_csrf" value="' . e(csrf_token()) . '">';
}

function csrf_verify(): void
{
    $t = $_POST['_csrf'] ?? ($_SERVER['HTTP_X_CSRF_TOKEN'] ?? '');
    if (!is_string($t) || !hash_equals(csrf_token(), $t)) {
        http_response_code(419);
        exit('会话已过期，请刷新页面后重试。');
    }
}

/* ---------- 随机码 ---------- */
function gen_code(string $prefix = '', int $len = 12): string
{
    $chars = 'ABCDEFGHJKLMNPQRSTUVWXYZ23456789'; // 去掉 I O 0 1 等易混字符
    $max   = strlen($chars) - 1;
    $s     = '';
    for ($i = 0; $i < $len; $i++) {
        $s .= $chars[random_int(0, $max)];
    }
    return $prefix . $s;
}

/* ---------- 次数变动（事务 + 流水） ---------- */
/**
 * 生成可直接粘贴进 OCS（答题脚本）的题库配置。
 * 返回 JSON 数组字符串：OCS 的「题库设置 → 添加题库」支持粘贴数组批量导入。
 * handler 的契约与言溪等题库一致：[答案, 修正题干|undefined, {tags}]，未收录返回 ['']。
 */
function ocs_bank_config(string $plainKey, string $endpoint): string
{
    // OCS 的 handler 契约是 [题目, 答案]（第一个位置是题目，不是答案！），
    // 题目传 undefined 则 OCS 自动使用当前搜索的题目；未收录返回 [提示语, undefined]。
    // 多选答案 OCS 要求用 # 分隔，本接口给的是中文分号，这里转掉。
    $handler = "return (res) => {"
        . "if (typeof res === 'string') { try { res = JSON.parse(res); } catch (e) { return undefined; } }"
        . "if (!res) { return undefined; }"
        . "if (res.code !== 1 || !res.a) { return res.msg ? [res.msg, undefined] : undefined; }"
        // 第三个参数是元信息：ai=true 时 OCS 会在答案前打 [AI] 标签（表示 AI 作答，非题库匹配）
        . "return [undefined, String(res.a).replace(/[；;]/g, '#'), { ai: res.source === 'ai' }];"
        . "}";

    $cfg = [[
        'name'        => (setting('site_name', APP_NAME) ?: APP_NAME) . '（本站）',
        'homepage'    => (is_https() ? 'https' : 'http') . '://' . ($_SERVER['HTTP_HOST'] ?? 'localhost') . '/',
        'url'         => $endpoint,
        'method'      => 'post',
        'type'        => 'GM_xmlhttpRequest',
        'contentType' => 'json',
        'headers'     => [
            'Content-Type' => 'application/json',
        ],
        'data'        => [
            // 密钥放请求体里传：OCS 的 GM_xmlhttpRequest 有时会丢掉自定义请求头，导致 401
            'token'   => $plainKey,
            'title'   => '${title}',
            'options' => '${options}',
            'type'    => '${type}',
            // 截图搜题：OCS 用 handler 把当前题目的图片数组塞进来
            'images'  => ['handler' => 'return (env) => env.images'],
        ],
        'handler'     => $handler,
    ]];

    return json_encode($cfg, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT);
}

/* ---------- 搜题记录 ----------
 * kind: bank = 普通题库命中（含精确/相似），ai = AI 作答
 * 每个账号每种类型各保留 N 条（默认 300，后台可配），超出按时间删最旧。
 */
function search_log_keep(): int
{
    return max(10, setting_int('search_log_keep', 300));
}

function search_log_add(int $userId, string $kind, array $row): void
{
    $pdo = db();
    $pdo->prepare('INSERT INTO search_logs
        (user_id, kind, hit_level, title, answer, options, qtype, tokens_in, tokens_out, cost, model, created_at)
        VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, NOW())')
        ->execute([
            $userId,
            $kind === 'ai' ? 'ai' : 'bank',
            mb_substr((string)($row['hit_level'] ?? ''), 0, 12),
            mb_substr((string)($row['title'] ?? ''), 0, 500),
            (string)($row['answer'] ?? ''),
            (string)($row['options'] ?? ''),
            mb_substr((string)($row['qtype'] ?? ''), 0, 12),
            max(0, (int)($row['tokens_in'] ?? 0)),
            max(0, (int)($row['tokens_out'] ?? 0)),
            (int)($row['cost'] ?? 0),
            mb_substr((string)($row['model'] ?? ''), 0, 80),
        ]);

    search_log_trim($userId, $kind === 'ai' ? 'ai' : 'bank');
}

/** 把某个账号某类记录裁到保留条数 */
function search_log_trim(int $userId, string $kind): void
{
    $keep = search_log_keep();
    $pdo  = db();
    $st   = $pdo->prepare('SELECT id FROM search_logs WHERE user_id = ? AND kind = ? ORDER BY id DESC LIMIT 2000 OFFSET ?');
    $st->execute([$userId, $kind, $keep]);
    $ids = $st->fetchAll(PDO::FETCH_COLUMN);
    if (!$ids) {
        return;
    }
    $pdo->exec('DELETE FROM search_logs WHERE id IN (' . implode(',', array_map('intval', $ids)) . ')');
}

/** 按类目统计条数 */
function search_log_count(int $userId, string $kind): int
{
    $st = db()->prepare('SELECT COUNT(*) FROM search_logs WHERE user_id = ? AND kind = ?');
    $st->execute([$userId, $kind]);
    return (int)$st->fetchColumn();
}

function credit_change(int $userId, int $delta, string $type, string $ref = '', string $remark = ''): int
{
    $pdo = db();
    $pdo->beginTransaction();
    try {
        $st = $pdo->prepare('SELECT credits FROM users WHERE id = ? FOR UPDATE');
        $st->execute([$userId]);
        $cur = $st->fetchColumn();
        if ($cur === false) {
            throw new RuntimeException('用户不存在');
        }
        $new = (int)$cur + $delta;
        if ($new < 0) {
            throw new RuntimeException('剩余次数不足');
        }
        $pdo->prepare('UPDATE users SET credits = ?, credits_total = credits_total + ? WHERE id = ?')
            ->execute([$new, $delta > 0 ? $delta : 0, $userId]);
        $pdo->prepare('INSERT INTO credit_logs (user_id, delta, balance, type, ref, remark, created_at) VALUES (?, ?, ?, ?, ?, ?, NOW())')
            ->execute([$userId, $delta, $new, $type, $ref, $remark]);
        $pdo->commit();
        return $new;
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $e;
    }
}

/* ---------- AI 供应商：取当前生效的那一条 ----------
 * 规则：status=1 且 is_default=1 优先；没有默认时退回第一条启用的；
 * 一条都没有则返回 null（调用方据此判定「AI 未配置」）。
 */
function ai_active_provider(): ?array
{
    static $cache = false;
    if ($cache !== false) {
        return $cache;
    }
    try {
        $pdo = db();
        $row = $pdo->query('SELECT * FROM ai_providers WHERE status = 1
                            ORDER BY is_default DESC, sort_order ASC, id ASC LIMIT 1')->fetch();
        $cache = $row ?: null;
    } catch (Throwable $e) {
        $cache = null;
    }
    return $cache;
}

/** 供应商的系统提示词，留空时给内置默认（要求模型只输出答案本身） */
function ai_default_prompt(): string
{
    return "你是答题助手。根据题干和选项判断正确答案，严格遵守：\n"
        . "1. 题目带选项时，只输出正确选项的内容原文，不带 A/B/C/D 字母前缀\n"
        . "   例：选项「A. 北京」→ 输出「北京」；选项「B. 100」→ 输出「100」\n"
        . "2. 多个正确选项用 # 连接，按选项顺序，例如 北京#上海\n"
        . "3. 判断题输出「对」或「错」\n"
        . "4. 填空题只输出答案内容本身\n"
        . "5. 不要输出任何解释、标点或多余文字";
}


/* ==================== 邮箱注册 ==================== */

/** 默认允许的邮箱后缀（后台未配置时使用） */
function default_email_suffixes(): string
{
    return 'qq.com, 163.com, 126.com, yeah.net, gmail.com, outlook.com, hotmail.com, icloud.com, 139.com, 189.cn, sina.com, aliyun.com';
}

/** 是否开启邮箱注册；关闭时退回邀请码注册，账号仍是邮箱 */
function email_reg_enabled(): bool
{
    return setting('email_reg_enabled', '1') === '1';
}

/** 后台配置的允许邮箱后缀，空数组表示不限 */
function allowed_email_suffixes(): array
{
    $raw = trim((string)setting('email_suffixes', default_email_suffixes()));
    if ($raw === '') {
        return [];
    }
    $out = [];
    foreach (preg_split('/[\s,，;；]+/u', $raw) as $s) {
        $s = strtolower(ltrim(trim($s), '@.'));
        if ($s !== '') {
            $out[$s] = true;
        }
    }
    return array_keys($out);
}

/** 邮箱后缀是否在白名单内（支持子域：mail.qq.com 命中 qq.com） */
function email_suffix_ok(string $email): bool
{
    $list = allowed_email_suffixes();
    if (!$list) {
        return true;
    }
    $at = strrpos($email, '@');
    if ($at === false) {
        return false;
    }
    $domain = strtolower(substr($email, $at + 1));
    foreach ($list as $s) {
        if ($domain === $s || substr($domain, -strlen($s) - 1) === '.' . $s) {
            return true;
        }
    }
    return false;
}

/** 邮箱是否已被占用 */
function email_taken(string $email): bool
{
    $st = db()->prepare('SELECT id FROM users WHERE username = ? OR email = ? LIMIT 1');
    $st->execute([$email, $email]);
    return (bool)$st->fetch();
}

/**
 * 把 options 统一成平铺的选项数组（数组、'A. x|B. y'、换行分隔的纯内容都吃）
 */
function answer_options_list($options): array
{
    if (is_array($options)) {
        $arr = array_map(function ($x) { return trim((string)$x); }, $options);
        return array_values(array_filter($arr, 'strlen'));
    }
    $s = trim((string)$options);
    if ($s === '') {
        return [];
    }
    if (preg_match('/[|\n\r]/', $s)) {
        // 'A. 甲|B. 乙' 或换行分隔
        $parts = preg_split('/\s*[|\n\r]+\s*/u', $s);
    } else {
        // 单行 'A. 甲 B. 乙 C. 丙'：按字母前缀位置切
        $parts = [$s];
        if (preg_match_all('/(?<![A-Za-z0-9])([A-Za-z])\s*[.、．:：)）]\s*/u', $s, $m, PREG_OFFSET_CAPTURE)
            && count($m[0]) >= 2) {
            $pos   = array_map(function ($x) { return $x[1]; }, $m[0]);
            $parts = [];
            $cnt   = count($pos);
            for ($i = 0; $i < $cnt; $i++) {
                $start   = $pos[$i];
                $end     = $pos[$i + 1] ?? strlen($s);
                $parts[] = trim(substr($s, $start, $end - $start));
            }
        }
    }
    $parts = array_map('trim', $parts);
    return array_values(array_filter($parts, 'strlen'));
}

/**
 * 答案字母 → 选项原文
 * 题库里 answer 存的是 'A' / 'C' / 'AB'，对外要给「选项内容」而不是字母，
 * 否则用户在客户端看到 A 还得自己对着选项找。
 * 已经是内容（bat / 正确 / 北京）的原样返回。
 */
function answer_text(string $answer, $options, string $qtype = ''): string
{
    $answer = trim($answer);
    if ($answer === '') {
        return '';
    }

    $list = answer_options_list($options);
    if (!$list) {
        return $answer;                       // 没有选项（填空题）就给原答案
    }

    // 判断题：模型常给「对/错」，但超星/OCS 的选项多写成「正确/错误」「√/×」，
    // 直接回「对」会被判定为「答案和选项不匹配」。这里映射成选项原文。
    if ($qtype === 'judge') {
        $probe = mb_strtoupper(str_replace(' ', '', $answer), 'UTF-8');
        $yesSet = ['正确', '对', '√', 'T', 'TRUE', 'YES', '是', '真', '1'];
        $noSet  = ['错误', '错', '×', 'X', 'F', 'FALSE', 'NO', '否', '假', '0'];
        $want = in_array($probe, $yesSet, true) ? 'yes'
              : (in_array($probe, $noSet, true) ? 'no' : null);
        if ($want !== null) {
            foreach ($list as $item) {
                $plain = trim(preg_replace('/^[A-Za-z]\s*[.、．:：)）]\s*/u', '', $item));
                $u = mb_strtoupper(str_replace(' ', '', $plain), 'UTF-8');
                if ($want === 'yes' && in_array($u, $yesSet, true)) {
                    return $plain;
                }
                if ($want === 'no' && in_array($u, $noSet, true)) {
                    return $plain;
                }
            }
        }
    }

    $up      = strtoupper($answer);
    $letters = null;
    if (preg_match('/^[A-Z]$/', $up)) {
        $letters = [$up];                                          // A
    } elseif (preg_match('/^[A-Z]{2,4}$/', $up)) {
        $letters = str_split($up);                                 // AB（连写多选）
    } elseif (preg_match('/^[A-Z](?:[\\s,，、\\/#]+[A-Z])+$/', $up)) {
        $letters = preg_split('/[\\s,，、\\/#]+/', $up);             // A,B / A、B / A#C
    }
    if (!$letters) {
        return clean_multi_answer($answer);   // bat / 正确 / 北京#上海…
    }

    // 每个字母都得真有对应选项，否则当普通单词处理（比如 TRUE 不该被拆）
    $n = count($list);
    foreach ($letters as $L) {
        $idx = ord($L) - 65;
        if ($idx < 0 || $idx >= $n) {
            return $answer;
        }
    }

    // 选项自带 'A. ' / 'B、' 前缀就去掉
    $hasPrefix = (bool)preg_match('/^[A-Za-z]\s*[.、．:：)）]/u', $list[0]);

    $out = [];
    foreach ($letters as $L) {
        $item = $list[ord($L) - 65];
        if ($hasPrefix) {
            $item = preg_replace('/^[A-Za-z]\\s*[.、．:：)）]\\s*/u', '', $item);
        }
        $item = trim($item);
        if ($item !== '') {
            $out[] = $item;
        }
    }
    return $out ? implode('；', $out) : clean_multi_answer($answer);
}

/** 多选答案里模型用 # 连接，展示成顿号更自然 */
function clean_multi_answer(string $s): string
{
    if (strpos($s, '#') === false) {
        return $s;
    }
    $parts = array_filter(array_map('trim', explode('#', $s)), 'strlen');
    return $parts ? implode('；', $parts) : $s;
}

/* ---------- 相似命中的数字/字母强校验 ----------
 * similar_text() 是按字节算百分比：中文字符 3 字节，题干改一两个数字
 * 百分比仍然很高。实测「25×4」和「25×6」相似度 96.4%、「子集」和
 * 「真子集」96.6%，都会被当成同一题、返回上一题的答案。
 *
 * 所以相似命中之前，先把题干里的数字串和英文串抽出来逐个比对：
 * 顺序、个数、内容全一致才允许命中，否则当新题处理（走 AI）。
 * 纯中文题干两边都是空数组，自然放行。
 */
function sim_alnum(string $s): array
{
    if (!preg_match_all('/[0-9A-Za-z]+/', $s, $m)) {
        return [];
    }
    return $m[0];
}

/* 两个题干的数字/字母序列是否完全一致 */
function sim_alnum_same(string $a, string $b): bool
{
    return sim_alnum($a) === sim_alnum($b);
}
