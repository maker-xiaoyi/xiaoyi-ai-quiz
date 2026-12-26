<?php
require_once __DIR__ . '/../includes/layout.php';
$me  = require_login();
$pdo = db();
$uid = (int)$me['id'];

if (is_post()) {
    csrf_verify();
    $code = strtoupper(post_str('code'));

    if ($code === '') {
        flash_set('请输入卡密', 'warn');
        redirect('/console/recharge.php');
    }

    try {
        $pdo->beginTransaction();

        $st = $pdo->prepare('SELECT * FROM cards WHERE code = ? FOR UPDATE');
        $st->execute([$code]);
        $card = $st->fetch();

        if (!$card) {
            throw new RuntimeException('卡密不存在，请检查是否输错');
        }
        if ((int)$card['status'] === 2) {
            throw new RuntimeException('该卡密已被作废');
        }
        if ((int)$card['status'] === 1) {
            throw new RuntimeException('该卡密已被使用');
        }

        $face = (int)$card['credits'];
        if ($face <= 0) {
            throw new RuntimeException('卡密面额异常，请联系管理员');
        }

        $st = $pdo->prepare('SELECT credits FROM users WHERE id = ? FOR UPDATE');
        $st->execute([$uid]);
        $cur = (int)$st->fetchColumn();
        $new = $cur + $face;

        $pdo->prepare('UPDATE cards SET status = 1, used_by = ?, used_at = NOW() WHERE id = ?')
            ->execute([$uid, $card['id']]);
        $pdo->prepare('UPDATE users SET credits = ?, credits_total = credits_total + ? WHERE id = ?')
            ->execute([$new, $face, $uid]);
        $pdo->prepare('INSERT INTO credit_logs (user_id, delta, balance, type, ref, remark, created_at) VALUES (?, ?, ?, ?, ?, ?, NOW())')
            ->execute([$uid, $face, $new, 'card', $card['code'], '卡密充值']);

        $pdo->commit();
        flash_set('充值成功，增加 ' . $face . ' 次额度', 'ok');
    } catch (Throwable $ex) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        flash_set($ex->getMessage(), 'danger');
    }
    redirect('/console/recharge.php');
}

$st = $pdo->prepare('SELECT * FROM credit_logs WHERE user_id = ? ORDER BY id DESC LIMIT 30');
$st->execute([$uid]);
$logs = $st->fetchAll();

$plans       = recharge_plans();
$purchase  = setting('purchase_url', '');
$contactQq = setting('contact_qq', '');
$contactNote = setting('contact_note', '');

$typeMap = ['register' => ['注册赠送', 'success'], 'card' => ['卡密充值', 'primary'], 'ai' => ['AI 扣次', 'warning'], 'admin' => ['后台调整', 'info'], 'refund' => ['退还', 'secondary']];

layout_start('充值续费', '/console/recharge.php', 'console');
?>
<div class="row g-3">
  <div class="col-12 col-lg-5">
    <div class="card mb-3">
      <div class="card-body text-center py-4">
        <div style="font-size:12.5px;color:#8a9099;letter-spacing:.5px;">当前剩余次数</div>
        <div style="font-size:38px;font-weight:800;line-height:1.2;margin:6px 0;"><?= number_format((int)$me['credits']) ?></div>
        <div style="font-size:12.5px;color:#8a9099;">累计获得 <?= number_format((int)$me['credits_total']) ?> 次</div>
      </div>
    </div>

<?php if ($plans): ?>
    <div class="card mb-3">
      <div class="card-header"><span class="card-title-line"><i class="mdi mdi-tag-multiple-outline"></i> 充值套餐</span></div>
      <div class="card-body pt-2 pb-3">
        <div class="row g-2">
<?php foreach ($plans as $pl):
    $priceTxt = rtrim(rtrim(number_format((float)$pl['price'], 2, '.', ''), '0'), '.');
    $dec      = ((float)$pl['unit'] < 0.0001) ? 5 : 4;
    $unitTxt  = number_format((float)$pl['unit'], $dec, '.', '');
