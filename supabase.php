<?php

//==================================================
// SUPABASE CONFIG
//==================================================

$localConfig = __DIR__ . '/supabase_config.local.php';
if (file_exists($localConfig)) {
    require_once $localConfig;
}

if (!defined('SUPABASE_URL')) {
    $envUrl = getenv('SUPABASE_URL');
    define('SUPABASE_URL', $envUrl !== false ? $envUrl : ($_ENV['SUPABASE_URL'] ?? ''));
}

if (!defined('SUPABASE_KEY')) {
    $envKey = getenv('SUPABASE_KEY');
    define('SUPABASE_KEY', $envKey !== false ? $envKey : ($_ENV['SUPABASE_KEY'] ?? ''));
}

//==================================================
// REQUEST
//==================================================

function supabase_request($method, $endpoint, $query = '', $data = null)
{
    $url = SUPABASE_URL . "/rest/v1/" . $endpoint;

    if (!empty($query)) {
        // ltrim digunakan agar tidak terjadi double '?' jika query sudah mengandung '?'
        $url .= "?" . ltrim($query, '?'); 
    }

    $headers = [
        "apikey: " . SUPABASE_KEY,
        "Authorization: Bearer " . SUPABASE_KEY,
        "Content-Type: application/json",
        "Prefer: return=representation"
    ];

    $ch = curl_init($url);

    curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
    curl_setopt($ch, CURLOPT_CUSTOMREQUEST, $method);
    curl_setopt($ch, CURLOPT_HTTPHEADER, $headers);
    curl_setopt($ch, CURLOPT_TIMEOUT, 30); // Timeout agar aplikasi tidak hang jika server lambat

    if ($data !== null) {
        curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($data));
    }

    $response = curl_exec($ch);

    if (curl_errno($ch)) {
        throw new Exception("cURL Error: " . curl_error($ch));
    }

    $status = curl_getinfo($ch, CURLINFO_HTTP_CODE);

    curl_close($ch);

    return [
        'status' => $status,
        'data' => json_decode($response, true)
    ];
}

//==================================================
// SELECT
//==================================================

function sb_select($table, $query = '')
{
    $r = supabase_request("GET", $table, $query);

    // Jika terjadi error dari sisi Supabase (misal tabel tidak ada atau RLS block)
    if ($r['status'] >= 400) {
        return []; 
    }

    return $r['data'];
}

//==================================================
// FIRST
//==================================================

function sb_first($table, $query = '')
{
    // Tambahkan limit=1 untuk menghemat bandwidth
    if (strpos($query, 'limit=') === false) {
        $query .= (empty($query) ? "" : "&") . "limit=1";
    }

    $rows = sb_select($table, $query);

    if (empty($rows)) {
        return null;
    }

    return $rows[0];
}

//==================================================
// INSERT
//==================================================

function sb_insert($table, $data)
{
    $r = supabase_request("POST", $table, '', $data);

    if ($r['status'] >= 400) {
        return false; // Mengembalikan false jika insert gagal
    }

    return $r['data'];
}

//==================================================
// UPDATE
//==================================================

function sb_update($table, $query, $data)
{
    $r = supabase_request("PATCH", $table, $query, $data);

    if ($r['status'] >= 400) {
        return false; // Mengembalikan false jika update gagal
    }

    return $r['data'];
}

//==================================================
// DELETE
//==================================================

function sb_delete($table, $query)
{
    $r = supabase_request("DELETE", $table, $query);

    if ($r['status'] >= 400) {
        return false; 
    }

    return $r['data'];
}

//==================================================
// EXISTS
//==================================================

function sb_exists($table, $query = '')
{
    // Cukup panggil 1 data saja untuk memverifikasi eksistensi
    if (strpos($query, 'limit=') === false) {
        $query .= (empty($query) ? "" : "&") . "limit=1";
    }

    $rows = sb_select($table, $query);

    return !empty($rows);
}

//==================================================
// COUNT (Telah Dioptimalkan)
//==================================================

function sb_count($table, $query = '')
{
    // Optimasi Ekstra: Menggunakan metode HEAD dan header Prefer: count=exact
    // Cara ini membuat API mengembalikan jumlah total tanpa harus mendownload baris data.
    
    $url = SUPABASE_URL . "/rest/v1/" . $table;
    if (!empty($query)) {
        $url .= "?" . ltrim($query, '?');
    }

    $headers = [
        "apikey: " . SUPABASE_KEY,
        "Authorization: Bearer " . SUPABASE_KEY,
        "Range-Unit: items",
        "Prefer: count=exact"
    ];

    $ch = curl_init($url);
    curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
    curl_setopt($ch, CURLOPT_CUSTOMREQUEST, "HEAD"); // HEAD: Cuma ambil info/header, bukan isi datanya
    curl_setopt($ch, CURLOPT_HEADER, true); 
    curl_setopt($ch, CURLOPT_NOBODY, true);
    curl_setopt($ch, CURLOPT_HTTPHEADER, $headers);

    $response = curl_exec($ch);
    $status = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    
    $count = 0;
    
    // Supabase mengembalikan total count di dalam string HTTP Response "Content-Range: 0-9/45"
    if ($status >= 200 && $status < 300) {
        // Regex untuk menangkap angka total di belakang garis miring (/)
        if (preg_match('/content-range:\s*(?:\d+-\d+|\*)\/(\d+)/i', $response, $matches)) {
            $count = (int)$matches[1];
        }
    }

    curl_close($ch);
    return $count;
}

//==================================================
// INCREMENT
//==================================================

function sb_increment($table, $id, $field, $jumlah)
{
    $row = sb_first(
        $table,
        "id=eq." . urlencode($id)
    );

    if (!$row) {
        return false;
    }

    $baru = $row[$field] + $jumlah;

    $update = sb_update(
        $table,
        "id=eq." . urlencode($id),
        [$field => $baru]
    );

    // Pastikan update sukses sebelum mengembalikan nilai baru
    if (!$update) {
        return false;
    }

    return $baru;
}

//==================================================
// DECREMENT
//==================================================

function sb_decrement($table, $id, $field, $jumlah)
{
    return sb_increment(
        $table,
        $id,
        $field,
        -$jumlah
    );
}

?>