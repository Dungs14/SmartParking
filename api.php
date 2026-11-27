<?php
error_reporting(0);
ob_start();
session_start();
require 'db_config.php';

// Memanggil Helper MQTT
if (file_exists(__DIR__ . '/mqtt_helper.php')) {
    require_once __DIR__ . '/mqtt_helper.php';
}

// Memanggil Helper Latensi yang baru dibuat
if (file_exists(__DIR__ . '/latency_helper.php')) {
    require_once __DIR__ . '/latency_helper.php';
}

date_default_timezone_set('Asia/Jakarta');

const AUTO_RELEASE_SECONDS = 300;

header('Content-Type: application/json');
header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');

// Deteksi Payload JSON jika request datang dari MQTT Bridge
$rawInput = file_get_contents('php://input');
$jsonPayload = json_decode($rawInput, true);
if (!is_array($jsonPayload)) {
    $jsonPayload = [];
}

function isSilentRealtimeRequest(): bool {
    global $jsonPayload;
    return (isset($_GET['silent']) && $_GET['silent'] == '1')
        || (isset($_POST['silent']) && $_POST['silent'] == '1')
        || (isset($jsonPayload['silent']) && $jsonPayload['silent'] == '1');
}

// =============================================
// CLEANUP OTOMATIS RESERVASI EXPIRED (REST API)
// =============================================
function cleanupExpiredReservations() {
    try {
        $expiredAt = date('Y-m-d\TH:i:s', time() - AUTO_RELEASE_SECONDS);
        $query = "status=eq.pending&created_at=lt." . urlencode($expiredAt);
        $expired = sb_select("reservasi", $query);

        if (is_array($expired) && count($expired) > 0) {
            foreach ($expired as $row) {
                sb_delete("reservasi", "id=eq." . $row['id']);
                
                sb_insert("transaksi", [
                    'user_id' => $row['user_id'],
                    'tipe' => 'hangus',
                    'jumlah' => 0,
                    'keterangan' => 'Waktu Habis Tiket ' . $row['kode_booking']
                ]);
            }
            publishRealtimeSafe('reservation_expired', ['reason' => 'auto_release']);
        }
    } catch (Exception $e) {}
}

function publishRealtimeSafe($event, $extra = []) {
    if (function_exists('isSilentRealtimeRequest') && isSilentRealtimeRequest()) {
        return;
    }
    try {
        if (function_exists('smartparking_publish_refresh')) {
            smartparking_publish_refresh(null, $event, 'api.php', $extra);
        }
    } catch (Throwable $e) {}
}

// =============================================
// HELPER RIWAYAT SLOT (REST API)
// =============================================
function catatRiwayatSlotReservasiMulaiWajib($slot_id, $reservasi_id, $user_id, $kode_akses, $keterangan) {
    if (sb_exists("riwayat_slot", "user_id=eq.$user_id&status=eq.aktif")) return;
    if (sb_exists("riwayat_slot", "reservasi_id=eq.$reservasi_id&tipe_akses=eq.reservasi&status=eq.aktif")) return;

    sb_insert("riwayat_slot", [
        'slot_id' => $slot_id,
        'reservasi_id' => $reservasi_id,
        'user_id' => $user_id,
        'tipe_akses' => 'reservasi',
        'kode_akses' => $kode_akses,
        'waktu_mulai' => date('Y-m-d\TH:i:s'),
        'status' => 'aktif',
        'keterangan' => $keterangan
    ]);
}

function catatRiwayatSlotReservasiSelesaiWajib($reservasi_id, $keterangan) {
    $riwayat = sb_first("riwayat_slot", "reservasi_id=eq.$reservasi_id&tipe_akses=eq.reservasi&status=eq.aktif");
    
    if ($riwayat) {
        $durasi = max(1, ceil((time() - strtotime($riwayat['waktu_mulai'])) / 60.0));
        sb_update("riwayat_slot", "id=eq." . $riwayat['id'], [
            'waktu_selesai' => date('Y-m-d\TH:i:s'),
            'durasi_menit' => $durasi,
            'status' => 'selesai',
            'keterangan' => $keterangan
        ]);
    }
}

function catatRiwayatSlotPermanenMulaiWajib($slot_id, $user_id, $kode_akses, $keterangan) {
    if (sb_exists("riwayat_slot", "user_id=eq.$user_id&status=eq.aktif")) return;

    sb_insert("riwayat_slot", [
        'slot_id' => $slot_id,
        'reservasi_id' => null,
        'user_id' => $user_id,
        'tipe_akses' => 'permanen',
        'kode_akses' => $kode_akses,
        'waktu_mulai' => date('Y-m-d\TH:i:s'),
        'status' => 'aktif',
        'keterangan' => $keterangan
    ]);
}

