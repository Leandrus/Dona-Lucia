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
?>
<!DOCTYPE html>
<html lang="es">
<head>
  <meta charset="UTF-8">
  <meta name="viewport" content="width=device-width, initial-scale=1.0">
  <title><?= $safeSiteName ?> — Monitor de suministro eléctrico</title>
  <meta name="description" content="Estado en tiempo real e historial público de cortes de electricidad registrado automáticamente por Doña Lucía.">
  <link rel="stylesheet" href="assets/css/style.css">
</head>
<body>
  <div class="container">
    <header class="topbar">
      <div>
        <h1><?= $safeSiteName ?></h1>
        <p class="subtitle">Monitor automático de suministro eléctrico · Vista pública de solo lectura</p>
      </div>
      <div class="meta-right">
        <span id="last-updated" class="muted">Actualizando…</span>
      </div>
    </header>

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

      <article class="card risk-card" id="risk-card" data-risk="collecting">
        <div class="risk-header">
          <span class="badge" id="risk-badge">Analizando</span>
          <span class="muted" id="risk-window">Próxima hora</span>
        </div>
        <div class="risk-title" id="risk-label">Evaluando historial…</div>
        <p class="risk-detail" id="risk-detail">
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
    </footer>
  </div>

  <script src="assets/js/app.js" defer></script>
</body>
</html>
