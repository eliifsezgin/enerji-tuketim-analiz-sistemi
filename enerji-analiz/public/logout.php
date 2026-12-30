<?php
/**
 * logout.php
 * Oturumu sonlandırır - FAZ 2
 */

require_once __DIR__ . '/../includes/config.php';
require_once __DIR__ . '/../includes/auth.php';

$_SESSION = [];
session_destroy();

header('Location: login.php');
exit;