function ambilRiwayatPermanenAktif($user_id) {
    return sb_first("riwayat_slot", "user_id=eq.$user_id&tipe_akses=eq.permanen&status=eq.aktif&order=waktu_mulai.desc&select=*,slot(slot_nomor)");
}

function catatRiwayatSlotPermanenSelesaiWajib($riwayat_id, $keterangan) {
    $riwayat = sb_first("riwayat_slot", "id=eq.$riwayat_id&tipe_akses=eq.permanen&status=eq.aktif");
    
    if ($riwayat) {
        $durasi = max(1, ceil((time() - strtotime($riwayat['waktu_mulai'])) / 60.0));
        sb_update("riwayat_slot", "id=eq.$riwayat_id", [
            'waktu_selesai' => date('Y-m-d\TH:i:s'),
            'durasi_menit' => $durasi,
            'status' => 'selesai',
            'keterangan' => $keterangan
        ]);
    }
}

function assignRiwayatPermanenKeSlotBaru($slot_id) {
    $riwayat = sb_first("riwayat_slot", "tipe_akses=eq.permanen&status=eq.aktif&slot_id=is.null&order=waktu_mulai.desc");
    
    if ($riwayat) {
        sb_update("riwayat_slot", "id=eq." . $riwayat['id'], ['slot_id' => $slot_id]);
        return true;
    }
    return false;
}

function kosongkanSlotJikaAda($slot_id) {
    if (empty($slot_id) || $slot_id <= 0) return false;
    return sb_update("slot", "id=eq.$slot_id", ['terisi' => false]) !== false;
}

$action = isset($_GET['action']) ? $_GET['action'] : '';
$expiredAt = date('Y-m-d\TH:i:s', time() - AUTO_RELEASE_SECONDS);

if (in_array($action, ['book_slot', 'get_slots', 'get_slots_admin', 'get_user_live_data', 'gate_scan', 'cancel_booking'])) {
    if (!($action === 'gate_scan' && isSilentRealtimeRequest())) {
        cleanupExpiredReservations();
    }
}

// =========================================================================
// ACTION BARU: API LOG LATENSI UNTUK MENERIMA POST DARI FRONTEND / ESP
// =========================================================================
if ($action == 'log_latency') {
    ob_clean();
    if (function_exists('catat_latensi')) {
        $tipe_proses = $_POST['tipe_proses'] ?? 'Unknown';
        $latency_ms = (float) ($_POST['latency_ms'] ?? 0);
        
        if ($latency_ms > 0) {
            catat_latensi($tipe_proses, $latency_ms);
            echo json_encode(['status' => 'success']);
        } else {
            echo json_encode(['status' => 'error', 'message' => 'Nilai latensi tidak valid']);
        }
    } else {
        echo json_encode(['status' => 'error', 'message' => 'Helper latensi tidak ditemukan']);
    }
    exit;
}

// =========================================================================
// 1. ACTION: RESERVASI SLOT
// =========================================================================
if ($action == 'book_slot') {
    // MULAI HITUNG WAKTU LATENSI RESERVASI
    $start_res_time = microtime(true);
    
    $uid = $_POST['user_id'];
    $slot_nomor = $_POST['slot_nomor'];
    
    if ((int)$slot_nomor > 4) { echo json_encode(['status' => 'error', 'message' => 'Slot tidak tersedia.']); exit; }

    $user = sb_first("profiles", "id=eq.$uid");
    if (!$user || $user['saldo'] < 8000) { 
        echo json_encode(['status' => 'error', 'message' => 'Saldo Anda tidak cukup (Min. Rp 8.000: 5rb Booking + 3rb Gerbang). Silakan Top Up.']); exit; 
    }
    
    $cek_aktif = sb_exists("reservasi", "user_id=eq.$uid&or=(status.eq.check-in,and(status.eq.pending,created_at.gte." . urlencode($expiredAt) . "))");
    if ($cek_aktif) { echo json_encode(['status' => 'error', 'message' => 'Anda sudah memiliki tiket aktif atau sedang parkir!']); exit; }
    
    $slot = sb_first("slot", "slot_nomor=eq.$slot_nomor");
    
    $cek_slot_aktif = sb_exists("reservasi", "slot_id=eq." . $slot['id'] . "&or=(status.eq.check-in,and(status.eq.pending,created_at.gte." . urlencode($expiredAt) . "))");
    if ($cek_slot_aktif) { 
        echo json_encode(['status' => 'error', 'message' => 'Mohon maaf, slot ini baru saja diambil oleh kendaraan di lokasi.']); exit; 
    }

    $kode = "PK-" . strtoupper(substr(md5(uniqid()), 0, 6));

    try {
        sb_insert("reservasi", [
            'user_id' => $uid,
            'slot_id' => $slot['id'],
            'kode_booking' => $kode,
            'status' => 'pending'
        ]);
        
        sb_decrement("profiles", $uid, "saldo", 5000);
        sb_insert("transaksi", [
            'user_id' => $uid, 'tipe' => 'reservasi', 'jumlah' => 5000, 'keterangan' => 'Biaya Reservasi (Booking Slot)'
        ]);

        publishRealtimeSafe('reservation_created', [
            'user_id' => $uid, 'slot_nomor' => (int)$slot_nomor, 'kode_booking' => $kode
        ]);

        // SELESAI HITUNG LATENSI DAN CATAT
        if (function_exists('catat_latensi')) {
            $total_latency = (microtime(true) - $start_res_time) * 1000;
            catat_latensi('Action Reservasi ke DB', $total_latency);
        }

        echo json_encode(['status' => 'success', 'kode_booking' => $kode, 'qr_url' => "https://api.qrserver.com/v1/create-qr-code/?size=300x300&data=$kode"]);
    } catch (Exception $e) { echo json_encode(['status' => 'error', 'message' => 'Gagal memproses reservasi.']); }
    exit;
}

