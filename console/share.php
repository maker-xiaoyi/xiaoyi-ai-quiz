<?php
/**
 * 「为爱发电」选择接口
 * 用户在弹窗里选择 AI 答题的入库位置，或在账号设置里修改
 * POST choice=private|public，带 X-CSRF-Token 头
 */
require_once __DIR__ . '/../includes/functions.php';
require_once __DIR__ . '/../includes/auth.php';

header('Content-Type: application/json; charset=utf-8');

$u = current_user();
if (!$u) {
    json_out(['ok' => false, 'msg' => '请先登录'], 401);
}
if (!is_post()) {
    json_out(['ok' => false, 'msg' => '请求方式不正确'], 405);
}

$t = $_SERVER['HTTP_X_CSRF_TOKEN'] ?? ($_POST['_csrf'] ?? '');
if (!is_string($t) || !hash_equals(csrf_token(), $t)) {
    json_out(['ok' => false, 'msg' => '会话已过期，请刷新页面'], 419);
}

$choice = post_str('choice');
if (!in_array($choice, ['private', 'public'], true)) {
    json_out(['ok' => false, 'msg' => '参数不正确'], 400);
}

$pref = $choice === 'public' ? 1 : 0;
$pdo  = db();
$uid  = (int)$u['id'];

try {
    $pdo->prepare('UPDATE users SET ai_share_pref = ? WHERE id = ?')->execute([$pref, $uid]);
} catch (Throwable $e) {
    json_out(['ok' => false, 'msg' => '保存失败，请稍后再试'], 500);
}

/* 选公共题库时，把此前 AI 作答留下的私有题一并转为公共池 */
$moved = 0;
if ($pref === 1) {
    try {
        $st = $pdo->prepare("UPDATE questions SET shared = 1 WHERE user_id = ? AND source = 'ai' AND shared = 0");
        $st->execute([$uid]);
        $moved = $st->rowCount();
    } catch (Throwable $e) {
        $moved = 0;
    }
}

json_out([
    'ok'     => true,
    'pref'   => $pref,
    'moved'  => $moved,
    'msg'    => $pref === 1
        ? ('已存入公共题库' . ($moved > 0 ? "，并同步了 {$moved} 道历史题" : '') . '，谢谢为爱发电！')
        : '已存入私人题库，下次进来还会再提示一次',
]);