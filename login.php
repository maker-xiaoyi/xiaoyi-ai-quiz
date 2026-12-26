<?php
require_once __DIR__ . '/includes/auth.php';

if (current_user()) {
    redirect('/console/index.php');
}

$err   = '';
$user  = post_str('username');
$regOpen = setting('register_enabled', '1') === '1';
$emailRegOn = email_reg_enabled();
$siteName = setting('site_name', APP_NAME);

if (is_post()) {
    csrf_verify();
    $pass    = (string)($_POST['password'] ?? '');
    $remember = !empty($_POST['remember']);

    if ($user === '' || $pass === '') {
        $err = '请输入账号和密码';
    } else {
        $st = db()->prepare('SELECT * FROM users WHERE username = ? OR email = ? LIMIT 1');
        $st->execute([$user, $user]);
        $row = $st->fetch();

        if (!$row || !password_verify($pass, $row['password_hash'])) {
            $err = '账号或密码不正确';
        } elseif ((int)$row['status'] !== 1) {
            $err = '该账号已被停用，请联系管理员';
        } else {
            if (password_needs_rehash($row['password_hash'], PASSWORD_DEFAULT)) {
                db()->prepare('UPDATE users SET password_hash = ? WHERE id = ?')
                    ->execute([password_hash($pass, PASSWORD_DEFAULT), $row['id']]);
            }
            do_login((int)$row['id'], $remember);
            redirect((int)$row['role'] === 1 ? '/admin/index.php' : '/console/index.php');
        }
    }
}
?>
<!DOCTYPE html>
<html lang="zh">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0, viewport-fit=cover">
<title>登录 - <?= e($siteName) ?></title>
<link rel="shortcut icon" href="<?= e(site_favicon_url()) ?>">
<link rel="stylesheet" type="text/css" href="/assets/css/materialdesignicons.min.css">
<link rel="stylesheet" type="text/css" href="/assets/css/bootstrap.min.css">
<link rel="stylesheet" type="text/css" href="/assets/css/site.css?v=20261122k">
</head>
<body class="site-body">
<div class="auth-wrap">
  <div class="auth-form">
    <a class="auth-brand" href="/">
      <img src="<?= e(site_favicon_url()) ?>" alt="">
      <span><?= e($siteName) ?></span>
    </a>
    <h1>登录</h1>
    <div class="auth-sub">使用你的邮箱账号登录</div>

<?php if ($err !== ''): ?>
    <div class="alert alert-danger py-2" style="font-size:13px;"><?= e($err) ?></div>
<?php endif; ?>

    <form method="post" autocomplete="on">
      <?= csrf_field() ?>
      <div class="mb-3">
        <label class="form-label">邮箱</label>
        <input type="text" name="username" class="form-control" value="<?= e($user) ?>" autocomplete="username" inputmode="email" placeholder="name@qq.com" required autofocus>
      </div>
      <div class="mb-3">
        <label class="form-label">密码</label>
        <input type="password" name="password" class="form-control" autocomplete="current-password" required>
      </div>
      <div class="form-check mb-3">
        <input class="form-check-input" type="checkbox" name="remember" id="remember" value="1" checked>
        <label class="form-check-label" for="remember" style="font-size:13px;color:#4a4f57;">30 天内自动登录</label>
      </div>
      <button type="submit" class="btn-block-ink">登录</button>
    </form>

    <div class="auth-foot">
<?php if ($regOpen): ?>
      还没有账号？<a href="/register.php">立即注册</a>
<?php else: ?>
      注册通道当前未开放
<?php endif; ?>
    </div>
  </div>
</div>
</body>
</html>