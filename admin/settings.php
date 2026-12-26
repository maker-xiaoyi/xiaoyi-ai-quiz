<?php
require_once __DIR__ . '/../includes/layout.php';
require_once __DIR__ . '/../includes/mailer.php';
require_once __DIR__ . '/../includes/invite.php';
$me  = require_admin();

$TABS = [
    'site'     => ['站点信息',   'mdi-web'],
    'register' => ['注册与邀请', 'mdi-account-plus-outline'],
    'mail'     => ['邮件服务',   'mdi-email-outline'],
    'pay'      => ['付费与联系', 'mdi-cart-outline'],
    'love'     => ['为爱发电',   'mdi-heart-outline'],
    'notice'   => ['网站公告',   'mdi-bullhorn-outline'],
];

if (is_post()) {
    csrf_verify();
    $group = post_str('group');

    if ($group === 'site') {
        $favicon = post_str('site_favicon');
        // 有选文件就优先用上传结果，覆盖手填的地址
        if (!empty($_FILES['favicon_file']['name'])) {
            try {
                $favicon = favicon_upload($_FILES['favicon_file']);
                flash_set('网站图标已更新', 'ok');
            } catch (Throwable $ex) {
                // 上传失败要保留原图标，不能因为手填框是空的就把设置清掉
                $prev = (string)setting('site_favicon');
                if ($prev !== '') {
                    $favicon = $prev;
                }
                flash_set('图标上传失败：' . $ex->getMessage(), 'danger');
            }
        }
        settings_save_many([
            'site_name' => post_str('site_name', APP_NAME),
            'site_desc' => post_str('site_desc'),
            'site_url'  => rtrim(post_str('site_url'), '/'),
            'icp_no'    => post_str('icp_no'),
            'police_no' => post_str('police_no'),
            'police_url'=> post_str('police_url', 'https://beian.mps.gov.cn'),
            'site_favicon' => $favicon,
        ]);
        flash_set('站点信息已保存', 'ok');
    } elseif ($group === 'notice') {
        $lv = (string)($_POST['notice_level'] ?? 'info');
        settings_save_many([
            'notice_enabled' => !empty($_POST['notice_enabled']) ? '1' : '0',
            'notice_level'   => in_array($lv, ['info', 'warn', 'danger'], true) ? $lv : 'info',
            'notice_title'   => trim((string)($_POST['notice_title'] ?? '')) ?: '网站公告',
            'notice_text'    => trim(str_replace(["\r\n", "\r"], "\n", (string)($_POST['notice_text'] ?? ''))),
        ]);
        flash_set('公告已保存', 'ok');
    } elseif ($group === 'register') {
        settings_save_many([
            'register_enabled'  => !empty($_POST['register_enabled']) ? '1' : '0',
            'email_reg_enabled' => !empty($_POST['email_reg_enabled']) ? '1' : '0',
            'email_suffixes'    => post_str('email_suffixes'),
            'register_gift'     => (string)max(0, (int)($_POST['register_gift'] ?? 0)),
        ]);
        flash_set('注册设置已保存', 'ok');
    } elseif ($group === 'invite') {
        settings_save_many([
            'invite_enabled'        => !empty($_POST['invite_enabled']) ? '1' : '0',
            'invite_required'       => !empty($_POST['invite_required']) ? '1' : '0',
            'invite_reward_inviter' => (string)max(0, (int)($_POST['invite_reward_inviter'] ?? 0)),
            'invite_reward_invitee' => (string)max(0, (int)($_POST['invite_reward_invitee'] ?? 0)),
        ]);
        flash_set('邀请设置已保存', 'ok');
    } elseif ($group === 'mail') {
        $data = [
            'mail_verify_enabled' => !empty($_POST['mail_verify_enabled']) ? '1' : '0',
            'smtp_host'      => post_str('smtp_host'),
            'smtp_port'      => (string)max(1, min(65535, (int)($_POST['smtp_port'] ?? 465))),
            'smtp_secure'    => in_array(post_str('smtp_secure'), ['ssl', 'tls', 'none'], true) ? post_str('smtp_secure') : 'ssl',
            'smtp_user'      => post_str('smtp_user'),
            'smtp_from'      => post_str('smtp_from'),
            'smtp_from_name' => post_str('smtp_from_name'),
            'smtp_timeout'   => (string)max(3, min(60, (int)($_POST['smtp_timeout'] ?? 10))),
        ];
        $newPass = (string)($_POST['smtp_pass'] ?? '');
        if (trim($newPass) !== '') {
            $data['smtp_pass'] = trim($newPass);
        }
        settings_save_many($data);
        flash_set('邮件设置已保存', 'ok');
    } elseif ($group === 'pay') {
        settings_save_many([
            'purchase_url'   => post_str('purchase_url'),
            'contact_qq'     => post_str('contact_qq'),
            'contact_note'   => post_str('contact_note'),
            'recharge_plans' => post_str('recharge_plans'),
        ]);
        flash_set('付费与联系方式已保存', 'ok');
    } elseif ($group === 'love') {
        settings_save_many([
            'love_popup_enabled'     => !empty($_POST['love_popup_enabled']) ? '1' : '0',
            'love_popup_title'       => post_str('love_popup_title', '为爱发电 · 共建题库'),
            'love_popup_content'     => post_str('love_popup_content'),
            'love_popup_btn_private' => post_str('love_popup_btn_private', '存入私人题库'),
            'love_popup_btn_public'  => post_str('love_popup_btn_public', '存入公共题库'),
            'love_popup_note'        => post_str('love_popup_note'),
        ]);
        flash_set('为爱发电设置已保存', 'ok');
    }

    // 保存后回到原来那一页
    $back = post_str('_tab');
    redirect('/admin/settings.php' . (isset($TABS[$back]) ? '?tab=' . rawurlencode($back) : ''));
}

