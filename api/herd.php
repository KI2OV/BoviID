<?php
declare(strict_types=1);

require dirname(__DIR__) . '/src/bootstrap.php';

Auth::requireLoginJson();

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'GET') {
    json_err('Метод не поддерживается. Используйте GET.', 405);
}

if (!Auth::canView('dashboard')) {
    json_err('Недостаточно прав для просмотра обзора стада.', 403);
}

$action = ApiInput::string($_GET, 'action', '');
if ($action === null) {
    json_err('Некорректный параметр action.', 400);
}
if ($action !== 'summary') {
    json_err('Неизвестное действие.', 404);
}

try {
    json_ok((new HerdRepository())->summary());
} catch (Throwable $e) {
    error_log('API herd error: ' . $e->getMessage());
    json_err(cfg('debug') ? $e->getMessage() : 'Ошибка базы данных. Подробности в журнале сервера.', 500);
}
