<?php
declare(strict_types=1);

/**
 * Manual vaccination / treatment procedure entry (form: pages/vaccination.php).
 * Field validation is shared with the other event forms via FormInput;
 * create() performs the write in one transaction together with the audit log.
 */
final class VaccinationForm
{
    /**
     * Validate and normalize the form input.
     *
     * @param array<string, mixed> $input raw posted values
     * @return array{errors: list<string>, values: array{
     *     event_date: ?string, procedure_name: ?string, drug: ?string,
     *     batch_no: ?string, result: ?string}}
     */
    public static function validate(array $input, ?string $birthDate): array
    {
        $errors = [];
        $values = [
            'event_date' => null,
            'procedure_name' => null,
            'drug' => null,
            'batch_no' => null,
            'result' => null,
        ];

        $date = FormInput::date((string)($input['event_date'] ?? ''), $errors, 'Дата мероприятия', 'Укажите дату мероприятия.');
        if ($date !== null) {
            $values['event_date'] = $date;
            FormInput::checkDateRange($date, $birthDate, $errors, 'Дата мероприятия');
        }

        // procedure_name is NOT NULL in the schema: the name of the event.
        $values['procedure_name'] = FormInput::text(
            (string)($input['procedure_name'] ?? ''), true, 'Название мероприятия', 150, $errors
        );
        $values['drug'] = FormInput::text((string)($input['drug'] ?? ''), false, 'Препарат', 200, $errors);
        $values['batch_no'] = FormInput::text((string)($input['batch_no'] ?? ''), false, 'Партия', 60, $errors);
        $values['result'] = FormInput::text((string)($input['result'] ?? ''), false, 'Результат', 100, $errors);

        return ['errors' => $errors, 'values' => $values];
    }

    /**
     * Insert the procedure in one transaction: lock the animal row (re-checks
     * farm and status), reject a duplicate for the same date and procedure,
     * write the row and the audit entry.
     *
     * @throws DomainException with a Russian message when the row cannot be written
     */
    public static function create(int $farmId, int $animalId, array $values): int
    {
        if ($values['event_date'] === null || $values['procedure_name'] === null) {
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
                throw new DomainException('Вакцинацию можно записывать только для животных в стаде.');
            }

            $procedure = $values['procedure_name'];
            $duplicate = Db::value(
                'SELECT 1 FROM vet_procedures
                  WHERE animal_id = ? AND farm_id = ? AND event_date = ?
                    AND LOWER(TRIM(procedure_name)) = LOWER(?)
                  LIMIT 1',
                [$animalId, $farmId, $values['event_date'], $procedure]
            );
            if ($duplicate !== null) {
                throw new DomainException('Такое мероприятие на эту дату уже записано.');
            }

            $id = Db::insert('vet_procedures', [
                'farm_id' => $farmId,
                'animal_id' => $animalId,
                'match_quality' => 'exact',
                'animal_ref' => null,
                'event_date' => $values['event_date'],
                'procedure_name' => $procedure,
                'drug' => $values['drug'],
                'batch_no' => $values['batch_no'],
                'result' => $values['result'],
            ]);

            Audit::log(
                'vaccination',
                $id,
                'create',
                [
                    'date' => $values['event_date'],
                    'procedure' => $procedure,
                    'drug' => $values['drug'],
                    'batch_no' => $values['batch_no'],
                    'result' => $values['result'],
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