// =========================================================================
// 2. ACTION: GET SLOTS (DASHBOARD USER)
// =========================================================================
if ($action == 'get_slots') {
    ob_clean();
    $uid = isset($_GET['uid']) ? $_GET['uid'] : '';

    $slots = sb_select("slot", "order=slot_nomor.asc&limit=4");
    $res_aktif = sb_select("reservasi", "or=(status.eq.check-in,and(status.eq.pending,created_at.gte." . urlencode($expiredAt) . "))");
    if(!is_array($res_aktif)) $res_aktif = [];

    $map = [];
    foreach($res_aktif as $r) {
        $map[$r['slot_id']] = ['uid' => $r['user_id'], 'status' => $r['status'], 'kode' => $r['kode_booking']];
    }

    $result = [];
    foreach($slots as $s) {
        $state = 'kosong';
        if ($s['terisi'] === true || $s['terisi'] === 't' || $s['terisi'] == 1) {
            $state = (isset($map[$s['id']]) && $map[$s['id']]['uid'] == $uid && $map[$s['id']]['status'] == 'check-in') ? 'terisi_me' : 'terisi';
        } elseif (isset($map[$s['id']])) {
            $is_me = ($map[$s['id']]['uid'] == $uid);
            if ($map[$s['id']]['status'] == 'pending') {
                $state = $is_me ? 'reserved_me' : 'reserved_other';
            } else {
                $state = (strpos($map[$s['id']]['kode'], 'PL-') === 0) ? 'kosong' : ($is_me ? 'reserved_me' : 'reserved_other');
            }
        }
        $result[] = ['slot_nomor' => $s['slot_nomor'], 'state' => $state];
    }
    echo json_encode($result); exit;
}

// =========================================================================
// 3. ACTION: CANCEL MANUAL
// =========================================================================
if ($action == 'cancel_booking') {
    $kode = $_POST['kode_booking'];
    $uid = $_POST['user_id'];
    
    $del = sb_delete("reservasi", "kode_booking=eq." . urlencode($kode) . "&user_id=eq.$uid&status=eq.pending");
    
    if (is_array($del) && count($del) > 0) {
        sb_insert("transaksi", ['user_id' => $uid, 'tipe' => 'batal', 'jumlah' => 0, 'keterangan' => "Batal Manual Tiket $kode"]);
        publishRealtimeSafe('reservation_cancelled', ['user_id' => $uid, 'kode_booking' => $kode]);
        echo json_encode(['status' => 'success', 'message' => 'Reservasi berhasil dibatalkan.']);
    } else { 
        echo json_encode(['status' => 'error', 'message' => 'Reservasi tidak ditemukan.']); 
    }
    exit;
}

// =========================================================================
// 4. ACTION: GET USER TRANSACTIONS
// =========================================================================
if ($action == 'get_user_trx') {
    ob_clean(); 
    $target_uid = isset($_GET['user_id']) ? $_GET['user_id'] : '';
    
    $trx = sb_select("transaksi", "user_id=eq.$target_uid&order=created_at.asc");
    if(!is_array($trx)) $trx = [];

    $hari_arr = ['Sunday'=>'Minggu', 'Monday'=>'Senin', 'Tuesday'=>'Selasa', 'Wednesday'=>'Rabu', 'Thursday'=>'Kamis', 'Friday'=>'Jumat', 'Saturday'=>'Sabtu'];
    foreach ($trx as &$t) {
        $h_en = date('l', strtotime($t['created_at']));
        $t['hari_indo'] = $hari_arr[$h_en];
        $t['tgl_indo'] = date('d M Y', strtotime($t['created_at']));
        $t['jam_indo'] = date('H:i', strtotime($t['created_at']));
    }
    echo json_encode($trx); exit;
}

