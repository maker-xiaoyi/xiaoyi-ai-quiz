<?php
require_once __DIR__ . '/../includes/layout.php';
require_once __DIR__ . '/../includes/qnorm.php';
$me  = require_login();
$pdo = db();
$uid = (int)$me['id'];

if (is_post()) {
    csrf_verify();
    $action = post_str('action');

    if ($action === 'add') {
        $title = post_str('title');
        $answer = post_str('answer');
        $options = post_str('options');
        $qtype = post_str('qtype', 'single');
        $shared = !empty($_POST['shared']) ? 1 : 0;

        if ($title === '') {
            flash_set('题干不能为空', 'danger');
        } elseif ($answer === '') {
            flash_set('答案不能为空', 'danger');
        } else {
            try {
                $id = question_save($pdo, $uid, $title, $answer, $options, $qtype, 'manual', $shared);
                flash_set($id ? '题目已保存' : '题干内容为空，无法保存', $id ? 'ok' : 'danger');
            } catch (Throwable $ex) {
                flash_set('保存失败：' . $ex->getMessage(), 'danger');
            }
        }
        redirect('/console/questions.php');
    }

    if ($action === 'delete') {
        $id = (int)($_POST['id'] ?? 0);
        $pdo->prepare('DELETE FROM questions WHERE id = ? AND user_id = ?')->execute([$id, $uid]);
        flash_set('题目已删除', 'ok');
        redirect('/console/questions.php' . (post_str('back') !== '' ? '?page=' . (int)post_str('back') : ''));
    }

    if ($action === 'share') {
        $id = (int)($_POST['id'] ?? 0);
        $pdo->prepare('UPDATE questions SET shared = IF(shared = 1, 0, 1) WHERE id = ? AND user_id = ?')->execute([$id, $uid]);
        flash_set('共享状态已更新', 'ok');
        redirect('/console/questions.php');
    }

    /* ---- 批量（只能操作自己的题，WHERE 里必须带 user_id） ---- */
    if (strpos($action, 'bulk_') === 0) {
        $ids = post_ids();
        if (!$ids) {
            flash_set('没有选中任何题目', 'danger');
            redirect('/console/questions.php');
        }
        $ph = id_placeholders(count($ids));
        $args = $ids;
        $args[] = $uid;

        if ($action === 'bulk_share_on' || $action === 'bulk_share_off') {
            $v = $action === 'bulk_share_on' ? 1 : 0;
            $st = $pdo->prepare("UPDATE questions SET shared = {$v} WHERE id IN ($ph) AND user_id = ?");
            $st->execute($args);
            flash_set(($v ? '已共享 ' : '已转为私有 ') . $st->rowCount() . ' 道题', 'ok');
        } elseif ($action === 'bulk_delete') {
            $st = $pdo->prepare("DELETE FROM questions WHERE id IN ($ph) AND user_id = ?");
            $st->execute($args);
            flash_set('已删除 ' . $st->rowCount() . ' 道题', 'ok');
        }
        redirect('/console/questions.php');
    }
}

$kw = trim((string)($_GET['kw'] ?? ''));
$page = max(1, (int)($_GET['page'] ?? 1));
$per = per_page();
$where = 'user_id = ?';
$args = [$uid];
if ($kw !== '') {
    $where .= ' AND (title LIKE ? OR answer LIKE ?)';
    $args[] = '%' . $kw . '%';
    $args[] = '%' . $kw . '%';
}

$st = $pdo->prepare('SELECT COUNT(*) FROM questions WHERE ' . $where);
$st->execute($args);
$total = (int)$st->fetchColumn();
$pages = max(1, (int)ceil($total / $per));
$page = min($page, $pages);

$st = $pdo->prepare('SELECT * FROM questions WHERE ' . $where . ' ORDER BY id DESC LIMIT ' . $per . ' OFFSET ' . (($page - 1) * $per));
$st->execute($args);
$rows = $st->fetchAll();

$typeMap = ['single' => '单选', 'multiple' => '多选', 'judge' => '判断', 'fill' => '填空'];

layout_start('我的题库', '/console/questions.php', 'console');
?>
<div class="card" data-bulk="bulk-form">
  <div class="card-header d-flex align-items-center justify-content-between flex-wrap gap-2">
    <span class="card-title-line"><i class="mdi mdi-book-open-variant"></i> 题目列表
      <span class="badge bg-light text-dark ms-1"><?= number_format($total) ?></span>
    </span>
    <div class="d-flex gap-2 flex-wrap">
      <form method="get" class="d-flex gap-2">
        <input type="text" name="kw" class="form-control form-control-sm" placeholder="搜索题干或答案"
               value="<?= e($kw) ?>" style="width:170px;">
        <button class="btn btn-sm btn-outline-secondary" type="submit"><i class="mdi mdi-magnify"></i></button>
      </form>
      <button class="btn btn-dark btn-sm" data-bs-toggle="modal" data-bs-target="#qModal">
        <i class="mdi mdi-plus"></i> 新增题目
      </button>
    </div>
  </div>
  <div class="card-body p-0">
    <div class="bulk-bar" data-bulk-bar hidden>
      <div class="bulk-head">
        <span class="bulk-count">已选 <b data-bulk-count>0</b> 项</span>
        <button type="button" class="btn btn-sm btn-link" data-bulk-clear>取消选择</button>
      </div>
      <div class="bulk-actions">
        <button type="button" class="btn btn-sm btn-outline-secondary" data-bulk-act="bulk_share_on">共享到公共库</button>
        <button type="button" class="btn btn-sm btn-outline-secondary" data-bulk-act="bulk_share_off">转为私有</button>
        <button type="button" class="btn btn-sm btn-outline-danger" data-bulk-act="bulk_delete"
                data-bulk-confirm="确定删除选中的 {n} 道题？删除后无法恢复。">删除</button>
      </div>
    </div>
    <div class="tbl-wrap">
      <table class="table table-hover mb-0">
        <thead>
          <tr><th class="tbl-check"><input type="checkbox" data-bulk-all title="全选"></th><th>ID</th><th>题干</th><th>答案</th><th>类型</th><th>来源</th><th>命中</th><th>公共池</th><th>创建时间</th><th class="tbl-op">操作</th></tr>
        </thead>
        <tbody>
