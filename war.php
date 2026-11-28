<?php
/**
 * workervps/war.php — Worker VPS script tunggal untuk GoPay WDP War.
 *
 * Konsep:
 *   - Normal (10 VPS)  : isi 1 baris `userId|zoneId` di user_server_wdp.txt per VPS.
 *   - Fallback (1 PC)  : isi sampai 10 baris `userId|zoneId` di user_server_wdp.txt.
 *
 * File input (satu folder dengan war.php):
 *   - waktu.txt           : jam target WIB (HH:MM atau HH:MM:SS[.mmm])
 *   - lead.txt            : offset ms (negatif = sebelum target, positif = setelah)
 *   - user_server_wdp.txt : daftar akun `userId|zoneId` (atau `userId:zoneId`)
 *
 * Keamanan & Konfigurasi Master VPS:
 *   - Jangan hardcode secret produksi di file ini.
 *   - Set URL via env `MASTER_URL` atau `--url`; secret hanya opsional untuk kompatibilitas.
 *   - Default memakai Master VPS di 8.219.114.40:3389; `--url` dapat menggantinya.
 *
 * Default eksekusi LIVE langsung; gunakan --dry-run untuk cek file + /health + clock saja.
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
const WORKER_VERSION               = '2.2.8';
const DEFAULT_MASTER_URL           = 'http://8.219.114.40:3389';
const DEFAULT_VOUCHER              = 'WARWDPGG';
const DEFAULT_PRODUCT_ID           = 19;
const DEFAULT_PRODUCT_ITEM_ID      = 366;
const DEFAULT_PAYMENT_CHANNEL      = 73;
const DEFAULT_PHONE_NUMBER         = '628783219212';

const PAYMENT_CONNECT_TO_MS        = 2200;
const PAYMENT_TIMEOUT_MS           = 5200;
const TRANSACTION_POLL_DELAYS_MS   = [90, 120, 160, 220, 300, 420, 560, 750, 950];

const DEFAULT_PRE_MINT_MS          = 55000; // T - 55s: cukup untuk reload lambat (~35s) + antrean 10 worker (~10s), umur token <= 55s
const DEFAULT_TOKEN_TIMEOUT_MS     = 70000; // Batas timeout tunggal /token (tetap dipotong oleh sisa waktu ke target - cutoff)
const DEFAULT_MAX_TOKEN_AGE_MS     = 90000; // Batas maks umur token saat fire (TTL Google ~120s)
const DEFAULT_MINT_CUTOFF_MS       = 500;   // Batas aman min sebelum T=0; lewat ini = abort
const DEFAULT_MAX_LATE_MS          = 150;   // Batas keterlambatan maks tepat sebelum executePreparedHandles()
const DEFAULT_WARMUP_LEAD_MS       = 2500;  // T - 2.5s warm TLS pool ke gopay.co.id
const DEFAULT_PREPARE_LEAD_MS      = 900;   // T - 0.9s siapkan handle cURL

const DEFAULT_CLOCK_WARN_MS   = 250;   // Peringatan selisih jam Master vs Worker
const DEFAULT_CLOCK_MAX_MS    = 1000;  // Batas toleransi selisih jam
const MIN_TOKEN_LENGTH        = 50;

// Sama seperti tes.php: satu log baru per eksekusi, output tetap tampil di terminal.
function startWorkerLog(): void {
    $logFile = __DIR__ . '/loghasil.txt';
    $logHandle = @fopen($logFile, 'w');
    if ($logHandle === false) {
        fwrite(STDERR, '[' . formatWallTime4() . "] Tidak bisa buka loghasil.txt untuk tulis. Lanjut tanpa logging file.\n");
        $logHandle = null;
    } else {
        fwrite($logHandle, '[' . formatWallTime4() . '] Mulai war.php v' . WORKER_VERSION . ' host=' . php_uname('n') . "\n");
        fflush($logHandle);
    }

    $GLOBALS['WORKER_LOG_HANDLE'] = $logHandle;
    ob_start(static function (string $buffer) use (&$logHandle): string {
        if ($logHandle !== null && $buffer !== '') {
            fwrite($logHandle, $buffer);
            fflush($logHandle);
        }
        return $buffer;
    }, 1);
    ob_implicit_flush(true);

    register_shutdown_function(static function () use (&$logHandle): void {
        @ob_end_flush();
        if ($logHandle !== null) {
            fwrite($logHandle, '[' . formatWallTime4() . "] Selesai\n");
            fclose($logHandle);
            $GLOBALS['WORKER_LOG_HANDLE'] = null;
        }
    });
}

function workerStderr(string $message): void {
    $message = (string) preg_replace('/^\[(?:FATAL|WARN)\]\s*/', '', trim($message));
    $line = '[' . formatWallTime4() . '] ' . $message . "\n";
    fwrite(STDERR, $line);
    $logHandle = $GLOBALS['WORKER_LOG_HANDLE'] ?? null;
    if (is_resource($logHandle)) {
        fwrite($logHandle, $line);
        fflush($logHandle);
    }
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

