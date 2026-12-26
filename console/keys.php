<?php
require_once __DIR__ . '/../includes/layout.php';
$me  = require_login();
$pdo = db();
$uid = (int)$me['id'];

$POLICIES = [
    'bank'    => ['纯题库', '只从本地题库检索，找不到直接返回「未收录」，不调用 AI。'],
    'bank_ai' => ['题库优先 + AI 兜底', '先查题库，找到了直接返回；没找到才交给 AI 作答。'],
    'ai'      => ['纯 AI', '跳过题库，每次都直接交给 AI 作答。'],
];

if (is_post()) {
    csrf_verify();
    $action = post_str('action');

    if ($action === 'create') {
        $name = post_str('name');
        if ($name === '') {
            $name = '默认密钥';
        }
        $policy = post_str('policy');
        if (!isset($POLICIES[$policy])) {
            $policy = 'bank_ai';
        }
        $exist = $pdo->prepare('SELECT COUNT(*) FROM api_keys WHERE user_id = ?');
        $exist->execute([$uid]);
        if ((int)$exist->fetchColumn() >= 10) {
            flash_set('每个账号最多创建 10 条密钥', 'danger');
        } else {
            $plain = 'xy_live_' . bin2hex(random_bytes(16));
            $pdo->prepare('INSERT INTO api_keys (user_id, name, prefix, key_plain, key_hash, policy, status, created_at)
                           VALUES (?, ?, ?, ?, ?, ?, 1, NOW())')
                ->execute([$uid, $name, substr($plain, 0, 15), $plain, hash('sha256', $plain), $policy]);
            $newId = (int)$pdo->lastInsertId();
            flash_set('密钥已生成，可以在下面的设置弹窗里复制', 'ok');
            redirect('/console/keys.php?open=' . $newId);
        }
        redirect('/console/keys.php');
    }

    if ($action === 'policy') {
        $id     = (int)($_POST['id'] ?? 0);
        $policy = post_str('policy');
        if (!isset($POLICIES[$policy])) {
            flash_set('策略无效', 'danger');
        } else {
            $pdo->prepare('UPDATE api_keys SET policy = ? WHERE id = ? AND user_id = ?')
                ->execute([$policy, $id, $uid]);
            flash_set('策略已保存', 'ok');
        }
        redirect('/console/keys.php');
    }

    if ($action === 'toggle') {
        $id = (int)($_POST['id'] ?? 0);
        $pdo->prepare('UPDATE api_keys SET status = IF(status = 1, 0, 1) WHERE id = ? AND user_id = ?')->execute([$id, $uid]);
        flash_set('状态已更新', 'ok');
        redirect('/console/keys.php');
    }

    if ($action === 'reset') {
        $id = (int)($_POST['id'] ?? 0);
        $st = $pdo->prepare('SELECT name FROM api_keys WHERE id = ? AND user_id = ?');
        $st->execute([$id, $uid]);
        $row = $st->fetch();
        if (!$row) {
            flash_set('密钥不存在或无权操作', 'danger');
        } else {
            $plain = 'xy_live_' . bin2hex(random_bytes(16));
            $pdo->prepare('UPDATE api_keys SET prefix = ?, key_plain = ?, key_hash = ?, last_used_at = NULL WHERE id = ? AND user_id = ?')
                ->execute([substr($plain, 0, 15), $plain, hash('sha256', $plain), $id, $uid]);
            flash_set('密钥已重置，旧密钥立即失效', 'ok');
            redirect('/console/keys.php?open=' . $id);
        }
        redirect('/console/keys.php');
    }

    if ($action === 'delete') {
        $id = (int)($_POST['id'] ?? 0);
        $pdo->prepare('DELETE FROM api_keys WHERE id = ? AND user_id = ?')->execute([$id, $uid]);
        flash_set('密钥已删除', 'ok');
        redirect('/console/keys.php');
    }

    /* ---- 批量（只能操作自己的密钥） ---- */
    if (strpos($action, 'bulk_') === 0) {
        $ids = post_ids();
        if (!$ids) {
            flash_set('没有选中任何密钥', 'danger');
            redirect('/console/keys.php');
        }
        $ph = id_placeholders(count($ids));
        $args = $ids;
        $args[] = $uid;

        if ($action === 'bulk_enable' || $action === 'bulk_disable') {
            $v = $action === 'bulk_enable' ? 1 : 0;
            $st = $pdo->prepare("UPDATE api_keys SET status = {$v} WHERE id IN ($ph) AND user_id = ?");
            $st->execute($args);
            flash_set(($v ? '已启用 ' : '已停用 ') . $st->rowCount() . ' 个密钥', 'ok');
        } elseif ($action === 'bulk_delete') {
            $st = $pdo->prepare("DELETE FROM api_keys WHERE id IN ($ph) AND user_id = ?");
            $st->execute($args);
            flash_set('已删除 ' . $st->rowCount() . ' 个密钥', 'ok');
        }
        redirect('/console/keys.php');
    }
}

$openKeyId = (int)($_GET['open'] ?? 0);

$st = $pdo->prepare('SELECT * FROM api_keys WHERE user_id = ? ORDER BY id DESC');
$st->execute([$uid]);
$keys = $st->fetchAll();

/* 新建/重置后要自动打开的密钥弹窗：必须在输出 HTML 前算好 */
$autoOpen = 0;
if ($openKeyId > 0) {
    foreach ($keys as $k) {
        if ((int)$k['id'] === $openKeyId) {
            $autoOpen = $openKeyId;
            break;
        }
    }
}

$endpoint = (is_https() ? 'https' : 'http') . '://' . ($_SERVER['HTTP_HOST'] ?? 'localhost') . '/api/search.php';
$hostNow  = (string)($_SERVER['HTTP_HOST'] ?? '');
$isLocal  = (strpos($hostNow, '127.0.0.1') === 0 || strpos($hostNow, 'localhost') === 0);

layout_start('API 密钥', '/console/keys.php', 'console');
?>
<div class="card mb-3" data-bulk="bulk-form">
  <div class="card-header d-flex align-items-center justify-content-between flex-wrap gap-2">
    <span class="card-title-line"><i class="mdi mdi-key-chain-variant"></i> 密钥列表
      <span class="badge bg-light text-dark ms-1"><?= count($keys) ?> / 10</span>
    </span>
    <button class="btn btn-dark btn-sm" data-bs-toggle="modal" data-bs-target="#keyModal">
      <i class="mdi mdi-plus"></i> 新建密钥
    </button>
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
                data-bulk-confirm="确定停用选中的 {n} 个密钥？停用后使用它们的脚本会失效。">停用</button>
        <button type="button" class="btn btn-sm btn-outline-danger" data-bulk-act="bulk_delete"
                data-bulk-confirm="确定删除选中的 {n} 个密钥？使用它们的脚本会立即失效，无法恢复。">删除</button>
      </div>
    </div>
    <div class="tbl-wrap">
      <table class="table table-hover mb-0 keys-tbl">
        <thead>
          <tr><th class="tbl-check"><input type="checkbox" data-bulk-all title="全选"></th><th>名称</th><th>检索策略</th><th>密钥</th><th>状态</th><th>最后使用</th><th>创建时间</th><th class="tbl-op">操作</th></tr>
        </thead>
        <tbody>
<?php if (!$keys): ?>
          <tr><td colspan="8">
            <div class="empty-state">
              <i class="mdi mdi-key-outline"></i>
              还没有密钥<br>
              <span style="font-size:13px;">点右上角「新建密钥」生成一条，填进答题脚本就能用</span>
            </div>
          </td></tr>
<?php else: foreach ($keys as $k):
    $kp = (string)$k['key_plain'];
    $pol = isset($POLICIES[$k['policy']]) ? $k['policy'] : 'bank_ai';
    $ocs = $kp !== '' ? ocs_bank_config($kp, $endpoint) : '';
?>
          <tr>
            <td class="tbl-check"><input type="checkbox" class="row-check" name="ids[]" value="<?= (int)$k['id'] ?>" form="bulk-form"></td>
            <td><strong><?= e($k['name']) ?></strong></td>
            <td class="nowrap">
              <a href="javascript:;" class="key-open policy-badge policy-<?= $pol ?>"
                 data-id="<?= (int)$k['id'] ?>"
                 data-name="<?= e($k['name']) ?>"
                 data-key="<?= e($kp) ?>"
                 data-policy="<?= $pol ?>"
                 data-ocs="<?= e($ocs) ?>"><?= e($POLICIES[$pol][0]) ?></a>
            </td>
            <td>
<?php if ($kp !== ''): ?>
              <span class="key-cell">
                <code class="key-plain"><?= e($kp) ?></code>
                <button class="btn btn-sm btn-outline-secondary key-mini" type="button"
                        data-copy="<?= e($kp) ?>"><i class="mdi mdi-content-copy"></i></button>
              </span>
<?php else: ?>
              <span class="text-muted" style="font-size:12.5px;">旧版密钥，明文不可恢复 · 请重置</span>
<?php endif; ?>
            </td>
            <td class="nowrap">
<?php if ((int)$k['status'] === 1): ?>
              <span class="badge bg-success">启用中</span>
<?php else: ?>
              <span class="badge bg-secondary">已停用</span>
<?php endif; ?>
            </td>
            <td class="nowrap"><?= e(fmt_dt($k['last_used_at'])) ?></td>
            <td class="nowrap"><?= e(fmt_dt($k['created_at'])) ?></td>
            <td class="tbl-op">
              <div class="dropdown">
                <button class="btn btn-sm btn-outline-secondary" data-bs-toggle="dropdown" aria-expanded="false">⋯</button>
                <ul class="dropdown-menu dropdown-menu-end">
                  <li>
                    <a class="dropdown-item key-open" href="javascript:;"
                       data-id="<?= (int)$k['id'] ?>"
                       data-name="<?= e($k['name']) ?>"
                       data-key="<?= e($kp) ?>"
                       data-policy="<?= $pol ?>"
                       data-ocs="<?= e($ocs) ?>">设置</a>
                  </li>
                  <li>
                    <form method="post" class="m-0">
                      <?= csrf_field() ?>
                      <input type="hidden" name="action" value="toggle">
                      <input type="hidden" name="id" value="<?= (int)$k['id'] ?>">
                      <button type="submit" class="dropdown-item"><?= (int)$k['status'] === 1 ? '停用' : '启用' ?></button>
                    </form>
                  </li>
                  <li>
                    <form method="post" class="m-0">
                      <?= csrf_field() ?>
                      <input type="hidden" name="action" value="reset">
                      <input type="hidden" name="id" value="<?= (int)$k['id'] ?>">
                      <button type="submit" class="dropdown-item" data-confirm="重置后旧密钥立即失效，正在用的脚本会连不上，确定继续？">重置密钥</button>
                    </form>
                  </li>
                  <li>
                    <form method="post" class="m-0">
                      <?= csrf_field() ?>
                      <input type="hidden" name="action" value="delete">
                      <input type="hidden" name="id" value="<?= (int)$k['id'] ?>">
                      <button type="submit" class="dropdown-item text-danger" data-confirm="删除后使用该密钥的脚本会立即失效，确定删除？">删除</button>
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
</div>

<div class="card">
  <div class="card-header"><span class="card-title-line"><i class="mdi mdi-link-variant"></i> 接口信息</span></div>
  <div class="card-body">
    <div class="mb-3">
      <label class="form-label" style="font-size:13px;">题库接口地址</label>
      <div class="input-group">
        <input type="text" class="form-control" value="<?= e($endpoint) ?>" readonly style="font-size:13px;">
        <button class="btn btn-outline-secondary" type="button" data-copy="<?= e($endpoint) ?>"><i class="mdi mdi-content-copy"></i></button>
      </div>
    </div>
    <div class="alert alert-light border mb-0" style="font-size:13px;line-height:1.9;">
      <strong>手动配置（OCS / 任意脚本）：</strong><br>
      请求方式 <code>POST</code> · Content-Type <code>application/json</code><br>
      请求头 <code>Authorization: Bearer &lt;你的密钥&gt;</code><br>
      请求体 <code>{"title":"题干","options":"选项原文","type":"single"}</code>（<code>options</code> 传字符串数组也可以）<br>
      返回 <code>{"code":1,"q":"题干","a":"A","source":"bank","score":1.0}</code>，未收录时 <code>code=0</code> 并带 <code>msg</code>。
    </div>
  </div>
</div>

<!-- 新建/重置后自动打开对应密钥的设置弹窗 -->
<div id="autoOpenId" data-id="<?= (int)$autoOpen ?>" hidden></div>

<!-- 新建密钥弹窗 -->
<div class="modal fade" id="keyModal" tabindex="-1" aria-hidden="true">
  <div class="modal-dialog modal-dialog-centered modal-dialog-scrollable">
    <form class="modal-content" method="post">
      <?= csrf_field() ?>
      <input type="hidden" name="action" value="create">
      <div class="modal-header">
        <h5 class="modal-title">新建 API 密钥</h5>
        <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="关闭"></button>
      </div>
      <div class="modal-body">
        <label class="form-label">密钥名称</label>
        <input type="text" name="name" class="form-control" placeholder="例如：家里电脑 / 手机 OCS" maxlength="40" autofocus>
        <div class="form-text">名称只是给你自己区分的，可以随便写。</div>

        <label class="form-label mt-3">检索策略</label>
        <div class="policy-list">
<?php $i = 0; foreach ($POLICIES as $pk => $pv): $i++; ?>
          <label class="policy-item<?= $pk === 'bank_ai' ? ' on' : '' ?>">
            <input type="radio" name="policy" value="<?= $pk ?>"<?= $pk === 'bank_ai' ? ' checked' : '' ?>>
            <div>
              <strong><?= e($pv[0]) ?></strong>
              <span><?= e($pv[1]) ?></span>
            </div>
          </label>
<?php endforeach; ?>
        </div>
      </div>
      <div class="modal-footer">
        <button type="button" class="btn btn-light" data-bs-dismiss="modal">取消</button>
        <button type="submit" class="btn btn-dark">生成</button>
      </div>
    </form>
  </div>
</div>

<!-- 密钥设置弹窗 -->
<div class="modal fade" id="policyModal" tabindex="-1" aria-hidden="true">
  <div class="modal-dialog modal-dialog-centered modal-dialog-scrollable">
    <form class="modal-content" method="post">
      <?= csrf_field() ?>
      <input type="hidden" name="action" value="policy">
      <input type="hidden" name="id" id="pm-id" value="0">
      <div class="modal-header">
        <h5 class="modal-title">密钥设置 · <span id="pm-name"></span></h5>
        <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="关闭"></button>
      </div>
      <div class="modal-body">
        <label class="form-label">检索策略</label>
        <div class="policy-list" id="pm-policies">
<?php foreach ($POLICIES as $pk => $pv): ?>
          <label class="policy-item">
            <input type="radio" name="policy" value="<?= $pk ?>">
            <div>
              <strong><?= e($pv[0]) ?></strong>
              <span><?= e($pv[1]) ?></span>
            </div>
          </label>
<?php endforeach; ?>
        </div>

        <div class="mt-3">
          <label class="form-label">密钥</label>
          <div class="key-row">
            <textarea class="key-code" id="pm-key" rows="2" readonly spellcheck="false"></textarea>
            <button class="btn btn-outline-secondary key-copy-btn" type="button"
                    data-copy-from="#pm-key" data-status="#pm-key-status">
              <i class="mdi mdi-content-copy"></i> 复制
            </button>
          </div>
          <div class="copy-status" id="pm-key-status">点「复制」后这里会显示结果</div>
        </div>

        <div class="mt-3">
          <label class="form-label">配置信息（OCS 题库配置）</label>
<?php if ($isLocal): ?>
          <div class="alert alert-warning py-2 px-3 mb-2" style="font-size:12.5px;line-height:1.7;">
            当前地址是本机 <code><?= e($hostNow) ?></code>，复制出去手机上的 OCS 连不上。请用外网域名打开本页再复制。
          </div>
<?php endif; ?>
          <button type="button" class="btn btn-dark w-100 mb-2" id="btn-copy-ocs"
                  data-copy-from="#pm-ocs" data-status="#pm-ocs-status">
            <i class="mdi mdi-content-copy"></i> 复制配置信息
          </button>
          <div class="copy-status" id="pm-ocs-status">下面是完整配置内容，可以先核对再复制</div>
          <div class="ocs-json-wrap">
            <div class="ocs-json-label">完整配置内容</div>
            <textarea id="pm-ocs" rows="8" readonly spellcheck="false"></textarea>
          </div>
        </div>
      </div>
      <div class="modal-footer">
        <button type="button" class="btn btn-light" data-bs-dismiss="modal">关闭</button>
        <button type="submit" class="btn btn-dark">保存策略</button>
      </div>
    </form>
  </div>
</div>

<?php
layout_end(<<<'JS'
document.addEventListener('DOMContentLoaded', function () {
  var modalEl = document.getElementById('policyModal');
  if (!modalEl) return;
  var modal = new bootstrap.Modal(modalEl);
  var AUTO = Number((document.getElementById('autoOpenId') || { dataset: {} }).dataset.id || 0);

  /* 配置内容按真实高度撑开，整段一次看全 */
  function fitOcs() {
    var ta = document.getElementById('pm-ocs');
    if (!ta) return;
    ta.style.height = 'auto';
    ta.style.height = Math.max(80, ta.scrollHeight + 6) + 'px';
  }

  /* 只读文本框：点一下全选，方便手机长按复制 */
  modalEl.querySelectorAll('textarea[readonly]').forEach(function (b) {
    b.addEventListener('click', function () {
      try { this.focus(); this.select(); } catch (e) {}
    });
  });

  /* 单选卡片高亮 */
  function syncPolicy() {
    modalEl.querySelectorAll('.policy-item').forEach(function (item) {
      var r = item.querySelector('input[type=radio]');
      item.classList.toggle('on', r && r.checked);
    });
  }
  modalEl.querySelectorAll('input[name=policy]').forEach(function (r) {
    r.addEventListener('change', syncPolicy);
  });

  function openKey(a) {
    document.getElementById('pm-id').value = a.dataset.id || '0';
    document.getElementById('pm-name').textContent = a.dataset.name || '';

    var key = a.dataset.key || '';
    var keyBox = document.getElementById('pm-key');
    var ocs = a.dataset.ocs || '';
    var ocsBox = document.getElementById('pm-ocs');
    var copyBtn = modalEl.querySelector('[data-copy-from="#pm-key"]');
    var ocsBtn = document.getElementById('btn-copy-ocs');

    if (key) {
      keyBox.value = key;
      keyBox.disabled = false;
      if (copyBtn) copyBtn.disabled = false;
      document.getElementById('pm-key-status').textContent = '点「复制」后这里会显示结果';
      ocsBox.value = ocs;
      ocsBox.style.display = '';
      if (ocsBtn) ocsBtn.disabled = false;
      document.getElementById('pm-ocs-status').textContent = '下面是完整配置内容，可以先核对再复制';
    } else {
      keyBox.value = '';
      keyBox.placeholder = '这条是旧版密钥，明文没有保存。请用「⋯ → 重置密钥」生成一条新的。';
      if (copyBtn) copyBtn.disabled = true;
      document.getElementById('pm-key-status').textContent = '旧版密钥无法查看或复制，重置后可正常使用';
      ocsBox.value = '';
      ocsBox.style.display = 'none';
      if (ocsBtn) ocsBtn.disabled = true;
      document.getElementById('pm-ocs-status').textContent = '旧版密钥没有配置信息，重置后生成';
    }

    var pol = a.dataset.policy || 'bank_ai';
    modalEl.querySelectorAll('input[name=policy]').forEach(function (r) {
      r.checked = (r.value === pol);
    });
    syncPolicy();

    modal.show();
    setTimeout(fitOcs, 300);
  }

  document.querySelectorAll('.key-open').forEach(function (a) {
    a.addEventListener('click', function (e) {
      e.preventDefault();
      openKey(a);
      var dd = a.closest('.dropdown');
      if (dd && window.bootstrap) {
        var inst = bootstrap.Dropdown.getInstance(dd.querySelector('[data-bs-toggle=dropdown]'));
        if (inst) inst.hide();
      }
    });
  });

  /* 新建弹窗里的策略卡片也跟着高亮 */
  var keyModal = document.getElementById('keyModal');
  if (keyModal) {
    keyModal.querySelectorAll('input[name=policy]').forEach(function (r) {
      r.addEventListener('change', function () {
        keyModal.querySelectorAll('.policy-item').forEach(function (item) {
          var rr = item.querySelector('input[type=radio]');
          item.classList.toggle('on', rr && rr.checked);
        });
      });
    });
  }

  if (AUTO) {
    var target = document.querySelector('.key-open[data-id="' + AUTO + '"]');
    if (target) openKey(target);
  }
});
JS
);
?>﻿