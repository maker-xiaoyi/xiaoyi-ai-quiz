<?php
require_once __DIR__ . '/../includes/layout.php';
$me  = require_admin();
$pdo = db();

/* ---------- 导出未使用卡密 ---------- */
if (isset($_GET['export'])) {
    $batch = trim((string)($_GET['export'] ?? ''));
    $sql = 'SELECT code, credits, batch FROM cards WHERE status = 0';
    $args = [];
    if ($batch !== '' && $batch !== '1') {
        $sql .= ' AND batch = ?';
        $args[] = $batch;
    }
    $sql .= ' ORDER BY id ASC';
    $st = $pdo->prepare($sql);
    $st->execute($args);
    $list = $st->fetchAll();

    header('Content-Type: text/plain; charset=utf-8');
    header('Content-Disposition: attachment; filename="cards-' . date('Ymd-His') . '.txt"');
    echo "# 小易AI智能题库 · 未使用卡密导出 " . date('Y-m-d H:i:s') . "\n";
    echo "# 格式：卡密\t面额\t批次\n";
    foreach ($list as $c) {
        echo $c['code'] . "\t" . $c['credits'] . "\t" . ($c['batch'] ?: '-') . "\n";
    }
    exit;
}

if (is_post()) {
    csrf_verify();
    $action = post_str('action');

    if ($action === 'create') {
        $count = max(1, min(500, (int)($_POST['count'] ?? 1)));
        $credits = max(1, (int)($_POST['credits'] ?? 1));
        $batch = post_str('batch');
        if ($batch === '') {
            $batch = date('Ymd');
        }

        $created = [];
        $st = $pdo->prepare('INSERT INTO cards (code, credits, batch, status, created_by, created_at) VALUES (?, ?, ?, 0, ?, NOW())');
        for ($i = 0; $i < $count; $i++) {
            for ($try = 0; $try < 5; $try++) {
                $code = gen_code('XY', 12);
                $nice = substr($code, 0, 2) . '-' . substr($code, 2, 4) . '-' . substr($code, 6, 4) . '-' . substr($code, 10, 4);
                try {
                    $st->execute([$nice, $credits, $batch, (int)$me['id']]);
                    $created[] = $nice;
                    break;
                } catch (Throwable $ex) {
                    // 撞码重试
                }
            }
        }
        if ($created) {
            $_SESSION['_new_cards'] = $created;
            flash_set('已生成 ' . count($created) . ' 张卡密，面额 ' . $credits . ' 次', 'ok');
        } else {
            flash_set('生成失败，请重试', 'danger');
        }
        redirect('/admin/cards.php');
    }

    if ($action === 'void') {
        $id = (int)($_POST['id'] ?? 0);
        $pdo->prepare('UPDATE cards SET status = 2 WHERE id = ? AND status = 0')->execute([$id]);
        flash_set('卡密已作废', 'ok');
        redirect('/admin/cards.php');
    }

    /* ---- 批量 ---- */
    if (strpos($action, 'bulk_') === 0) {
        $ids = post_ids();
        if (!$ids) {
            flash_set('没有选中任何卡密', 'danger');
            redirect('/admin/cards.php');
        }
        $ph = id_placeholders(count($ids));
        if ($action === 'bulk_void') {
            // 只作废未使用的（status=0），已使用的跳过
            $st = $pdo->prepare("UPDATE cards SET status = 2 WHERE id IN ($ph) AND status = 0");
            $st->execute($ids);
            $n = $st->rowCount();
            $skip = count($ids) - $n;
            flash_set('已作废 ' . $n . ' 张卡密' . ($skip > 0 ? "，{$skip} 张已使用或已作废，已跳过" : ''), $skip > 0 ? 'warn' : 'ok');
        } elseif ($action === 'bulk_delete') {
            // 未使用(0) 和已作废(2) 都能删；已使用(1) 留着，否则充值记录对不上账
            $st = $pdo->prepare("DELETE FROM cards WHERE id IN ($ph) AND status IN (0, 2)");
            $st->execute($ids);
            $n = $st->rowCount();
            $skip = count($ids) - $n;
            flash_set('已删除 ' . $n . ' 张卡密' . ($skip > 0 ? "，{$skip} 张已使用，保留未删" : ''), $skip > 0 ? 'warn' : 'ok');
        }
        redirect('/admin/cards.php');
    }
}

$newCards = $_SESSION['_new_cards'] ?? null;
unset($_SESSION['_new_cards']);

