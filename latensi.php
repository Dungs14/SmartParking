<?php
// File: latensi.php
date_default_timezone_set('Asia/Jakarta'); // WIB (UTC+7) - samakan dgn file lain
require_once 'supabase.php'; // Memanggil koneksi Supabase

/**
 * Ubah timestamp dari Supabase menjadi waktu WIB.
 *
 * Supabase menyimpan created_at dalam UTC. Kalau string-nya sudah membawa
 * offset (mis. "...+00:00" atau "...Z"), PHP memakai offset itu. Kalau tidak
 * membawa offset (kolom bertipe `timestamp` tanpa time zone), string dianggap
 * UTC - bukan waktu lokal server. Baru setelah itu dikonversi ke Asia/Jakarta.
 *
 * @param  string|null $ts     Nilai created_at dari Supabase
 * @param  string      $format Format keluaran ala date()
 * @return string
 */
function waktu_wib($ts, $format = 'd-m-Y H:i:s') {
    if (empty($ts)) {
        return '-';
    }
    try {
        // Argumen ke-2 hanya dipakai bila string TIDAK punya offset sendiri
        $dt = new DateTime($ts, new DateTimeZone('UTC'));
        $dt->setTimezone(new DateTimeZone('Asia/Jakarta'));
        return $dt->format($format);
    } catch (Exception $e) {
        return '-';
    }
}

// 1. Menangkap parameter
$filter_tipe = $_GET['tipe'] ?? '';
$sort_order  = $_GET['sort'] ?? 'desc';
$is_export   = isset($_GET['export']) && in_array($_GET['export'], ['excel', 'csv'], true);
$is_ajax     = isset($_GET['ajax']) && $_GET['ajax'] == '1'; // Penanda request dari JavaScript

// 2. Menyusun URL API Supabase
$url = SUPABASE_URL . '/rest/v1/latency_logs?select=*';

if ($filter_tipe !== '') {
    $url .= '&tipe_proses=eq.' . urlencode($filter_tipe);
}
$url .= '&order=created_at.' . $sort_order;

// 3. Eksekusi cURL
$ch = curl_init($url);
curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
curl_setopt($ch, CURLOPT_HTTPHEADER, [
    'apikey: ' . SUPABASE_KEY,
    'Authorization: Bearer ' . SUPABASE_KEY
]);
$response = curl_exec($ch);
curl_close($ch);

$latensi_data = json_decode($response, true);

// =========================================================================
// 4A. LOGIKA UNTUK AJAX (AUTO-REFRESH)
// Jika request datang dari JS, kita hanya merender HTML isi tabelnya saja (<tr>...</tr>)
// =========================================================================
if ($is_ajax) {
    if (!empty($latensi_data) && is_array($latensi_data) && !isset($latensi_data['error'])) {
        foreach ($latensi_data as $row) {
            echo "<tr>";
            echo "<td>" . waktu_wib($row['created_at']) . "</td>";
            echo "<td><span class='badge'>" . htmlspecialchars($row['tipe_proses']) . "</span></td>";
            echo "<td class='ms-highlight'>" . (int) round((float) $row['latency_ms']) . " ms</td>";
            echo "</tr>";
        }
    } else {
        echo "<tr><td colspan='3' class='text-center'>Belum ada data latensi yang tercatat untuk filter ini.</td></tr>";
    }
    exit; // Hentikan script agar tidak merender sisa HTML
}

