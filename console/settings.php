<?php
require_once __DIR__ . '/../includes/layout.php';
$me  = require_login();
$pdo = db();
$uid = (int)$me['id'];

if (is_post()) {
    csrf_verify();
    $action = post_str('action');

    if ($action === 'profile') {
        $nick  = post_str('nickname');
        $email = post_str('email');
        if ($email !== '' && !filter_var($email, FILTER_VALIDATE_EMAIL)) {
            flash_set('邮箱格式不正确', 'danger');
        } else {
            $st = $pdo->prepare('SELECT id FROM users WHERE email <> "" AND email = ? AND id <> ? LIMIT 1');
            $st->execute([$email, $uid]);
            if ($email !== '' && $st->fetch()) {
                flash_set('该邮箱已被其他账号使用', 'danger');
            } else {
                $pdo->prepare('UPDATE users SET nickname = ?, email = ? WHERE id = ?')
                    ->execute([$nick !== '' ? $nick : $me['username'], $email !== '' ? $email : null, $uid]);
                flash_set('资料已更新', 'ok');
            }
        }
        redirect('/console/settings.php');
    }

    if ($action === 'password') {
        $old  = (string)($_POST['old_password'] ?? '');
        $pass = (string)($_POST['password'] ?? '');
        $pass2 = (string)($_POST['password2'] ?? '');

        if (!password_verify($old, $me['password_hash'])) {
            flash_set('当前密码不正确', 'danger');
        } elseif (mb_strlen($pass) < 6) {
            flash_set('新密码至少 6 位', 'danger');
        } elseif ($pass !== $pass2) {
            flash_set('两次输入的新密码不一致', 'danger');
        } else {
            $pdo->prepare('UPDATE users SET password_hash = ? WHERE id = ?')
                ->execute([password_hash($pass, PASSWORD_DEFAULT), $uid]);
            remember_revoke_all($uid);
            remember_issue($uid); // 当前设备重新绑定
            flash_set('密码已修改，其他设备的自动登录已失效', 'ok');
        }
        redirect('/console/settings.php');
    }

    /* AI 答题存储位置：私人 / 公共 */
    if ($action === 'share_pref') {
        $pref = post_str('ai_share_pref') === 'public' ? 1 : 0;
        $pdo->prepare('UPDATE users SET ai_share_pref = ? WHERE id = ?')->execute([$pref, $uid]);
        $moved = 0;
        if ($pref === 1) {
            $st = $pdo->prepare("UPDATE questions SET shared = 1 WHERE user_id = ? AND source = 'ai' AND shared = 0");
            $st->execute([$uid]);
            $moved = $st->rowCount();
        }
        flash_set('已保存' . ($moved > 0 ? "，{$moved} 道历史 AI 题已移入公共题库" : ''), 'ok');
        redirect('/console/settings.php');
    }
}

$st = $pdo->prepare('SELECT COUNT(*) FROM questions WHERE user_id = ?');
$st->execute([$uid]);
$qCount = (int)$st->fetchColumn();

