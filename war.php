<?php
/**
 * workervps/war.php ā€” Worker VPS script tunggal untuk GoPay WDP War.
 *
 * Konsep:
 *   - Normal (10 VPS)  : isi 1 baris `userId|zoneId` di user_server_wdp.txt per VPS.
 *   - Fallback (1 PC)  : isi sampai 10 baris `userId|zoneId` di user_server_wdp.txt.
 *   - Jeda inquiry diatur melalui DEFAULT_INQUIRY_GAP_MS (default 300 ms).
 *
 * File input (satu folder dengan war.php):
 *   - waktu.txt           : jam target WIB (HH:MM atau HH:MM:SS[.mmm])
 *   - lead.txt            : offset ms (negatif = sebelum target, positif = setelah)
 *   - user_server_wdp.txt : daftar akun `userId|zoneId` (atau `userId:zoneId`)
 *
 * Konfigurasi Cloudflare Token API:
 *   - Jangan hardcode secret produksi di file ini.
 *   - Set URL via env `MASTER_URL` atau `--url` bila perlu.
 *   - Default: https://wdp.mysuperapps.my.id (mastervps/cloudflare-api).
 *
 * Default eksekusi LIVE langsung; gunakan --dry-run untuk validasi input lokal tanpa panggilan API.
 *
 * Setelah inquiry sukses (orderId), worker melanjutkan otomatis:
 *   POST /games/v1/order/payment -> txnId -> poll GET /games/v1/transaction/{txnId}
 *   lalu tulis transaksi_url.txt, deeplinks.txt, dan order_ids.txt
 *   (format uid|zone|orderId|payUrl). Gunakan --no-pay untuk melewati payment.
 */

if (php_sapi_name() !== 'cli') {
    die("Script ini hanya boleh dijalankan via CLI\n");
}

date_default_timezone_set('Asia/Jakarta');
set_time_limit(0);
error_reporting(E_ALL & ~E_DEPRECATED);

// ======================================================================
// KONFIGURASI DEFAULT (tanpa hardcoded secret produksi)
// ======================================================================
const WORKER_VERSION               = '2.5.5';
const DEFAULT_INQUIRY_GAP_MS       = 300;   // Jeda antar awal inquiry (ms); 0 = batch paralel
const DEFAULT_MASTER_URL           = 'https://wdp.mysuperapps.my.id';
const DEFAULT_VOUCHER              = 'WARWDPGG';
const DEFAULT_PRODUCT_ID           = 19;
const DEFAULT_PRODUCT_ITEM_ID      = 366;
const DEFAULT_PAYMENT_CHANNEL      = 73;
const DEFAULT_PHONE_NUMBER         = '628783219212';

const PAYMENT_CONNECT_TO_MS        = 2200;
const PAYMENT_TIMEOUT_MS           = 5200;
const TRANSACTION_POLL_DELAYS_MS   = [90, 120, 160, 220, 300, 420, 560, 750, 950];

const DEFAULT_PRE_MINT_MS          = 55000; // T - 55s: mulai satu klaim batch sebelum target
const DEFAULT_TOKEN_TIMEOUT_MS     = 100000; // Batas timeout koneksi long poll /v1/claim
const STOCK_WAIT_TIMEOUT_MS        = 90000; // Maksimal menunggu stok kosong sejak mulai klaim
const DEFAULT_MAX_TOKEN_AGE_MS     = 90000; // Batas maks waktu sejak klaim sampai fire; API global tidak memberi mintedAt
const DEFAULT_MAX_LATE_MS          = 150;   // Batas keterlambatan maks tepat sebelum executePreparedHandles()
const DEFAULT_WARMUP_LEAD_MS       = 2500;  // T - 2.5s warm TLS pool ke gopay.co.id
const CLAIM_RESPONSE_MARGIN_MS     = 300;   // Ruang untuk respons API tiba sebelum pemanasan koneksi
const DEFAULT_PREPARE_LEAD_MS      = 900;   // T - 0.9s siapkan handle cURL

const MIN_TOKEN_LENGTH        = 50;

// Classic CLI: terminal berwarna, loghasil.txt tetap teks polos.
function startWorkerLog(): void {
    $GLOBALS['WORKER_LOG_STARTED'] = formatWallTime4();
    $GLOBALS['WORKER_LOG_METRICS'] = [];
    $logHandle = @fopen(__DIR__ . '/loghasil.txt', 'w');
    $GLOBALS['WORKER_LOG_HANDLE'] = $logHandle ?: null;
    if (!$logHandle) {
        workerStderr('[WARN] Tidak bisa buka loghasil.txt untuk tulis. Lanjut tanpa logging file.');
    }
    // Tetap tangkap output echo biasa, misalnya --help dan --version.
    ob_start(static function (string $buffer): string {
        workerWriteFile($buffer);
        return $buffer;
    }, 1);
    ob_implicit_flush(true);
    register_shutdown_function(static function (): void {
        if (ob_get_level() > 0) @ob_end_flush();
        $handle = $GLOBALS['WORKER_LOG_HANDLE'] ?? null;
        if (is_resource($handle)) {
            fclose($handle);
            $GLOBALS['WORKER_LOG_HANDLE'] = null;
        }
    });
}

function workerCleanText(string $value): string {
    // Buang escape/control characters dari pesan eksternal; pertahankan newline.
    $value = (string) preg_replace('/\x1b\[[0-?]*[ -\/]*[@-~]/', '', $value);
    return (string) preg_replace('/[\x00-\x09\x0B-\x1F\x7F]/', '', $value);
}

function workerWriteFile(string $plain): void {
    $handle = $GLOBALS['WORKER_LOG_HANDLE'] ?? null;
    if (is_resource($handle) && $plain !== '') {
        fwrite($handle, workerCleanText($plain));
        fflush($handle);
    }
}

function workerColorEnabled($stream): bool {
    return getenv('NO_COLOR') === false && getenv('TERM') !== 'dumb'
        && function_exists('stream_isatty') && stream_isatty($stream);
}

function workerOutput(string $plain, ?string $color = null, bool $stderr = false): void {
    $plain = workerCleanText($plain);
    workerWriteFile($plain);
    $stream = $stderr ? STDERR : STDOUT;
    if ($color !== null && workerColorEnabled($stream)) {
        fwrite($stream, "\033[{$color}m" . $plain . "\033[0m");
    } else {
        fwrite($stream, $plain);
    }
}

function workerStatusColor(string $status): string {
    return [
        'INIT' => '36', 'INFO' => '36', 'CLOCK' => '36', 'SEND' => '36',
        'OK' => '32', 'READY' => '32', 'SAVE' => '32', 'DONE' => '32',
        'WAIT' => '33', 'WARN' => '33', 'RETRY' => '33', 'TOKEN' => '35',
        'FAIL' => '31', 'FATAL' => '31', 'SKIP' => '90', 'TLS' => '32',
        'PAY' => '36',
    ][$status] ?? '36';
}

function workerEmitLine(string $status, string $message, ?string $timestamp = null, bool $stderr = false): void {
    $stamp = '[' . ($timestamp ?? formatWallTime4()) . ']';
    $label = sprintf('[%-5s]', $status);
    $message = workerCleanText($message);
    $message = str_replace("\n", "\n" . str_repeat(' ', strlen($stamp . ' ' . $label . ' ')), trim($message));
    $plain = "{$stamp} {$label} {$message}\n";
    workerWriteFile($plain);
    $stream = $stderr ? STDERR : STDOUT;
    if (workerColorEnabled($stream)) {
        $color = workerStatusColor($status);
        $body = in_array($status, ['FAIL', 'FATAL'], true) ? "\033[{$color}m{$message}\033[0m" : $message;
        fwrite($stream, "\033[90m{$stamp}\033[0m \033[{$color}m{$label}\033[0m {$body}\n");
    } else {
        fwrite($stream, $plain);
    }
}

function workerStderr(string $message): void {
    $status = preg_match('/^\[FATAL\]/', trim($message)) ? 'FATAL' : 'WARN';
    $message = (string) preg_replace('/^\[(?:FATAL|WARN)\]\s*/', '', trim($message));
    workerEmitLine($status, $message, null, true);
}

function workerField(string $label, string $value, ?string $color = null): void {
    workerOutput(sprintf("  %-14s: %s\n", $label, str_replace("\n", ' ', $value)), $color);
}

function workerHeader(string $workerId, string $masterUrl, string $mode, array $orders, int $targetEpochMs, int $leadMs, bool $dryRun): void {
    $GLOBALS['WORKER_MASTER_URL'] = $masterUrl;
    $rule = str_repeat('=', 60);
    workerOutput($rule . "\n  WAR.PHP v" . WORKER_VERSION . " | WORKER VPS\n" . $rule . "\n", '36');
    workerField('Date', date('d-m-Y'));
    workerField('Worker', $workerId);
    workerField('Master', $masterUrl);
    workerField('Mode', $mode . ($dryRun ? ' | DRY-RUN' : ''));
    workerField('Account', (string) count($orders), '33');
    workerField('Target', formatWibMs($targetEpochMs), '36');
    workerField('Epoch', (string) $targetEpochMs);
    workerField('Lead', sprintf('%+d ms', $leadMs));
    workerField('Inquiry gap', DEFAULT_INQUIRY_GAP_MS . ' ms');
    workerOutput(str_repeat('-', 60) . "\n\n", '90');
    workerEmitLine('INIT', 'Worker started', $GLOBALS['WORKER_LOG_STARTED'] ?? null);
    $GLOBALS['WORKER_LOG_HEADER'] = true;
}

