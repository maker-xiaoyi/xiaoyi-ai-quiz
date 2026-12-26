<?php
require_once __DIR__ . '/../includes/layout.php';
$me  = require_login();
$pdo = db();
$uid = (int)$me['id'];

$keep = search_log_keep();

/* 批量删除搜题记录（只能删自己的） */
if (is_post()) {
    csrf_verify();
    $action = post_str('action');
    $kindQ  = ($_POST['kind'] ?? 'bank') === 'ai' ? 'ai' : 'bank';
    if (strpos($action, 'bulk_') === 0) {
        /* 清空整栏不需要勾选任何行，先处理，别被下面的「没选中」挡掉 */
        if ($action === 'bulk_clear') {
            $st = $pdo->prepare('DELETE FROM search_logs WHERE user_id = ? AND kind = ?');
            $st->execute([$uid, $kindQ]);
            flash_set('已清空「' . ($kindQ === 'ai' ? 'AI 作答' : '题库命中') . '」全部 ' . $st->rowCount() . ' 条记录', 'ok');
            redirect('/console/history.php?kind=' . $kindQ);
        }

        $ids = post_ids();
        if (!$ids) {
            flash_set('没有选中任何记录', 'danger');
            redirect('/console/history.php?kind=' . $kindQ);
        }
        if ($action === 'bulk_delete') {
            $ph = id_placeholders(count($ids));
            $args = $ids;
            $args[] = $uid;
            $st = $pdo->prepare("DELETE FROM search_logs WHERE id IN ($ph) AND user_id = ?");
            $st->execute($args);
            flash_set('已删除 ' . $st->rowCount() . ' 条记录', 'ok');
        }
        redirect('/console/history.php?kind=' . $kindQ);
    }
}

/* 普通题库命中 / AI 作答 两类分开看 */
$kind = ($_GET['kind'] ?? 'bank') === 'ai' ? 'ai' : 'bank';

$per  = per_page();
$page = max(1, (int)($_GET['page'] ?? 1));

$st = $pdo->prepare('SELECT COUNT(*) FROM search_logs WHERE user_id = ? AND kind = ?');
$st->execute([$uid, $kind]);
$total = (int)$st->fetchColumn();
$pages = max(1, (int)ceil($total / $per));
$page  = min($page, $pages);

$st = $pdo->prepare('SELECT * FROM search_logs WHERE user_id = ? AND kind = ? ORDER BY id DESC LIMIT ' . $per . ' OFFSET ' . (($page - 1) * $per));
$st->execute([$uid, $kind]);
$rows = $st->fetchAll();

$bankCount = search_log_count($uid, 'bank');
$aiCount   = search_log_count($uid, 'ai');
$typeMap   = ['single' => '单选', 'multiple' => '多选', 'judge' => '判断', 'fill' => '填空'];

layout_start('搜题记录', '/console/history.php', 'console');
?>
<div class="card" data-bulk="bulk-form">
  <div class="card-header d-flex align-items-center justify-content-between flex-wrap gap-2">
    <span class="card-title-line"><i class="mdi mdi-history"></i> 搜题记录
      <span class="badge bg-light text-dark ms-1"><?= number_format($total) ?></span>
    </span>
    <div class="seg-tabs">
      <a href="?kind=bank" class="seg-tab<?= $kind === 'bank' ? ' active' : '' ?>">题库命中
        <span class="seg-num"><?= number_format($bankCount) ?></span></a>
      <a href="?kind=ai" class="seg-tab<?= $kind === 'ai' ? ' active' : '' ?>">AI 作答
        <span class="seg-num"><?= number_format($aiCount) ?></span></a>
    </div>
  </div>

  <div class="card-body p-0">
    <div class="bulk-bar" data-bulk-bar hidden>
      <div class="bulk-head">
        <span class="bulk-count">已选 <b data-bulk-count>0</b> 项</span>
        <button type="button" class="btn btn-sm btn-link" data-bulk-clear>取消选择</button>
      </div>
      <div class="bulk-actions">
        <button type="button" class="btn btn-sm btn-outline-danger" data-bulk-act="bulk_delete"
                data-bulk-confirm="确定删除选中的 {n} 条记录？">删除选中</button>
        <button type="button" class="btn btn-sm btn-outline-danger" data-bulk-act="bulk_clear"
                data-bulk-confirm="确定清空当前这一栏的全部 <?= number_format($total) ?> 条记录？不是只删选中的。">清空这一栏</button>
        <input type="hidden" name="kind" value="<?= $kind ?>" form="bulk-form">
      </div>
    </div>
    <div class="tbl-wrap">
      <table class="table table-hover mb-0 log-tbl">
        <thead>
          <tr>
            <th class="tbl-check"><input type="checkbox" data-bulk-all title="全选"></th>
            <th>时间</th>
            <th>题目</th>
            <th>答案</th>
<?php if ($kind === 'ai'): ?>
            <th>输入 Token</th>
            <th>输出 Token</th>
            <th>模型</th>
<?php else: ?>
            <th>命中方式</th>
<?php endif; ?>
            <th>扣次</th>
          </tr>
        </thead>
        <tbody>
