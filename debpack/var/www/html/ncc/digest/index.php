<?php
// NEMS Central Command - Executive Digest Archive Index
date_default_timezone_set(date_default_timezone_get());

error_reporting(E_ALL ^ E_NOTICE);

include('/var/www/html/inc/functions.php');

if (!initialized()) {
    include('../../init.php');
    exit();
}

include('/var/www/html/inc/auth.php');
nems_secure_session_start();
nems_require_login();
nems_has_role('reporter');

$db_file = '/usr/local/share/nems/database/ncc_history.db';
$available_months = [];

$current_month = date('Y-m');
$earliest_month = $current_month;

try {
    if (file_exists($db_file)) {
        $db = new PDO('sqlite:' . $db_file);
        $db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);

        $stmtMinR = $db->query("SELECT MIN(date_stamp) FROM daily_rollups");
        $min_rollup = $stmtMinR ? $stmtMinR->fetchColumn() : null;

        $stmtMinL = $db->query("SELECT MIN(timestamp) FROM event_ledger");
        $min_ledger_ts = $stmtMinL ? $stmtMinL->fetchColumn() : null;

        if ($min_rollup) {
            $earliest_month = substr($min_rollup, 0, 7);
        } elseif ($min_ledger_ts) {
            $earliest_month = date('Y-m', (int)$min_ledger_ts);
        }
    }
} catch (Exception $e) {}

$start = new DateTime($earliest_month . '-01');
$end = new DateTime($current_month . '-01');
$interval = new DateInterval('P1M');
$period = new DatePeriod($start, $interval, $end->modify('+1 month'));

$month_list = [];
foreach ($period as $dt) {
    $month_list[] = $dt->format('Y-m');
}
$month_list = array_reverse($month_list);

foreach ($month_list as $m) {
    $m_title = date('F Y', strtotime($m . '-01'));
    if ($m === $current_month) {
        $m_title .= ' (Month-to-Date)';
    }

    $incidents = 0;
    $sla = 100;
    $acks = 0;

    if (isset($db) && $db) {
        try {
            $stmtM = $db->prepare("SELECT AVG(sla_average) as avg_sla, SUM(total_incidents) as inc_sum, SUM(total_acks) as ack_sum FROM daily_rollups WHERE date_stamp LIKE ?");
            $stmtM->execute([$m . '-%']);
            $row = $stmtM->fetch(PDO::FETCH_ASSOC);

            if ($row && $row['avg_sla'] !== null) {
                $sla = round((float)$row['avg_sla']);
                $incidents = (int)$row['inc_sum'];
                $acks = (int)$row['ack_sum'];
            } else {
                $m_start = strtotime($m . '-01 00:00:00');
                $m_end = strtotime($m . '-' . date('t', $m_start) . ' 23:59:59');

                $stmtL = $db->prepare("SELECT COUNT(*) FROM event_ledger WHERE event_type = 'INCIDENT' AND timestamp >= ? AND timestamp <= ?");
                $stmtL->execute([$m_start, $m_end]);
                $incidents = (int)$stmtL->fetchColumn();

                $stmtA = $db->prepare("SELECT COUNT(*) FROM event_ledger WHERE event_type = 'ACK' AND timestamp >= ? AND timestamp <= ?");
                $stmtA->execute([$m_start, $m_end]);
                $acks = (int)$stmtA->fetchColumn();
            }
        } catch (Exception $e) {}
    }

    $available_months[] = [
        'stamp' => $m,
        'title' => $m_title,
        'sla' => $sla,
        'incidents' => $incidents,
        'acks' => $acks
    ];
}

$page_title = "Executive Compliance & Digest Archive";

include('/var/www/html/inc/header.php');

$platform = ver('platform');
?>