$tab = (string)($_GET['tab'] ?? 'site');
if (!isset($TABS[$tab])) { $tab = 'site'; }

$invEnabled = setting('invite_enabled', '1') === '1';
$rewardIn   = setting_int('invite_reward_inviter', 20);
$rewardOut  = setting_int('invite_reward_invitee', 10);
$noticeOn    = setting('notice_enabled', '0') === '1';
$noticeLevel = setting('notice_level', 'info');
if (!in_array($noticeLevel, ['info', 'warn', 'danger'], true)) { $noticeLevel = 'info'; }
$noticeTitle = trim((string)setting('notice_title', '网站公告')) ?: '网站公告';
$noticeText  = (string)setting('notice_text');
$suffixList = array_filter(array_map('trim', preg_split('/[\s,，;；]+/u', setting('email_suffixes', default_email_suffixes()))));

layout_start('系统设置', '/admin/settings.php', 'admin');
?>
<div class="set-tabs" id="set-tabs">
<?php foreach ($TABS as $k => [$label, $icon]): ?>
  <button type="button" class="set-tab<?= $k === $tab ? ' active' : '' ?>" data-tab="<?= $k ?>">
    <i class="mdi <?= $icon ?>"></i> <?= e($label) ?>
  </button>
<?php endforeach; ?>
</div>

