<?php
require_once __DIR__ . '/../includes/layout.php';
$me  = require_admin();
$pdo = db();

if (is_post()) {
    csrf_verify();
    $action = post_str('action');
    if ($action === 'delete') {
        $id = (int)($_POST['id'] ?? 0);
        $pdo->prepare('DELETE FROM questions WHERE id = ?')->execute([$id]);
        flash_set('题目已删除', 'ok');
        redirect('/admin/questions.php');
    }
    if ($action === 'share') {
        $id = (int)($_POST['id'] ?? 0);
        $pdo->prepare('UPDATE questions SET shared = IF(shared = 1, 0, 1) WHERE id = ?')->execute([$id]);
        flash_set('共享状态已更新', 'ok');
        redirect('/admin/questions.php');
    }

    /* ---- 批量 ---- */
    if (strpos($action, 'bulk_') === 0) {
        $ids = post_ids();
        if (!$ids) {
            flash_set('没有选中任何题目', 'danger');
            redirect('/admin/questions.php');
        }
        $ph = id_placeholders(count($ids));
        if ($action === 'bulk_share_on') {
            $pdo->prepare("UPDATE questions SET shared = 1 WHERE id IN ($ph)")->execute($ids);
            flash_set('已将 ' . count($ids) . ' 道题加入公共池', 'ok');
        } elseif ($action === 'bulk_share_off') {
            $pdo->prepare("UPDATE questions SET shared = 0 WHERE id IN ($ph)")->execute($ids);
            flash_set('已将 ' . count($ids) . ' 道题移出公共池', 'ok');
        } elseif ($action === 'bulk_delete') {
            $pdo->prepare("DELETE FROM questions WHERE id IN ($ph)")->execute($ids);
            flash_set('已删除 ' . count($ids) . ' 道题', 'ok');
        }
        redirect('/admin/questions.php');
    }
}

$kw    = trim((string)($_GET['kw'] ?? ''));
$scope = (string)($_GET['scope'] ?? '');
$page  = max(1, (int)($_GET['page'] ?? 1));
$per   = per_page();

$where = '1=1';
$args  = [];
if ($kw !== '') {
    $where .= ' AND (q.title LIKE ? OR q.answer LIKE ?)';
    $like = '%' . $kw . '%';
    $args[] = $like;
    $args[] = $like;
}
if ($scope === 'shared') {
    $where .= ' AND q.shared = 1';
}

$st = $pdo->prepare('SELECT COUNT(*) FROM questions q WHERE ' . $where);
$st->execute($args);
$total = (int)$st->fetchColumn();
$pages = max(1, (int)ceil($total / $per));
$page  = min($page, $pages);

$st = $pdo->prepare('SELECT q.*, u.username FROM questions q LEFT JOIN users u ON u.id = q.user_id WHERE ' . $where . ' ORDER BY q.id DESC LIMIT ' . $per . ' OFFSET ' . (($page - 1) * $per));
$st->execute($args);
$rows = $st->fetchAll();

$typeMap = ['single' => '单选', 'multiple' => '多选', 'judge' => '判断', 'fill' => '填空'];

layout_start('题库管理', '/admin/questions.php', 'admin');
?>

<div class="card" data-bulk="bulk-form">
  <div class="card-header d-flex align-items-center justify-content-between flex-wrap gap-2">
    <span class="card-title-line"><i class="mdi mdi-book-open-variant"></i> 全站题库
      <span class="badge bg-light text-dark ms-1"><?= number_format($total) ?></span>
    </span>
    <form method="get" class="d-flex gap-2 flex-wrap">
      <select name="scope" class="form-select form-select-sm" style="width:120px;">
        <option value="">全部</option>
        <option value="shared" <?= $scope === 'shared' ? 'selected' : '' ?>>仅公共池</option>
      </select>
      <input type="text" name="kw" class="form-control form-control-sm" placeholder="题干 / 答案" value="<?= e($kw) ?>" style="width:160px;">
      <button class="btn btn-sm btn-outline-secondary" type="submit"><i class="mdi mdi-magnify"></i></button>
    </form>
  </div>
  <div class="card-body p-0">
    <div class="bulk-bar" data-bulk-bar hidden>
      <div class="bulk-head">
        <span class="bulk-count">已选 <b data-bulk-count>0</b> 项</span>
        <button type="button" class="btn btn-sm btn-link" data-bulk-clear>取消选择</button>
      </div>
      <div class="bulk-actions">
        <button type="button" class="btn btn-sm btn-outline-secondary" data-bulk-act="bulk_share_on">加入公共池</button>
        <button type="button" class="btn btn-sm btn-outline-secondary" data-bulk-act="bulk_share_off">移出公共池</button>
        <button type="button" class="btn btn-sm btn-outline-danger"
                data-bulk-act="bulk_delete"
                data-bulk-confirm="确定删除选中的 {n} 道题？删除后无法恢复。">删除</button>
      </div>
    </div>
    <div class="tbl-wrap">
      <table class="table table-hover mb-0">
        <thead>
          <tr><th class="tbl-check"><input type="checkbox" data-bulk-all title="全选"></th><th>ID</th><th>题干</th><th>答案</th><th>类型</th><th>归属用户</th><th>来源</th><th>命中</th><th>公共池</th><th>创建时间</th><th class="tbl-op">操作</th></tr>
        </thead>
        <tbody>
