<?php
/**
 * 发送邮箱验证码（注册用）
 * POST: prefix, suffix, _csrf
 */
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/email_code.php';

if (!is_post()) {
    json_out(['ok' => false, 'msg' => '请求方式错误'], 405);
}

$token = $_POST['_csrf'] ?? ($_SERVER['HTTP_X_CSRF_TOKEN'] ?? '');
if (!is_string($token) || !hash_equals(csrf_token(), $token)) {
    json_out(['ok' => false, 'msg' => '页面已过期，请刷新后重试'], 419);
}

if (!email_verify_ready()) {
    json_out(['ok' => false, 'msg' => '邮件服务未配置，暂时无法发送验证码']);
}

$prefix = strtolower(trim((string)($_POST['prefix'] ?? '')));
$suffix = strtolower(ltrim(trim((string)($_POST['suffix'] ?? '')), '@. '));

if ($prefix === '') {
    json_out(['ok' => false, 'msg' => '请先填写邮箱']);
}
if (!preg_match('/^[a-z0-9][a-z0-9._%+-]{0,63}$/', $prefix)) {
    json_out(['ok' => false, 'msg' => '邮箱前缀只能包含字母、数字和 . _ % + -']);
}
if ($suffix === '' || strpos($suffix, '.') === false) {
    json_out(['ok' => false, 'msg' => '请选择邮箱后缀']);
}

$email = $prefix . '@' . $suffix;
if (!filter_var($email, FILTER_VALIDATE_EMAIL) || mb_strlen($email) > 120) {
    json_out(['ok' => false, 'msg' => '邮箱格式不正确']);
}

$ip = (string)($_SERVER['REMOTE_ADDR'] ?? '');
$res = email_code_send($email, $ip);
json_out($res, $res['ok'] ? 200 : 400);