<!-- ========== 站点信息 ========== -->
<section class="set-pane<?= $tab === 'site' ? ' active' : '' ?>" data-pane="site">
  <form method="post" enctype="multipart/form-data">
    <?= csrf_field() ?>
    <input type="hidden" name="group" value="site">
    <input type="hidden" name="_tab" value="site">
    <div class="row g-3">
      <div class="col-12 col-xl-8">
        <div class="card">
          <div class="card-header"><span class="card-title-line"><i class="mdi mdi-web"></i> 站点信息</span></div>
          <div class="card-body">
            <div class="mb-3">
              <label class="form-label">站点名称</label>
              <input type="text" name="site_name" class="form-control" value="<?= e(setting('site_name', APP_NAME)) ?>" maxlength="40">
            </div>
            <div class="mb-3">
              <label class="form-label">站点副标题</label>
              <input type="text" name="site_desc" class="form-control" value="<?= e(setting('site_desc')) ?>" maxlength="120">
              <div class="form-text">显示在首页标题与浏览器标签上。</div>
            </div>
            <div class="mb-3">
              <label class="form-label">站点地址</label>
              <input type="text" name="site_url" class="form-control" value="<?= e(setting('site_url')) ?>" placeholder="https://你的域名">
              <div class="form-text">用来生成用户的邀请链接。留空则自动取浏览器当前域名，建议填上正式域名。</div>
            </div>
            <div class="mb-3">
              <label class="form-label">ICP 备案号</label>
              <input type="text" name="icp_no" class="form-control" value="<?= e(setting('icp_no')) ?>" placeholder="例如：京ICP备00000000号">
              <div class="form-text">留空则页脚不显示。</div>
            </div>
            <div class="row g-3">
              <div class="col-12 col-sm-7">
                <label class="form-label">公安联网备案号</label>
                <input type="text" name="police_no" class="form-control" value="<?= e(setting('police_no')) ?>" placeholder="例如：京公网安备 11000000000000号">
              </div>
              <div class="col-12 col-sm-5">
                <label class="form-label">备案查询链接</label>
                <input type="text" name="police_url" class="form-control" value="<?= e(setting('police_url', 'https://beian.mps.gov.cn')) ?>">
              </div>
            </div>
          </div>
        </div>
      </div>

      <div class="col-12 col-xl-4">
        <div class="card">
          <div class="card-header"><span class="card-title-line"><i class="mdi mdi-image-outline"></i> 网站图标</span></div>
          <div class="card-body">
            <div class="fav-preview">
              <img src="<?= e(site_favicon_url()) ?>" alt="当前图标">
              <div>
                <div style="font-size:13px;font-weight:600;color:#33383d;">当前图标</div>
                <div style="font-size:11.5px;color:#8a9199;margin-top:2px;">浏览器标签页与侧边栏共用</div>
              </div>
            </div>
            <div class="mb-3">
              <label class="form-label">上传新图标</label>
              <input type="file" name="favicon_file" class="form-control" accept=".png,.jpg,.jpeg,.gif,.webp,.ico">
              <div class="form-text">png / jpg / gif / webp / ico，不超过 512KB，建议 128×128 以上。</div>
            </div>
            <div>
              <label class="form-label">或直接填图片地址</label>
              <input type="text" name="site_favicon" class="form-control" value="<?= e(setting('site_favicon')) ?>" placeholder="/assets/images/logo-ico.png">
              <div class="form-text">留空则用默认图标。上传成功后这里会自动填成新地址。</div>
            </div>
          </div>
        </div>
      </div>
    </div>
    <div class="mt-3">
      <button type="submit" class="btn btn-dark">保存</button>
    </div>
  </form>
</section>

