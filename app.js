'use strict';

// ---------------------------------------------------------------
// API helpers
// ---------------------------------------------------------------
const API_URL = 'api.php';

// Read-only calls.
function apiGet(action, params = {}) {
    const qs = new URLSearchParams({ action, ...params });
    return fetch(`${API_URL}?${qs}`, { cache: 'no-store' });
}

// Calls that change something. POST + custom header (see api.php).
// keepalive lets a release still go out while the page is closing.
function apiPost(action, params = {}) {
    return fetch(`${API_URL}?action=${encodeURIComponent(action)}`, {
        method: 'POST',
        headers: { 'X-Requested-With': 'hmi' },
        body: new URLSearchParams(params),
        cache: 'no-store',
        keepalive: true
    });
}

// ---------------------------------------------------------------
// Hold-to-act buttons (jog, axis reset/stop, start/stop)
// ---------------------------------------------------------------
// Sends state=1 on press and state=0 on release. Guarantees:
//   - a release is only sent if a press was sent (no stray releases)
//   - requests for one button are sent in order (release never overtakes press)
//   - everything held is released on blur / tab hidden / page close /
//     mode change, so an output is never left on by a lost event
const heldReleasers = [];

function bindMomentary(btn, send) {
    let pressed = false;
    let queue = Promise.resolve();

    function emit(state) {
        queue = queue
            .then(() => send(state))
            .catch(err => console.error('Command failed:', err));
    }

    function release() {
        if (!pressed) return;
        pressed = false;
        emit(0);
    }

    btn.addEventListener('pointerdown', (e) => {
        if (e.button !== 0 || btn.disabled || pressed) return;
        e.preventDefault();
        pressed = true;
        emit(1);
    });
    btn.addEventListener('pointerup', release);
    btn.addEventListener('pointerleave', release);
    btn.addEventListener('pointercancel', release);
    btn.addEventListener('contextmenu', (e) => e.preventDefault());

    heldReleasers.push(release);
}

function releaseAllHeld() {
    heldReleasers.forEach(release => release());
}

window.addEventListener('blur', releaseAllHeld);
window.addEventListener('pagehide', releaseAllHeld);
document.addEventListener('visibilitychange', () => {
    if (document.hidden) releaseAllHeld();
});

// ---------------------------------------------------------------
// Log with auto-scroll
// ---------------------------------------------------------------
const logContent = document.getElementById('log-content');
const logContainer = document.getElementById('log-container');
let logEtag = null;
let logBusy = false;

function isScrolledToBottom() {
    return logContainer.scrollHeight - logContainer.scrollTop - logContainer.clientHeight < 10;
}

function updateLog() {
    if (logBusy) return; // previous request still running
    logBusy = true;

    fetch(`${API_URL}?action=get_log`, {
        cache: 'no-store',
        headers: logEtag ? { 'If-None-Match': logEtag } : {}
    })
        .then(res => {
            if (res.status === 304) return null; // unchanged
            if (!res.ok) throw new Error('HTTP ' + res.status);
            logEtag = res.headers.get('ETag');
            return res.text();
        })
        .then(text => {
            if (text === null) return;
            const wasAtBottom = isScrolledToBottom();
            logContent.textContent = text;
            if (wasAtBottom) {
                logContainer.scrollTop = logContainer.scrollHeight;
            }
        })
        .catch(err => console.error('Log fetch failed:', err))
        .finally(() => { logBusy = false; });
}

updateLog();
setInterval(updateLog, 1000);

// ---------------------------------------------------------------
// Start / Stop (Auto mode)
// ---------------------------------------------------------------
const startBtn = document.getElementById('start-btn');
const stopBtn = document.getElementById('stop-btn');
const resetBtn = document.getElementById('reset-btn');

if (startBtn) {
    bindMomentary(startBtn, (state) => apiPost('send_command', { button: 'start', state }));
}
if (stopBtn) {
    bindMomentary(stopBtn, (state) => apiPost('send_command', { button: 'stop', state }));
}
if (resetBtn) {
    bindMomentary(resetBtn, (state) => apiPost('send_command', { button: 'reset', state }));
}

// ---------------------------------------------------------------
// Drag and drop
// ---------------------------------------------------------------
const dropZone = document.getElementById('drop-zone');
const fileInput = document.getElementById('file-input');
const saveBtn = document.getElementById('save-btn');
let selectedFile = null;