<?php if (!$rows): ?>
          <tr><td colspan="<?= $kind === 'ai' ? 8 : 6 ?>">
            <div class="empty-state">
              <i class="mdi mdi-history"></i>
              <?= $kind === 'ai' ? '还没有 AI 作答记录' : '还没有题库命中记录' ?><br>
              <span style="font-size:13px;">每类最多保留 <?= (int)$keep ?> 条，超出自动删除最早的</span>
            </div>
          </td></tr>
<?php else: foreach ($rows as $r): ?>
          <tr>
            <td class="tbl-check"><input type="checkbox" class="row-check" name="ids[]" value="<?= (int)$r['id'] ?>" form="bulk-form"></td>
            <td class="nowrap"><?= e($r['created_at']) ?></td>
            <td class="nowrap log-q">
              <a href="javascript:;" class="log-open"
                 data-q="<?= e($r['title']) ?>"
                 data-a="<?= e(answer_text((string)$r['answer'], $r['options'], (string)($r['qtype'] ?? ''))) ?>"
                 data-o="<?= e($r['options']) ?>"
                 data-t="<?= e($typeMap[$r['qtype']] ?? $r['qtype']) ?>"><?= e($r['title']) ?></a>
            </td>
            <td class="nowrap"><strong><?= e(answer_text((string)$r['answer'], $r['options'], (string)($r['qtype'] ?? ''))) ?></strong></td>
<?php if ($kind === 'ai'): ?>
            <td class="nowrap"><?= number_format((int)$r['tokens_in']) ?></td>
            <td class="nowrap"><?= number_format((int)$r['tokens_out']) ?></td>
            <td class="nowrap"><?= e($r['model']) ?></td>
<?php else: ?>
            <td class="nowrap">
<?php if ($r['hit_level'] === 'exact'): ?>
              <span class="badge bg-success">精确</span>
<?php else: ?>
              <span class="badge bg-info text-dark">相似</span>
<?php endif; ?>
            </td>
<?php endif; ?>
            <td class="nowrap"><?= (int)$r['cost'] ?> 次</td>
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
      <span class="text-muted" style="font-size:13px;">共 <?= number_format($total) ?> 条 · 第 <?= $page ?> / <?= $pages ?> 页</span>
      <?= per_page_select($per) ?>
    </div>
    <div class="d-flex gap-2 page-nav">
      <?php if ($page > 1): ?>
        <a class="btn btn-sm btn-outline-secondary" href="?kind=<?= $kind ?>&page=<?= $page - 1 ?>">上一页</a>
      <?php endif; ?>
      <?php if ($page < $pages): ?>
        <a class="btn btn-sm btn-outline-secondary" href="?kind=<?= $kind ?>&page=<?= $page + 1 ?>">下一页</a>
      <?php endif; ?>
    </div>
  </div>
<?php endif; ?>
</div>

<p class="text-muted mt-3" style="font-size:12.5px;">
  每类记录单独保留：题库命中 <?= number_format($bankCount) ?> / <?= (int)$keep ?> 条，
  AI 作答 <?= number_format($aiCount) ?> / <?= (int)$keep ?> 条。超出后自动删除最早的记录，保留条数由管理员在后台设置。
</p>

<!-- 题目详情 -->
<div class="modal fade" id="logModal" tabindex="-1">
  <div class="modal-dialog modal-dialog-centered modal-dialog-scrollable">
    <div class="modal-content">
      <div class="modal-header">
        <h6 class="modal-title">题目详情</h6>
        <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
      </div>
      <div class="modal-body">
        <div class="mb-2"><span class="text-muted" style="font-size:12.5px;">题型</span>
          <div id="lm-type" style="font-size:14px;"></div></div>
        <div class="mb-2"><span class="text-muted" style="font-size:12.5px;">题目</span>
          <div id="lm-q" class="log-detail"></div></div>
        <div class="mb-2" id="lm-opt-wrap"><span class="text-muted" style="font-size:12.5px;">选项</span>
          <div id="lm-opt" class="log-detail"></div></div>
        <div><span class="text-muted" style="font-size:12.5px;">答案</span>
          <div id="lm-a" class="log-detail"><strong></strong></div></div>
      </div>
      <div class="modal-footer">
        <button type="button" class="btn btn-dark" data-bs-dismiss="modal">知道了</button>
      </div>
    </div>
  </div>
</div>

<script>
document.addEventListener('DOMContentLoaded', function () {
  var modalEl = document.getElementById('logModal');
  var modal = modalEl ? new bootstrap.Modal(modalEl) : null;

  document.querySelectorAll('.log-open').forEach(function (a) {
    a.addEventListener('click', function () {
      document.getElementById('lm-type').textContent = a.dataset.t || '-';
      document.getElementById('lm-q').textContent = a.dataset.q || '';
      // 选项可能存真实换行，也可能存字面 \n，两种都还原成换行显示
      var opt = (a.dataset.o || '').replace(/\\n/g, '\n').trim();
      document.getElementById('lm-opt').textContent = opt;
      document.getElementById('lm-opt-wrap').style.display = opt ? '' : 'none';
      document.getElementById('lm-a').innerHTML = '<strong></strong>';
      document.getElementById('lm-a').querySelector('strong').textContent = a.dataset.a || '';
      if (modal) modal.show();
    });
  });
});
</script>
<?php layout_end(); ?>