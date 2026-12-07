<?php
// NEMS Central Command (NCC) Monthly Executive Digest PDF Generator

// Temporarily increase memory for DOMPDF's table rendering engine. Set it to '2048M' or '-1' (unlimited) if 1024M still isn't enough.
ini_set('memory_limit', '1024M');

include('/var/www/html/inc/auth.php');
nems_secure_session_start();
nems_require_login();
nems_has_role('reporter');

// Detect system local timezone reliably
$sys_tz = 'UTC';
if (file_exists('/etc/timezone')) {
    $sys_tz = trim(file_get_contents('/etc/timezone'));
} elseif (is_link('/etc/localtime')) {
    $link = readlink('/etc/localtime');
    $pos = strpos($link, '/zoneinfo/');
    if ($pos !== false) {
        $sys_tz = substr($link, $pos + 10);
    }
} else {
    $sys_tz = date_default_timezone_get();
}
date_default_timezone_set($sys_tz);

$autoloader = __DIR__ . '/vendor/autoload.php';

if (!file_exists($autoloader)) {
    header('Content-Type: text/html');
    echo "<div style='font-family:sans-serif; background:#ffffff; color:#dc2626; padding:30px; border:2px solid #dc2626; border-radius:8px;'>";
    echo "<h2>⚡ DOMPDF VENDOR DIRECTORY NOT FOUND</h2>";
    echo "<p>Please run your <code>get-dompdf</code> script to populate <code>" . htmlspecialchars($autoloader) . "</code>.</p>";
    echo "</div>";
    exit;
}

require_once $autoloader;

use Dompdf\Dompdf;
use Dompdf\Options;

// Fetch NEMS Linux System Version
$nems_ver = trim(@exec('nems-info nemsver'));
if (empty($nems_ver)) {
    $nems_ver = '1.8';
}

$db_file = '/usr/local/share/nems/database/ncc_history.db';

// 1. Determine Target Month
$current_month_stamp = date('Y-m');
$requested_month = $_GET['month'] ?? $current_month_stamp;
if (!preg_match('/^\d{4}-\d{2}$/', $requested_month)) {
    $requested_month = $current_month_stamp;
}

$is_current_month = ($requested_month === $current_month_stamp);
$start_time = strtotime($requested_month . '-01 00:00:00');
$days_in_month = (int)date('t', $start_time);
$end_time = $is_current_month ? time() : strtotime($requested_month . '-' . $days_in_month . ' 23:59:59');

$month_title = date('F Y', $start_time);
if ($is_current_month) {
    $month_title .= ' (MONTH-TO-DATE)';
}

// 2. Fetch Telemetry & Event Aggregations
$db = null;
$rollups = [];
$ledger_events = [];
$top_failing_services = [];
$daily_event_breakdown = [];
$sla_month_avg = 100;
$total_incidents_month = 0;
$total_acks_month = 0;
$total_downtime_sec = 0;
$mttr_month_sec = 0;
$earliest_event_stamp = null;

