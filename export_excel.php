<?php
session_start();
// Pastikan db_config.php sudah memuat supabase.php
require 'db_config.php';

// Pastikan hanya admin yang bisa mengakses
if (!isset($_SESSION['user_id']) || strtolower($_SESSION['role']) !== 'admin') {
    die("Akses Ditolak! Anda belum login sebagai Admin.");
}

$uid = $_SESSION['user_id'];

// Verifikasi admin ke server Supabase (keamanan ekstra jika akun dihapus)
$admin = sb_first("profiles", "id=eq." . urlencode($uid));
if (!$admin || strtolower($admin['role']) !== 'admin') {
    session_destroy();
    die("Akses Ditolak! Akun tidak valid.");
}

// Konfigurasi Header untuk export ke format Excel
header("Content-Type: application/vnd-ms-excel");
header("Content-Disposition: attachment; filename=Laporan_Transaksi_SmartParking.xls");
header("Pragma: no-cache");
header("Expires: 0");

// Mengambil data transaksi beserta relasinya ke tabel profiles
// Menggunakan Resource Embedding Supabase
$query = "select=*,profiles(nama,plat_nomor)&order=created_at.desc";
$data = sb_select("transaksi", $query);

// Jika API gagal atau kosong, pastikan $data berupa array agar foreach tidak error
if (!is_array($data)) {
    $data = [];
}
?>

<table border="1">
    <thead>
        <tr style="background-color: #1abc9c; color: white;">
            <th>Waktu Transaksi</th>
            <th>Nama User</th>
            <th>Plat Nomor</th>
            <th>Tipe Transaksi</th>
            <th>Nominal (Rp)</th>
            <th>Keterangan Lengkap</th>
        </tr>
    </thead>
    <tbody>
        <?php foreach($data as $d): ?>
        <?php 
            // Memetakan data relasi dari format JSON Supabase
            // Supabase mengembalikan relasi dalam bentuk nested object/array
            $nama = isset($d['profiles']['nama']) ? $d['profiles']['nama'] : '-';
            $plat = isset($d['profiles']['plat_nomor']) ? $d['profiles']['plat_nomor'] : '-';
            
            // Jaga-jaga jika Supabase mengembalikan array of objects
            if (isset($d['profiles'][0]['nama'])) {
                $nama = $d['profiles'][0]['nama'];
                $plat = $d['profiles'][0]['plat_nomor'];
            }
        ?>
        <tr>
            <!-- Konversi karakter khusus menjadi entitas HTML untuk keamanan (XSS protection) -->
            <td><?= htmlspecialchars($d['created_at'] ?? '') ?></td>
            <td><?= htmlspecialchars($nama) ?></td>
            <td><?= htmlspecialchars($plat) ?></td>
            <td><?= htmlspecialchars(strtoupper($d['tipe'] ?? '')) ?></td>
            <td><?= htmlspecialchars($d['jumlah'] ?? '0') ?></td>
            <td><?= htmlspecialchars($d['keterangan'] ?? '') ?></td>
        </tr>
        <?php endforeach; ?>
    </tbody>
</table>