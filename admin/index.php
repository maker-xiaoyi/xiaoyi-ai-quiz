<?php
require_once __DIR__ . '/../includes/layout.php';
$me  = require_admin();
$pdo = db();

$stat = [];
$stat['users']      = (int)$pdo->query('SELECT COUNT(*) FROM users')->fetchColumn();
$stat['users_today']= (int)$pdo->query('SELECT COUNT(*) FROM users WHERE created_at >= CURDATE()')->fetchColumn();
$stat['questions']  = (int)$pdo->query('SELECT COUNT(*) FROM questions')->fetchColumn();
$stat['shared']     = (int)$pdo->query('SELECT COUNT(*) FROM questions WHERE shared = 1')->fetchColumn();
$stat['calls_today']= (int)$pdo->query('SELECT COUNT(*) FROM query_logs WHERE created_at >= CURDATE()')->fetchColumn();
$stat['cost_today'] = (int)$pdo->query('SELECT COALESCE(SUM(cost),0) FROM query_logs WHERE created_at >= CURDATE()')->fetchColumn();
$stat['cards_left'] = (int)$pdo->query('SELECT COUNT(*) FROM cards WHERE status = 0')->fetchColumn();
$stat['credits_all']= (int)$pdo->query('SELECT COALESCE(SUM(credits),0) FROM users')->fetchColumn();

$recentUsers = $pdo->query('SELECT id, username, nickname, credits, status, created_at FROM users ORDER BY id DESC LIMIT 8')->fetchAll();

layout_start('概览', '/admin/index.php', 'admin');
?>
<div class="row g-3 mb-3">
  <div class="col-6 col-lg-3">
    <div class="card h-100"><div class="card-body d-flex align-items-center gap-3">
      <div class="stat-icon bg-primary-light"><i class="mdi mdi-account-multiple-outline text-primary"></i></div>
      <div><div class="stat-num"><?= number_format($stat['users']) ?></div><div class="stat-label">注册用户</div></div>
    </div></div>
  </div>
  <div class="col-6 col-lg-3">
    <div class="card h-100"><div class="card-body d-flex align-items-center gap-3">
      <div class="stat-icon bg-success-light"><i class="mdi mdi-account-plus-outline text-success"></i></div>
      <div><div class="stat-num"><?= number_format($stat['users_today']) ?></div><div class="stat-label">今日新增</div></div>
    </div></div>
  </div>
  <div class="col-6 col-lg-3">
    <div class="card h-100"><div class="card-body d-flex align-items-center gap-3">
      <div class="stat-icon bg-info-light"><i class="mdi mdi-book-open-variant text-info"></i></div>
      <div><div class="stat-num"><?= number_format($stat['questions']) ?></div><div class="stat-label">题库总量</div></div>
    </div></div>
  </div>
  <div class="col-6 col-lg-3">
    <div class="card h-100"><div class="card-body d-flex align-items-center gap-3">
      <div class="stat-icon bg-warning-light"><i class="mdi mdi-swap-horizontal text-warning"></i></div>
      <div><div class="stat-num"><?= number_format($stat['calls_today']) ?></div><div class="stat-label">今日调用</div></div>
    </div></div>
  </div>
</div>

<div class="row g-3">
  <div class="col-12 col-xl-7">
    <div class="card">
      <div class="card-header d-flex align-items-center justify-content-between">
        <span class="card-title-line"><i class="mdi mdi-account-clock-outline"></i> 最近注册</span>
        <a href="/admin/users.php" class="small text-decoration-none">全部用户 <i class="mdi mdi-chevron-right"></i></a>
      </div>
      <div class="card-body p-0">
        <div class="tbl-wrap">
          <table class="table table-hover mb-0">
            <thead><tr><th>ID</th><th>用户名</th><th>昵称</th><th>剩余次数</th><th>状态</th><th>注册时间</th></tr></thead>
            <tbody>
<?php if (!$recentUsers): ?>
              <tr><td colspan="6"><div class="empty-state"><i class="mdi mdi-account-off-outline"></i>还没有用户注册</div></td></tr>
<?php else: foreach ($recentUsers as $u): ?>
              <tr>
                <td><?= (int)$u['id'] ?></td>
                <td><strong><?= e($u['username']) ?></strong></td>
                <td><?= e($u['nickname']) ?></td>
                <td><?= number_format((int)$u['credits']) ?></td>
                <td><?= (int)$u['status'] === 1 ? '<span class="badge bg-success">正常</span>' : '<span class="badge bg-secondary">停用</span>' ?></td>
                <td><?= e(fmt_dt($u['created_at'])) ?></td>
              </tr>
<?php endforeach; endif; ?>
            </tbody>
          </table>
        </div>
      </div>
    </div>
  </div>

  <div class="col-12 col-xl-5">
    <div class="card mb-3">
      <div class="card-header"><span class="card-title-line"><i class="mdi mdi-chart-donut"></i> 运营概览</span></div>
      <div class="card-body">
        <div class="d-flex justify-content-between py-2 border-bottom" style="font-size:13.5px;">
          <span class="text-muted">公共池题目</span><strong><?= number_format($stat['shared']) ?></strong>
        </div>
        <div class="d-flex justify-content-between py-2 border-bottom" style="font-size:13.5px;">
          <span class="text-muted">今日消耗次数</span><strong><?= number_format($stat['cost_today']) ?></strong>
        </div>
        <div class="d-flex justify-content-between py-2 border-bottom" style="font-size:13.5px;">
          <span class="text-muted">未使用卡密</span><strong><?= number_format($stat['cards_left']) ?></strong>
        </div>
        <div class="d-flex justify-content-between py-2" style="font-size:13.5px;">
          <span class="text-muted">全站剩余额度</span><strong><?= number_format($stat['credits_all']) ?></strong>
        </div>
      </div>
    </div>

    <div class="card">
      <div class="card-header"><span class="card-title-line"><i class="mdi mdi-lightning-bolt-outline"></i> 常用操作</span></div>
      <div class="card-body d-grid gap-2">
        <a href="/admin/settings.php?tab=register" class="btn btn-outline-dark btn-sm">邀请设置</a>
        <a href="/admin/cards.php" class="btn btn-outline-dark btn-sm">生成卡密</a>
        <a href="/admin/settings.php" class="btn btn-outline-dark btn-sm">系统设置</a>
      </div>
    </div>
  </div>
</div>
<?php layout_end(); ?>