$fStatus = (string)($_GET['status'] ?? '');
$fBatch  = trim((string)($_GET['batch'] ?? ''));
$where = '1=1';
$args = [];
if ($fStatus !== '') {
    $where .= ' AND c.status = ?';
    $args[] = (int)$fStatus;
}
if ($fBatch !== '') {
    $where .= ' AND c.batch = ?';
    $args[] = $fBatch;
}

$st = $pdo->prepare('SELECT c.*, u.username FROM cards c LEFT JOIN users u ON u.id = c.used_by WHERE ' . $where . ' ORDER BY c.id DESC LIMIT 200');
$st->execute($args);
$rows = $st->fetchAll();

$batches = $pdo->query('SELECT DISTINCT batch FROM cards WHERE batch IS NOT NULL AND batch <> "" ORDER BY batch DESC LIMIT 30')->fetchAll(PDO::FETCH_COLUMN);

layout_start('卡密管理', '/admin/cards.php', 'admin');
?>
<div class="card mb-3" data-bulk="bulk-form">
  <div class="card-header d-flex align-items-center justify-content-between flex-wrap gap-2">
    <span class="card-title-line"><i class="mdi mdi-card-account-details-outline"></i> 卡密列表</span>
    <div class="d-flex gap-2 flex-wrap">
      <a class="btn btn-outline-dark btn-sm" href="?export=<?= urlencode($fBatch) ?>"><i class="mdi mdi-download"></i> 导出未使用</a>
      <button class="btn btn-dark btn-sm" data-bs-toggle="modal" data-bs-target="#cardModal"><i class="mdi mdi-plus"></i> 生成卡密</button>
    </div>
  </div>
  <div class="card-body border-bottom">
    <form method="get" class="d-flex gap-2 flex-wrap align-items-center">
      <select name="status" class="form-select form-select-sm" style="width:130px;">
        <option value="">全部状态</option>
        <option value="0" <?= $fStatus === '0' ? 'selected' : '' ?>>未使用</option>
        <option value="1" <?= $fStatus === '1' ? 'selected' : '' ?>>已使用</option>
        <option value="2" <?= $fStatus === '2' ? 'selected' : '' ?>>已作废</option>
      </select>
      <select name="batch" class="form-select form-select-sm" style="width:150px;">
        <option value="">全部批次</option>
        <?php foreach ($batches as $b): ?>
        <option value="<?= e($b) ?>" <?= $fBatch === $b ? 'selected' : '' ?>><?= e($b) ?></option>
        <?php endforeach; ?>
      </select>
      <button class="btn btn-sm btn-outline-secondary" type="submit">筛选</button>
    </form>
  </div>
  <div class="card-body p-0">
    <div class="bulk-bar" data-bulk-bar hidden>
      <div class="bulk-head">
        <span class="bulk-count">已选 <b data-bulk-count>0</b> 项</span>
        <button type="button" class="btn btn-sm btn-link" data-bulk-clear>取消选择</button>
      </div>
      <div class="bulk-actions">
        <button type="button" class="btn btn-sm btn-outline-secondary" data-bulk-act="bulk_void"
                data-bulk-confirm="确定作废选中的 {n} 张卡密？已使用的会自动跳过。">作废</button>
        <button type="button" class="btn btn-sm btn-outline-danger" data-bulk-act="bulk_delete"
                data-bulk-confirm="确定删除选中的 {n} 张卡密？只能删未使用的，已使用的会跳过。">删除</button>
      </div>
    </div>
    <div class="tbl-wrap">
      <table class="table table-hover mb-0">
        <thead>
          <tr><th class="tbl-check"><input type="checkbox" data-bulk-all title="全选"></th><th>ID</th><th>卡密</th><th>面额</th><th>批次</th><th>状态</th><th>使用者</th><th>使用时间</th><th>创建时间</th><th class="tbl-op">操作</th></tr>
        </thead>
        <tbody>
<?php if (!$rows): ?>
          <tr><td colspan="10"><div class="empty-state"><i class="mdi mdi-card-outline"></i>还没有卡密<br><span style="font-size:13px;">生成后用「导出未使用」拿货，发给买次数的用户</span></div></td></tr>
<?php else: foreach ($rows as $r):
    $st2 = (int)$r['status'];
