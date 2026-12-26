<?php
require_once __DIR__ . '/../includes/layout.php';
$me  = require_admin();
$pdo = db();

if (is_post()) {
    csrf_verify();
    $action = post_str('action');
    $id = (int)($_POST['id'] ?? 0);

    if ($action === 'credits') {
        $delta = (int)($_POST['delta'] ?? 0);
        $remark = post_str('remark');
        if ($id === (int)$me['id']) {
            flash_set('请勿调整自己的额度', 'warn');
        } elseif ($delta === 0) {
            flash_set('调整数量不能为 0', 'warn');
        } else {
            try {
                $bal = credit_change($id, $delta, 'admin', (string)$me['username'], $remark !== '' ? $remark : '管理员调整');
                flash_set('已调整，当前余额 ' . $bal . ' 次', 'ok');
            } catch (Throwable $ex) {
                flash_set($ex->getMessage(), 'danger');
            }
        }
        redirect('/admin/users.php?' . http_build_query(['kw' => post_str('kw'), 'page' => post_str('page')]));
    }

    if ($action === 'status') {
        if ($id === (int)$me['id']) {
            flash_set('不能停用自己的账号', 'warn');
        } else {
            $pdo->prepare('UPDATE users SET status = IF(status = 1, 0, 1) WHERE id = ? AND role = 0')->execute([$id]);
            flash_set('账号状态已切换', 'ok');
        }
        redirect('/admin/users.php');
    }

    if ($action === 'role') {
        if ($id === (int)$me['id']) {
            flash_set('不能修改自己的角色', 'warn');
        } else {
            $pdo->prepare('UPDATE users SET role = IF(role = 1, 0, 1) WHERE id = ?')->execute([$id]);
            flash_set('角色已切换', 'ok');
        }
        redirect('/admin/users.php');
    }

    /* ---- 批量 ---- */
    if (strpos($action, 'bulk_') === 0) {
        $ids = post_ids();
        $ids = array_values(array_filter($ids, function ($v) use ($me) {
            return (int)$v !== (int)$me['id'];   // 排除自己，避免自锁
        }));
        if (!$ids) {
            flash_set('没有选中任何用户（自己不能操作自己）', 'danger');
            redirect('/admin/users.php');
        }
        $ph = id_placeholders(count($ids));

        if ($action === 'bulk_enable') {
            $pdo->prepare("UPDATE users SET status = 1 WHERE id IN ($ph)")->execute($ids);
            flash_set('已启用 ' . count($ids) . ' 个账号', 'ok');
        } elseif ($action === 'bulk_disable') {
            $st = $pdo->prepare("UPDATE users SET status = 0 WHERE id IN ($ph) AND role = 0");
            $st->execute($ids);
            flash_set('已停用 ' . $st->rowCount() . ' 个账号' . ($st->rowCount() < count($ids) ? '（超管账号已跳过）' : ''), 'ok');
        } elseif ($action === 'bulk_credits') {
            $delta = (int)($_POST['credit_delta'] ?? 0);
            if ($delta === 0) {
                flash_set('调整次数不能为 0', 'warn');
            } else {
                $ok = 0;
                $fail = 0;
                foreach ($ids as $uid) {
                    try {
                        credit_change((int)$uid, $delta, 'admin', (string)$me['username'], '管理员批量调整');
                        $ok++;
                    } catch (Throwable $ex) {
                        $fail++;
                    }
                }
                flash_set('已调整 ' . $ok . ' 个账号' . ($fail ? "，{$fail} 个失败" : ''), $fail ? 'warn' : 'ok');
            }
        }
        redirect('/admin/users.php');
    }
}

$kw   = trim((string)($_GET['kw'] ?? ''));
$page = max(1, (int)($_GET['page'] ?? 1));
$per  = per_page();
$where = '1=1';
$args  = [];
if ($kw !== '') {
    $where .= ' AND (username LIKE ? OR nickname LIKE ? OR email LIKE ?)';
    $like = '%' . $kw . '%';
    $args = [$like, $like, $like];
}
$st = $pdo->prepare('SELECT COUNT(*) FROM users WHERE ' . $where);
$st->execute($args);
$total = (int)$st->fetchColumn();
$pages = max(1, (int)ceil($total / $per));
$page  = min($page, $pages);

