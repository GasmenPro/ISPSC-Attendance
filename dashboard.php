<?php
require_once __DIR__ . '/config/auth.php';
$u = current_user();
header('Location: ' . ($u ? $u['role'] . '/dashboard.php' : 'index.php'));