<!-- ========== 注册与邀请 ========== -->
<section class="set-pane<?= $tab === 'register' ? ' active' : '' ?>" data-pane="register">
  <div class="row g-3">
    <div class="col-12 col-xl-6">
      <div class="card">
        <div class="card-header"><span class="card-title-line"><i class="mdi mdi-account-plus-outline"></i> 注册设置</span></div>
        <div class="card-body">
          <form method="post">
            <?= csrf_field() ?>
            <input type="hidden" name="group" value="register">
            <input type="hidden" name="_tab" value="register">
            <div class="form-check form-switch mb-3">
              <input class="form-check-input" type="checkbox" name="register_enabled" id="reg-open" value="1"
                     <?= setting('register_enabled', '1') === '1' ? 'checked' : '' ?>>
              <label class="form-check-label" for="reg-open">开放注册</label>
              <div class="form-text">关闭后注册页显示「暂未开放」，已有账号不受影响。</div>
            </div>
            <div class="form-check form-switch mb-3">
              <input class="form-check-input" type="checkbox" name="email_reg_enabled" id="reg-email" value="1"
                     <?= email_reg_enabled() ? 'checked' : '' ?>>
              <label class="form-check-label" for="reg-email">开启邮箱自助注册</label>
              <div class="form-text">
                开启后填邮箱 + 验证码即可注册。关闭后必须凭邀请码注册，账号仍然是邮箱。
              </div>
            </div>
            <div class="mb-3">
              <label class="form-label">支持的邮箱后缀</label>
              <textarea name="email_suffixes" class="form-control" rows="5"
                        placeholder="qq.com, 163.com, gmail.com"><?= e(setting('email_suffixes', default_email_suffixes())) ?></textarea>
              <div class="form-text">一行一个或用逗号分隔，注册时必须使用这里列出的后缀。留空表示不限制后缀。</div>
            </div>
            <div class="mb-3">
              <label class="form-label">注册赠送次数</label>
              <input type="number" name="register_gift" class="form-control" style="max-width:160px;"
                     value="<?= setting_int('register_gift', 10) ?>" min="0">
              <div class="form-text">填 0 表示不赠送。</div>
            </div>
            <button type="submit" class="btn btn-dark" id="save-register">保存</button>
          </form>
        </div>
      </div>
    </div>

    <div class="col-12 col-xl-6">
      <div class="card mb-3">
        <div class="card-header"><span class="card-title-line"><i class="mdi mdi-account-multiple-plus-outline"></i> 邀请好友</span></div>
        <div class="card-body">
          <form method="post">
            <?= csrf_field() ?>
            <input type="hidden" name="group" value="invite">
            <input type="hidden" name="_tab" value="register">
            <div class="form-check form-switch mb-3">
              <input class="form-check-input" type="checkbox" name="invite_enabled" id="inv-on" value="1"
                     <?= $invEnabled ? 'checked' : '' ?>>
              <label class="form-check-label" for="inv-on">开启邀请功能</label>
              <div class="form-text">
                开启后每个用户都有自己的专属邀请码和邀请链接。关闭后注册页不显示邀请码框，用户中心也进不去邀请页。
              </div>
            </div>
            <div class="form-check form-switch mb-3">
              <input class="form-check-input" type="checkbox" name="invite_required" id="inv-must" value="1"
                     <?= setting('invite_required', '0') === '1' ? 'checked' : '' ?>>
              <label class="form-check-label" for="inv-must">注册必须填邀请码</label>
              <div class="form-text">
                开启后没有邀请码就无法注册，适用于控制用户量。关闭时邀请码选填，
                不填的注册没有邀请人，也不发任何邀请奖励。
              </div>
            </div>
            <div class="row g-3 mb-3">
              <div class="col-12 col-sm-6">
                <label class="form-label">邀请人奖励</label>
                <input type="number" name="invite_reward_inviter" class="form-control"
                       value="<?= $rewardIn ?>" min="0">
                <div class="form-text">每成功邀请 1 人，邀请人得几次。0 = 不奖励。</div>
              </div>
              <div class="col-12 col-sm-6">
                <label class="form-label">被邀请人奖励</label>
                <input type="number" name="invite_reward_invitee" class="form-control"
                       value="<?= $rewardOut ?>" min="0">
                <div class="form-text">新用户填了邀请码额外得几次（在注册赠送之外）。</div>
              </div>
            </div>
            <div class="alert alert-light border py-2 mb-3" style="font-size:12.5px;color:#6b7280;">
              当前规则：填了有效邀请码注册，你得 <strong><?= $rewardIn ?></strong> 次，对方额外得 <strong><?= $rewardOut ?></strong> 次，
              注册成功时立刻发放并记入次数流水。<br>
              没填邀请码的注册视为没有邀请人，不建立关系也不发次数。
            </div>
            <button type="submit" class="btn btn-dark">保存</button>
          </form>
        </div>
      </div>

    </div>
  </div>
</section>

<!-- ========== 邮件服务 ========== -->
<section class="set-pane<?= $tab === 'mail' ? ' active' : '' ?>" data-pane="mail">
  <div class="row g-3">
    <div class="col-12 col-xl-7">
      <div class="card">
        <div class="card-header"><span class="card-title-line"><i class="mdi mdi-email-outline"></i> 邮件服务</span></div>
        <div class="card-body">
          <form method="post">
            <?= csrf_field() ?>
            <input type="hidden" name="group" value="mail">
            <input type="hidden" name="_tab" value="mail">

<?php if (smtp_configured()): ?>
            <div class="alert alert-success py-2 mb-3" style="font-size:13px;">
              发件配置已就绪：<?= e(smtp_from_address(smtp_config())) ?>
            </div>
<?php else: ?>
            <div class="alert alert-warning py-2 mb-3" style="font-size:13px;">
              尚未配置 SMTP 服务器，邮箱验证码无法发送。
            </div>
<?php endif; ?>

            <div class="form-check form-switch mb-3">
              <input class="form-check-input" type="checkbox" name="mail_verify_enabled" id="mail-verify" value="1"
                     <?= setting('mail_verify_enabled', '1') === '1' ? 'checked' : '' ?>>
              <label class="form-check-label" for="mail-verify">注册需要邮箱验证码</label>
              <div class="form-text">
                开启后注册必须先收验证码并填写。<strong>如果 SMTP 还没配好，注册页会直接提示「邮件服务尚未配置」并且无法注册。</strong>
              </div>
            </div>

            <div class="row g-3 mb-3">
              <div class="col-12 col-sm-6">
                <label class="form-label">SMTP 服务器</label>
                <input type="text" name="smtp_host" class="form-control" value="<?= e(setting('smtp_host')) ?>" placeholder="smtp.qq.com">
              </div>
              <div class="col-6 col-sm-3">
                <label class="form-label">端口</label>
                <input type="number" name="smtp_port" class="form-control" value="<?= (int)setting('smtp_port', '465') ?>" min="1" max="65535">
              </div>
              <div class="col-6 col-sm-3">
                <label class="form-label">加密方式</label>
                <select name="smtp_secure" class="form-select">