function workerSummarySection(string $title): void {
    workerOutput("\n  {$title}\n", '36');
    workerOutput('  ' . str_repeat('-', 58) . "\n", '90');
}

function workerLogSummary(array $orders, array $latest, int $totalRequests, string $payment): void {
    $success = 0;
    $failed = 0;
    foreach ($latest as $r) {
        if ($r['verdict'] === 'success') $success++;
        elseif ($r['verdict'] !== 'not_sent') $failed++;
    }
    $rule = str_repeat('=', 60);
    workerOutput("\n{$rule}\n  SESSION SUMMARY\n{$rule}\n", '36');

    workerSummarySection('CONNECTION');
    $metrics = $GLOBALS['WORKER_LOG_METRICS'] ?? [];
    workerField('Token API', (string) ($GLOBALS['WORKER_MASTER_URL'] ?? DEFAULT_MASTER_URL));
    $tls = isset($metrics['tlsMs']) ? sprintf('%.1f ms', $metrics['tlsMs']) : 'N/A';
    if (isset($metrics['tlsHttp']) && ($metrics['tlsHttp'] < 200 || $metrics['tlsHttp'] >= 300)) {
        $tls .= ' (HTTP ' . $metrics['tlsHttp'] . ')';
    }
    workerField('TLS Warmup', $tls);

    workerSummarySection('REQUEST RESULT');
    workerField('Total Request', (string) $totalRequests);
    workerField('Total Account', (string) count($orders));
    workerField('Success', (string) $success, '32');
    workerField('Failed', (string) $failed, $failed ? '31' : '90');
    workerField('Not processed', (string) (count($orders) - $success - $failed));
    workerField('Payment', $payment);

    workerSummarySection('ACCOUNT RESULT');
    $labels = ['success'=>'ORDER CREATED', 'stop'=>'VOUCHER OUT OF STOCK', 'captcha'=>'CAPTCHA ERROR',
        'suspicious'=>'HTTP 429', 'skip_user'=>'ALREADY REDEEMED / LIMIT', 'user_invalid'=>'INVALID USER',
        'bad_request'=>'BAD REQUEST', 'network'=>'NETWORK ERROR', 'unknown'=>'UNKNOWN',
        'not_sent'=>'NOT PROCESSED'];
    if (count($orders) === 1) {
        $order = $orders[0];
        workerField('User ID', (string) $order['userId'], '33');
        workerField('Server ID', (string) $order['zoneId'], '33');
        $r = $latest[$order['userId'] . '|' . $order['zoneId']] ?? null;
        if ($r === null) {
            workerField('HTTP Status', 'N/A');
            workerField('Result', 'NOT PROCESSED', '90');
        } else {
            $color = $r['verdict'] === 'success' ? '32' : '31';
            workerField('HTTP Status', (string) $r['status'], $color);
            workerField('Result', $labels[$r['verdict']] ?? strtoupper($r['verdict']), $color);
            if ($r['msg'] !== '') workerField('Message', $r['msg']);
            if (!empty($r['orderId'])) workerField('Order ID', (string) $r['orderId']);
        }
    } else {
        $rows = [];
        $widths = [2, 7, 6, 4];
        foreach ($orders as $i => $order) {
            $r = $latest[$order['userId'] . '|' . $order['zoneId']] ?? null;
            $row = [sprintf('%02d', $i + 1), (string) $order['userId'], (string) $order['zoneId'],
                $r === null ? 'N/A' : (string) $r['status'],
                $r === null ? 'NOT PROCESSED' : ($labels[$r['verdict']] ?? strtoupper($r['verdict']))];
            for ($j = 0; $j < 4; $j++) $widths[$j] = max($widths[$j], strlen($row[$j]));
            $rows[] = [$row, $r];
        }
        $fmt = '  %-' . $widths[0] . 's  %-' . $widths[1] . 's  %-' . $widths[2]
            . 's  %-' . $widths[3] . 's  %s' . "\n";
        workerOutput(sprintf($fmt, 'NO', 'USER ID', 'SERVER', 'HTTP', 'RESULT'), '36');
        foreach ($rows as [$row, $r]) {
            $color = $r === null ? '90' : ($r['verdict'] === 'success' ? '32' : '31');
            // Warna hanya tampilan terminal; isi tabel pada loghasil.txt identik.
            workerOutput(sprintf($fmt, ...$row), $color);
        }
        // Pertahankan informasi detail hasil tanpa memperlebar tabel utama.
        foreach ($rows as [$row, $r]) {
            if ($r === null || ($r['msg'] === '' && empty($r['orderId']))) continue;
            $detail = [];
            if ($r['msg'] !== '') $detail[] = 'Message: ' . str_replace("\n", ' ', $r['msg']);
            if (!empty($r['orderId'])) $detail[] = 'Order ID: ' . $r['orderId'];
            workerOutput('  [' . $row[1] . '|' . $row[2] . '] ' . implode(' | ', $detail) . "\n");
        }
    }
    workerOutput("\n");
    workerField('Finished', formatWallTime4() . ' WIB');
    workerOutput($rule . "\n", '36');
}

// ======================================================================
// HELPER CLI & WAKTU
// ======================================================================
function argVal(array $argv, string $name, $default = null) {
    $prefix = '--' . $name;
    foreach ($argv as $i => $a) {
        if ($a === $prefix && isset($argv[$i + 1]) && strpos($argv[$i + 1], '--') !== 0) {
            return $argv[$i + 1];
        }
        if (strpos($a, $prefix . '=') === 0) {
            return substr($a, strlen($prefix) + 1);
        }
    }
    return $default;
}

function flagSet(array $argv, string $name): bool {
    return in_array('--' . $name, $argv, true);
}

function nowMs(): int {
    return (int) round(microtime(true) * 1000);
}

function formatWallTime4(?float $timestamp = null): string {
    $ticks = (int) round(($timestamp ?? microtime(true)) * 10000);
    return date('H:i:s', intdiv($ticks, 10000))
        . '.' . sprintf('%04d', $ticks % 10000);
}

function workerLine(string $message, ?string $timestamp = null, ?string $status = null): void {
    if ($status === null) {
        $status = 'INFO';
        if (strpos($message, 'Ready master') === 0 || strpos($message, 'Token siap') === 0) $status = 'OK';
        elseif (strpos($message, 'Selisih jam') === 0) $status = strpos($message, 'melebihi') !== false || strpos($message, 'belum tersedia') !== false || strpos($message, 'melampaui') !== false ? 'WARN' : 'CLOCK';
        elseif (strpos($message, 'Menunggu') === 0) $status = 'WAIT';
        elseif (strpos($message, 'Token API belum siap') === 0) $status = 'WARN';
        elseif (strpos($message, 'Meminta') === 0) $status = 'TOKEN';
        elseif (preg_match('/^Pemanasan koneksi: HTTP (\d+)/', $message, $m)) $status = (int)$m[1] >= 200 && (int)$m[1] < 300 ? 'TLS' : 'WARN';
        elseif (strpos($message, 'Siap ') === 0) $status = 'READY';
        elseif (strpos($message, 'Mengirim ') === 0) $status = 'SEND';
        elseif (strpos($message, 'Retry ') === 0 || strpos($message, 'ulang 1x') !== false) $status = 'RETRY';
        elseif (strpos($message, 'Hasil disimpan') === 0) $status = 'SAVE';
        elseif (strpos($message, 'dilewati') !== false) $status = 'SKIP';
        elseif (strpos($message, 'Mode --dry-run') === 0) $status = 'SKIP';
        elseif (strpos($message, 'Payment ') === 0 || strpos($message, 'Memulai payment') === 0) $status = 'PAY';
    }
    workerEmitLine($status, $message, $timestamp);
}

function formatWibMs(int $epochMs): string {
    $sec = intdiv($epochMs, 1000);
    $ms  = $epochMs % 1000;
    if ($ms < 0) {
        $sec -= 1;
        $ms += 1000;
    }
    return (new DateTimeImmutable('@' . $sec))
        ->setTimezone(new DateTimeZone('Asia/Jakarta'))
        ->format('Y-m-d H:i:s') . '.' . sprintf('%03d', $ms) . ' WIB';
}

function sleepUntilWallMs(int $targetEpochMs): void {
    while (true) {
        $left = $targetEpochMs - nowMs();
        if ($left <= 0) return;
        if ($left > 60000) usleep(250000);
        elseif ($left > 5000) usleep(50000);
        elseif ($left > 300) usleep((int) min(20000, max(1000, $left * 500)));
        else usleep(500);
    }
}

