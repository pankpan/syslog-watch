<?php
declare(strict_types=1);

$logFile = '/var/log/syslog-web.log';
$initialLines = 300;
$maxReadBytes = 524288;

function json_response(array $payload, int $status = 200): never
{
    http_response_code($status);
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
    echo json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}

function normalize_line(string $line): string
{
    return rtrim($line, "\r\n");
}

function tail_lines(string $file, int $lineCount): array
{
    $handle = @fopen($file, 'rb');
    if ($handle === false) {
        json_response(['ok' => false, 'error' => '無法讀取 log 檔案。'], 500);
    }

    $stat = fstat($handle);
    $size = (int) ($stat['size'] ?? 0);
    if ($size === 0) {
        fclose($handle);
        return ['lines' => [], 'offset' => 0, 'inode' => (int) ($stat['ino'] ?? 0), 'size' => 0];
    }

    $buffer = '';
    $position = $size;
    $chunkSize = 8192;
    $newlines = 0;

    while ($position > 0 && $newlines <= $lineCount) {
        $readSize = min($chunkSize, $position);
        $position -= $readSize;
        fseek($handle, $position);
        $chunk = fread($handle, $readSize);
        if ($chunk === false) {
            fclose($handle);
            json_response(['ok' => false, 'error' => '讀取 log 檔案失敗。'], 500);
        }
        $buffer = $chunk . $buffer;
        $newlines += substr_count($chunk, "\n");
    }

    fclose($handle);
    $lines = preg_split('/\r\n|\n|\r/', $buffer);
    if ($lines === false) {
        $lines = [];
    }
    if (end($lines) === '') {
        array_pop($lines);
    }

    return [
        'lines' => array_map('normalize_line', array_slice($lines, -$lineCount)),
        'offset' => $size,
        'inode' => (int) ($stat['ino'] ?? 0),
        'size' => $size,
    ];
}

function read_from_offset(string $file, int $offset, int $knownInode, int $maxReadBytes): array
{
    clearstatcache(true, $file);
    $stat = @stat($file);
    if ($stat === false) {
        json_response(['ok' => false, 'error' => '找不到 log 檔案。'], 404);
    }

    $size = (int) $stat['size'];
    $inode = (int) ($stat['ino'] ?? 0);
    $rotated = ($knownInode > 0 && $inode !== $knownInode) || $offset > $size;
    if ($rotated) {
        $offset = 0;
    }

    if ($offset === $size) {
        return [
            'lines' => [],
            'offset' => $offset,
            'inode' => $inode,
            'size' => $size,
            'rotated' => $rotated,
            'truncated' => false,
        ];
    }

    $bytesToRead = min($maxReadBytes, $size - $offset);
    $handle = @fopen($file, 'rb');
    if ($handle === false) {
        json_response(['ok' => false, 'error' => '無法讀取 log 檔案。'], 500);
    }

    fseek($handle, $offset);
    $data = fread($handle, $bytesToRead);
    fclose($handle);

    if ($data === false) {
        json_response(['ok' => false, 'error' => '讀取 log 檔案失敗。'], 500);
    }

    $newOffset = $offset + strlen($data);
    $lines = preg_split('/\r\n|\n|\r/', $data);
    if ($lines === false) {
        $lines = [];
    }
    $lastLine = end($lines);
    if ($lastLine !== false && $lastLine !== '' && !preg_match('/(\r\n|\n|\r)\z/', $data)) {
        $newOffset -= strlen((string) $lastLine);
        array_pop($lines);
    }

    return [
        'lines' => array_map('normalize_line', array_values(array_filter($lines, static fn (string $line): bool => $line !== ''))),
        'offset' => $newOffset,
        'inode' => $inode,
        'size' => $size,
        'rotated' => $rotated,
        'truncated' => $newOffset < $size,
    ];
}

