<?php
/**
 * 后台页面骨架（笔下光年 Light Year Admin V5 风格）
 */
require_once __DIR__ . '/auth.php';
require_once __DIR__ . '/love_popup.php';

function nav_items(string $type): array
{
    if ($type === 'admin') {
        return [
            ['/admin/index.php',     '概览',     'mdi-view-dashboard-outline'],
            ['/admin/users.php',     '用户管理', 'mdi-account-multiple-outline'],
            ['/admin/cards.php',     '卡密管理', 'mdi-card-account-details-outline'],
            ['/admin/questions.php', '题库管理', 'mdi-book-open-variant'],
            ['/admin/ai.php',        'AI 接口',  'mdi-robot-outline'],
            ['/admin/settings.php',  '系统设置', 'mdi-cog-outline'],
        ];
    }
    return [
        ['/console/index.php',     '概览',     'mdi-view-dashboard-outline'],
        ['/console/questions.php', '我的题库', 'mdi-book-open-variant'],
        ['/console/history.php',   '搜题记录', 'mdi-history'],
        ['/console/invite.php',    '邀请好友', 'mdi-account-multiple-plus-outline'],
        ['/console/keys.php',      'API 密钥', 'mdi-key-chain-variant'],
        ['/console/recharge.php',  '充值续费', 'mdi-wallet-outline'],
        ['/console/settings.php',  '账号设置', 'mdi-account-cog-outline'],
    ];
}

function layout_start(string $pageTitle, string $active, string $type = 'console'): void
{
    $u    = current_user();
    $site = setting('site_name', APP_NAME);
    $isAdminArea = $type === 'admin';
    $GLOBALS['lyt_area'] = $type;
    ?>
<!DOCTYPE html>
<html lang="zh">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0, viewport-fit=cover">
<title><?= e($pageTitle) ?> - <?= e($site) ?></title>
<link rel="shortcut icon" href="<?= e(site_favicon_url()) ?>">
<link rel="stylesheet" type="text/css" href="/assets/css/materialdesignicons.min.css">
<link rel="stylesheet" type="text/css" href="/assets/css/bootstrap.min.css">
<link rel="stylesheet" type="text/css" href="/assets/css/animate.min.css">
<link rel="stylesheet" type="text/css" href="/assets/css/style.min.css">
<link rel="stylesheet" type="text/css" href="/assets/css/app-custom.css?v=20261122c">
<link rel="stylesheet" type="text/css" href="/assets/css/site.css?v=20261123o">
</head>
<body>
<div class="lyear-layout-web">
  <div class="lyear-layout-container">

    <aside class="lyear-layout-sidebar">
      <div id="logo" class="sidebar-header">
        <a href="/console/index.php" class="sidebar-brand">
          <img src="<?= e(site_favicon_url()) ?>" alt="">
          <span class="site-name-text"><?= e($site) ?></span>
        </a>
      </div>
      <div class="lyear-layout-sidebar-info lyear-scroll">
        <nav class="sidebar-main">
          <ul class="nav-drawer">
<?php foreach (nav_items($type) as $item): ?>
            <li class="nav-item<?= $item[0] === $active ? ' active' : '' ?>">
              <a href="<?= e($item[0]) ?>"><i class="mdi <?= e($item[2]) ?>"></i><span><?= e($item[1]) ?></span></a>
            </li>
<?php endforeach; ?>
<?php if ($isAdminArea): ?>
            <li class="nav-item"><a href="/console/index.php"><i class="mdi mdi-arrow-left-circle-outline"></i><span>返回前台</span></a></li>
<?php elseif ($u && (int)$u['role'] === 1): ?>
            <li class="nav-item"><a href="/admin/index.php"><i class="mdi mdi-shield-crown-outline"></i><span>管理后台</span></a></li>
<?php endif; ?>
          </ul>
        </nav>
        <footer class="sidebar-footer">
          <p><span><?= e($u['nickname'] ?: $u['username']) ?></span> &nbsp;<a href="/logout.php"><i class="mdi mdi-logout-variant"></i> 退出</a></p>
        </footer>
      </div>
    </aside>

<?php
    /* 公告变量先算好：顶栏的「查看公告」按钮和下面的弹窗都要用 */
    $noticeOn    = false;
    $noticeTitle = $noticeText = $noticeLevel = $noticeHash = '';
    if ($type !== 'admin' && setting('notice_enabled', '0') === '1') {
        $noticeText = trim((string)setting('notice_text'));
        if ($noticeText !== '') {
            $noticeOn    = true;
            $noticeLevel = (string)setting('notice_level', 'info');
            if (!in_array($noticeLevel, ['info', 'warn', 'danger'], true)) { $noticeLevel = 'info'; }
            $noticeTitle = trim((string)setting('notice_title', '网站公告')) ?: '网站公告';
            $noticeHash  = substr(md5($noticeTitle . "\n" . $noticeText), 0, 12);
        }
    }
    /* 只有概览页才自动弹；别的页面靠顶栏按钮手动打开 */
    $noticeAuto = $noticeOn && $active === '/console/index.php';
?>
    <header class="lyear-layout-header">
      <nav class="navbar">
        <div class="navbar-left">
          <div class="lyear-aside-toggler">
            <span class="lyear-toggler-bar"></span>
            <span class="lyear-toggler-bar"></span>
            <span class="lyear-toggler-bar"></span>
          </div>
          <span class="navbar-page-title"><?= e($pageTitle) ?></span>
        </div>
        <ul class="navbar-right d-flex align-items-center">
          <?php if ($noticeOn): ?>
          <li class="notice-bell-li">
            <button type="button" class="notice-bell" id="notice-open" title="查看公告" aria-label="查看公告">
              <i class="mdi mdi-bullhorn-outline"></i>
              <span class="notice-bell-dot" aria-hidden="true"></span>
            </button>
          </li>
          <?php endif; ?>
          <li class="credit-chip"><i class="mdi mdi-diamond-stone"></i> 剩余 <strong><?= number_format((int)$u['credits']) ?></strong> 次</li>
        </ul>
      </nav>
    </header>

    <main class="lyear-layout-content">
      <div class="content-scroll">
        <div class="container-fluid">
<?php if ($noticeOn): ?>
<div class="site-notice-mask" id="site-notice" data-hash="<?= e($noticeHash) ?>"
     data-level="<?= e($noticeLevel) ?>" data-auto="<?= $noticeAuto ? '1' : '0' ?>" hidden>
  <div class="site-notice-dialog site-notice-<?= e($noticeLevel) ?>" role="dialog" aria-modal="true" aria-labelledby="site-notice-title">
    <div class="site-notice-head">
      <i class="mdi mdi-bullhorn-outline"></i>
      <h5 class="site-notice-title" id="site-notice-title"><?= e($noticeTitle) ?></h5>
      <button type="button" class="site-notice-x" data-notice-close aria-label="关闭">&times;</button>
    </div>
    <div class="site-notice-body"><?= nl2br(e($noticeText)) ?></div>
    <div class="site-notice-foot">
      <button type="button" class="btn btn-dark site-notice-ok" data-notice-close>我知道了</button>
    </div>
  </div>
</div>
<?php endif; ?>
<?php
    $flash = flash_get();
    if ($flash):
?>
          <div class="alert alert-<?= $flash['t'] === 'ok' ? 'success' : ($flash['t'] === 'warn' ? 'warning' : 'danger') ?> alert-dismissible fade show" role="alert">
            <?= e($flash['m']) ?>
            <button type="button" class="btn-close" data-bs-dismiss="alert" aria-label="关闭"></button>
          </div>
<?php endif;
}

