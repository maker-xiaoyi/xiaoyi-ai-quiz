<?php
require_once __DIR__ . '/includes/auth.php';

$me       = current_user();
$siteName = setting('site_name', APP_NAME);
$siteDesc = setting('site_desc', '给小易答题脚本配一个会自己学习的题库后端');
$purchase = setting('purchase_url', '');
$contactQq = setting('contact_qq', '');
$icp      = setting('icp_no', '');
$policeNo = setting('police_no', '');
$policeUrl = setting('police_url', 'https://beian.mps.gov.cn');
$regOpen  = setting('register_enabled', '1') === '1';
?>
<!DOCTYPE html>
<html lang="zh">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0, viewport-fit=cover">
<title><?= e($siteName) ?> - <?= e($siteDesc) ?></title>
<meta name="description" content="<?= e($siteName) ?>：多用户题库托管服务。题库命中秒回，未命中由 AI 现答并自动入库，支持 OCS 网课助手一键对接。">
<meta name="keywords" content="题库,AI答题,网课助手,OCS,答题脚本,小易">
<link rel="shortcut icon" href="<?= e(site_favicon_url()) ?>">
<link rel="stylesheet" type="text/css" href="/assets/css/materialdesignicons.min.css">
<link rel="stylesheet" type="text/css" href="/assets/css/site.css?v=20261122k">
</head>
<body class="site-body">

<nav class="site-nav">
  <div class="site-nav-inner">
    <a class="site-brand" href="/">
      <img src="<?= e(site_favicon_url()) ?>" alt="">
      <span><?= e($siteName) ?></span>
    </a>
    <div class="site-nav-links">
<?php if ($me): ?>
      <a href="/console/index.php" class="btn-ink"><i class="mdi mdi-view-dashboard-outline"></i> 进入控制台</a>
<?php else: ?>
      <a href="/login.php" class="btn-line">登录</a>
      <?php if ($regOpen): ?><a href="/register.php" class="btn-ink">注册</a><?php endif; ?>
<?php endif; ?>
    </div>
  </div>
</nav>

<header class="hero">
  <div class="hero-badge"><i class="mdi mdi-flash-outline"></i> 题库命中 1 毫秒，未收录交给 AI</div>
  <h1><?= e($siteName) ?><br><em>会自己学习的答题后端</em></h1>
  <p class="lead-txt">
    把题库交给它：收录过的题直接返回答案，没收录的题交给 AI 现场作答，答完自动存进你的题库。
    下次遇到同一道题，就不用再花一次 AI 的钱。
  </p>
  <div class="hero-actions">
<?php if ($me): ?>
    <a href="/console/index.php" class="btn-ink"><i class="mdi mdi-rocket-launch-outline"></i> 进入控制台</a>
<?php elseif ($regOpen): ?>
    <a href="/register.php" class="btn-ink"><i class="mdi mdi-account-plus-outline"></i> 免费注册</a>
    <a href="/login.php" class="btn-line">已有账号，去登录</a>
<?php else: ?>
    <a href="/login.php" class="btn-ink">登录账号</a>
<?php endif; ?>
  </div>
  <div class="hero-note"><?= $regOpen ? '注册需邀请码，注册即送体验次数' : '当前仅开放登录，注册通道暂停' ?></div>
</header>

