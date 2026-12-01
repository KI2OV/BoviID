<?php
declare(strict_types=1);

require __DIR__ . '/src/bootstrap.php';

if (Auth::user() !== null) {
    redirect(Auth::homePath());
}
redirect('pages/login.php');