function printUsage(): void {
    echo "Penggunaan: php war.php [opsi]\n\n";
    echo "Opsi Cloudflare Token API & Keamanan:\n";
    echo "  --url URL              URL Token API (default env MASTER_URL / " . DEFAULT_MASTER_URL . ")\n";
    echo "  --cacert PATH          Custom CA cert PEM untuk HTTPS Token API\n";
    echo "  --allow-insecure-http  Izinkan HTTP non-loopback untuk koneksi privat\n";
    echo "  --worker-id ID         Nama identitas VPS ini (default hostname:pid)\n\n";
    echo "Opsi Jadwal & Data (default baca file .txt di folder yang sama):\n";
    echo "  --at HH:MM[:SS[.mmm]]  Override waktu.txt (WIB)\n";
    echo "  --at-epoch MS          Target absolut epoch ms\n";
    echo "  --lead-ms N            Override lead.txt (negatif=sebelum war, positif=setelah)\n";
    echo "  --orders \"u:z,...\"     Override user_server_wdp.txt\n";
    echo "  --orders-file PATH     Path file order (default ./user_server_wdp.txt)\n";
    echo "  --limit N              Ambil N order pertama saja\n";
    echo "  Jeda inquiry           " . DEFAULT_INQUIRY_GAP_MS . " ms (ubah DEFAULT_INQUIRY_GAP_MS di awal script)\n";
    echo "Opsi Batas Waktu, Jam & Eksekusi:\n";
    echo "  --pre-mint-ms N        Jadwal satu klaim batch sebelum target (default " . DEFAULT_PRE_MINT_MS . ")\n";
    echo "  --token-timeout-ms N   Timeout koneksi klaim batch (default " . DEFAULT_TOKEN_TIMEOUT_MS . ")\n";
    echo "                         API menunggu stok sampai sebelum pemanasan koneksi\n";
    echo "  --max-token-age-ms N   Batas maks waktu sejak klaim sampai fire (default " . DEFAULT_MAX_TOKEN_AGE_MS . ")\n";
    echo "  --max-late-ms N        Batas keterlambatan maks tepat sebelum kirim inquiry (default " . DEFAULT_MAX_LATE_MS . ")\n";
    echo "  --version              Tampilkan versi war.php\n";
    echo "  --voucher CODE         Kode voucher (default " . DEFAULT_VOUCHER . ")\n";
    echo "  --product-item ID      productItemId (default " . DEFAULT_PRODUCT_ITEM_ID . ")\n";
    echo "  --phone-number NUM     Nomor HP payload (default " . DEFAULT_PHONE_NUMBER . ")\n";
    echo "  --xrw STR              Override x-requested-with\n";
    echo "  --no-pay               Jangan lanjut payment setelah orderId\n";
    echo "  --dry-run              Validasi input lokal tanpa panggilan Token API\n";
}

// ======================================================================
// KEAMANAN KONEKSI MASTER VPS
// ======================================================================
function isLoopbackHost(string $host): bool {
    $h = strtolower(trim($host, "[]"));
    return in_array($h, ['127.0.0.1', 'localhost', '::1'], true);
}

function validateMasterConnectionConfig(string $masterUrl, bool $allowInsecureHttp): void {
    $parts = parse_url($masterUrl);
    if (!is_array($parts) || empty($parts['scheme']) || empty($parts['host'])) {
        throw new RuntimeException("URL Token API tidak valid: {$masterUrl}");
    }
    $scheme = strtolower($parts['scheme']);
    if (!in_array($scheme, ['http', 'https'], true)) {
        throw new RuntimeException("Skema URL Token API harus http/https: {$masterUrl}");
    }
    $loopback = isLoopbackHost($parts['host']);

    if (!$loopback) {
        if ($scheme !== 'https' && !$allowInsecureHttp) {
            throw new RuntimeException(
                "Koneksi ke Token API non-loopback ({$parts['host']}) wajib HTTPS agar token dan cookie terenkripsi "
                . "(atau gunakan --allow-insecure-http jika berada di VPN/tunnel privat)."
            );
        }
    }
}

// ======================================================================
// HTTP CLIENT KE MASTER VPS & CURL SHARED POOL
// ======================================================================
function masterHttp(
    string $baseUrl,
    string $path,
    string $method,
    ?array $payload,
    int $timeoutMs = 30000,
    string $caCertPath = ''
): array {
    $timeoutMs = max(200, $timeoutMs);
    $connectTimeoutMs = min(5000, $timeoutMs);

    $ch = curl_init(rtrim($baseUrl, '/') . $path);
    $headers = ['content-type: application/json'];
    $opts = [
        CURLOPT_RETURNTRANSFER    => true,
        CURLOPT_CUSTOMREQUEST     => $method,
        CURLOPT_HTTPHEADER        => $headers,
        CURLOPT_CONNECTTIMEOUT_MS => $connectTimeoutMs,
        CURLOPT_TIMEOUT_MS        => $timeoutMs,
        CURLOPT_NOSIGNAL          => true,
        CURLOPT_FOLLOWLOCATION    => false,
        CURLOPT_SSL_VERIFYPEER    => true,
        CURLOPT_SSL_VERIFYHOST    => 2,
    ];
    if (defined('CURLOPT_PROTOCOLS') && defined('CURLPROTO_HTTP') && defined('CURLPROTO_HTTPS')) {
        $opts[CURLOPT_PROTOCOLS] = CURLPROTO_HTTP | CURLPROTO_HTTPS;
    }
    if ($caCertPath !== '') {
        $opts[CURLOPT_CAINFO] = $caCertPath;
    }
    if ($payload !== null) {
        $opts[CURLOPT_POSTFIELDS] = json_encode($payload, JSON_UNESCAPED_SLASHES);
    }
    curl_setopt_array($ch, $opts);
    $t0   = nowMs();
    $body = curl_exec($ch);
    $t1   = nowMs();
    $code = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $err  = curl_error($ch);
    $json = is_string($body) ? json_decode($body, true) : null;

    return [
        'code'  => $code,
        'body'  => $body,
        'json'  => is_array($json) ? $json : null,
        'error' => $err,
        't0Ms'  => $t0,
        't1Ms'  => $t1,
        'rttMs' => max(0, $t1 - $t0),
    ];
}

function getSharedPool() {
    static $share = null;
    if ($share !== null) return $share;
    if (!function_exists('curl_share_init')) return null;
    $share = curl_share_init();
    if (defined('CURL_LOCK_DATA_DNS'))         curl_share_setopt($share, CURLSHOPT_SHARE, CURL_LOCK_DATA_DNS);
    if (defined('CURL_LOCK_DATA_SSL_SESSION')) curl_share_setopt($share, CURLSHOPT_SHARE, CURL_LOCK_DATA_SSL_SESSION);
    if (defined('CURL_LOCK_DATA_CONNECT'))     curl_share_setopt($share, CURLSHOPT_SHARE, CURL_LOCK_DATA_CONNECT);
    return $share;
}

function warmupGopayTls(array $env, int $budgetMs): void {
    $budgetMs = max(200, min(2000, $budgetMs));
    $ch = curl_init('https://gopay.co.id/');
    $headers = [
        'user-agent: ' . sanitizeHeaderValue((string) ($env['userAgent'] ?? '')),
        'accept: */*',
    ];
    $opts = [
        CURLOPT_NOBODY            => true,
        CURLOPT_RETURNTRANSFER    => true,
        CURLOPT_HTTPHEADER        => $headers,
        CURLOPT_CONNECTTIMEOUT_MS => min(1200, $budgetMs),
        CURLOPT_TIMEOUT_MS        => $budgetMs,
        CURLOPT_NOSIGNAL          => true,
        CURLOPT_FORBID_REUSE      => false,
        CURLOPT_FRESH_CONNECT     => false,
        CURLOPT_TCP_KEEPALIVE     => 1,
        CURLOPT_SSL_VERIFYPEER    => true,
        CURLOPT_SSL_VERIFYHOST    => 2,
    ];
    if (defined('CURL_HTTP_VERSION_2TLS')) {
        $opts[CURLOPT_HTTP_VERSION] = CURL_HTTP_VERSION_2TLS;
    }
    $share = getSharedPool();
    if ($share !== null && defined('CURLOPT_SHARE')) {
        $opts[CURLOPT_SHARE] = $share;
    }
    curl_setopt_array($ch, $opts);
    $t0 = hrtime(true);
    curl_exec($ch);
    $code = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $ms = (hrtime(true) - $t0) / 1_000_000;
    $GLOBALS['WORKER_LOG_METRICS']['tlsMs'] = $ms;
    $GLOBALS['WORKER_LOG_METRICS']['tlsHttp'] = $code;
    workerLine(sprintf('Pemanasan koneksi: HTTP %d (%.1fms)', $code, $ms));
}