// =========================================================================
// 5. ACTION: GET SLOTS ADMIN
// =========================================================================
if ($action == 'get_slots_admin') {
    ob_clean();
    $slots = sb_select("slot", "order=slot_nomor.asc&limit=4");
    
    $res_info = sb_select("reservasi", "select=*,profiles(nama,plat_nomor)&or=(status.eq.check-in,and(status.eq.pending,created_at.gte." . urlencode($expiredAt) . "))");
    if(!is_array($res_info)) $res_info = [];

    $info_map = []; 
    $reservasi_aktif = [];
    foreach($res_info as $ri) { 
        $info_map[$ri['slot_id']] = $ri; 
        $reservasi_aktif[] = $ri['slot_id'];
    }

    $kapasitas_terpakai = 0; 
    $result = [];
    
    foreach($slots as $s) {
        if ($s['terisi'] === true || $s['terisi'] === 't' || $s['terisi'] == 1 || in_array($s['id'], $reservasi_aktif)) $kapasitas_terpakai++;
        
        $state = 'slot-free'; $user_data = null;
        
        if ($s['terisi'] === true || $s['terisi'] === 't' || $s['terisi'] == 1) {
            $state = 'slot-occupied';
            if (isset($info_map[$s['id']]) && $info_map[$s['id']]['status'] == 'check-in') {
                $ri = $info_map[$s['id']];
                $nama = isset($ri['profiles']['nama']) ? $ri['profiles']['nama'] : 'Tidak Diketahui';
                $plat = isset($ri['profiles']['plat_nomor']) ? $ri['profiles']['plat_nomor'] : 'TIDAK VALID';
                $user_data = ['nama' => htmlspecialchars($nama), 'plat_nomor' => htmlspecialchars($plat), 'is_parkir' => true];
            } else {
                $user_data = ['nama' => 'Tidak Diketahui', 'plat_nomor' => 'TIDAK VALID', 'is_parkir' => true];
            }
        } elseif (isset($info_map[$s['id']])) { 
            $ri = $info_map[$s['id']];
            $nama = isset($ri['profiles']['nama']) ? $ri['profiles']['nama'] : '-';
            $plat = isset($ri['profiles']['plat_nomor']) ? $ri['profiles']['plat_nomor'] : '-';

            if ($ri['status'] == 'pending') {
                $state = 'slot-reserved-admin';
                $sisa = AUTO_RELEASE_SECONDS - (strtotime(date('Y-m-d H:i:s')) - strtotime(str_replace('T', ' ', substr($ri['created_at'], 0, 19))));
                if ($sisa < 0) $sisa = 0;
                $user_data = ['nama' => htmlspecialchars($nama), 'plat_nomor' => htmlspecialchars($plat), 'sisa_waktu' => $sisa, 'is_parkir' => false, 'status' => 'pending'];
            } else {
                if (strpos($ri['kode_booking'], 'PL-') === 0) {
                    $state = 'slot-free'; $user_data = null;
                } else {
                    $state = 'slot-reserved-admin';
                    $user_data = ['nama' => htmlspecialchars($nama), 'plat_nomor' => htmlspecialchars($plat), 'sisa_waktu' => -1, 'is_parkir' => false, 'status' => 'reserved_masuk'];
                }
            }
        }
        $result[] = ['slot_nomor' => $s['slot_nomor'], 'state' => $state, 'user_data' => $user_data];
    }
    echo json_encode(['slots' => $result, 'terpakai' => $kapasitas_terpakai, 'total' => count($slots)]); exit;
}