?>
          <div class="col-12">
            <div class="plan-box">
              <div class="plan-head">
                <div class="plan-price"><span class="plan-cur">¥</span><?= e($priceTxt) ?></div>
                <div class="plan-meta">
                  <div class="plan-times"><?= number_format((int)$pl['times']) ?> 次</div>
                  <div class="plan-unit">约 ¥<?= e($unitTxt) ?> / 次</div>
                </div>
              </div>
<?php if (($pl['desc'] ?? '') !== ''): ?>
              <div class="plan-desc"><?= e($pl['desc']) ?></div>
<?php endif; ?>
            </div>
          </div>
<?php endforeach; ?>
        </div>
      </div>
    </div>
<?php endif; ?>

    <div class="card mb-3">
      <div class="card-header"><span class="card-title-line"><i class="mdi mdi-ticket-confirmation-outline"></i> 卡密兑换</span></div>
      <div class="card-body">
        <form method="post">
          <?= csrf_field() ?>
          <label class="form-label">输入卡密</label>
          <input type="text" name="code" class="form-control mb-2" placeholder="例如 XYABCD-EFGHJK-LMNP"
                 style="font-family:monospace;letter-spacing:1px;text-transform:uppercase;" autocomplete="off" required>
          <button type="submit" class="btn btn-dark w-100">兑换并到账</button>
        </form>
      </div>
    </div>

    <div class="card">
      <div class="card-header"><span class="card-title-line"><i class="mdi mdi-cart-outline"></i> 购买次数</span></div>
      <div class="card-body">
<?php if ($purchase !== ''): ?>
        <a href="<?= e($purchase) ?>" target="_blank" rel="noopener" class="btn btn-dark w-100 mb-2">
          <i class="mdi mdi-open-in-new"></i> 前往购买页面
        </a>
<?php endif; ?>
<?php if ($contactQq !== ''): ?>
        <div class="d-flex align-items-center justify-content-between border rounded px-3 py-2 mb-2" style="font-size:13.5px;">
          <span class="text-muted">客服 QQ</span>
          <span>
            <strong><?= e($contactQq) ?></strong>
            <button class="btn btn-sm btn-link p-0 ms-1" data-copy="<?= e($contactQq) ?>" style="font-size:12px;">复制</button>
          </span>
        </div>
<?php endif; ?>
<?php if ($purchase === '' && $contactQq === ''): ?>
        <div class="text-muted text-center py-3" style="font-size:13px;">管理员还没有配置购买方式</div>
<?php endif; ?>
<?php if ($contactNote !== ''): ?>
        <div class="text-muted mt-2" style="font-size:12.5px;line-height:1.7;"><?= nl2br(e($contactNote)) ?></div>
<?php endif; ?>
      </div>
    </div>
  </div>

  <div class="col-12 col-lg-7">
    <div class="card">
      <div class="card-header"><span class="card-title-line"><i class="mdi mdi-history"></i> 次数流水</span></div>
      <div class="card-body p-0">
        <div class="tbl-wrap">
          <table class="table table-hover mb-0">
            <thead>
              <tr><th>时间</th><th>类型</th><th>变动</th><th>余额</th><th>备注</th></tr>
            </thead>
            <tbody>
<?php if (!$logs): ?>
              <tr><td colspan="5">
                <div class="empty-state">
                  <i class="mdi mdi-receipt-text-outline"></i>
                  暂时没有次数记录
                </div>
              </td></tr>
<?php else: foreach ($logs as $lg):
    $t = $typeMap[$lg['type']] ?? [$lg['type'], 'secondary'];
    $delta = (int)$lg['delta'];
?>
              <tr>
                <td><?= e(fmt_dt($lg['created_at'])) ?></td>
                <td><span class="badge bg-<?= $t[1] ?>"><?= e($t[0]) ?></span></td>
                <td style="font-weight:600;color:<?= $delta >= 0 ? '#1a7f4b' : '#c0392b' ?>;">
                  <?= $delta >= 0 ? '+' : '' ?><?= $delta ?>
                </td>
                <td><?= number_format((int)$lg['balance']) ?></td>
                <td class="text-muted"><?= e($lg['remark']) ?></td>
              </tr>
<?php endforeach; endif; ?>
            </tbody>
          </table>
        </div>
      </div>
    </div>
  </div>
</div>
<?php layout_end(); ?>