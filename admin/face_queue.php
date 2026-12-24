<?php
require_once __DIR__ . '/../config/env.php';

if (session_status() === PHP_SESSION_NONE) session_start();
$isAdmin = ($_SESSION['user_role'] ?? '') === 'admin';
if (!$isAdmin) {
    http_response_code(403);
    if (isset($_GET['action'])) {
        header('Content-Type: application/json; charset=utf-8');
        echo json_encode(['ok' => false, 'message' => 'Admin session required.']);
    } else {
        echo 'Admin session required. Open the admin dashboard first.';
    }
    exit;
}

if (empty($_SESSION['face_queue_csrf'])) {
    $_SESSION['face_queue_csrf'] = bin2hex(random_bytes(32));
}
$csrfToken = $_SESSION['face_queue_csrf'];
session_write_close();

function face_queue_worker_request(string $method, string $endpoint): array
{
    if (!function_exists('curl_init')) {
        return [503, ['ok' => false, 'message' => 'PHP cURL is unavailable.']];
    }

    $workerHost = acps_env('FACE_WORKER_HOST', acps_env('MASTER_HOST', '127.0.0.1'));
    $workerPort = (int)acps_env('FACE_WORKER_PORT', 3100);
    $ch = curl_init('http://' . $workerHost . ':' . $workerPort . $endpoint);
    curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
    curl_setopt($ch, CURLOPT_CONNECTTIMEOUT_MS, 500);
    curl_setopt($ch, CURLOPT_TIMEOUT_MS, 2000);
    if ($method === 'POST') {
        curl_setopt($ch, CURLOPT_POST, true);
        curl_setopt($ch, CURLOPT_POSTFIELDS, '{}');
        curl_setopt($ch, CURLOPT_HTTPHEADER, ['Content-Type: application/json']);
    }

    $response = curl_exec($ch);
    $httpCode = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
    if ($response === false) {
        error_log('Face worker request failed: ' . curl_error($ch));
        curl_close($ch);
        return [503, ['ok' => false, 'message' => 'Face worker is not responding.']];
    }
    curl_close($ch);

    $data = json_decode((string)$response, true);
    if (!is_array($data)) {
        return [502, ['ok' => false, 'message' => 'Face worker returned an invalid response.']];
    }
    return [$httpCode ?: 502, $data];
}