<?php if (!$rows): ?>
          <tr><td colspan="10">
            <div class="empty-state">
              <i class="mdi mdi-book-open-page-variant-outline"></i>
              题库还是空的<br>
              <span style="font-size:13px;">可以手动新增题目，也可以等 AI 答完自动入库</span>
            </div>
          </td></tr>
<?php else: foreach ($rows as $r): ?>
          <tr>
            <td class="tbl-check"><input type="checkbox" class="row-check" name="ids[]" value="<?= (int)$r['id'] ?>" form="bulk-form"></td>
            <td><?= (int)$r['id'] ?></td>
            <td><?= e($r['title']) ?></td>
            <td><strong><?= e(answer_text((string)$r['answer'], $r['options'], (string)($r['qtype'] ?? ''))) ?></strong></td>
            <td><?= e($typeMap[$r['qtype']] ?? $r['qtype']) ?></td>
            <td>
<?php
    $srcMap = ['manual' => '手动', 'import' => '导入', 'ai' => 'AI'];
    echo e($srcMap[$r['source']] ?? $r['source']);
?>
            </td>
            <td><?= (int)$r['hit_count'] ?></td>
            <td>
<?php if ((int)$r['shared'] === 1): ?>
              <span class="badge bg-success">已共享</span>
<?php else: ?>
              <span class="badge bg-secondary">私有</span>
<?php endif; ?>
            </td>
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
                      <button type="submit" class="dropdown-item"><?= (int)$r['shared'] === 1 ? '改为私有' : '共享到公共池' ?></button>
                    </form>
                  </li>
                  <li>
                    <form method="post" class="m-0">
                      <?= csrf_field() ?>
                      <input type="hidden" name="action" value="delete">
                      <input type="hidden" name="id" value="<?= (int)$r['id'] ?>">
                      <input type="hidden" name="back" value="<?= $page ?>">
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
      <a class="btn btn-outline-secondary <?= $page <= 1 ? 'disabled' : '' ?>"
         href="?page=<?= max(1, $page - 1) ?>&kw=<?= urlencode($kw) ?>">上一页</a>
      <a class="btn btn-outline-secondary <?= $page >= $pages ? 'disabled' : '' ?>"
         href="?page=<?= min($pages, $page + 1) ?>&kw=<?= urlencode($kw) ?>">下一页</a>
    </div>
  </div>
<?php endif; ?>
</div>

<!-- 新增题目弹窗 -->
<div class="modal fade" id="qModal" tabindex="-1" aria-hidden="true">
  <div class="modal-dialog modal-dialog-centered modal-lg modal-dialog-scrollable">
    <form class="modal-content" method="post">
      <?= csrf_field() ?>
      <input type="hidden" name="action" value="add">
      <div class="modal-header">
        <h5 class="modal-title">新增题目</h5>
        <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="关闭"></button>
      </div>
      <div class="modal-body">
        <div class="mb-3">
          <label class="form-label">题干 <span class="text-danger">*</span></label>
          <textarea name="title" class="form-control" rows="3" placeholder="把题目原文粘进来，不用管格式" required></textarea>
        </div>
        <div class="mb-3">
          <label class="form-label">选项</label>
          <textarea name="options" class="form-control" rows="3" placeholder="可选，一行一个，例如：&#10;A. 第一个选项&#10;B. 第二个选项"></textarea>
        </div>
        <div class="row g-3">
          <div class="col-12 col-sm-6">
            <label class="form-label">题型</label>
            <select name="qtype" class="form-select">
              <option value="single">单选</option>
              <option value="multiple">多选</option>
              <option value="judge">判断</option>
              <option value="fill">填空</option>
            </select>
          </div>
          <div class="col-12 col-sm-6">
            <label class="form-label">答案 <span class="text-danger">*</span></label>
            <input type="text" name="answer" class="form-control" placeholder="选择题填 A 或 A#C，其他填文本" required>
          </div>
        </div>
        <div class="form-check mt-3">
          <input class="form-check-input" type="checkbox" name="shared" id="q-shared" value="1" checked>
          <label class="form-check-label" for="q-shared" style="font-size:13.5px;">
            共享到公共题库池<span class="text-muted">（其他用户也能命中这道题，可换取更高额度）</span>
          </label>
        </div>
      </div>
      <div class="modal-footer">
        <button type="button" class="btn btn-light" data-bs-dismiss="modal">取消</button>
        <button type="submit" class="btn btn-dark">保存</button>
      </div>
    </form>
  </div>
</div>
<?php layout_end(); ?>