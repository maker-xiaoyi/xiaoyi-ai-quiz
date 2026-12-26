<?php
/**
 * 后台发送测试邮件，验证 SMTP 配置
 */
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/mailer.php';

if (!is_post()) {
    json_out(['ok' => false, 'msg' => '请求方式错误'], 405);
}

$me = current_user();
if (!$me || (int)$me['role'] !== 1) {
    json_out(['ok' => false, 'msg' => '需要管理员权限'], 403);
}

$token = $_POST['_csrf'] ?? ($_SERVER['HTTP_X_CSRF_TOKEN'] ?? '');
if (!is_string($token) || !hash_equals(csrf_token(), $token)) {
    json_out(['ok' => false, 'msg' => '页面已过期，请刷新后重试'], 419);
}

if (!smtp_configured()) {
    json_out(['ok' => false, 'msg' => '请先填写 SMTP 服务器和账号，点「保存」后再测试'], 400);
}

$cfg = smtp_config();
$to  = smtp_from_address($cfg);
$siteName = setting('site_name', APP_NAME);

$html = '<div style="font-family:-apple-system,BlinkMacSystemFont,\'Segoe UI\',Roboto,Arial,sans-serif;max-width:520px;margin:0 auto;padding:24px;color:#1f2328;">'
    . '<div style="font-size:18px;font-weight:600;margin-bottom:12px;">邮件服务配置成功</div>'
    . '<div style="font-size:14px;color:#444;line-height:1.8;">'
    . '如果你看到这封邮件，说明 ' . e($siteName) . ' 的发件配置已经可以正常工作了。<br>'
    . '注册页的邮箱验证码功能可以放心开启。'
    . '</div>'
    . '<div style="font-size:12px;color:#999;margin-top:20px;">发送时间：' . date('Y-m-d H:i:s') . '</div>'
    . '</div>';
$text = "邮件服务配置成功\n\n如果你看到这封邮件，说明 {$siteName} 的发件配置已经可以正常工作。\n注册页的邮箱验证码功能可以放心开启。\n\n发送时间：" . date('Y-m-d H:i:s');

$res = smtp_send($to, '【' . $siteName . '】邮件服务测试', $html, $text);

json_out([
    'ok'  => $res['ok'],
    'msg' => $res['ok'] ? '测试邮件已发送到 ' . $to . '，请查收（含垃圾箱）' : '发送失败：' . $res['error'],
], $res['ok'] ? 200 : 400);