<?php
/**
 * 答题检索接口（对接 OCS / 任意答题脚本）
 * 认证：Authorization: Bearer <密钥>
 * 入参：{"title":"题干","options":"选项原文或字符串数组","type":"single|multiple|judge|fill","images":["图片base64或URL"]}
 *       title 为空但带了 images 时，先调多模态 AI 识图，识别出的题干继续走正常检索
 * 出参：{"code":1,"q":"题干","a":"答案","source":"bank|ai","score":1.0}
 *       未命中 {"code":0,"msg":"暂未收录"}
 */
require_once __DIR__ . '/../includes/functions.php';
require_once __DIR__ . '/../includes/qnorm.php';
require_once __DIR__ . '/../includes/image_in.php';

header('Access-Control-Allow-Origin: *');
header('Access-Control-Allow-Headers: Content-Type, Authorization');
header('Access-Control-Allow-Methods: GET, POST, OPTIONS');
header('Access-Control-Max-Age: 86400');

if (strtoupper($_SERVER['REQUEST_METHOD'] ?? '') === 'OPTIONS') {
    http_response_code(204);
    exit;
}

function api_out(array $data, int $status = 200): void
{
    http_response_code($status);
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode($data, JSON_UNESCAPED_UNICODE);
    exit;
}

$t0 = microtime(true);
$pdo = db();

/* ---------- 原始入参（鉴权要用，必须比业务先读） ---------- */
$raw = file_get_contents('php://input');
$in  = json_decode((string)$raw, true);
if (!is_array($in)) {
    $in = $_POST;
}

/* ---------- 鉴权 ----------
 * 三种传法都认，任一条能拿到密钥就通过：
 *   1) 请求头 Authorization: Bearer xxx
 *   2) 请求体 token / key / api_key     ← OCS 走这条最稳
 *   3) URL 参数 ?token=xxx
 * OCS 的 GM_xmlhttpRequest 有时会把自定义头丢掉，只认头就会莫名 401。
 */
$auth  = $_SERVER['HTTP_AUTHORIZATION'] ?? ($_SERVER['REDIRECT_HTTP_AUTHORIZATION'] ?? '');
$plain = '';
if (preg_match('/Bearer\s+(\S+)/i', $auth, $m)) {
    $plain = $m[1];
}
if ($plain === '') {
    foreach (['token', 'key', 'api_key', 'apikey'] as $f) {
        $v = $in[$f] ?? ($_POST[$f] ?? null);
        if (is_string($v) && trim($v) !== '') {
            $plain = trim($v);
            break;
        }
    }
}
if ($plain === '') {
    foreach (['token', 'key'] as $f) {
        $v = $_GET[$f] ?? null;
        if (is_string($v) && trim($v) !== '') {
            $plain = trim($v);
            break;
        }
    }
}
if ($plain === '') {
    api_out(['code' => 0, 'msg' => '缺少 API 密钥'], 401);
}

