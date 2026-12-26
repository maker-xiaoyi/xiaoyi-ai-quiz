<?php
require_once __DIR__ . '/../includes/layout.php';
require_once __DIR__ . '/../includes/invite.php';

$me   = require_login();
$uid  = (int)$me['id'];

if (!invite_enabled()) {
    flash_set('邀请功能暂未开放', 'danger');
    redirect('/console/index.php');
}

$myCode = invite_code_ensure($uid);
$link   = invite_link($myCode);
$stats  = invite_stats($uid);
$rows   = invite_list($uid);
$cfg    = invite_reward_config();

layout_start('邀请好友', '/console/invite.php', 'console');
?>
<div class="inv-layout">
  <div class="inv-cell inv-a">
      <div class="card mb-3">
        <div class="card-header"><span class="card-title-line"><i class="mdi mdi-account-multiple-plus-outline"></i> 我的邀请码</span></div>
        <div class="card-body">
  <?php if ($myCode === ''): ?>
          <div class="alert alert-warning mb-0" style="font-size:13.5px;">邀请码生成失败，请稍后刷新重试或联系管理员。</div>
  <?php else: ?>
          <div class="inv-code-box">
            <div class="inv-code" id="inv-code"><?= e($myCode) ?></div>
            <button type="button" class="btn btn-dark btn-sm" data-copy="<?= e($myCode) ?>" data-copy-label="邀请码" data-copy-handler="own">复制邀请码</button>
          </div>

          <label class="form-label mt-3">邀请链接</label>
          <div class="inv-link-row">
            <input type="text" class="form-control" id="inv-link" value="<?= e($link) ?>" title="<?= e($link) ?>" readonly>
            <button type="button" class="btn btn-outline-dark btn-sm" data-copy="<?= e($link) ?>" data-copy-label="邀请链接" data-copy-handler="own">复制链接</button>
          </div>
          <div class="form-text">把链接发给朋友，对方打开就是注册页，邀请码自动填好。</div>

          <div class="inv-share-row">
            <button type="button" class="btn btn-outline-dark btn-sm" id="btn-share">
              <i class="mdi mdi-share-variant"></i> 分享给朋友
            </button>
            <span class="text-muted" style="font-size:12.5px;">对方注册成功后，奖励自动到账</span>
          </div>
  <?php endif; ?>
        </div>
      </div>
  </div>
  <div class="inv-cell inv-c">
      <div class="card mb-3">
        <div class="card-header"><span class="card-title-line"><i class="mdi mdi-chart-line"></i> 邀请战绩</span></div>
        <div class="card-body">
          <div class="inv-stat-grid">
            <div class="inv-stat">
              <div class="inv-stat-num"><?= number_format($stats['count']) ?></div>
              <div class="inv-stat-label">已邀请</div>
            </div>
            <div class="inv-stat">
              <div class="inv-stat-num"><?= number_format($stats['reward']) ?></div>
              <div class="inv-stat-label">累计获得次数</div>
            </div>
          </div>
          <div class="inv-rule">
            <div class="d-flex justify-content-between py-2 border-bottom">
              <span class="text-muted">你每邀请 1 人获得</span>
              <span><strong><?= (int)$cfg['inviter'] ?></strong> 次</span>
            </div>
            <div class="d-flex justify-content-between py-2">
              <span class="text-muted">对方注册额外获得</span>
              <span><strong><?= (int)$cfg['invitee'] ?></strong> 次</span>
            </div>
          </div>
        </div>
      </div>
  </div>
  <div class="inv-cell inv-b">
      <div class="card">
        <div class="card-header"><span class="card-title-line"><i class="mdi mdi-format-list-bulleted"></i> 邀请记录</span></div>
        <div class="card-body p-0">
  <?php if (!$rows): ?>
          <div class="empty-tip">还没有邀请记录。把上面的链接发给朋友，对方注册后就出现在这里。</div>
  <?php else: ?>
          <div class="tbl-scroll">
            <table class="table tbl-nowrap mb-0">
              <thead>
                <tr>
                  <th>被邀请人</th>
                  <th>账号</th>
                  <th>奖励</th>
                  <th>时间</th>
                </tr>
              </thead>
              <tbody>
  <?php foreach ($rows as $r): ?>
                <tr>
                  <td><?= e($r['nickname'] !== '' && $r['nickname'] !== null ? $r['nickname'] : '—') ?></td>
                  <td><?= e((string)$r['username']) ?></td>
                  <td><?= (int)$r['reward_inviter'] > 0 ? '+' . (int)$r['reward_inviter'] . ' 次' : '—' ?></td>
                  <td><?= e(fmt_dt($r['created_at'])) ?></td>
                </tr>
  <?php endforeach; ?>
              </tbody>
            </table>
          </div>
  <?php endif; ?>
        </div>
      </div>
  </div>
  <div class="inv-cell inv-d">
      <div class="card">
        <div class="card-header"><span class="card-title-line"><i class="mdi mdi-help-circle-outline"></i> 怎么邀请</span></div>
        <div class="card-body">
          <ol class="inv-steps">
            <li>复制上面的邀请码或邀请链接</li>
            <li>发给朋友，对方在注册页填上邀请码</li>
            <li>对方注册成功，双方奖励自动到账</li>
          </ol>
          <div class="form-text mb-0">同一邮箱只能被邀请一次，奖励以对方注册成功那一刻的设置为准。</div>
        </div>
      </div>
  </div>
</div>

<script>
(function () {
  // http 下 navigator.clipboard 不可用，兜底用 execCommand
  function copyText(text) {
    if (navigator.clipboard && window.isSecureContext) {
      return navigator.clipboard.writeText(text);
    }
    return new Promise(function (resolve, reject) {
      var ta = document.createElement('textarea');
      ta.value = text;
      ta.setAttribute('readonly', '');
      ta.style.position = 'fixed';
      ta.style.top = '-1000px';
      ta.style.opacity = '0';
      document.body.appendChild(ta);
      ta.select();
      ta.setSelectionRange(0, text.length);
      var ok = false;
      try { ok = document.execCommand('copy'); } catch (e) { ok = false; }
      document.body.removeChild(ta);
      ok ? resolve() : reject(new Error('copy failed'));
    });
  }

  function toast(msg) {
    var el = document.createElement('div');
    el.className = 'inv-toast';
    el.textContent = msg;
    document.body.appendChild(el);
    setTimeout(function () { el.classList.add('show'); }, 10);
    setTimeout(function () {
      el.classList.remove('show');
      setTimeout(function () { el.remove(); }, 250);
    }, 1600);
  }

  document.querySelectorAll('[data-copy]').forEach(function (btn) {
    btn.addEventListener('click', function () {
      var text = btn.getAttribute('data-copy');
      var label = btn.getAttribute('data-copy-label') || '内容';
      copyText(text).then(function () {
        toast(label + '已复制');
      }).catch(function () {
        toast('复制失败，请长按手动复制');
      });
    });
  });

  var share = document.getElementById('btn-share');
  if (share) {
    var linkEl = document.getElementById('inv-link');
    var codeEl = document.getElementById('inv-code');
    share.addEventListener('click', function () {
      var url = linkEl ? linkEl.value : '';
      var code = codeEl ? codeEl.textContent.trim() : '';
      if (navigator.share) {
        navigator.share({
          title: document.title,
          text: '我的邀请码：' + code,
          url: url
        }).catch(function () {});
      } else {
        copyText(url).then(function () { toast('链接已复制，去粘贴给朋友吧'); })
          .catch(function () { toast('复制失败，请长按手动复制'); });
      }
    });
  }
})();
</script>
<?php layout_end(); ?>