// =========================================================================
// 4B. LOGIKA EXPORT EXCEL
// =========================================================================
if ($is_export) {
    $rows = (!empty($latensi_data) && is_array($latensi_data) && !isset($latensi_data['error']))
        ? $latensi_data
        : [];

    // ---------------------------------------------------------------------
    // 4B-1. EXPORT CSV  (?export=csv)  -> paling aman untuk diolah lagi
    // ---------------------------------------------------------------------
    if (($_GET['export'] ?? '') === 'csv') {
        $filename = "Data_Latensi_" . date('Ymd_His') . ".csv";
        header("Content-Type: text/csv; charset=UTF-8");
        header("Content-Disposition: attachment; filename=\"$filename\"");
        header("Pragma: no-cache");
        header("Expires: 0");

        $out = fopen('php://output', 'w');
        fwrite($out, "\xEF\xBB\xBF");           // BOM biar UTF-8 kebaca Excel
        fputcsv($out, ['Waktu (Timestamp)', 'Tipe Proses', 'Latensi (ms)']);
        foreach ($rows as $row) {
            fputcsv($out, [
                waktu_wib($row['created_at'], 'Y-m-d H:i:s'),
                (string) $row['tipe_proses'],
                (int) round((float) $row['latency_ms']),   // integer, bukan float
            ]);
        }
        fclose($out);
        exit;
    }

    // ---------------------------------------------------------------------
    // 4B-2. EXPORT EXCEL (?export=excel)
    // Format sel dipaksa eksplisit lewat mso-number-format supaya Excel
    // TIDAK menebak sendiri (penyebab angka latensi berubah jadi tanggal).
    //   \@  = teks   |   0  = angka bulat tanpa desimal
    // ---------------------------------------------------------------------
    $filename = "Data_Latensi_" . date('Ymd_His') . ".xls";
    header("Content-Type: application/vnd.ms-excel; charset=UTF-8");
    header("Content-Disposition: attachment; filename=\"$filename\"");
    header("Pragma: no-cache");
    header("Expires: 0");

    echo "\xEF\xBB\xBF";
    echo '<html xmlns:x="urn:schemas-microsoft-com:office:excel">';
    echo '<head><meta http-equiv="Content-Type" content="text/html; charset=UTF-8">';
    echo '<style>';
    echo 'td, th { mso-number-format:"\@"; }';   // default semua sel = TEKS
    echo '.col-num { mso-number-format:"0"; mso-style-textalign:right; }';
    echo 'th { background:#1abc9c; color:#fff; font-weight:bold; }';
    echo '</style></head><body>';

    echo '<table border="1">';
    echo '<tr>';
    echo '<th>Waktu (Timestamp)</th>';
    echo '<th>Tipe Proses</th>';
    echo '<th>Latensi (ms)</th>';
    echo '</tr>';

    if ($rows) {
        foreach ($rows as $row) {
            // Timestamp ISO (Y-m-d) -> tidak ambigu antar locale
            $waktu = waktu_wib($row['created_at'], 'Y-m-d H:i:s');
            // Latensi dibulatkan ke integer milidetik -> tidak ada float,
            // tidak ada titik/koma yang bisa ditafsir Excel sebagai tanggal
            $ms = (int) round((float) $row['latency_ms']);

            echo '<tr>';
            echo '<td>' . htmlspecialchars($waktu) . '</td>';
            echo '<td>' . htmlspecialchars((string) $row['tipe_proses']) . '</td>';
            echo '<td class="col-num">' . $ms . '</td>';
            echo '</tr>';
        }
    } else {
        echo '<tr><td colspan="3">Tidak ada data</td></tr>';
    }

    echo '</table></body></html>';
    exit;
}
?>

