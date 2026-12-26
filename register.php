<?php
require_once __DIR__ . '/includes/auth.php';
require_once __DIR__ . '/includes/email_code.php';
require_once __DIR__ . '/includes/invite.php';

if (current_user()) {
    redirect('/console/index.php');
}

$siteName       = setting('site_name', APP_NAME);
$regOpen        = setting('register_enabled', '1') === '1';
$emailRegOn     = email_reg_enabled();          // 邮箱自助注册开关
$inviteOn       = invite_enabled();             // 邀请码功能总开关
$inviteRequired = $inviteOn && invite_required(); // 注册是否必须填邀请码
$rewardCfg      = invite_reward_config();       // 邀请奖励：邀请人 / 被邀请人各得几次
$inviteFrom     = strtoupper(trim((string)($_GET['invite'] ?? '')));  // 邀请链接里带的码
$inviterPreview = ($inviteOn && $inviteFrom !== '') ? invite_find_user($inviteFrom) : null;
$verifyWant     = email_code_enabled();         // 是否要求邮箱验证码
$verifyReady    = smtp_configured();            // 发信配置是否就绪
$verifyOn       = $verifyWant && $verifyReady;  // 真正生效的验证
$gift           = setting_int('register_gift', 10);
$suffixes       = allowed_email_suffixes();

$err = '';
$in  = [
    'email_prefix' => '',
    'email_suffix' => $suffixes ? $suffixes[0] : '',
    'email_code'   => '',
    'nickname'     => '',
    'invite'       => $inviteFrom,
];

if ($regOpen && is_post()) {
    csrf_verify();
    foreach ($in as $k => $_) {
        $in[$k] = post_str($k);
    }
    $in['email_prefix'] = strtolower(trim($in['email_prefix']));
    $in['email_suffix'] = strtolower(ltrim(trim($in['email_suffix']), '@. '));
    $in['invite']       = $inviteOn ? strtoupper(trim($in['invite'])) : '';
    $in['email_code']   = preg_replace('/\D/', '', $in['email_code']);

    $email = $in['email_prefix'] === '' ? '' : $in['email_prefix'] . '@' . $in['email_suffix'];
    $pass  = (string)($_POST['password'] ?? '');
    $pass2 = (string)($_POST['password2'] ?? '');

    if ($verifyWant && !$verifyReady) {
        $err = '邮件服务尚未配置，暂时无法注册，请联系管理员';
    } elseif ($in['email_prefix'] === '') {
        $err = '请输入邮箱前缀';
    } elseif (!preg_match('/^[a-z0-9][a-z0-9._%+-]{0,63}$/', $in['email_prefix'])) {
        $err = '邮箱前缀只能包含字母、数字和 . _ % + -';
    } elseif ($in['email_suffix'] === '' || strpos($in['email_suffix'], '.') === false) {
        $err = '请选择邮箱后缀';
    } elseif (!filter_var($email, FILTER_VALIDATE_EMAIL) || mb_strlen($email) > 120) {
        $err = '邮箱格式不正确';
    } elseif (!email_suffix_ok($email)) {
        $err = '不支持这个邮箱后缀，请换一个';
    } elseif (mb_strlen($pass) < 6) {
        $err = '密码至少 6 位';
    } elseif ($pass !== $pass2) {
        $err = '两次输入的密码不一致';
    } elseif ($inviteRequired && $in['invite'] === '') {
        $err = '本站需要邀请码才能注册';
    } elseif (email_taken($email)) {
        $err = '该邮箱已被注册';
    } elseif ($verifyOn) {
        // 验证码放最后校验：前面都过了才消耗一次码
        $chk = email_code_check($email, $in['email_code']);
        if (!$chk['ok']) {
            $err = $chk['msg'];
        }
    }

    if ($err === '') {
        $pdo = db();
        $uid = 0;
        $inviterId = 0;
        $realInvite = false;
        try {
            $pdo->beginTransaction();

            $inviterId  = 0;      // 归属人：填了码就是码的主人，没填就是超管
            $realInvite = false;  // 只有真填了有效邀请码才发奖励
            if ($in['invite'] !== '') {
                $inviter = invite_find_user($in['invite']);
                if (!$inviter) {
                    throw new RuntimeException('邀请码不存在');
                }
                $inviterId  = (int)$inviter['id'];
                $realInvite = true;
            }
            // 没填邀请码：就是没有邀请人，不建关系、不发奖励

            // 再查一次，防并发
            $st = $pdo->prepare('SELECT id FROM users WHERE username = ? OR email = ? LIMIT 1 FOR UPDATE');
            $st->execute([$email, $email]);
            if ($st->fetch()) {
                throw new RuntimeException('该邮箱已被注册');
            }

            $nickname = $in['nickname'] !== ''
                ? mb_substr($in['nickname'], 0, 32)
                : mb_substr($in['email_prefix'], 0, 32);

            $pdo->prepare('INSERT INTO users (username, nickname, email, password_hash, role, credits, credits_total, status, invite_code, invited_by, invited_code, created_at)
                           VALUES (?, ?, ?, ?, 0, 0, 0, 1, NULL, ?, ?, NOW())')
                ->execute([
                    $email,
                    $nickname,
                    $email,
                    password_hash($pass, PASSWORD_DEFAULT),
                    $inviterId,
                    $in['invite'] !== '' ? $in['invite'] : null,
                ]);
            $uid = (int)$pdo->lastInsertId();

            // 新用户立刻拥有自己的专属邀请码
            invite_code_ensure($uid);

            // 绑定邀请关系（与用户同时成立，回滚则一起消失）
            if ($inviterId > 0) {
                invite_record(
                    $inviterId,
                    $uid,
                    $in['invite'],
                    $realInvite ? $rewardCfg['inviter'] : 0,
                    $realInvite ? $rewardCfg['invitee'] : 0
                );
            }

            $pdo->commit();
        } catch (Throwable $ex) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            $err = $ex->getMessage();
            $uid = 0;
        }

        if ($err === '' && $uid > 0) {
            $tips = [];
            if ($gift > 0) {
                try {
                    credit_change($uid, $gift, 'register', '', '注册赠送');
                    $tips[] = '注册赠送 ' . $gift . ' 次';
                } catch (Throwable $ex) {
                    // 赠送失败不影响注册，后台可手工补
                }
            }
            if ($realInvite && $inviterId > 0) {
                // 被邀请人：额外奖励
                if ($rewardCfg['invitee'] > 0) {
                    try {
                        credit_change($uid, $rewardCfg['invitee'], 'invite_join', (string)$inviterId, '受邀注册奖励');
                        $tips[] = '受邀奖励 ' . $rewardCfg['invitee'] . ' 次';
                    } catch (Throwable $ex) {
                    }
                }
                // 邀请人：拉新奖励
                if ($rewardCfg['inviter'] > 0) {
                    try {
                        credit_change($inviterId, $rewardCfg['inviter'], 'invite_reward', (string)$uid, '邀请新用户奖励');
                    } catch (Throwable $ex) {
                    }
                }
            }
            do_login($uid, true);
            flash_set(
                '注册成功' . ($tips ? '，' . implode('，', $tips) : '') . '，请记住你的账号：' . $email,
                'ok'
            );
            redirect('/console/index.php');
        }
    }
}