<?php foreach (['ssl' => 'SSL (465)', 'tls' => 'STARTTLS (587)', 'none' => '不加密 (25)'] as $k => $label): ?>
                  <option value="<?= $k ?>" <?= setting('smtp_secure', 'ssl') === $k ? 'selected' : '' ?>><?= $label ?></option>
<?php endforeach; ?>
                </select>
              </div>
            </div>

            <div class="mb-3">
              <label class="form-label">SMTP 账号</label>
              <input type="text" name="smtp_user" class="form-control" value="<?= e(setting('smtp_user')) ?>" placeholder="完整的邮箱地址，如 you@qq.com">
            </div>

            <div class="mb-3">
              <label class="form-label">授权码 / 密码</label>
              <input type="password" name="smtp_pass" class="form-control" autocomplete="new-password"
                     placeholder="<?= setting('smtp_pass', '') !== '' ? '已设置，留空表示不修改' : 'QQ / 163 邮箱要填授权码，不是登录密码' ?>">
              <div class="form-text">去邮箱网页版「设置 → 账户」里开启 SMTP 服务后生成授权码。</div>
            </div>

            <div class="row g-3 mb-3">
              <div class="col-12 col-sm-6">
                <label class="form-label">发件邮箱</label>
                <input type="text" name="smtp_from" class="form-control" value="<?= e(setting('smtp_from')) ?>" placeholder="留空则用 SMTP 账号">
              </div>
              <div class="col-12 col-sm-6">
                <label class="form-label">发件人名称</label>
                <input type="text" name="smtp_from_name" class="form-control" value="<?= e(setting('smtp_from_name')) ?>" placeholder="<?= e(setting('site_name', APP_NAME)) ?>">
              </div>
            </div>

            <div class="mb-3">
              <label class="form-label">连接超时（秒）</label>
              <input type="number" name="smtp_timeout" class="form-control" style="max-width:130px;"
                     value="<?= (int)setting('smtp_timeout', '10') ?>" min="3" max="60">
            </div>

            <div class="d-flex flex-wrap align-items-center gap-2">
              <button type="submit" class="btn btn-dark" id="save-mail">保存</button>
              <button type="button" class="btn btn-outline-secondary" id="btn-test-mail">发送测试邮件</button>
              <span id="mail-test-msg" style="font-size:13px;"></span>
            </div>
          </form>
        </div>
      </div>
    </div>
  </div>
</section>