// =========================================================================
// 6. ACTION: SIMULATOR GERBANG
// =========================================================================
if ($action == 'gate_scan') {
    ob_clean();
    // MULAI HITUNG LATENSI VALIDASI QR
    $start_scan_time = microtime(true);
    
    // Support parsing JSON from MQTT Bridge
    $qr = isset($_POST['qr_code']) ? $_POST['qr_code'] : (isset($jsonPayload['qr_code']) ? $jsonPayload['qr_code'] : '');
    $gate = isset($_POST['gate']) ? $_POST['gate'] : (isset($jsonPayload['gate']) ? $jsonPayload['gate'] : '');
    
    $qr = trim($qr);
    $gate = trim($gate);
    
    try {
        if (strpos($qr, 'PK-') === 0) {
            $booking = sb_first("reservasi", "kode_booking=eq." . urlencode($qr) . "&or=(status.eq.check-in,and(status.eq.pending,created_at.gte." . urlencode($expiredAt) . "))");
            
            if ($booking) {
                $uid = $booking['user_id'];
                
                if ($booking['status'] == 'pending') {
                    if ($gate == 'out') { echo json_encode(['status' => 'error', 'message' => 'Akses Ditolak!|Belum Scan Masuk']); exit; }

                    $u = sb_first("profiles", "id=eq.$uid");
                    if ($u['saldo'] < 3000) { echo json_encode(['status' => 'error', 'message' => 'Saldo Tdk Cukup!|Min. Rp 3.000']); exit; }
                    
                    sb_insert("transaksi", ['user_id' => $uid, 'tipe' => 'parkir', 'jumlah' => 0, 'keterangan' => 'Masuk / Check-In (Biaya dipotong saat keluar)']);
                    sb_update("reservasi", "id=eq." . $booking['id'], ['status' => 'check-in']);

                    catatRiwayatSlotReservasiMulaiWajib($booking['slot_id'], $booking['id'], $uid, $qr, 'Check-in melalui QR reservasi ' . $qr);

                    publishRealtimeSafe('gate_checkin', ['user_id' => $uid, 'kode_booking' => $qr, 'gate' => $gate, 'slot_id' => (int)$booking['slot_id']]);
                    
                    // SELESAI HITUNG LATENSI DAN CATAT
                    if (function_exists('catat_latensi')) catat_latensi('Scan QR Masuk (Reservasi)', (microtime(true) - $start_scan_time) * 1000);
                    echo json_encode(['status' => 'success', 'message' => 'Reservasi Valid|Silakan Masuk']); exit;
                    
                } else if ($booking['status'] == 'check-in') {
                    if ($gate == 'in') { echo json_encode(['status' => 'error', 'message' => 'Akses Ditolak!|Mobil Sdh di Dalam']); exit; }

                    sb_decrement("profiles", $uid, "saldo", 3000);
                    sb_insert("transaksi", ['user_id' => $uid, 'tipe' => 'checkout', 'jumlah' => 3000, 'keterangan' => 'Keluar / Check-Out (Pembayaran Biaya Parkir)']);
                    sb_update("reservasi", "id=eq." . $booking['id'], ['status' => 'selesai']);
                    kosongkanSlotJikaAda($booking['slot_id']);

                    catatRiwayatSlotReservasiSelesaiWajib($booking['id'], 'Check-out melalui QR reservasi ' . $qr);

                    publishRealtimeSafe('gate_checkout', ['user_id' => $uid, 'kode_booking' => $qr, 'gate' => $gate, 'slot_id' => (int)$booking['slot_id']]);
                    
                    // SELESAI HITUNG LATENSI DAN CATAT
                    if (function_exists('catat_latensi')) catat_latensi('Scan QR Keluar (Reservasi)', (microtime(true) - $start_scan_time) * 1000);
                    echo json_encode(['status' => 'success', 'message' => 'Check-out Berhasil|Saldo -Rp 3.000']); exit;
                }
            } else { echo json_encode(['status' => 'error', 'message' => 'QR Tdk Dikenali!|Atau Tiket Hangus']); exit; }
            
        } else {
            $user = sb_first("profiles", "or=(qr_token_permanen.eq." . urlencode($qr) . ",plat_nomor.eq." . urlencode(str_replace('STIKER-', '', $qr)) . ")");
            
            if ($user) {
                $uid = $user['id'];
                $cek_in = sb_first("reservasi", "user_id=eq.$uid&status=eq.check-in&order=created_at.desc");
                
                if ($cek_in) {
                    if ($gate == 'in') { echo json_encode(['status' => 'error', 'message' => 'Akses Ditolak!|Mobil Sdh di Dalam']); exit; }

                    sb_decrement("profiles", $uid, "saldo", 3000);
                    sb_insert("transaksi", ['user_id' => $uid, 'tipe' => 'checkout', 'jumlah' => 3000, 'keterangan' => 'Keluar / Check-Out (Pembayaran Biaya Parkir)']);
                    sb_update("reservasi", "id=eq." . $cek_in['id'], ['status' => 'selesai']);
                    kosongkanSlotJikaAda($cek_in['slot_id']);

                    if (strpos($cek_in['kode_booking'], 'PK-') === 0) {
                        catatRiwayatSlotReservasiSelesaiWajib($cek_in['id'], 'Check-out melalui QR permanen ' . $qr . ' untuk reservasi ' . $cek_in['kode_booking']);
                    } else {
                        $riwayat_permanen = ambilRiwayatPermanenAktif($uid);
                        if ($riwayat_permanen) {
                            catatRiwayatSlotPermanenSelesaiWajib($riwayat_permanen['id'], 'Check-out melalui QR permanen ' . $qr);
                        }
                    }

                    publishRealtimeSafe('gate_checkout_sticker', ['user_id' => $uid, 'qr_code' => $qr, 'gate' => $gate, 'slot_id' => (int)$cek_in['slot_id']]);
                    
                    // SELESAI HITUNG LATENSI DAN CATAT
                    if (function_exists('catat_latensi')) catat_latensi('Scan Stiker Keluar', (microtime(true) - $start_scan_time) * 1000);
                    echo json_encode(['status' => 'success', 'message' => 'Check-out Berhasil|Saldo -Rp 3.000']); exit;
                }

                $riwayat_permanen = ambilRiwayatPermanenAktif($uid);

                if ($riwayat_permanen) {
                    if ($gate == 'in') { echo json_encode(['status' => 'error', 'message' => 'Akses Ditolak!|Mobil Sdh di Dalam']); exit; }

                    sb_decrement("profiles", $uid, "saldo", 3000);
                    sb_insert("transaksi", ['user_id' => $uid, 'tipe' => 'checkout', 'jumlah' => 3000, 'keterangan' => 'Keluar / Check-Out (Pembayaran Biaya Parkir)']);
                    catatRiwayatSlotPermanenSelesaiWajib($riwayat_permanen['id'], 'Check-out melalui QR permanen ' . $qr);
                    kosongkanSlotJikaAda($riwayat_permanen['slot_id']);

                    publishRealtimeSafe('gate_checkout_permanent', ['user_id' => $uid, 'qr_code' => $qr, 'gate' => $gate, 'slot_id' => !empty($riwayat_permanen['slot_id']) ? (int)$riwayat_permanen['slot_id'] : null]);
                    
                    // SELESAI HITUNG LATENSI DAN CATAT
                    if (function_exists('catat_latensi')) catat_latensi('Scan Stiker Keluar', (microtime(true) - $start_scan_time) * 1000);
                    echo json_encode(['status' => 'success', 'message' => 'Check-out Berhasil|Saldo -Rp 3.000']); exit;
                }

                if ($gate == 'out') { echo json_encode(['status' => 'error', 'message' => 'Akses Ditolak!|Belum Scan Masuk']); exit; }

                $punya_pending = sb_exists("reservasi", "user_id=eq.$uid&status=eq.pending&created_at.gte." . urlencode($expiredAt));
                if ($punya_pending) { echo json_encode(['status' => 'error', 'message' => 'Punya Tiket Aktif!|Gunakan QR Aplikasi']); exit; }

                $all_slots = sb_select("slot", "slot_nomor=lte.4");
                $active_res = sb_select("reservasi", "or=(status.eq.check-in,and(status.eq.pending,created_at.gte." . urlencode($expiredAt) . "))");
                $active_hist = sb_select("riwayat_slot", "status=eq.aktif&slot_id=not.is.null");
                
                $used_ids = [];
                if (is_array($active_res)) foreach($active_res as $r) $used_ids[] = $r['slot_id'];
                if (is_array($active_hist)) foreach($active_hist as $h) $used_ids[] = $h['slot_id'];
                
                $slot_tersedia = 0;
                foreach($all_slots as $s) {
                    if (($s['terisi'] === false || $s['terisi'] === 'f' || $s['terisi'] == 0) && !in_array($s['id'], $used_ids)) {
                        $slot_tersedia++;
                    }
                }
                
                $permanen_menunggu_slot = sb_count("riwayat_slot", "status=eq.aktif&tipe_akses=eq.permanen&slot_id=is.null");
                $slot_tersedia_real = $slot_tersedia - $permanen_menunggu_slot;

                if ($slot_tersedia_real <= 0) {
                    echo json_encode(['status' => 'error', 'message' => 'Mohon Maaf...|Parkir Penuh']); exit;
                }
                
                if ($user['saldo'] < 3000) { echo json_encode(['status' => 'error', 'message' => 'Saldo Tdk Cukup!|Min. Rp 3.000']); exit; }
                
                sb_insert("transaksi", ['user_id' => $uid, 'tipe' => 'parkir', 'jumlah' => 0, 'keterangan' => 'Masuk / Check-In Langsung QR Permanen']);
                catatRiwayatSlotPermanenMulaiWajib(null, $uid, $qr, 'Check-in langsung melalui QR permanen ' . $qr . ' - menunggu deteksi slot fisik');

                publishRealtimeSafe('gate_checkin_permanent', ['user_id' => $uid, 'qr_code' => $qr, 'gate' => $gate, 'slot_id' => null, 'slot_nomor' => null, 'note' => 'slot_id akan diisi oleh sensor IR']);
                
                // SELESAI HITUNG LATENSI DAN CATAT
                if (function_exists('catat_latensi')) catat_latensi('Scan Stiker Masuk', (microtime(true) - $start_scan_time) * 1000);
                echo json_encode(['status' => 'success', 'message' => 'Akses Stiker Valid|Silakan Masuk']); exit;
            } else { echo json_encode(['status' => 'error', 'message' => 'Stiker Tdk Valid!|Atau Tdk Terdaftar']); exit; }
        }
    } catch (Exception $e) {
        $res = ['status' => 'error', 'message' => 'Kesalahan Sistem|Hubungi Admin'];
        echo json_encode($res); exit;
    }
}