try {
    if (file_exists($db_file)) {
        $db = new PDO('sqlite:' . $db_file);
        $db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);

        // Grouped daily event counts
        $stmtDaily = $db->prepare("
            SELECT 
                strftime('%Y-%m-%d', timestamp, 'unixepoch', 'localtime') as day_str,
                event_type,
                COUNT(*) as event_count
            FROM event_ledger 
            WHERE timestamp >= ? AND timestamp <= ? 
            GROUP BY day_str, event_type
        ");
        $stmtDaily->execute([$start_time, $end_time]);
        $daily_rows = $stmtDaily->fetchAll(PDO::FETCH_ASSOC);

        foreach ($daily_rows as $dr) {
            $daily_event_breakdown[$dr['day_str']][$dr['event_type']] = (int)$dr['event_count'];
        }

        // Daily Rollups
        $stmtRoll = $db->prepare("SELECT * FROM daily_rollups WHERE date_stamp >= ? AND date_stamp <= ? ORDER BY date_stamp ASC");
        $stmtRoll->execute([$requested_month . '-01', $requested_month . '-' . $days_in_month]);
        $rollup_rows = $stmtRoll->fetchAll(PDO::FETCH_ASSOC);

        $sla_sum = 0;
        foreach ($rollup_rows as $r) {
            $rollups[$r['date_stamp']] = $r;
            $sla_sum += (int)$r['sla_average'];
            $total_incidents_month += (int)$r['total_incidents'];
            $total_acks_month += (int)$r['total_acks'];
            $total_downtime_sec += (int)$r['total_downtime_sec'];
        }

        // Full Event Ledger
        $stmtLedger = $db->prepare("SELECT * FROM event_ledger WHERE timestamp >= ? AND timestamp <= ? ORDER BY timestamp ASC LIMIT 1500");
        $stmtLedger->execute([$start_time, $end_time]);
        $ledger_events = $stmtLedger->fetchAll(PDO::FETCH_ASSOC);

        if (!empty($ledger_events)) {
            $earliest_event_stamp = date('Y-m-d', (int)$ledger_events[0]['timestamp']);
        }

        // Fallback calculations for current Month-to-Date
        if (empty($rollup_rows)) {
            $stmtIncMonth = $db->prepare("SELECT COUNT(*) FROM event_ledger WHERE event_type = 'INCIDENT' AND timestamp >= ? AND timestamp <= ?");
            $stmtIncMonth->execute([$start_time, $end_time]);
            $total_incidents_month = (int)$stmtIncMonth->fetchColumn();

            $stmtAckMonth = $db->prepare("SELECT COUNT(*) FROM event_ledger WHERE event_type = 'ACK' AND timestamp >= ? AND timestamp <= ?");
            $stmtAckMonth->execute([$start_time, $end_time]);
            $total_acks_month = (int)$stmtAckMonth->fetchColumn();
        } else {
            $sla_month_avg = round($sla_sum / count($rollup_rows));
        }

        // Top Failing Services ("Frequent Fliers")
        $stmtTop = $db->prepare("SELECT host_name, service_description, COUNT(*) as failure_count FROM event_ledger WHERE event_type = 'INCIDENT' AND timestamp >= ? AND timestamp <= ? GROUP BY host_name, service_description ORDER BY failure_count DESC LIMIT 10");
        $stmtTop->execute([$start_time, $end_time]);
        $top_failing_services = $stmtTop->fetchAll(PDO::FETCH_ASSOC);
    }
} catch (Exception $e) {}

$resolved_events = array_filter($ledger_events, fn($e) => $e['event_type'] === 'RECOVERY');
$mttr_month_sec = count($resolved_events) > 0 ? round($total_downtime_sec / count($resolved_events)) : 0;

// Compact duration for KPI cards
function formatDuration($sec) {
    $sec = (int)$sec;
    if ($sec <= 0) return '0m';
    $h = (int)floor($sec / 3600);
    $m = (int)floor(($sec % 3600) / 60);
    if ($h > 0) return "{$h}h {$m}m";
    return "{$m}m";
}

// Prose duration for narrative text with strict integer type checks
function formatDurationLong($sec) {
    $sec = (int)$sec;
    if ($sec <= 0) return '0 minutes';
    $h = (int)floor($sec / 3600);
    $m = (int)round(($sec % 3600) / 60);
    $parts = [];
    if ($h > 0) {
        $parts[] = $h . ' ' . ($h === 1 ? 'hour' : 'hours');
    }
    if ($m > 0 || $h === 0) {
        $parts[] = $m . ' ' . ($m === 1 ? 'minute' : 'minutes');
    }
    return implode(', ', $parts);
}