$st = $pdo->prepare('SELECT u.*,
                            (SELECT pu.nickname FROM users pu WHERE pu.id = u.invited_by LIMIT 1) AS inviter_name,
                            (SELECT pu.username FROM users pu WHERE pu.id = u.invited_by LIMIT 1) AS inviter_user
                       FROM users u WHERE ' . $where . ' ORDER BY u.id DESC LIMIT ' . $per . ' OFFSET ' . (($page - 1) * $per));
$st->execute($args);
$rows = $st->fetchAll();

layout_start('用户管理', '/admin/users.php', 'admin');
?>
<div class="card" data-bulk="bulk-form">
  <div class="card-header d-flex align-items-center justify-content-between flex-wrap gap-2">
    <span class="card-title-line"><i class="mdi mdi-account-multiple-outline"></i> 用户列表
      <span class="badge bg-light text-dark ms-1"><?= number_format($total) ?></span>
    </span>
    <form method="get" class="d-flex gap-2">
      <input type="text" name="kw" class="form-control form-control-sm" placeholder="用户名 / 昵称 / 邮箱"
             value="<?= e($kw) ?>" style="width:190px;">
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
        <button type="button" class="btn btn-sm btn-outline-secondary" data-bulk-act="bulk_enable">启用</button>
        <button type="button" class="btn btn-sm btn-outline-secondary" data-bulk-act="bulk_disable"
                data-bulk-confirm="确定停用选中的 {n} 个账号？停用后这些账号无法登录。">停用</button>
        <div class="input-group input-group-sm bulk-num">
          <input type="number" name="credit_delta" form="bulk-form" class="form-control" value="100" aria-label="调整次数">
          <button type="button" class="btn btn-outline-secondary" data-bulk-act="bulk_credits"
                  data-bulk-confirm="给选中的 {n} 个账号各调整上面填写的次数？负数表示扣除。">调整</button>
        </div>
      </div>
    </div>
    <div class="tbl-wrap">
      <table class="table table-hover mb-0">
        <thead>
          <tr><th class="tbl-check"><input type="checkbox" data-bulk-all title="全选"></th><th>ID</th><th>用户名</th><th>昵称</th><th>角色</th><th>剩余次数</th><th>累计获得</th><th>我的邀请码</th><th>邀请人</th><th>状态</th><th>注册时间</th><th>最后登录</th><th class="tbl-op">操作</th></tr>
        </thead>
        <tbody>
<?php if (!$rows): ?>
          <tr><td colspan="13"><div class="empty-state"><i class="mdi mdi-account-off-outline"></i>没有找到用户</div></td></tr>
<?php else: foreach ($rows as $u):
    $isSelf = (int)$u['id'] === (int)$me['id'];
?>
          <tr>
            <td class="tbl-check"><input type="checkbox" class="row-check" name="ids[]" value="<?= (int)$u['id'] ?>" form="bulk-form"<?= $isSelf ? ' disabled title="不能选择自己"' : '' ?>></td>
            <td><?= (int)$u['id'] ?></td>
            <td><strong><?= e($u['username']) ?></strong><?= $isSelf ? ' <span class="badge bg-dark">我</span>' : '' ?></td>
            <td><?= e($u['nickname']) ?></td>
            <td><?= (int)$u['role'] === 1 ? '<span class="badge bg-dark">超管</span>' : '普通' ?></td>
            <td><?= number_format((int)$u['credits']) ?></td>
            <td><?= number_format((int)$u['credits_total']) ?></td>
            <td><?= $u['invite_code'] ? e($u['invite_code']) : '—' ?></td>
            <td><?= (($u['inviter_name'] ?? '') !== '' || ($u['inviter_user'] ?? '') !== '') ? e($u['inviter_name'] ?: $u['inviter_user']) : '—' ?></td>
            <td><?= (int)$u['status'] === 1 ? '<span class="badge bg-success">正常</span>' : '<span class="badge bg-secondary">停用</span>' ?></td>
            <td><?= e(fmt_dt($u['created_at'])) ?></td>
            <td><?= e(fmt_dt($u['last_login_at'])) ?></td>
            <td class="tbl-op">
              <div class="dropdown">
                <button class="btn btn-sm btn-outline-secondary" data-bs-toggle="dropdown">⋯</button>
                <ul class="dropdown-menu dropdown-menu-end">
                  <li>
                    <button type="button" class="dropdown-item"
                            data-bs-toggle="modal" data-bs-target="#creditModal"
                            data-id="<?= (int)$u['id'] ?>" data-name="<?= e($u['username']) ?>"
                            data-credits="<?= (int)$u['credits'] ?>">调整次数</button>
                  </li>
                  <li>
                    <form method="post" class="m-0">
                      <?= csrf_field() ?>
                      <input type="hidden" name="action" value="status">
                      <input type="hidden" name="id" value="<?= (int)$u['id'] ?>">
                      <button type="submit" class="dropdown-item" <?= $isSelf ? 'disabled' : '' ?>>
                        <?= (int)$u['status'] === 1 ? '停用账号' : '恢复账号' ?>
                      </button>
                    </form>
                  </li>
                  <li>
                    <form method="post" class="m-0">
                      <?= csrf_field() ?>
                      <input type="hidden" name="action" value="role">
                      <input type="hidden" name="id" value="<?= (int)$u['id'] ?>">
                      <button type="submit" class="dropdown-item" <?= $isSelf ? 'disabled' : '' ?>
                              data-confirm="确定切换该用户的超管权限？"><?= (int)$u['role'] === 1 ? '取消超管' : '设为超管' ?></button>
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
      <a class="btn btn-outline-secondary <?= $page <= 1 ? 'disabled' : '' ?>" href="?page=<?= max(1, $page - 1) ?>&kw=<?= urlencode($kw) ?>">上一页</a>
      <a class="btn btn-outline-secondary <?= $page >= $pages ? 'disabled' : '' ?>" href="?page=<?= min($pages, $page + 1) ?>&kw=<?= urlencode($kw) ?>">下一页</a>
    </div>
  </div>
<?php endif; ?>
</div>

<div class="modal fade" id="creditModal" tabindex="-1" aria-hidden="true">
  <div class="modal-dialog modal-dialog-centered">
    <form class="modal-content" method="post">
      <?= csrf_field() ?>
      <input type="hidden" name="action" value="credits">
      <input type="hidden" name="id" id="cm-id">
      <input type="hidden" name="kw" value="<?= e($kw) ?>">
      <input type="hidden" name="page" value="<?= $page ?>">
      <div class="modal-header">
        <h5 class="modal-title">调整次数 · <span id="cm-name"></span></h5>
        <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="关闭"></button>
      </div>
      <div class="modal-body">
        <p class="mb-3" style="font-size:13.5px;color:#6b7280;">当前余额 <strong id="cm-cur">0</strong> 次</p>
        <div class="mb-3">
          <label class="form-label">调整数量</label>
          <input type="number" name="delta" class="form-control" placeholder="正数增加，负数扣减" required>
        </div>
        <div class="mb-0">
          <label class="form-label">备注</label>
          <input type="text" name="remark" class="form-control" placeholder="例如：活动补发 / 异常扣除" maxlength="100">
        </div>
      </div>
      <div class="modal-footer">
        <button type="button" class="btn btn-light" data-bs-dismiss="modal">取消</button>
        <button type="submit" class="btn btn-dark">确认调整</button>
      </div>
    </form>
  </div>
</div>

<?php layout_end(<<<'JS'
document.addEventListener('show.bs.modal', function (ev) {
  var btn = ev.relatedTarget;
  if (!btn || !btn.hasAttribute('data-id')) return;
  document.getElementById('cm-id').value = btn.getAttribute('data-id');
  document.getElementById('cm-name').textContent = btn.getAttribute('data-name');
  document.getElementById('cm-cur').textContent = btn.getAttribute('data-credits');
}, true);
JS
); ?>