<!DOCTYPE html>
<html lang="id">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Monitoring Latensi Sistem</title>
    <style>
        body { background-color: #f4f7f6; font-family: 'Segoe UI', Tahoma, Geneva, Verdana, sans-serif; padding: 20px; }
        .latency-container { max-width: 900px; margin: 0 auto; background: #fff; padding: 25px; border-radius: 8px; box-shadow: 0 4px 10px rgba(0,0,0,0.1); }
        .header-title { display: flex; justify-content: space-between; align-items: center; border-bottom: 2px solid #eee; padding-bottom: 15px; margin-bottom: 20px; }
        h2 { color: #333; margin: 0; }
        
        /* Styling Filter & Form */
        .filter-box { background: #f8f9fa; padding: 15px; border-radius: 6px; margin-bottom: 20px; display: flex; gap: 15px; align-items: center; flex-wrap: wrap; }
        .filter-box select, .filter-box button { padding: 8px 12px; border: 1px solid #ccc; border-radius: 4px; font-size: 14px; }
        .btn-primary { background: #007bff; color: white; border: none; cursor: pointer; }
        .btn-primary:hover { background: #0056b3; }
        .btn-success { background: #28a745; color: white; border: none; cursor: pointer; text-decoration: none; padding: 8px 12px; border-radius: 4px; font-size: 14px; display: inline-block; }
        .btn-success:hover { background: #218838; }
        
        /* Auto Refresh Toggle */
        .toggle-container { display: flex; align-items: center; gap: 8px; font-size: 14px; color: #555; font-weight: bold;}
        .switch { position: relative; display: inline-block; width: 40px; height: 20px; }
        .switch input { opacity: 0; width: 0; height: 0; }
        .slider { position: absolute; cursor: pointer; top: 0; left: 0; right: 0; bottom: 0; background-color: #ccc; transition: .4s; border-radius: 20px; }
        .slider:before { position: absolute; content: ""; height: 14px; width: 14px; left: 3px; bottom: 3px; background-color: white; transition: .4s; border-radius: 50%; }
        input:checked + .slider { background-color: #007bff; }
        input:checked + .slider:before { transform: translateX(20px); }
        
        /* Styling Table */
        .latency-table { width: 100%; border-collapse: collapse; margin-top: 10px; }
        .latency-table th, .latency-table td { border-bottom: 1px solid #eee; padding: 12px 15px; text-align: left; }
        .latency-table th { background-color: #f8f9fa; color: #555; font-weight: 600; text-transform: uppercase; font-size: 13px; }
        .latency-table tr:hover { background-color: #f9f9f9; }
        .ms-highlight { font-weight: bold; color: #d9534f; font-size: 16px; }
        .badge { padding: 5px 12px; border-radius: 20px; font-size: 13px; background: #e3f2fd; color: #1565c0; display: inline-block; font-weight: 500; }
        .text-center { text-align: center; color: #888; font-style: italic; }
    </style>
</head>
<body>

    <div class="latency-container">
        
        <div class="header-title">
            <h2>Monitoring Latensi Sistem</h2>
            <!-- Toggle Auto Refresh -->
            <div class="toggle-container">
                <label class="switch">
                    <input type="checkbox" id="autoRefreshToggle" checked>
                    <span class="slider"></span>
                </label>
                <span>Auto Refresh (5s)</span>
            </div>
        </div>
        
        <!-- Form Filter & Sorting -->
        <div class="filter-box">
            <form method="GET" action="" style="display: flex; gap: 15px; width: 100%; align-items: center;">
                <div>
                    <label for="tipe"><strong>Filter:</strong></label>
                    <select name="tipe" id="tipe">
                        <option value="">Semua Proses</option>
                        <option value="Action Reservasi ke DB" <?= $filter_tipe == 'Action Reservasi ke DB' ? 'selected' : '' ?>>Action Reservasi</option>
                        <option value="Batal Reservasi ke DB" <?= $filter_tipe == 'Batal Reservasi ke DB' ? 'selected' : '' ?>>Batal Reservasi</option>
                        <option value="Scan QR Masuk (Reservasi)" <?= $filter_tipe == 'Scan QR Masuk (Reservasi)' ? 'selected' : '' ?>>Scan QR Masuk</option>
                        <option value="Scan QR Keluar (Reservasi)" <?= $filter_tipe == 'Scan QR Keluar (Reservasi)' ? 'selected' : '' ?>>Scan QR Keluar</option>
                        <option value="Validasi QR s.d Servo Masuk Terbuka" <?= $filter_tipe == 'Validasi QR s.d Servo Masuk Terbuka' ? 'selected' : '' ?>>Servo Masuk Terbuka (ESP32)</option>
                        <option value="Validasi QR s.d Servo Keluar Terbuka" <?= $filter_tipe == 'Validasi QR s.d Servo Keluar Terbuka' ? 'selected' : '' ?>>Servo Keluar Terbuka (ESP32)</option>
                    </select>
                </div>
                
                <div>
                    <label for="sort"><strong>Urutkan:</strong></label>
                    <select name="sort" id="sort">
                        <option value="desc" <?= $sort_order == 'desc' ? 'selected' : '' ?>>Terbaru</option>
                        <option value="asc" <?= $sort_order == 'asc' ? 'selected' : '' ?>>Terlama</option>
                    </select>
                </div>
                
                <button type="submit" class="btn-primary">Terapkan</button>
                
                <a href="?tipe=<?= urlencode($filter_tipe) ?>&sort=<?= urlencode($sort_order) ?>&export=excel" class="btn-success" style="margin-left: auto;">
                    &#x1F4E5; Export Excel
                </a>
                <a href="?tipe=<?= urlencode($filter_tipe) ?>&sort=<?= urlencode($sort_order) ?>&export=csv" class="btn-success" style="background:#6c757d;">
                    &#x1F4C4; Export CSV
                </a>
            </form>
        </div>
        
        <!-- Tabel Data -->
        <table class="latency-table">
            <thead>
                <tr>
                    <th>Waktu (Timestamp)</th>
                    <th>Tipe Proses</th>
                    <th>Latensi (ms)</th>
                </tr>
            </thead>
            <tbody id="tableBody">
                <?php if (!empty($latensi_data) && is_array($latensi_data) && !isset($latensi_data['error'])): ?>
                    <?php foreach ($latensi_data as $row): ?>
                        <tr>
                            <td><?php echo waktu_wib($row['created_at']); ?></td>
                            <td><span class="badge"><?php echo htmlspecialchars($row['tipe_proses']); ?></span></td>
                            <td class="ms-highlight"><?php echo (int) round((float) $row['latency_ms']); ?> ms</td>
                        </tr>
                    <?php endforeach; ?>
                <?php else: ?>
                    <tr>
                        <td colspan="3" class="text-center">Belum ada data latensi yang tercatat untuk filter ini.</td>
                    </tr>
                <?php endif; ?>
            </tbody>
        </table>
    </div>

    <!-- SCRIPT AUTO REFRESH -->
    <script>
        let refreshInterval;
        const toggleBtn = document.getElementById('autoRefreshToggle');
        const tableBody = document.getElementById('tableBody');

        function fetchLatestData() {
            // Ambil URL saat ini (termasuk filter parameter jika ada)
            const url = new URL(window.location.href);
            // Tambahkan parameter ajax=1 agar PHP hanya mengembalikan tag <tr>
            url.searchParams.set('ajax', '1');

            fetch(url)
                .then(response => response.text())
                .then(html => {
                    tableBody.innerHTML = html;
                })
                .catch(error => console.error('Error fetching data:', error));
        }

        function startAutoRefresh() {
            // Jalankan fungsi fetchLatestData setiap 5000 ms (5 detik)
            refreshInterval = setInterval(fetchLatestData, 5000);
        }

        function stopAutoRefresh() {
            clearInterval(refreshInterval);
        }

        // Event listener saat toggle diubah
        toggleBtn.addEventListener('change', function() {
            if(this.checked) {
                startAutoRefresh();
            } else {
                stopAutoRefresh();
            }
        });

        // Jalankan auto refresh otomatis saat halaman pertama dibuka
        if(toggleBtn.checked) {
            startAutoRefresh();
        }
    </script>
</body>
</html>