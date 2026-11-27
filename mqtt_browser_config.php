<?php
// =====================================================
// GENERATOR CONFIG MQTT UNTUK BROWSER (JS)
// =====================================================
// Catatan penting:
// - File ini WAJIB executable (chmod 755) kalau server menjalankan
//   .php di cgi-bin lewat CGI handler, kalau tidak browser bisa
//   menerima source PHP mentah / 500 error, dan realtime GAGAL total.
// - Semua error di sini ditulis sebagai JS comment (bukan HTML),
//   supaya walau ada warning PHP, file yang di-load browser tetap
//   valid JavaScript (tidak bikin script lain di halaman ikut error).

// Matikan tampilan warning/notice PHP ke output (biar tidak merusak JS),
// tapi tetap log ke error_log server untuk debugging.
error_reporting(E_ALL);
ini_set('display_errors', '0');

header('Content-Type: application/javascript; charset=utf-8');
header('Cache-Control: no-store, no-cache, must-revalidate');

function spmqtt_fail_js($reason) {
    echo "window.SMARTPARKING_MQTT = null;\n";
    echo "console.error(" . json_encode('[MQTT WEB] ' . $reason) . ");\n";
    exit;
}

$configFile = __DIR__ . '/mqtt_config.php';

if (!file_exists($configFile)) {
    spmqtt_fail_js('mqtt_config.php tidak ditemukan di server, realtime browser nonaktif.');
}

try {
    require_once $configFile;
} catch (\Throwable $e) {
    spmqtt_fail_js('mqtt_config.php gagal di-load: ' . $e->getMessage());
}

// Nilai bawaan jika belum didefinisikan di mqtt_config.php
if (!defined('MQTT_TOPIC_SERVER_EVENT')) define('MQTT_TOPIC_SERVER_EVENT', 'smartparking/server/event');
if (!defined('MQTT_TOPIC_SLOT_STATE')) define('MQTT_TOPIC_SLOT_STATE', 'smartparking/server/slot/state');
if (!defined('MQTT_TOPIC_GATE_RESPONSE')) define('MQTT_TOPIC_GATE_RESPONSE', 'smartparking/gate/response');
if (!defined('MQTT_WS_PATH')) define('MQTT_WS_PATH', '/mqtt');
if (!defined('MQTT_WS_USE_SSL')) define('MQTT_WS_USE_SSL', true);

// Pengecekan kredensial wajib
$required = ['MQTT_WS_HOST', 'MQTT_WS_PORT', 'MQTT_USER', 'MQTT_PASS'];
foreach ($required as $constName) {
    if (!defined($constName)) {
        spmqtt_fail_js("Konfigurasi {$constName} belum diisi di mqtt_config.php.");
    }
}

// Validasi tambahan: MQTT_WS_HOST tidak boleh mengandung port/path
// (kesalahan umum yang bikin Paho gagal connect walau config "ke-load").
$wsHost = MQTT_WS_HOST;
if (strpos($wsHost, ':') !== false || strpos($wsHost, '/') !== false) {
    spmqtt_fail_js('MQTT_WS_HOST tidak valid (mengandung port/path). Isi hanya hostname, contoh: xxxx.hivemq.cloud');
}
?>
// Konfigurasi MQTT untuk client browser (auto-generated, jangan diedit manual)
window.SMARTPARKING_MQTT = {
    host: <?= json_encode($wsHost) ?>,
    port: <?= (int) MQTT_WS_PORT ?>,
    path: <?= json_encode(MQTT_WS_PATH) ?>,
    useSSL: <?= MQTT_WS_USE_SSL ? 'true' : 'false' ?>,
    username: <?= json_encode(MQTT_USER) ?>,
    password: <?= json_encode(MQTT_PASS) ?>,
    topicEvent: <?= json_encode(MQTT_TOPIC_SERVER_EVENT) ?>,
    topicSlotState: <?= json_encode(MQTT_TOPIC_SLOT_STATE) ?>,
    topicGateResponse: <?= json_encode(MQTT_TOPIC_GATE_RESPONSE) ?>
};
console.log('[MQTT WEB] Config ter-load OK.');