function isValidFile(file) {
    return file.name.toLowerCase().endsWith('.nc');
}

dropZone.addEventListener('click', () => {
    fileInput.click();
});

dropZone.addEventListener('dragover', (e) => {
    e.preventDefault();
    dropZone.classList.add('drag-active');
});

dropZone.addEventListener('dragleave', () => {
    dropZone.classList.remove('drag-active');
});

dropZone.addEventListener('drop', (e) => {
    e.preventDefault();
    dropZone.classList.remove('drag-active');

    if (e.dataTransfer.files.length > 0) {
        const file = e.dataTransfer.files[0];
        if (!isValidFile(file)) {
            alert('Only .nc files are allowed');
            return;
        }
        selectedFile = file;
        dropZone.textContent = `Selected: ${selectedFile.name}`;
    }
});

fileInput.addEventListener('change', () => {
    if (fileInput.files.length > 0) {
        const file = fileInput.files[0];
        if (!isValidFile(file)) {
            alert('Only .nc files are allowed');
            fileInput.value = '';
            return;
        }
        selectedFile = file;
        dropZone.textContent = `Selected: ${selectedFile.name}`;
    }
});

saveBtn.addEventListener('click', () => {
    if (!selectedFile) {
        alert('No file selected');
        return;
    }

    const formData = new FormData();
    formData.append('file', selectedFile);

    saveBtn.disabled = true; // no double upload while one is running

    // Not apiPost(): a file body can't use keepalive.
    fetch(`${API_URL}?action=save_file`, {
        method: 'POST',
        headers: { 'X-Requested-With': 'hmi' },
        body: formData
    })
        .then(res => res.text())
        .then(result => {
            alert(result === 'OK' ? 'File saved successfully' : 'Save Failed: ' + result);
        })
        .catch(err => {
            console.error('Save request failed:', err);
            alert('Save Failed: request error');
        })
        .finally(() => { saveBtn.disabled = false; });
});

// ---------------------------------------------------------------
// Mode control
// ---------------------------------------------------------------
const modeBtn = document.getElementById('mode-btn');
const autoControls = document.getElementById('auto-controls');
const thicknessInput = document.getElementById('setting-thickness');
const manualControls = document.getElementById('manual-controls');

// '0' = manual, '1' = auto, null = unknown (bridge unreachable / not loaded yet).
// While unknown, every control is disabled rather than guessing Manual.
let currentMode = null;

function renderModeButton() {
    const known = currentMode === '0' || currentMode === '1';
    const isAuto = currentMode === '1';
    const isManual = currentMode === '0';

    // Release anything still held BEFORE its button gets disabled
    // (a disabled button no longer receives pointerup).
    releaseAllHeld();

    modeBtn.textContent = !known ? 'Mode: --' : (isAuto ? 'Mode: AUTO' : 'Mode: MANUAL');
    modeBtn.classList.toggle('mode-auto', isAuto);
    modeBtn.classList.toggle('mode-manual', isManual);
    modeBtn.setAttribute('aria-pressed', String(isAuto));
    modeBtn.disabled = !known;

    // Display mode specific controls
    autoControls.classList.toggle('hidden', !isAuto);
    manualControls.classList.toggle('hidden', isAuto);

    // Buttons stay disabled as a safety net (the server enforces the lock too)
    startBtn.disabled = !isAuto;
    stopBtn.disabled = !isAuto;
    resetBtn.disabled = !isAuto;
    thicknessInput.disabled = !isAuto;

    document.querySelectorAll('.jog-btn, .axis-toggle, .axis-action-btn, .axis-speed').forEach(el => {
        el.disabled = !isManual;
    });
}

function setCurrentMode(mode) {
    const normalized = (mode === '0' || mode === '1') ? mode : null;
    if (normalized !== currentMode) {
        currentMode = normalized;
        renderModeButton();
        if (normalized === '1') loadThickness(); // show the PLC's current value
        if (normalized === '0') loadSpeeds();    // same for the per-axis speeds
    }
}

let modeBusy = false;

