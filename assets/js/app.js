/* 小易AI智能题库 · 后台基础交互 */
(function () {
  'use strict';

  /* ---- 移动端侧边栏开合（若主题脚本未接管则兜底） ---- */
  function asideOpenClass() { return 'lyear-aside-open'; }
  document.addEventListener('click', function (ev) {
    var toggler = ev.target.closest('.lyear-aside-toggler');
    if (toggler) {
      ev.preventDefault();
      document.body.classList.toggle(asideOpenClass());
      return;
    }
    // 侧边栏展开时点击内容区收回
    if (document.body.classList.contains(asideOpenClass())) {
      var aside = ev.target.closest('.lyear-layout-sidebar');
      if (!aside) {
        document.body.classList.remove(asideOpenClass());
      }
    }
  });

  /* ---- 提示条关闭兜底 ---- */
  document.addEventListener('click', function (ev) {
    var btn = ev.target.closest('.alert .btn-close, .alert .close');
    if (!btn) return;
    var box = btn.closest('.alert');
    if (box) {
      box.style.transition = 'opacity .2s ease';
      box.style.opacity = '0';
      setTimeout(function () { box.remove(); }, 200);
    }
  });

  /* ---- 复制内容 ----
     支持 data-copy（直接给文本）或 data-copy-from（从某元素取值）
     data-status 指向状态提示元素，把复制结果明确显示出来，避免"以为复制了其实没复制到" */
  document.addEventListener('click', function (ev) {
    var el = ev.target.closest('[data-copy], [data-copy-from]');
    if (!el) return;
    /* 页面自己处理复制（例如带 toast 浮层的），全局逻辑不重复触发 */
    if (el.getAttribute('data-copy-handler') === 'own') return;
    ev.preventDefault();

    var fromSel = el.getAttribute('data-copy-from');
    var srcEl = fromSel ? document.querySelector(fromSel) : null;
    var text = fromSel ? (srcEl ? (srcEl.value || srcEl.textContent || '') : '') : el.getAttribute('data-copy');
    if (!text) {
      setCopyStatus(el, false, '没有可复制的内容');
      return;
    }

    var old = el.innerHTML;
    var marked = false;

    function markBtn(ok) {
      if (marked) return;
      marked = true;
      el.innerHTML = ok ? '<i class="mdi mdi-check"></i> 已复制' : '<i class="mdi mdi-alert"></i> 复制失败';
      setTimeout(function () { el.innerHTML = old; marked = false; }, 1800);
    }

    function done() {
      markBtn(true);
      setCopyStatus(el, true, '\u2713 \u5df2\u590d\u5236 ' + text.length + ' \u4e2a\u5b57\u7b26\uff0c\u53ef\u4ee5\u76f4\u63a5\u7c98\u8d34');
    }

    function fail() {
      markBtn(false);
      setCopyStatus(el, false, '\u2717 \u590d\u5236\u5931\u8d25\uff0c\u6587\u672c\u5df2\u9009\u4e2d\uff0c\u8bf7\u957f\u6309\u624b\u52a8\u590d\u5236');
      /* 失败时把源文本选中，方便手机长按复制 */
      if (srcEl && srcEl.select) {
        try { srcEl.focus(); srcEl.select(); } catch (e) {}
      }
    }

    if (navigator.clipboard && window.isSecureContext) {
      navigator.clipboard.writeText(text).then(done, function () {
        copyFallback(text) ? done() : fail();
      });
    } else {
      copyFallback(text) ? done() : fail();
    }
  });

  /* 把复制结果写到状态元素上 */
  function setCopyStatus(el, ok, msg) {
    var sel = el.getAttribute('data-status');
    if (!sel) return;
    var box = document.querySelector(sel);
    if (!box) return;
    box.className = box.className.replace(/\s*is-(ok|bad)/g, '') + (ok ? ' is-ok' : ' is-bad');
    box.textContent = msg;
  }

  /* 兜底复制：必须返回真实结果，不能用 try/catch 糊过去 */
  function copyFallback(text) {
    var ta = document.createElement('textarea');
    ta.value = text;
    ta.setAttribute('readonly', '');
    ta.style.position = 'fixed';
    ta.style.top = '0';
    ta.style.left = '-9999px';
    document.body.appendChild(ta);
    var ok = false;
    try {
      ta.focus();
      ta.select();
      ta.setSelectionRange(0, text.length);
      ok = document.execCommand('copy');
    } catch (e) {
      ok = false;
    }
    document.body.removeChild(ta);
    return !!ok;
  }

  /* ---- 表格操作列：下拉展开时把整行提到最上层，否则被下一行的 ⋯ 盖住 ---- */
  document.addEventListener('click', function (ev) {
    var btn = ev.target.closest('[data-bs-toggle="dropdown"]');
    var open = document.querySelectorAll('tr.op-open');
    for (var i = 0; i < open.length; i++) {
      if (!btn || open[i] !== btn.closest('tr')) open[i].classList.remove('op-open');
    }
    if (btn) {
      var tr = btn.closest('tr');
      if (tr && tr.querySelector('.tbl-op')) tr.classList.add('op-open');
    }
  }, true);

  /* ---- 表格操作列的 ⋯：下拉菜单会被 .tbl-wrap 的 overflow 裁剪掉，
     必须用 fixed 定位让它脱离祖先滚动容器（否则 menu 在 DOM 里但点不到） ---- */
  if (window.bootstrap && window.bootstrap.Dropdown) {
    var opBtns = document.querySelectorAll('.tbl-op [data-bs-toggle="dropdown"]');
    for (var j = 0; j < opBtns.length; j++) {
      var oldInst = window.bootstrap.Dropdown.getInstance(opBtns[j]);
      if (oldInst) oldInst.dispose();
      new window.bootstrap.Dropdown(opBtns[j], { popperConfig: { strategy: 'fixed' } });
    }
  }

  /* ---- 危险操作二次确认 ---- */
  document.addEventListener('click', function (ev) {
    var el = ev.target.closest('[data-confirm]');
    if (!el) return;
    if (!window.confirm(el.getAttribute('data-confirm') || '确定执行该操作？')) {
      ev.preventDefault();
      ev.stopPropagation();
    }
  });

  /* ---- 列表批量操作 ----
   * 用法：容器加 data-bulk="<表单id>"，内部放
   *   [data-bulk-bar]  批量条（默认 hidden）
   *   [data-bulk-count] 计数显示
   *   [data-bulk-all]  表头全选
   *   input.row-check  每行勾选框（form 属性指向同一表单）
   *   [data-bulk-act="动作名"] 批量按钮，点击时写进表单的 action 字段
   */
  function initBulk(scope) {
    var formId = scope.getAttribute('data-bulk');
    var form = formId ? document.getElementById(formId) : null;
    var bar = scope.querySelector('[data-bulk-bar]');
    var countEl = scope.querySelector('[data-bulk-count]');
    var allBox = scope.querySelector('[data-bulk-all]');
    var actionInput = form ? form.querySelector('input[name="action"]') : null;
    var extraInput = form ? form.querySelector('input[name="ids_json"]') : null;

    function boxes() {
      return Array.prototype.slice.call(scope.querySelectorAll('input.row-check'));
    }
    function picked() {
      return boxes().filter(function (b) { return b.checked; });
    }
    function sync() {
      var list = picked();
      var total = boxes().length;
      if (countEl) countEl.textContent = list.length;
      if (bar) bar.hidden = list.length === 0;
      if (allBox) {
        allBox.checked = total > 0 && list.length === total;
        allBox.indeterminate = list.length > 0 && list.length < total;
      }
      boxes().forEach(function (b) {
        var tr = b.closest('tr');
        if (tr) tr.classList.toggle('row-selected', b.checked);
      });
    }

    scope.addEventListener('change', function (ev) {
      if (ev.target.classList && ev.target.classList.contains('row-check')) sync();
    });
    if (allBox) {
      allBox.addEventListener('change', function () {
        boxes().forEach(function (b) { b.checked = allBox.checked; });
        sync();
      });
    }
    scope.querySelectorAll('[data-bulk-act]').forEach(function (btn) {
      btn.addEventListener('click', function () {
        var list = picked();
        if (!list.length) return;
        var tpl = btn.getAttribute('data-bulk-confirm');
        if (tpl && !window.confirm(tpl.replace('{n}', list.length))) return;
        if (actionInput) actionInput.value = btn.getAttribute('data-bulk-act');
        if (extraInput) {
          extraInput.value = JSON.stringify(list.map(function (b) { return b.value; }));
        }
        form.submit();
      });
    });
    if (bar) {
      var clearBtn = bar.querySelector('[data-bulk-clear]');
      if (clearBtn) {
        clearBtn.addEventListener('click', function () {
          boxes().forEach(function (b) { b.checked = false; });
          sync();
        });
      }
    }
    sync();
  }
  Array.prototype.forEach.call(document.querySelectorAll('[data-bulk]'), initBulk);
})();

