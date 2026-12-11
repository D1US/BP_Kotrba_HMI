<?php
$LOG_FILE_PATH  = __DIR__ . '/data/current.log';
$SAVE_FILE_PATH = __DIR__ . '/data/saved/plc_upload.nc';

// =====================================================================
// BRIDGE CONNECTION
// =====================================================================

// BRIDGE_ENV: picks which host to reach the Python ADS bridge on.
//   'docker' -> web app running in its OWN Docker network (bridge mode),
//               separate from the bridge container - reachable via
//               host.docker.internal (needs extra_hosts in docker-compose.yml)
//   'local'  -> web app shares the host's real network stack directly -
//               either running outside Docker entirely, OR (as in this
//               project's current setup) running WITH network_mode: host
//               in docker-compose.yml. Either way, use localhost.
//
// IMPORTANT: this project's docker-compose.yml now runs the web service
// with network_mode: host (needed for FTP to the IPC to work at all -
// see the FTP troubleshooting notes). That means 'docker' mode's
// host.docker.internal WON'T resolve anymore (its extra_hosts entry was
// removed as unnecessary). Use 'local' here to match.
$BRIDGE_ENV = 'local';     // 'docker' | 'local'

$BRIDGE_HOST = ($BRIDGE_ENV === 'docker') ? 'host.docker.internal' : 'localhost';
$BRIDGE_URL  = 'http://' . $BRIDGE_HOST . ':5000';

// =====================================================================
// FTP (machine controller file transfer)
// TODO: set the real FTP host/credentials. Environment variables FTP_HOST,
// FTP_USERNAME and FTP_PASSWORD take priority over the defaults below, so
// the real password doesn't have to live in this file.
// =====================================================================
$FTP_HOST            = getenv('FTP_HOST') ?: 'ftp.machine.local'; // TODO: real FTP host/IP of the machine controller
$FTP_PORT             = 21;
$FTP_USERNAME         = getenv('FTP_USERNAME') ?: 'ftpuser';          // TODO: real FTP username
$FTP_PASSWORD         = getenv('FTP_PASSWORD') ?: 'ftppassword';      // TODO: real FTP password

// Where the .nc program gets uploaded TO on the controller (see save_file.php)
$FTP_REMOTE_DIR       = '/ftp-hmi';         // confirmed via test_ftp.php - not jailed, real root path
$FTP_REMOTE_FILENAME  = 'plc_upload.nc';    // filename the machine controller expects

// Where the machine log gets pulled FROM on the controller (see sync_log.php).
// The controller (Windows CE 6.0 IPC) writes its own log there; this app
// doesn't write to it, only reads it periodically via FTP.
$FTP_LOG_REMOTE_DIR      = '/ftp-hmi';      // confirmed via test_ftp.php - TODO: confirm this is really where the log lives, not just the same folder as the .nc upload
$FTP_LOG_REMOTE_FILENAME = 'machine.log';   // TODO: real log filename on the IPC

// Passive mode is the usual safe default (works through NAT/firewalls),
// but this project's IPC (Windows CE 6.0) hangs the whole control channel
// the moment PASV is invoked - confirmed via test_ftp.php. Active mode
// (false) is what actually works here, so that's the default now.
$FTP_PASSIVE_MODE = false;

/**
 * Opens an FTP connection and logs in. Returns the connection resource
 * on success. On failure, returns a string describing what went wrong
 * (bad host, bad credentials, etc) instead of just false, so callers can
 * surface something more useful than "it didn't work".
 */
function ftp_connect_and_login() {
    global $FTP_HOST, $FTP_PORT, $FTP_USERNAME, $FTP_PASSWORD;

    $conn = @ftp_connect($FTP_HOST, $FTP_PORT, 5);
    if ($conn === false) {
        $err = error_get_last();
        return 'could not connect to ' . $FTP_HOST . ':' . $FTP_PORT
            . ($err ? ' (' . $err['message'] . ')' : '');
    }

    if (!@ftp_login($conn, $FTP_USERNAME, $FTP_PASSWORD)) {
        $err = error_get_last();
        ftp_close($conn);
        return 'login failed for user "' . $FTP_USERNAME . '"'
            . ($err ? ' (' . $err['message'] . ')' : '');
    }

    // Command timeout for everything AFTER connect (PWD, NLIST, PUT, GET...).
    // Left at PHP's default (~60-90s) this makes a broken PASV response hang
    // for ages before failing. 5s makes failures fail fast during setup/testing.
    @ftp_set_option($conn, FTP_TIMEOUT_SEC, 5);

    // Most machine controllers sit behind NAT/firewalls that only allow the
    // client to initiate the data connection too, so passive mode is the
    // usual default. Some lightweight/embedded FTP servers (older Windows
    // CE devices in particular) don't implement PASV correctly and will
    // hang once it's turned on - if uploads/downloads/listings all time
    // out right after this point, try setting $FTP_PASSIVE_MODE = false
    // in the settings above.
    global $FTP_PASSIVE_MODE;
    ftp_pasv($conn, $FTP_PASSIVE_MODE);

    return $conn;
}