<!-- ========== 付费与联系 ========== -->
<section class="set-pane<?= $tab === 'pay' ? ' active' : '' ?>" data-pane="pay">
  <div class="row g-3">
    <div class="col-12 col-xl-6">
      <div class="card">
        <div class="card-header"><span class="card-title-line"><i class="mdi mdi-cart-outline"></i> 购买方式</span></div>
        <div class="card-body">
          <form method="post">
            <?= csrf_field() ?>
            <input type="hidden" name="group" value="pay">
            <input type="hidden" name="_tab" value="pay">
            <div class="mb-3">
              <label class="form-label">购买链接</label>
              <input type="text" name="purchase_url" class="form-control" value="<?= e(setting('purchase_url')) ?>"
                     placeholder="https://... 用户点「购买次数」时跳转到这里">
            </div>
            <div class="mb-3">
              <label class="form-label">客服 QQ</label>
              <input type="text" name="contact_qq" class="form-control" value="<?= e(setting('contact_qq')) ?>" placeholder="例如：12345678" maxlength="30">
            </div>
            <div class="mb-3">
              <label class="form-label">购买说明</label>
              <textarea name="contact_note" class="form-control" rows="3" maxlength="300"
                        placeholder="例如：付款后把订单号发给客服，客服发你卡密，在控制台兑换即可。"><?= e(setting('contact_note')) ?></textarea>
            </div>
            <div class="mb-3">
              <label class="form-label">充值套餐<span class="text-muted ms-1" style="font-size:12px;font-weight:400;">（仅用于展示，不接支付）</span></label>
              <textarea name="recharge_plans" class="form-control code-lines" rows="6" spellcheck="false" wrap="off"
                        placeholder="[5-2000-适合 1-2 门课程]&#10;[10-5000-适合 3-5 门课程\n适合备考周期较长的同学]"><?= e(setting('recharge_plans')) ?></textarea>
              <div class="form-text">
                一行一个套餐，格式 <code>[金额-次数-简介]</code>，简介可省略。<br>
                例如 <code>[5-2000-适合 1-2 门课程]</code> = 5 元 2000 次，下面显示「适合 1-2 门课程」。<br>
                <strong>一条套餐必须写在同一行</strong>；简介里要换行就写 <code>\n</code>，别按回车（回车会被当成下一个套餐的开头）。<br>
                方括号可以省略，写成 <code>5-2000-简介</code> 也行；格式不对的行会被自动忽略。<br>
                编辑框里的长行可以左右滑动看完整内容（不会自动折行，避免看错行）。
              </div>
            </div>
            <button type="submit" class="btn btn-dark">保存</button>
          </form>
        </div>
      </div>
    </div>

    <div class="col-12 col-xl-6">
      <div class="card">
        <div class="card-header"><span class="card-title-line"><i class="mdi mdi-robot-outline"></i> AI 接口</span></div>
        <div class="card-body">
          <p class="mb-3" style="font-size:13.5px;color:#4b5563;">
            AI 接口配置已独立成页，可添加多个供应商（DeepSeek / 通义千问 / 智谱 / OpenAI / 自建），
            分别设置接口地址、密钥、模型、超时和提示词，并指定其中一条为默认。
          </p>
          <a href="/admin/ai.php" class="btn btn-dark btn-sm"><i class="mdi mdi-arrow-right"></i> 前往 AI 接口</a>
        </div>
      </div>
    </div>
  </div>
</section>

<!-- ========== 为爱发电 ========== -->
<section class="set-pane<?= $tab === 'love' ? ' active' : '' ?>" data-pane="love">
  <div class="row g-3">
    <div class="col-12 col-xl-8">
      <div class="card">
        <div class="card-header"><span class="card-title-line"><i class="mdi mdi-heart-outline"></i> 为爱发电弹窗</span></div>
        <div class="card-body">
          <form method="post">
            <?= csrf_field() ?>
            <input type="hidden" name="group" value="love">
            <input type="hidden" name="_tab" value="love">
            <div class="form-check form-switch mb-3">
              <input class="form-check-input" type="checkbox" name="love_popup_enabled" id="love-on" value="1"
                     <?= setting('love_popup_enabled', '1') === '1' ? 'checked' : '' ?>>
              <label class="form-check-label" for="love-on">启用弹窗</label>
              <div class="form-text">用户有 AI 作答记录、且还没做过选择时弹出。选过之后不再打扰，可在「账号设置」里修改。</div>
            </div>
            <div class="mb-3">
              <label class="form-label">弹窗标题</label>
              <input type="text" name="love_popup_title" class="form-control" maxlength="40"
                     value="<?= e(setting('love_popup_title', '为爱发电 · 共建题库')) ?>">
            </div>
            <div class="mb-3">
              <label class="form-label">弹窗正文</label>
              <textarea name="love_popup_content" class="form-control" rows="4" maxlength="500"><?= e(setting('love_popup_content', "你通过 AI 搜到的题目，是否愿意存入公共题库？\n存入后其他同学也能搜到这道题，题库就是这样一点点攒起来的。\n选择后仍可随时在「账号设置」里修改。")) ?></textarea>
              <div class="form-text">支持换行，每行显示为一段。</div>
            </div>
            <div class="row g-3 mb-3">
              <div class="col-12 col-sm-6">
                <label class="form-label">「私人」按钮文案</label>
                <input type="text" name="love_popup_btn_private" class="form-control" maxlength="20"
                       value="<?= e(setting('love_popup_btn_private', '存入私人题库')) ?>">
              </div>
              <div class="col-12 col-sm-6">
                <label class="form-label">「公共」按钮文案</label>
                <input type="text" name="love_popup_btn_public" class="form-control" maxlength="20"
                       value="<?= e(setting('love_popup_btn_public', '存入公共题库')) ?>">
              </div>
            </div>
            <div class="mb-3">
              <label class="form-label">底部提示</label>
              <input type="text" name="love_popup_note" class="form-control" maxlength="60"
                     value="<?= e(setting('love_popup_note', '选「公共题库」后不再提示')) ?>">
              <div class="form-text">显示在按钮上方的小字，留空则不显示。</div>
            </div>
            <button type="submit" class="btn btn-dark">保存</button>
            <button type="button" class="btn btn-outline-secondary ms-2" id="btn-love-preview">预览效果</button>
          </form>
        </div>
      </div>
    </div>
  </div>