// =========================================================================
// 7. ACTION: GET USER LIVE DATA
// =========================================================================
if ($action == 'get_user_live_data') {
    ob_clean();
    $uid = isset($_GET['uid']) ? $_GET['uid'] : '';
    
    $user = sb_first("profiles", "id=eq.$uid&select=saldo");
    $saldo = $user ? $user['saldo'] : 0;
    
    $my_res = sb_first("reservasi", "user_id=eq.$uid&status=eq.pending&created_at=gte." . urlencode($expiredAt));
    $time_left = 0; $has_pending = false;
    
    if ($my_res && !empty($my_res['created_at'])) {
        $clean_date = substr(str_replace('T', ' ', $my_res['created_at']), 0, 19); 
        $elapsed = time() - strtotime($clean_date); 
        $time_left = AUTO_RELEASE_SECONDS - $elapsed;
        if ($time_left < 0) $time_left = 0; 
        $has_pending = true;
    }
    
    $tiket = sb_select("reservasi", "select=*,slot(slot_nomor)&user_id=eq.$uid&or=(status.eq.check-in,and(status.eq.pending,created_at.gte." . urlencode($expiredAt) . "))&order=created_at.desc");
    if(!is_array($tiket)) $tiket = [];
    
    foreach ($tiket as &$t) { 
        $t['tgl_format'] = date('d M Y, H:i', strtotime($t['created_at'])) . ' WIB'; 
        if (isset($t['slot']['slot_nomor'])) {
            $t['slot_nomor'] = $t['slot']['slot_nomor'];
        }
    }
    echo json_encode(['saldo' => (int)$saldo, 'time_left' => $time_left, 'has_pending' => $has_pending, 'tiket' => $tiket]); exit;
}