$subParts = [];
if ($inviteRequired) {
    $subParts[] = '需要邀请码';
}
if ($verifyOn) {
    $subParts[] = '邮箱验证';
}
$subText = $subParts ? implode(' + ', $subParts) . '，' : '';
$subText .= $gift > 0 ? '注册赠送 ' . $gift . ' 次答题额度' : '邮箱就是你的登录账号';
?>
<!DOCTYPE html>
<html lang="zh">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0, viewport-fit=cover">
<title>注册 - <?= e($siteName) ?></title>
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

<?php if (!$regOpen): ?>
    <h1>注册暂未开放</h1>
    <div class="auth-sub">本站当前不开放新用户注册</div>
    <div class="alert alert-warning" style="font-size:13.5px;">如需开通账号，请联系站点管理员。</div>
    <a href="/login.php" class="btn-block-ink" style="display:block;text-align:center;text-decoration:none;">返回登录</a>
<?php else: ?>

    <h1>注册账号</h1>
    <div class="auth-sub"><?= e($subText) ?></div>

<?php if ($verifyWant && !$verifyReady): ?>
    <div class="alert alert-warning py-2" style="font-size:13px;">邮件服务尚未配置，暂时无法注册。</div>
<?php endif; ?>

<?php if ($err !== ''): ?>
    <div class="alert alert-danger py-2" style="font-size:13px;"><?= e($err) ?></div>
<?php endif; ?>

    <form method="post" autocomplete="on">
      <?= csrf_field() ?>

      <div class="mb-3">
        <label class="form-label">邮箱 <span class="text-danger">*</span></label>
        <div class="email-combo">
          <input type="text" name="email_prefix" class="form-control" value="<?= e($in['email_prefix']) ?>"
                 placeholder="邮箱前缀" inputmode="email" autocomplete="username" maxlength="64" required
                 style="text-transform:lowercase;">
<?php if ($suffixes): ?>
          <select name="email_suffix" class="form-select" required>
<?php foreach ($suffixes as $s): ?>
            <option value="<?= e($s) ?>" <?= $in['email_suffix'] === $s ? 'selected' : '' ?>>@<?= e($s) ?></option>
<?php endforeach; ?>
          </select>
<?php else: ?>
          <input type="text" name="email_suffix" class="form-control" value="<?= e($in['email_suffix']) ?>"
                 placeholder="qq.com" maxlength="80" required>
<?php endif; ?>
        </div>
        <div class="form-text">邮箱就是你的登录账号。</div>
      </div>