<section class="section">
  <div class="section-head">
    <h2>它是怎么答题的</h2>
    <p>三层检索从便宜到贵，能省的钱一分不花</p>
  </div>
  <div class="feature-grid">
    <div class="feature-card">
      <div class="feature-ico"><i class="mdi mdi-lightning-bolt-outline"></i></div>
      <h3>第一层 · 精确命中</h3>
      <p>题干去掉空格、标点和选项后做归一化，再用哈希索引直连。命中就是 1 毫秒的事，不消耗任何 AI 费用。</p>
    </div>
    <div class="feature-card">
      <div class="feature-ico"><i class="mdi mdi-magnify-scan"></i></div>
      <h3>第二层 · 相似检索</h3>
      <p>表述略有出入、多两个字少一句话的题，用中文二元分词全文检索找最像的几条，相似度够了才采纳。</p>
    </div>
    <div class="feature-card">
      <div class="feature-ico"><i class="mdi mdi-robot-outline"></i></div>
      <h3>第三层 · AI 兜底</h3>
      <p>库里真的没有，才调用你在后台配置的 AI 接口作答。答案标注为待核验，同时写回题库，下次直接命中。</p>
    </div>
    <div class="feature-card">
      <div class="feature-ico"><i class="mdi mdi-shield-lock-outline"></i></div>
      <h3>题库完全私有</h3>
      <p>每个账号的题库独立存储，查询时强制按账号隔离，互相看不到。也可以选择把题共享进公共池，换取更高每日额度。</p>
    </div>
  </div>
</section>

<div class="metric-band">
  <div class="metric-inner">
    <div><div class="metric-num">3 级</div><div class="metric-label">检索层级，逐层兜底</div></div>
    <div><div class="metric-num">&lt; 50ms</div><div class="metric-label">题库命中响应</div></div>
    <div><div class="metric-num">自动</div><div class="metric-label">未收录题回流入库</div></div>
    <div><div class="metric-num">按次</div><div class="metric-label">次数计费，用多少扣多少</div></div>
  </div>
</div>

<section class="section">
  <div class="section-head">
    <h2>三步接上你的答题脚本</h2>
    <p>不需要改代码，填两个值就能用</p>
  </div>
  <div class="steps">
    <div class="step-item">
      <h3>注册账号</h3>
      <p>凭邀请码注册，注册即得赠送次数，够先跑通一轮测试。</p>
    </div>
    <div class="step-item">
      <h3>领取密钥</h3>
      <p>在控制台「API 密钥」里新建一条，复制接口地址和密钥。密钥只在创建时显示一次。</p>
    </div>
    <div class="step-item">
      <h3>填进脚本</h3>
      <p>把地址和密钥填进 OCS 的自定义题库配置里，识别不出的题就会自动来问这里。</p>
    </div>
  </div>
</section>

<div class="cta-box">
  <div class="cta-inner">
    <h2>从一道题开始，把题库养起来</h2>
    <p>题库是空的没关系，AI 会边答边存，用着用着自己就长起来了。</p>
<?php if ($me): ?>
    <a href="/console/index.php" class="btn-ink">进入控制台</a>
<?php elseif ($regOpen): ?>
    <a href="/register.php" class="btn-ink">立即注册</a>
    <a href="/login.php" class="btn-ghost-light">我有账号</a>
<?php else: ?>
    <a href="/login.php" class="btn-ink">登录</a>
<?php endif; ?>
  </div>
</div>

<footer class="site-footer">
  <div class="footer-inner">
    <div class="footer-links">
      <a href="/">首页</a>
      <a href="/login.php">登录</a>
<?php if ($regOpen): ?><a href="/register.php">注册</a><?php endif; ?>
<?php if ($purchase !== ''): ?><a href="<?= e($purchase) ?>" target="_blank" rel="noopener">购买次数</a><?php endif; ?>
<?php if ($contactQq !== ''): ?><a href="javascript:;">客服 QQ：<?= e($contactQq) ?></a><?php endif; ?>
    </div>
    <div class="footer-beian">
<?php if ($icp !== ''): ?>
      <a href="https://beian.miit.gov.cn" target="_blank" rel="noopener"><?= e($icp) ?></a>
<?php endif; ?>
<?php if ($policeNo !== ''): ?>
      <a href="<?= e($policeUrl) ?>" target="_blank" rel="noopener">
        <img src="/assets/images/beian-police.png" alt=""><?= e($policeNo) ?>
      </a>
<?php endif; ?>
    </div>
    <div class="footer-copy">© <?= date('Y') ?> <?= e($siteName) ?>. 保留所有权利。</div>
  </div>
</footer>

</body>
</html>