// ======================================================================
// PARSE INPUT TXT (user_server_wdp.txt, waktu.txt, lead.txt)
// ======================================================================
function loadOrders(string $ordersText, string $ordersFile, int $limit): array {
    $raw = $ordersText;
    if ($raw === '') {
        if (!is_file($ordersFile)) {
            throw new RuntimeException("File order tidak ditemukan: {$ordersFile}");
        }
        $raw = (string) file_get_contents($ordersFile);
    }
    $orders = [];
    $seen = [];
    foreach (preg_split('/\r?\n/', $raw) ?: [] as $line) {
        $line = trim($line);
        if ($line === '' || $line[0] === '#') continue;
        foreach (explode(',', $line) as $t) {
            $t = trim($t);
            if ($t === '' || $t[0] === '#') continue;
            $parts = strpos($t, '|') !== false ? explode('|', $t) : explode(':', $t);
            $uid  = trim((string) ($parts[0] ?? ''));
            $zone = trim((string) ($parts[1] ?? ''));
            if ($uid === '' || $zone === '') {
                throw new RuntimeException("Format order salah di baris: {$t}");
            }
            $key = "{$uid}|{$zone}";
            if (isset($seen[$key])) continue;
            $seen[$key] = true;
            $orders[] = ['userId' => $uid, 'zoneId' => $zone];
            if (count($orders) > 10) {
                throw new RuntimeException("Maksimal 10 order per worker (saat ini > 10)");
            }
        }
    }
    if ($limit > 0) {
        $orders = array_slice($orders, 0, $limit);
    }
    if (!$orders) {
        throw new RuntimeException("Daftar order kosong");
    }
    return $orders;
}

function loadLeadMs($leadArg, string $leadFile): int {
    if ($leadArg !== null && $leadArg !== '') {
        return (int) $leadArg;
    }
    if (is_file($leadFile)) {
        $val = trim((string) file_get_contents($leadFile));
        if ($val !== '') return (int) $val;
    }
    return 0;
}

function loadTargetEpochMs(string $atArg, $atEpochArg, string $waktuFile, int $leadMs): int {
    if ($atEpochArg !== null && $atEpochArg !== '') {
        return (int) $atEpochArg;
    }
    $at = trim($atArg);
    if ($at === '') {
        if (!is_file($waktuFile)) {
            throw new RuntimeException("File waktu.txt tidak ditemukan: {$waktuFile}");
        }
        $at = trim((string) file_get_contents($waktuFile));
    }
    if (!preg_match('/^(\d{1,2}):(\d{2})(?::(\d{2})(?:\.(\d{1,3}))?)?$/', $at, $m)) {
        throw new RuntimeException("Format waktu salah: {$at} (pakai HH:MM atau HH:MM:SS[.mmm])");
    }
    $hour = (int) $m[1];
    $min  = (int) $m[2];
    $sec  = (int) ($m[3] ?? 0);
    if ($hour > 23 || $min > 59 || $sec > 59) {
        throw new RuntimeException("Nilai jam/menit/detik tidak valid: {$at}");
    }
    $ms = (int) str_pad($m[4] ?? '0', 3, '0', STR_PAD_RIGHT);

    // DateTime::setTime argumen ke-4 adalah MIKRODETIK, bukan milidetik!
    $d = new DateTime('now', new DateTimeZone('Asia/Jakarta'));
    $d->setTime($hour, $min, $sec, $ms * 1000);
    $ep = $d->getTimestamp() * 1000 + $ms;
    if ($ep < nowMs() - 1000) {
        $d->modify('+1 day');
        $ep = $d->getTimestamp() * 1000 + $ms;
    }
    return $ep + $leadMs;
}

// ======================================================================
// CLOCK DRIFT & VALIDASI TOKEN / ENV
// ======================================================================
function sanitizeHeaderValue(string $val): string {
    return str_replace(["\r", "\n", "\0"], '', $val);
}

function validateMintResponse(array $mintData, int $requestedCount): array {
    $tokens = $mintData['tokens'] ?? null;
    if (!is_array($tokens) || count($tokens) < 1 || count($tokens) > $requestedCount) {
        $got = is_array($tokens) ? count($tokens) : 0;
        throw new RuntimeException(
            "Jumlah token dari Token API tidak valid: diminta maksimal {$requestedCount}, diterima {$got}"
        );
    }

    $seen = [];
    foreach ($tokens as $idx => $item) {
        if (!is_array($item) || !isset($item['token']) || !is_string($item['token'])) {
            throw new RuntimeException("Token slot #" . ($idx + 1) . " tidak valid (bukan string)");
        }
        $rawTok = $item['token'];
        if (preg_match('/[\r\n\s\x00-\x1F\x7F]/', $rawTok)) {
            throw new RuntimeException("Token slot #" . ($idx + 1) . " mengandung whitespace/karakter kontrol tidak valid");
        }
        if (strlen($rawTok) < MIN_TOKEN_LENGTH) {
            throw new RuntimeException("Token slot #" . ($idx + 1) . " korup/terpotong (len=" . strlen($rawTok) . ")");
        }
        if (isset($seen[$rawTok])) {
            throw new RuntimeException("Token duplikat terdeteksi di respons Token API (slot #" . ($idx + 1) . ")");
        }
        if (!isset($item['env']) || !is_array($item['env']) || trim((string) ($item['env']['userAgent'] ?? '')) === '') {
            throw new RuntimeException("Browser env token slot #" . ($idx + 1) . " tidak lengkap (userAgent kosong)");
        }
        $seen[$rawTok] = true;
    }
    return $mintData;
}

function assertReadyToFire(
    bool $prepared,
    array $handles,
    array $orders,
    int $targetEpochMs,
    int $fireAtMs,
    int $maxLateMs,
    ?int $tokenClaimedLocalMs = null,
    int $maxTokenAgeMs = DEFAULT_MAX_TOKEN_AGE_MS
): int {
    if (!$prepared || count($handles) !== count($orders) || count($handles) === 0) {
        throw new RuntimeException(
            sprintf(
                "Handle inquiry belum siap saat target tiba (prepared=%s, handles=%d/%d); inquiry dibatalkan tanpa mengirim",
                $prepared ? 'true' : 'false',
                count($handles),
                count($orders)
            )
        );
    }
    if ($tokenClaimedLocalMs !== null && $maxTokenAgeMs > 0) {
        $claimAgeMs = $fireAtMs - $tokenClaimedLocalMs;
        if ($claimAgeMs > $maxTokenAgeMs) {
            throw new RuntimeException(
                sprintf(
                    "Waktu sejak klaim token terlalu lama sebelum kirim (%dms > max-token-age %dms); inquiry dibatalkan tanpa mengirim",
                    $claimAgeMs,
                    $maxTokenAgeMs
                )
            );
        }
    }
    $deltaMs = $fireAtMs - $targetEpochMs;
    if ($deltaMs > $maxLateMs) {
        throw new RuntimeException(
            sprintf(
                "Batas keterlambatan terlewati sebelum kirim (delta %+dms > max-late %dms); inquiry dibatalkan tanpa mengirim",
                $deltaMs,
                $maxLateMs
            )
        );
    }
    return $deltaMs;
}

function prepareAndWaitForTarget(
    array $orders,
    array $tokens,
    array $inquiryCfg,
    int $targetEpochMs,
    int $maxLateMs,
    ?callable $handleBuilder = null,
    ?callable $warmupFn = null
): array {
    $builder = $handleBuilder ?? static function (array $ord, string $tok, array $e, array $cfg) {
        return buildInquiryHandle($ord, $tok, $e, $cfg);
    };
    $warmup = $warmupFn ?? static function (array $e, int $budgetMs): void {
        warmupGopayTls($e, $budgetMs);
    };

    $leftBeforeWaitMs = $targetEpochMs - nowMs();
    if ($leftBeforeWaitMs <= 0) {
        throw new RuntimeException(
            "Target waktu sudah terlewat ({$leftBeforeWaitMs}ms) sebelum persiapan handle; inquiry dibatalkan tanpa mengirim"
        );
    }
    $targetMono = hrtime(true) + ($leftBeforeWaitMs * 1_000_000);

    $warmed   = false;
    $prepared = false;
    $handles  = [];

    while (true) {
        $remNs = $targetMono - hrtime(true);
        if ($remNs <= 0) {
            break;
        }

        $remMs = $remNs / 1_000_000;
        if (!$warmed && $remMs <= DEFAULT_WARMUP_LEAD_MS && $remMs > DEFAULT_PREPARE_LEAD_MS + 250) {
            $warmed = true;
            $budget = (int) floor($remMs - DEFAULT_PREPARE_LEAD_MS - 100);
            if ($budget >= 250) {
                $warmup($tokens[0]['env'], $budget);
            }
            continue;
        }

        if (!$prepared && $remMs <= DEFAULT_PREPARE_LEAD_MS) {
            $tPrep0 = hrtime(true);
            foreach ($orders as $i => $ord) {
                $handles[$i] = $builder($ord, (string) $tokens[$i]['token'], $tokens[$i]['env'], $inquiryCfg);
            }
            $prepared = (count($handles) === count($orders));
            $prepMs = (hrtime(true) - $tPrep0) / 1_000_000;
            workerLine(sprintf(
                'Siap %d request dalam %.2fms; sisa %.1fms ke target',
                count($handles),
                $prepMs,
                ($targetMono - hrtime(true)) / 1_000_000
            ));
            continue;
        }

        if ($remMs > 50) usleep(10000);
        elseif ($remMs > 8) usleep(1500);
    }

    $fireAtMs = nowMs();
    $deltaMs  = assertReadyToFire($prepared, $handles, $orders, $targetEpochMs, $fireAtMs, $maxLateMs);
    return [
        'handles'  => $handles,
        'fireAtMs' => $fireAtMs,
        'deltaMs'  => $deltaMs,
    ];
}