<div class="container" style="margin-top: 100px; padding-bottom: 100px;">
  <div class="row" style="margin-bottom: 25px;">
    <div class="col-xs-12">
      <h2><b>NEMS Central Command</b> Executive Digest</h2>
      <p class="text-muted" style="font-size: 1.1em;">Print-ready executive compliance and SLA performance reports.</p>
    </div>
  </div>

  <div class="row">
    <?php foreach ($available_months as $m): ?>
      <div class="col-xs-12 col-sm-6 col-md-4">
        <div class="panel panel-primary" style="background-color: #1e2430; border-color: #2b3548;">
          <div class="panel-heading" style="background-color: #2b3548; border-color: #3a4760;">
            <h3 class="panel-title" style="color: #ffffff; font-weight: bold;"><?php echo htmlspecialchars($m['title']); ?></h3>
          </div>
          <div class="panel-body" style="background-color: #1a202c; color: #e2e8f0; padding: 20px;">

<div class="row" style="margin-bottom: 20px; display: flex; align-items: center; justify-content: space-between;">
  <!-- HEALTH TILE -->
  <div class="col-xs-4" style="padding: 0 4px;">
    <div style="background: rgba(255, 255, 255, 0.03); border: 1px solid rgba(255, 255, 255, 0.08); border-radius: 8px; padding: 10px 2px; text-align: center;">
      <div style="font-size: 1.35em; font-weight: 700; color: <?php echo $m['sla'] < 90 ? '#ef4444' : '#10b981'; ?>; line-height: 1.1; margin-bottom: 4px;">
        <?php echo $m['sla']; ?>%
      </div>
      <div style="color: #94a3b8; font-size: 0.68em; font-weight: 700; text-transform: uppercase; letter-spacing: 0.5px;">
        Health
      </div>
    </div>
  </div>

  <!-- INCIDENTS TILE -->
  <div class="col-xs-4" style="padding: 0 4px;">
    <div style="background: rgba(255, 255, 255, 0.03); border: 1px solid rgba(255, 255, 255, 0.08); border-radius: 8px; padding: 10px 2px; text-align: center;">
      <div style="font-size: 1.35em; font-weight: 700; color: <?php echo $m['incidents'] > 0 ? '#f59e0b' : '#94a3b8'; ?>; line-height: 1.1; margin-bottom: 4px;">
        <?php echo $m['incidents']; ?>
      </div>
      <div style="color: #94a3b8; font-size: 0.68em; font-weight: 700; text-transform: uppercase; letter-spacing: 0.5px;">
        Incidents
      </div>
    </div>
  </div>

  <!-- ACKNOWLEDGED TILE -->
  <div class="col-xs-4" style="padding: 0 4px;">
    <div style="background: rgba(255, 255, 255, 0.03); border: 1px solid rgba(255, 255, 255, 0.08); border-radius: 8px; padding: 10px 2px; text-align: center;">
      <div style="font-size: 1.35em; font-weight: 700; color: #38bdf8; line-height: 1.1; margin-bottom: 4px;">
        <?php echo $m['acks']; ?>
      </div>
      <div style="color: #94a3b8; font-size: 0.68em; font-weight: 700; text-transform: uppercase; letter-spacing: 0.5px;">
        Acknowledged
      </div>
    </div>
  </div>
</div>


            <a href="download.php?month=<?php echo urlencode($m['stamp']); ?>" class="btn btn-primary btn-block pdf-dl-btn" style="font-weight: bold; padding: 10px;">
              <i class="fa fa-file-pdf-o" aria-hidden="true"></i> Download PDF
            </a>
          </div>
        </div>
      </div>
    <?php endforeach; ?>
  </div>
</div>

<script>
document.addEventListener('DOMContentLoaded', function() {
  var dlButtons = document.querySelectorAll('.pdf-dl-btn');
  dlButtons.forEach(function(btn) {
    btn.addEventListener('click', function(e) {
      var self = this;
      self.classList.add('disabled');
      self.innerHTML = '<i class="fa fa-spinner fa-spin" aria-hidden="true"></i> Generating Report...';
      
      // Re-enable button after download stream starts
      setTimeout(function() {
        self.classList.remove('disabled');
        self.innerHTML = '<i class="fa fa-file-pdf-o" aria-hidden="true"></i> Download PDF Report';
      }, 4000);
    });
  });
});
</script>

<?php
include_once(__DIR__ . '/../../inc/footer.php');
?>