if (isset($_GET['action'])) {
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
    $action = (string)$_GET['action'];

    if ($action === 'status' && $_SERVER['REQUEST_METHOD'] === 'GET') {
        [$statusCode, $data] = face_queue_worker_request('GET', '/stats');
    } elseif (in_array($action, ['wake', 'retry-stalled', 'restart'], true) && $_SERVER['REQUEST_METHOD'] === 'POST') {
        $submittedToken = (string)($_POST['csrf_token'] ?? '');
        if (!hash_equals($csrfToken, $submittedToken)) {
            http_response_code(403);
            echo json_encode(['ok' => false, 'message' => 'Invalid request token. Reload this page and try again.']);
            exit;
        }
        [$statusCode, $data] = face_queue_worker_request('POST', '/' . $action);
    } else {
        http_response_code(405);
        echo json_encode(['ok' => false, 'message' => 'Unsupported queue action.']);
        exit;
    }

    http_response_code($statusCode);
    echo json_encode($data, JSON_UNESCAPED_SLASHES);
    exit;
}
?>
<!doctype html>
<html lang="en">
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width, initial-scale=1">
  <title>Face Queue Monitor</title>
  <link rel="stylesheet" href="/public/assets/importer/css/bootstrap.min.css">
  <style>
    body { background: #151515; color: #eee; padding: 18px; }
    .queue-card { background: #222; border: 1px solid #444; color: #eee; }
    .queue-count { font-size: 1.7rem; font-weight: 700; }
    .queue-muted { color: #aaa; }
    #queue-notice { min-height: 24px; }
    #queue-alert { display: none; }
    #queue-failures td { overflow-wrap: anywhere; }
    .queue-actions { display: flex; flex-wrap: wrap; gap: 8px; }
  </style>
</head>
<body>
  <main class="container-fluid">
    <h3>Face Processing Queue</h3>
    <p class="queue-muted">Live status refreshes every 5 seconds. The worker processes one image at a time.</p>
    <div id="queue-alert" class="alert alert-warning" role="status" aria-live="polite"></div>
    <div id="queue-notice" class="queue-muted" role="status" aria-live="polite">Connecting to face worker...</div>

    <div class="row">
      <div class="col-sm-6 col-lg-2 mb-3"><div class="card queue-card"><div class="card-body">
        <div class="queue-muted">Worker</div><div id="queue-worker" class="queue-count">-</div>
      </div></div></div>
      <div class="col-sm-6 col-lg-2 mb-3"><div class="card queue-card"><div class="card-body">
        <div class="queue-muted">Queued</div><div id="queue-count" class="queue-count">-</div>
      </div></div></div>
      <div class="col-sm-6 col-lg-2 mb-3"><div class="card queue-card"><div class="card-body">
        <div class="queue-muted">Processing</div><div id="queue-processing" class="queue-count">-</div>
      </div></div></div>
      <div class="col-sm-6 col-lg-2 mb-3"><div class="card queue-card"><div class="card-body">
        <div class="queue-muted">Done today</div><div id="queue-done" class="queue-count">-</div>
      </div></div></div>
      <div class="col-sm-6 col-lg-2 mb-3"><div class="card queue-card"><div class="card-body">
        <div class="queue-muted">Failed</div><div id="queue-failed" class="queue-count">-</div>
      </div></div></div>
      <div class="col-sm-6 col-lg-2 mb-3"><div class="card queue-card"><div class="card-body">
        <div class="queue-muted">Faces found</div><div id="queue-faces" class="queue-count">-</div>
      </div></div></div>
    </div>

    <section class="card queue-card mb-3">
      <div class="card-body">
        <div id="queue-active">Current image: checking...</div>
        <div id="queue-oldest" class="queue-muted mt-1"></div>
        <div id="queue-date" class="queue-muted mt-1"></div>
        <div class="queue-actions mt-3">
          <button type="button" id="queue-wake" class="btn btn-primary">Wake queue</button>
          <button type="button" id="queue-retry" class="btn btn-warning">Retry failed / stale jobs</button>
          <button type="button" id="queue-restart" class="btn btn-danger">Restart worker and resume</button>
          <button type="button" id="queue-refresh" class="btn btn-secondary">Refresh now</button>
        </div>
        <p class="queue-muted mt-2 mb-0">Retry requeues failed jobs and processing records older than 10 minutes, but only when no image is actively running. Restart interrupts the active inference; the worker marks it queued again on startup. Neither action deletes photos or completed results.</p>
      </div>
    </section>

    <section class="card queue-card">
      <div class="card-header">Recent failures</div>
      <div class="table-responsive">
        <table class="table table-dark table-sm mb-0">
          <thead><tr><th>Image</th><th>Error</th><th>Updated</th></tr></thead>
          <tbody id="queue-failures"><tr><td colspan="3" class="queue-muted">Loading...</td></tr></tbody>
        </table>
      </div>
    </section>
  </main>
  <script>
    (function () {
      const csrfToken = <?php echo json_encode($csrfToken); ?>;
      const $ = id => document.getElementById(id);
      let busy = false;

      function formatAge(seconds) {
        if (seconds === null || seconds === undefined) return 'unknown duration';
        const value = Math.max(0, Number(seconds));
        if (value < 60) return value + 's';
        if (value < 3600) return Math.floor(value / 60) + 'm ' + (value % 60) + 's';
        return Math.floor(value / 3600) + 'h ' + (Math.floor(value / 60) % 60) + 'm';
      }

      function setNotice(message, isError) {
        $('queue-notice').textContent = message;
        $('queue-notice').className = isError ? 'text-danger' : 'queue-muted';
      }

      function renderFailures(rows) {
        const body = $('queue-failures');
        body.replaceChildren();
        if (!rows || rows.length === 0) {
          const row = body.insertRow();
          const cell = row.insertCell();
          cell.colSpan = 3;
          cell.className = 'queue-muted';
          cell.textContent = 'No failed jobs.';
          return;
        }
        rows.forEach(item => {
          const row = body.insertRow();
          row.insertCell().textContent = item.image_id || '-';
          row.insertCell().textContent = item.error || 'No error details';
          row.insertCell().textContent = item.updated_at || '-';
        });
      }

      function render(data) {
        $('queue-worker').textContent = data.worker_online ? 'Online' : 'Offline';
        $('queue-worker').className = 'queue-count ' + (data.worker_online ? 'text-success' : 'text-danger');
        $('queue-count').textContent = data.queued !== undefined ? data.queued : '-';
        $('queue-processing').textContent = data.processing !== undefined ? data.processing : '-';
        $('queue-done').textContent = data.done_today !== undefined ? data.done_today : '-';
        $('queue-failed').textContent = data.failed_today !== undefined ? data.failed_today : '-';
        $('queue-faces').textContent = data.detected_today !== undefined ? data.detected_today : '-';
        $('queue-date').textContent = 'Date: ' + (data.date_path || '-') + ' | Backend: ' + (data.backend || '-');

        const active = data.processing_job;
        if (active) {
          $('queue-active').textContent = 'Current image: ' + active.image_id + ' | running for ' + formatAge(active.elapsed_seconds);
        } else if (Number(data.processing) > 0) {
          $('queue-active').textContent = 'A processing row exists, but the worker did not report its image or start time.';
        } else {
          $('queue-active').textContent = 'No image is currently processing.';
        }

        const oldest = data.oldest_queued;
        if (oldest) {
          $('queue-oldest').textContent = 'Oldest queued image: ' + oldest.image_id + ' | waiting ' + formatAge(oldest.age_seconds);
        } else if (Number(data.queued) > 0) {
          $('queue-oldest').textContent = data.queued + ' image(s) are queued. Oldest-job details appear after the worker is updated.';
        } else {
          $('queue-oldest').textContent = 'No pending queued images.';
        }

        const staleAfter = Number(data.stale_processing_after_seconds || 600);
        const activeSeconds = active && Number(active.elapsed_seconds);
        const alert = $('queue-alert');
        if (active && activeSeconds >= staleAfter) {
          alert.textContent = 'This image has been running longer than ' + formatAge(staleAfter) + '. A live inference is not interrupted by Retry; if its age does not change, restart the supervised face worker to release it safely.';
          alert.style.display = 'block';
        } else if (data.queue_controls !== true) {
          alert.textContent = 'The worker is running, but detailed queue controls require restarting it after deploying the latest face-worker code.';
          alert.style.display = 'block';
        } else {
          alert.textContent = '';
          alert.style.display = 'none';
        }
        $('queue-retry').disabled = busy || data.queue_controls !== true;
        $('queue-restart').disabled = busy || data.queue_controls !== true;
        renderFailures(data.recent_failed || []);
      }

      async function refresh(showTimestamp) {
        try {
          const response = await fetch('?action=status', { cache: 'no-store', credentials: 'same-origin' });
          const data = await response.json();
          if (!response.ok || data.ok === false) throw new Error(data.message || 'Unable to read queue status.');
          render(data);
          if (showTimestamp !== false) setNotice('Last checked ' + new Date().toLocaleTimeString(), false);
        } catch (error) {
          setNotice(error.message, true);
          $('queue-worker').textContent = 'Offline';
          $('queue-worker').className = 'queue-count text-danger';
        }
      }

      async function action(name) {
        if (busy) return;
        if (name === 'retry-stalled' && !window.confirm('Requeue all failed jobs and processing records older than 10 minutes? No photos or completed results will be deleted.')) return;
        if (name === 'restart' && !window.confirm('Restart the face worker now? Its active inference will be interrupted and re-queued on startup. The worker launcher must be running to start it again.')) return;
        busy = true;
        $('queue-wake').disabled = true;
        $('queue-retry').disabled = true;
        $('queue-restart').disabled = true;
        try {
          const response = await fetch('?action=' + encodeURIComponent(name), {
            method: 'POST',
            credentials: 'same-origin',
            headers: { 'Content-Type': 'application/x-www-form-urlencoded' },
            body: new URLSearchParams({ csrf_token: csrfToken })
          });
          const data = await response.json();
          if (!response.ok || data.ok === false) throw new Error(data.message || 'Queue action failed.');
          if (name === 'restart') {
            setNotice('Restart requested. Waiting for the worker launcher to bring it back online...', false);
            window.setTimeout(refresh, 8000);
            return;
          }
          await refresh(false);
          setNotice(name === 'wake'
            ? (data.started ? 'Worker started the next queued image.' : 'Worker is already processing; queue remains active.')
            : ('Requeued ' + data.requeued + ' failed or stale job(s).'), false);
        } catch (error) {
          setNotice(error.message, true);
        } finally {
          busy = false;
          $('queue-wake').disabled = false;
          $('queue-retry').disabled = false;
          $('queue-restart').disabled = false;
          if (name !== 'restart') refresh();
        }
      }

      $('queue-wake').addEventListener('click', () => action('wake'));
      $('queue-retry').addEventListener('click', () => action('retry-stalled'));
      $('queue-restart').addEventListener('click', () => action('restart'));
      $('queue-refresh').addEventListener('click', refresh);
      refresh();
      window.setInterval(refresh, 5000);
    })();
  </script>
</body>
</html>