function layout_end(string $extraJs = ''): void
{
    ?>
        </div>
      </div>
    </main>

  </div>
</div>
<script src="/assets/js/jquery.min.js"></script>
<script>/* 光年 main.min.js 依赖 jQuery.cookie，站点未引入该插件，给个最小实现 */if(typeof jQuery!=='undefined'&&!jQuery.cookie){jQuery.cookie=function(k,v,o){if(v===undefined){var m=document.cookie.match('(^|; )'+k+'=([^;]*)');return m?decodeURIComponent(m[2]):null;}var s=k+'='+encodeURIComponent(v);if(o&&o.expires){var d=new Date();d.setTime(d.getTime()+o.expires*864e5);s+='; expires='+d.toUTCString();}s+='; path=/';document.cookie=s;return v;};}</script>
<script src="/assets/js/popper.min.js"></script>
<script src="/assets/js/bootstrap.min.js"></script>
<script>/* 光年模板的 main.min.js 依赖 PerfectScrollbar，站点未引入该库，给个空实现避免报错 */if(typeof PerfectScrollbar==='undefined'){window.PerfectScrollbar=function(){return{update:function(){},destroy:function(){}};};}</script>
<script src="/assets/js/main.min.js"></script>
<script src="/assets/js/bootstrap-notify.min.js"></script>
<script src="/assets/js/app.js?v=20261123f"></script>
<?php if ($extraJs !== ''): ?>
<script><?= $extraJs ?></script>
<?php endif; ?>
<?php
// 「为爱发电」只在用户端「概览」页弹，其余后台/控制台页面不打扰
$__loveScript = $_SERVER['SCRIPT_NAME'] ?? '';
if (($GLOBALS['lyt_area'] ?? 'console') !== 'admin' && $__loveScript === '/console/index.php') {
    love_popup_render();
}
?>
</body>
</html>
<?php
}