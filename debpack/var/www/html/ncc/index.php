<?php
// INTERNAL API INTERCEPTOR FOR REAL-TIME LOAD & CENTRAL SQLITE HISTORY
$db_file = '/usr/local/share/nems/database/ncc_history.db';

function getHistoryDb() {
    global $db_file;
    try {
        if (!file_exists($db_file)) return null;
        $db = new PDO('sqlite:' . $db_file);
        $db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $db->exec("PRAGMA journal_mode = WAL;");
        $db->exec("PRAGMA busy_timeout = 10000;");
        return $db;
    } catch (Exception $e) {
        return null;
    }
}

// HELPER: RENDER & SANITIZE WALLPAPER OUTPUT
function getWallpaperOutput() {
    $wallpaper_file = '/var/www/html/inc/wallpaper.php';
    if (!file_exists($wallpaper_file)) return '';
    ob_start();
    require $wallpaper_file;
    $html = trim((string)ob_get_clean());
    // Sanitize trailing '#' in radial-gradient if Case 9 daily color has missing HSV values
    $html = str_replace(',#)', ',#000000)', $html);
    return $html;
}

// ENDPOINT: DYNAMIC WALLPAPER HASH & CONTENT SYNC
if (isset($_GET['getwallpaper'])) {
    header('Content-Type: application/json');
    $html = getWallpaperOutput();
    echo json_encode([
        'hash' => md5($html),
        'html' => $html
    ]);
    exit;
}

if (isset($_GET['getload'])) {
    header('Content-Type: application/json');
    $cores = (int)shell_exec('nproc');
    if ($cores < 1) $cores = 1;
    $updating = (int)trim((string)@shell_exec('/usr/local/bin/nems-info update 2>/dev/null'));
    echo json_encode([
        'load' => sys_getloadavg(),
        'cores' => $cores,
        'updating' => $updating
    ]);
    exit;
}

if (isset($_GET['getnotifications'])) {
    header('Content-Type: application/json');
    $db = getHistoryDb();
    $sinceId = isset($_GET['since']) ? (int)$_GET['since'] : 0;

    if (isset($_GET['client_id'])) {
        $cid = preg_replace('/[^a-zA-Z0-9_\-]/', '', $_GET['client_id']);
        if (!empty($cid) && $db) {
            try {
                $ip = $_SERVER['REMOTE_ADDR'] ?? '127.0.0.1';
                $stmtSession = $db->prepare("INSERT INTO active_sessions (client_id, last_seen, ip_address) VALUES (?, ?, ?) ON CONFLICT(client_id) DO UPDATE SET last_seen = EXCLUDED.last_seen, ip_address = EXCLUDED.ip_address");
                $stmtSession->execute([$cid, time(), $ip]);
            } catch (Exception $e) {}
        }
    }

    $items = [];
    if ($db) {
        try {
            $stmt = $db->prepare("SELECT id, timestamp, sender, display_text, speech_text, state_class, is_ai FROM notification_feed WHERE id > ? ORDER BY id ASC");
            $stmt->execute([$sinceId]);
            $items = $stmt->fetchAll(PDO::FETCH_ASSOC);
        } catch (Exception $e) {}
    }

    echo json_encode(['success' => true, 'notifications' => $items]);
    exit;
}

if (isset($_GET['gethistory'])) {
    header('Content-Type: application/json');
    $db = getHistoryDb();
    $now = time();
    $start24h = $now - 86400;

    $slaData = [];
    $hostData = [];
    $avgHealth = 100;
    $daemonStale = true;

    if ($db) {
        try {
            $stmtHb = $db->query("SELECT last_heartbeat FROM daemon_status WHERE id = 1");
            $lastHb = $stmtHb ? $stmtHb->fetchColumn() : false;
            if ($lastHb !== false && ($now - (int)$lastHb) <= 60) {
                $daemonStale = false;
            }

            $stmt = $db->prepare("SELECT bucket_time, sla_value FROM sla_snapshots WHERE bucket_time >= ? ORDER BY bucket_time ASC");
            $stmt->execute([$start24h]);
            $slaRows = $stmt->fetchAll(PDO::FETCH_ASSOC);

            if (!empty($slaRows)) {
                $sum = 0;
                foreach ($slaRows as $r) {
                    $slaData[] = ['timestamp' => (int)$r['bucket_time'] * 1000, 'sla' => (int)$r['sla_value']];
                    $sum += (int)$r['sla_value'];
                }
                $avgHealth = round($sum / count($slaRows));
            }

            $stmtH = $db->prepare("SELECT bucket_time, host_name, state_code FROM host_snapshots WHERE bucket_time >= ? ORDER BY bucket_time ASC");
            $stmtH->execute([$start24h]);
            $hostRows = $stmtH->fetchAll(PDO::FETCH_ASSOC);

            $currentSlot = floor($now / 1800);
            $hostsMap = [];

            foreach ($hostRows as $hr) {
                $hName = $hr['host_name'];
                $bSlot = floor((int)$hr['bucket_time'] / 1800);
                $state = (int)$hr['state_code'];

                if (!isset($hostsMap[$hName])) $hostsMap[$hName] = array_fill(0, 48, 'seg-ok');

                $slotOffset = 47 - ($currentSlot - $bSlot);
                if ($slotOffset >= 0 && $slotOffset < 48) {
                    if ($state === 2) $hostsMap[$hName][$slotOffset] = 'seg-crit';
                    elseif ($state === 1) $hostsMap[$hName][$slotOffset] = 'seg-ack';
                }
            }
            $hostData = $hostsMap;
        } catch (Exception $e) {}
    }

    echo json_encode(['success' => true, 'sla_history' => $slaData, 'avg_health' => $avgHealth, 'host_history' => $hostData, 'daemon_stale' => $daemonStale]);
    exit;
}

$tv_24h = 3;
$conf_file = '/usr/local/share/nems/nems.conf';
if (file_exists($conf_file)) {
    $conf_content = file_get_contents($conf_file);
    if (preg_match('/tv_24h\s*=\s*"?([1-3])"?/', $conf_content, $matches)) {
        $tv_24h = (int)$matches[1];
    }
}

