<?php
declare(strict_types=1);

require dirname(__DIR__) . '/src/bootstrap.php';

Auth::requireLoginJson();

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'GET') {
    json_err('Метод не поддерживается. Используйте GET.', 405);
}

$action = ApiInput::string($_GET, 'action', '');
if ($action === null) {
    json_err('Некорректный параметр action.', 400);
}

$repository = new AnimalRepository();

try {
    switch ($action) {
        case 'list':
            if (!Auth::canView('animals')) {
                json_err('Недостаточно прав для просмотра списка животных.', 403);
            }
            $query = ApiInput::string($_GET, 'q');
            if ($query === null) {
                json_err('Некорректный параметр q.', 400);
            }
            $status = ApiInput::string($_GET, 'status', 'all');
            if ($status === null || !in_array($status, ['all', 'in_herd', 'sold', 'culled', 'died', 'other'], true)) {
                json_err('Некорректный параметр status.', 400);
            }
            $groupId = ApiInput::nonNegativeInt($_GET, 'group', 0);
            if ($groupId === null) {
                json_err('Некорректный параметр group.', 400);
            }
            $limit = ApiInput::nonNegativeInt($_GET, 'limit', 50);
            if ($limit === null || $limit < 1 || $limit > 200) {
                json_err('Некорректный параметр limit (от 1 до 200).', 400);
            }
            $offset = ApiInput::nonNegativeInt($_GET, 'offset', 0);
            if ($offset === null || $offset > 100000) {
                json_err('Некорректный параметр offset.', 400);
            }
            json_ok($repository->list($query, $status, $groupId, $limit, $offset));

        case 'passport':
            if (!Auth::canView('passport')) {
                json_err('Недостаточно прав для просмотра паспорта.', 403);
            }
            $animalId = ApiInput::nonNegativeInt($_GET, 'id', 0);
            if ($animalId === null || $animalId < 1) {
                json_err('Некорректный параметр id.', 400);
            }
            $passport = $repository->passport($animalId);
            if ($passport === null) {
                json_err('Животное не найдено.', 404);
            }
            json_ok($passport);

        default:
            json_err('Неизвестное действие.', 404);
    }
} catch (Throwable $e) {
    error_log('API animals error: ' . $e->getMessage());
    json_err(cfg('debug') ? $e->getMessage() : 'Ошибка базы данных. Подробности в журнале сервера.', 500);
}
