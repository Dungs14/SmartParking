<?php
require __DIR__ . '/vendor/autoload.php';
require_once __DIR__ . '/mqtt_config.php';

use PhpMqtt\Client\MqttClient;
use PhpMqtt\Client\ConnectionSettings;
use PhpMqtt\Client\Exceptions\MqttClientException;

// =====================================================
// API WEB ENDPOINT
// =====================================================
$apiBase = defined('API_BASE_URL')
    ? API_BASE_URL
    : 'https://smartparking.my.id/smart-parking/api.php';

// Pastikan Konstanta Topik Output tersedia (Fallback)
if (!defined('MQTT_TOPIC_SERVER_EVENT')) define('MQTT_TOPIC_SERVER_EVENT', 'smartparking/server/event');
if (!defined('MQTT_TOPIC_GATE_RESPONSE')) define('MQTT_TOPIC_GATE_RESPONSE', 'smartparking/gate/response');
if (!defined('MQTT_TOPIC_SLOT_STATE')) define('MQTT_TOPIC_SLOT_STATE', 'smartparking/server/slot/state');
if (!defined('MQTT_TOPIC_LATENCY_LOG')) define('MQTT_TOPIC_LATENCY_LOG', 'smartparking/latency/log'); // Topik Baru Latensi

// Topic yang didengarkan bridge
$inputTopics = [
    MQTT_TOPIC_SLOT_STATUS,
    MQTT_TOPIC_GATE_SCAN,
    MQTT_TOPIC_SLOT_REQUEST,
    MQTT_TOPIC_LATENCY_LOG, // Mendengarkan kiriman latensi dari ESP32
];

// Variabel Global Cache untuk efisiensi
$lastSlotHash = null;
$lastSlotProcessMs = 0;
$lastSlotStatePublishMs = 0;
$lastQrCache = []; 

// =====================================================
// KONFIGURASI ANTI-LAG
// =====================================================
const SLOT_API_MIN_INTERVAL_MS = 100; 
const SLOT_STATE_REQUEST_MIN_INTERVAL_MS = 500; 

function nowMs(): int {
    return (int) round(microtime(true) * 1000);
}

function jsonOut(array $payload): string {
    return json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
}

function withQuery(string $url, array $params): string {
    $sep = (strpos($url, '?') === false) ? '?' : '&';
    return $url . $sep . http_build_query($params);
}

// =====================================================
// HTTP CLIENT (DIPERBARUI UNTUK SUPPORT JSON)
// =====================================================
function httpRequest(string $method, string $url, array $data = [], bool $isJson = false): array {
    $started = microtime(true);
    $ch = curl_init();

    $options = [
        CURLOPT_URL => $url,
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_CONNECTTIMEOUT => 3,
        CURLOPT_TIMEOUT => 6,
        CURLOPT_NOSIGNAL => true,
        CURLOPT_FOLLOWLOCATION => true,
        CURLOPT_MAXREDIRS => 2,
    ];

    if (strtoupper($method) === 'POST') {
        $options[CURLOPT_POST] = true;
        if ($isJson) {
            $options[CURLOPT_POSTFIELDS] = json_encode($data);
            $options[CURLOPT_HTTPHEADER] = [
                'Content-Type: application/json',
                'Accept: application/json'
            ];
        } else {
            $options[CURLOPT_POSTFIELDS] = http_build_query($data);
            $options[CURLOPT_HTTPHEADER] = ['Content-Type: application/x-www-form-urlencoded'];
        }
    }

    curl_setopt_array($ch, $options);
    $response = curl_exec($ch);
    $error = curl_error($ch);
    $errno = curl_errno($ch);
    $httpCode = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);

    $elapsedMs = (int) round((microtime(true) - $started) * 1000);

    if ($response === false || $errno) {
        throw new RuntimeException("HTTP {$method} gagal ({$errno}): {$error}");
    }

    if ($httpCode >= 400 || $httpCode === 0) {
        throw new RuntimeException("HTTP {$method} status {$httpCode}: " . substr((string)$response, 0, 200));
    }

    return [
        'body' => $response,
        'http_code' => $httpCode,
        'elapsed_ms' => $elapsedMs,
    ];
}

function httpGet(string $url): array {
    return httpRequest('GET', $url);
}

function httpPostJson(string $url, array $data): array {
    return httpRequest('POST', $url, $data, true);
}

// =====================================================
// FUNGSI PUBLISH MQTT
// =====================================================
function publishJson(MqttClient $mqtt, string $topic, array $payload): void {
    $mqtt->publish($topic, jsonOut($payload), 0);
}

function publishServerEvent(MqttClient $mqtt, string $event, array $extra = []): void {
    publishJson($mqtt, MQTT_TOPIC_SERVER_EVENT, array_merge([
        'event' => $event,
        'source' => 'mqtt_bridge.php',
        'server_time' => date('c'),
    ], $extra));
}

