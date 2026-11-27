<?php
// File: latency_helper.php
require_once 'supabase.php';

/**
 * Fungsi untuk mencatat latensi ke Supabase
 * 
 * @param string $tipe_proses Nama proses (contoh: 'Action Reservasi ke DB')
 * @param float $waktu_ms Nilai latensi dalam milidetik
 */
function catat_latensi($tipe_proses, $waktu_ms) {
    $url = SUPABASE_URL . '/rest/v1/latency_logs';
    
    // Siapkan data yang akan dikirim (sesuai kolom di tabel Supabase)
    $data = json_encode([
        'tipe_proses' => $tipe_proses,
        'latency_ms'  => round($waktu_ms, 2) // Dibulatkan 2 angka di belakang koma
    ]);

    // Inisialisasi cURL
    $ch = curl_init($url);
    curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
    curl_setopt($ch, CURLOPT_POST, true);
    curl_setopt($ch, CURLOPT_POSTFIELDS, $data);
    curl_setopt($ch, CURLOPT_HTTPHEADER, [
        'apikey: ' . SUPABASE_KEY,
        'Authorization: Bearer ' . SUPABASE_KEY,
        'Content-Type: application/json',
        'Prefer: return=minimal' // Optimasi agar API tidak mengembalikan seluruh data setelah insert
    ]);
    
    // Eksekusi dan tutup cURL
    $response = curl_exec($ch);
    curl_close($ch);
    
    return $response;
}
?>