// =========================================================================
// 8. ACTION: GET DASHBOARD DATA LIVE
// =========================================================================
if ($action == 'get_dashboard_data') {
    ob_clean();
    $limit = 10; $page = isset($_GET['p']) ? (int)$_GET['p'] : 1; $page = ($page < 1) ? 1 : $page; $offset = ($page - 1) * $limit;
    
    $filter_tipe = isset($_GET['tipe']) ? $_GET['tipe'] : '';
    // Dukung filter rentang tanggal (tgl_mulai & tgl_selesai) yang dikirim dari admin_dashboard.php
    $filter_tgl_mulai = isset($_GET['tgl_mulai']) ? trim($_GET['tgl_mulai']) : '';
    $filter_tgl_selesai = isset($_GET['tgl_selesai']) ? trim($_GET['tgl_selesai']) : '';
    $sort_col = isset($_GET['sort_col']) ? $_GET['sort_col'] : 'created_at';
    $sort_dir = (isset($_GET['sort_dir']) && strtolower($_GET['sort_dir']) == 'asc') ? 'asc' : 'desc';

    // Validasi format tanggal (YYYY-MM-DD) agar tidak mengirim query rusak ke Supabase
    $isValidDate = function ($d) {
        if (!$d) return false;
        $parts = explode('-', $d);
        if (count($parts) !== 3) return false;
        return checkdate((int)$parts[1], (int)$parts[2], (int)$parts[0]);
    };
    if (!$isValidDate($filter_tgl_mulai)) $filter_tgl_mulai = '';
    if (!$isValidDate($filter_tgl_selesai)) $filter_tgl_selesai = '';

    $total_user = sb_count("profiles", "role=eq.user");
    $all_profiles = sb_select("profiles", "role=eq.user&select=saldo");
    $total_saldo = 0;
    if(is_array($all_profiles)) foreach($all_profiles as $p) $total_saldo += (int)$p['saldo'];

    $query = "select=*,profiles(nama,plat_nomor)";
    if ($filter_tipe && in_array($filter_tipe, ['topup', 'reservasi', 'parkir', 'checkout', 'batal', 'hangus', 'penalty'])) {
        $query .= "&tipe=eq." . urlencode($filter_tipe);
    }
    // Jika tanggal selesai tidak diisi tapi tanggal mulai diisi (atau sebaliknya),
    // anggap rentang hanya satu hari itu saja supaya hasilnya tetap tepat sesuai tanggal yang dipilih.
    if ($filter_tgl_mulai && !$filter_tgl_selesai) $filter_tgl_selesai = $filter_tgl_mulai;
    if ($filter_tgl_selesai && !$filter_tgl_mulai) $filter_tgl_mulai = $filter_tgl_selesai;

    if ($filter_tgl_mulai) {
        $query .= "&created_at=gte." . urlencode($filter_tgl_mulai . "T00:00:00");
    }
    if ($filter_tgl_selesai) {
        $query .= "&created_at=lte." . urlencode($filter_tgl_selesai . "T23:59:59");
    }

    $total_transaksi = sb_count("transaksi", $query);
    $total_pages = ceil($total_transaksi / $limit);

    $query .= "&order=" . urlencode($sort_col) . "." . $sort_dir;
    $query .= "&limit=$limit&offset=$offset";

    $trx = sb_select("transaksi", $query);
    if(!is_array($trx)) $trx = [];

    $hari_arr = ['Sunday'=>'Minggu', 'Monday'=>'Senin', 'Tuesday'=>'Selasa', 'Wednesday'=>'Rabu', 'Thursday'=>'Kamis', 'Friday'=>'Jumat', 'Saturday'=>'Sabtu'];
    foreach ($trx as &$t) {
        $h_en = date('l', strtotime($t['created_at']));
        $t['hari_indo'] = $hari_arr[$h_en]; 
        $t['tgl_indo'] = date('d M Y', strtotime($t['created_at'])); 
        $t['jam_indo'] = date('H:i', strtotime($t['created_at']));
        $t['nama'] = isset($t['profiles']['nama']) ? $t['profiles']['nama'] : '-';
        $t['plat_nomor'] = isset($t['profiles']['plat_nomor']) ? $t['profiles']['plat_nomor'] : '-';
    }

    echo json_encode(['total_user' => (int)$total_user, 'total_saldo' => (int)$total_saldo, 'total_pages' => $total_pages, 'current_page' => $page, 'transactions' => $trx]); exit;
}