function publishGateResponse(MqttClient $mqtt, string $qrCode, string $gate, string $status, string $message, array $extra = []): void {
    publishJson($mqtt, MQTT_TOPIC_GATE_RESPONSE, array_merge([
        'qr_code' => $qrCode,
        'gate' => $gate,
        'status' => $status,
        'message' => $message,
        'time' => date('Y-m-d H:i:s'),
        'source' => 'mqtt_bridge.php',
    ], $extra));
}

function publishSlotStateFromApi(MqttClient $mqtt, string $apiBase): void {
    try {
        $url = withQuery($apiBase, [
            'action' => 'get_slots_admin',
            'silent' => 1,
            '_' => time(),
        ]);

        $res = httpGet($url);
        $data = json_decode($res['body'], true);

        if (!is_array($data) || !isset($data['slots'])) {
            echo "Gagal mengambil slot state dari API\n";
            return;
        }

        $slots = [];
        foreach ($data['slots'] as $s) {
            $state = $s['state'] ?? 'slot-free';
            $status = ($state === 'slot-occupied') ? 'terisi' : (($state === 'slot-reserved-admin') ? 'reserved' : 'kosong');
            $terisi = ($state === 'slot-occupied');

            $slots[] = [
                'slot_nomor' => (int)($s['slot_nomor'] ?? 0),
                'terisi' => $terisi,
                'status' => $status,
                'user_data' => $s['user_data'] ?? null,
            ];
        }

        publishJson($mqtt, MQTT_TOPIC_SLOT_STATE, [
            'event' => 'slot_state',
            'slots' => $slots,
            'source' => 'mqtt_bridge.php',
            'api_ms' => $res['elapsed_ms'],
            'server_time' => date('c'),
        ]);

        echo "Publish slot state berhasil ({$res['elapsed_ms']} ms)\n";
    } catch (Throwable $e) {
        echo "Gagal publish slot state: " . $e->getMessage() . "\n";
    }
}

// =====================================================
// HANDLER MQTT EVENTS
// =====================================================
function handleSlotStatus(MqttClient $mqtt, string $apiBase, array $payload): void {
    global $lastSlotHash, $lastSlotProcessMs;

    $s1 = isset($payload['s1']) ? (int)$payload['s1'] : 0;
    $s2 = isset($payload['s2']) ? (int)$payload['s2'] : 0;
    $s3 = isset($payload['s3']) ? (int)$payload['s3'] : 0;
    $s4 = isset($payload['s4']) ? (int)$payload['s4'] : 0;

    $hash = implode(',', [$s1, $s2, $s3, $s4]);
    $now = nowMs();

    if ($hash === $lastSlotHash) return;

    if (($now - $lastSlotProcessMs) < SLOT_API_MIN_INTERVAL_MS) {
        echo "Slot status terlalu cepat, skip agar server tidak lag: {$hash}\n";
        return;
    }

    $lastSlotHash = $hash;
    $lastSlotProcessMs = $now;

    $url = withQuery($apiBase, ['action' => 'update_hardware_slots']);
    $res = httpPostJson($url, [
        's1' => $s1,
        's2' => $s2,
        's3' => $s3,
        's4' => $s4,
        'silent' => 1
    ]);
    
    echo "Response API Slot ({$res['elapsed_ms']} ms): {$res['body']}\n";

    publishServerEvent($mqtt, 'slot_hardware_updated', [
        's1' => $s1, 's2' => $s2, 's3' => $s3, 's4' => $s4, 'api_ms' => $res['elapsed_ms'],
    ]);
}

function handleGateScan(MqttClient $mqtt, string $apiBase, array $payload): void {
    global $lastQrCache;

    $qrCode = isset($payload['qr_code']) ? trim((string)$payload['qr_code']) : '';
    $gate = isset($payload['gate']) ? strtolower(trim((string)$payload['gate'])) : '';

    if ($qrCode === '' || !in_array($gate, ['in', 'out'], true)) {
        echo "qr_code atau gate tidak valid\n";
        publishGateResponse($mqtt, $qrCode, $gate, 'error', 'QR/gate tidak valid');
        return;
    }

    $key = $qrCode . '|' . $gate;
    $now = nowMs();
    if (isset($lastQrCache[$key]) && ($now - $lastQrCache[$key] < 3500)) {
        echo "Duplicate QR cepat, skip: {$key}\n";
        return;
    }
    $lastQrCache[$key] = $now;

    try {
        $res = httpPostJson(withQuery($apiBase, ['action' => 'gate_scan']), [
            'qr_code' => $qrCode,
            'gate' => $gate,
            'silent' => 1,
        ]);

        echo "Response API Gate ({$res['elapsed_ms']} ms): {$res['body']}\n";
        $apiData = json_decode($res['body'], true);

        publishGateResponse(
            $mqtt, $qrCode, $gate,
            $apiData['status'] ?? 'error',
            $apiData['message'] ?? 'Response tidak valid',
            ['api_ms' => $res['elapsed_ms']]
        );

        publishServerEvent($mqtt, 'gate_scan_processed', [
            'qr_code' => $qrCode, 'gate' => $gate,
            'api_status' => $apiData['status'] ?? 'error',
            'api_ms' => $res['elapsed_ms'],
        ]);
    } catch (Throwable $e) {
        echo "Error Gate Scan: " . $e->getMessage() . "\n";
        publishGateResponse($mqtt, $qrCode, $gate, 'error', 'Server timeout / API tidak merespons', ['error' => $e->getMessage()]);
        publishServerEvent($mqtt, 'gate_scan_error', ['qr_code' => $qrCode, 'gate' => $gate, 'error' => $e->getMessage()]);
    }
}