if (isset($_GET['api'])) {
    if ($_GET['api'] === 'tail') {
        json_response(['ok' => true] + tail_lines($logFile, $initialLines));
    }

    if ($_GET['api'] === 'poll') {
        $offset = max(0, (int) ($_GET['offset'] ?? 0));
        $inode = max(0, (int) ($_GET['inode'] ?? 0));
        json_response(['ok' => true] + read_from_offset($logFile, $offset, $inode, $maxReadBytes));
    }

    json_response(['ok' => false, 'error' => '未知的 API。'], 400);
}
?>
<!doctype html>
<html lang="zh-Hant">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Syslog 監控</title>
    <style>
        :root {
            color-scheme: dark;
            --bg: #101316;
            --panel: #181d21;
            --line: #2c343a;
            --text: #d8dee4;
            --muted: #8b949e;
            --accent: #39a2ae;
            --warn: #d29922;
            --error: #f85149;
        }

        * {
            box-sizing: border-box;
        }

        body {
            margin: 0;
            background: var(--bg);
            color: var(--text);
            font: 14px/1.5 system-ui, -apple-system, BlinkMacSystemFont, "Segoe UI", sans-serif;
        }

        .toolbar {
            position: sticky;
            top: 0;
            z-index: 2;
            display: grid;
            grid-template-columns: minmax(180px, 1fr) auto auto auto;
            gap: 10px;
            align-items: center;
            padding: 12px;
            background: var(--panel);
            border-bottom: 1px solid var(--line);
        }

        .filter {
            width: 100%;
            min-width: 0;
            padding: 10px 12px;
            border: 1px solid var(--line);
            border-radius: 6px;
            background: #0d1117;
            color: var(--text);
            font: inherit;
            outline: none;
        }

        .filter:focus {
            border-color: var(--accent);
        }

        .status {
            white-space: nowrap;
            color: var(--muted);
            font-size: 13px;
        }

        .dot {
            display: inline-block;
            width: 8px;
            height: 8px;
            margin-right: 6px;
            border-radius: 50%;
            background: var(--accent);
        }

        .dot.error {
            background: var(--error);
        }

        button {
            border: 1px solid var(--line);
            border-radius: 6px;
            background: #20262b;
            color: var(--text);
            padding: 9px 12px;
            font: inherit;
            cursor: pointer;
        }

        button:hover {
            border-color: var(--accent);
        }

        .log {
            height: calc(100vh - 59px);
            overflow: auto;
            padding: 10px 12px 24px;
            font: 13px/1.45 ui-monospace, SFMono-Regular, Menlo, Consolas, "Liberation Mono", monospace;
            tab-size: 4;
        }

        .row {
            margin: 0;
            padding: 1px 0;
            white-space: pre-wrap;
            overflow-wrap: anywhere;
            border-bottom: 1px solid rgba(255, 255, 255, 0.025);
        }

        .row.hidden {
            display: none;
        }

        .row.mark {
            color: #ffdf7e;
        }

        .empty {
            color: var(--muted);
            padding: 28px 12px;
            text-align: center;
        }

        @media (max-width: 720px) {
            .toolbar {
                grid-template-columns: 1fr auto;
            }

            .status {
                grid-column: 1 / -1;
            }
        }
    </style>
