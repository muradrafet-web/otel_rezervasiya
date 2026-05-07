<?php
declare(strict_types=1);

require_once __DIR__ . '/db_connect.php';

start_session();
unset($_SESSION['manager_user_id'], $_SESSION['manager_name']);
session_regenerate_id(true);

header('Location: admin_login.php');
exit;