// Polled so a mode change from another screen / the PLC shows up here too.
function pollMode() {
    if (modeBusy) return;
    modeBusy = true;

    apiGet('get_mode')
        .then(res => {
            if (!res.ok) throw new Error('HTTP ' + res.status);
            return res.text();
        })
        .then(value => setCurrentMode(value.trim()))
        .catch(err => {
            console.error('Failed to load mode:', err);
            setCurrentMode(null);
        })
        .finally(() => { modeBusy = false; });
}

modeBtn.addEventListener('click', () => {
    if (currentMode !== '0' && currentMode !== '1') return;
    const newMode = currentMode === '1' ? '0' : '1';

    apiPost('set_mode', { value: newMode })
        .then(response => response.text())
        .then(result => {
            if (result === 'OK') {
                setCurrentMode(newMode);
            } else {
                alert('Failed to change mode: ' + result);
            }
        })
        .catch(err => console.error('Set mode failed:', err));
});

renderModeButton(); // start in the safe "unknown" state until the first reply
pollMode();
setInterval(pollMode, 2000);

// ---------------------------------------------------------------
// Manual jog controls
// ---------------------------------------------------------------
document.querySelectorAll('.jog-btn').forEach(btn => {
    const axis = btn.dataset.axis;
    const dir = btn.dataset.dir;

    bindMomentary(btn, (state) => apiPost('jog', { axis, dir, state }));
});

// ---------------------------------------------------------------
// Axis toggle buttons
// ---------------------------------------------------------------
const axisToggleState = { x: '0', y: '0', z: '0' };

function renderAxisToggle(axis) {
    const btn = document.getElementById(`axis-toggle-${axis}`);
    if (!btn) return;
    btn.classList.toggle('active', axisToggleState[axis] === '1');
}

function loadInitialAxisToggles() {
    apiGet('get_axis')
        .then(response => response.json())
        .then(data => {
            if (data.error) return;
            ['x', 'y', 'z'].forEach(axis => {
                axisToggleState[axis] = data[axis];
                renderAxisToggle(axis);
            });
        })
        .catch(err => console.error('Failed to load axis toggles:', err));
}

document.querySelectorAll('.axis-toggle').forEach(btn => {
    const axis = btn.dataset.axis;

    btn.addEventListener('click', () => {
        const newValue = axisToggleState[axis] === '1' ? '0' : '1';

        apiPost('set_axis', { axis, value: newValue })
            .then(response => response.text())
            .then(result => {
                if (result === 'OK') {
                    axisToggleState[axis] = newValue;
                    renderAxisToggle(axis);
                } else {
                    alert('Failed to set axis: ' + result);
                }
            })
            .catch(err => console.error('Axis toggle failed:', err));
    });
});

loadInitialAxisToggles();

// ---------------------------------------------------------------
// Per-axis Speed (Manual tab): whole number 0..100
// ---------------------------------------------------------------
const speedInputs = {
    x: document.getElementById('speed-x'),
    y: document.getElementById('speed-y'),
    z: document.getElementById('speed-z')
};
const lastGoodSpeed = { x: '', y: '', z: '' };

function loadSpeeds() {
    apiGet('get_speed')
        .then(response => response.json())
        .then(data => {
            if (data.error) return;
            ['x', 'y', 'z'].forEach(axis => {
                if (data[axis] === undefined) return;
                lastGoodSpeed[axis] = String(data[axis]);
                // Don't overwrite a field the operator is typing in.
                if (document.activeElement !== speedInputs[axis]) {
                    speedInputs[axis].value = data[axis];
                }
            });
        })
        .catch(err => console.error('Failed to load speeds:', err));
}

Object.entries(speedInputs).forEach(([axis, input]) => {
    input.addEventListener('change', () => {
        const text = input.value.trim();

        // Only whole numbers 0..100. Anything else is never sent: the last
        // known good value is put back instead.
        const value = Number(text);
        if (!/^\d+$/.test(text) || value > 100) {
            input.value = lastGoodSpeed[axis];
            return;
        }
        input.value = String(value);

        apiPost('set_speed', { axis, value: String(value) })
            .then(r => r.text())
            .then(result => {
                if (result === 'OK') {
                    lastGoodSpeed[axis] = String(value);
                } else {
                    console.error(`Failed to save ${axis} speed:`, result);
                    input.value = lastGoodSpeed[axis];
                }
            })
            .catch(err => {
                console.error(`Save ${axis} speed failed:`, err);
                input.value = lastGoodSpeed[axis];
            });
    });
});

