<?php
// api.php - single entry point for the HMI front end.
// Usage: api.php?action=<name>[&...]
//
//   Read-only (GET):   get_log, get_mode, get_position, get_axis, get_speed,
//                      get_settings
//   Changing (POST):   set_mode, set_axis, set_speed, axis_action, jog, send_command,
//                      set_settings, clear_log, save_file
//
// Changing actions must be POST and carry the header "X-Requested-With: hmi".
// A custom header cannot be sent cross-site without a CORS preflight, so this
// blocks another web page from triggering machine actions through the browser
// of someone on the network (CSRF). It is NOT authentication.
require __DIR__ . '/config.php';

header('Content-Type: text/plain; charset=utf-8');
header('Cache-Control: no-store');
header('X-Content-Type-Options: nosniff');

// ---------------------------------------------------------------
// Helpers
// ---------------------------------------------------------------

function fail($code, $message) {
    http_response_code($code);
    echo $message;
    exit;
}

function fail_json($code, $message) {
    http_response_code($code);
    header('Content-Type: application/json');
    echo json_encode(['error' => $message]);
    exit;
}

/** Calls the bridge; on failure replies 502 and stops. */
function bridge_or_fail($path, $method = 'GET', $params = []) {
    $result = call_bridge($path, $method, $params);
    if ($result === null) {
        fail(502, 'Bridge unreachable');
    }
    return $result;
}

/** GET from the bridge and pass its JSON through; errors are JSON too. */
function bridge_json($path) {
    $result = call_bridge($path, 'GET');
    if ($result === null) {
        fail_json(502, 'Bridge unreachable');
    }
    if (json_decode($result) === null) {
        fail_json(502, 'Bridge returned invalid data');
    }
    header('Content-Type: application/json');
    echo $result;
}

/** Mode lock: '0' = Manual, '1' = Auto. */
function require_mode($required, $deniedMessage) {
    $current = bridge_or_fail('/mode', 'GET');
    if (trim($current) !== $required) {
        fail(403, $deniedMessage);
    }
}

function is_bit($v) {
    return $v === '0' || $v === '1';
}

// ---------------------------------------------------------------
// Router
// ---------------------------------------------------------------

$action = $_GET['action'] ?? '';

$changing = ['set_mode', 'set_axis', 'set_speed', 'axis_action', 'jog', 'send_command',
             'set_settings', 'clear_log', 'save_file'];
$reading  = ['get_log', 'get_mode', 'get_position', 'get_axis', 'get_speed',
             'get_settings'];

if (in_array($action, $changing, true)) {
    if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
        header('Allow: POST');
        fail(405, 'POST required');
    }
    if (($_SERVER['HTTP_X_REQUESTED_WITH'] ?? '') !== 'hmi') {
        fail(403, 'Missing request header');
    }
    $in = $_POST;
} elseif (in_array($action, $reading, true)) {
    if ($_SERVER['REQUEST_METHOD'] !== 'GET') {
        header('Allow: GET');
        fail(405, 'GET required');
    }
    $in = $_GET;
} else {
    fail(404, 'Unknown action');
}

$validAxes = ['x', 'y', 'z'];

