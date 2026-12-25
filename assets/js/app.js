/* =====================================================================
   港灣動態歸檔、碼頭指泊與營運分析資料庫系統
   基本互動輔助（無第三方框架依賴，僅配合 CDN Bootstrap）
   ===================================================================== */
(function () {
  'use strict';

  // 表單送出前確認：[data-confirm="訊息"]
  document.addEventListener('click', function (event) {
    var target = event.target.closest ? event.target.closest('[data-confirm]') : null;
    if (!target) {
      return;
    }
    var message = target.getAttribute('data-confirm') || '確定要執行此操作嗎？';
    if (!window.confirm(message)) {
      event.preventDefault();
      event.stopPropagation();
    }
  });

  window.addEventListener('DOMContentLoaded', function () {
    // Flash 訊息自動關閉
    document.querySelectorAll('.port-flash').forEach(function (el) {
      window.setTimeout(function () {
        if (window.bootstrap && window.bootstrap.Alert) {
          window.bootstrap.Alert.getOrCreateInstance(el).close();
        } else if (el.parentNode) {
          el.parentNode.removeChild(el);
        }
      }, 6000);
    });

    // 防止重複送出：[data-once] 表單送出後停用提交按鈕
    document.querySelectorAll('form[data-once]').forEach(function (form) {
      form.addEventListener('submit', function () {
        form.querySelectorAll('button[type="submit"]').forEach(function (btn) {
          btn.disabled = true;
          btn.classList.add('disabled');
        });
      });
    });
  });
})();