// ======================================================================
// KLAIM TOKEN + ENV DARI CLOUDFLARE TOKEN API
// ======================================================================
function fetchTokensWithDeadline(
    string $masterUrl,
    string $caCertPath,
    int $count,
    int $targetEpochMs,
    int $tokenTimeoutMs = DEFAULT_TOKEN_TIMEOUT_MS
): array {
    $waitMs = min(STOCK_WAIT_TIMEOUT_MS, $targetEpochMs - nowMs() - DEFAULT_WARMUP_LEAD_MS - CLAIM_RESPONSE_MARGIN_MS);
    if ($waitMs <= 0) throw new RuntimeException('Batas aman pemanasan koneksi terlewati sebelum klaim token');
    $r = masterHttp($masterUrl, '/v1/claim', 'POST', [
        'count' => $count, 'waitMs' => $waitMs, 'targetAt' => $targetEpochMs,
        'allowPartial' => true,
    ], max($tokenTimeoutMs, $waitMs + 10000), $caCertPath);
    if ($r['code'] === 409 && ($r['json']['code'] ?? '') === 'STOCK_EMPTY') {
        throw new RuntimeException("Tidak ada token tersedia sampai jadwal pemanasan koneksi; inquiry dibatalkan");
    }
    if ($r['code'] !== 200 || empty($r['json']['ok'])) {
        $detail = $r['error'] ?: ($r['json']['error'] ?? substr((string) $r['body'], 0, 220));
        throw new RuntimeException("Klaim batch /v1/claim gagal: HTTP {$r['code']} {$detail}");
    }
    $data = validateMintResponse($r['json'], $count);
    $claimedAtLocalMs = nowMs();
    foreach ($data['tokens'] as &$item) {
        if ((int) ($item['expiresAt'] ?? 0) <= $targetEpochMs) {
            throw new RuntimeException('Token dari API sudah kedaluwarsa pada target; inquiry dibatalkan');
        }
        $item['claimedAtLocalMs'] = $claimedAtLocalMs;
    }
    unset($item);
    if ($targetEpochMs - nowMs() <= DEFAULT_WARMUP_LEAD_MS) {
        throw new RuntimeException('Token tiba setelah jadwal pemanasan koneksi; inquiry dibatalkan');
    }
    return $data;
}

function buildInquiryHandle(array $order, string $token, array $env, array $cfg) {
    $traceId = bin2hex(random_bytes(16));
    $spanId  = bin2hex(random_bytes(8));
    $xrw     = sanitizeHeaderValue($cfg['xrw'] !== '' ? $cfg['xrw'] : (string) ($env['xRequestedWith'] ?? 'mark.via.gp'));

    $headers = [
        'sec-ch-ua-platform: ' . sanitizeHeaderValue((string) ($env['secChUaPlatform'] ?? '"Android"')),
        'authorization: Bearer undefined',
        'sec-ch-ua: ' . sanitizeHeaderValue((string) ($env['secChUa'] ?? '')),
        'sec-ch-ua-mobile: ' . sanitizeHeaderValue((string) ($env['secChUaMobile'] ?? '?1')),
        'baggage: sentry-environment=production,sentry-release=vQMo5GDY05ylXAQzFup_V,'
            . 'sentry-public_key=3f2904ecef7bc7859d6299eaf817040c,sentry-trace_id=' . $traceId
            . ',sentry_sample_rate=1,sentry-sampled=true',
        'sentry-trace: ' . $traceId . '-' . $spanId . '-1',
        'user-agent: ' . sanitizeHeaderValue((string) ($env['userAgent'] ?? '')),
        'x-captcha-token: ' . sanitizeHeaderValue($token),
        'content-type: application/json',
        'x-client: mobile',
        'accept: */*',
        'origin: ' . sanitizeHeaderValue((string) ($env['origin'] ?? 'https://gopay.co.id')),
        'sec-fetch-site: same-origin',
        'sec-fetch-mode: cors',
        'sec-fetch-dest: empty',
        'referer: ' . sanitizeHeaderValue((string) ($env['referer'] ?? 'https://gopay.co.id/games/mobile-legends-bang-bang')),
        'accept-language: ' . sanitizeHeaderValue((string) ($env['acceptLanguage'] ?? 'en-US,en;q=0.9')),
        'x-timestamp: ' . nowMs(),
        'x-requested-with: ' . $xrw,
        'cookie: ' . sanitizeHeaderValue((string) ($env['cookieHeader'] ?? '')),
    ];

    $payload = [
        'voucher'            => $cfg['voucher'],
        'productId'          => $cfg['productId'],
        'phoneNumber'        => $cfg['phoneNumber'],
        'paymentPhoneNumber' => $cfg['phoneNumber'],
        'productItemId'      => $cfg['productItemId'],
        'paymentChannelId'   => $cfg['paymentChannelId'],
        'referralCode'       => '',
        'data'               => [
            'userId' => $order['userId'],
            'zoneId' => $order['zoneId'],
        ],
    ];

    $ch = curl_init('https://gopay.co.id/games/v1/order/inquiry');
    $opts = [
        CURLOPT_POST              => true,
        CURLOPT_RETURNTRANSFER    => true,
        CURLOPT_HTTPHEADER        => $headers,
        CURLOPT_POSTFIELDS        => json_encode($payload, JSON_UNESCAPED_SLASHES),
        CURLOPT_CONNECTTIMEOUT_MS => 2500,
        CURLOPT_TIMEOUT_MS        => 6000,
        CURLOPT_ENCODING          => 'gzip,deflate',
        CURLOPT_NOSIGNAL          => true,
        CURLOPT_FORBID_REUSE      => false,
        CURLOPT_FRESH_CONNECT     => false,
        CURLOPT_TCP_KEEPALIVE     => 1,
        CURLOPT_SSL_VERIFYPEER    => true,
        CURLOPT_SSL_VERIFYHOST    => 2,
    ];
    if (defined('CURL_HTTP_VERSION_2TLS')) {
        $opts[CURLOPT_HTTP_VERSION] = CURL_HTTP_VERSION_2TLS;
    }
    $share = getSharedPool();
    if ($share !== null && defined('CURLOPT_SHARE')) {
        $opts[CURLOPT_SHARE] = $share;
    }
    curl_setopt_array($ch, $opts);
    // Opsi ini opsional: kegagalan dukungan libcurl tidak boleh menghentikan opsi lain.
    if (defined('CURLOPT_TCP_FASTOPEN')) @curl_setopt($ch, CURLOPT_TCP_FASTOPEN, 1);
    return $ch;
}

function classifyInquiryResult(array $order, int $code, int $errno, ?string $body, string $err): array {
    $j       = is_string($body) ? json_decode($body, true) : null;
    $msg     = is_array($j) ? (string) ($j['message'] ?? $j['errors'][0]['message'] ?? $j['data']['errors'][0]['message'] ?? '') : '';
    $orderId = is_array($j) ? ($j['data']['orderId'] ?? $j['orderId'] ?? null) : null;

    if ($orderId) {
        $verdict = 'success';
    } elseif ($code === 406) {
        $verdict = 'captcha';
    } elseif ($code === 429) {
        $verdict = 'suspicious';
    } elseif (preg_match('/out of stock|sold out|habis|kuota/i', $msg)) {
        $verdict = 'stop';
    } elseif (preg_match('/act_subscrip|subscrip.*(limit|left)|already redeemed|sudah pernah/i', $msg)) {
        $verdict = 'skip_user';
    } elseif ($code === 404 || preg_match('/invalid user|user not found|zone id|role_null/i', $msg)) {
        $verdict = 'user_invalid';
    } elseif ($code === 400) {
        $verdict = 'bad_request';
    } elseif ($errno !== 0 || $code === 0) {
        $verdict = 'network';
    } else {
        $verdict = 'unknown';
    }

    return [
        'userId'  => $order['userId'],
        'zoneId'  => $order['zoneId'],
        'status'  => $code,
        'errno'   => $errno,
        'err'     => $err,
        'orderId' => $orderId,
        'verdict' => $verdict,
        'msg'     => $msg,
    ];
}

function inquiryScheduledAt(int $firstTargetMs, int $index, int $gapMs): int {
    return $firstTargetMs + $index * $gapMs;
}

