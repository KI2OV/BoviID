<?php
declare(strict_types=1);

/**
 * Manual group movement entry (form: pages/movement.php).
 * Field validation is shared with the other event forms via FormInput;
 * create() performs the write in one transaction together with the audit log
 * and keeps animals.group_id in sync, exactly like the import does.
 */
final class MovementForm
{
    /**
     * Validate and normalize the form input.
     *
     * @param array<string, mixed> $input raw posted values
     * @param array<int, string> $groupsById the farm's groups [id => name]
     * @return array{errors: list<string>, values: array{
     *     event_date: ?string, from_group_id: ?int, to_group_id: ?int, reason: ?string}}
     */
    public static function validate(array $input, ?string $birthDate, array $groupsById): array
    {
        $errors = [];
        $values = [
            'event_date' => null,
            'from_group_id' => null,
            'to_group_id' => null,
            'reason' => null,
        ];

        $date = FormInput::date((string)($input['event_date'] ?? ''), $errors, 'Дата перемещения', 'Укажите дату перемещения.');
        if ($date !== null) {
            $values['event_date'] = $date;
            FormInput::checkDateRange($date, $birthDate, $errors, 'Дата перемещения');
        }

        // Both groups must belong to this farm; "from" may stay empty
        // (the animal comes from the group it is currently in).
        $from = (string)($input['from_group_id'] ?? '');
        if ($from !== '') {
            if (ctype_digit($from) && isset($groupsById[(int)$from])) {
                $values['from_group_id'] = (int)$from;
            } else {
                $errors[] = 'Группа «откуда» не найдена.';
            }
        }

        $to = (string)($input['to_group_id'] ?? '');
        if ($to === '' || !ctype_digit($to) || !isset($groupsById[(int)$to])) {
            $errors[] = 'Выберите группу, куда перемещается животное.';
        } else {
            $values['to_group_id'] = (int)$to;
            if ($values['from_group_id'] === $values['to_group_id']) {
                $errors[] = 'Группы «откуда» и «куда» совпадают.';
            }
        }

        $values['reason'] = FormInput::text((string)($input['reason'] ?? ''), false, 'Основание', 150, $errors);

        return ['errors' => $errors, 'values' => $values];
    }

    /**
     * Insert the movement in one transaction: lock the animal row (re-checks
     * farm and status), verify the groups, reject a duplicate for the same
     * date and destination, write the row, move the animal to the new group
     * and write the audit entry.
     *
     * @throws DomainException with a Russian message when the row cannot be written
     */
    public static function create(int $farmId, int $animalId, array $values): int
    {
        if ($values['event_date'] === null || $values['to_group_id'] === null) {
            throw new DomainException('Заполните обязательные поля.');
        }
        $pdo = Db::pdo();
        $pdo->beginTransaction();
        try {
            $stmt = $pdo->prepare('SELECT id, status FROM animals WHERE id = ? AND farm_id = ? FOR UPDATE');
            $stmt->execute([$animalId, $farmId]);
            $animal = $stmt->fetch();
            if ($animal === false) {
                throw new DomainException('Животное не найдено.');
            }
            if ($animal['status'] !== 'in_herd') {
                throw new DomainException('Перемещение можно записывать только для животных в стаде.');
            }

            $toName = Db::value(
                'SELECT name FROM herd_groups WHERE id = ? AND farm_id = ?',
                [$values['to_group_id'], $farmId]
            );
            if ($toName === null) {
                throw new DomainException('Группа «куда» не найдена.');
            }
            if ($values['from_group_id'] !== null && Db::value(
                'SELECT name FROM herd_groups WHERE id = ? AND farm_id = ?',
                [$values['from_group_id'], $farmId]
            ) === null) {
                throw new DomainException('Группа «откуда» не найдена.');
            }

            $duplicate = Db::value(
                'SELECT 1 FROM movements
                  WHERE animal_id = ? AND farm_id = ? AND event_date = ? AND to_group_id = ?
                  LIMIT 1',
                [$animalId, $farmId, $values['event_date'], $values['to_group_id']]
            );
            if ($duplicate !== null) {
                throw new DomainException('Перемещение в эту группу на эту дату уже записано.');
            }

            $id = Db::insert('movements', [
                'farm_id' => $farmId,
                'animal_id' => $animalId,
                'event_date' => $values['event_date'],
                'from_group_id' => $values['from_group_id'],
                'to_group_id' => $values['to_group_id'],
                'reason' => $values['reason'],
            ]);

            // Same sync as the import: the animal lives in its latest group.
            // The row was just inserted, so a backdated movement can never
            // overwrite a newer group.
            $latestGroup = Db::value(
                'SELECT to_group_id FROM movements
                  WHERE animal_id = ? AND farm_id = ? AND to_group_id IS NOT NULL
                  ORDER BY event_date DESC, id DESC LIMIT 1',
                [$animalId, $farmId]
            );
            if ($latestGroup !== null) {
                Db::run(
                    'UPDATE animals SET group_id = ? WHERE id = ? AND farm_id = ?',
                    [$latestGroup, $animalId, $farmId]
                );
            }

            $fromName = null;
            if ($values['from_group_id'] !== null) {
                $fromName = Db::value(
                    'SELECT name FROM herd_groups WHERE id = ? AND farm_id = ?',
                    [$values['from_group_id'], $farmId]
                );
            }

            Audit::log(
                'movement',
                $id,
                'create',
                [
                    'date' => $values['event_date'],
                    'from' => $fromName,
                    'to' => $toName,
                    'reason' => $values['reason'],
                ],
                'app',
                $animalId
            );

            $pdo->commit();
            return $id;
        } catch (Throwable $e) {
            $pdo->rollBack();
            throw $e;
        }
    }
}
