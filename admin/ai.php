<?php
/**
 * AI 接口 —— 多供应商管理
 * 每个供应商独立配置 base_url / api_key / model / 超时 / 提示词，
 * 同一时刻只有一个「默认」供应商真正被 api/search.php 使用。
 */
require_once __DIR__ . '/../includes/layout.php';
$me  = require_admin();
$pdo = db();

/** 密钥打码：只露头 6 位和尾 4 位 */
function mask_key(string $k): string
{
    $k = trim($k);
    if ($k === '') return '—';
    $len = strlen($k);
    if ($len <= 12) return substr($k, 0, 2) . '****';
    return substr($k, 0, 6) . '****' . substr($k, -4);
}

if (is_post()) {
    csrf_verify();
    $action = post_str('action');

    /* 总开关 & 扣次 & 记录保留 */
    if ($action === 'general') {
        $data = [
            'ai_enabled'      => !empty($_POST['ai_enabled']) ? '1' : '0',
            'ai_token_unit'   => (string)max(50, min(1000000, (int)($_POST['ai_token_unit'] ?? 2000))),
            'search_log_keep' => (string)max(10, min(10000, (int)($_POST['search_log_keep'] ?? 300))),
            'sim_threshold'   => (string)max(50, min(100, (int)($_POST['sim_threshold'] ?? 75))),
            'sim_num_check'   => !empty($_POST['sim_num_check']) ? '1' : '0',
        ];
        foreach ($data as $k => $v) {
            $pdo->prepare('INSERT INTO settings (`k`,`v`,updated_at) VALUES (?,?,NOW())
                           ON DUPLICATE KEY UPDATE `v` = VALUES(`v`), updated_at = NOW()')
                ->execute([$k, $v]);
        }
        settings_all(true);   // 让设置缓存失效
        flash_set('AI 设置已保存', 'ok');
        redirect('/admin/ai.php');
    }

    /* 新增 / 编辑供应商 */
    if ($action === 'save') {
        $id     = (int)($_POST['id'] ?? 0);
        $name   = post_str('name');
        $base   = rtrim(post_str('base_url'), '/');
        $key    = post_str('api_key');
        $model  = post_str('model');
        $prompt = post_str('system_prompt');
        $remark = post_str('remark');
        $timeout = max(5, min(120, (int)($_POST['timeout'] ?? 30)));
        $temp    = max(0, min(2, (float)($_POST['temperature'] ?? 0)));
        $maxTok  = max(8, min(8192, (int)($_POST['max_tokens'] ?? 4096)));
        $status  = !empty($_POST['status']) ? 1 : 0;
        $def     = !empty($_POST['is_default']) ? 1 : 0;

        if ($name === '' || $base === '' || $model === '') {
            flash_set('名称、接口地址、模型为必填项', 'warn');
            redirect('/admin/ai.php');
        }

        if ($id > 0) {
            $cur = $pdo->prepare('SELECT * FROM ai_providers WHERE id = ?');
            $cur->execute([$id]);
            $old = $cur->fetch();
            if (!$old) {
                flash_set('供应商不存在', 'warn');
                redirect('/admin/ai.php');
            }
            // 留空不改密钥
            $newKey = ($key === '') ? $old['api_key'] : $key;
            $pdo->prepare('UPDATE ai_providers SET name=?, base_url=?, api_key=?, model=?, system_prompt=?,
                           remark=?, timeout=?, temperature=?, max_tokens=?, status=?, is_default=?, updated_at=NOW()
                           WHERE id=?')
                ->execute([$name, $base, $newKey, $model, $prompt, $remark, $timeout, $temp, $maxTok, $status, $def, $id]);
            flash_set('供应商「' . $name . '」已更新', 'ok');
        } else {
            if ($key === '') {
                flash_set('新增供应商必须填写 API Key', 'warn');
                redirect('/admin/ai.php');
            }
            $pdo->prepare('INSERT INTO ai_providers (name, base_url, api_key, model, system_prompt, remark,
                           timeout, temperature, max_tokens, status, is_default, created_at, updated_at)
                           VALUES (?,?,?,?,?,?,?,?,?,?,?,NOW(),NOW())')
                ->execute([$name, $base, $key, $model, $prompt, $remark, $timeout, $temp, $maxTok, $status, $def]);
            $id = (int)$pdo->lastInsertId();
            flash_set('供应商「' . $name . '」已添加', 'ok');
        }

        // 保证全局只有一个默认
        if ($def === 1) {
            $pdo->prepare('UPDATE ai_providers SET is_default = 0 WHERE id <> ?')->execute([$id]);
        }
        // 一条默认都没有时，自动选一条启用的顶上
        $hasDef = (int)$pdo->query('SELECT COUNT(*) FROM ai_providers WHERE is_default = 1')->fetchColumn();
        if ($hasDef === 0) {
            $first = $pdo->query('SELECT id FROM ai_providers WHERE status = 1 ORDER BY sort_order ASC, id ASC LIMIT 1')->fetchColumn();
            if ($first) {
                $pdo->prepare('UPDATE ai_providers SET is_default = 1 WHERE id = ?')->execute([(int)$first]);
            }
        }
        redirect('/admin/ai.php');
    }

    if ($action === 'default') {
        $id = (int)($_POST['id'] ?? 0);
        $pdo->prepare('UPDATE ai_providers SET is_default = 0')->execute();
        $pdo->prepare('UPDATE ai_providers SET is_default = 1, status = 1 WHERE id = ?')->execute([$id]);
        flash_set('已切换默认供应商', 'ok');
        redirect('/admin/ai.php');
    }

    if ($action === 'status') {
        $id = (int)($_POST['id'] ?? 0);
        $pdo->prepare('UPDATE ai_providers SET status = IF(status = 1, 0, 1) WHERE id = ?')->execute([$id]);
        // 停用的是默认供应商时，自动切到另一条启用的
        $stillDef = (int)$pdo->query('SELECT COUNT(*) FROM ai_providers WHERE is_default = 1 AND status = 1')->fetchColumn();
        if ($stillDef === 0) {
            $pdo->prepare('UPDATE ai_providers SET is_default = 0')->execute();
            $first = $pdo->query('SELECT id FROM ai_providers WHERE status = 1 ORDER BY sort_order ASC, id ASC LIMIT 1')->fetchColumn();
            if ($first) {
                $pdo->prepare('UPDATE ai_providers SET is_default = 1 WHERE id = ?')->execute([(int)$first]);
            }
        }
        flash_set('状态已切换', 'ok');
        redirect('/admin/ai.php');
    }

    if ($action === 'del') {
        $id = (int)($_POST['id'] ?? 0);
        $pdo->prepare('DELETE FROM ai_providers WHERE id = ?')->execute([$id]);
        $stillDef = (int)$pdo->query('SELECT COUNT(*) FROM ai_providers WHERE is_default = 1 AND status = 1')->fetchColumn();
        if ($stillDef === 0) {
            $pdo->prepare('UPDATE ai_providers SET is_default = 0')->execute();
            $first = $pdo->query('SELECT id FROM ai_providers WHERE status = 1 ORDER BY sort_order ASC, id ASC LIMIT 1')->fetchColumn();
            if ($first) {
                $pdo->prepare('UPDATE ai_providers SET is_default = 1 WHERE id = ?')->execute([(int)$first]);
            }
        }
        flash_set('供应商已删除', 'ok');
        redirect('/admin/ai.php');
    }
}

$rows   = $pdo->query('SELECT * FROM ai_providers ORDER BY is_default DESC, sort_order ASC, id ASC')->fetchAll();
$aiOn    = setting('ai_enabled', '1') === '1';
$tokenUnit = max(50, setting_int('ai_token_unit', 2000));
$logKeep   = max(10, setting_int('search_log_keep', 300));
$simThreshold = max(50, min(100, setting_int('sim_threshold', 75)));
$simNumCheck  = setting('sim_num_check', '1') === '1';
$active = null;
foreach ($rows as $r) {
    if ((int)$r['is_default'] === 1 && (int)$r['status'] === 1) { $active = $r; break; }
}

layout_start('AI 接口', '/admin/ai.php', 'admin');
?>
<div class="card">
  <div class="card-header"><span class="card-title-line"><i class="mdi mdi-robot-outline"></i> 通用设置</span></div>
  <div class="card-body">
    <form method="post" class="row g-3 align-items-end">
      <?= csrf_field() ?>
      <input type="hidden" name="action" value="general">
      <div class="col-12 col-md-5">
        <div class="form-check form-switch">
          <input class="form-check-input" type="checkbox" role="switch" name="ai_enabled" id="ai-on" value="1"
                 <?= $aiOn ? 'checked' : '' ?>>
          <label class="form-check-label" for="ai-on">启用 AI 兜底作答</label>
        </div>
        <div class="form-text">题库命中时不调 AI（命中扣 <?= (int)setting_int('hit_cost', 1) ?> 次）；都没命中才走 AI，按 token 计费。</div>
      </div>
      <div class="col-12 col-md-3">
        <label class="form-label">每多少 token 扣 1 次</label>
        <input type="number" name="ai_token_unit" class="form-control" value="<?= (int)$tokenUnit ?>" min="50" max="1000000" step="100">
        <div class="form-text">扣次 =（输入 + 输出 token）÷ 这个数，向上取整，最少扣 1 次</div>
      </div>
      <div class="col-12 col-md-2">
        <label class="form-label">搜题记录保留</label>
        <input type="number" name="search_log_keep" class="form-control" value="<?= (int)$logKeep ?>" min="10" max="10000" step="10">
        <div class="form-text">题库、AI 两类各留这么多条</div>
      </div>
      <div class="col-12 col-md-4">
        <label class="form-label">题库相似度阈值</label>
        <div class="input-group">
          <input type="number" name="sim_threshold" class="form-control" value="<?= (int)$simThreshold ?>" min="50" max="100" step="1">
          <span class="input-group-text">%</span>
        </div>
        <div class="form-text">调高更严、更少误判。100 = 只认一字不差。</div>
      </div>
      <div class="col-12 col-md-5">
        <div class="form-check form-switch">
          <input class="form-check-input" type="checkbox" role="switch" name="sim_num_check" id="sim-num" value="1"
                 <?= $simNumCheck ? 'checked' : '' ?>>
          <label class="form-check-label" for="sim-num">数字和字母必须完全一致才算同一题</label>
        </div>
        <div class="form-text">防「25×4」匹配到「25×6」这类一字之差却是另一道题的误判。</div>
      </div>
      <div class="col-12 col-md-3">
        <button type="submit" class="btn btn-dark w-100">保存</button>
      </div>
    </form>
    <div class="mt-3" style="font-size:13px;">
      当前生效：
      <?php if (!$aiOn): ?>
        <span class="badge bg-secondary">AI 已关闭</span>
      <?php elseif ($active): ?>
        <span class="badge bg-success"><?= e($active['name']) ?></span>
        <span class="text-muted"><?= e($active['model']) ?></span>
      <?php else: ?>
        <span class="badge bg-warning text-dark">没有可用的默认供应商</span>
        <span class="text-muted">请添加一条并设为默认、保持启用</span>
      <?php endif; ?>
    </div>
  </div>
</div>

<div class="card mt-3">
  <div class="card-header d-flex align-items-center justify-content-between flex-wrap gap-2">
    <span class="card-title-line"><i class="mdi mdi-cloud-outline"></i> 供应商列表
      <span class="badge bg-light text-dark ms-1"><?= count($rows) ?></span>
    </span>
    <button class="btn btn-dark btn-sm" data-bs-toggle="modal" data-bs-target="#provModal" id="btn-add-provider">
      <i class="mdi mdi-plus"></i> 添加供应商
    </button>
  </div>
  <div class="card-body p-0">
    <div class="tbl-wrap">
      <table class="table table-hover mb-0">
        <thead>
          <tr>
            <th>ID</th><th>名称</th><th>接口地址</th><th>模型</th><th>密钥</th>
            <th>超时</th><th>状态</th><th>默认</th><th>更新时间</th><th class="tbl-op">操作</th>
          </tr>
        </thead>
        <tbody>
<?php if (!$rows): ?>
          <tr><td colspan="10">
            <div class="empty-state">
              <i class="mdi mdi-robot-confused-outline"></i>
              还没有配置供应商<br>
              <span style="font-size:13px;">添加一个 OpenAI 兼容接口（DeepSeek / 通义 / 智谱 / OpenAI 都可以）</span>
            </div>
          </td></tr>
<?php else: foreach ($rows as $r): ?>
          <tr>
            <td><?= (int)$r['id'] ?></td>
            <td><strong><?= e($r['name']) ?></strong></td>
            <td><?= e($r['base_url']) ?></td>
            <td><?= e($r['model']) ?></td>
            <td><code><?= e(mask_key((string)$r['api_key'])) ?></code></td>
            <td><?= (int)$r['timeout'] ?>s</td>
            <td><?= (int)$r['status'] === 1 ? '<span class="badge bg-success">启用</span>' : '<span class="badge bg-secondary">停用</span>' ?></td>
            <td><?= (int)$r['is_default'] === 1 ? '<span class="badge bg-dark">默认</span>' : '—' ?></td>
            <td><?= e(fmt_dt($r['updated_at'])) ?></td>
            <td class="tbl-op">
              <div class="dropdown">
                <button class="btn btn-sm btn-outline-secondary" data-bs-toggle="dropdown">⋯</button>
                <ul class="dropdown-menu dropdown-menu-end">
                  <li>
                    <button type="button" class="dropdown-item"
                            data-bs-toggle="modal" data-bs-target="#provModal"
                            data-id="<?= (int)$r['id'] ?>"
                            data-name="<?= e($r['name']) ?>"
                            data-base="<?= e($r['base_url']) ?>"
                            data-model="<?= e($r['model']) ?>"
                            data-masked="<?= e(mask_key((string)$r['api_key'])) ?>"
                            data-prompt="<?= e((string)$r['system_prompt']) ?>"
                            data-remark="<?= e((string)$r['remark']) ?>"
                            data-timeout="<?= (int)$r['timeout'] ?>"
                            data-temp="<?= e((string)$r['temperature']) ?>"
                            data-maxtok="<?= (int)$r['max_tokens'] ?>"
                            data-status="<?= (int)$r['status'] ?>"
                            data-default="<?= (int)$r['is_default'] ?>">编辑</button>
                  </li>
<?php if ((int)$r['is_default'] !== 1): ?>
                  <li>
                    <form method="post" class="m-0">
                      <?= csrf_field() ?>
                      <input type="hidden" name="action" value="default">
                      <input type="hidden" name="id" value="<?= (int)$r['id'] ?>">
                      <button type="submit" class="dropdown-item">设为默认</button>
                    </form>
                  </li>
<?php endif; ?>
                  <li>
                    <form method="post" class="m-0">
                      <?= csrf_field() ?>
                      <input type="hidden" name="action" value="status">
                      <input type="hidden" name="id" value="<?= (int)$r['id'] ?>">
                      <button type="submit" class="dropdown-item"><?= (int)$r['status'] === 1 ? '停用' : '启用' ?></button>
                    </form>
                  </li>
                  <li>
                    <form method="post" class="m-0">
                      <?= csrf_field() ?>
                      <input type="hidden" name="action" value="del">
                      <input type="hidden" name="id" value="<?= (int)$r['id'] ?>">
                      <button type="submit" class="dropdown-item text-danger" data-confirm="确定删除供应商「<?= e($r['name']) ?>」？">删除</button>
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
  </div>
</div>

<div class="modal fade" id="provModal" tabindex="-1">
  <div class="modal-dialog modal-dialog-centered modal-dialog-scrollable">
    <div class="modal-content">
      <form method="post">
        <?= csrf_field() ?>
        <input type="hidden" name="action" value="save">
        <input type="hidden" name="id" id="pv-id" value="0">
        <div class="modal-header">
          <h5 class="modal-title" id="pv-title">添加供应商</h5>
          <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
        </div>
        <div class="modal-body">
          <div class="mb-3">
            <label class="form-label">名称 <span class="text-danger">*</span></label>
            <input type="text" name="name" id="pv-name" class="form-control" placeholder="例如 DeepSeek / 通义千问 / 自建" maxlength="60" required>
          </div>
          <div class="mb-3">
            <label class="form-label">接口地址 <span class="text-danger">*</span></label>
            <input type="text" name="base_url" id="pv-base" class="form-control" placeholder="https://api.deepseek.com/v1" required>
            <div class="form-text">兼容 OpenAI 格式，会自动补 <code>/chat/completions</code></div>
          </div>
          <div class="mb-3">
            <label class="form-label">API Key <span class="text-danger" id="pv-key-req">*</span></label>
            <input type="text" name="api_key" id="pv-key" class="form-control" placeholder="以 sk- 开头" autocomplete="off">
            <div class="form-text" id="pv-key-hint" style="display:none;">留空表示不修改，当前：<code id="pv-key-masked"></code></div>
          </div>
          <div class="mb-3">
            <label class="form-label">模型 <span class="text-danger">*</span></label>
            <input type="text" name="model" id="pv-model" class="form-control" placeholder="例如 deepseek-chat" required>
          </div>
          <div class="row g-3 mb-3">
            <div class="col-4">
              <label class="form-label">超时(秒)</label>
              <input type="number" name="timeout" id="pv-timeout" class="form-control" value="30" min="5" max="120">
            </div>
            <div class="col-4">
              <label class="form-label">temperature</label>
              <input type="number" name="temperature" id="pv-temp" class="form-control" value="0" min="0" max="2" step="0.1">
            </div>
            <div class="col-4">
              <label class="form-label">max_tokens</label>
              <input type="number" name="max_tokens" id="pv-maxtok" class="form-control" value="4096" min="8" max="8192">
            </div>
          </div>
          <div class="mb-3">
            <label class="form-label">系统提示词</label>
            <textarea name="system_prompt" id="pv-prompt" class="form-control" rows="4"
                      placeholder="留空使用内置提示词（只输出选项字母）"></textarea>
          </div>
          <div class="mb-3">
            <label class="form-label">备注</label>
            <input type="text" name="remark" id="pv-remark" class="form-control" placeholder="选填，例如「备用」「额度便宜」" maxlength="200">
          </div>
          <div class="d-flex gap-4">
            <div class="form-check form-switch">
              <input class="form-check-input" type="checkbox" role="switch" name="status" id="pv-status" value="1" checked>
              <label class="form-check-label" for="pv-status">启用</label>
            </div>
            <div class="form-check form-switch">
              <input class="form-check-input" type="checkbox" role="switch" name="is_default" id="pv-default" value="1">
              <label class="form-check-label" for="pv-default">设为默认</label>
            </div>
          </div>
        </div>
        <div class="modal-footer">
          <button type="button" class="btn btn-outline-secondary" data-bs-dismiss="modal">取消</button>
          <button type="submit" class="btn btn-dark">保存</button>
        </div>
      </form>
    </div>
  </div>
</div>
<?php
layout_end(<<<'JS'
(function () {
  var m = document.getElementById('provModal');
  if (!m) return;
  m.addEventListener('show.bs.modal', function (ev) {
    var b = ev.relatedTarget;
    var isEdit = b && b.getAttribute('data-id');
    var $ = function (id) { return document.getElementById(id); };
    if (isEdit) {
      $('pv-title').textContent = '编辑供应商';
      $('pv-id').value = b.getAttribute('data-id') || '0';
      $('pv-name').value = b.getAttribute('data-name') || '';
      $('pv-base').value = b.getAttribute('data-base') || '';
      $('pv-model').value = b.getAttribute('data-model') || '';
      $('pv-key').value = '';
      $('pv-key').placeholder = '留空不修改';
      $('pv-key-req').style.display = 'none';
      $('pv-key-hint').style.display = '';
      $('pv-key-masked').textContent = b.getAttribute('data-masked') || '';
      $('pv-prompt').value = b.getAttribute('data-prompt') || '';
      $('pv-remark').value = b.getAttribute('data-remark') || '';
      $('pv-timeout').value = b.getAttribute('data-timeout') || '30';
      $('pv-temp').value = b.getAttribute('data-temp') || '0';
      $('pv-maxtok').value = b.getAttribute('data-maxtok') || '64';
      $('pv-status').checked = b.getAttribute('data-status') === '1';
      $('pv-default').checked = b.getAttribute('data-default') === '1';
    } else {
      $('pv-title').textContent = '添加供应商';
      $('pv-id').value = '0';
      $('pv-name').value = '';
      $('pv-base').value = '';
      $('pv-model').value = '';
      $('pv-key').value = '';
      $('pv-key').placeholder = '以 sk- 开头';
      $('pv-key-req').style.display = '';
      $('pv-key-hint').style.display = 'none';
      $('pv-prompt').value = '';
      $('pv-remark').value = '';
      $('pv-timeout').value = '30';
      $('pv-temp').value = '0';
      $('pv-maxtok').value = '64';
      $('pv-status').checked = true;
      $('pv-default').checked = false;
    }
  });
})();
JS
);