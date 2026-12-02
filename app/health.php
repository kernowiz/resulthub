<?php
// ALB health check target: /health.php
// Deliberately does NOT touch the database by default. If the DB had a blip and every
// web server reported "unhealthy", the ASG would replace ALL of them at once.
// Use /health.php?deep=1 yourself to check DB connectivity.
if (isset($_GET['deep'])) {
    require 'config.php';
    try {
        db()->query('SELECT 1');
        echo 'OK (web + db)';
    } catch (Throwable $e) {
        http_response_code(500);
        echo 'DB UNREACHABLE';
    }
    exit;
}
echo 'OK';