// 3. Helper: Generate Full-Width Dompdf Vector Bar Chart
function generateMonthlyHtmlGraph($rollups, $daily_event_breakdown, $requested_month, $days_in_month, $earliest_event_stamp) {
    $today_stamp = date('Y-m-d');
    $max_height = 60;
    $row_height = 20;
    $month_display_name = date('F, Y', strtotime($requested_month . '-01'));

    ob_start();
    ?>
    <div style="background: #f8fafc; border: 1px solid #cbd5e1; border-radius: 4px; padding: 10px; margin-bottom: 14px;">
      <table style="width: 100%; border-collapse: collapse;">
        <tr>
          <!-- Y-Axis Column -->
          <td style="width: 35px; vertical-align: top; padding-right: 6px; border-right: 1px solid #cbd5e1;">
            <table style="height: <?php echo $max_height; ?>px; width: 100%; border-collapse: collapse; table-layout: fixed;">
              <tr style="height: <?php echo $row_height; ?>px;">
                <td style="height: <?php echo $row_height; ?>px; vertical-align: top; font-size: 6.5px; color: #64748b; font-weight: bold; text-align: right; padding-right: 4px; line-height: 1;">100%</td>
              </tr>
              <tr style="height: <?php echo $row_height; ?>px;">
                <td style="height: <?php echo $row_height; ?>px; vertical-align: middle; font-size: 6.5px; color: #94a3b8; text-align: right; padding-right: 4px; line-height: 1;">50%</td>
              </tr>
              <tr style="height: <?php echo $row_height; ?>px;">
                <td style="height: <?php echo $row_height; ?>px; vertical-align: bottom; font-size: 6.5px; color: #64748b; font-weight: bold; text-align: right; padding-right: 4px; line-height: 1;">0%</td>
              </tr>
            </table>
          </td>

          <!-- Graph Bars Column -->
          <td style="padding-left: 6px; vertical-align: bottom; height: <?php echo $max_height; ?>px;">
            <div style="height: <?php echo $max_height; ?>px; position: relative; border-bottom: 1px solid #cbd5e1;">
              <!-- Target 99% SLA Line -->
              <div style="position: absolute; top: 1px; left: 0; right: 0; border-top: 1px dashed #0284c7;"></div>

              <table style="width: 100%; height: <?php echo $max_height; ?>px; border-collapse: collapse; table-layout: fixed; font-size: 0; line-height: 0;">
                <tr style="height: <?php echo $max_height; ?>px;">
                  <?php for ($d = 1; $d <= $days_in_month; $d++): ?>
                    <?php
                      $date_key = sprintf('%s-%02d', $requested_month, $d);
                      $is_future = ($date_key > $today_stamp);
                      $day_rollup = $rollups[$date_key] ?? null;
                      $day_inc = $daily_event_breakdown[$date_key]['INCIDENT'] ?? 0;
                      $has_events = isset($daily_event_breakdown[$date_key]);

                      if ($is_future) {
                          $bar_h = 2;
                          $fill = '#e2e8f0';
                      } elseif ($earliest_event_stamp && $date_key < $earliest_event_stamp && !$day_rollup && !$has_events) {
                          $bar_h = 2;
                          $fill = '#cbd5e1';
                      } else {
                          // 48-Block Impact Duration
                          $impacted_hours = 0;
                          if ($day_rollup && isset($day_rollup['blocks'])) {
                              $blocks_raw = is_array($day_rollup['blocks']) ? $day_rollup['blocks'] : explode(',', $day_rollup['blocks']);
                              $impacted_hours = count(array_filter($blocks_raw, fn($b) => (int)$b > 0)) * 0.5;
                          }

                          // Calculate SLA Percentage strictly
                          if ($day_rollup && isset($day_rollup['sla_average'])) {
                              $sla = (float)$day_rollup['sla_average'];
                          } else {
                              if ($impacted_hours > 0) {
                                  $sla = max(0, round((1 - ($impacted_hours / 24)) * 100, 1));
                              } elseif ($day_inc > 0) {
                                  $sla = max(50, 100 - ($day_inc * 5));
                              } else {
                                  $sla = 100;
                              }
                          }

                          // Bar height strictly aligns with SLA percentage
                          $bar_h = max(3, round(($sla / 100) * $max_height));

                          // Color thresholds strictly match SLA percentage
                          if ($sla >= 99) {
                              $fill = '#16a34a'; // Green (Nominal)
                          } elseif ($sla >= 90) {
                              $fill = '#d97706'; // Amber (Degraded)
                          } else {
                              $fill = '#dc2626'; // Red (Critical)
                          }
                      }
                    ?>
                    <td style="height: <?php echo $max_height; ?>px; vertical-align: bottom; text-align: center; padding: 0 1px; font-size: 0; line-height: 0;">
                      <div style="height: <?php echo $bar_h; ?>px; background-color: <?php echo $fill; ?>; border-radius: 1px 1px 0 0; font-size: 0; line-height: 0;"></div>
                    </td>
                  <?php endfor; ?>
                </tr>
              </table>
            </div>

            <!-- X-Axis Days Labels -->
            <table style="width: 100%; border-collapse: collapse; table-layout: fixed; margin-top: 4px;">
              <tr>
                <?php for ($d = 1; $d <= $days_in_month; $d++): ?>
                  <td style="text-align: center; font-size: 6.5px; color: #64748b; font-weight: bold;">
                    <?php echo ($d == 1 || $d % 5 == 0 || $d == $days_in_month) ? $d : ''; ?>
                  </td>
                <?php endfor; ?>
              </tr>
            </table>
          </td>
        </tr>
      </table>

      <!-- Month Label & Native CSS Legend -->
      <div style="text-align: center; font-size: 7.5px; font-weight: bold; color: #475569; margin-top: 6px; letter-spacing: 0.5px; text-transform: uppercase;">
        <?php echo htmlspecialchars($month_display_name); ?>
      </div>
      <div style="text-align: center; font-size: 6.5px; color: #64748b; margin-top: 4px;">
        <span style="display:inline-block; width:6px; height:6px; background-color:#16a34a; border-radius:1px; vertical-align:middle; margin-right:2px;"></span> <span style="vertical-align:middle; font-weight:bold; color:#16a34a;">Nominal (&gt;= 99%)</span> &nbsp;&bull;&nbsp;
        <span style="display:inline-block; width:6px; height:6px; background-color:#d97706; border-radius:1px; vertical-align:middle; margin-right:2px;"></span> <span style="vertical-align:middle; font-weight:bold; color:#d97706;">Degraded (90-98%)</span> &nbsp;&bull;&nbsp;
        <span style="display:inline-block; width:6px; height:6px; background-color:#dc2626; border-radius:1px; vertical-align:middle; margin-right:2px;"></span> <span style="vertical-align:middle; font-weight:bold; color:#dc2626;">Critical (&lt; 90%)</span> &nbsp;&bull;&nbsp;
        <span style="display:inline-block; width:6px; height:6px; background-color:#cbd5e1; border-radius:1px; vertical-align:middle; margin-right:2px;"></span> <span style="vertical-align:middle; font-weight:bold; color:#64748b;">No Data</span>
      </div>
    </div>
    <?php
    return ob_get_clean();
}