<?php if (!$rows): ?>
          <tr><td colspan="11"><div class="empty-state"><i class="mdi mdi-book-open-blank-variant"></i>题库为空<br><span style="font-size:13px;">用户可以自己录入，或者等 AI 作答后自动入库</span></div></td></tr>
<?php else: foreach ($rows as $r): ?>
          <tr>
            <td class="tbl-check"><input type="checkbox" class="row-check" name="ids[]" value="<?= (int)$r['id'] ?>" form="bulk-form"></td>
            <td><?= (int)$r['id'] ?></td>
            <td><?= e($r['title']) ?></td>
            <td><strong><?= e($r['answer']) ?></strong></td>
            <td><?= e($typeMap[$r['qtype']] ?? $r['qtype']) ?></td>
            <td><?= $r['username'] ? e($r['username']) : '<span class="text-muted">公共</span>' ?></td>
            <td><?= e(['manual' => '手动', 'import' => '导入', 'ai' => 'AI'][$r['source']] ?? $r['source']) ?></td>
            <td><?= (int)$r['hit_count'] ?></td>
            <td><?= (int)$r['shared'] === 1 ? '<span class="badge bg-success">是</span>' : '<span class="badge bg-secondary">否</span>' ?></td>
            <td><?= e(fmt_dt($r['created_at'])) ?></td>
            <td class="tbl-op">
              <div class="dropdown">
                <button class="btn btn-sm btn-outline-secondary" data-bs-toggle="dropdown">⋯</button>
                <ul class="dropdown-menu dropdown-menu-end">
                  <li>
                    <form method="post" class="m-0">
                      <?= csrf_field() ?>
                      <input type="hidden" name="action" value="share">
                      <input type="hidden" name="id" value="<?= (int)$r['id'] ?>">
                      <button type="submit" class="dropdown-item"><?= (int)$r['shared'] === 1 ? '移出公共池' : '加入公共池' ?></button>
                    </form>
                  </li>
                  <li>
                    <form method="post" class="m-0">
                      <?= csrf_field() ?>
                      <input type="hidden" name="action" value="delete">
                      <input type="hidden" name="id" value="<?= (int)$r['id'] ?>">
                      <button type="submit" class="dropdown-item text-danger" data-confirm="确定删除这道题？">删除</button>
                    </form>
                  </li>
                </ul>
              </div>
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
<?php if ($total > 0): ?>
  <div class="card-footer d-flex align-items-center justify-content-between flex-wrap gap-2">
    <div class="d-flex align-items-center gap-2 flex-wrap">
      <span class="text-muted" style="font-size:12.5px;">共 <?= number_format($total) ?> 条 · 第 <?= $page ?> / <?= $pages ?> 页</span>
      <?= per_page_select($per) ?>
    </div>
    <div class="btn-group btn-group-sm page-nav">
      <a class="btn btn-outline-secondary <?= $page <= 1 ? 'disabled' : '' ?>" href="?page=<?= max(1, $page - 1) ?>&kw=<?= urlencode($kw) ?>&scope=<?= urlencode($scope) ?>">上一页</a>
      <a class="btn btn-outline-secondary <?= $page >= $pages ? 'disabled' : '' ?>" href="?page=<?= min($pages, $page + 1) ?>&kw=<?= urlencode($kw) ?>&scope=<?= urlencode($scope) ?>">下一页</a>
    </div>
  </div>
<?php endif; ?>
</div>
<?php layout_end(); ?>