function workerLine(string $message, ?string $timestamp = null): void {
    echo '[' . ($timestamp ?? formatWallTime4()) . '] ' . $message . "\n";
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
    echo "Opsi Master VPS & Keamanan:\n";
    echo "  --url URL              URL Master VPS (default env MASTER_URL / " . DEFAULT_MASTER_URL . ")\n";
    echo "  --secret SECRET        Opsional untuk master lama yang masih memakai secret\n";
    echo "  --secret-file PATH     Baca secret dari file (trim whitespace)\n";
    echo "  --cacert PATH          Custom CA cert PEM untuk HTTPS Master VPS\n";
    echo "  --allow-insecure-http  Izinkan HTTP non-loopback selain Master VPS default\n";
    echo "  --worker-id ID         Nama identitas VPS ini (default hostname:pid)\n\n";
    echo "Opsi Jadwal & Data (default baca file .txt di folder yang sama):\n";
    echo "  --at HH:MM[:SS[.mmm]]  Override waktu.txt (WIB)\n";
    echo "  --at-epoch MS          Target absolut epoch ms\n";
    echo "  --lead-ms N            Override lead.txt (negatif=sebelum war, positif=setelah)\n";
    echo "  --orders \"u:z,...\"     Override user_server_wdp.txt\n";
    echo "  --orders-file PATH     Path file order (default ./user_server_wdp.txt)\n";
    echo "  --limit N              Ambil N order pertama saja\n\n";
    echo "Opsi Batas Waktu, Jam & Eksekusi:\n";
    echo "  --pre-mint-ms N        Jadwal POST /token sebelum target (default " . DEFAULT_PRE_MINT_MS . ")\n";
    echo "  --token-timeout-ms N   Batas maks timeout 1 request /token (default " . DEFAULT_TOKEN_TIMEOUT_MS . ")\n";
    echo "  --max-token-age-ms N   Batas maks umur token saat fire (default " . DEFAULT_MAX_TOKEN_AGE_MS . ")\n";
    echo "  --mint-cutoff-ms N     Batas aman min ms sebelum target (default " . DEFAULT_MINT_CUTOFF_MS . ")\n";
    echo "  --max-late-ms N        Batas keterlambatan maks tepat sebelum kirim inquiry (default " . DEFAULT_MAX_LATE_MS . ")\n";
    echo "  --version              Tampilkan versi war.php\n";
    echo "  --clock-warn-ms N      Ambang warning selisih jam ms (default " . DEFAULT_CLOCK_WARN_MS . ")\n";
    echo "  --clock-max-ms N       Batas toleransi selisih jam ms (default " . DEFAULT_CLOCK_MAX_MS . ")\n";
    echo "  --clock-policy MODE    abort (default) | adjust | warn saat selisih > clock-max-ms\n";
    echo "  --voucher CODE         Kode voucher (default " . DEFAULT_VOUCHER . ")\n";
    echo "  --product-item ID      productItemId (default " . DEFAULT_PRODUCT_ITEM_ID . ")\n";
    echo "  --phone-number NUM     Nomor HP payload (default " . DEFAULT_PHONE_NUMBER . ")\n";
    echo "  --xrw STR              Override x-requested-with\n";
    echo "  --retry N              Retry otomatis dengan token baru jika 406/network (default 0)\n";
    echo "  --retry-delay-ms N     Jeda antar retry ms (default 1500)\n";
    echo "  --no-pay               Jangan lanjut payment setelah orderId\n";
    echo "  --wait-master          Tunggu jika mastervps masih reconnect (dibatasi waktu target)\n";
    echo "  --dry-run              Cek file, /health, dan clock saja tanpa /token atau inquiry\n";
}

