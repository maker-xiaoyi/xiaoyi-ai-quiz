<?php
/**
 * 「为爱发电」弹窗
 * 条件：后台开关开启 + 用户尚未选择「存入公共题库」。选过私人的，下次继续弹。
 * 文案、按钮全部从 settings 读取，后台可改
 */
function love_popup_render(): void
{
    if (setting('love_popup_enabled', '1') !== '1') {
        return;
    }
    $u = current_user();
    if (!$u) {
        return;
    }
    // 只有明确选了「存入公共题库」(1) 才永久不再弹；
    // 选了私人(0)或还没选(NULL)，下次进控制台继续弹——没同意分享就一直问
    if ((int)($u['ai_share_pref'] ?? 0) === 1) {
        return;
    }
    // 已有 AI 题数，只用于在弹窗里展示进度；没有也照弹，这是偏好设置
    $aiCount = 0;
    try {
        $st = db()->prepare("SELECT COUNT(*) FROM questions WHERE user_id = ? AND source = 'ai'");
        $st->execute([(int)$u['id']]);
        $aiCount = (int)$st->fetchColumn();
    } catch (Throwable $e) {
        $aiCount = 0;
    }

    $title   = setting('love_popup_title', '为爱发电 · 共建题库');
    $content = setting('love_popup_content', "你通过 AI 搜到的题目，是否愿意存入公共题库？\n存入后其他同学也能搜到这道题，题库就是这样一点点攒起来的。\n选择后仍可随时在「账号设置」里修改。");
    $btnPri  = setting('love_popup_btn_private', '存入私人题库');
    $btnPub  = setting('love_popup_btn_public', '存入公共题库');
    $note    = setting('love_popup_note', '选「公共题库」后不再提示');
    $token   = csrf_token();
    ?>
<div class="modal fade" id="loveModal" tabindex="-1" aria-labelledby="loveModalTitle" aria-hidden="true">
  <div class="modal-dialog modal-dialog-centered modal-dialog-scrollable">
    <div class="modal-content love-content">
      <div class="modal-header">
        <h5 class="modal-title" id="loveModalTitle">
          <i class="mdi mdi-heart-outline love-heart"></i> <?= e($title) ?>
        </h5>
        <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="关闭"></button>
      </div>
      <div class="modal-body">
        <div class="love-text"><?= nl2br(e($content)) ?></div>
        <?php if ($aiCount > 0): ?>
        <div class="love-count">
          你目前有 <strong><?= $aiCount ?></strong> 道 AI 作答的题目
        </div>
        <?php endif; ?>
        <div class="love-note"><i class="mdi mdi-information-outline"></i> <?= e($note) ?></div>
      </div>
      <div class="modal-footer love-footer">
        <button type="button" class="btn btn-light love-btn" data-choice="private"><?= e($btnPri) ?></button>
        <button type="button" class="btn btn-dark love-btn" data-choice="public"><?= e($btnPub) ?></button>
      </div>
    </div>
  </div>
</div>
<script>
(function () {
  var el = document.getElementById('loveModal');
  if (!el || typeof bootstrap === 'undefined') return;

  var modal = new bootstrap.Modal(el);
  modal.show();

  var busy = false;
  Array.prototype.forEach.call(el.querySelectorAll('[data-choice]'), function (btn) {
    btn.addEventListener('click', function () {
      if (busy) return;
      busy = true;
      var choice = btn.getAttribute('data-choice');
      var txt = btn.innerHTML;
      btn.disabled = true;
      btn.innerHTML = '<span class="spinner-border spinner-border-sm me-1"></span>保存中';

      var body = 'choice=' + encodeURIComponent(choice);
      fetch('/console/share.php', {
        method: 'POST',
        headers: {
          'Content-Type': 'application/x-www-form-urlencoded; charset=UTF-8',
          'X-CSRF-Token': <?= json_encode($token) ?>,
          'X-Requested-With': 'XMLHttpRequest'
        },
        credentials: 'same-origin',
        body: body
      }).then(function (r) { return r.json(); }).then(function (res) {
        busy = false;
        if (res && res.ok) {
          modal.hide();
          if (window.jQuery && jQuery.notify) {
            jQuery.notify({ message: res.msg }, { type: 'success', placement: { from: 'top', align: 'right' }, delay: 2600 });
          }
        } else {
          btn.disabled = false;
          btn.innerHTML = txt;
          alert((res && res.msg) || '保存失败，请重试');
        }
      }).catch(function () {
        busy = false;
        btn.disabled = false;
        btn.innerHTML = txt;
        alert('网络异常，请重试');
      });
    });
  });
})();
</script>
<?php
}