</section>

<!-- ========== 网站公告 ========== -->
<section class="set-pane<?= $tab === 'notice' ? ' active' : '' ?>" data-pane="notice">
  <div class="row g-3">
    <div class="col-12 col-xl-8">
      <div class="card">
        <div class="card-header"><span class="card-title-line"><i class="mdi mdi-bullhorn-outline"></i> 网站公告</span></div>
        <div class="card-body">
          <form method="post">
            <?= csrf_field() ?>
            <input type="hidden" name="group" value="notice">
            <input type="hidden" name="_tab" value="notice">

            <div class="form-check form-switch mb-3">
              <input class="form-check-input" type="checkbox" role="switch" name="notice_enabled" id="notice-on" value="1"
                     <?= $noticeOn ? 'checked' : '' ?>>
              <label class="form-check-label" for="notice-on">在用户端显示公告弹窗</label>
            </div>

            <div class="mb-3">
              <label class="form-label">公告标题</label>
              <input type="text" name="notice_title" class="form-control" maxlength="40"
                     value="<?= e($noticeTitle) ?>" placeholder="网站公告">
              <div class="form-text">留空则显示「网站公告」</div>
            </div>

            <div class="mb-3" style="max-width:280px;">
              <label class="form-label">公告样式</label>
              <select name="notice_level" class="form-select">
                <option value="info"   <?= $noticeLevel === 'info' ? 'selected' : '' ?>>蓝色 · 一般通知</option>
                <option value="warn"   <?= $noticeLevel === 'warn' ? 'selected' : '' ?>>黄色 · 需要注意</option>
                <option value="danger" <?= $noticeLevel === 'danger' ? 'selected' : '' ?>>红色 · 重要提醒</option>
              </select>
            </div>

            <div class="mb-3">
              <label class="form-label">公告内容</label>
              <textarea name="notice_text" class="form-control" rows="4"
                        placeholder="一行一条，前台按行换行显示"><?= e($noticeText) ?></textarea>
              <div class="form-text">
                用户点「知道了」后这条不再显示；<strong>改了内容会重新显示给所有人</strong>。
                关掉上面的开关则全站立刻隐藏。
              </div>
            </div>

            <button type="submit" class="btn btn-dark">保存</button>
          </form>
        </div>
      </div>

      <?php if ($noticeOn && trim($noticeText) !== ''): ?>
      <div class="card mt-3">
        <div class="card-header"><span class="card-title-line"><i class="mdi mdi-eye-outline"></i> 弹窗预览</span></div>
        <div class="card-body site-notice-preview-wrap">
          <div class="site-notice-mask">
            <div class="site-notice-dialog site-notice-<?= e($noticeLevel) ?>">
              <div class="site-notice-head">
                <i class="mdi mdi-bullhorn-outline"></i>
                <h5 class="site-notice-title"><?= e($noticeTitle) ?></h5>
                <button type="button" class="site-notice-x" disabled>&times;</button>
              </div>
              <div class="site-notice-body"><?= nl2br(e($noticeText)) ?></div>
              <div class="site-notice-foot">
                <button type="button" class="btn btn-dark site-notice-ok" disabled>我知道了</button>
              </div>
            </div>
          </div>
          <div class="form-text" style="margin-top:10px;">这是预览，按钮不可点。手机上前台会铺满整个屏幕并带半透明遮罩。</div>
        </div>
      </div>
      <?php endif; ?>
    </div>
  </div>
</section>

<div class="modal fade" id="lovePreview" tabindex="-1" aria-hidden="true">
  <div class="modal-dialog modal-dialog-centered modal-dialog-scrollable">
    <div class="modal-content love-content">
      <div class="modal-header love-header">
        <h5 class="modal-title" id="lp-title"></h5>
        <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="关闭"></button>
      </div>
      <div class="modal-body">
        <div class="love-text" id="lp-text"></div>
        <div class="love-note" id="lp-note"></div>
      </div>
      <div class="modal-footer love-footer">
        <button type="button" class="btn btn-light love-btn" id="lp-pri"></button>
        <button type="button" class="btn btn-dark love-btn" id="lp-pub"></button>
      </div>
    </div>
  </div>
