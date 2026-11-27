<?php
require 'db_config.php';

try {
    $stmt = $conn->query('SELECT NOW()');
    $row = $stmt->fetch();

    echo 'Koneksi berhasil!';
    echo '<br>';
    echo $row['now'];
} catch (Exception $e) {
    echo $e->getMessage();
}
?>