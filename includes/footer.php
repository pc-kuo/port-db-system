</main>

<footer class="port-footer mt-auto py-4">
  <div class="container">
    <div class="row gy-3 align-items-start">
      <div class="col-lg-7">
        <div class="fw-bold mb-2 text-white">
          <i class="bi bi-database-check me-1"></i><?= h(SITE_NAME) ?>
        </div>
        <p class="mb-1 small">
          <span class="text-white-50">資料來源聲明：</span>本系統示範資料依政府資料開放平臺常見格式建置，海象預報欄位對應 Open-Meteo 公開 API（Wave、Sea Surface Temperature）；正式資料仍以各政府機關與 Open-Meteo 官方公告為準。
        </p>
        <p class="mb-0 small text-white-50">
          本系統為教學示範用途，部分資料由程式模擬產生，不得作為實際航行安全或商業營運決策之唯一依據。
        </p>
      </div>
      <div class="col-lg-5 small text-lg-end text-white-50">
        <div>時區：Asia/Taipei（UTC+08:00）</div>
        <div>PHP <?= h(PHP_VERSION) ?></div>
        <div class="mt-1">&copy; <?= h(date('Y')) ?> <?= h(SITE_NAME) ?></div>
      </div>
    </div>
  </div>
</footer>

<script src="<?= h(BOOTSTRAP_JS_URL) ?>"></script>
<?php if ($includeLeaflet): ?>
<script src="<?= h(LEAFLET_JS_URL) ?>"></script>
<?php endif; ?>
<?php if ($includeChartJs): ?>
<script src="<?= h(CHARTJS_URL) ?>"></script>
<?php endif; ?>
<?php if ($includeLiveRefresh ?? false): ?>
<script src="<?= h(BASE_URL . '/assets/js/live-refresh.js') ?>"></script>
<?php endif; ?>
<script src="<?= h(BASE_URL . '/assets/js/app.js') ?>"></script>
</body>
</html>