function executePreparedHandles(
    array $orders,
    array $handles,
    int $firstTargetMs,
    int $gapMs,
    int $maxLateMs,
    array $tokens,
    int $maxTokenAgeMs
): array {
    $mh = curl_multi_init();
    $results = [];
    $active = [];
    $next = 0;
    $count = count($handles);
    $running = 0;

    // Handle yang sudah aktif tetap diproses saat menunggu jadwal berikutnya.
    // Semua jadwal dihitung dari target inquiry pertama, bukan dari respons sebelumnya.
    while ($next < $count || $active) {
        while ($next < $count) {
            $scheduledMs = inquiryScheduledAt($firstTargetMs, $next, $gapMs);
            $now = nowMs();
            if ($now < $scheduledMs) break;

            $i = $next++;
            $token = $tokens[$i];
            $reason = '';
            if ($now - $scheduledMs > $maxLateMs) {
                $reason = 'Batas keterlambatan inquiry terlewati';
            } elseif ((int) ($token['expiresAt'] ?? 0) <= $now) {
                $reason = 'Token kedaluwarsa sebelum jadwal inquiry';
            } elseif ($maxTokenAgeMs > 0 && $now - (int) $token['claimedAtLocalMs'] > $maxTokenAgeMs) {
                $reason = 'Batas umur token terlewati';
            } elseif (curl_multi_add_handle($mh, $handles[$i]) !== CURLM_OK) {
                $reason = 'Gagal menambahkan handle inquiry';
            }

            if ($reason !== '') {
                $results[$i] = classifyInquiryResult($orders[$i], 0, 0, null, $reason);
                $results[$i]['verdict'] = 'not_sent';
                $results[$i]['msg'] = $reason;
                $results[$i]['completedAt'] = formatWallTime4();
                continue;
            }
            $active[$i] = ['ch' => $handles[$i], 'scheduledMs' => $scheduledMs, 'startedAt' => microtime(true)];
        }

        if ($active) {
            do {
                $status = curl_multi_exec($mh, $running);
            } while (defined('CURLM_CALL_MULTI_PERFORM') && $status === CURLM_CALL_MULTI_PERFORM);

            if ($status !== CURLM_OK) {
                foreach ($active as $i => $entry) {
                    $results[$i] = classifyInquiryResult($orders[$i], 0, 0, null, 'cURL multi error ' . $status);
                    $results[$i]['completedAt'] = formatWallTime4();
                    curl_multi_remove_handle($mh, $entry['ch']);
                }
                $active = [];
                // Tidak kirim inquiry baru jika multi handle sudah bermasalah.
                for (; $next < $count; $next++) {
                    $results[$next] = classifyInquiryResult($orders[$next], 0, 0, null, 'cURL multi error');
                    $results[$next]['verdict'] = 'not_sent';
                    $results[$next]['msg'] = 'Batch dihentikan karena cURL multi error';
                    $results[$next]['completedAt'] = formatWallTime4();
                }
                break;
            }

            while ($info = curl_multi_info_read($mh)) {
                if ($info['msg'] !== CURLMSG_DONE) continue;
                $ch = $info['handle'];
                foreach ($active as $i => $entry) {
                    if ($entry['ch'] !== $ch) continue;
                    $body = curl_multi_getcontent($ch);
                    $code = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
                    $errno = (int) $info['result'];
                    $err = curl_error($ch);
                    $results[$i] = classifyInquiryResult($orders[$i], $code, $errno, is_string($body) ? $body : null, $err);
                    $results[$i]['completedAt'] = formatWallTime4();
                    curl_multi_remove_handle($mh, $ch);
                    unset($active[$i]);
                    break;
                }
            }
        }

        // Jangan menunggu respons lama melebihi waktu inquiry berikutnya.
        $waitMs = $next < $count
            ? max(0, min(50, inquiryScheduledAt($firstTargetMs, $next, $gapMs) - nowMs()))
            : 50;
        if ($waitMs === 0) continue;
        if ($active) {
            $sel = curl_multi_select($mh, $waitMs / 1000);
            if ($sel === -1) usleep((int) min(500, $waitMs * 1000));
        } elseif ($next < $count) {
            usleep($waitMs * 1000);
        }
    }
    curl_multi_close($mh);
    ksort($results); // Pertahankan indeks asal agar pasangan order/token tidak berubah.
    return $results;
}

// ======================================================================
// PAYMENT + TRANSACTION POLL (lanjutan setelah orderId)
// ======================================================================
function buildPaymentHandle(array $order, string $orderId, array $env, array $cfg, string $captchaToken): array {
    $traceId = bin2hex(random_bytes(16));
    $spanId  = bin2hex(random_bytes(8));
    $xrw     = sanitizeHeaderValue($cfg['xrw'] !== '' ? $cfg['xrw'] : (string) ($env['xRequestedWith'] ?? 'mark.via.gp'));
    $ref     = substr(hash('sha256', $orderId), 0, 32);

    $headers = [
        'sec-ch-ua-platform: ' . sanitizeHeaderValue((string) ($env['secChUaPlatform'] ?? '"Android"')),
        'authorization: Bearer undefined',
        'sec-ch-ua: ' . sanitizeHeaderValue((string) ($env['secChUa'] ?? '')),
        'sec-ch-ua-mobile: ' . sanitizeHeaderValue((string) ($env['secChUaMobile'] ?? '?1')),
        'baggage: sentry-environment=production,sentry-release=vQMo5GDY05ylXAQzFup_V,'
            . 'sentry-public_key=3f2904ecef7bc7859d6299eaf817040c,sentry-trace_id=' . $traceId
            . ',sentry_sample_rate=1,sentry-sampled=true',
        'sentry-trace: ' . $traceId . '-' . $spanId . '-1',
        'user-agent: ' . sanitizeHeaderValue((string) ($env['userAgent'] ?? '')),
        'content-type: application/json',
        'x-client: mobile',
        'accept: */*',
        'origin: ' . sanitizeHeaderValue((string) ($env['origin'] ?? 'https://gopay.co.id')),
        'sec-fetch-site: same-origin',
        'sec-fetch-mode: cors',
        'sec-fetch-dest: empty',
        'referer: ' . sanitizeHeaderValue((string) ($env['referer'] ?? 'https://gopay.co.id/games/mobile-legends-bang-bang')),
        'accept-language: ' . sanitizeHeaderValue((string) ($env['acceptLanguage'] ?? 'en-US,en;q=0.9')),
        'x-timestamp: ' . nowMs(),
        'x-requested-with: ' . $xrw,
        'cookie: ' . sanitizeHeaderValue((string) ($env['cookieHeader'] ?? '')),
        'x-request-reference: ' . $ref,
        'x-request-id: ' . $ref,
        'idempotency-key: ' . $ref,
    ];
    if ($captchaToken !== '') {
        $headers[] = 'x-captcha-token: ' . sanitizeHeaderValue($captchaToken);
    }

    $body = [
        'orderId'            => $orderId,
        'paymentChannelId'   => $cfg['paymentChannelId'],
        'phoneNumber'        => $cfg['phoneNumber'],
        'paymentPhoneNumber' => '',
        'quantity'           => 1,
        'invoiceUrl'         => 'https://gopay.co.id/games/payment/',
    ];

    $ch = curl_init('https://gopay.co.id/games/v1/order/payment');
    $opts = [
        CURLOPT_POST              => true,
        CURLOPT_RETURNTRANSFER    => true,
        CURLOPT_HTTPHEADER        => $headers,
        CURLOPT_POSTFIELDS        => json_encode($body, JSON_UNESCAPED_SLASHES),
        CURLOPT_CONNECTTIMEOUT_MS => PAYMENT_CONNECT_TO_MS,
        CURLOPT_TIMEOUT_MS        => PAYMENT_TIMEOUT_MS,
        CURLOPT_ENCODING          => 'gzip,deflate',
        CURLOPT_NOSIGNAL          => true,
        CURLOPT_FORBID_REUSE      => false,
        CURLOPT_FRESH_CONNECT     => false,
        CURLOPT_TCP_KEEPALIVE     => 1,
        CURLOPT_SSL_VERIFYPEER    => true,
        CURLOPT_SSL_VERIFYHOST    => 2,
    ];
    if (defined('CURL_HTTP_VERSION_2TLS')) {
        $opts[CURLOPT_HTTP_VERSION] = CURL_HTTP_VERSION_2TLS;
    }
    $share = getSharedPool();
    if ($share !== null && defined('CURLOPT_SHARE')) {
        $opts[CURLOPT_SHARE] = $share;
    }
    curl_setopt_array($ch, $opts);
    if (defined('CURLOPT_TCP_FASTOPEN')) @curl_setopt($ch, CURLOPT_TCP_FASTOPEN, 1);

    return [
        'ch'      => $ch,
        'order'   => $order,
        'orderId' => $orderId,
        'headers' => $headers,
        'body'    => $body,
        'ref'     => $ref,
        'env'     => $env,
        'token'   => $captchaToken,
    ];
}

function executePaymentItems(array $items): array {
    $mh = curl_multi_init();
    foreach ($items as $item) {
        curl_multi_add_handle($mh, $item['ch']);
    }
    $startedAt = microtime(true);
    do {
        $status = curl_multi_exec($mh, $running);
        if ($running > 0) {
            $sel = curl_multi_select($mh, 0.05);
            if ($sel === -1) usleep(500);
        }
    } while ($running > 0 && $status === CURLM_OK);

    $out = [];
    foreach ($items as $i => $item) {
        $ch = $item['ch'];
        $body = curl_multi_getcontent($ch);
        $totalSec = (float) curl_getinfo($ch, CURLINFO_TOTAL_TIME);
        $out[$i] = [
            'code'  => (int) curl_getinfo($ch, CURLINFO_HTTP_CODE),
            'body'  => is_string($body) ? $body : '',
            'errno' => curl_errno($ch),
            'err'   => curl_error($ch),
            'completedAt' => formatWallTime4($totalSec > 0 ? $startedAt + $totalSec : microtime(true)),
        ];
        curl_multi_remove_handle($mh, $ch);
    }
    curl_multi_close($mh);
    return $out;
}