?>
          <tr>
            <td class="tbl-check"><input type="checkbox" class="row-check" name="ids[]" value="<?= (int)$r['id'] ?>" form="bulk-form"></td>
            <td><?= (int)$r['id'] ?></td>
            <td><code style="font-size:13px;font-weight:600;"><?= e($r['code']) ?></code></td>
            <td><?= (int)$r['credits'] ?> 次</td>
            <td><?= e($r['batch']) ?></td>
            <td>
<?php if ($st2 === 0): ?><span class="badge bg-success">未使用</span>
<?php elseif ($st2 === 1): ?><span class="badge bg-primary">已使用</span>
<?php else: ?><span class="badge bg-secondary">已作废</span><?php endif; ?>
            </td>
            <td><?= $r['username'] ? e($r['username']) : '—' ?></td>
            <td><?= e(fmt_dt($r['used_at'])) ?></td>
            <td><?= e(fmt_dt($r['created_at'])) ?></td>
            <td class="tbl-op">
<?php if ($st2 === 0): ?>
              <div class="dropdown">
                <button class="btn btn-sm btn-outline-secondary" data-bs-toggle="dropdown">⋯</button>
                <ul class="dropdown-menu dropdown-menu-end">
                  <li><button class="dropdown-item" data-copy="<?= e($r['code']) ?>">复制卡密</button></li>
                  <li>
                    <form method="post" class="m-0">
                      <?= csrf_field() ?>
                      <input type="hidden" name="action" value="void">
                      <input type="hidden" name="id" value="<?= (int)$r['id'] ?>">
                      <button type="submit" class="dropdown-item text-danger" data-confirm="作废后该卡密无法再兑换，确定？">作废</button>
                    </form>
                  </li>
                </ul>
              </div>
<?php else: ?>
              <span class="text-muted" style="font-size:12.5px;">—</span>
<?php endif; ?>
            </td>
          </tr>
<?php endforeach; endif; ?>
        </tbody>
      </table>
    </div>
    <form method="post" id="bulk-form" class="d-none">
      <?= csrf_field() ?>
      <input type="hidden" name="action" value="">
      <input type="hidden" name="ids_json" value="">
    </form>
  </div>
</div>

<div class="modal fade" id="cardModal" tabindex="-1" aria-hidden="true">
  <div class="modal-dialog modal-dialog-centered">
    <form class="modal-content" method="post">
      <?= csrf_field() ?>
      <input type="hidden" name="action" value="create">
      <div class="modal-header">
        <h5 class="modal-title">生成卡密</h5>
        <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="关闭"></button>
      </div>
      <div class="modal-body">
        <div class="row g-3">
          <div class="col-6">
            <label class="form-label">生成数量</label>
            <input type="number" name="count" class="form-control" value="10" min="1" max="500">
          </div>
          <div class="col-6">
            <label class="form-label">每张面额（次）</label>
            <input type="number" name="credits" class="form-control" value="100" min="1">
          </div>
          <div class="col-12">
            <label class="form-label">批次备注</label>
            <input type="text" name="batch" class="form-control" placeholder="默认今天日期，例如 2026年11月" maxlength="40">
            <div class="form-text">同批次可以一起筛选、一起导出。</div>
          </div>
        </div>
      </div>
      <div class="modal-footer">
        <button type="button" class="btn btn-light" data-bs-dismiss="modal">取消</button>
        <button type="submit" class="btn btn-dark">生成</button>
      </div>
    </form>
  </div>
</div>

<?php if ($newCards): ?>
<div class="modal fade" id="newCardsModal" tabindex="-1" aria-hidden="true">
  <div class="modal-dialog modal-dialog-centered modal-dialog-scrollable">
    <div class="modal-content">
      <div class="modal-header">
        <h5 class="modal-title"><i class="mdi mdi-check-circle-outline text-success"></i> 已生成 <?= count($newCards) ?> 张卡密</h5>
        <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="关闭"></button>
      </div>
      <div class="modal-body">
        <textarea class="form-control" rows="10" readonly style="font-family:monospace;font-size:13px;"><?= e(implode("\n", $newCards)) ?></textarea>
      </div>
      <div class="modal-footer">
        <button type="button" class="btn btn-outline-dark" data-copy="<?= e(implode("\n", $newCards)) ?>">全部复制</button>
        <button type="button" class="btn btn-dark" data-bs-dismiss="modal">完成</button>
      </div>
    </div>
  </div>
</div>
<?php endif; ?>
<?php layout_end($newCards ? "document.addEventListener('DOMContentLoaded',function(){new bootstrap.Modal(document.getElementById('newCardsModal')).show();});" : ''); ?>