$st = $pdo->prepare('SELECT k.id AS key_id, k.name AS key_name, k.status AS key_status, k.policy, u.id AS uid, u.username, u.role, u.status AS u_status, u.credits, u.ai_share_pref
                     FROM api_keys k JOIN users u ON u.id = k.user_id
                     WHERE k.key_plain = ? OR k.key_hash = ? LIMIT 1');
$st->execute([$plain, hash('sha256', $plain)]);
$auth_row = $st->fetch();

if (!$auth_row) {
    api_out(['code' => 0, 'msg' => 'API 密钥无效'], 401);
}
if ((int)$auth_row['key_status'] !== 1) {
    api_out(['code' => 0, 'msg' => 'API 密钥已停用'], 403);
}
if ((int)$auth_row['u_status'] !== 1) {
    api_out(['code' => 0, 'msg' => '账号已停用'], 403);
}

$uid = (int)$auth_row['uid'];
$keyId = (int)$auth_row['key_id'];

/* 检索策略：bank=纯题库 / bank_ai=题库优先+AI兜底 / ai=纯 AI */
$policy = (string)($auth_row['policy'] ?? '');
if (!in_array($policy, ['bank', 'bank_ai', 'ai'], true)) {
    $policy = 'bank_ai';
}

/* ---------- 日限流 ---------- */
$dailyLimit = setting_int('api_daily_limit', 1000);
if ($dailyLimit > 0) {
    $st = $pdo->prepare('SELECT COUNT(*) FROM query_logs WHERE user_id = ? AND created_at >= CURDATE()');
    $st->execute([$uid]);
    if ((int)$st->fetchColumn() >= $dailyLimit) {
        api_out(['code' => 0, 'msg' => '今日调用次数已达上限'], 429);
    }
}

/* ---------- 入参 ---------- */
$title   = trim((string)($in['title'] ?? ($_GET['title'] ?? '')));
$options = $in['options'] ?? ($_GET['options'] ?? '');
if (is_array($options)) {
    // OCS 的 ${options} 常以字符串数组传来，拼成多行文本再喂给 AI
    $options = implode("\n", array_map(static function ($v) { return trim((string)$v); }, $options));
}
$options = trim((string)$options);
$type    = strtolower(trim((string)($in['type'] ?? ($_GET['type'] ?? 'single'))));
// OCS 传的题型名是 single/multiple/judgement/completion，本系统内部用 single/multiple/judge/fill
$typeAlias = [
    'single'      => 'single', 'single_choice' => 'single', 'radio'    => 'single',
    'multiple'    => 'multiple', 'multi'         => 'multiple', 'checkbox' => 'multiple',
    'judgement'   => 'judge',  'judge'           => 'judge',  'true_false' => 'judge', 'boolean' => 'judge',
    'completion'  => 'fill',   'fill'            => 'fill',   'blank'    => 'fill',  'essay'   => 'fill',
];
$type = $typeAlias[$type] ?? 'single';

/* ---------- 图片搜题：没有题干但带截图，先让多模态 AI 把图读成文字 ---------- */
$images    = img_normalize_list($in['images'] ?? ($_POST['images'] ?? []));
$imgUsed   = false;
$imgTokens = 0;
if ($title === '' && $images) {
    $provImg = ai_active_provider();
    if ($provImg) {
        $ext = ai_vision_extract($images, $provImg);
        if ($ext !== null) {
            $imgUsed   = true;
            $imgTokens = (int)$ext['tokens'];
            if ($ext['title'] !== '') {
                $title = $ext['title'];
                if ($options === '') {
                    $options = $ext['options'];
                }
                if ($ext['type'] !== '' && $type === 'single') {
                    $type = $ext['type'];
                }
            }
        }
    }
}

if ($title === '') {
    api_out(['code' => 0, 'msg' => $images ? '图片没识别出题目文字，请换一张或改用文字搜题' : '缺少题干 title'], 400);
}
if (mb_strlen($title) > 4000) {
    $title = mb_substr($title, 0, 4000);
}
$type = in_array($type, ['single', 'multiple', 'judge', 'fill'], true) ? $type : 'single';

$norm = q_normalize($title);
if ($norm === '') {
    api_out(['code' => 0, 'msg' => '题干内容为空']);
}
$hash = q_hash($norm);

$logQuery = function (?string $level, int $cost, ?string $answer) use ($pdo, $uid, $keyId, $title, $t0): void {
    $pdo->prepare('INSERT INTO query_logs (user_id, key_id, title, hit_level, cost, ms, ip, created_at) VALUES (?, ?, ?, ?, ?, ?, ?, NOW())')
        ->execute([$uid, $keyId, mb_substr($title, 0, 500), $level, $cost, (int)round((microtime(true) - $t0) * 1000), substr((string)($_SERVER['REMOTE_ADDR'] ?? ''), 0, 45)]);
};

$hitCost = max(1, setting_int('hit_cost', 1));   // 普通题库命中固定扣次，默认 1

/** 题库命中扣费：余额不够就拦下，不白给 */
$chargeBank = function (int $qid, string $remark) use ($uid, $hitCost): int {
    $bal = credit_change($uid, -$hitCost, 'bank', (string)$qid, $remark);
    return $bal;
};

/* ---------- 1. 精确命中（纯 AI 策略跳过题库） ---------- */
$hit = null;
if ($policy !== 'ai') {
    $st = $pdo->prepare('SELECT * FROM questions
                         WHERE q_hash = ? AND status = 1 AND (user_id = ? OR shared = 1)
                         ORDER BY (user_id = ?) DESC, verified DESC, hit_count DESC LIMIT 1');
    $st->execute([$hash, $uid, $uid]);
    $hit = $st->fetch();
}

if ($hit) {
    try {
        $balance = $chargeBank((int)$hit['id'], '题库命中');
    } catch (Throwable $e) {
        $logQuery('exact', 0, null);
        api_out(['code' => 0, 'msg' => '次数不足，请充值后再试'], 402);
    }
    $pdo->prepare('UPDATE questions SET hit_count = hit_count + 1 WHERE id = ?')->execute([$hit['id']]);
    $logQuery('exact', $hitCost, $hit['answer']);
    search_log_add($uid, 'bank', [
        'hit_level' => 'exact', 'title' => $title, 'answer' => $hit['answer'],
        'options' => $options, 'qtype' => $type, 'cost' => $hitCost,
    ]);
    api_out(['code' => 1, 'q' => $title, 'a' => answer_text((string)$hit['answer'], $options !== '' ? $options : $hit['options'], $type),
             'source' => 'bank', 'score' => 1.0, 'cost' => $hitCost, 'credits' => $balance]);
}

/* ---------- 2. 相似命中（ngram 全文索引 + 相似度校验） ---------- */
$simThreshold = max(50, min(100, setting_int('sim_threshold', 75)));
$simNumCheck  = setting('sim_num_check', '1') === '1';
$cands = [];
if ($policy !== 'ai') {
    $st = $pdo->prepare('SELECT *, MATCH(q_norm) AGAINST (? IN NATURAL LANGUAGE MODE) AS ft_score
                         FROM questions
                         WHERE status = 1 AND (user_id = ? OR shared = 1)
                           AND MATCH(q_norm) AGAINST (? IN NATURAL LANGUAGE MODE)
                         ORDER BY ft_score DESC LIMIT 5');
    try {
        $st->execute([$norm, $uid, $norm]);
        $cands = $st->fetchAll();
    } catch (Throwable $ex) {
        $cands = [];
    }
}

$best = null;
$bestPct = 0.0;
$simSkipped = 0;
foreach ($cands as $c) {
    /* 数字/字母对不上就不可能是同一道题：25×4 和 25×6 相似度 96%，
     * 但答案完全不同，宁可当新题走 AI，也不能答错。 */
    if ($simNumCheck && !sim_alnum_same($norm, (string)$c['q_norm'])) {
        $simSkipped++;
        continue;
    }
    similar_text($norm, $c['q_norm'], $pct);
    if ($pct > $bestPct) {
        $bestPct = $pct;
        $best = $c;
    }
}

if ($best && $bestPct >= $simThreshold) {
    try {
        $balance = $chargeBank((int)$best['id'], '题库相似命中');
    } catch (Throwable $e) {
        $logQuery('similar', 0, null);
        api_out(['code' => 0, 'msg' => '次数不足，请充值后再试'], 402);
    }
    $pdo->prepare('UPDATE questions SET hit_count = hit_count + 1 WHERE id = ?')->execute([$best['id']]);
    $logQuery('similar', $hitCost, $best['answer']);
    search_log_add($uid, 'bank', [
        'hit_level' => 'similar', 'title' => $title, 'answer' => $best['answer'],
        'options' => $options, 'qtype' => $type, 'cost' => $hitCost,
    ]);
    api_out([
        'code'    => 1,
        'q'       => $title,
        'a'       => answer_text((string)$best['answer'], $options !== '' ? $options : $best['options'], $type),
        'source'  => 'bank',
        'score'   => round($bestPct / 100, 4),
        'cost'    => $hitCost,
        'credits' => $balance,
    ]);
}

/* ---------- 3. 纯题库策略：没命中就直接告诉客户端未收录，不调 AI、不扣次 ---------- */
if ($policy === 'bank') {
    $logQuery('miss', 0, null);
    api_out([
        'code'    => 0,
        'msg'     => '题库未找到该题目',
        'source'  => 'bank',
        'credits' => (int)$auth_row['credits'],
    ]);
}

/* ---------- 4. AI 兜底（供应商在后台「AI 接口」页配置，取当前生效那条） ---------- */
$tokenUnit = max(50, setting_int('ai_token_unit', 2000));   // 每 N token 扣 1 次
$aiOn      = setting('ai_enabled', '1') === '1';
$prov    = ai_active_provider();
$aiBase  = $prov ? rtrim(trim((string)$prov['base_url']), '/') : '';
$aiKey   = $prov ? trim((string)$prov['api_key']) : '';
$aiModel = $prov ? trim((string)$prov['model']) : '';

if (!$aiOn || !$prov || $aiBase === '' || $aiKey === '' || $aiModel === '') {
    $logQuery('miss', 0, null);
    api_out(['code' => 0, 'msg' => '暂未收录']);
}

if ((int)$auth_row['credits'] < 1) {
    $logQuery('miss', 0, null);
    api_out(['code' => 0, 'msg' => '次数不足，请充值后再试'], 402);
}

$systemPrompt = $prov ? trim((string)$prov['system_prompt']) : '';
if ($systemPrompt === '') {
    $systemPrompt = ai_default_prompt();
}

$userContent = $title;
if ($options !== '') {
    $userContent .= "\n\n选项：\n" . $options;
}
$userContent .= "\n\n题型：" . ['single' => '单选', 'multiple' => '多选', 'judge' => '判断', 'fill' => '填空'][$type];

$payload = [
    'model'       => $aiModel,
    'messages'    => [
        ['role' => 'system', 'content' => $systemPrompt],
        ['role' => 'user', 'content' => $userContent],
    ],
    'temperature' => $prov ? (float)$prov['temperature'] : 0,
    'max_tokens'  => $prov ? max(8, (int)$prov['max_tokens']) : 64,
];

$url = rtrim($aiBase, '/');
if (substr($url, -13) !== '/chat/completions') {
    $url .= '/chat/completions';
}

$ch = curl_init($url);
curl_setopt_array($ch, [
    CURLOPT_POST           => true,
    CURLOPT_POSTFIELDS     => json_encode($payload, JSON_UNESCAPED_UNICODE),
    CURLOPT_HTTPHEADER     => ['Content-Type: application/json', 'Authorization: Bearer ' . $aiKey],
    CURLOPT_RETURNTRANSFER => true,
    CURLOPT_TIMEOUT        => $prov ? max(5, min(120, (int)$prov['timeout'])) : 30,
    CURLOPT_CONNECTTIMEOUT => 10,
]);
$resp = curl_exec($ch);
$httpCode = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
$curlErr  = curl_error($ch);
curl_close($ch);

if ($resp === false || $httpCode >= 400) {
    $logQuery('miss', 0, null);
    api_out(['code' => 0, 'msg' => 'AI 接口调用失败' . ($curlErr !== '' ? '：' . $curlErr : '（HTTP ' . $httpCode . '）')], 502);
}

$data = json_decode((string)$resp, true);
$content = trim((string)($data['choices'][0]['message']['content'] ?? ''));
if ($content === '') {
    $finish = (string)($data['choices'][0]['finish_reason'] ?? '');
    $logQuery('miss', 0, null);
    // 推理模型（deepseek-v4.x 这类）会先花 token 思考，max_tokens 太小时答案根本没吐出来
    if ($finish === 'length') {
        api_out(['code' => 0, 'msg' => 'AI 输出被截断：该模型思考占满了 max_tokens，请到后台把此供应商的 max_tokens 调大（建议 512 以上）'], 502);
    }
    api_out(['code' => 0, 'msg' => 'AI 未返回有效答案'], 502);
}

/* ---------- 答案规整 ---------- */
$answer = '';
if ($type === 'judge') {
    if (preg_match('/^(对|正确|是|true|t|√|a)$/iu', $content)) {
        $answer = '对';
    } elseif (preg_match('/^(错|错误|否|false|f|×|b)$/iu', $content)) {
        $answer = '错';
    } else {
        $answer = mb_strpos($content, '错') !== false ? '错' : '对';
    }
} elseif ($type === 'fill') {
    $answer = preg_replace('/^\s*(答案|答)\s*[:：]\s*/u', '', $content);
    $answer = trim($answer, " \t\n\r、。，,.");
} else {
    $clean = preg_replace('/^\s*(答案|答|正确选项)\s*[:：]\s*/u', '', trim($content));
    // 只有整体就是字母答案（A / A#C / A,C）才按选项字母解析；
    // 否则直接当答案原文——新提示词下 AI 会返回选项内容（如「北京」），
    // 老逻辑用 preg_match_all 抠字母，中文答案会被抠成空。
    if (preg_match('/^[A-H](?:\s*[#,，、\/]\s*[A-H])*$/i', $clean)) {
        $letters = preg_split('/[#,，、\/\s]+/', strtoupper($clean));
        $letters = array_values(array_filter(array_unique($letters), 'strlen'));
        sort($letters);
        $answer  = $type === 'multiple' ? implode('#', $letters) : $letters[0];
    } else {
        $answer  = $clean;
    }
    if ($answer === '') {
        $logQuery('miss', 0, null);
        api_out(['code' => 0, 'msg' => 'AI 返回内容无法解析为答案']);
    }
}

/* ---------- 扣次数（按 token 计费） ----------
 * 规则：ceil((输入 token + 输出 token) / ai_token_unit)，最少扣 1 次。
 * 有的中转不返回 usage，就按字数估算兜底。
 */
$tIn  = (int)($data['usage']['prompt_tokens'] ?? 0);
$tOut = (int)($data['usage']['completion_tokens'] ?? 0);
$tokensReal = ($tIn + $tOut) > 0;
if (!$tokensReal) {
    $tIn  = (int)ceil(mb_strlen($systemPrompt . $userContent) / 1.4);
    $tOut = (int)ceil(mb_strlen($content) / 1.4);
}
$tTotal  = $tIn + $tOut + $imgTokens;   // 图片搜题时，识图那次的 token 一并计入
$aiCost  = max(1, (int)ceil($tTotal / $tokenUnit));

/* 余额不足支付全额时扣光剩余，答案已经生成不半路丢弃 */
$pay    = min($aiCost, max(0, (int)$auth_row['credits']));
$balance = (int)$auth_row['credits'];
if ($pay > 0) {
    try {
        $balance = credit_change($uid, -$pay, 'ai', $keyId ? (string)$keyId : '',
            sprintf($imgUsed ? 'AI 作答（含图片识别）%d tokens' : 'AI 作答 %d tokens', $tTotal));
    } catch (Throwable $e) {
        $balance = (int)$auth_row['credits'];   // 扣不到全额就不写流水
    }
}

/* 入库位置按用户「为爱发电」偏好：1 = 公共题库，其余（含未选择）= 私人题库 */
$shareToPublic = ((string)($auth_row['ai_share_pref'] ?? '') === '1') ? 1 : 0;
try {
    question_save($pdo, $uid, $title, $answer, $options, $type, 'ai', $shareToPublic);
} catch (Throwable $e) {
    // 入库失败不影响本次作答
}

$logQuery('ai', $pay, $answer);
search_log_add($uid, 'ai', [
    'hit_level'  => 'ai',
    'title'      => $title,
    'answer'     => $answer,
    'options'    => $options,
    'qtype'      => $type,
    'tokens_in'  => $tIn,
    'tokens_out' => $tOut,
    'cost'       => $pay,
    'model'      => $aiModel,
]);
api_out([
    'code'     => 1,
    'q'        => $title,
    'a'        => answer_text((string)$answer, $options, $type),   // 字母答案换成选项原文
    'source'   => 'ai',
    'score'    => 0,
    'cost'     => $pay,
    'tokens'   => ['in' => $tIn, 'out' => $tOut, 'total' => $tTotal, 'real' => $tokensReal],
    'credits'  => $balance,
]);