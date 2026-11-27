<?php

require 'supabase.php';

$data = sb_select("profiles");

echo "<pre>";
print_r($data);