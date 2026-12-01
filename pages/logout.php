<?php
declare(strict_types=1);

require dirname(__DIR__) . '/src/bootstrap.php';

if (!is_post() || !csrf_verify($_POST['csrf'] ?? null)) {
    http_response_code(400);
    exit('Bad request');
}

Auth::logout();
redirect('pages/login.php');