/* ---- 每页显示条数：改 select 就带上原有筛选条件重新请求，并回到第一页 ---- */
(function () {
  Array.prototype.forEach.call(document.querySelectorAll('[data-perpage]'), function (sel) {
    sel.addEventListener('change', function () {
      var url = new URL(window.location.href);
      url.searchParams.set('per_page', sel.value);
      url.searchParams.delete('page');
      window.location.href = url.toString();
    });
  });
})();

/* ---------- 网站公告（弹窗） ----------
 * 自动弹：只在概览页，且没点过「我知道了」
 * 手动看：顶栏铃铛，任何页面都能点开，关掉不算已读
 */
(function () {
  var mask = document.getElementById('site-notice');
  if (!mask) { return; }

  var hash    = mask.getAttribute('data-hash') || '';
  var auto    = mask.getAttribute('data-auto') === '1';
  var bell    = document.getElementById('notice-open');
  var dot     = bell && bell.querySelector('.notice-bell-dot');
  var fromBell = false;

  function acked() {
    var m = document.cookie.match(/(?:^|;\s*)tiku_notice_ack=([^;]*)/);
    return m ? decodeURIComponent(m[1]) === hash : false;
  }

  function ack() {
    document.cookie = 'tiku_notice_ack=' + encodeURIComponent(hash)
      + '; path=/; max-age=' + (86400 * 180) + '; SameSite=Lax';
    if (dot) { dot.hidden = true; }
  }

  function open(viaBell) {
    fromBell = !!viaBell;
    mask.hidden = false;
    document.body.style.overflow = 'hidden';  // 弹窗开着别让背景跟着滚
    var body = mask.querySelector('.site-notice-body');
    if (body) { body.scrollTop = 0; }         // 每次都从头读
  }

  function close(markRead) {
    mask.hidden = true;
    document.body.style.overflow = '';
    // 自动弹出来的，怎么关都算看过；自己点铃铛看的，关掉不算已读
    if (markRead || !fromBell) { ack(); }
  }

  // 「我知道了」算读过了；右上角 × 只是关掉，不算读（自己点铃铛看的时候尤其明显）
  var okBtn = mask.querySelector('.site-notice-ok');
  var xBtn  = mask.querySelector('.site-notice-x');
  if (okBtn) { okBtn.addEventListener('click', function () { close(true); }); }
  if (xBtn)  { xBtn.addEventListener('click', function () { close(false); }); }

  mask.addEventListener('click', function (e) {
    if (e.target === mask) { close(false); }
  });

  document.addEventListener('keydown', function (e) {
    if (e.key === 'Escape' && !mask.hidden) { close(false); }
  });

  if (bell) {
    bell.addEventListener('click', function () { open(true); });
  }

  // 概览页首次进来自动弹一次；看过就不再打扰，但铃铛上的小红点也要去掉
  if (acked()) {
    if (dot) { dot.hidden = true; }
  } else if (auto) {
    open(false);
  }
})();
