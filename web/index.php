<?php
declare(strict_types=1);

$siteName = 'Doña Lucía';
$configPath = __DIR__ . '/config/config.php';
if (is_file($configPath)) {
    $cfg = require $configPath;
    if (is_array($cfg) && !empty($cfg['app']['site_name'])) {
        $siteName = (string) $cfg['app']['site_name'];
    }
}
$safeSiteName = htmlspecialchars($siteName, ENT_QUOTES, 'UTF-8');
$cssVer = (string) (@filemtime(__DIR__ . '/assets/css/style.css') ?: '1');
$jsVer = (string) (@filemtime(__DIR__ . '/assets/js/app.js') ?: '1');
header('Cache-Control: no-cache, no-store, must-revalidate');
?>
<!DOCTYPE html>
<html lang="es">
<head>
  <meta charset="UTF-8">
  <meta name="viewport" content="width=device-width, initial-scale=1.0, viewport-fit=cover">
  <title><?= $safeSiteName ?> — Monitor de suministro eléctrico</title>
  <meta name="description" content="Estado en tiempo real e historial público de cortes de electricidad registrado automáticamente por Doña Lucía.">
  <meta name="theme-color" content="#0f1115">
  <meta name="mobile-web-app-capable" content="yes">
  <meta name="apple-mobile-web-app-capable" content="yes">
  <meta name="apple-mobile-web-app-status-bar-style" content="black-translucent">
  <meta name="apple-mobile-web-app-title" content="<?= $safeSiteName ?>">
  <link rel="manifest" href="manifest.webmanifest">
  <link rel="icon" type="image/svg+xml" href="assets/icons/icon.svg">
  <link rel="apple-touch-icon" sizes="180x180" href="assets/icons/apple-touch-icon.png">
  <link rel="stylesheet" href="assets/css/style.css?v=<?= $cssVer ?>">