loadSpeeds();

// ---------------------------------------------------------------
// Per-axis Reset / Stop
// ---------------------------------------------------------------
document.querySelectorAll('.axis-action-btn').forEach(btn => {
    const axis = btn.dataset.axis;
    const act = btn.dataset.action;

    bindMomentary(btn, (state) => apiPost('axis_action', { axis, act, state }));
});

// ---------------------------------------------------------------
// Position display polling
// ---------------------------------------------------------------
const posEls = {
    x: document.getElementById('pos-x'),
    y: document.getElementById('pos-y'),
    z: document.getElementById('pos-z')
};
let positionBusy = false;

// 3 decimals, so long PLC values (e.g. 12.3456789012) can't overflow the
// column; anything that isn't a number (bridge error, NaN from the PLC) shows '—'.
function formatPosition(v) {
    return (typeof v === 'number' && Number.isFinite(v)) ? v.toFixed(3) : '—';
}

function showPosition(x, y, z) {
    posEls.x.textContent = formatPosition(x);
    posEls.y.textContent = formatPosition(y);
    posEls.z.textContent = formatPosition(z);
}

function updatePosition() {
    if (positionBusy) return;
    positionBusy = true;

    apiGet('get_position')
        .then(response => response.json())
        .then(data => {
            if (data.error) {
                showPosition('—', '—', '—');
                return;
            }
            showPosition(data.x, data.y, data.z);
        })
        .catch(err => console.error('Position fetch failed:', err))
        .finally(() => { positionBusy = false; });
}

updatePosition();
setInterval(updatePosition, 1000);

// ---------------------------------------------------------------
// Clear log
// ---------------------------------------------------------------
document.getElementById('clear-btn').addEventListener('click', () => {
    apiPost('clear_log')
        .then(res => res.text())
        .then(result => {
            if (result === 'OK') {
                logEtag = null; // force a fresh read
                updateLog();
            } else {
                alert('Failed to clear log: ' + result);
            }
        })
        .catch(err => console.error('Clear log failed:', err));
});

// ---------------------------------------------------------------
// Settings (Auto tab): Material Thickness, decimal number >= 0
// ---------------------------------------------------------------
let lastGoodThickness = '';

function loadThickness() {
    apiGet('get_settings')
        .then(response => response.json())
        .then(data => {
            if (data.error || document.activeElement === thicknessInput) return;
            thicknessInput.value = data.thickness;
            lastGoodThickness = String(data.thickness);
        })
        .catch(err => console.error('Failed to load settings:', err));
}

thicknessInput.addEventListener('change', () => {
    const text = thicknessInput.value.trim();

    // Decimal number, not lower than 0. Anything else (empty, negative,
    // text) is never sent: the last known good value is put back instead.
    const value = Number(text);
    if (text === '' || !Number.isFinite(value) || value < 0) {
        thicknessInput.value = lastGoodThickness;
        return;
    }
    thicknessInput.value = String(value);

    apiPost('set_settings', { key: 'thickness', value: String(value) })
        .then(r => r.text())
        .then(result => {
            if (result === 'OK') {
                lastGoodThickness = String(value);
            } else {
                console.error('Failed to save thickness:', result);
                thicknessInput.value = lastGoodThickness;
            }
        })
        .catch(err => {
            console.error('Save thickness failed:', err);
            thicknessInput.value = lastGoodThickness;
        });
});

loadThickness();

// ---------------------------------------------------------------
// Download log
// ---------------------------------------------------------------
document.getElementById('download-btn').addEventListener('click', () => {
    const blob = new Blob([logContent.textContent], { type: 'text/plain' });
    const url = URL.createObjectURL(blob);

    const now = new Date();
    const pad = (n) => String(n).padStart(2, '0');
    const timestamp = `${now.getFullYear()}-${pad(now.getMonth() + 1)}-${pad(now.getDate())}_${pad(now.getHours())}${pad(now.getMinutes())}${pad(now.getSeconds())}`;

    const a = document.createElement('a');
    a.href = url;
    a.download = `machine_log_${timestamp}.log`;
    a.click();

    setTimeout(() => URL.revokeObjectURL(url), 1000);
});