// =========================================================================
// 9. ACTION: UPDATE DARI SENSOR IR (HARDWARE ESP32) - EVENT DRIVEN
// =========================================================================
if ($action == 'update_hardware_slots') {
    ob_clean();
    try {
        $changed = 0; $newlyOccupiedSlots = [];
        
        $oldRows = sb_select("slot", "slot_nomor=lte.4&order=slot_nomor.asc");
        $oldMap = [];
        if (is_array($oldRows)) {
            foreach ($oldRows as $row) {
                $oldMap[(int)$row['slot_nomor']] = ['id' => (int)$row['id'], 'terisi' => ($row['terisi'] === true || $row['terisi'] === 't' || $row['terisi'] == 1)];
            }
        }

        // Ambil data nilai sensor mendukung $_GET, $_POST, dan Raw JSON (Payload MQTT)
        for ($i = 1; $i <= 4; $i++) {
            $key = 's' . $i;
            $val = null;
            
            if (isset($_GET[$key])) {
                $val = $_GET[$key];
            } elseif (isset($_POST[$key])) {
                $val = $_POST[$key];
            } elseif (isset($jsonPayload[$key])) {
                $val = $jsonPayload[$key];
            }

            if ($val !== null) {
                // Mendukung konversi JSON "0" / "1" atau integer murni 0 / 1
                $newBool = ($val == '1' || $val === true || $val === 1);
                $oldBool = isset($oldMap[$i]) ? $oldMap[$i]['terisi'] : false;
                $slotId = isset($oldMap[$i]) ? $oldMap[$i]['id'] : null;

                if ($slotId && !$oldBool && $newBool) {
                    $newlyOccupiedSlots[] = $slotId;
                }

                if ($oldBool !== $newBool) {
                    sb_update("slot", "slot_nomor=eq.$i", ['terisi' => $newBool]);
                    $changed++;
                }
            }
        }

        $assigned = 0;
        foreach ($newlyOccupiedSlots as $slotId) {
            if (assignRiwayatPermanenKeSlotBaru($slotId)) $assigned++;
        }

        if ($changed > 0 || $assigned > 0) {
            publishRealtimeSafe('hardware_slot_updated', ['changed' => $changed, 'assigned_permanent_history' => $assigned]);
        }

        echo json_encode(['status' => 'success', 'message' => 'Database slot berhasil diupdate oleh hardware', 'changed' => $changed, 'assigned_permanent_history' => $assigned]);
    } catch (Exception $e) {
        echo json_encode(['status' => 'error', 'message' => $e->getMessage()]);
    }
    exit;
}

// =========================================================================
// 10. ACTION: DELETE USER (KHUSUS ADMIN)
// =========================================================================
if ($action == 'delete_user') {
    ob_clean();
    if (!isset($_SESSION['role']) || strtolower($_SESSION['role']) !== 'admin') { 
        echo json_encode(['status' => 'error', 'message' => 'Akses ditolak!']); exit; 
    }
    
    $target_uid = $_POST['user_id'];
    if ($target_uid == $_SESSION['user_id']) { 
        echo json_encode(['status' => 'error', 'message' => 'Anda tidak bisa menghapus akun Anda sendiri!']); exit; 
    }
    
    try {
        sb_delete("riwayat_slot", "user_id=eq.$target_uid");
        sb_delete("reservasi", "user_id=eq.$target_uid");
        sb_delete("transaksi", "user_id=eq.$target_uid");
        sb_delete("profiles", "id=eq.$target_uid");

        publishRealtimeSafe('user_deleted', ['user_id' => $target_uid]);
        echo json_encode(['status' => 'success', 'message' => 'Pengguna dan seluruh datanya berhasil dihapus!']);
    } catch (Exception $e) {
        echo json_encode(['status' => 'error', 'message' => 'Gagal menghapus: ' . $e->getMessage()]);
    }
    exit;
}
?>