switch ($action) {

    // ---- Log ----------------------------------------------------
    case 'get_log':
        // The log only grows by whole appends, so size + mtime is a cheap
        // validator: the 1 s poll gets a tiny 304 when nothing changed.
        clearstatcache();
        if (!file_exists($LOG_FILE_PATH)) {
            echo '';
            break;
        }
        $etag = '"' . filemtime($LOG_FILE_PATH) . '-' . filesize($LOG_FILE_PATH) . '"';
        if (($_SERVER['HTTP_IF_NONE_MATCH'] ?? '') === $etag) {
            http_response_code(304);
            exit;
        }
        header('ETag: ' . $etag);
        readfile($LOG_FILE_PATH);
        break;

    case 'clear_log':
        // The log is authored by the IPC and mirrored locally by sync_log.php,
        // so clearing happens on the PLC side (rising-edge pulse).
        $result = bridge_or_fail('/clear_log', 'POST');
        if (trim($result) !== 'OK') {
            fail(502, 'Clear failed: ' . $result);
        }
        // Also clear the local mirror right away so the UI updates immediately.
        if (file_exists($LOG_FILE_PATH)) {
            file_put_contents($LOG_FILE_PATH, '');
        }
        echo 'OK';
        break;

    // ---- Mode ---------------------------------------------------
    case 'get_mode':
        // 502 with an empty body when the bridge is down: the front end
        // treats that as "mode unknown" and disables the controls instead
        // of guessing Manual.
        $result = call_bridge('/mode', 'GET');
        if ($result === null) {
            fail(502, '');
        }
        echo $result;
        break;

    case 'set_mode':
        $value = $in['value'] ?? '';
        if (!is_bit($value)) {
            fail(400, 'Invalid value');
        }
        echo bridge_or_fail('/mode', 'POST', ['value' => $value]);
        break;

    // ---- Position / axis ----------------------------------------
    case 'get_position':
        bridge_json('/position');
        break;

    case 'get_axis':
        bridge_json('/axis');
        break;

    case 'set_axis':
        $axis  = $in['axis'] ?? '';
        $value = $in['value'] ?? '';
        if (!in_array($axis, $validAxes, true) || !is_bit($value)) {
            fail(400, 'Invalid parameters');
        }
        require_mode('0', 'Axis toggle only allowed in Manual mode');
        echo bridge_or_fail('/axis', 'POST', ['axis' => $axis, 'value' => $value]);
        break;

    case 'get_speed':
        bridge_json('/speed');
        break;

    case 'set_speed':
        // Per-axis speed: whole number 0..100.
        $axis  = $in['axis'] ?? '';
        $value = filter_var(trim((string)($in['value'] ?? '')), FILTER_VALIDATE_INT,
                            ['options' => ['min_range' => 0, 'max_range' => 100]]);
        if (!in_array($axis, $validAxes, true) || $value === false) {
            fail(400, 'Invalid parameters');
        }
        require_mode('0', 'Speed only editable in Manual mode');
        echo bridge_or_fail('/speed', 'POST', ['axis' => $axis, 'value' => (string)$value]);
        break;

    case 'axis_action':
        $axis  = $in['axis'] ?? '';
        $act   = $in['act'] ?? '';
        $state = $in['state'] ?? '';
        if (!in_array($axis, $validAxes, true) || !in_array($act, ['reset', 'stop'], true) || !is_bit($state)) {
            fail(400, 'Invalid parameters');
        }
        // A release (state 0) is always passed through: if the mode changed
        // while the button was held, blocking it would leave the output on.
        if ($state === '1') {
            require_mode('0', 'Axis reset/stop only allowed in Manual mode');
        }
        echo bridge_or_fail('/axis_action', 'POST', ['axis' => $axis, 'action' => $act, 'state' => $state]);
        break;

    // ---- Jog / start / stop -------------------------------------
    case 'jog':
        $axis  = $in['axis'] ?? '';
        $dir   = $in['dir'] ?? '';
        $state = $in['state'] ?? '';
        if (!in_array($axis, $validAxes, true) || !in_array($dir, ['plus', 'minus'], true) || !is_bit($state)) {
            fail(400, 'Invalid parameters');
        }
        if ($state === '1') {
            require_mode('0', 'Jog only allowed in Manual mode');
        }
        echo bridge_or_fail('/jog', 'POST', ['axis' => $axis, 'dir' => $dir, 'state' => $state]);
        break;

    case 'send_command':
        $button = $in['button'] ?? '';
        $state  = $in['state'] ?? '';
        if (!in_array($button, ['start', 'stop', 'reset'], true) || !is_bit($state)) {
            fail(400, 'Invalid parameters');
        }
        if ($state === '1') {
            require_mode('1', 'Start/Stop/Reset only allowed in Auto mode');
        }
        echo bridge_or_fail('/command', 'POST', ['button' => $button, 'state' => $state]);
        break;

    // ---- Settings -----------------------------------------------
    case 'get_settings':
        bridge_json('/settings');
        break;

    case 'set_settings':
        // Material thickness: decimal number, not lower than 0.
        // is_finite() rejects values like "1e999" (INF) that the PLC can't hold.
        $key   = $in['key'] ?? '';
        $value = filter_var(trim((string)($in['value'] ?? '')), FILTER_VALIDATE_FLOAT);
        if ($key !== 'thickness' || $value === false || !is_finite($value) || $value < 0) {
            fail(400, 'Invalid parameters');
        }
        require_mode('1', 'Settings only editable in Auto mode');
        echo bridge_or_fail('/settings', 'POST', ['key' => $key, 'value' => (string)$value]);
        break;

    // ---- Program upload -----------------------------------------
    case 'save_file':
        if (!isset($_FILES['file'])) {
            fail(400, 'No file received');
        }
        if ($_FILES['file']['error'] !== UPLOAD_ERR_OK) {
            fail(400, 'Upload error code ' . $_FILES['file']['error']);
        }

        $extension = strtolower(pathinfo($_FILES['file']['name'], PATHINFO_EXTENSION));
        if ($extension !== 'nc') {
            fail(400, 'Only .nc files are allowed');
        }

        // move_uploaded_file() doesn't create the destination folder.
        $saveDir = dirname($SAVE_FILE_PATH);
        if (!is_dir($saveDir) && !mkdir($saveDir, 0777, true) && !is_dir($saveDir)) {
            fail(500, 'Save failed: could not create destination folder');
        }

        if (!@move_uploaded_file($_FILES['file']['tmp_name'], $SAVE_FILE_PATH)) {
            $error = error_get_last();
            fail(500, 'Save failed: ' . ($error['message'] ?? 'unknown reason'));
        }

        // ftp_upload_file() returns true OR an error string.
        $ftp = ftp_upload_file($SAVE_FILE_PATH);
        if ($ftp !== true) {
            fail(502, 'ERROR: saved locally but FTP upload failed: ' . $ftp);
        }
        echo 'OK';
        break;
}
