<?php
session_start();

// Destroy session
session_unset();
session_destroy();

// Clear persistent cookies
setcookie('gm_user_id',  '', time() - 3600, '/');
setcookie('gm_fullname', '', time() - 3600, '/');
setcookie('gm_role',     '', time() - 3600, '/');

header("Location: ../index.php");
exit();
?>