</head>
<body>
    <div class="toolbar">
        <input id="filter" class="filter" type="search" autocomplete="off" placeholder="輸入字串過濾目前畫面上的 syslog">
        <button id="follow" type="button">自動捲動</button>
        <button id="clear" type="button">清空畫面</button>
        <div id="status" class="status"><span class="dot"></span>連線中</div>
    </div>

    <main id="log" class="log" aria-live="polite">
        <div id="empty" class="empty">載入中...</div>
    </main>

    <script>
        const MAX_ROWS = 3000;
        const POLL_MS = 1000;
        const FAST_POLL_MS = 100;
        const REQUEST_TIMEOUT_MS = 10000;

        const logEl = document.getElementById('log');
        const emptyEl = document.getElementById('empty');
        const filterEl = document.getElementById('filter');
        const statusEl = document.getElementById('status');
        const followBtn = document.getElementById('follow');
        const clearBtn = document.getElementById('clear');

        let offset = 0;
        let inode = 0;
        let follow = true;
        let pending = false;
        let loaded = false;
        let nextDelay = POLL_MS;

        function setStatus(text, isError = false) {
            statusEl.innerHTML = `<span class="dot${isError ? ' error' : ''}"></span>${text}`;
        }

        function isNearBottom() {
            return logEl.scrollHeight - logEl.scrollTop - logEl.clientHeight < 80;
        }

        function currentFilter() {
            return filterEl.value.trim().toLowerCase();
        }

        function applyFilterToRow(row, needle = currentFilter()) {
            const matched = needle === '' || row.dataset.text.includes(needle);
            row.classList.toggle('hidden', !matched);
            row.classList.toggle('mark', needle !== '' && matched);
        }

        function applyFilter() {
            const needle = currentFilter();
            for (const row of logEl.querySelectorAll('.row')) {
                applyFilterToRow(row, needle);
            }
            updateEmpty();
        }

        function updateEmpty() {
            const rows = logEl.querySelectorAll('.row');
            const visible = logEl.querySelector('.row:not(.hidden)');
            emptyEl.hidden = rows.length > 0 && visible !== null;
            if (!emptyEl.hidden && loaded) {
                emptyEl.textContent = currentFilter() ? '沒有符合過濾條件的 syslog。' : '目前沒有 syslog。';
            }
        }

        function appendLines(lines) {
            if (!Array.isArray(lines) || lines.length === 0) {
                updateEmpty();
                return;
            }

            const shouldStick = follow || isNearBottom();
            const needle = currentFilter();
            const fragment = document.createDocumentFragment();

            for (const line of lines) {
                const row = document.createElement('pre');
                row.className = 'row';
                row.textContent = line;
                row.dataset.text = String(line).toLowerCase();
                applyFilterToRow(row, needle);
                fragment.appendChild(row);
            }

            logEl.appendChild(fragment);

            const rows = logEl.querySelectorAll('.row');
            const excess = rows.length - MAX_ROWS;
            for (let i = 0; i < excess; i += 1) {
                rows[i].remove();
            }

            updateEmpty();
            if (shouldStick) {
                logEl.scrollTop = logEl.scrollHeight;
            }
        }

        async function fetchJson(url) {
            const controller = new AbortController();
            const timer = window.setTimeout(() => controller.abort(), REQUEST_TIMEOUT_MS);
            try {
                const response = await fetch(url, {
                    signal: controller.signal,
                    cache: 'no-store',
                    headers: { 'Accept': 'application/json' }
                });
                const data = await response.json();
                if (!response.ok || !data.ok) {
                    throw new Error(data.error || `HTTP ${response.status}`);
                }
                return data;
            } finally {
                window.clearTimeout(timer);
            }
        }

        async function loadInitial() {
            try {
                const data = await fetchJson('?api=tail');
                offset = data.offset || 0;
                inode = data.inode || 0;
                loaded = true;
                emptyEl.textContent = '目前沒有 syslog。';
                appendLines(data.lines || []);
                setStatus(`已連線，保留最近 ${MAX_ROWS} 行`);
            } catch (error) {
                loaded = true;
                emptyEl.textContent = error.message;
                setStatus(error.message, true);
            }
        }

        async function poll() {
            if (pending) {
                return;
            }

            pending = true;
            try {
                const data = await fetchJson(`?api=poll&offset=${encodeURIComponent(offset)}&inode=${encodeURIComponent(inode)}`);
                offset = data.offset || 0;
                inode = data.inode || 0;
                if (data.rotated) {
                    appendLines(['--- log 檔案已輪替或截斷，從目前檔案重新讀取 ---']);
                }
                appendLines(data.lines || []);
                setStatus(`已連線，檔案大小 ${Number(data.size || 0).toLocaleString()} bytes`);
                nextDelay = data.truncated ? FAST_POLL_MS : (document.hidden ? POLL_MS * 5 : POLL_MS);
            } catch (error) {
                setStatus(error.message, true);
                nextDelay = document.hidden ? POLL_MS * 10 : POLL_MS * 3;
            } finally {
                pending = false;
                window.setTimeout(poll, nextDelay);
            }
        }

        filterEl.addEventListener('input', applyFilter);

        followBtn.addEventListener('click', () => {
            follow = !follow;
            followBtn.textContent = follow ? '自動捲動' : '停止捲動';
            if (follow) {
                logEl.scrollTop = logEl.scrollHeight;
            }
        });

        clearBtn.addEventListener('click', () => {
            for (const row of logEl.querySelectorAll('.row')) {
                row.remove();
            }
            updateEmpty();
        });

        loadInitial().finally(() => {
            window.setTimeout(poll, POLL_MS);
        });
    </script>
</body>
</html>