</div>

<script>
(function () {
  var tabs  = document.querySelectorAll('.set-tab');
  var panes = document.querySelectorAll('.set-pane');

  function activate(name, push) {
    tabs.forEach(function (t) { t.classList.toggle('active', t.dataset.tab === name); });
    panes.forEach(function (p) { p.classList.toggle('active', p.dataset.pane === name); });
    // 所有表单的 _tab 跟着走，保存后能回到这一页
    document.querySelectorAll('input[name="_tab"]').forEach(function (i) { i.value = name; });
    if (push && history.replaceState) {
      history.replaceState(null, '', '?tab=' + encodeURIComponent(name));
    }
    var act = document.querySelector('.set-tab.active');
    if (act && act.scrollIntoView) {
      act.scrollIntoView({ block: 'nearest', inline: 'center' });
    }
  }

  tabs.forEach(function (t) {
    t.addEventListener('click', function () { activate(t.dataset.tab, true); });
  });

  var cur = document.querySelector('.set-tab.active');
  if (cur) activate(cur.dataset.tab, false);

  /* 标签栏可横向滑动时，用边缘渐隐提示还有内容 */
  var bar = document.getElementById('set-tabs');
  function hintScroll() {
    if (!bar) return;
    bar.classList.toggle('fade-l', bar.scrollLeft > 2);
    bar.classList.toggle('fade-r', bar.scrollLeft + bar.clientWidth < bar.scrollWidth - 2);
  }
  if (bar) {
    bar.addEventListener('scroll', hintScroll, { passive: true });
    window.addEventListener('resize', hintScroll);
    hintScroll();
  }

  /* 为爱发电弹窗预览：用当前表单里的值（还没保存也能看） */
  var lpBtn = document.getElementById('btn-love-preview');
  if (lpBtn) {
    lpBtn.addEventListener('click', function () {
      var form = document.querySelector('[data-pane="love"] form');
      if (!form) return;
      var val = function (n) { var e = form.querySelector('[name="' + n + '"]'); return e ? e.value : ''; };
      var esc = function (s) { return s.replace(/&/g, '&amp;').replace(/</g, '&lt;').replace(/>/g, '&gt;'); };
      document.getElementById('lp-title').textContent = val('love_popup_title');
      document.getElementById('lp-text').innerHTML = val('love_popup_content')
        .split('\n')
        .filter(function (l) { return l.trim() !== ''; })
        .map(function (l) { return '<div>' + esc(l) + '</div>'; })
        .join('');
      var note = val('love_popup_note');
      var nEl = document.getElementById('lp-note');
      nEl.style.display = note ? '' : 'none';
      nEl.innerHTML = note ? '<i class="mdi mdi-information-outline"></i> ' + esc(note) : '';
      document.getElementById('lp-pri').textContent = val('love_popup_btn_private');
      document.getElementById('lp-pub').textContent = val('love_popup_btn_public');
      new bootstrap.Modal(document.getElementById('lovePreview')).show();
    });
  }

  /* 测试邮件 */
  var btn = document.getElementById('btn-test-mail');
  var msg = document.getElementById('mail-test-msg');
  if (btn) {
    btn.addEventListener('click', function () {
      btn.disabled = true;
      msg.style.color = '#6b7280';
      msg.textContent = '发送中…';
      var fd = new FormData();
      fd.append('_csrf', <?= json_encode(csrf_token()) ?>);
      fetch('/api/test_mail.php', { method: 'POST', body: fd, credentials: 'same-origin', headers: { 'X-Requested-With': 'XMLHttpRequest' } })
        .then(function (r) { return r.json().catch(function () { return { ok: false, msg: '服务器返回异常' }; }); })
        .then(function (j) {
          msg.textContent = j.msg || (j.ok ? '已发送' : '发送失败');
          msg.style.color = j.ok ? '#1a7f37' : '#d1242f';
          btn.disabled = false;
        })
        .catch(function () {
          msg.textContent = '请求失败，请重试';
          msg.style.color = '#d1242f';
          btn.disabled = false;
        });
    });
  }
})();
</script>
<?php layout_end(); ?>