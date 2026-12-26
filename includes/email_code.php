<?php
/**
 * 邮箱验证码：发送 / 校验 / 限流
 * 依赖 includes/mailer.php
 */
require_once __DIR__ . '/mailer.php';

const EMAIL_CODE_TTL      = 600;  // 验证码有效期（秒）
const EMAIL_CODE_RESEND   = 60;   // 同邮箱重发间隔（秒）
const EMAIL_CODE_MAX_TRY  = 5;    // 单个码最多试错次数
const EMAIL_CODE_HOUR_CAP = 5;    // 同邮箱每小时最多发几次
const EMAIL_CODE_IP_CAP   = 20;   // 同 IP 每小时最多发几次

/**
 * 验证码 HMAC：绑定邮箱 + 站点密钥。
 * 数据库泄露也拿不到明文码，也无法用彩虹表反推（APP_SECRET 在文件里，不在库里）。
 */
function email_code_hash(string $email, string $code): string
{
    return hash_hmac('sha256', strtolower(trim($email)) . '|' . $code, APP_SECRET);
}

function email_code_enabled(): bool
{
    return setting('mail_verify_enabled', '1') === '1';
}

/** 邮箱验证是否真正可用：开关开着 + SMTP 配好了 */
function email_verify_ready(): bool
{
    return email_code_enabled() && smtp_configured();
}

/** 发验证码，返回 ['ok'=>bool, 'msg'=>string] */
function email_code_send(string $email, string $ip = ''): array
{
    $email = strtolower(trim($email));
    if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
        return ['ok' => false, 'msg' => '邮箱格式不正确'];
    }
    if (!email_suffix_ok($email)) {
        return ['ok' => false, 'msg' => '不支持的邮箱后缀'];
    }
    if (!smtp_configured()) {
        return ['ok' => false, 'msg' => '邮件服务未配置，请联系管理员'];
    }

    $pdo = db();

    // 注册用途：邮箱不能已存在。放在冷却之前，否则刚发过码的邮箱再发会显示"太频繁"，
    // 用户根本看不出真正原因（邮箱已经注册过了）。
    $st = $pdo->prepare('SELECT id FROM users WHERE username = ? OR email = ? LIMIT 1');
    $st->execute([$email, $email]);
    if ($st->fetch()) {
        return ['ok' => false, 'msg' => '该邮箱已被注册'];
    }

    // 冷却：同邮箱 60 秒
    $st = $pdo->prepare('SELECT TIMESTAMPDIFF(SECOND, MAX(created_at), NOW()) FROM email_codes WHERE email = ? AND created_at > NOW() - INTERVAL ' . EMAIL_CODE_RESEND . ' SECOND');
    $st->execute([$email]);
    $ago = $st->fetchColumn();
    if ($ago !== null && $ago !== false) {
        $wait = EMAIL_CODE_RESEND - (int)$ago;
        return ['ok' => false, 'msg' => '发送太频繁，请 ' . max(1, $wait) . ' 秒后再试'];
    }

    // 小时配额
    $st = $pdo->prepare('SELECT COUNT(*) FROM email_codes WHERE email = ? AND created_at > NOW() - INTERVAL 1 HOUR');
    $st->execute([$email]);
    if ((int)$st->fetchColumn() >= EMAIL_CODE_HOUR_CAP) {
        return ['ok' => false, 'msg' => '该邮箱验证码发送次数过多，请一小时后再试'];
    }
    if ($ip !== '') {
        $st = $pdo->prepare('SELECT COUNT(*) FROM email_codes WHERE ip = ? AND created_at > NOW() - INTERVAL 1 HOUR');
        $st->execute([$ip]);
        if ((int)$st->fetchColumn() >= EMAIL_CODE_IP_CAP) {
            return ['ok' => false, 'msg' => '当前网络发送次数过多，请稍后再试'];
        }
    }

    $code = str_pad((string)random_int(0, 999999), 6, '0', STR_PAD_LEFT);
    $hash = email_code_hash($email, $code);

    // 旧的未用码作废
    $pdo->prepare('UPDATE email_codes SET used_at = NOW() WHERE email = ? AND purpose = ? AND used_at IS NULL')
        ->execute([$email, 'register']);

    $pdo->prepare('INSERT INTO email_codes (email, code_hash, purpose, ip, expires_at, created_at)
                   VALUES (?, ?, ?, ?, DATE_ADD(NOW(), INTERVAL ? SECOND), NOW())')
        ->execute([$email, $hash, 'register', $ip !== '' ? $ip : null, EMAIL_CODE_TTL]);

    $siteName = setting('site_name', APP_NAME);
    $subject = '【' . $siteName . '】注册验证码';
    $html = '<div style="font-family:-apple-system,BlinkMacSystemFont,\'Segoe UI\',Roboto,\'Helvetica Neue\',Arial,sans-serif;max-width:520px;margin:0 auto;padding:28px 22px;color:#1f2328;">'
        . '<div style="font-size:15px;color:#666;margin-bottom:18px;">' . e($siteName) . '</div>'
        . '<div style="font-size:20px;font-weight:600;margin-bottom:10px;">注册验证码</div>'
        . '<div style="font-size:14px;color:#444;line-height:1.7;margin-bottom:22px;">你正在注册账号，验证码如下：</div>'
        . '<div style="background:#f6f7f9;border-radius:10px;padding:20px;text-align:center;font-size:32px;font-weight:700;letter-spacing:8px;color:#111;font-family:Menlo,Consolas,monospace;">' . $code . '</div>'
        . '<div style="font-size:13px;color:#777;line-height:1.8;margin-top:20px;">验证码 10 分钟内有效，只能使用一次。<br>如果不是你本人操作，忽略这封邮件即可。</div>'
        . '</div>';
    $text = "{$siteName} 注册验证码\n\n你的验证码是：{$code}\n\n10 分钟内有效，只能使用一次。\n如果这不是你本人的操作，请忽略本邮件。";

    $res = smtp_send($email, $subject, $html, $text);
    if (!$res['ok']) {
        // 发送失败就把这条码标记作废，避免占额度
        $pdo->prepare('UPDATE email_codes SET used_at = NOW() WHERE email = ? AND code_hash = ? AND used_at IS NULL')
            ->execute([$email, $hash]);
        return ['ok' => false, 'msg' => '验证码发送失败：' . $res['error']];
    }

    return ['ok' => true, 'msg' => '验证码已发送，请查收邮件（含垃圾箱）'];
}