$phonetics_file = __DIR__ . '/phonetics.conf';
$phonetics_map = [];
if (file_exists($phonetics_file)) {
    $lines = file($phonetics_file, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
    foreach ($lines as $line) {
        $line = trim($line);
        if (empty($line) || $line[0] === '#') continue;
        $parts = explode('=', $line, 2);
        if (count($parts) === 2) $phonetics_map[trim($parts[0])] = trim($parts[1]);
    }
}

// RENDER INITIAL WALLPAPER STATE
$initial_wallpaper_html = getWallpaperOutput();
$initial_wallpaper_hash = md5($initial_wallpaper_html);
?>
<!DOCTYPE html>
<html lang="en">
<head>
  <meta charset="UTF-8">
  <title>NEMS Central Command</title>
  <script src="./js/chart.min.js"></script>
  <style>
    :root {
      --bg: #050811;
      --panel-bg: rgba(10, 16, 28, 0.45);
      --static-cyan: #00f0ff;
      --green: #00ff88;
      --warn: #ffaa00;
      --crit: #ff0055;
      --unknown: #a855f7;
      --font: 'Segoe UI', Roboto, sans-serif;
      --theme-color: #00f0ff;
      --theme-border: rgba(0, 240, 255, 0.25);
    }

    * { box-sizing: border-box; margin: 0; padding: 0; }

    html, body { width: 100vw; height: 100vh; overflow: hidden; }

    body {
      background-color: var(--bg);
      color: #e0f0ff;
      font-family: var(--font);
      display: flex;
      flex-direction: column;
      transition: cursor 0.2s ease, background 0.8s ease;
      user-select: none;
      -webkit-user-select: none;
      -moz-user-select: none;
      -ms-user-select: none;
    }

    body.is-warn { --theme-color: #ffaa00; --theme-border: rgba(255, 170, 0, 0.35); }
    body.is-crit { --theme-color: #ff0055; --theme-border: rgba(255, 0, 85, 0.45); }

    #bg-canvas { position: fixed; top: 0; left: 0; width: 100vw; height: 100vh; z-index: -10; pointer-events: none; }

    #connection-lost-overlay {
      display: none;
      position: fixed;
      top: 0; left: 0; width: 100vw; height: 100vh;
      background: rgba(5, 8, 17, 0.94);
      z-index: 9999;
      flex-direction: column;
      justify-content: center;
      align-items: center;
      backdrop-filter: blur(8px);
    }
    #connection-lost-overlay.active { display: flex; }
    .lost-title { font-size: 2.2rem; font-weight: bold; color: var(--crit); letter-spacing: 4px; text-shadow: 0 0 20px var(--crit); margin-bottom: 8px; }
    .lost-sub { font-size: 0.85rem; color: #8a9bb0; letter-spacing: 2px; }

    .lost-update-badge {
      display: none;
      margin-top: 16px;
      font-size: 0.82rem;
      color: var(--warn);
      letter-spacing: 1.5px;
      font-weight: bold;
      background: rgba(255, 170, 0, 0.15);
      border: 1px solid var(--warn);
      padding: 10px 18px;
      border-radius: 4px;
      text-align: center;
      box-shadow: 0 0 15px rgba(255, 170, 0, 0.2);
      animation: pulseUpdate 2s infinite ease-in-out;
    }
    @keyframes pulseUpdate { 0%, 100% { opacity: 1; } 50% { opacity: 0.6; } }

    #fireworks-canvas { position: fixed; top: 0; left: 0; width: 100vw; height: 100vh; pointer-events: none; z-index: 9998; }

    header {
      height: 48px;
      flex-shrink: 0;
      display: flex;
      justify-content: space-between;
      align-items: center;
      padding: 0 20px;
      border-bottom: 1px solid var(--theme-border);
      background: linear-gradient(180deg, rgba(0,240,255,0.12) 0%, transparent 100%);
      transition: border-color 0.8s ease;
    }
    .title-box h1 { font-size: 1.35rem; letter-spacing: 3px; color: var(--theme-color); text-shadow: 0 0 12px var(--theme-color); transition: color 0.8s ease, text-shadow 0.8s ease; }
    .title-box span { font-size: 0.65rem; color: #8a9bb0; letter-spacing: 1.5px; }

    .stale-badge {
      font-size: 0.72rem;
      font-weight: bold;
      letter-spacing: 1.5px;
      color: var(--warn);
      background: rgba(255, 170, 0, 0.15);
      border: 1px solid var(--warn);
      padding: 4px 12px;
      border-radius: 4px;
      animation: pulseWarn 2s infinite ease-in-out;
    }
    @keyframes pulseWarn { 0%, 100% { opacity: 1; } 50% { opacity: 0.4; } }

    #clock { transition: color 0.8s ease; }

    .grid { flex: 1; min-height: 0; display: grid; grid-template-columns: 320px 1fr 420px; grid-template-rows: 100%; gap: 10px; padding: 10px; overflow: hidden; }

    .panel {
      background: var(--panel-bg);
      border: 1px solid var(--theme-border);
      border-radius: 4px;
      padding: 12px;
      display: flex;
      flex-direction: column;
      clip-path: polygon(0 0, calc(100% - 12px) 0, 100% 12px, 100% 100%, 12px 100%, 0 calc(100% - 12px));
      box-shadow: inset 0 0 15px rgba(0,240,255,0.03);
      min-height: 0;
      backdrop-filter: blur(2px);
      transition: border-color 0.8s ease;
    }

    .left-module { margin-bottom: 10px; flex-shrink: 0; }
    .left-module.fill-module { margin-bottom: 0; flex: 1; display: flex; flex-direction: column; min-height: 0; }

    .panel h2 {
      font-size: 0.78rem;
      letter-spacing: 2px;
      color: var(--theme-color);
      text-transform: uppercase;
      margin-bottom: 6px;
      border-bottom: 1px dashed var(--theme-border);
      padding-bottom: 4px;
      display: flex;
      justify-content: space-between;
      align-items: center;
      transition: color 0.8s ease, border-color 0.8s ease;
    }

    .center-layout { display: grid; grid-template-rows: auto 1fr 165px; gap: 10px; height: 100%; min-height: 0; }

    .hud-gauges {
      display: grid;
      grid-template-columns: 1fr 1fr 1fr 1fr;
      gap: 10px;
      background: rgba(0, 240, 255, 0.02);
      border: 1px solid var(--theme-border);
      padding: 6px 10px;
      border-radius: 4px;
      backdrop-filter: blur(2px);
      transition: border-color 0.8s ease;
    }
    .gauge-box { display: flex; flex-direction: column; align-items: center; justify-content: center; position: relative; }
    .gauge-canvas { width: 78px; height: 78px; }
    .gauge-lbl {
      font-size: 0.58rem;
      color: #8a9bb0;
      letter-spacing: 1px;
      margin-top: 2px;
      text-transform: uppercase;
      font-weight: 600;
      white-space: nowrap;
    }

    .matrix-container {
      background: rgba(0, 0, 0, 0.22);
      border: 1px solid var(--theme-border);
      padding: 12px;
      overflow: hidden;
      border-radius: 4px;
      display: flex;
      flex-direction: column;
      min-height: 0;
      position: relative;
      backdrop-filter: blur(2px);
      transition: border-color 0.8s ease;
    }

    #page-indicator {
      position: absolute;
      top: 12px;
      right: 14px;
      color: var(--theme-color);
      font-size: 0.72rem;
      font-weight: bold;
      letter-spacing: 1px;
      background: rgba(0, 240, 255, 0.1);
      padding: 2px 8px;
      border-radius: 3px;
      border: 1px solid var(--theme-border);
      transition: color 0.8s ease, border-color 0.8s ease;
    }

    .node-grid-wrapper {
      flex: 1;
      min-height: 0;
      overflow: hidden;
      position: relative;
      margin-top: 4px;
      cursor: grab;
      touch-action: pan-y;
    }
    .node-grid-wrapper:active { cursor: grabbing; }

    .node-grid {
      display: grid;
      grid-template-columns: repeat(auto-fill, minmax(280px, 1fr));
      gap: 10px;
      height: 100%;
      align-content: start;
      transition: opacity 0.3s ease, transform 0.3s ease;
      opacity: 1;
      transform: translateX(0);
    }

    .node-grid.sliding-out {
      opacity: 0;
      transform: translateX(-20px);
    }

    .node-card {
      background: rgba(15, 23, 42, 0.38);
      border: 1px solid var(--theme-border);
      padding: 10px 12px;
      border-radius: 6px;
      min-height: 108px;
      display: flex;
      flex-direction: column;
      justify-content: space-between;
      transition: border-color 0.3s ease, background 0.3s ease, transform 0.2s ease, box-shadow 0.2s ease;
      box-shadow: 0 4px 14px rgba(0,0,0,0.25);
      backdrop-filter: blur(2px);
      cursor: pointer;
    }
    .node-card:hover {
      transform: translateY(-2px);
      border-color: var(--static-cyan);
      box-shadow: 0 0 15px rgba(0, 240, 255, 0.25);
    }
    .node-card.ok { border-color: rgba(0,255,136,0.4); box-shadow: inset 0 0 10px rgba(0,255,136,0.05); }
    .node-card.warn { border-color: var(--warn); background: rgba(255,170,0,0.15); }
    .node-card.crit { border-color: var(--crit); background: rgba(255,0,85,0.20); box-shadow: 0 0 15px rgba(255,0,85,0.3); }
    .node-card.unk { border-color: var(--unknown); background: rgba(168,85,247,0.15); }
    .node-card.ack { border-color: var(--static-cyan); background: rgba(0, 240, 255, 0.08); }

    .node-header { margin-bottom: 4px; }
    .node-name { font-size: 0.88rem; font-weight: 700; color: #ffffff; line-height: 1.3; margin-bottom: 4px; word-break: break-word; }
    .node-status-badge { display: inline-block; font-size: 0.62rem; font-weight: bold; padding: 2px 6px; border-radius: 3px; letter-spacing: 0.5px; text-transform: uppercase; }
    .node-card.ok .node-status-badge { background: rgba(0,255,136,0.15); color: var(--green); border: 1px solid rgba(0,255,136,0.3); }
    .node-card.warn .node-status-badge { background: rgba(255,170,0,0.2); color: var(--warn); border: 1px solid rgba(255,170,0,0.4); }
    .node-card.crit .node-status-badge { background: rgba(255,0,85,0.25); color: var(--crit); border: 1px solid rgba(255,0,85,0.5); }
    .node-card.unk .node-status-badge { background: rgba(168,85,247,0.2); color: var(--unknown); border: 1px solid rgba(168,85,247,0.4); }
    .node-card.ack .node-status-badge { background: rgba(0, 240, 255, 0.2); color: var(--static-cyan); border: 1px solid rgba(0, 240, 255, 0.4); }

    .node-card-bottom { display: flex; flex-direction: column; gap: 4px; border-top: 1px dashed rgba(0, 240, 255, 0.15); padding-top: 6px; margin-top: 4px; }
    .node-card-meta-row { display: flex; justify-content: space-between; align-items: center; font-size: 0.68rem; color: #8a9bb0; }

    .history-bar-container { display: flex; gap: 1px; height: 6px; width: 100%; background: rgba(255, 255, 255, 0.05); border-radius: 2px; padding: 1px; }
    .history-bar-segment { flex: 1; height: 100%; border-radius: 1px; transition: background-color 0.3s ease; }
    .history-bar-segment.seg-ok { background-color: var(--green); box-shadow: 0 0 2px rgba(0,255,136,0.3); }
    .history-bar-segment.seg-crit { background-color: var(--crit); box-shadow: 0 0 3px rgba(255,0,85,0.6); }
    .history-bar-segment.seg-ack { background-color: var(--static-cyan); box-shadow: 0 0 3px rgba(0,240,255,0.6); }

    .chart-box {
      background: rgba(0, 0, 0, 0.20);
      border: 1px solid var(--theme-border);
      padding: 8px 10px 4px 10px;
      border-radius: 4px;
      display: flex;
      flex-direction: column;
      height: 100%;
      min-height: 0;
      backdrop-filter: blur(2px);
      transition: border-color 0.8s ease;
    }

    .stat-row { display: grid; grid-template-columns: 1fr 1fr; gap: 6px; }
    .card { background: rgba(255,255,255,0.03); border-left: 3px solid var(--theme-color); padding: 6px; transition: border-color 0.8s ease; }
    .card.ok { border-color: var(--green); }
    .card.warn { border-color: var(--warn); }
    .card.crit { border-color: var(--crit); }
    .card .num { font-size: 1.2rem; font-weight: bold; }
    .card .label { font-size: 0.6rem; color: #8a9bb0; letter-spacing: 1px; }

    .chat-container {
      flex: 1;
      background: rgba(0, 0, 0, 0.22);
      border: 1px solid var(--theme-border);
      border-radius: 4px;
      padding: 8px;
      overflow-y: auto;
      display: flex;
      flex-direction: column;
      gap: 6px;
      min-height: 0;
      backdrop-filter: blur(2px);
      transition: border-color 0.8s ease;
      scrollbar-width: none;
      -ms-overflow-style: none;
      cursor: grab;
      touch-action: pan-x;
    }
    .chat-container:active { cursor: grabbing; }
    .chat-container::-webkit-scrollbar { display: none; }

    .chat-item {
      background: rgba(0, 240, 255, 0.05);
      border-left: 3px solid var(--static-cyan);
      padding: 6px 8px;
      border-radius: 3px;
      font-size: 0.72rem;
      line-height: 1.35;
      animation: fadeIn 0.3s ease-in;
    }
    .chat-item.ai { border-left-color: var(--green); background: rgba(0, 255, 136, 0.05); }
    .chat-item.alert, .chat-item.crit { border-left-color: var(--crit); background: rgba(255, 0, 85, 0.08); }
    .chat-item.warn { border-left-color: var(--warn); background: rgba(255, 170, 0, 0.08); }
    .chat-item.unk { border-left-color: var(--unknown); background: rgba(168,85,247,0.08); }
    .chat-item.ok { border-left-color: var(--static-cyan); background: rgba(0, 240, 255, 0.05); }

    .chat-meta { display: flex; justify-content: space-between; font-size: 0.6rem; color: #8a9bb0; margin-bottom: 2px; font-weight: bold; }
    .chat-text { color: #d0e8ff; word-break: break-word; }

    @keyframes fadeIn { from { opacity: 0; transform: translateY(-4px); } to { opacity: 1; transform: translateY(0); } }

    .perf-widget { background: rgba(0,240,255,0.03); border: 1px solid var(--theme-border); padding: 6px; margin-top: 4px; border-radius: 3px; transition: border-color 0.8s ease; }
    .perf-title { font-size: 0.6rem; color: #8a9bb0; letter-spacing: 1px; text-transform: uppercase; margin-bottom: 4px; }
    .meter-bar-track { height: 8px; background: rgba(255,255,255,0.08); border-radius: 4px; overflow: hidden; margin-top: 3px; }
    .meter-bar-fill { height: 100%; background: linear-gradient(90deg, var(--static-cyan), var(--green)); border-radius: 4px; transition: width 0.5s ease, background 0.5s ease; }
    .dual-meter-row { display: flex; gap: 8px; font-size: 0.7rem; margin-top: 2px; }
    .meter-sub-box { flex: 1; }

    .incidents {
      flex: 1;
      overflow-y: auto;
      min-height: 0;
      scrollbar-width: none;
      -ms-overflow-style: none;
      cursor: grab;
      touch-action: pan-x;
    }
    .incidents:active { cursor: grabbing; }
    .incidents::-webkit-scrollbar { display: none; }

    .incident-item {
      background: rgba(255,0,85,0.08);
      border: 1px solid rgba(255,0,85,0.3);
      padding: 8px 10px;
      margin-bottom: 6px;
      border-radius: 4px;
      cursor: pointer;
      transition: border-color 0.2s ease, transform 0.2s ease, box-shadow 0.2s ease;
    }
    .incident-item:hover {
      transform: translateY(-2px);
      border-color: var(--static-cyan);
      box-shadow: 0 0 12px rgba(0, 240, 255, 0.25);
    }
    .incident-item.warn { background: rgba(255,170,0,0.08); border-color: rgba(255,170,0,0.3); }
    .incident-item.unk { background: rgba(168,85,247,0.08); border-color: rgba(168,85,247,0.3); }
    .incident-item.ack { background: rgba(0, 240, 255, 0.06); border-color: rgba(0, 240, 255, 0.35); }
    .incident-top-line { display: flex; justify-content: space-between; align-items: center; gap: 8px; margin-bottom: 4px; }
    .incident-check { font-size: 0.82rem; font-weight: 700; color: #ffffff; line-height: 1.3; word-break: break-word; }
    .incident-timer { font-size: 0.62rem; color: #ff88a5; background: rgba(255,0,85,0.25); padding: 2px 5px; border-radius: 3px; white-space: nowrap; font-weight: bold; }
    .incident-item.warn .incident-timer { color: #ffe088; background: rgba(255,170,0,0.25); }
    .incident-item.unk .incident-timer { color: #d8b4fe; background: rgba(168,85,247,0.25); }
    .incident-item.ack .incident-timer { color: var(--static-cyan); background: rgba(0, 240, 255, 0.2); }
    .incident-host { font-size: 0.75rem; font-weight: 600; color: var(--static-cyan); margin-bottom: 4px; word-break: break-word; }
    .incident-msg { font-size: 0.7rem; color: #b0c4de; line-height: 1.35; word-break: break-word; }
    .incident-memo {
      font-size: 0.68rem;
      font-style: italic;
      color: var(--static-cyan);
      margin-top: 4px;
      padding-top: 4px;
      border-top: 1px dashed rgba(0, 240, 255, 0.2);
    }

    #host-modal-overlay {
      display: none;
      position: fixed;
      top: 0; left: 0; width: 100vw; height: 100vh;
      background: rgba(3, 7, 18, 0.82);
      backdrop-filter: blur(12px);
      z-index: 10000;
      justify-content: center;
      align-items: center;
      opacity: 0;
      transition: opacity 0.25s ease;
    }
    #host-modal-overlay.active {
      display: flex;
      opacity: 1;
    }

    .modal-window {
      width: 90vw;
      max-width: 960px;
      max-height: 85vh;
      background: rgba(8, 14, 26, 0.94);
      border: 1px solid var(--static-cyan);
      box-shadow: 0 0 35px rgba(0, 240, 255, 0.22), inset 0 0 20px rgba(0, 240, 255, 0.05);
      clip-path: polygon(0 0, calc(100% - 20px) 0, 100% 20px, 100% 100%, 20px 100%, 0 calc(100% - 20px));
      display: flex;
      flex-direction: column;
      padding: 20px;
      position: relative;
      transform: scale(0.92) translateY(15px);
      transition: transform 0.25s cubic-bezier(0.175, 0.885, 0.32, 1.275);
    }
    #host-modal-overlay.active .modal-window {
      transform: scale(1) translateY(0);
    }

    .modal-header {
      display: flex;
      justify-content: space-between;
      align-items: flex-start;
      border-bottom: 1px dashed rgba(0, 240, 255, 0.3);
      padding-bottom: 12px;
      margin-bottom: 16px;
    }
    .modal-tag {
      font-size: 0.62rem;
      letter-spacing: 2px;
      color: var(--static-cyan);
      font-weight: 700;
      margin-bottom: 2px;
    }
    .modal-title-box h2 {
      font-size: 1.5rem;
      color: #ffffff;
      letter-spacing: 2px;
      text-shadow: 0 0 10px rgba(0, 240, 255, 0.4);
    }
    .modal-host-sub {
      font-size: 0.75rem;
      color: #8a9bb0;
      margin-top: 2px;
    }

    .modal-close-btn {
      background: rgba(255, 0, 85, 0.15);
      border: 1px solid var(--crit);
      color: var(--crit);
      padding: 6px 14px;
      font-size: 0.72rem;
      font-weight: bold;
      letter-spacing: 1.5px;
      border-radius: 3px;
      cursor: pointer;
      transition: background 0.2s ease, color 0.2s ease, box-shadow 0.2s ease;
    }
    .modal-close-btn:hover {
      background: var(--crit);
      color: #ffffff;
      box-shadow: 0 0 12px var(--crit);
    }

    .modal-body {
      display: grid;
      grid-template-columns: 280px 1fr;
      gap: 16px;
      flex: 1;
      min-height: 0;
      overflow: hidden;
    }

    .modal-sidebar {
      display: flex;
      flex-direction: column;
      gap: 12px;
    }

    .modal-card {
      background: rgba(0, 240, 255, 0.03);
      border: 1px solid rgba(0, 240, 255, 0.2);
      padding: 12px;
      border-radius: 4px;
    }
    .modal-card-lbl {
      font-size: 0.62rem;
      color: #8a9bb0;
      letter-spacing: 1.5px;
      font-weight: bold;
      margin-bottom: 6px;
    }

    .modal-main {
      display: flex;
      flex-direction: column;
      min-height: 0;
    }

    .modal-svc-list {
      flex: 1;
      overflow-y: auto;
      display: flex;
      flex-direction: column;
      gap: 8px;
      padding-right: 4px;
      scrollbar-width: none;
      -ms-overflow-style: none;
      cursor: grab;
      touch-action: pan-x;
    }
    .modal-svc-list:active { cursor: grabbing; }
    .modal-svc-list::-webkit-scrollbar { display: none; }

    .modal-svc-card {
      background: rgba(15, 23, 42, 0.5);
      border: 1px solid rgba(0, 240, 255, 0.2);
      border-left: 4px solid var(--static-cyan);
      padding: 10px 12px;
      border-radius: 4px;
      transition: opacity 0.3s ease;
    }
    .modal-svc-card.ok { border-left-color: var(--green); }
    .modal-svc-card.warn { border-left-color: var(--warn); background: rgba(255, 170, 0, 0.08); }
    .modal-svc-card.crit { border-left-color: var(--crit); background: rgba(255, 0, 85, 0.1); }
    .modal-svc-card.unk { border-left-color: var(--unknown); }
    .modal-svc-card.ack { border-left-color: var(--static-cyan); background: rgba(0, 240, 255, 0.08); }
    .modal-svc-card.host-offline { border-left-color: var(--crit); opacity: 0.65; background: rgba(255, 0, 85, 0.05); }

    .modal-svc-top {
      display: flex;
      justify-content: space-between;
      align-items: center;
      margin-bottom: 4px;
    }
    .modal-svc-name {
      font-size: 0.85rem;
      font-weight: bold;
      color: #ffffff;
    }
    .modal-svc-msg {
      font-size: 0.72rem;
      color: #b0c4de;
      line-height: 1.35;
      word-break: break-word;
    }
  </style>
</head>
<body>

  <canvas id="bg-canvas"></canvas>

  <div id="connection-lost-overlay">
    <div class="lost-title">⚡ LOST CONNECTION</div>
    <div class="lost-sub">NEMS SERVER IS NOT RESPONDING - AWAITING CONNECTION...</div>
    <div id="lost-update-badge" class="lost-update-badge">
      ⚙ NEMS UPDATE IN PROGRESS &mdash; PLEASE STAND BY WHILE SYSTEM UPDATES APPLY
    </div>
  </div>

  <canvas id="fireworks-canvas"></canvas>

  <!-- MINORITY REPORT TACTICAL NODE TELEMETRY MODAL WINDOW -->
  <div id="host-modal-overlay" onclick="if(event.target===this) closeHostModal();">
    <div class="modal-window">
      <div class="modal-header">
        <div class="modal-title-box">
          <div class="modal-tag">TACTICAL NODE TELEMETRY // DATA MATRIX</div>
          <h2 id="modal-host-alias">Host Name</h2>
          <div class="modal-host-sub" id="modal-host-sub">hostname | 192.168.0.X</div>
        </div>
        <button class="modal-close-btn" onclick="closeHostModal()">✕ CLOSE [ESC]</button>
      </div>
      <div class="modal-body">
        <div class="modal-sidebar">
          <div class="modal-card">
            <div class="modal-card-lbl">CURRENT NODE STATE</div>
            <div id="modal-node-status-badge" style="display:inline-block; font-size:0.75rem; font-weight:bold; padding:4px 10px; border-radius:3px;">ONLINE</div>
          </div>
          <div class="modal-card">
            <div class="modal-card-lbl">24-HOUR HEALTH</div>
            <div id="modal-24h-bar-container" style="margin-top: 6px;"></div>
          </div>
        </div>
        <div class="modal-main">
          <div class="modal-card-lbl" style="margin-bottom: 8px;">MONITORED SERVICES (<span id="modal-svc-count">0</span>)</div>
          <div id="modal-svc-list" class="modal-svc-list"></div>
        </div>
      </div>
    </div>
  </div>

  <header>
    <div class="title-box">
      <h1>NEMS CENTRAL COMMAND</h1>
      <span>REAL-TIME ENTERPRISE INFRASTRUCTURE HEALTH</span>
    </div>
    <div id="daemon-stale-badge" class="stale-badge" style="display:none;">⚠️ DAEMON OFFLINE (STALE DATA)</div>
    <div id="clock" style="font-size: 1rem; letter-spacing: 2px; color: var(--theme-color);">--:--:--</div>
  </header>

  <div class="grid">
    <div class="panel">
      <div class="left-module">
        <h2>Host Summary</h2>
        <div class="stat-row">
          <div class="card ok"><div class="num" id="h-up">0</div><div class="label">HOSTS UP</div></div>
          <div class="card crit"><div class="num" id="h-down">0</div><div class="label">HOSTS DOWN</div></div>
        </div>
      </div>

      <div class="left-module">
        <h2>Service Summary</h2>
        <div class="stat-row">
          <div class="card ok"><div class="num" id="s-ok">0</div><div class="label">SERVICES OK</div></div>
          <div class="card warn"><div class="num" id="s-warn">0</div><div class="label">WARNING</div></div>
          <div class="card crit"><div class="num" id="s-crit">0</div><div class="label">CRITICAL</div></div>
          <div class="card"><div class="num" id="s-unknown">0</div><div class="label">UNKNOWN</div></div>
        </div>
      </div>

      <div class="left-module">
        <h2>Smart Telemetry</h2>
        <div id="perf-widgets"></div>
      </div>

      <div class="left-module fill-module">
        <h2>System Notifications</h2>
        <div class="chat-container" id="chat-log">
          <div style="font-size:0.7rem; color:#8a9bb0; text-align:center; padding:10px;">Initializing Comm Feed...</div>
        </div>
      </div>
    </div>

    <div class="center-layout">
      <div class="hud-gauges">
        <div class="gauge-box">
          <canvas id="gauge-overall" class="gauge-canvas" width="156" height="156"></canvas>
          <div class="gauge-lbl">CURRENT HEALTH</div>
        </div>
        <div class="gauge-box">
          <canvas id="gauge-avg" class="gauge-canvas" width="156" height="156"></canvas>
          <div class="gauge-lbl">TODAY'S HEALTH</div>
        </div>
        <div class="gauge-box">
          <canvas id="gauge-host" class="gauge-canvas" width="156" height="156"></canvas>
          <div class="gauge-lbl">HOST HEALTH</div>
        </div>
        <div class="gauge-box">
          <canvas id="gauge-svc" class="gauge-canvas" width="156" height="156"></canvas>
          <div class="gauge-lbl">SERVICE HEALTH</div>
        </div>
      </div>

      <div class="matrix-container">
        <h2><span>MONITORED HOST NODES</span></h2>
        <span id="page-indicator">PAGE 1/1</span>
        <div class="node-grid-wrapper" id="node-grid-wrapper">
          <div class="node-grid" id="node-grid"></div>
        </div>
      </div>

      <div class="chart-box">
        <h2 style="font-size:0.7rem; color:var(--theme-color); margin-bottom:2px; transition: color 0.8s ease;">INFRASTRUCTURE HEALTH TIMELINE</h2>
        <div style="flex:1; position:relative; min-height:0; width:100%;">
          <canvas id="slaChart"></canvas>
        </div>
      </div>
    </div>

    <div class="panel">
      <h2>Active Tactical Incidents <span id="inc-count" style="color:var(--crit);">0</span></h2>
      <div class="incidents" id="incident-list"></div>
    </div>
  </div>

  <script>
    // RESILIENT 4:00 AM DAILY RELOAD (WITH NETWORK & SERVER PRE-FLIGHT VERIFICATION)
    function schedule4AMReload() {
      const now = new Date();
      const next4AM = new Date();
      next4AM.setHours(4, 0, 0, 0);
      if (now >= next4AM) {
        next4AM.setDate(next4AM.getDate() + 1);
      }
      const msUntil4AM = next4AM.getTime() - now.getTime();
      setTimeout(attemptSafeReload, msUntil4AM);
    }

    async function attemptSafeReload() {
      if (isNemsUpdating) {
        console.log('[4AM Reload] NEMS upgrade in progress. Postponing reload for 60 seconds...');
        setTimeout(attemptSafeReload, 60000);
        return;
      }

      if (typeof navigator.onLine !== 'undefined' && !navigator.onLine) {
        console.warn('[4AM Reload] Network adapter offline. Postponing reload for 60 seconds...');
        setTimeout(attemptSafeReload, 60000);
        return;
      }

      try {
        const controller = new AbortController();
        const timeoutId = setTimeout(() => controller.abort(), 8000);
        const probeUrl = window.location.pathname + (window.location.search ? window.location.search + '&' : '?') + '_probe=' + Date.now();

        const response = await fetch(probeUrl, {
          method: 'GET',
          cache: 'no-store',
          headers: { 'Cache-Control': 'no-cache, no-store' },
          signal: controller.signal
        });
        clearTimeout(timeoutId);

        if (response.ok) {
          window.location.reload();
          return;
        }
      } catch (err) {
        console.warn('[4AM Reload] Server unreachable or network down. Postponing reload:', err);
      }

      setTimeout(attemptSafeReload, 60000);
    }
    schedule4AMReload();

    let currentOverallSla = 100;
    let serverHostHistoryMap = {};
    let lastNotificationId = 0;
    let consecutiveFailures = 0;
    let isFirstNotificationSync = true;
    let wasDaemonStale = false;
    let wasConnectionLost = false;

    let isNemsUpdating = false;
    let wasNemsUpdating = null;

    let nccClientId = sessionStorage.getItem('ncc_client_id');
    if (!nccClientId) {
      nccClientId = 'console-' + Math.random().toString(36).substring(2, 11);
      sessionStorage.setItem('ncc_client_id', nccClientId);
    }

    function playTacticalSound(type = 'alert') {
      try {
        const AudioCtx = window.AudioContext || window.webkitAudioContext;
        if (!AudioCtx) return;
        if (!window.audioCtx) window.audioCtx = new AudioCtx();
        if (window.audioCtx.state === 'suspended') window.audioCtx.resume();

        const osc = window.audioCtx.createOscillator();
        const gain = window.audioCtx.createGain();
        const now = window.audioCtx.currentTime;

        if (type === 'click') {
          osc.type = 'sine';
          osc.frequency.setValueAtTime(1200, now);
          osc.frequency.exponentialRampToValueAtTime(2400, now + 0.04);
          gain.gain.setValueAtTime(0.06, now);
          gain.gain.exponentialRampToValueAtTime(0.001, now + 0.04);
          osc.connect(gain);
          gain.connect(window.audioCtx.destination);
          osc.start(now);
          osc.stop(now + 0.04);
        } else if (type === 'klaxon') {
          osc.type = 'square';
          osc.frequency.setValueAtTime(600, now);
          osc.frequency.setValueAtTime(800, now + 0.25);
          osc.frequency.setValueAtTime(600, now + 0.5);
          osc.frequency.setValueAtTime(800, now + 0.75);
          gain.gain.setValueAtTime(0.08, now);
          gain.gain.linearRampToValueAtTime(0.0, now + 1.0);
          osc.connect(gain);
          gain.connect(window.audioCtx.destination);
          osc.start(now);
          osc.stop(now + 1.0);
        } else if (type === 'alert') {
          osc.type = 'sine';
          osc.frequency.setValueAtTime(880, now);
          osc.frequency.exponentialRampToValueAtTime(220, now + 0.2);
          gain.gain.setValueAtTime(0.12, now);
          gain.gain.exponentialRampToValueAtTime(0.001, now + 0.2);
          osc.connect(gain);
          gain.connect(window.audioCtx.destination);
          osc.start(now);
          osc.stop(now + 0.2);
        } else if (type === 'recovery') {
          osc.type = 'sine';
          osc.frequency.setValueAtTime(329.63, now);
          osc.frequency.exponentialRampToValueAtTime(523.25, now + 0.3);
          gain.gain.setValueAtTime(0.08, now);
          gain.gain.exponentialRampToValueAtTime(0.001, now + 0.32);
          osc.connect(gain);
          gain.connect(window.audioCtx.destination);
          osc.start(now);
          osc.stop(now + 0.32);
        }
      } catch(e) {}
    }

    function getHealthThresholdColor(val) {
      if (val >= 90) return '#00f0ff';
      if (val >= 75) return '#ffaa00';
      return '#ff0055';
    }

    function renderSciFiGauge(canvasId, value) {
      const canvas = document.getElementById(canvasId);
      if (!canvas) return;
      const ctx = canvas.getContext('2d');
      const w = canvas.width, h = canvas.height;
      const cx = w / 2, cy = h / 2, radius = cx - 14;

      ctx.clearRect(0, 0, w, h);
      const val = Math.max(0, Math.min(100, Math.round(value)));
      const activeColor = getHealthThresholdColor(val);

      const startAngle = 0.75 * Math.PI;
      const totalArc = 1.5 * Math.PI;
      const currentArc = startAngle + (val / 100) * totalArc;

      ctx.strokeStyle = 'rgba(0, 240, 255, 0.12)';
      ctx.lineWidth = 5;
      ctx.beginPath();
      ctx.arc(cx, cy, radius, startAngle, startAngle + totalArc);
      ctx.stroke();

      ctx.strokeStyle = 'rgba(255, 255, 255, 0.06)';
      ctx.lineWidth = 1;
      ctx.beginPath();
      ctx.arc(cx, cy, radius - 8, 0, 2 * Math.PI);
      ctx.stroke();

      ctx.save();
      ctx.shadowColor = activeColor;
      ctx.shadowBlur = 10;
      ctx.strokeStyle = activeColor;
      ctx.lineWidth = 5;
      ctx.lineCap = 'round';
      ctx.beginPath();
      ctx.arc(cx, cy, radius, startAngle, currentArc);
      ctx.stroke();
      ctx.restore();

      const numTicks = 12;
      for (let i = 0; i <= numTicks; i++) {
        const tickAngle = startAngle + (i / numTicks) * totalArc;
        const x1 = cx + (radius - 12) * Math.cos(tickAngle);
        const y1 = cy + (radius - 12) * Math.sin(tickAngle);
        const x2 = cx + (radius - 15) * Math.cos(tickAngle);
        const y2 = cy + (radius - 15) * Math.sin(tickAngle);

        ctx.strokeStyle = (startAngle + (i / numTicks) * totalArc) <= currentArc ? activeColor : 'rgba(138, 155, 176, 0.3)';
        ctx.lineWidth = 1;
        ctx.beginPath();
        ctx.moveTo(x1, y1);
        ctx.lineTo(x2, y2);
        ctx.stroke();
      }

      ctx.textAlign = 'center';
      ctx.textBaseline = 'middle';
      ctx.font = 'bold 22px "Segoe UI", Roboto, sans-serif';
      ctx.fillStyle = activeColor;
      ctx.shadowColor = activeColor;
      ctx.shadowBlur = 8;
      ctx.fillText(`${val}%`, cx, cy);
      ctx.shadowBlur = 0;
    }

    // ELECTRIFIED BACKGROUND CANVAS & SUBTLE SCI-FI FLARE ENGINE
    const bgCanvas = document.getElementById('bg-canvas');
    const bgCtx = bgCanvas.getContext('2d');
    const GRID_SIZE = 45;
    const flares = [];
    const MAX_FLARES = 2;
    const activeLines = { h: new Set(), v: new Set() };
    const impacts = [];
    let spawnCooldown = 0;

    let currentSystemState = 'ok';
    let currentGridRgb = [0, 240, 255], targetGridRgb = [0, 240, 255];
    let currentGridAlpha = 0.08, targetGridAlpha = 0.08;

    function lerp(start, end, amt) { return start + (end - start) * amt; }

    function resizeBgCanvas() { bgCanvas.width = window.innerWidth; bgCanvas.height = window.innerHeight; }
    window.addEventListener('resize', resizeBgCanvas);
    resizeBgCanvas();

    function updateElectrifiedTheme(state) {
      currentSystemState = state;
      document.body.classList.remove('is-warn', 'is-crit');
      if (state === 'crit') {
        document.body.classList.add('is-crit');
        targetGridRgb = [255, 0, 85]; targetGridAlpha = 0.14;
      } else if (state === 'warn') {
        document.body.classList.add('is-warn');
        targetGridRgb = [255, 170, 0]; targetGridAlpha = 0.11;
      } else {
        targetGridRgb = [0, 240, 255]; targetGridAlpha = 0.08;
      }
    }

    function createFlare() {
      if (flares.length >= MAX_FLARES) return;

      const isHorizontal = Math.random() > 0.5;
      const numLines = isHorizontal
        ? Math.floor(bgCanvas.height / GRID_SIZE)
        : Math.floor(bgCanvas.width / GRID_SIZE);

      if (numLines <= 0) return;

      const lineType = isHorizontal ? 'h' : 'v';
      const availableIndices = [];
      for (let i = 0; i <= numLines; i++) {
        const linePos = i * GRID_SIZE;
        if (!activeLines[lineType].has(linePos)) {
          availableIndices.push(linePos);
        }
      }

      if (availableIndices.length === 0) return;

      const linePos = availableIndices[Math.floor(Math.random() * availableIndices.length)];
      activeLines[lineType].add(linePos);

      const speedVar = Math.random() * 6 + (currentSystemState === 'crit' ? 8 : 5.5);
      const dir = Math.random() > 0.5 ? 1 : -1;
      const tailLen = Math.random() * 25 + 40;
      const maxAlpha = Math.random() * 0.25 + 0.20;

      let x, y, vx, vy;
      if (isHorizontal) {
        y = linePos;
        x = dir > 0 ? -tailLen : bgCanvas.width + tailLen;
        vx = dir * speedVar;
        vy = 0;
      } else {
        x = linePos;
        y = dir > 0 ? -tailLen : bgCanvas.height + tailLen;
        vx = 0;
        vy = dir * speedVar;
      }

      flares.push({
        id: Math.random().toString(36).substring(2, 9),
        isHorizontal,
        linePos,
        x,
        y,
        oldX: x,
        oldY: y,
        vx,
        vy,
        length: tailLen,
        maxAlpha
      });
    }

    function triggerImpact(x, y, count) {
      const isSuper = count >= 3;
      const particleCount = isSuper ? 12 : 6;
      const maxR = isSuper ? 28 : 16;
      const pList = [];

      for (let i = 0; i < particleCount; i++) {
        const angle = Math.random() * Math.PI * 2;
        const spd = Math.random() * 3 + 1.5;
        pList.push({
          x: x,
          y: y,
          vx: Math.cos(angle) * spd,
          vy: Math.sin(angle) * spd,
          size: Math.random() * 1.5 + 0.8,
          life: 1.0,
          decay: Math.random() * 0.05 + 0.03
        });
      }

      impacts.push({
        x,
        y,
        radius: 2,
        maxRadius: maxR,
        isSuper,
        alpha: 0.6,
        particles: pList
      });
    }

    function animateElectrifiedGrid() {
      bgCtx.clearRect(0, 0, bgCanvas.width, bgCanvas.height);
      currentGridRgb[0] = lerp(currentGridRgb[0], targetGridRgb[0], 0.04);
      currentGridRgb[1] = lerp(currentGridRgb[1], targetGridRgb[1], 0.04);
      currentGridRgb[2] = lerp(currentGridRgb[2], targetGridRgb[2], 0.04);
      currentGridAlpha = lerp(currentGridAlpha, targetGridAlpha, 0.04);

      let pulseAlpha = currentGridAlpha;
      if (currentSystemState === 'crit') pulseAlpha += Math.sin(Date.now() / 320) * 0.04;

      const r = Math.round(currentGridRgb[0]);
      const g = Math.round(currentGridRgb[1]);
      const b = Math.round(currentGridRgb[2]);

      bgCtx.strokeStyle = `rgba(${r},${g}, ${b},${Math.max(0.02, pulseAlpha).toFixed(3)})`;
      bgCtx.lineWidth = 1;

      for (let x = 0; x <= bgCanvas.width; x += GRID_SIZE) { bgCtx.beginPath(); bgCtx.moveTo(x, 0); bgCtx.lineTo(x, bgCanvas.height); bgCtx.stroke(); }
      for (let y = 0; y <= bgCanvas.height; y += GRID_SIZE) { bgCtx.beginPath(); bgCtx.moveTo(0, y); bgCtx.lineTo(bgCanvas.width, y); bgCtx.stroke(); }

      spawnCooldown--;
      if (flares.length < MAX_FLARES && spawnCooldown <= 0) {
        createFlare();
        spawnCooldown = Math.floor(Math.random() * 90 + 60);
      }

      const intersections = {};

      for (let i = flares.length - 1; i >= 0; i--) {
        const f = flares[i];
        f.oldX = f.x;
        f.oldY = f.y;
        f.x += f.vx;
        f.y += f.vy;

        const outRight = f.vx > 0 && f.x - f.length > bgCanvas.width;
        const outLeft = f.vx < 0 && f.x + f.length < 0;
        const outDown = f.vy > 0 && f.y - f.length > bgCanvas.height;
        const outUp = f.vy < 0 && f.y + f.length < 0;

        if (outRight || outLeft || outDown || outUp) {
          activeLines[f.isHorizontal ? 'h' : 'v'].delete(f.linePos);
          flares.splice(i, 1);
          continue;
        }

        if (f.isHorizontal) {
          const y = f.linePos;
          const minX = Math.min(f.oldX, f.x);
          const maxX = Math.max(f.oldX, f.x);
          const startCol = Math.floor(minX / GRID_SIZE);
          const endCol = Math.floor(maxX / GRID_SIZE);
          for (let col = startCol; col <= endCol; col++) {
            const x = col * GRID_SIZE;
            if (x >= minX && x <= maxX && x >= 0 && x <= bgCanvas.width) {
              const ptKey = `${x}_${y}`;
              if (!intersections[ptKey]) intersections[ptKey] = [];
              intersections[ptKey].push(f);
            }
          }
        } else {
          const x = f.linePos;
          const minY = Math.min(f.oldY, f.y);
          const maxY = Math.max(f.oldY, f.y);
          const startRow = Math.floor(minY / GRID_SIZE);
          const endRow = Math.floor(maxY / GRID_SIZE);
          for (let row = startRow; row <= endRow; row++) {
            const y = row * GRID_SIZE;
            if (y >= minY && y <= maxY && y >= 0 && y <= bgCanvas.height) {
              const ptKey = `${x}_${y}`;
              if (!intersections[ptKey]) intersections[ptKey] = [];
              intersections[ptKey].push(f);
            }
          }
        }
      }

      for (const [ptKey, hitFlares] of Object.entries(intersections)) {
        if (hitFlares.length >= 2) {
          const [ix, iy] = ptKey.split('_').map(Number);
          triggerImpact(ix, iy, hitFlares.length);
        }
      }

      bgCtx.save();
      for (let i = 0; i < flares.length; i++) {
        const f = flares[i];
        const tailX = f.x - (f.vx ? Math.sign(f.vx) * f.length : 0);
        const tailY = f.y - (f.vy ? Math.sign(f.vy) * f.length : 0);

        const grad = bgCtx.createLinearGradient(tailX, tailY, f.x, f.y);
        grad.addColorStop(0, `rgba(${r}, ${g},${b}, 0)`);
        grad.addColorStop(0.7, `rgba(${r},${g}, ${b},${(f.maxAlpha * 0.5).toFixed(2)})`);
        grad.addColorStop(1, `rgba(220, 245, 255, ${f.maxAlpha.toFixed(2)})`);

        bgCtx.strokeStyle = grad;
        bgCtx.lineWidth = 1.5;
        bgCtx.shadowColor = `rgb(${r}, ${g},${b})`;
        bgCtx.shadowBlur = 6;

        bgCtx.beginPath();
        bgCtx.moveTo(tailX, tailY);
        bgCtx.lineTo(f.x, f.y);
        bgCtx.stroke();

        bgCtx.fillStyle = `rgba(255, 255, 255, ${(f.maxAlpha * 0.8).toFixed(2)})`;
        bgCtx.beginPath();
        bgCtx.arc(f.x, f.y, 1.5, 0, Math.PI * 2);
        bgCtx.fill();
      }
      bgCtx.restore();

      bgCtx.save();
      for (let i = impacts.length - 1; i >= 0; i--) {
        const imp = impacts[i];
        imp.radius += imp.isSuper ? 2.2 : 1.4;
        imp.alpha -= imp.isSuper ? 0.03 : 0.05;

        if (imp.alpha <= 0 || imp.radius >= imp.maxRadius) {
          impacts.splice(i, 1);
          continue;
        }

        bgCtx.strokeStyle = `rgba(${r},${g}, ${b},${imp.alpha.toFixed(2)})`;
        bgCtx.lineWidth = 1.2;
        bgCtx.shadowColor = `rgb(${r}, ${g},${b})`;
        bgCtx.shadowBlur = 6;

        bgCtx.beginPath();
        bgCtx.arc(imp.x, imp.y, imp.radius, 0, Math.PI * 2);
        bgCtx.stroke();

        for (let j = imp.particles.length - 1; j >= 0; j--) {
          const p = imp.particles[j];
          p.x += p.vx;
          p.y += p.vy;
          p.life -= p.decay;

          if (p.life <= 0) {
            imp.particles.splice(j, 1);
            continue;
          }

          bgCtx.fillStyle = `rgba(${r},${g}, ${b},${(p.life * imp.alpha).toFixed(2)})`;
          bgCtx.beginPath();
          bgCtx.arc(p.x, p.y, p.size, 0, Math.PI * 2);
          bgCtx.fill();
        }
      }
      bgCtx.restore();

      requestAnimationFrame(animateElectrifiedGrid);
    }
    animateElectrifiedGrid();

    const tv24hSetting = <?php echo $tv_24h; ?>;
    function getFormattedTime(date = new Date(), includeSeconds = true) {
      let hours = date.getHours();
      const minutes = String(date.getMinutes()).padStart(2, '0');
      const seconds = String(date.getSeconds()).padStart(2, '0');
      const secStr = includeSeconds ? `:${seconds}` : '';
      if (tv24hSetting === 1) return `${String(hours).padStart(2, '0')}:${minutes}${secStr}`;
      if (tv24hSetting === 2) {
        const ampm = hours >= 12 ? 'PM' : 'AM';
        hours = hours % 12 || 12;
        return `${hours}:${minutes}${secStr}${ampm}`;
      }
      hours = hours % 12 || 12;
      return `${hours}:${minutes}${secStr}`;
    }
    function updateClock() {
      const clockEl = document.getElementById('clock');
      if (clockEl) clockEl.innerText = getFormattedTime(new Date(), true);
    }
    updateClock();
    setInterval(updateClock, 1000);

    let cursorTimer;
    function resetCursorTimer() {
      document.body.style.cursor = 'default';
      clearTimeout(cursorTimer);
      cursorTimer = setTimeout(() => { document.body.style.cursor = 'none'; }, 5000);
    }
    window.addEventListener('mousemove', resetCursorTimer);
    resetCursorTimer();

    const phoneticsMap = <?php echo json_encode($phonetics_map, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT); ?>;
    function sanitizePhonetics(phrase) {
      if (!phrase) return '';
      let text = phrase;
      text = text.replace(/\b(\d{1,3})\.(\d{1,3})\.(\d{1,3})\.(\d{1,3})\b/g, '$1 dot $2 dot $3 dot $4');
      for (const [key, val] of Object.entries(phoneticsMap)) {
        const pattern = /^\w+$/.test(key) ? new RegExp(`\\b${key}\\b`, 'gi') : new RegExp(key, 'gi');
        text = text.replace(pattern, val);
      }
      return text.replace(/([a-zA-Z0-9]+)\s*\/\s*([a-zA-Z0-9]+)/g, '$1 and $2').replace(/[*_#`"'\r\n]/g, ' ').replace(/\s+/g, ' ').trim();
    }

    function appendChatMessage(sender, text, isAi = false, stateType = '', timestamp = null) {
      const log = document.getElementById('chat-log');
      if (!log) return;
      if (log.children.length === 1 && log.children[0].innerText.includes('Initializing')) log.innerHTML = '';

      const msgDate = timestamp ? new Date(parseInt(timestamp) * 1000) : new Date();
      const timeStr = getFormattedTime(msgDate, true);

      const msgDiv = document.createElement('div');
      msgDiv.className = `chat-item ${isAi ? 'ai' : ''} ${stateType}`;
      msgDiv.innerHTML = `<div class="chat-meta"><span>${sender}</span><span>${timeStr}</span></div><div class="chat-text">${text}</div>`;

      log.insertBefore(msgDiv, log.firstChild);
      log.scrollTop = 0;
      while (log.children.length > 20) log.removeChild(log.lastChild);
    }

    window.speechQueue = [];
    window.isSpeaking = false;

    function enqueueSpeech(displayPhrase, speechPhrase = null, isAi = false, stateType = '', sender = '[NCC COMMAND]', timestamp = null) {
      const textToSpeak = sanitizePhonetics(speechPhrase || displayPhrase);
      appendChatMessage(sender, displayPhrase, isAi, stateType, timestamp);
      if (!textToSpeak) return;
      window.speechQueue.push(textToSpeak);
      processSpeechQueue();
    }

    function processSpeechQueue() {
      if (window.isSpeaking || window.speechQueue.length === 0 || !('speechSynthesis' in window)) return;
      window.isSpeaking = true;
      const phrase = window.speechQueue.shift();

      try {
        window.speechSynthesis.cancel();
        const utterance = new SpeechSynthesisUtterance(phrase);
        utterance.rate = 0.95; utterance.pitch = 1.0;
        const voices = window.speechSynthesis.getVoices();
        if (voices.length > 0) {
          const usVoice = voices.find(v => v.lang && v.lang.includes('en'));
          if (usVoice) utterance.voice = usVoice;
        }
        utterance.onend = utterance.onerror = () => { window.isSpeaking = false; setTimeout(processSpeechQueue, 250); };
        window.speechSynthesis.speak(utterance);
      } catch(e) { window.isSpeaking = false; setTimeout(processSpeechQueue, 250); }
    }

    async function syncServerNotifications(isSilentInit = false) {
      try {
        const res = await fetch(`?getnotifications=1&since=${lastNotificationId}&client_id=${nccClientId}`).then(r => r.json());
        if (res && res.success && Array.isArray(res.notifications)) {
          res.notifications.forEach(n => {
            lastNotificationId = Math.max(lastNotificationId, parseInt(n.id));
            const isAi = parseInt(n.is_ai) === 1;

            if (isSilentInit) {
              appendChatMessage(n.sender, n.display_text, isAi, n.state_class, n.timestamp);
            } else {
              enqueueSpeech(n.display_text, n.speech_text, isAi, n.state_class, n.sender, n.timestamp);

              if (n.state_class === 'crit') {
                playTacticalSound(currentOverallSla < 75 ? 'klaxon' : 'alert');
              } else if (n.state_class === 'ok') {
                playTacticalSound('recovery');
              }
            }
          });
        }
      } catch (e) {}
    }

    const SEGMENT_COUNT = 48;
    function renderHost24hBarHtml(hostName) {
      const hostSegments = (serverHostHistoryMap[hostName] && Array.isArray(serverHostHistoryMap[hostName]))
        ? serverHostHistoryMap[hostName]
        : new Array(SEGMENT_COUNT).fill('seg-ok');

      const segmentsHtml = hostSegments.map((cls, idx) => {
        const minsAgo = ((SEGMENT_COUNT - 1) - idx) * 30;
        const timeLabel = minsAgo === 0 ? 'Current 30m' : `${(minsAgo / 60).toFixed(1)}h ago`;
        return `<div class="history-bar-segment ${cls}" title="${timeLabel}: ${cls === 'seg-ok' ? 'OK' : (cls === 'seg-ack' ? 'PROBLEMS ACKNOWLEDGED' : 'PROBLEM DETECTED')}"></div>`;
      }).join('');

      return `<div class="history-bar-container">${segmentsHtml}</div>`;
    }

    const ctx = document.getElementById('slaChart').getContext('2d');
    const slaChart = new Chart(ctx, {
      type: 'line',
      data: { labels: [], datasets: [{ label: 'Health %', data: [], borderColor: '#00f0ff', backgroundColor: 'rgba(0, 240, 255, 0.12)', borderWidth: 2, fill: true, tension: 0.2, pointRadius: 2, pointHoverRadius: 4 }] },
      options: { responsive: true, maintainAspectRatio: false, plugins: { legend: { display: false } }, scales: { y: { min: 0, max: 100, ticks: { color: '#8a9bb0', font: { size: 9 }, callback: v => Math.round(v) + '%' } }, x: { grid: { display: false }, ticks: { color: '#8a9bb0', font: { size: 9 }, maxTicksLimit: 7 } } } }
    });

    let cachedMappedHosts = [];
    let currentHostPage = 0;
    let isPaging = false;
    let activeModalHostName = null;

    function calculateDynamicPageSize() {
      const wrapper = document.getElementById('node-grid-wrapper');
      if (!wrapper) return 6;
      const rect = wrapper.getBoundingClientRect();
      const cols = Math.max(1, Math.floor((rect.width + 10) / 290));
      const rows = Math.max(1, Math.floor((rect.height + 10) / 118));
      return Math.max(1, cols * rows);
    }

    function renderPagedHostMatrix(forceImmediate = false) {
      const grid = document.getElementById('node-grid');
      const indicator = document.getElementById('page-indicator');
      if (!grid || !indicator || cachedMappedHosts.length === 0) return;

      const pageSize = calculateDynamicPageSize();
      const totalPages = Math.ceil(cachedMappedHosts.length / pageSize);
      if (currentHostPage >= totalPages) currentHostPage = 0;
      indicator.innerText = `PAGE ${currentHostPage + 1}/${totalPages}`;

      const pageHosts = cachedMappedHosts.slice(currentHostPage * pageSize, (currentHostPage + 1) * pageSize);

      const renderCards = () => {
        grid.innerHTML = pageHosts.map(h => {
          const svcText = h.svcs.length === 0 ? 'MONITORING UPTIME' : `${h.svcs.length} SERVICE${h.svcs.length === 1 ? '' : 'S'} MONITORED`;
          return `
            <div class="node-card ${h.compositeState}" onclick="openHostModal('${h.name}')">
              <div class="node-header">
                <div class="node-name">${h.alias || h.name}</div>
                <span class="node-status-badge">${h.statusText}</span>
              </div>
              <div class="node-card-bottom">
                ${renderHost24hBarHtml(h.name)}
                <div class="node-card-meta-row"><span>${svcText}</span><span>${h.address || 'LOCAL'}</span></div>
              </div>
            </div>`;
        }).join('');
      };

      if (forceImmediate || totalPages === 1) {
        grid.classList.remove('sliding-out');
        renderCards();
      } else {
        if (isPaging) return;
        isPaging = true;
        grid.classList.add('sliding-out');
        setTimeout(() => {
          renderCards();
          void grid.offsetWidth;
          grid.classList.remove('sliding-out');
          setTimeout(() => { isPaging = false; }, 300);
        }, 300);
      }
    }

    // MINORITY REPORT HOST TELEMETRY MODAL CONTROLLER & LIVE REAL-TIME RENDERER
    function renderModalTelemetryContent(hostName) {
      const host = cachedMappedHosts.find(h => h.name === hostName);
      if (!host) return;

      document.getElementById('modal-host-alias').innerText = host.alias || host.name;
      document.getElementById('modal-host-sub').innerText = `${host.name} | ${host.address || 'LOCAL'}`;

      const badge = document.getElementById('modal-node-status-badge');
      badge.className = '';
      badge.innerText = host.statusText;

      const isHostDown = host.state !== 0;

      if (host.compositeState === 'ok') {
        badge.style.background = 'rgba(0, 255, 136, 0.18)';
        badge.style.color = 'var(--green)';
        badge.style.border = '1px solid var(--green)';
      } else if (host.compositeState === 'crit') {
        badge.style.background = 'rgba(255, 0, 85, 0.25)';
        badge.style.color = 'var(--crit)';
        badge.style.border = '1px solid var(--crit)';
      } else if (host.compositeState === 'warn') {
        badge.style.background = 'rgba(255, 170, 0, 0.25)';
        badge.style.color = 'var(--warn)';
        badge.style.border = '1px solid var(--warn)';
      } else {
        badge.style.background = 'rgba(0, 240, 255, 0.2)';
        badge.style.color = 'var(--static-cyan)';
        badge.style.border = '1px solid var(--static-cyan)';
      }

      document.getElementById('modal-24h-bar-container').innerHTML = renderHost24hBarHtml(host.name);

      const svcs = host.svcs || [];
      document.getElementById('modal-svc-count').innerText = svcs.length;

      const svcListContainer = document.getElementById('modal-svc-list');
      const preservedScrollTop = svcListContainer ? svcListContainer.scrollTop : 0;

      let html = '';
      if (isHostDown) {
        html += `<div style="background:rgba(255,0,85,0.15); border:1px solid var(--crit); color:#ff88a5; padding:8px 12px; border-radius:4px; font-size:0.72rem; font-weight:bold; letter-spacing:1px; margin-bottom:8px; display:flex; align-items:center; gap:8px;">
                  <span>⚠️ HOST IS OFFLINE</span>
                  <span style="font-weight:normal; opacity:0.85;">— Service check execution suspended until host recovers.</span>
                </div>`;
      }

      if (svcs.length === 0) {
        html += `<div style="text-align:center; color:var(--green); padding:20px; font-size:0.8rem;">✓ UPTIME MONITORING ACTIVE (NO SPECIFIC SERVICE CHECKS)</div>`;
      } else {
        html += svcs.map(s => {
          let sClass = 'ok', sBadge = '● OK';
          if (isHostDown) {
            sClass = 'host-offline'; sBadge = '⚠ HOST OFFLINE';
          } else if (parseInt(s.acknowledged) === 1) {
            sClass = 'ack'; sBadge = '✔ ACKNOWLEDGED';
          } else if (s.state === 2) {
            sClass = 'crit'; sBadge = '✖ CRITICAL';
          } else if (s.state === 1) {
            sClass = 'warn'; sBadge = '▲ WARNING';
          } else if (s.state === 3) {
            sClass = 'unk'; sBadge = '? UNKNOWN';
          }

          const pluginOut = isHostDown
            ? `Check suspended (Last recorded output: ${s.plugin_output || 'N/A'})`
            : (s.plugin_output || 'No check output returned.');

          const memoLine = (parseInt(s.acknowledged) === 1)
            ? `<div class="incident-memo" style="margin-top:6px;">💬 "${s.ackMemo || 'Acknowledged by operator'}" &ndash; ${s.ackAuthor || 'sysadmin'}</div>`
            : '';

          return `
            <div class="modal-svc-card ${sClass}">
              <div class="modal-svc-top">
                <span class="modal-svc-name">${s.description}</span>
                <span class="node-status-badge">${sBadge}</span>
              </div>
              <div class="modal-svc-msg">${pluginOut}</div>
              ${memoLine}
            </div>`;
        }).join('');
      }

      svcListContainer.innerHTML = html;
      svcListContainer.scrollTop = preservedScrollTop;
    }

    function openHostModal(hostName) {
      playTacticalSound('click');
      activeModalHostName = hostName;
      renderModalTelemetryContent(hostName);
      document.getElementById('host-modal-overlay').classList.add('active');
    }

    function closeHostModal() {
      activeModalHostName = null;
      document.getElementById('host-modal-overlay').classList.remove('active');
    }

    window.addEventListener('keydown', (e) => {
      if (e.key === 'Escape') closeHostModal();
    });

    // Manual Paging Helpers
    function changeHostPage(delta) {
      if (cachedMappedHosts.length === 0 || isPaging) return;
      const pageSize = calculateDynamicPageSize();
      const totalPages = Math.ceil(cachedMappedHosts.length / pageSize);
      if (totalPages <= 1) return;

      currentHostPage = (currentHostPage + delta + totalPages) % totalPages;
      renderPagedHostMatrix(false);
      resetAutoPageTimer();
    }

    let autoPageInterval;
    function resetAutoPageTimer() {
      clearInterval(autoPageInterval);
      autoPageInterval = setInterval(() => {
        if (cachedMappedHosts.length === 0) return;
        const pageSize = calculateDynamicPageSize();
        const totalPages = Math.ceil(cachedMappedHosts.length / pageSize);
        if (totalPages > 1) {
          currentHostPage = (currentHostPage + 1) % totalPages;
          renderPagedHostMatrix(false);
        }
      }, 8000);
    }
    resetAutoPageTimer();

    // MOUSE WHEEL & SWIPE PAGINATOR FOR MONITORED HOST NODES
    const wrapperEl = document.getElementById('node-grid-wrapper');
    if (wrapperEl) {
      let wheelThrottle = false;
      wrapperEl.addEventListener('wheel', (e) => {
        e.preventDefault();
        if (wheelThrottle) return;
        wheelThrottle = true;
        changeHostPage(e.deltaY > 0 ? 1 : -1);
        setTimeout(() => { wheelThrottle = false; }, 350);
      }, { passive: false });

      let dragStartX = 0;
      let dragStartY = 0;
      wrapperEl.addEventListener('pointerdown', (e) => {
        dragStartX = e.clientX;
        dragStartY = e.clientY;
      });

      wrapperEl.addEventListener('pointerup', (e) => {
        const diffX = e.clientX - dragStartX;
        const diffY = e.clientY - dragStartY;
        if (Math.abs(diffX) > 40 && Math.abs(diffX) > Math.abs(diffY)) {
          changeHostPage(diffX < 0 ? 1 : -1);
        }
      });
    }

    // TOUCH / CLICK-AND-DRAG SCROLL HELPER
    function makeDragScrollable(elem) {
      if (!elem) return;
      let isDown = false;
      let isDragging = false;
      let startY = 0;
      let scrollTop = 0;

      elem.addEventListener('pointerdown', (e) => {
        isDown = true;
        isDragging = false;
        startY = e.clientY;
        scrollTop = elem.scrollTop;
      });

      elem.addEventListener('pointermove', (e) => {
        if (!isDown) return;
        const diffY = e.clientY - startY;
        if (Math.abs(diffY) > 5) {
          if (!isDragging) {
            isDragging = true;
            try { elem.setPointerCapture(e.pointerId); } catch(err) {}
          }
          elem.scrollTop = scrollTop - diffY;
        }
      });

      const endDrag = (e) => {
        if (!isDown) return;
        if (isDragging) {
          try { elem.releasePointerCapture(e.pointerId); } catch(err) {}
        }
        isDown = false;
        isDragging = false;
      };

      elem.addEventListener('pointerup', endDrag);
      elem.addEventListener('pointercancel', endDrag);
    }

    makeDragScrollable(document.getElementById('chat-log'));
    makeDragScrollable(document.getElementById('incident-list'));
    makeDragScrollable(document.getElementById('modal-svc-list'));

    window.addEventListener('resize', () => renderPagedHostMatrix(true));

    function formatElapsed(epochSec) {
      if (!epochSec || epochSec <= 0) return 'JUST NOW';
      const diff = Math.floor((Date.now() / 1000) - epochSec);
      if (diff < 60) return `${diff}s AGO`;
      if (diff < 3600) return `${Math.floor(diff/60)}m ${diff%60}s AGO`;
      if (diff < 86400) return `${Math.floor(diff/3600)}h ${Math.floor((diff%3600)/60)}m AGO`;
      return `${Math.floor(diff/86400)}d ${Math.floor((diff%86400)/3600)}h AGO`;
    }

    async function fetchNemsData() {
      try {
        const controller = new AbortController();
        const timeoutId = setTimeout(() => controller.abort(), 8000);

        const [hostsRes, svcsRes, commentsRes, loadRes] = await Promise.all([
          fetch('/api/hosts?Columns=name,alias,state,address,plugin_output,last_state_change,acknowledged', { signal: controller.signal }).then(r => r.json()),
          fetch('/api/services?Columns=host_name,description,state,plugin_output,perf_data,last_state_change,acknowledged,check_command', { signal: controller.signal }).then(r => r.json()),
          fetch('/api/comments?Columns=host_name,service_description,author,comment,entry_type', { signal: controller.signal }).then(r => r.json()).catch(() => ({ success: false })),
          fetch('?getload=1', { signal: controller.signal }).then(r => r.json()).catch(() => ({ load: [0,0,0], cores: 1, updating: 0 }))
        ]);

        clearTimeout(timeoutId);

        if (!hostsRes.success || !svcsRes.success) throw new Error("API Failure");

        const isUpdatingNow = !!(loadRes && loadRes.updating === 1);
        if (wasNemsUpdating !== null) {
          if (isUpdatingNow && !wasNemsUpdating) {
            playTacticalSound('alert');
            enqueueSpeech("NEMS Update has begun.", null, false, 'warn', '[SYSTEM ALERT]');
          } else if (!isUpdatingNow && wasNemsUpdating) {
            playTacticalSound('recovery');
            enqueueSpeech("NEMS Update has completed.", null, false, 'ok', '[SYSTEM ALERT]');
          }
        }
        wasNemsUpdating = isUpdatingNow;
        isNemsUpdating = isUpdatingNow;

        if (wasConnectionLost) {
          playTacticalSound('recovery');
          enqueueSpeech("Connection to NEMS server restored.", null, false, 'ok', '[SYSTEM ALERT]');
          wasConnectionLost = false;
        }

        consecutiveFailures = 0;
        document.getElementById('connection-lost-overlay').classList.remove('active');
        document.getElementById('lost-update-badge').style.display = 'none';

        const hosts = hostsRes.content || [];
        const services = svcsRes.content || [];
        const comments = commentsRes.content || [];

        const hostAliasMap = {};
        hosts.forEach(h => { hostAliasMap[h.name] = h.alias || h.name; });

        const commentMap = {};
        comments.forEach(cm => {
          const cHost = cm.host_name || '';
          const cSvc = cm.service_description || '';
          const cKey = !cSvc ? "HOST_" + cHost : "SVC_" + cHost + "_" + cSvc;
          commentMap[cKey] = { author: cm.author || 'Operator', memo: cm.comment || '' };
        });

        cachedMappedHosts = hosts.map(h => {
          const hostSvcs = services.filter(s => s.host_name === h.name).map(s => {
            const cm = commentMap["SVC_" + s.host_name + "_" + s.description] || { author: 'Operator', memo: '' };
            return { ...s, ackAuthor: cm.author, ackMemo: cm.memo };
          });

          let compositeState = 'ok', statusText = '● ONLINE';

          if (h.state !== 0) {
            if (parseInt(h.acknowledged) === 1) {
              compositeState = 'ack'; statusText = '✔ ACKNOWLEDGED';
            } else {
              compositeState = 'crit'; statusText = '✖ HOST DOWN';
            }
          } else if (hostSvcs.some(s => s.state === 2)) {
            const critSvcs = hostSvcs.filter(s => s.state === 2);
            if (critSvcs.every(s => parseInt(s.acknowledged) === 1)) {
              compositeState = 'ack'; statusText = '✔ ACKNOWLEDGED';
            } else {
              compositeState = 'crit'; statusText = '⚠ CRITICAL SERVICE';
            }
          } else if (hostSvcs.some(s => s.state === 1)) {
            const warnSvcs = hostSvcs.filter(s => s.state === 1);
            if (warnSvcs.every(s => parseInt(s.acknowledged) === 1)) {
              compositeState = 'ack'; statusText = '✔ ACKNOWLEDGED';
            } else {
              compositeState = 'warn'; statusText = '▲ WARNING SERVICE';
            }
          }
          return { ...h, compositeState, statusText, svcs: hostSvcs };
        });

        const hUp = hosts.filter(h => h.state === 0).length;
        const hDown = hosts.filter(h => h.state !== 0).length;
        const sOk = services.filter(s => s.state === 0).length;
        const sWarn = services.filter(s => s.state === 1).length;
        const sCrit = services.filter(s => s.state === 2).length;
        const sUnknown = services.filter(s => s.state === 3).length;

        document.getElementById('h-up').innerText = hUp; document.getElementById('h-down').innerText = hDown;
        document.getElementById('s-ok').innerText = sOk; document.getElementById('s-warn').innerText = sWarn;
        document.getElementById('s-crit').innerText = sCrit; document.getElementById('s-unknown').innerText = sUnknown;

        const totalObj = hosts.length + services.length;
        const overallSla = totalObj > 0 ? Math.round(((hUp + sOk) / totalObj) * 100) : 100;
        currentOverallSla = overallSla;

        if (overallSla < 75) updateElectrifiedTheme('crit');
        else if (overallSla < 90) updateElectrifiedTheme('warn');
        else updateElectrifiedTheme('ok');

        try {
          const serverHist = await fetch('?gethistory=1').then(r => r.json()).catch(() => null);
          if (serverHist && serverHist.success) {
            if (serverHist.host_history) serverHostHistoryMap = serverHist.host_history;

            const staleBadge = document.getElementById('daemon-stale-badge');
            const isStaleNow = !!serverHist.daemon_stale;

            if (staleBadge) {
              staleBadge.style.display = isStaleNow ? 'inline-block' : 'none';
            }

            if (!isFirstNotificationSync) {
              if (isStaleNow && !wasDaemonStale) {
                playTacticalSound('alert');
                enqueueSpeech("Warning: Central Command background service is offline. Showing cached telemetry.", null, false, 'warn', '[SYSTEM ALERT]');
              } else if (!isStaleNow && wasDaemonStale) {
                playTacticalSound('recovery');
                enqueueSpeech("Central Command background service restored.", null, false, 'ok', '[SYSTEM ALERT]');
              }
            }
            wasDaemonStale = isStaleNow;

            renderSciFiGauge('gauge-avg', serverHist.avg_health !== undefined ? serverHist.avg_health : 100);

            if (serverHist.sla_history && serverHist.sla_history.length > 0) {
              const activeColor = getHealthThresholdColor(overallSla);

              let fillBg = 'rgba(0, 240, 255, 0.12)';
              if (overallSla < 75) fillBg = 'rgba(255, 0, 85, 0.15)';
              else if (overallSla < 90) fillBg = 'rgba(255, 170, 0, 0.15)';

              slaChart.data.labels = serverHist.sla_history.map(pt => getFormattedTime(new Date(pt.timestamp), false));
              slaChart.data.datasets[0].data = serverHist.sla_history.map(pt => pt.sla);
              slaChart.data.datasets[0].borderColor = activeColor;
              slaChart.data.datasets[0].backgroundColor = fillBg;
              slaChart.data.datasets[0].pointBackgroundColor = activeColor;
              slaChart.data.datasets[0].pointBorderColor = activeColor;
              slaChart.update('none');
            }
          }
        } catch (hErr) {}

        renderPagedHostMatrix(true);
        renderSciFiGauge('gauge-overall', overallSla);
        renderSciFiGauge('gauge-host', hosts.length > 0 ? Math.round((hUp / hosts.length) * 100) : 100);
        renderSciFiGauge('gauge-svc', services.length > 0 ? Math.round((sOk / services.length) * 100) : 100);

        if (activeModalHostName && document.getElementById('host-modal-overlay').classList.contains('active')) {
          renderModalTelemetryContent(activeModalHostName);
        }

        if (isFirstNotificationSync) {
          await syncServerNotifications(true);
          isFirstNotificationSync = false;

          const totalHosts = hosts.length;
          const unackDown = hosts.filter(h => h.state !== 0 && parseInt(h.acknowledged) === 0).length;
          const ackDown = hosts.filter(h => h.state !== 0 && parseInt(h.acknowledged) === 1).length;
          const unackSvcs = services.filter(s => s.state !== 0 && parseInt(s.acknowledged) === 0).length;
          const ackSvcs = services.filter(s => s.state !== 0 && parseInt(s.acknowledged) === 1).length;

          let report = `NEMS Central Command is online. Monitoring ${totalHosts} host node${totalHosts === 1 ? '' : 's'}.`;

          if (unackDown > 0 || unackSvcs > 0) {
            let details = [];
            if (unackDown > 0) details.push(`${unackDown} host${unackDown === 1 ? '' : 's'} offline`);
            if (unackSvcs > 0) details.push(`${unackSvcs} service issue${unackSvcs === 1 ? '' : 's'}`);
            report += ` Attention: ${details.join(' and ')} detected.`;
            if (ackDown > 0 || ackSvcs > 0) {
              const totalAck = ackDown + ackSvcs;
              report += ` (${totalAck} active issue${totalAck === 1 ? '' : 's'} acknowledged).`;
            }
          } else if (ackDown > 0 || ackSvcs > 0) {
            const totalAck = ackDown + ackSvcs;
            report += ` Notice: ${totalAck} active issue${totalAck === 1 ? '' : 's'} detected, but all have been acknowledged.`;
          } else {
            report += ` All monitored systems are operating normally.`;
          }

          const stateClass = unackDown > 0 ? 'crit' : (unackSvcs > 0 ? 'warn' : 'ok');
          enqueueSpeech(report, null, false, stateClass, '[SYSTEM INIT]');
        } else {
          await syncServerNotifications(false);
        }

        const load1 = parseFloat(loadRes.load[0] || 0);
        const load15 = parseFloat(loadRes.load[2] || 0);
        const cores = loadRes.cores || 1;

        const load1Pct = (load1 / cores) * 100;
        const load15Pct = (load15 / cores) * 100;

        const load1Color = load1Pct > 90 ? 'var(--crit)' : (load1Pct > 70 ? 'var(--warn)' : 'var(--static-cyan)');
        const load15Color = load15Pct > 90 ? 'var(--crit)' : (load15Pct > 70 ? 'var(--warn)' : 'var(--green)');

        let perfWidgetsHtml = `
          <div class="perf-widget">
            <div class="perf-title">🖥 NEMS Server CPU Load</div>
            <div class="dual-meter-row">
              <div class="meter-sub-box">
                <span style="color:${load1Color}; font-weight:bold;">Current: ${load1.toFixed(2)} (${load1Pct.toFixed(0)}%)</span>
                <div class="meter-bar-track"><div class="meter-bar-fill" style="width: ${Math.min(100, load1Pct)}%; background:${load1Color};"></div></div>
              </div>
              <div class="meter-sub-box">
                <span style="color:${load15Color}; font-weight:bold;">Average: ${load15.toFixed(2)} (${load15Pct.toFixed(0)}%)</span>
                <div class="meter-bar-track"><div class="meter-bar-fill" style="width: ${Math.min(100, load15Pct)}%; background:${load15Color};"></div></div>
              </div>
            </div>
          </div>`;

        const speedSvc = services.find(s => s.state !== 3 && s.check_command && s.check_command.startsWith('check_internet_speed'));
        if (speedSvc) {
          const pingMatch = speedSvc.plugin_output ? speedSvc.plugin_output.match(/Ping\s*=\s*([\d.]+)/i) : null;
          const dlMatch = speedSvc.plugin_output ? speedSvc.plugin_output.match(/Download\s*=\s*([\d.]+)/i) : null;
          const ulMatch = speedSvc.plugin_output ? speedSvc.plugin_output.match(/Upload\s*=\s*([\d.]+)/i) : null;

          const pingVal = pingMatch ? parseFloat(pingMatch[1]) : 0;
          const dlVal = dlMatch ? parseFloat(dlMatch[1]) : 0;
          const ulVal = ulMatch ? parseFloat(ulMatch[1]) : 0;

          perfWidgetsHtml += `
            <div class="perf-widget">
              <div class="perf-title">🚀 ${speedSvc.description.toUpperCase()} (${pingVal} ms Ping)</div>
              <div class="dual-meter-row">
                <div class="meter-sub-box">
                  <span style="color:var(--static-cyan); font-weight:bold;">↓ Down: ${dlVal} Mbps</span>
                  <div class="meter-bar-track"><div class="meter-bar-fill" style="width: ${Math.min(100, (dlVal / 300) * 100)}%; background:var(--static-cyan);"></div></div>
                </div>
                <div class="meter-sub-box">
                  <span style="color:var(--green); font-weight:bold;">↑ Up: ${ulVal} Mbps</span>
                  <div class="meter-bar-track"><div class="meter-bar-fill" style="width: ${Math.min(100, (ulVal / 300) * 100)}%; background:var(--green);"></div></div>
                </div>
              </div>
            </div>`;
        }

        const tempSvc = services.find(s => s.state !== 3 && s.check_command && (
          s.check_command.startsWith('check_temper_temp') ||
          s.check_command.startsWith('check_cpu_temp') ||
          (s.check_raspberry_temp && s.check_command.startsWith('check_raspberry_temp'))
        ));
        const humSvc = services.find(s => s.state !== 3 && s.check_command && s.check_command.startsWith('check_temper_hum'));

        if (tempSvc || humSvc) {
          let tempText = '';
          if (tempSvc && tempSvc.plugin_output) {
            const cMatch = tempSvc.plugin_output.match(/([\d.]+)\s*°?\s*C/i);
            const fMatch = tempSvc.plugin_output.match(/([\d.]+)\s*°?\s*F/i);
            const valC = cMatch ? parseFloat(cMatch[1]) : null;
            const valF = fMatch ? parseFloat(fMatch[1]) : null;

            if (valC !== null && valF !== null) {
              tempText = `${valC.toFixed(1)}°C / ${valF.toFixed(1)}°F`;
            } else if (valC !== null) {
              tempText = `${valC.toFixed(1)}°C`;
            } else if (valF !== null) {
              tempText = `${valF.toFixed(1)}°F`;
            } else {
              tempText = tempSvc.plugin_output.replace(/\([^)]*\)/g, '').replace(/TEMPERATURE\s*OK\s*-?/i, '').trim();
            }
          }

          let humText = '';
          if (humSvc && humSvc.plugin_output) {
            const hMatch = humSvc.plugin_output.match(/([\d.]+)\s*%/);
            if (hMatch) {
              humText = `${parseFloat(hMatch[1]).toFixed(1)}%`;
            } else {
              humText = humSvc.plugin_output.replace(/HUMIDITY\s*OK\s*-?/i, '').trim();
            }
          }

          let tempColor = 'var(--static-cyan)';
          if (tempSvc) {
            if (tempSvc.state === 2) tempColor = 'var(--crit)';
            else if (tempSvc.state === 1) tempColor = 'var(--warn)';
          }

          let humColor = 'var(--static-cyan)';
          if (humSvc) {
            if (humSvc.state === 2) humColor = 'var(--crit)';
            else if (humSvc.state === 1) humColor = 'var(--warn)';
          }

          perfWidgetsHtml += `
            <div class="perf-widget">
              <div class="perf-title">🌐 AMBIENT CLIMATE</div>
              <div class="dual-meter-row" style="gap: 8px; margin-top: 4px;">
                ${tempSvc ? `
                  <div class="meter-sub-box" style="background: rgba(0, 240, 255, 0.04); padding: 6px 10px; border-radius: 4px; border: 1px solid rgba(0, 240, 255, 0.15);">
                    <div style="font-size: 0.58rem; color: #8a9bb0; font-weight: bold; letter-spacing: 1px; margin-bottom: 2px;">🌡 TEMPERATURE</div>
                    <div style="font-size: 0.88rem; color: ${tempColor}; font-weight: bold;">${tempText}</div>
                  </div>` : ''}
                ${humSvc ? `
                  <div class="meter-sub-box" style="background: rgba(0, 240, 255, 0.04); padding: 6px 10px; border-radius: 4px; border: 1px solid rgba(0, 240, 255, 0.15);">
                    <div style="font-size: 0.58rem; color: #8a9bb0; font-weight: bold; letter-spacing: 1px; margin-bottom: 2px;">💧 HUMIDITY</div>
                    <div style="font-size: 0.88rem; color: ${humColor}; font-weight: bold;">${humText}</div>
                  </div>` : ''}
              </div>
            </div>`;
        }

        document.getElementById('perf-widgets').innerHTML = perfWidgetsHtml;

        const incidents = [
          ...hosts.filter(h => h.state !== 0).map(h => {
            const hAlias = h.alias || h.name;
            const displayHost = (h.alias && h.alias !== h.name) ? `${hAlias} <span style="font-size:0.65rem; opacity:0.75;">(${h.name})</span>` : h.name;
            const isAck = parseInt(h.acknowledged) === 1;
            const cm = commentMap["HOST_" + h.name] || { author: 'Operator', memo: '' };
            return {
              rawHostName: h.name,
              alias: displayHost,
              checkName: 'HOST DOWN',
              stateClass: isAck ? 'ack' : 'crit',
              isAck: isAck,
              ackAuthor: cm.author,
              ackMemo: cm.memo,
              msg: h.plugin_output,
              ts: h.last_state_change
            };
          }),
          ...services.filter(s => s.state !== 0).map(s => {
            const hAlias = hostAliasMap[s.host_name] || s.host_name;
            const displayHost = (hAlias && hAlias !== s.host_name) ? `${hAlias} <span style="font-size:0.65rem; opacity:0.75;">(${s.host_name})</span>` : s.host_name;
            const isAck = parseInt(s.acknowledged) === 1;
            const cm = commentMap["SVC_" + s.host_name + "_" + s.description] || { author: 'Operator', memo: '' };
            return {
              rawHostName: s.host_name,
              alias: displayHost,
              checkName: 'HOST DOWN',
              stateClass: isAck ? 'ack' : (s.state === 1 ? 'warn' : 'crit'),
              isAck: isAck,
              ackAuthor: cm.author,
              ackMemo: cm.memo,
              msg: s.plugin_output,
              ts: s.last_state_change
            };
          })
        ];

        document.getElementById('inc-count').innerText = incidents.length;
        const incList = document.getElementById('incident-list');
        incList.innerHTML = incidents.length === 0
          ? `<div style="text-align: center; color: var(--green); margin-top: 40px; font-size: 0.85rem;">✓ ALL SYSTEMS OPERATIONAL</div>`
          : incidents.map(i => {
              const timerBadge = i.isAck
                ? `<span class="incident-timer">✔ ACKNOWLEDGED</span>`
                : `<span class="incident-timer">${formatElapsed(i.ts)}</span>`;
              const memoLine = (i.isAck && i.ackMemo)
                ? `<div class="incident-memo">💬 "${i.ackMemo}" &ndash; ${i.ackAuthor}</div>`
                : '';
              return `<div class="incident-item ${i.stateClass}" onclick="openHostModal('${i.rawHostName}')"><div class="incident-top-line"><span class="incident-check">${i.checkName}</span>${timerBadge}</div><div class="incident-host">${i.alias}</div><div class="incident-msg">${i.msg}</div>${memoLine}</div>`;
            }).join('');

      } catch (e) {
        consecutiveFailures++;
        if (consecutiveFailures >= 2) {
          const overlay = document.getElementById('connection-lost-overlay');
          const badge = document.getElementById('lost-update-badge');

          if (badge) {
            badge.style.display = isNemsUpdating ? 'inline-block' : 'none';
          }
          overlay.classList.add('active');

          if (!wasConnectionLost) {
            playTacticalSound('klaxon');
            const alertText = isNemsUpdating
              ? "Warning: Lost connection to NEMS server. A NEMS update is currently in progress."
              : "Warning: Lost connection to NEMS server.";
            enqueueSpeech(alertText, null, false, 'crit', '[SYSTEM ALERT]');
            wasConnectionLost = true;
          }
        }
      }
    }

    fetchNemsData();
    setInterval(fetchNemsData, 5000);

    // DYNAMIC WALLPAPER SYNC (MD5 Hash Diff Engine)
    let lastWallpaperHash = <?php echo json_encode($initial_wallpaper_hash); ?>;

    function reloadWallpaper() {
      $.getJSON('?getwallpaper=1&_t=' + Date.now(), function(data) {
        if (!data || !data.hash) return;
        if (data.hash === lastWallpaperHash) return; // Unchanged

        lastWallpaperHash = data.hash;

        // Teardown any active Backstretch instance and graphics
        if (window.jQuery && $.fn.backstretch) {
          try { $('body').backstretch('destroy'); } catch (e) {}
        }
        $('.backstretch').remove();

        // Clear any inline background-image on body
        $('body').css('background-image', '');

        // Atomically replace the wallpaper container content
        // (Applies new styles and executes any scripts inside without flex layout disruption)
        $('#nems-wallpaper-container').html(data.html);
      });
    }

    // Check for user wallpaper changes every 30 seconds
    setInterval(reloadWallpaper, 30 * 1000);
  </script>

  <script src="/js/jquery.min.js"></script>
  <script src="/js/jquery.backstretch.min.js"></script>

  <!-- ISOLATED WALLPAPER CONTAINER (Zero-pixel flow prevents layout displacement) -->
  <div id="nems-wallpaper-container" style="display:none;">
    <?php echo $initial_wallpaper_html; ?>
  </div>
</body>
</html>