function paymentTransactionId(array $response): ?string {
    $data = $response['data'] ?? null;
    $candidates = is_array($data)
        ? [$data['txnId'] ?? null, $data['id'] ?? null, $response['txnId'] ?? null]
        : [$data, $response['txnId'] ?? null];
    foreach ($candidates as $candidate) {
        if (!is_string($candidate) && !is_int($candidate)) continue;
        $txnId = trim((string) $candidate);
        if ($txnId !== '' && !preg_match('/[\x00-\x1F\x7F|]/', $txnId)) return $txnId;
    }
    return null;
}

function paymentUrlFromTransaction(array $transaction): ?string {
    $actions = [$transaction['actionPayment'] ?? null, $transaction['data']['actionPayment'] ?? null];
    foreach ($actions as $action) {
        if (!is_array($action)) continue;
        foreach (['paymentDirect', 'deeplinkRedirect'] as $key) {
            $value = $action[$key] ?? null;
            if (is_string($value) && trim($value) !== '') return trim($value);
        }
    }
    return null;
}

function fetchTransactionUntilReady(string $txnId, array $headers): ?array {
    $url = 'https://gopay.co.id/games/v1/transaction/' . rawurlencode($txnId);
    $delays = TRANSACTION_POLL_DELAYS_MS;
    $last = count($delays) - 1;
    foreach ($delays as $i => $delayMs) {
        $ch = curl_init($url);
        $opts = [
            CURLOPT_HTTPGET           => true,
            CURLOPT_RETURNTRANSFER    => true,
            CURLOPT_HTTPHEADER        => $headers,
            CURLOPT_CONNECTTIMEOUT_MS => 1500,
            CURLOPT_TIMEOUT_MS        => 3500,
            CURLOPT_ENCODING          => 'gzip,deflate',
            CURLOPT_NOSIGNAL          => true,
            CURLOPT_SSL_VERIFYPEER    => true,
            CURLOPT_SSL_VERIFYHOST    => 2,
        ];
        if (defined('CURL_HTTP_VERSION_2TLS')) {
            $opts[CURLOPT_HTTP_VERSION] = CURL_HTTP_VERSION_2TLS;
        }
        $share = getSharedPool();
        if ($share !== null && defined('CURLOPT_SHARE')) {
            $opts[CURLOPT_SHARE] = $share;
        }
        curl_setopt_array($ch, $opts);
        $resp = curl_exec($ch);
        $code = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $errno = curl_errno($ch);
        if ($errno === 0 && $code >= 200 && $code < 300 && is_string($resp)) {
            $data = json_decode($resp, true);
            if (is_array($data) && paymentUrlFromTransaction($data) !== null) {
                return $data;
            }
        }
        if ($i < $last) usleep($delayMs * 1000);
    }
    return null;
}

function runPaymentForOrders(array $successOrders, array $cfg): int {
    if (empty($successOrders)) return 0;

    workerLine('Memulai payment untuk ' . count($successOrders) . ' order');
    $items = [];
    foreach ($successOrders as $entry) {
        $items[] = buildPaymentHandle(
            $entry['order'],
            (string) $entry['orderId'],
            $entry['env'],
            $cfg,
            (string) ($entry['token'] ?? '')
        );
    }

    $res = executePaymentItems($items);
    // Retry idempotent 1x untuk transport error / 5xx, sama seperti tes.php lama.
    foreach ($items as $i => $item) {
        if ($res[$i]['code'] !== 0 && $res[$i]['code'] < 500) continue;
        workerLine("Payment {$item['order']['userId']}|{$item['order']['zoneId']} HTTP {$res[$i]['code']}; ulang 1x");
        $retry = buildPaymentHandle($item['order'], $item['orderId'], $item['env'], $cfg, $item['token']);
        $one = executePaymentItems([$retry]);
        $res[$i] = $one[0];
        $items[$i] = $retry;
    }

    $paid = 0;
    foreach ($items as $i => $item) {
        $uid = $item['order']['userId'];
        $sid = $item['order']['zoneId'];
        $orderId = $item['orderId'];
        $code = (int) $res[$i]['code'];
        $body = (string) $res[$i]['body'];
        $errno = (int) $res[$i]['errno'];
        $err = (string) $res[$i]['err'];

        $paymentLine = "Payment {$uid}|{$sid} HTTP {$code}";
        if ($errno) $paymentLine .= " errno={$errno} {$err}";

        if ($code !== 200 && $code !== 201) {
            $payload = $body !== '' ? json_decode($body, true) : null;
            $msg = is_array($payload)
                ? (string) ($payload['message'] ?? $payload['errors'][0]['message'] ?? $payload['data']['errors'][0]['message'] ?? '')
                : '';
            if ($msg !== '') $paymentLine .= " msg=\"{$msg}\"";
            workerLine($paymentLine, $res[$i]['completedAt']);
            continue;
        }

        $payRes = json_decode($body, true);
        $txnId = is_array($payRes) ? paymentTransactionId($payRes) : null;
        if ($txnId === null) {
            workerLine($paymentLine . ' - tidak ada txnId', $res[$i]['completedAt']);
            continue;
        }
        $paymentLine .= " txnId={$txnId}";

        $txnData = fetchTransactionUntilReady($txnId, $item['headers']);
        if (!$txnData) {
            workerLine($paymentLine . ' - payment link belum tersedia');
            continue;
        }

        $payUrl = paymentUrlFromTransaction($txnData);
        if ($payUrl === null) {
            workerLine($paymentLine . ' - payment link kosong');
            continue;
        }
        $txnUrl = 'https://gopay.co.id/games/payment/' . rawurlencode($txnId);
        file_put_contents(__DIR__ . '/transaksi_url.txt', "{$uid}|{$sid}|{$txnUrl}\n", FILE_APPEND);
        file_put_contents(__DIR__ . '/deeplinks.txt', "{$payUrl}\n", FILE_APPEND);
        file_put_contents(__DIR__ . '/order_ids.txt', "{$uid}|{$sid}|{$orderId}|{$payUrl}\n", FILE_APPEND);
        workerLine($paymentLine . ' - berhasil; pay URL tersedia');
        $paid++;
    }

    return $paid;
}