layout_start('账号设置', '/console/settings.php', 'console');
?>
<div class="row g-3">
  <div class="col-12 col-lg-6">
    <div class="card mb-3">
      <div class="card-header"><span class="card-title-line"><i class="mdi mdi-account-outline"></i> 基本资料</span></div>
      <div class="card-body">
        <form method="post">
          <?= csrf_field() ?>
          <input type="hidden" name="action" value="profile">
          <div class="mb-3">
            <label class="form-label">用户名</label>
            <input type="text" class="form-control" value="<?= e($me['username']) ?>" disabled>
            <div class="form-text">用户名注册后不可修改。</div>
          </div>
          <div class="mb-3">
            <label class="form-label">昵称</label>
            <input type="text" name="nickname" class="form-control" value="<?= e($me['nickname']) ?>" maxlength="40">
          </div>
          <div class="mb-3">
            <label class="form-label">邮箱</label>
            <input type="email" name="email" class="form-control" value="<?= e($me['email']) ?>" placeholder="可选">
          </div>
          <button type="submit" class="btn btn-dark">保存资料</button>
        </form>
      </div>
    </div>

    <div class="card">
      <div class="card-header"><span class="card-title-line"><i class="mdi mdi-information-outline"></i> 账号信息</span></div>
      <div class="card-body">
        <div class="d-flex justify-content-between py-2 border-bottom" style="font-size:13.5px;">
          <span class="text-muted">注册时间</span><span><?= e(fmt_dt($me['created_at'])) ?></span>
        </div>
        <div class="d-flex justify-content-between py-2 border-bottom" style="font-size:13.5px;">
          <span class="text-muted">我的邀请码</span>
          <span><a href="/console/invite.php" style="font-family:ui-monospace,Menlo,Consolas,monospace;letter-spacing:.5px;"><?= e($me['invite_code'] ?: '—') ?></a></span>
        </div>
        <div class="d-flex justify-content-between py-2 border-bottom" style="font-size:13.5px;">
          <span class="text-muted">注册时用的码</span><span><?= !empty($me['invited_code']) ? e($me['invited_code']) : '—' ?></span>
        </div>
        <div class="d-flex justify-content-between py-2 border-bottom" style="font-size:13.5px;">
          <span class="text-muted">题库题目数</span><span><?= number_format($qCount) ?></span>
        </div>
        <div class="d-flex justify-content-between py-2" style="font-size:13.5px;">
          <span class="text-muted">账号状态</span>
          <span><span class="badge bg-success">正常</span></span>
        </div>
      </div>
    </div>
  </div>

  <div class="col-12 col-lg-6">
    <div class="card mb-3">
      <div class="card-header"><span class="card-title-line"><i class="mdi mdi-heart-outline"></i> AI 答题存储</span></div>
      <div class="card-body">
        <form method="post">
          <?= csrf_field() ?>
          <input type="hidden" name="action" value="share_pref">
          <div class="mb-3" style="font-size:13px;color:#6b7280;line-height:1.85;">
            AI 帮你搜到的新题存在哪里？选「公共题库」其他同学也能搜到，题库就是这样一点点攒起来的。
          </div>
          <div class="form-check mb-2">
            <input class="form-check-input" type="radio" name="ai_share_pref" id="sp-priv" value="private" <?= (string)($me['ai_share_pref'] ?? '') !== '1' ? 'checked' : '' ?>>
            <label class="form-check-label" for="sp-priv" style="font-size:13.5px;">
              存入私人题库 <span style="color:#9ca3af;">（只有我能搜到）</span>
            </label>
          </div>
          <div class="form-check mb-3">
            <input class="form-check-input" type="radio" name="ai_share_pref" id="sp-pub" value="public" <?= (string)($me['ai_share_pref'] ?? '') === '1' ? 'checked' : '' ?>>
            <label class="form-check-label" for="sp-pub" style="font-size:13.5px;">
              存入公共题库 <span style="color:#9ca3af;">（为爱发电，大家共享）</span>
            </label>
          </div>
          <div style="font-size:12px;color:#9ca3af;line-height:1.7;margin:-4px 0 12px;">
            已经存入公共题库的题目会继续共享，改回私人不会撤回。改回私人后，为爱发电弹窗会重新出现。
          </div>
          <button type="submit" class="btn btn-dark">保存</button>
        </form>
      </div>
    </div>

    <div class="card">
      <div class="card-header"><span class="card-title-line"><i class="mdi mdi-lock-reset"></i> 修改密码</span></div>
      <div class="card-body">
        <form method="post">
          <?= csrf_field() ?>
          <input type="hidden" name="action" value="password">
          <div class="mb-3">
            <label class="form-label">当前密码</label>
            <input type="password" name="old_password" class="form-control" autocomplete="current-password" required>
          </div>
          <div class="mb-3">
            <label class="form-label">新密码</label>
            <input type="password" name="password" class="form-control" autocomplete="new-password" placeholder="至少 6 位" required>
          </div>
          <div class="mb-3">
            <label class="form-label">确认新密码</label>
            <input type="password" name="password2" class="form-control" autocomplete="new-password" required>
          </div>
          <div class="alert alert-light border py-2 mb-3" style="font-size:12.5px;color:#6b7280;">
            修改密码后，其他设备上的自动登录会全部失效，需要重新登录。
          </div>
          <button type="submit" class="btn btn-dark">修改密码</button>
        </form>
      </div>
    </div>
  </div>
</div>
<?php layout_end(); ?>