<?php if ($verifyOn): ?>
      <div class="mb-3">
        <label class="form-label">邮箱验证码 <span class="text-danger">*</span></label>
        <div class="code-combo">
          <input type="text" name="email_code" class="form-control" value="<?= e($in['email_code']) ?>"
                 placeholder="6 位数字" inputmode="numeric" autocomplete="one-time-code"
                 maxlength="6" pattern="[0-9]{6}" required style="letter-spacing:2px;">
          <button type="button" class="btn-code" id="btn-send-code">获取验证码</button>
        </div>
        <div class="form-text" id="code-hint">验证码会发送到上面填写的邮箱</div>
      </div>
<?php endif; ?>

      <div class="mb-3">
        <label class="form-label">昵称</label>
        <input type="text" name="nickname" class="form-control" value="<?= e($in['nickname']) ?>"
               placeholder="可选，默认取邮箱前缀" maxlength="32">
      </div>

      <div class="mb-3">
        <label class="form-label">密码 <span class="text-danger">*</span></label>
        <input type="password" name="password" class="form-control" autocomplete="new-password" placeholder="至少 6 位" required>
      </div>

      <div class="mb-3">
        <label class="form-label">确认密码 <span class="text-danger">*</span></label>
        <input type="password" name="password2" class="form-control" autocomplete="new-password" placeholder="再输入一次" required>
      </div>

<?php if ($inviteOn): ?>
      <div class="mb-3">
        <label class="form-label">邀请码<?= $inviteRequired ? ' <span class="text-danger">*</span>' : ' <span class="text-muted" style="font-weight:400;">（选填）</span>' ?></label>
        <input type="text" name="invite" class="form-control" value="<?= e($in['invite']) ?>"
               placeholder="<?= $inviteRequired ? '请输入邀请码' : '有邀请码可以填，没有留空即可' ?>"
               style="letter-spacing:.5px;text-transform:uppercase;"<?= $inviteRequired ? ' required' : '' ?>>
<?php if ($inviterPreview): ?>
        <div class="form-text text-success">邀请人：<?= e($inviterPreview['nickname'] !== '' && $inviterPreview['nickname'] !== null ? $inviterPreview['nickname'] : '热心用户') ?><?= $rewardCfg['invitee'] > 0 ? '，注册后你会额外获得 ' . $rewardCfg['invitee'] . ' 次' : '' ?></div>
<?php elseif ($rewardCfg['invitee'] > 0): ?>
        <div class="form-text">填了有效邀请码，你会额外获得 <?= $rewardCfg['invitee'] ?> 次答题额度</div>
<?php endif; ?>
      </div>
<?php endif; ?>

      <button type="submit" class="btn-block-ink">注册并登录</button>
    </form>

    <div class="auth-foot">已有账号？<a href="/login.php">直接登录</a></div>
<?php endif; ?>
  </div>
</div>
<?php if ($regOpen && $verifyOn): ?>
<script>
(function () {
  var btn  = document.getElementById('btn-send-code');
  var hint = document.getElementById('code-hint');
  var csrf = <?= json_encode(csrf_token()) ?>;
  var timer = null, left = 0;

  function setHint(msg, kind) {
    hint.textContent = msg;
    hint.className = 'form-text' + (kind === 'ok' ? ' text-success' : kind === 'err' ? ' text-danger' : '');
  }
  function tick() {
    left--;
    if (left <= 0) {
      clearInterval(timer); timer = null;
      btn.disabled = false; btn.textContent = '获取验证码';
    } else {
      btn.textContent = left + ' 秒后重发';
    }
  }
  btn.addEventListener('click', function () {
    if (btn.disabled) return;
    var p = document.querySelector('[name=email_prefix]').value.trim();
    var s = document.querySelector('[name=email_suffix]').value;
    if (!p) { setHint('请先填写邮箱前缀', 'err'); return; }

    btn.disabled = true;
    btn.textContent = '发送中…';
    var fd = new FormData();
    fd.append('_csrf', csrf);
    fd.append('prefix', p);
    fd.append('suffix', s);

    fetch('/api/send_code.php', { method: 'POST', body: fd, credentials: 'same-origin', headers: { 'X-Requested-With': 'XMLHttpRequest' } })
      .then(function (r) { return r.json().catch(function () { return { ok: false, msg: '服务器返回异常' }; }); })
      .then(function (j) {
        if (j.ok) {
          setHint(j.msg || '验证码已发送', 'ok');
          left = 60;
          btn.textContent = left + ' 秒后重发';
          timer = setInterval(tick, 1000);
        } else {
          btn.disabled = false;
          btn.textContent = '获取验证码';
          setHint(j.msg || '发送失败', 'err');
        }
      })
      .catch(function () {
        btn.disabled = false;
        btn.textContent = '获取验证码';
        setHint('网络错误，请重试', 'err');
      });
  });
})();
</script>
<?php endif; ?>
</body>
</html>