/**
 * Best-effort creation of a remote directory path, one segment at a time
 * (ftp_mkdir only creates one level per call). Failures are ignored here -
 * the overwhelmingly common failure is "already exists", which is fine;
 * if the directory genuinely can't be created for some other reason
 * (permissions, etc), the ftp_put()/ftp_get() call right after this will
 * fail anyway and that failure gets reported properly.
 */
function ftp_ensure_remote_dir($conn, $remoteDir) {
    $remoteDir = trim($remoteDir, '/');
    if ($remoteDir === '') {
        return; // root always exists
    }

    $path = '';
    foreach (explode('/', $remoteDir) as $segment) {
        $path .= '/' . $segment;
        @ftp_mkdir($conn, $path);
    }
}

/**
 * Uploads a local file to the machine controller's FTP server, creating
 * the destination folder first if it doesn't exist yet.
 *
 * Returns true on success, or a string describing the failure reason.
 */
function ftp_upload_file($localPath) {
    global $FTP_REMOTE_DIR, $FTP_REMOTE_FILENAME;

    $conn = ftp_connect_and_login();
    if (is_string($conn)) {
        // $conn is actually the error string in this case
        return $conn;
    }

    ftp_ensure_remote_dir($conn, $FTP_REMOTE_DIR);

    $remotePath = rtrim($FTP_REMOTE_DIR, '/') . '/' . $FTP_REMOTE_FILENAME;
    $ok = @ftp_put($conn, $remotePath, $localPath, FTP_BINARY);

    if (!$ok) {
        $err = error_get_last();
        $reason = 'could not upload to ' . $remotePath
            . ($err ? ' (' . $err['message'] . ')' : '');
    }

    ftp_close($conn);

    return $ok ? true : $reason;
}

/**
 * Downloads the machine log from the controller's FTP server and writes
 * it to $LOG_FILE_PATH, overwriting whatever was there before. This is
 * meant to be called periodically by sync_log.php (a background process),
 * NOT on every request - get_log.php just reads the local copy this
 * leaves behind, so the frontend's 1-second polling never touches the
 * network itself.
 *
 * Returns true on success, or a string describing the failure reason.
 */
function ftp_download_log_file() {
    global $FTP_LOG_REMOTE_DIR, $FTP_LOG_REMOTE_FILENAME, $LOG_FILE_PATH;

    $conn = ftp_connect_and_login();
    if (is_string($conn)) {
        return $conn;
    }

    $remotePath = rtrim($FTP_LOG_REMOTE_DIR, '/') . '/' . $FTP_LOG_REMOTE_FILENAME;

    $dir = dirname($LOG_FILE_PATH);
    if (!is_dir($dir)) {
        mkdir($dir, 0777, true);
    }

    // Log is plain text, so ASCII mode (handles line-ending translation
    // correctly, unlike the binary .nc transfer above).
    // Download to a temp file and rename, so get_log never serves a
    // half-written log while a transfer is in progress.
    $tmpPath = $LOG_FILE_PATH . '.tmp';
    $ok = @ftp_get($conn, $tmpPath, $remotePath, FTP_ASCII);
    if ($ok) {
        $ok = @rename($tmpPath, $LOG_FILE_PATH);
    } else {
        @unlink($tmpPath);
    }

    if (!$ok) {
        $err = error_get_last();
        $reason = 'could not download ' . $remotePath
            . ($err ? ' (' . $err['message'] . ')' : '');
    }

    ftp_close($conn);

    return $ok ? true : $reason;
}

/**
 * Calls the local Python ADS bridge and returns the raw response body.
 * Returns null on failure (connection refused, timeout, etc.) so callers
 * can distinguish "bridge unreachable" from "bridge returned an error".
 */
function call_bridge($path, $method = 'GET', $params = []) {
    global $BRIDGE_URL;

    $url = $BRIDGE_URL . $path;
    if (!empty($params)) {
        $url .= '?' . http_build_query($params);
    }

    $ch = curl_init($url);
    curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
    curl_setopt($ch, CURLOPT_TIMEOUT, 3); // fail fast if the bridge/PLC is unreachable
    if ($method === 'POST') {
        curl_setopt($ch, CURLOPT_POST, true);
    }

    $response = curl_exec($ch);
    $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);

    if ($response === false || $httpCode >= 400) {
        return null;
    }

    return $response;
}
