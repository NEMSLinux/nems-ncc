# NEMS Central Command (NCC)

**NEMS Central Command** Enterprise Compliance & Reporting Engine

NEMS Central Command is the enterprise-grade, high-density real-time tactical dashboard and background telemetry engine for NEMS Linux. Designed for mission-critical monitoring environments, NCC provides an at-a-glance operational overview of network infrastructure health, historical uptime trends, and multi-display broadcast notifications.

---

## Key Features

### 🖥 Sci-Fi HUD & Visual Matrix

* **Dynamic SLA HUD Gauges:** Real-time radial dials tracking Overall Health, 24-Hour Average Health, Host Health, and Service Health.
* **Health-Threshold Theme Engine:** Visual theme, timeline chart background, and grid lighting dynamically shift based on infrastructure SLA thresholds:
  * **Cyan (`#00f0ff`):** Healthy Operations ($\ge 90\%$)
  * **Amber (`#ffaa00`):** Warning Threshold ($75\% - 89\%$)
  * **Critical Red (`#ff0055`):** Network Emergency ($< 75\%$)
* **High-Resolution 24-Hour History Strips:** Each host card features a 48-segment binary strip (30-minute blocks) providing an immediate historical timeline of host status.
* **Auto-Paginating Grid Matrix:** Responsive node layout automatically scales and pages across monitors and TV kiosks.

### ⚡ Autonomous Telemetry & Server Daemon

* **24/7 Background Daemon (`nems-ncc.service`):** Operates continuously via `systemd` to log metrics, track SLA trends, and log host state history—even when no browser windows are open.
* **Centralized SQLite Persistence:** Metrics and telemetry are saved to `/usr/local/share/nems/database/ncc_history.db`, ensuring statistics are synchronized across all devices, sessions, and reboots.
* **Edge-Triggered Heartbeat Monitoring:** The daemon writes an active heartbeat to SQLite on every loop. If the daemon stops or goes offline for >60 seconds, open dashboards visually display an animated `⚠️ DAEMON OFFLINE (STALE DATA)` badge and fire an edge-triggered voice/audio warning, followed by a recovery announcement once restored.
* **Concurrency & Lock Mitigation:** Configured with SQLite Write-Ahead Logging (`WAL`) mode, a 10,000ms `busy_timeout`, and strict database handle lifecycle management. The daemon closes database handles prior to cURL and AI requests to prevent lock contention.
* **Intelligent Flap Suppression:** Includes internal 500ms retries and failure thresholds for NEMS API calls, absorbing Nagios service restarts and reloads without generating log noise.
* **Throttling-Aware Session Tracking:** Tracks active console browser sessions using persistent `sessionStorage` identifiers and a 90-second timeout window to accommodate browser tab background throttling.

### 🔊 Audio Engine & Multi-Display Sync

* **Web Audio API Sound Engine:** Generates real-time tactical audio chimes without external media assets:
  * **Alert:** Tactical sine-wave chirp
  * **Recovery:** Rising harmonic chime
  * **Emergency Klaxon:** Dual-tone square wave triggered automatically during severe SLA drops ($< 75\%$)
* **Multi-Client Broadcast Feed:** A shared, server-side notification queue prevents duplicate processing across multiple wall-mounted displays. When an event occurs, the server generates the alert **once** and broadcasts it to all connected displays simultaneously.

### 🤖 Optional AI Voice Synthesis (`nems-ai`)

* **Optional Voice Copilot:** Fully compatible with the optional `nems-ai` package.
* **Plain-Spoken NOC Voice Engineer:** When installed, `nems-ai` replaces generic state strings with natural, conversational voice summaries while preserving spoken contractions (e.g., *"Server Backup is back online, and we're ready to go"*).

---

## Package Details

| Attribute | Details |
| --- | --- |
| **Package Name** | `nems-central-command` |
| **Daemon Service** | `nems-ncc.service` |
| **CLI Monitor Tool** | `nems-ncc-monitor` *(Requires root/sudo)* |
| **Target Directory** | `/usr/local/share/nems/ncc/` |
| **Database Path** | `/usr/local/share/nems/ncc/ncc_history.db` |
| **Requirement** | NEMS Linux 1.8+ |
| **Recommends** | `nems-ai` |

---

## Architecture Overview


```

┌────────────────────────────────────────────────────────┐
│           NEMS Server Background Daemon                │
│                (nems-ncc.service)                      │
│ 1. Logs 24/7 SLA, Host Snapshots & Daemon Heartbeat    │
│ 2. Detects Nagios State Changes & Suppresses Flaps     │
│ 3. Synthesizes Broadcast Feed (Uses NEMS AI if present)│
└───────────────────────────┬────────────────────────────┘
│
▼
┌────────────────────────────────────────────────────────┐
│            Central SQLite Database (WAL)               │
│        (/usr/local/share/nems/ncc/ncc_history.db)     │
└───────┬───────────────────┬───────────────────┬────────┘
│                   │                   │
│ (Poll/5s)         │ (Live Stream)     │ (Poll/5s)
▼                   ▼                   ▼
┌───────────────┐   ┌───────────────┐   ┌───────────────┐
│ Display 1     │   │ nems-ncc-     │   │ Display 2     │
│ (Control Room)│   │ monitor (CLI) │   │ (NOC Wall)    │
└───────────────┘   └───────────────┘   └───────────────┘

```

---

## Service Management & CLI Tools

### Live Event Monitoring

NEMS Central Command includes a CLI streaming tool for live event monitoring, client session tracking, and AI synthesis debugging.

Run `nems-ncc-monitor` as root or using `sudo`:

```bash
sudo nems-ncc-monitor

```

*Note: `nems-ncc-monitor` checks the operational status of `nems-ncc.service` upon launch and alerts you if the service is currently offline before listening for live events.*

### Systemd Service Commands

To check daemon background status:

```bash
sudo systemctl status nems-ncc.service

```

To restart the background daemon:

```bash
sudo systemctl restart nems-ncc.service

```

To stop the background daemon:

```bash
sudo systemctl stop nems-ncc.service

```

---

## Optional Enhancements

To enable conversational AI voice summaries, install the optional `nems-ai` package:

```bash
sudo apt update && sudo apt install nems-ai

```

Once installed, the `nems-ncc` daemon service automatically detects the local AI engine and elevates standard alert notifications into plain-spoken voice announcements.