ob_start();
?>
<!DOCTYPE html>
<html>
<head>
  <meta charset="utf-8">
  <style>
    @page { margin: 25px; margin-bottom: 35px; }
    body { font-family: 'Helvetica Neue', Helvetica, Arial, sans-serif; background-color: #ffffff; color: #1e293b; font-size: 10px; margin: 0; padding: 0; }
    .page-break { page-break-after: always; }

    .header-bar { border-bottom: 2px solid #0284c7; padding-bottom: 8px; margin-bottom: 14px; }
    .header-title { font-size: 18px; font-weight: bold; color: #0f172a; letter-spacing: 0.5px; text-transform: uppercase; }
    .header-title span { font-weight: normal; color: #0284c7; font-size: 16px; margin-left: 4px; }
    .header-sub { font-size: 8.5px; color: #64748b; letter-spacing: 0.5px; margin-top: 2px; font-weight: bold; }

    .kpi-table { width: 100%; border-collapse: separate; border-spacing: 6px; margin-bottom: 12px; }
    .kpi-card { background: #f8fafc; border: 1px solid #cbd5e1; border-radius: 4px; padding: 8px 6px; text-align: center; }
    .kpi-num { font-size: 18px; font-weight: bold; color: #0f172a; margin-bottom: 2px; }
    .kpi-num.sla { color: #16a34a; }
    .kpi-num.crit { color: #dc2626; }
    .kpi-num.warn { color: #d97706; }
    .kpi-num.cyan { color: #0284c7; }
    .kpi-lbl { font-size: 7.5px; color: #64748b; letter-spacing: 0.5px; text-transform: uppercase; font-weight: bold; }

    .section-title { font-size: 10px; font-weight: bold; color: #0f172a; letter-spacing: 1px; text-transform: uppercase; border-bottom: 1px solid #e2e8f0; padding-bottom: 3px; margin-bottom: 8px; }

    /* Calendar Grid */
    .calendar-table { width: 100%; border-collapse: collapse; table-layout: fixed; }
    .calendar-table th { background: #0f172a; color: #ffffff; font-size: 8.5px; font-weight: bold; padding: 5px; text-align: center; border: 1px solid #0f172a; }
    .calendar-table td { height: 56px; vertical-align: top; padding: 4px; border: 1px solid #cbd5e1; background: #ffffff; }
    .cal-day-num { font-size: 8.5px; font-weight: bold; color: #475569; margin-bottom: 3px; }
    .cal-badge { font-size: 6.5px; font-weight: bold; padding: 1px 3px; border-radius: 2px; text-align: center; margin-bottom: 2px; display: block; }
    .cal-badge.ok { background: #dcfce7; color: #15803d; border: 1px solid #bbf7d0; }
    .cal-badge.warn { background: #fef3c7; color: #b45309; border: 1px solid #fde68a; }
    .cal-badge.crit { background: #fee2e2; color: #b91c1c; border: 1px solid #fca5a5; }
    .cal-badge.ack { background: #e0f2fe; color: #0369a1; border: 1px solid #bae6fd; }
    .cal-badge.muted { background: #f1f5f9; color: #94a3b8; border: 1px solid #e2e8f0; }

    /* Data Tables */
    table.data-table { width: 100%; border-collapse: collapse; margin-bottom: 12px; }
    table.data-table th { background: #0f172a; color: #ffffff; font-size: 8px; text-align: left; padding: 6px; letter-spacing: 0.5px; border: 1px solid #0f172a; }
    table.data-table td { padding: 5px 6px; border-bottom: 1px solid #e2e8f0; font-size: 8.5px; color: #334155; }
    table.data-table tr:nth-child(even) { background: #f8fafc; }

    .badge-status { font-size: 7px; font-weight: bold; padding: 2px 4px; border-radius: 2px; text-transform: uppercase; }
    .badge-status.crit { background: #fee2e2; color: #b91c1c; border: 1px solid #fca5a5; }
    .badge-status.warn { background: #fef3c7; color: #b45309; border: 1px solid #fde68a; }
    .badge-status.ok { background: #dcfce7; color: #15803d; border: 1px solid #bbf7d0; }
    .badge-status.ack { background: #e0f2fe; color: #0369a1; border: 1px solid #bae6fd; }
  </style>
</head>
<body>

  <!-- PAGE 1: EXECUTIVE BRIEFING -->
  <div class="header-bar">
    <div class="header-title">NEMS Central Command <span>Executive Digest</span></div>
    <div class="header-sub">ENTERPRISE COMPLIANCE REPORT — <?php echo strtoupper($month_title); ?></div>
  </div>

  <div class="section-title">Executive Summary & Key Performance Indicators</div>
  <table class="kpi-table">
    <tr>
      <td width="20%"><div class="kpi-card"><div class="kpi-num sla"><?php echo $sla_month_avg; ?>%</div><div class="kpi-lbl">Monthly Health</div></div></td>
      <td width="20%"><div class="kpi-card"><div class="kpi-num crit"><?php echo $total_incidents_month; ?></div><div class="kpi-lbl">Total Incidents</div></div></td>
      <td width="20%"><div class="kpi-card"><div class="kpi-num cyan"><?php echo $total_acks_month; ?></div><div class="kpi-lbl">Acknowledged</div></div></td>
      <td width="20%"><div class="kpi-card"><div class="kpi-num warn"><?php echo formatDuration($total_downtime_sec); ?></div><div class="kpi-lbl">Impact Duration</div></div></td>
      <td width="20%"><div class="kpi-card"><div class="kpi-num"><?php echo formatDuration($mttr_month_sec); ?></div><div class="kpi-lbl">Time to Resolve</div></div></td>
    </tr>
  </table>

  <div class="section-title">Monthly Health Matrix</div>
  <?php echo generateMonthlyHtmlGraph($rollups, $daily_event_breakdown, $requested_month, $days_in_month, $earliest_event_stamp); ?>

  <div class="section-title">Monthly Infrastructure Compliance Overview</div>
  <p style="color: #475569; line-height: 1.5; font-size: 8.5px; margin-top: 0; margin-bottom: 12px;">
    During the operational period of <strong><?php echo $month_title; ?></strong>, NEMS Central Command recorded an overall availability index of <strong><?php echo $sla_month_avg; ?>%</strong> across all monitored enterprise host nodes and services.
    A total of <strong><?php echo $total_incidents_month; ?></strong> service state <?php echo $total_incidents_month === 1 ? 'anomaly was' : 'anomalies were'; ?> detected, with <strong><?php echo $total_acks_month; ?></strong> <?php echo $total_acks_month === 1 ? 'incident' : 'incidents'; ?> receiving formal operator acknowledgments and tactical notes. Cumulative service impact duration across all monitored checks was measured at <strong><?php echo formatDurationLong($total_downtime_sec); ?></strong>, with an average time to resolve of <strong><?php echo formatDurationLong($mttr_month_sec); ?></strong>.
  </p>

  <div class="section-title">Top Service Anomaly Sources ("Frequent Fliers")</div>
  <table class="data-table">
    <thead>
      <tr>
        <th>HOST NODE</th>
        <th>MONITORED CHECK</th>
        <th>INCIDENT COUNT</th>
        <th>IMPACT LEVEL</th>
      </tr>
    </thead>
    <tbody>
      <?php if (empty($top_failing_services)): ?>
        <tr><td colspan="4" style="text-align:center; color:#15803d; font-weight:bold;">✓ No recurring service anomalies recorded during this operational cycle.</td></tr>
      <?php else: ?>
        <?php foreach ($top_failing_services as $tf): ?>
          <?php $f_count = (int)$tf['failure_count']; ?>
          <tr>
            <td><strong><?php echo htmlspecialchars($tf['host_name']); ?></strong></td>
            <td><?php echo htmlspecialchars($tf['service_description']); ?></td>
            <td><span class="badge-status crit"><?php echo $f_count . ' ' . ($f_count === 1 ? 'Event' : 'Events'); ?></span></td>
            <td><?php echo $f_count > 5 ? 'High Recurrence' : 'Moderate Recurrence'; ?></td>
          </tr>
        <?php endforeach; ?>
      <?php endif; ?>
    </tbody>
  </table>

  <div class="page-break"></div>

  <!-- PAGE 2: MONTHLY CALENDAR GRID -->
  <div class="header-bar">
    <div class="header-title">NEMS Central Command <span>Executive Digest</span></div>
    <div class="header-sub">MONTHLY HEALTH CALENDAR MATRIX — <?php echo strtoupper($month_title); ?></div>
  </div>

  <table class="calendar-table">
    <thead>
      <tr><th>SUN</th><th>MON</th><th>TUE</th><th>WED</th><th>THU</th><th>FRI</th><th>SAT</th></tr>
    </thead>
    <tbody>
      <?php
        $today_stamp = date('Y-m-d');
        $first_day_of_week = date('w', $start_time);
        $current_day = 1;
        $cell_count = 0;

        echo "<tr>";
        for ($i = 0; $i < $first_day_of_week; $i++) {
            echo "<td style='background:#f8fafc; border:1px solid #e2e8f0;'></td>";
            $cell_count++;
        }

        while ($current_day <= $days_in_month) {
            if ($cell_count % 7 === 0 && $cell_count > 0) {
                echo "</tr><tr>";
            }

            $date_key = sprintf('%s-%02d', $requested_month, $current_day);

            echo "<td>";
            echo "<div class='cal-day-num'>{$current_day}</div>";

            if ($date_key > $today_stamp) {
                // Future Date
                echo "<div class='cal-badge muted'>&mdash;</div>";
            } elseif ($earliest_event_stamp && $date_key < $earliest_event_stamp && !isset($rollups[$date_key]) && !isset($daily_event_breakdown[$date_key])) {
                // Pre-Initialization Date
                echo "<div class='cal-badge muted'>N/A</div>";
            } else {
                $day_inc = $daily_event_breakdown[$date_key]['INCIDENT'] ?? 0;
                $day_rec = $daily_event_breakdown[$date_key]['RECOVERY'] ?? 0;
                $day_ack = $daily_event_breakdown[$date_key]['ACK'] ?? 0;
                $day_rollup = $rollups[$date_key] ?? null;

                // 48-Block Runtime Calculation (0.5h per block)
                $impacted_hours = 0;
                if ($day_rollup && isset($day_rollup['blocks'])) {
                    $blocks_raw = is_array($day_rollup['blocks']) ? $day_rollup['blocks'] : explode(',', $day_rollup['blocks']);
                    $impacted_blocks = count(array_filter($blocks_raw, fn($b) => (int)$b > 0));
                    $impacted_hours = $impacted_blocks * 0.5;
                } elseif ($day_rollup && isset($day_rollup['total_downtime_sec']) && $day_rollup['total_downtime_sec'] > 0) {
                    $impacted_hours = round(max(0.5, $day_rollup['total_downtime_sec'] / 3600), 1);
                }

                $daily_sla = $day_rollup ? (int)$day_rollup['sla_average'] : ($day_inc > 0 ? 98 : 100);

                if ($day_inc === 0 && $day_rec === 0 && $day_ack === 0 && $impacted_hours === 0) {
                    echo "<div class='cal-badge ok'>24h Nominal (100%)</div>";
                } else {
                    if ($day_inc > 0) {
                        echo "<div class='cal-badge crit'>{$day_inc} " . ($day_inc === 1 ? 'Incident' : 'Incidents') . "</div>";
                    }
                    if ($impacted_hours > 0) {
                        echo "<div class='cal-badge warn'>{$impacted_hours}h Impact ({$daily_sla}%)</div>";
                    }
                    if ($day_rec > 0) {
                        echo "<div class='cal-badge ok'>{$day_rec} Resolved</div>";
                    }
                    if ($day_ack > 0) {
                        echo "<div class='cal-badge ack'>{$day_ack} Ack'd</div>";
                    }
                }
            }

            echo "</td>";

            $current_day++;
            $cell_count++;
        }

        while ($cell_count % 7 !== 0) {
            echo "<td style='background:#f8fafc; border:1px solid #e2e8f0;'></td>";
            $cell_count++;
        }
        echo "</tr>";
      ?>
    </tbody>
  </table>

  <div class="page-break"></div>

  <!-- PAGE 3+: CHRONOLOGICAL EVENT AUDIT LEDGER -->
  <div class="header-bar">
    <div class="header-title">NEMS Central Command <span>Executive Digest</span></div>
    <div class="header-sub">FULL TACTICAL EVENT AUDIT LEDGER — <?php echo strtoupper($month_title); ?></div>
  </div>

  <table class="data-table">
    <thead>
      <tr>
        <th width="14%">TIMESTAMP</th>
        <th width="10%">TYPE</th>
        <th width="18%">HOST NODE</th>
        <th width="18%">CHECK COMMAND</th>
        <th width="40%">OUTPUT / OPERATOR MEMO</th>
      </tr>
    </thead>
    <tbody>
      <?php if (empty($ledger_events)): ?>
        <tr><td colspan="5" style="text-align:center; color:#15803d; font-weight:bold; padding:20px;">✓ Complete system stability. Zero state changes or incidents logged in this timeframe.</td></tr>
      <?php else: ?>
        <?php foreach ($ledger_events as $ev): ?>
          <?php
            $type_cls = 'ok';
            if ($ev['event_type'] === 'INCIDENT') $type_cls = 'crit';
            elseif ($ev['event_type'] === 'ACK') $type_cls = 'ack';

            $time_str = date('d-M H:i:s', (int)$ev['timestamp']);
            $memo_str = !empty($ev['memo']) ? " <br><i style='color:#0369a1;'>💬 \"{$ev['memo']}\" &ndash; {$ev['author']}</i>" : "";
          ?>
          <tr>
            <td><?php echo $time_str; ?></td>
            <td><span class="badge-status <?php echo $type_cls; ?>"><?php echo $ev['event_type']; ?></span></td>
            <td><strong><?php echo htmlspecialchars($ev['host_name']); ?></strong></td>
            <td><?php echo htmlspecialchars($ev['service_description'] ?: 'HOST'); ?></td>
            <td><?php echo htmlspecialchars($ev['plugin_output']) . $memo_str; ?></td>
          </tr>
        <?php endforeach; ?>
      <?php endif; ?>
    </tbody>
  </table>

</body>
</html>
<?php
$html_content = ob_get_clean();

$options = new Options();
$options->set('isHtml5ParserEnabled', true);
$options->set('isRemoteEnabled', true);
$options->set('defaultFont', 'Helvetica');

$dompdf = new Dompdf($options);
$dompdf->loadHtml($html_content);
$dompdf->setPaper('A4', 'portrait');
$dompdf->render();

// Render Dynamic Running Footer Across All PDF Pages using local server time
$gen_user = !empty($_SESSION['user']) ? $_SESSION['user'] : 'system';
$gen_date = date('Y-m-d H:i T');

$canvas = $dompdf->getCanvas();
$font = $dompdf->getFontMetrics()->get_font("Helvetica", "bold");
$canvas->page_script(function ($pageNumber, $pageCount, $canvas, $fontMetrics) use ($font, $nems_ver, $gen_user, $gen_date) {
    $footer_text = "NEMS Linux " . $nems_ver . "   |   Page " . $pageNumber . " of " . $pageCount . "   |   Generated by " . $gen_user . " on " . $gen_date;
    $text_width = $fontMetrics->getTextWidth($footer_text, $font, 7);
    $x_center = (595.28 - $text_width) / 2;
    $canvas->text($x_center, 818, $footer_text, $font, 7, array(0.4, 0.5, 0.6));
});

$pdf_filename = sprintf('NEMS_Executive_Digest_%s.pdf', $requested_month);
$dompdf->stream($pdf_filename, ["Attachment" => true]);
exit;