// Handler Baru untuk Log Latensi
function handleLatencyLog(string $apiBase, array $payload): void {
    $tipe_proses = isset($payload['tipe_proses']) ? trim((string)$payload['tipe_proses']) : 'Unknown';
    $latency_ms = isset($payload['latency_ms']) ? (float)$payload['latency_ms'] : 0;

    if ($latency_ms > 0) {
        try {
            $url = withQuery($apiBase, ['action' => 'log_latency']);
            $res = httpPostJson($url, [
                'tipe_proses' => $tipe_proses,
                'latency_ms' => $latency_ms,
                'silent' => 1
            ]);
            echo "Response API Latency Log ({$res['elapsed_ms']} ms): {$res['body']}\n";
        } catch (Throwable $e) {
            echo "Error Latency Log: " . $e->getMessage() . "\n";
        }
    }
}

// =====================================================
// MAIN LOOP & DAEMON AUTO-RECONNECT
// =====================================================
$settings = (new ConnectionSettings())
    ->setUsername(MQTT_USER)
    ->setPassword(MQTT_PASS)
    ->setUseTls(defined('MQTT_USE_TLS') ? MQTT_USE_TLS : true)
    ->setKeepAliveInterval(60)
    ->setConnectTimeout(10);

echo "Memulai MQTT Bridge Daemon...\n";
echo "API Base: {$apiBase}\n";

// Menggunakan blok while(true) agar skrip tidak mati saat koneksi terputus
while (true) {
    try {
        $clientId = 'php_bridge_' . uniqid();
        $mqtt = new MqttClient(MQTT_HOST, MQTT_PORT, $clientId, MqttClient::MQTT_3_1_1);
        $mqtt->connect($settings, true);
        echo "[DAEMON] Terhubung ke HiveMQ\n";

        $callback = function ($topic, $message) use ($mqtt, $apiBase, $inputTopics) {
            if (!in_array($topic, $inputTopics, true)) return;

            echo "\nTopic: {$topic}\nMessage: {$message}\n";
            $payload = json_decode($message, true);
            
            if (!is_array($payload)) {
                echo "Payload bukan JSON valid\n";
                return;
            }

            try {
                if ($topic === MQTT_TOPIC_SLOT_STATUS) {
                    handleSlotStatus($mqtt, $apiBase, $payload);
                    return;
                }
                if ($topic === MQTT_TOPIC_GATE_SCAN) {
                    handleGateScan($mqtt, $apiBase, $payload);
                    return;
                }
                if ($topic === MQTT_TOPIC_SLOT_REQUEST) {
                    global $lastSlotStatePublishMs;
                    $now = nowMs();
                    if (($now - $lastSlotStatePublishMs) >= SLOT_STATE_REQUEST_MIN_INTERVAL_MS) {
                        $lastSlotStatePublishMs = $now;
                        publishSlotStateFromApi($mqtt, $apiBase);
                        publishServerEvent($mqtt, 'slot_state_requested', ['request' => $payload['request'] ?? 'slot_state']);
                    } else {
                        echo "Slot request terlalu cepat, skip get_slots_admin agar tidak lag\n";
                    }
                    return;
                }
                // Menangkap Topik Latensi
                if ($topic === MQTT_TOPIC_LATENCY_LOG) {
                    handleLatencyLog($apiBase, $payload);
                    return;
                }
            } catch (Throwable $e) {
                echo "Error proses data: " . $e->getMessage() . "\n";
                publishJson($mqtt, 'smartparking/system/error', [
                    'error' => $e->getMessage(), 'topic' => $topic, 'time' => date('Y-m-d H:i:s'),
                ]);
            }
        };

        foreach ($inputTopics as $t) {
            $mqtt->subscribe($t, $callback, 0);
        }

        echo "Menunggu data MQTT...\n";
        $mqtt->loop(true); 

    } catch (MqttClientException $e) {
        echo "[ERROR] MQTT Terputus: " . $e->getMessage() . "\n";
        echo "[DAEMON] Mencoba menyambung kembali dalam 5 detik...\n";
        sleep(5); 
    } catch (Throwable $e) {
        echo "[FATAL ERROR] " . $e->getMessage() . "\n";
        sleep(5);
    }
}
?>