// ======================================================================
// MAIN (hanya dijalankan bila dipanggil langsung sebagai script CLI)
// ======================================================================
// ======================================================================
function runWorkerCli(array $argv): int {
if (flagSet($argv, 'version')) {
    echo "workervps/war.php v" . WORKER_VERSION . "\n";
    return 0;
}
if (flagSet($argv, 'help') || flagSet($argv, 'h')) {
    printUsage();
    return 0;
}
foreach (['retry', 'retry-delay-ms', 'wait-master', 'clock-warn-ms', 'clock-max-ms', 'clock-policy', 'mint-cutoff-ms'] as $removedOption) {
    if (flagSet($argv, $removedOption) || argVal($argv, $removedOption, null) !== null) {
        workerStderr("[FATAL] --{$removedOption} tidak tersedia pada mode satu panggilan Token API.\n");
        return 1;
    }
}

$masterUrl         = rtrim((string) argVal($argv, 'url', getenv('MASTER_URL') ?: DEFAULT_MASTER_URL), '/');
$caCertPath        = (string) argVal($argv, 'cacert', getenv('MASTER_CACERT') ?: '');
$allowInsecureHttp = flagSet($argv, 'allow-insecure-http') || getenv('MASTER_ALLOW_INSECURE_HTTP') === '1';
$workerId          = (string) argVal($argv, 'worker-id', (gethostname() ?: 'worker') . ':' . getmypid());

$ordersFile = (string) argVal($argv, 'orders-file', __DIR__ . '/user_server_wdp.txt');
$ordersArg  = (string) argVal($argv, 'orders', '');
$limit      = (int) argVal($argv, 'limit', 0);

$waktuFile  = __DIR__ . '/waktu.txt';
$leadFile   = __DIR__ . '/lead.txt';
$atArg      = (string) argVal($argv, 'at', '');
$atEpochArg = argVal($argv, 'at-epoch', null);
$leadArg    = argVal($argv, 'lead-ms', null);

$preMintMs      = max(1000, (int) argVal($argv, 'pre-mint-ms', DEFAULT_PRE_MINT_MS));
$tokenTimeoutMs = max(500, (int) argVal($argv, 'token-timeout-ms', DEFAULT_TOKEN_TIMEOUT_MS));
$maxTokenAgeMs  = max(5000, (int) argVal($argv, 'max-token-age-ms', DEFAULT_MAX_TOKEN_AGE_MS));
$maxLateMs      = max(0, (int) argVal($argv, 'max-late-ms', DEFAULT_MAX_LATE_MS));
if ($preMintMs > $maxTokenAgeMs) {
    workerStderr("[FATAL] --pre-mint-ms ({$preMintMs}ms) melebihi --max-token-age-ms ({$maxTokenAgeMs}ms); token akan terlalu tua sebelum inquiry.\n");
    return 1;
}
$noPay         = flagSet($argv, 'no-pay') || flagSet($argv, 'no-payment');
$dryRun        = flagSet($argv, 'dry-run');
$isLive        = !$dryRun;

$inquiryCfg = [
    'voucher'          => (string) argVal($argv, 'voucher', DEFAULT_VOUCHER),
    'productId'        => DEFAULT_PRODUCT_ID,
    'productItemId'    => (int) argVal($argv, 'product-item', DEFAULT_PRODUCT_ITEM_ID),
    'paymentChannelId' => DEFAULT_PAYMENT_CHANNEL,
    'phoneNumber'      => (string) argVal($argv, 'phone-number', DEFAULT_PHONE_NUMBER),
    'xrw'              => (string) argVal($argv, 'xrw', ''),
];

try {
    validateMasterConnectionConfig($masterUrl, $allowInsecureHttp);
    $orders        = loadOrders($ordersArg, $ordersFile, $limit);
    $leadMs        = loadLeadMs($leadArg, $leadFile);
    $targetEpochMs = loadTargetEpochMs($atArg, $atEpochArg, $waktuFile, $leadMs);
    if (DEFAULT_INQUIRY_GAP_MS < 0) {
        throw new RuntimeException('DEFAULT_INQUIRY_GAP_MS tidak boleh negatif');
    }
} catch (Throwable $e) {
    workerStderr("[FATAL] " . $e->getMessage() . "\n");
    return 1;
}

$modeLabel = count($orders) === 1
    ? 'SINGLE-ID (1 VPS = 1 ID)'
    : (DEFAULT_INQUIRY_GAP_MS === 0 ? 'BATCH-PARALLEL' : 'STAGGERED-INQUIRY')
        . ' (' . count($orders) . ' ID di 1 PC/VPS)';

workerHeader($workerId, $masterUrl, $modeLabel, $orders, $targetEpochMs, $leadMs, $dryRun);

// ----------------------------------------------------------------------
// Tanpa preflight: satu-satunya request Token API dilakukan saat klaim batch.
// ----------------------------------------------------------------------
if (!$isLive) {
    workerLine('Mode --dry-run aktif: validasi input lokal tanpa panggilan Token API');
    foreach ($orders as $i => $order) {
        workerLine(sprintf('Jadwal inquiry #%d [%s|%s]: %s (offset %+dms)',
            $i + 1, $order['userId'], $order['zoneId'],
            formatWibMs(inquiryScheduledAt($targetEpochMs, $i, DEFAULT_INQUIRY_GAP_MS)),
            $leadMs + $i * DEFAULT_INQUIRY_GAP_MS));
    }
    workerLine('Eksekusi dry-run selesai', null, 'DONE');
    workerLogSummary($orders, [], 0, 'SKIPPED (DRY-RUN)');
    return 0;
}

// ----------------------------------------------------------------------
// FASE 1: KLAIM TOKEN + ENV DARI CLOUDFLARE TOKEN API
// ----------------------------------------------------------------------
$mintAt = $targetEpochMs - $preMintMs;
if ($mintAt > nowMs()) {
    workerLine('Menunggu jadwal token (' . round(($mintAt - nowMs()) / 1000, 1) . 's)');
    sleepUntilWallMs($mintAt);
}

workerLine('Meminta ' . count($orders) . ' token ke Cloudflare Token API');
$tMint0 = hrtime(true);
try {
    $mintData = fetchTokensWithDeadline(
        $masterUrl,
        $caCertPath,
        count($orders),
        $targetEpochMs,
        $tokenTimeoutMs
    );
} catch (Throwable $e) {
    workerStderr("[FATAL] " . $e->getMessage() . "\n");
    return 1;
}
$oldestClaimedLocalMs = min(array_column($mintData['tokens'], 'claimedAtLocalMs'));
$mintElapsedMs = (hrtime(true) - $tMint0) / 1_000_000;

$tokens = $mintData['tokens'];
$activeOrders = array_slice($orders, 0, count($tokens));

workerLine(sprintf(
    'Token siap %d/%d dalam %.1fms; env per token; cookieHeader token pertama=%d byte',
    count($tokens),
    count($orders),
    $mintElapsedMs,
    strlen((string) ($tokens[0]['env']['cookieHeader'] ?? ''))
));
foreach (array_slice($orders, count($tokens)) as $orderWithoutToken) {
    workerLine(sprintf('[%s|%s] Tidak diproses: token tidak tersedia',
        $orderWithoutToken['userId'], $orderWithoutToken['zoneId']), null, 'SKIP');
}

// ----------------------------------------------------------------------
// FASE 3 & 4: WARM-UP TLS + PREPARE HANDLES + CEK KETERLAMBATAN + FIRE
// ----------------------------------------------------------------------
try {
    $armed    = prepareAndWaitForTarget($activeOrders, $tokens, $inquiryCfg, $targetEpochMs, $maxLateMs);
    $handles  = $armed['handles'];
    $fireAtMs = $armed['fireAtMs'];
    // Cek ulang keterlambatan, kelengkapan handle, & umur token tepat sebelum executePreparedHandles()
    $deltaMs  = assertReadyToFire(true, $handles, $activeOrders, $targetEpochMs, nowMs(), $maxLateMs, $oldestClaimedLocalMs, $maxTokenAgeMs);
} catch (Throwable $e) {
    workerStderr("[FATAL] " . $e->getMessage() . "\n");
    return 1;
}

workerLine(sprintf('Mengirim batch %d request; target pertama %s; delta %+dms; gap %dms',
    count($handles), formatWibMs($targetEpochMs), $deltaMs, DEFAULT_INQUIRY_GAP_MS));

$results = executePreparedHandles($activeOrders, $handles, $targetEpochMs,
    DEFAULT_INQUIRY_GAP_MS, $maxLateMs, $tokens, $maxTokenAgeMs);

$outLines = [];
$successOrders = [];
$latestLogResults = [];
foreach ($results as $i => $r) {
    $latestLogResults[$r['userId'] . '|' . $r['zoneId']] = $r;
    workerLine(sprintf(
        "[%s|%s]\nHTTP %d%s%s%s",
        $r['userId'],
        $r['zoneId'],
        $r['status'],
        $r['orderId'] ? " orderId={$r['orderId']}" : '',
        $r['msg'] !== '' ? " msg=\"{$r['msg']}\"" : '',
        $r['errno'] ? " errno={$r['errno']}" : ''
    ), $r['completedAt'], $r['verdict'] === 'success' ? 'OK' : ($r['verdict'] === 'not_sent' ? 'SKIP' : 'FAIL'));
    $outLines[] = implode('|', [
        $r['userId'],
        $r['zoneId'],
        $r['status'],
        (string) ($r['orderId'] ?? ''),
        $r['verdict'],
        str_replace(['|', "\r", "\n"], ' ', $r['msg'] ?: $r['err']),
    ]);
    if ($r['verdict'] === 'success' && !empty($r['orderId'])) {
        $key = $r['userId'] . '|' . $r['zoneId'];
        $successOrders[$key] = [
            'order'   => ['userId' => $r['userId'], 'zoneId' => $r['zoneId']],
            'orderId' => (string) $r['orderId'],
            'env'     => $tokens[$i]['env'],
            'token'   => (string) ($tokens[$i]['token'] ?? ''),
        ];
    }
}

$outFile = __DIR__ . '/order_ids.txt';
$header  = "# " . date('c') . " worker={$workerId} target={$targetEpochMs} delta={$deltaMs}ms mode=" . (count($orders) === 1 ? 'single' : 'batch');
file_put_contents($outFile, $header . "\n" . implode("\n", $outLines) . "\n", FILE_APPEND);
workerLine("Hasil disimpan ke {$outFile}");

if ($noPay) {
    workerLine('Payment dilewati (--no-pay)');
    $paymentLogStatus = 'SKIPPED (--no-pay)';
} elseif (!empty($successOrders)) {
    $paid = runPaymentForOrders(array_values($successOrders), $inquiryCfg);
    workerLine("Payment link tersedia: {$paid}/" . count($successOrders) . ' order');
    $paymentLogStatus = "LINK AVAILABLE {$paid}/" . count($successOrders);
} else {
    workerLine('Tidak ada orderId sukses; payment dilewati');
    $paymentLogStatus = 'SKIPPED';
}

workerLine('Eksekusi selesai', null, 'DONE');
workerLogSummary($orders, $latestLogResults, count(array_filter($results, static fn($r) => $r['verdict'] !== 'not_sent')), $paymentLogStatus);
return 0;
}

if (realpath($_SERVER['SCRIPT_FILENAME'] ?? '') === realpath(__FILE__)) {
    startWorkerLog();
    $exitCode = runWorkerCli($_SERVER['argv'] ?? []);
    if ($exitCode !== 0) workerLine('Eksekusi dihentikan (exit code ' . $exitCode . ')', null, 'FAIL');
    exit($exitCode);
}