</head>
<body>
  <div class="container">
    <header class="topbar">
      <div class="brand">
        <h1><?= $safeSiteName ?></h1>
        <p class="subtitle">Monitor automático de suministro eléctrico.</p>
      </div>
      <div class="meta-right">
        <button type="button" id="push-toggle-btn" class="btn btn-push hidden">Activar alertas</button>
        <button type="button" id="install-app-btn" class="btn btn-install hidden">Instalar app</button>
      </div>
    </header>

    <div id="ios-install-hint" class="banner banner-info hidden" role="status">
      En iPhone/iPad toca <strong>Compartir</strong> y luego <strong>Añadir a pantalla de inicio</strong> para instalar <?= $safeSiteName ?> como app.
      <button type="button" id="ios-hint-close" class="hint-close" aria-label="Cerrar aviso">×</button>
    </div>

    <div id="error-banner" class="banner banner-error hidden" role="alert"></div>

    <section class="hero-grid">
      <article class="card status-card" id="status-card" data-status="waiting">
        <div class="status-header">
          <span class="status-dot" id="status-dot"></span>
          <span class="status-kicker">Estado actual</span>
        </div>
        <div class="status-title" id="status-label">Cargando…</div>
        <div class="status-duration" id="status-duration">—</div>
        <div class="status-meta" id="status-last-signal">Última señal: —</div>
      </article>

      <article class="card risk-card" id="risk-card">
        <div class="risk-slots">
          <div class="risk-slot" id="risk-current-slot" data-risk="collecting">
            <div class="risk-slot-head">
              <div class="risk-slot-meta">
                <span class="risk-slot-kicker">Rango Actual</span>
                <span class="muted" id="risk-current-window">Hora actual</span>
              </div>
              <span class="badge" id="risk-current-badge">Analizando</span>
            </div>
            <div class="risk-slot-title" id="risk-current-label">Evaluando historial…</div>
            <p class="risk-slot-detail hidden" id="risk-current-detail"></p>
          </div>

          <div class="risk-slot" id="risk-next-slot" data-risk="collecting">
            <div class="risk-slot-head">
              <div class="risk-slot-meta">
                <span class="risk-slot-kicker">Próximo Rango</span>
                <span class="muted" id="risk-next-window">Siguiente franja</span>
              </div>
              <span class="badge" id="risk-next-badge">Analizando</span>
            </div>
            <div class="risk-slot-title" id="risk-next-label">Evaluando historial…</div>
            <p class="risk-slot-detail hidden" id="risk-next-detail"></p>
          </div>
        </div>
        <p class="risk-detail risk-collecting-note hidden" id="risk-collecting-note">
          Estimación estadística basada en cortes previos por franja horaria. No garantiza que ocurra un corte.
        </p>
      </article>
    </section>

    <section class="kpi-grid" aria-label="Resumen de los últimos 30 días">
      <article class="card kpi-card">
        <span class="kpi-label">Apagones (30 días)</span>
        <strong class="kpi-value" id="kpi-outages">—</strong>
        <span class="kpi-sub" id="kpi-outages-7d">Últimos 7 días: —</span>
      </article>
      <article class="card kpi-card">
        <span class="kpi-label">Microcortes (30 días)</span>
        <strong class="kpi-value" id="kpi-micro">—</strong>
        <span class="kpi-sub" id="kpi-micro-7d">Últimos 7 días: —</span>
      </article>
      <article class="card kpi-card">
        <span class="kpi-label">Tiempo sin luz (30 días)</span>
        <strong class="kpi-value" id="kpi-downtime">—</strong>
        <span class="kpi-sub" id="kpi-avg">Promedio por apagón: —</span>
      </article>
      <article class="card kpi-card">
        <span class="kpi-label">Disponibilidad (30 días)</span>
        <strong class="kpi-value" id="kpi-uptime">—</strong>
        <span class="kpi-sub">Calculado sobre tiempo monitoreado</span>
      </article>
    </section>

    <section class="charts-grid">
      <article class="card chart-card">
        <div class="card-head">
          <h2>Cortes por hora del día</h2>
          <span class="muted">Últimos 30 días</span>
        </div>
        <div class="canvas-wrap">
          <canvas id="chart-by-hour" aria-label="Gráfico de barras de cortes por hora del día"></canvas>
        </div>
      </article>

      <article class="card chart-card">
        <div class="card-head">
          <h2>Minutos sin luz por día</h2>
          <span class="muted">Últimos 14 días</span>
        </div>
        <div class="canvas-wrap">
          <canvas id="chart-daily" aria-label="Gráfico de barras de minutos sin luz por día"></canvas>
        </div>
      </article>
    </section>

    <section class="card table-card">
      <div class="card-head table-head">
        <div>
          <h2>Historial de eventos recientes</h2>
          <span class="muted">Últimos 50 registros automáticos</span>
        </div>
        <div class="export-actions">
          <a class="btn" href="api/export.php?format=csv&amp;days=30">Exportar CSV</a>
          <a class="btn" href="api/export.php?format=json&amp;days=30">Exportar JSON</a>
        </div>
      </div>

      <div class="table-wrap">
        <table>
          <thead>
            <tr>
              <th>Tipo</th>
              <th>Inicio</th>
              <th>Fin</th>
              <th>Duración</th>
              <th>Rebotes</th>
            </tr>
          </thead>
          <tbody id="events-body">
            <tr>
              <td colspan="5" class="empty-cell">Cargando historial…</td>
            </tr>
          </tbody>
        </table>
      </div>
    </section>

    <footer class="footer">
      <p>Datos recopilados automáticamente mediante NodeMCU ESP8266. Este panel es únicamente de consulta pública.</p>
      <details class="name-origin">
        <summary>¿Por qué <?= $safeSiteName ?>?</summary>
        <p>
          El nombre nació como un guiño simpático a la electricidad, y resulta ser literal:
          <strong>Lucía</strong> proviene del latín <em>lux, lucis</em> («luz») y significa
          «la que lleva la luz» o «nacida con las primeras luces del día».
          <a href="https://es.wikipedia.org/wiki/Luc%C3%ADa" target="_blank" rel="noopener noreferrer">Ver en Wikipedia</a>
        </p>
      </details>
    </footer>
  </div>

  <script src="assets/js/app.js?v=<?= $jsVer ?>" defer></script>
</body>
</html>
