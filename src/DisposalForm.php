<?php
declare(strict_types=1);

/**
 * Manual disposal entry (form: pages/disposal.php).
 * Field validation is shared with the other event forms via FormInput;
 * create() performs the write in one transaction together with the audit log
 * and keeps animals.status in sync, exactly like the import does.
 */
final class DisposalForm
{
    private const KINDS = ['sold', 'culled', 'died', 'other'];

    /**
     * Validate and normalize the form input.
     *
     * @param array<string, mixed> $input raw posted values
     * @return array{errors: list<string>, values: array{
     *     event_date: ?string, kind: ?string, reason: ?string,
     *     weight_kg: ?float, doc_no: ?string}}
     */
    public static function validate(array $input, ?string $birthDate): array
    {
        $errors = [];
        $values = [
            'event_date' => null,
            'kind' => null,
            'reason' => null,
            'weight_kg' => null,
            'doc_no' => null,
        ];

        $date = FormInput::date((string)($input['event_date'] ?? ''), $errors, 'Дата выбытия', 'Укажите дату выбытия.');
        if ($date !== null) {
            $values['event_date'] = $date;
            FormInput::checkDateRange($date, $birthDate, $errors, 'Дата выбытия');
        }

        $kind = (string)($input['kind'] ?? '');
        if (in_array($kind, self::KINDS, true)) {
            $values['kind'] = $kind;
        } else {
            $errors[] = 'Выберите вид выбытия.';
        }

        $values['reason'] = FormInput::text((string)($input['reason'] ?? ''), false, 'Причина', 200, $errors);
        // DECIMAL(6,1): live weight of a culled animal.
        $values['weight_kg'] = FormInput::decimal(
            (string)($input['weight_kg'] ?? ''), false, 'Живой вес, кг', 1.0, 9999.9, 1, $errors
        );
        $values['doc_no'] = FormInput::text((string)($input['doc_no'] ?? ''), false, 'Номер акта', 60, $errors);

        return ['errors' => $errors, 'values' => $values];
    }

    /**
     * Insert the disposal in one transaction: lock the animal row (re-checks
     * farm and status), reject a second disposal on the same date, write the
     * row, move the animal to the matching status and write the audit entry.
     *
     * @throws DomainException with a Russian message when the row cannot be written
     */
    public static function create(int $farmId, int $animalId, array $values): int
    {
        if ($values['event_date'] === null || $values['kind'] === null) {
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
                throw new DomainException('Выбытие можно записывать только для животных в стаде.');
            }

            $duplicate = Db::value(
                'SELECT 1 FROM disposals WHERE animal_id = ? AND farm_id = ? AND event_date = ? LIMIT 1',
                [$animalId, $farmId, $values['event_date']]
            );
            if ($duplicate !== null) {
                throw new DomainException('Выбытие на эту дату уже записано.');
            }

            $id = Db::insert('disposals', [
                'farm_id' => $farmId,
                'animal_id' => $animalId,
                'event_date' => $values['event_date'],
                'kind' => $values['kind'],
                'reason' => $values['reason'],
                'weight_kg' => $values['weight_kg'],
                'doc_no' => $values['doc_no'],
            ]);

            // Same sync as the import: kind and status share the same values.
            // The row was just inserted, so a backdated disposal can never
            // overwrite a newer status.
            $latestKind = Db::value(
                'SELECT kind FROM disposals
                  WHERE animal_id = ? AND farm_id = ?
                  ORDER BY event_date DESC, id DESC LIMIT 1',
                [$animalId, $farmId]
            );
            if ($latestKind !== null) {
                Db::run(
                    'UPDATE animals SET status = ? WHERE id = ? AND farm_id = ?',
                    [$latestKind, $animalId, $farmId]
                );
            }

            Audit::log(
                'disposal',
                $id,
                'create',
                [
                    'date' => $values['event_date'],
                    'kind' => $values['kind'],
                    'reason' => $values['reason'],
                    'weight_kg' => $values['weight_kg'],
                    'doc_no' => $values['doc_no'],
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