// ======================================================================
// KEAMANAN KONEKSI MASTER VPS
// ======================================================================
function isLoopbackHost(string $host): bool {
    $h = strtolower(trim($host, "[]"));
    return in_array($h, ['127.0.0.1', 'localhost', '::1'], true);
}

function resolveSecret(array $argv): string {
    $secretFile = (string) argVal($argv, 'secret-file', getenv('MASTER_SECRET_FILE') ?: '');
    if ($secretFile !== '') {
        if (!is_file($secretFile)) {
            throw new RuntimeException("File secret tidak ditemukan: {$secretFile}");
        }
        return trim((string) file_get_contents($secretFile));
    }
    $cliSecret = argVal($argv, 'secret', null);
    if ($cliSecret !== null) {
        return (string) $cliSecret;
    }
    $envSecret = getenv('MASTER_SECRET');
    return $envSecret !== false ? (string) $envSecret : '';
}

function validateMasterConnectionConfig(string $masterUrl, string $secret, bool $allowInsecureHttp): void {
    $parts = parse_url($masterUrl);
    if (!is_array($parts) || empty($parts['scheme']) || empty($parts['host'])) {
        throw new RuntimeException("URL Master VPS tidak valid: {$masterUrl}");
    }
    $scheme = strtolower($parts['scheme']);
    if (!in_array($scheme, ['http', 'https'], true)) {
        throw new RuntimeException("Skema URL Master VPS harus http/https: {$masterUrl}");
    }
    $loopback = isLoopbackHost($parts['host']);

    if (!$loopback) {
        $isDefaultMaster = $scheme === 'http'
            && $parts['host'] === '8.219.114.40'
            && (int) ($parts['port'] ?? 80) === 3389;
        if ($scheme !== 'https' && !$allowInsecureHttp && !$isDefaultMaster) {
            throw new RuntimeException(
                "Koneksi ke Master VPS non-loopback ({$parts['host']}) wajib HTTPS agar token dan cookie terenkripsi "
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
    string $secret,
    int $timeoutMs = 30000,
    string $caCertPath = ''
): array {
    $timeoutMs = max(200, $timeoutMs);
    $connectTimeoutMs = min(5000, $timeoutMs);

    $ch = curl_init(rtrim($baseUrl, '/') . $path);
    $headers = ['content-type: application/json'];
    if ($secret !== '') {
        $headers[] = 'x-fire-secret: ' . $secret;
    }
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
function evaluateMasterClock(array $healthResp): array {
    $masterTime = (int) ($healthResp['json']['serverTimeMs'] ?? 0);
    if ($masterTime <= 0) {
        return ['available' => false, 'offsetMs' => 0, 'rttMs' => $healthResp['rttMs'] ?? 0];
    }
    $t0       = (int) ($healthResp['t0Ms'] ?? nowMs());
    $t1       = (int) ($healthResp['t1Ms'] ?? $t0);
    $rttMs    = max(0, $t1 - $t0);
    $localMid = (int) round(($t0 + $t1) / 2);
    $offsetMs = $masterTime - $localMid; // + = Master lebih maju dari Worker
    $halfRtt  = (int) ceil($rttMs / 2);
    $worstAbs = abs($offsetMs) + $halfRtt;

    return [
        'available' => true,
        'masterMs'  => $masterTime,
        'localMid'  => $localMid,
        'rttMs'     => $rttMs,
        'offsetMs'  => $offsetMs,
        'halfRtt'   => $halfRtt,
        'worstAbs'  => $worstAbs,
    ];
}

function sanitizeHeaderValue(string $val): string {
    return str_replace(["\r", "\n", "\0"], '', $val);
}

function validateMintResponse(array $mintData, int $expectedCount): array {
    $tokens = $mintData['tokens'] ?? null;
    if (!is_array($tokens) || count($tokens) !== $expectedCount) {
        $got = is_array($tokens) ? count($tokens) : 0;
        throw new RuntimeException(
            "Jumlah token dari Master VPS tidak sesuai: butuh {$expectedCount}, diterima {$got} (tolak batch parsial)"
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
            throw new RuntimeException("Token duplikat terdeteksi di respons Master VPS (slot #" . ($idx + 1) . ")");
        }
        $seen[$rawTok] = true;
    }

    $env = $mintData['env'] ?? null;
    if (!is_array($env) || trim((string) ($env['userAgent'] ?? '')) === '') {
        throw new RuntimeException("Browser env dari Master VPS tidak lengkap (userAgent kosong)");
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
    ?int $tokenMintedLocalMs = null,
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
    if ($tokenMintedLocalMs !== null && $maxTokenAgeMs > 0) {
        $tokenAgeMs = $fireAtMs - $tokenMintedLocalMs;
        if ($tokenAgeMs > $maxTokenAgeMs) {
            throw new RuntimeException(
                sprintf(
                    "Umur token terlalu tua sebelum kirim (%dms > max-token-age %dms); inquiry dibatalkan tanpa mengirim",
                    $tokenAgeMs,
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
    array $env,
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
                $warmup($env, $budget);
            }
            continue;
        }

        if (!$prepared && $remMs <= DEFAULT_PREPARE_LEAD_MS) {
            $tPrep0 = hrtime(true);
            foreach ($orders as $i => $ord) {
                $handles[$i] = $builder($ord, (string) $tokens[$i]['token'], $env, $inquiryCfg);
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
// TOKEN + ENV REQUEST KE MASTER VPS (HANYA REQUEST TOKEN, TANPA RELOAD)
// ======================================================================
function fetchTokensWithDeadline(
    string $masterUrl,
    string $secret,
    string $caCertPath,
    int $count,
    string $workerId,
    string $firstUserId,
    int $targetEpochMs,
    int $mintCutoffMs,
    int $tokenTimeoutMs = DEFAULT_TOKEN_TIMEOUT_MS
): array {
    $lastErr = '';
    for ($attempt = 1; $attempt <= 3; $attempt++) {
        $leftMs = $targetEpochMs - nowMs();
        if ($leftMs <= $mintCutoffMs) {
            throw new RuntimeException(
                "Batas aman waktu terlewati sebelum token siap (sisa {$leftMs}ms <= cutoff {$mintCutoffMs}ms); batal kirim inquiry"
            );
        }

        // Beri ruang cukup bagi auto-reload + antrean 10 worker di Master VPS, tetap patuh deadline target
        $capMs    = max($tokenTimeoutMs, $count * 12000);
        $budgetMs = min($capMs, $leftMs - $mintCutoffMs);
        if ($budgetMs < 250) {
            throw new RuntimeException(
                "Sisa budget waktu ke target terlalu sempit ({$budgetMs}ms); batal minta token"
            );
        }

        $r = masterHttp($masterUrl, '/token', 'POST', [
            'confirm'  => true,
            'count'    => $count,
            'env'      => true,
            'workerId' => $workerId,
            'userId'   => $firstUserId,
        ], $secret, $budgetMs, $caCertPath);

        if ($r['code'] === 200 && !empty($r['json']['ok'])) {
            $validated = validateMintResponse($r['json'], $count);
            // Untuk batch, token pertama bisa jauh lebih tua daripada waktu respons diterima.
            // Selisih timestamp pada jam master tidak terpengaruh offset jam worker.
            $serverTimeMs = (int) ($validated['serverTimeMs'] ?? 0);
            $mintedTimes = array_map(
                static fn(array $item): int => (int) ($item['mintedAt'] ?? 0),
                $validated['tokens']
            );
            $oldestMintedAtMs = min($mintedTimes);
            $validated['tokenAgeAtReceiptMs'] = ($serverTimeMs > 0 && $oldestMintedAtMs > 0 && $serverTimeMs >= $oldestMintedAtMs)
                ? $serverTimeMs - $oldestMintedAtMs
                : 0;
            $afterLeft = $targetEpochMs - nowMs();
            if ($afterLeft < $mintCutoffMs) {
                throw new RuntimeException(
                    "Token tiba terlalu lambat (sisa {$afterLeft}ms < cutoff {$mintCutoffMs}ms); inquiry dibatalkan agar tidak telat"
                );
            }
            return $validated;
        }

        $errDetail = $r['error'] ?: ($r['json']['error'] ?? substr((string) $r['body'], 0, 220));
        $lastErr = "HTTP {$r['code']} {$errDetail}";
        workerStderr("[WARN] Request /token percobaan {$attempt}/3 gagal: {$lastErr}\n");

        // Jangan retry kalau error 4xx (validasi / auth / anchor habis)
        if ($r['code'] >= 400 && $r['code'] < 500) {
            break;
        }
        $leftAfter = $targetEpochMs - nowMs();
        if ($attempt < 3 && $leftAfter > $mintCutoffMs + 800) {
            usleep(400000);
        } else {
            break;
        }
    }
    throw new RuntimeException("Gagal mendapatkan token siap sebelum batas aman: {$lastErr}");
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
    if (defined('CURLOPT_TCP_FASTOPEN')) {
        $opts[CURLOPT_TCP_FASTOPEN] = 1;
    }
    if (defined('CURL_HTTP_VERSION_2TLS')) {
        $opts[CURLOPT_HTTP_VERSION] = CURL_HTTP_VERSION_2TLS;
    }
    $share = getSharedPool();
    if ($share !== null && defined('CURLOPT_SHARE')) {
        $opts[CURLOPT_SHARE] = $share;
    }
    curl_setopt_array($ch, $opts);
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

function executePreparedHandles(array $orders, array $handles): array {
    $mh = curl_multi_init();
    foreach ($handles as $ch) {
        curl_multi_add_handle($mh, $ch);
    }

    $startedAt = microtime(true);
    do {
        $status = curl_multi_exec($mh, $running);
        if ($running > 0) {
            $sel = curl_multi_select($mh, 0.05);
            if ($sel === -1) usleep(500);
        }
    } while ($running > 0 && $status === CURLM_OK);

    $results = [];
    foreach ($handles as $i => $ch) {
        $body  = curl_multi_getcontent($ch);
        $code  = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $errno = curl_errno($ch);
        $err   = curl_error($ch);
        $totalSec = (float) curl_getinfo($ch, CURLINFO_TOTAL_TIME);
        curl_multi_remove_handle($mh, $ch);
        $results[$i] = classifyInquiryResult($orders[$i], $code, $errno, is_string($body) ? $body : null, $err);
        $results[$i]['completedAt'] = formatWallTime4($totalSec > 0 ? $startedAt + $totalSec : microtime(true));
    }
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
    if (defined('CURLOPT_TCP_FASTOPEN')) {
        $opts[CURLOPT_TCP_FASTOPEN] = 1;
    }
    if (defined('CURL_HTTP_VERSION_2TLS')) {
        $opts[CURLOPT_HTTP_VERSION] = CURL_HTTP_VERSION_2TLS;
    }
    $share = getSharedPool();
    if ($share !== null && defined('CURLOPT_SHARE')) {
        $opts[CURLOPT_SHARE] = $share;
    }
    curl_setopt_array($ch, $opts);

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
$mintCutoffMs   = max(100, (int) argVal($argv, 'mint-cutoff-ms', DEFAULT_MINT_CUTOFF_MS));
$maxLateMs      = max(0, (int) argVal($argv, 'max-late-ms', DEFAULT_MAX_LATE_MS));
if ($preMintMs > $maxTokenAgeMs) {
    workerStderr("[FATAL] --pre-mint-ms ({$preMintMs}ms) melebihi --max-token-age-ms ({$maxTokenAgeMs}ms); token akan terlalu tua sebelum inquiry.\n");
    return 1;
}
$clockWarnMs   = max(0, (int) argVal($argv, 'clock-warn-ms', DEFAULT_CLOCK_WARN_MS));
$clockMaxMs    = max($clockWarnMs, (int) argVal($argv, 'clock-max-ms', DEFAULT_CLOCK_MAX_MS));
$clockPolicy   = strtolower((string) argVal($argv, 'clock-policy', 'abort'));
if (!in_array($clockPolicy, ['abort', 'adjust', 'warn'], true)) {
    workerStderr("[FATAL] --clock-policy harus abort, adjust, atau warn\n");
    return 1;
}

$retryMax      = max(0, (int) argVal($argv, 'retry', 0));
$retryDelayMs  = max(300, (int) argVal($argv, 'retry-delay-ms', 1500));
$noPay         = flagSet($argv, 'no-pay') || flagSet($argv, 'no-payment');
$waitMaster    = flagSet($argv, 'wait-master');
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
    $secret = resolveSecret($argv);
    validateMasterConnectionConfig($masterUrl, $secret, $allowInsecureHttp);
    $orders        = loadOrders($ordersArg, $ordersFile, $limit);
    $leadMs        = loadLeadMs($leadArg, $leadFile);
    $targetEpochMs = loadTargetEpochMs($atArg, $atEpochArg, $waktuFile, $leadMs);
} catch (Throwable $e) {
    workerStderr("[FATAL] " . $e->getMessage() . "\n");
    return 1;
}

$modeLabel = count($orders) === 1
    ? 'SINGLE-ID (1 VPS = 1 ID)'
    : 'BATCH-PARALLEL (' . count($orders) . ' ID di 1 PC/VPS)';

workerLine("Worker war.php v" . WORKER_VERSION . " ({$workerId}); Master {$masterUrl}");
workerLine("Target " . formatWibMs($targetEpochMs) . " (epoch {$targetEpochMs}); lead {$leadMs}ms");
workerLine("Mode {$modeLabel}; akun: " . implode(', ', array_map(fn($o) => $o['userId'] . '|' . $o['zoneId'], $orders)));

// ----------------------------------------------------------------------
// PRE-FLIGHT CHECK KE MASTER VPS (DENGAN BATAS WAKTU TARGET & CLOCK RTT)
// ----------------------------------------------------------------------
while (true) {
    $leftToTarget = $targetEpochMs - nowMs();
    if ($isLive && $leftToTarget <= $mintCutoffMs) {
        workerStderr("[FATAL] Batas aman waktu terlewati saat pre-flight/wait-master (sisa {$leftToTarget}ms <= {$mintCutoffMs}ms).\n");
        return 1;
    }

    $healthTimeoutMs = $isLive
        ? min(8000, max(300, $leftToTarget - $mintCutoffMs))
        : 8000;

    $hc = masterHttp($masterUrl, '/health', 'GET', null, $secret, $healthTimeoutMs, $caCertPath);
    if ($hc['code'] === 200 && !empty($hc['json']['ready'])) {
        $clockInfo = evaluateMasterClock($hc);
        $anchor    = $hc['json']['anchor'] ?? [];
        workerLine(sprintf(
            'Ready master serial=%s; anchor=#%s (%s/%s)',
            (string) ($hc['json']['watchdog']['serial'] ?? '?'),
            (string) ($anchor['anchorId'] ?? '?'),
            (string) ($anchor['tokensMinted'] ?? 0),
            (string) ($anchor['maxTokensPerAnchor'] ?? 10)
        ));

        if ($clockInfo['available']) {
            $absOffset = abs($clockInfo['offsetMs']);
            workerLine(sprintf(
                'Selisih jam %+dms (RTT=%dms)%s',
                $clockInfo['offsetMs'],
                $clockInfo['rttMs'],
                $absOffset > $clockWarnMs ? "; melebihi ambang {$clockWarnMs}ms" : ''
            ));
            if ($absOffset > $clockMaxMs) {
                $driftMsg = sprintf(
                    "Selisih jam Worker vs Master (%+dms, RTT=%dms) melampaui batas toleransi %dms",
                    $clockInfo['offsetMs'],
                    $clockInfo['rttMs'],
                    $clockMaxMs
                );
                if ($clockPolicy === 'abort') {
                    if ($isLive) {
                        workerStderr("[FATAL] {$driftMsg} (policy=abort). Sinkronkan NTP atau pakai --clock-policy adjust|warn.\n");
                        return 1;
                    }
                    workerLine("{$driftMsg} (dry-run; mode live akan abort dengan policy=abort)");
                } elseif ($clockPolicy === 'adjust') {
                    // Positif offset = Master lebih maju -> kurangi waktu tunggu lokal
                    $targetEpochMs -= $clockInfo['offsetMs'];
                    workerLine(sprintf(
                        'Menyesuaikan target lokal %+dms -> %s (epoch %d)',
                        -$clockInfo['offsetMs'],
                        formatWibMs($targetEpochMs),
                        $targetEpochMs
                    ));
                } else {
                    workerLine("{$driftMsg} (policy=warn, tetap lanjut)");
                }
            }
        } else {
            workerLine('Selisih jam Master belum tersedia');
        }
        break;
    }

    if ($hc['code'] === 401) {
        workerStderr("[FATAL] Secret Master VPS salah (HTTP 401).\n");
        return 1;
    }

    $msg = "HTTP {$hc['code']} " . ($hc['error'] ?: ($hc['json']['error'] ?? substr((string) $hc['body'], 0, 140)));
    if (!$waitMaster || !$isLive) {
        workerLine("Master VPS belum siap: {$msg}");
        if (!$isLive) break;
        workerStderr("[FATAL] Master VPS belum siap. Jalankan dengan --wait-master jika ingin menunggu reconnect.\n");
        return 1;
    }

    $leftAfterErr = $targetEpochMs - nowMs();
    if ($leftAfterErr <= $mintCutoffMs + 1500) {
        workerStderr("[FATAL] Batas aman waktu terlewati saat menunggu Master VPS ({$msg}, sisa {$leftAfterErr}ms).\n");
        return 1;
    }
    $waitStepSec = min(5, max(1, (int) floor(($leftAfterErr - $mintCutoffMs) / 1000)));
    workerLine("Master VPS belum siap ({$msg}); cek ulang {$waitStepSec}s");
    sleep($waitStepSec);
}

if (!$isLive) {
    workerLine('Mode --dry-run aktif: tidak mengirim /token atau inquiry');
    return 0;
}

// ----------------------------------------------------------------------
// FASE 1: MINT TOKEN + ENV DARI MASTER VPS (T - preMintMs, TANPA /fresh)
// ----------------------------------------------------------------------
$mintAt = $targetEpochMs - $preMintMs;
if ($mintAt > nowMs()) {
    workerLine('Menunggu jadwal token (' . round(($mintAt - nowMs()) / 1000, 1) . 's)');
    sleepUntilWallMs($mintAt);
}

workerLine('Meminta ' . count($orders) . ' token ke Master VPS');
$tMint0 = hrtime(true);
try {
    $mintData = fetchTokensWithDeadline(
        $masterUrl,
        $secret,
        $caCertPath,
        count($orders),
        $workerId,
        $orders[0]['userId'],
        $targetEpochMs,
        $mintCutoffMs,
        $tokenTimeoutMs
    );
} catch (Throwable $e) {
    workerStderr("[FATAL] " . $e->getMessage() . "\n");
    return 1;
}
$tokenMintedLocalEstimateMs = nowMs() - (int) ($mintData['tokenAgeAtReceiptMs'] ?? 0);
$mintElapsedMs = (hrtime(true) - $tMint0) / 1_000_000;

$tokens = $mintData['tokens'];
$env    = $mintData['env'];

workerLine(sprintf(
    'Token siap %d/%d dalam %.1fms; antrean=%dms; anchor=#%s (%d/%d); cookies=%d',
    count($tokens),
    count($orders),
    $mintElapsedMs,
    (int) ($mintData['waitMs'] ?? 0),
    (string) ($mintData['anchor']['anchorId'] ?? '?'),
    (int) ($mintData['anchor']['tokensMinted'] ?? 0),
    (int) ($mintData['anchor']['maxTokensPerAnchor'] ?? 10),
    count((array) ($env['cookieNames'] ?? []))
));

// ----------------------------------------------------------------------
// FASE 3 & 4: WARM-UP TLS + PREPARE HANDLES + CEK KETERLAMBATAN + FIRE
// ----------------------------------------------------------------------
try {
    $armed    = prepareAndWaitForTarget($orders, $tokens, $env, $inquiryCfg, $targetEpochMs, $maxLateMs);
    $handles  = $armed['handles'];
    $fireAtMs = $armed['fireAtMs'];
    // Cek ulang keterlambatan, kelengkapan handle, & umur token tepat sebelum executePreparedHandles()
    $deltaMs  = assertReadyToFire(true, $handles, $orders, $targetEpochMs, nowMs(), $maxLateMs, $tokenMintedLocalEstimateMs, $maxTokenAgeMs);
} catch (Throwable $e) {
    workerStderr("[FATAL] " . $e->getMessage() . "\n");
    return 1;
}

workerLine(sprintf('Mengirim %d request; target %s; delta %+dms', count($handles), formatWibMs($fireAtMs), $deltaMs));

$results = executePreparedHandles($orders, $handles);

$outLines = [];
$retryOrders = [];
$successOrders = [];
foreach ($results as $i => $r) {
    workerLine(sprintf(
        '[%s|%s] HTTP %d%s%s%s',
        $r['userId'],
        $r['zoneId'],
        $r['status'],
        $r['orderId'] ? " orderId={$r['orderId']}" : '',
        $r['msg'] !== '' ? " msg=\"{$r['msg']}\"" : '',
        $r['errno'] ? " errno={$r['errno']}" : ''
    ), $r['completedAt']);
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
            'env'     => $env,
            'token'   => (string) ($tokens[$i]['token'] ?? ''),
        ];
    }
    if (in_array($r['verdict'], ['captcha', 'network'], true)) {
        $retryOrders[] = ['userId' => $r['userId'], 'zoneId' => $r['zoneId']];
    }
}

// ----------------------------------------------------------------------
// FASE 5: OPSIONAL RETRY DENGAN TOKEN BARU (--retry N)
// ----------------------------------------------------------------------
$attempt = 0;
while ($retryMax > $attempt && !empty($retryOrders)) {
    $attempt += 1;
    workerLine("Retry {$attempt}/{$retryMax}: tunggu {$retryDelayMs}ms lalu minta token baru untuk " . count($retryOrders) . ' order');
    usleep($retryDelayMs * 1000);
    try {
        $retryDeadline = nowMs() + max(65000, count($retryOrders) * 12000);
        $rMint   = fetchTokensWithDeadline(
            $masterUrl,
            $secret,
            $caCertPath,
            count($retryOrders),
            $workerId,
            $retryOrders[0]['userId'],
            $retryDeadline,
            250
        );
        $rTokens  = $rMint['tokens'];
        $rEnv     = $rMint['env'];
        $rHandles = [];
        foreach ($retryOrders as $i => $ord) {
            $rHandles[$i] = buildInquiryHandle($ord, (string) $rTokens[$i]['token'], $rEnv, $inquiryCfg);
        }
        $rResults = executePreparedHandles($retryOrders, $rHandles);
        $nextRetry = [];
        foreach ($rResults as $i => $r) {
            workerLine(sprintf(
                '[%s|%s] Retry %d HTTP %d%s%s',
                $r['userId'],
                $r['zoneId'],
                $attempt,
                $r['status'],
                $r['orderId'] ? " orderId={$r['orderId']}" : '',
                $r['msg'] !== '' ? " msg=\"{$r['msg']}\"" : ''
            ), $r['completedAt']);
            $outLines[] = implode('|', [
                $r['userId'],
                $r['zoneId'],
                $r['status'],
                (string) ($r['orderId'] ?? ''),
                'retry' . $attempt . ':' . $r['verdict'],
                str_replace(['|', "\r", "\n"], ' ', $r['msg'] ?: $r['err']),
            ]);
            if ($r['verdict'] === 'success' && !empty($r['orderId'])) {
                $key = $r['userId'] . '|' . $r['zoneId'];
                $successOrders[$key] = [
                    'order'   => ['userId' => $r['userId'], 'zoneId' => $r['zoneId']],
                    'orderId' => (string) $r['orderId'],
                    'env'     => $rEnv,
                    'token'   => (string) ($rTokens[$i]['token'] ?? ''),
                ];
            }
            if (in_array($r['verdict'], ['captcha', 'network'], true)) {
                $nextRetry[] = ['userId' => $r['userId'], 'zoneId' => $r['zoneId']];
            }
        }
        $retryOrders = $nextRetry;
    } catch (Throwable $e) {
        workerStderr("[WARN] Retry #{$attempt} gagal: " . $e->getMessage() . "\n");
        break;
    }
}

$outFile = __DIR__ . '/order_ids.txt';
$header  = "# " . date('c') . " worker={$workerId} target={$targetEpochMs} delta={$deltaMs}ms mode=" . (count($orders) === 1 ? 'single' : 'batch');
file_put_contents($outFile, $header . "\n" . implode("\n", $outLines) . "\n", FILE_APPEND);
workerLine("Hasil disimpan ke {$outFile}");

if ($noPay) {
    workerLine('Payment dilewati (--no-pay)');
} elseif (!empty($successOrders)) {
    $paid = runPaymentForOrders(array_values($successOrders), $inquiryCfg);
    workerLine("Payment selesai: {$paid}/" . count($successOrders) . ' order berhasil');
} else {
    workerLine('Tidak ada orderId sukses; payment dilewati');
}

return 0;
}

if (realpath($_SERVER['SCRIPT_FILENAME'] ?? '') === realpath(__FILE__)) {
    startWorkerLog();
    exit(runWorkerCli($_SERVER['argv'] ?? []));
}