/** 校验验证码，返回 ['ok'=>bool, 'msg'=>string] */
function email_code_check(string $email, string $code, string $purpose = 'register'): array
{
    $email = strtolower(trim($email));
    $code = trim($code);
    if ($code === '') {
        return ['ok' => false, 'msg' => '请输入邮箱验证码'];
    }
    if (!preg_match('/^\d{6}$/', $code)) {
        return ['ok' => false, 'msg' => '验证码是 6 位数字'];
    }

    $pdo = db();
    $st = $pdo->prepare('SELECT * FROM email_codes WHERE email = ? AND purpose = ? AND used_at IS NULL ORDER BY id DESC LIMIT 1');
    $st->execute([$email, $purpose]);
    $row = $st->fetch();

    if (!$row) {
        return ['ok' => false, 'msg' => '请先获取验证码'];
    }
    if (strtotime((string)$row['expires_at']) < time()) {
        return ['ok' => false, 'msg' => '验证码已过期，请重新获取'];
    }
    if ((int)$row['attempts'] >= EMAIL_CODE_MAX_TRY) {
        return ['ok' => false, 'msg' => '验证码错误次数过多，请重新获取'];
    }
    if (!hash_equals((string)$row['code_hash'], email_code_hash($email, $code))) {
        $pdo->prepare('UPDATE email_codes SET attempts = attempts + 1 WHERE id = ?')->execute([$row['id']]);
        $left = EMAIL_CODE_MAX_TRY - ((int)$row['attempts'] + 1);
        return ['ok' => false, 'msg' => $left > 0 ? '验证码错误，还可以试 ' . $left . ' 次' : '验证码错误次数过多，请重新获取'];
    }

    $pdo->prepare('UPDATE email_codes SET used_at = NOW() WHERE id = ?')->execute([$row['id']]);
    return ['ok' => true, 'msg' => ''];
}