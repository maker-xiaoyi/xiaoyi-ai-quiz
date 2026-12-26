<?php
require_once __DIR__ . '/../includes/layout.php';
$me = require_login();
$pdo = db();

$qTotal = (int)$pdo->query('SELECT COUNT(*) FROM questions WHERE user_id = ' . (int)$me['id'])->fetchColumn();
$qShared = (int)$pdo->query('SELECT COUNT(*) FROM questions WHERE user_id = ' . (int)$me['id'] . ' AND shared = 1')->fetchColumn();

$st = $pdo->prepare('SELECT COUNT(*) AS c, COALESCE(SUM(cost),0) AS cost,
                            SUM(hit_level IN ("exact","similar")) AS hit
                     FROM query_logs WHERE user_id = ? AND created_at >= CURDATE()');
$st->execute([$me['id']]);
$today = $st->fetch();
$todayCalls = (int)$today['c'];
$todayCost  = (int)$today['cost'];
$todayHit   = (int)$today['hit'];
$hitRate    = $todayCalls > 0 ? round($todayHit * 100 / $todayCalls) : 0;

$st = $pdo->prepare('SELECT * FROM query_logs WHERE user_id = ? ORDER BY id DESC LIMIT 8');
$st->execute([$me['id']]);
$logs = $st->fetchAll();

layout_start('概览', '/console/index.php', 'console');
?>
<div class="row g-3 mb-3">
  <div class="col-6 col-lg-3">
    <div class="card h-100">
      <div class="card-body d-flex align-items-center gap-3">
        <div class="stat-icon bg-warning-light"><i class="mdi mdi-diamond-stone text-warning"></i></div>
        <div><div class="stat-num"><?= number_format((int)$me['credits']) ?></div><div class="stat-label">剩余次数</div></div>
      </div>
    </div>
  </div>
  <div class="col-6 col-lg-3">
    <div class="card h-100">
      <div class="card-body d-flex align-items-center gap-3">
        <div class="stat-icon bg-primary-light"><i class="mdi mdi-book-open-variant text-primary"></i></div>
        <div><div class="stat-num"><?= number_format($qTotal) ?></div><div class="stat-label">已收录题目</div></div>
      </div>
    </div>
  </div>
  <div class="col-6 col-lg-3">
    <div class="card h-100">
      <div class="card-body d-flex align-items-center gap-3">
        <div class="stat-icon bg-info-light"><i class="mdi mdi-swap-horizontal text-info"></i></div>
        <div><div class="stat-num"><?= number_format($todayCalls) ?></div><div class="stat-label">今日调用</div></div>
      </div>
    </div>
  </div>
  <div class="col-6 col-lg-3">
    <div class="card h-100">
      <div class="card-body d-flex align-items-center gap-3">
        <div class="stat-icon bg-success-light"><i class="mdi mdi-target text-success"></i></div>
        <div><div class="stat-num"><?= $hitRate ?>%</div><div class="stat-label">今日题库命中率</div></div>
      </div>
    </div>
  </div>
</div>

<?php if ((int)$me['credits'] <= 0): ?>
<div class="alert alert-warning d-flex align-items-center justify-content-between flex-wrap gap-2">
  <span><i class="mdi mdi-alert-circle-outline"></i> 剩余次数已用完，AI 兜底会停止工作。题库命中的题不受影响。</span>
  <a href="/console/recharge.php" class="btn btn-sm btn-dark">去充值</a>
</div>
<?php endif; ?>

<div class="row g-3">
  <div class="col-12 col-xl-7">
    <div class="card">
      <div class="card-header d-flex align-items-center justify-content-between">
        <span class="card-title-line"><i class="mdi mdi-history"></i> 最近调用</span>
        <a href="/console/questions.php" class="small text-decoration-none">查看题库 <i class="mdi mdi-chevron-right"></i></a>
      </div>
      <div class="card-body p-0">
        <div class="tbl-wrap">
          <table class="table table-hover mb-0">
            <thead>
              <tr><th>时间</th><th>题目</th><th>命中方式</th><th>扣次</th><th>耗时</th></tr>
            </thead>
            <tbody>
<?php if (!$logs): ?>
              <tr><td colspan="5">
                <div class="empty-state">
                  <i class="mdi mdi-inbox-outline"></i>
                  还没有调用记录<br>
                  <span style="font-size:13px;">配好密钥、接上脚本后，这里会显示每次查询的命中情况</span>
                </div>
              </td></tr>
<?php else: foreach ($logs as $lg):
    $map = ['exact' => ['精确命中', 'success'], 'similar' => ['相似命中', 'info'], 'ai' => ['AI 作答', 'warning'], 'miss' => ['未命中', 'secondary']];
    $lv = $map[$lg['hit_level']] ?? ['未知', 'secondary'];
?>
              <tr>
                <td><?= e(fmt_dt($lg['created_at'])) ?></td>
                <td><?= e($lg['title']) ?></td>
                <td><span class="badge bg-<?= $lv[1] ?>"><?= $lv[0] ?></span></td>
                <td><?= (int)$lg['cost'] ?></td>
                <td><?= (int)$lg['ms'] ?> ms</td>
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
      <div class="card-header"><span class="card-title-line"><i class="mdi mdi-rocket-launch-outline"></i> 快速开始</span></div>
      <div class="card-body">
        <ol class="ps-3 mb-0" style="font-size:13.5px;line-height:2;">
          <li>到 <a href="/console/keys.php">API 密钥</a> 新建一条密钥</li>
          <li>复制接口地址和密钥，填进答题脚本</li>
          <li>脚本识别不出的题会自动来这里查答案</li>
        </ol>
      </div>
    </div>
    <div class="card">
      <div class="card-header"><span class="card-title-line"><i class="mdi mdi-database-cog-outline"></i> 题库概况</span></div>
      <div class="card-body">
        <div class="d-flex justify-content-between py-2 border-bottom" style="font-size:13.5px;">
          <span class="text-muted">私有题目</span><strong><?= number_format($qTotal - $qShared) ?></strong>
        </div>
        <div class="d-flex justify-content-between py-2 border-bottom" style="font-size:13.5px;">
          <span class="text-muted">已共享到公共池</span><strong><?= number_format($qShared) ?></strong>
        </div>
        <div class="d-flex justify-content-between py-2" style="font-size:13.5px;">
          <span class="text-muted">今日消耗次数</span><strong><?= number_format($todayCost) ?></strong>
        </div>
        <a href="/console/questions.php" class="btn btn-outline-dark btn-sm w-100 mt-2">管理我的题库</a>
      </div>
    </div>
  </div>
</div>
<?php layout_end(); ?>