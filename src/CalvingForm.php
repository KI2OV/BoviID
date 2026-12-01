<?php
declare(strict_types=1);

/**
 * Manual calving entry (form: pages/calving.php).
 * Field validation is shared with the other event forms via FormInput;
 * create() performs the write in one transaction together with the audit log.
 */
final class CalvingForm
{
    /**
     * Validate and normalize the form input.
     *
     * @param array<string, mixed> $input raw posted values
     * @return array{errors: list<string>, values: array{
     *     event_date: ?string, lactation_no: ?int, calf_sex: ?string,
     *     calf_weight_kg: ?float, course: ?string, note: ?string}}
     */
    public static function validate(array $input, ?string $birthDate): array
    {
        $errors = [];
        $values = [
            'event_date' => null,
            'lactation_no' => null,
            'calf_sex' => null,
            'calf_weight_kg' => null,
            'course' => null,
            'note' => null,
        ];

        $date = FormInput::date((string)($input['event_date'] ?? ''), $errors, 'Дата отёла', 'Укажите дату отёла.');
        if ($date !== null) {
            $values['event_date'] = $date;
            FormInput::checkDateRange($date, $birthDate, $errors, 'Дата отёла');
        }

        // TINYINT UNSIGNED: a plausible lactation number, never guessed here.
        $values['lactation_no'] = FormInput::integer(
            (string)($input['lactation_no'] ?? ''), false, 'Номер лактации', 1, 30, $errors
        );

        $sex = (string)($input['calf_sex'] ?? '');
        $values['calf_sex'] = in_array($sex, ['F', 'M'], true) ? $sex : null;

        // DECIMAL(5,1): a calf weighs from 1 to 150 kg.
        $values['calf_weight_kg'] = FormInput::decimal(
            (string)($input['calf_weight_kg'] ?? ''), false, 'Вес телёнка, кг', 1.0, 150.0, 1, $errors
        );

        $values['course'] = FormInput::text((string)($input['course'] ?? ''), false, 'Ход отёла', 100, $errors);
        $values['note'] = FormInput::text((string)($input['note'] ?? ''), false, 'Примечание', 255, $errors);

        return ['errors' => $errors, 'values' => $values];
    }

    /**
     * Insert the calving in one transaction: lock the animal row (re-checks
     * farm, status and sex), reject a second calving on the same date, write
     * the row and the audit entry.
     *
     * @throws DomainException with a Russian message when the row cannot be written
     */
    public static function create(int $farmId, int $animalId, array $values): int
    {
        if ($values['event_date'] === null) {
            throw new DomainException('Заполните обязательные поля.');
        }
        $pdo = Db::pdo();
        $pdo->beginTransaction();
        try {
            $stmt = $pdo->prepare('SELECT id, status, sex FROM animals WHERE id = ? AND farm_id = ? FOR UPDATE');
            $stmt->execute([$animalId, $farmId]);
            $animal = $stmt->fetch();
            if ($animal === false) {
                throw new DomainException('Животное не найдено.');
            }
            if ($animal['status'] !== 'in_herd') {
                throw new DomainException('Отёл можно записывать только для животных в стаде.');
            }
            if ($animal['sex'] === 'M') {
                throw new DomainException('Отёл нельзя записывать для животного мужского пола.');
            }

            $duplicate = Db::value(
                'SELECT 1 FROM calvings WHERE animal_id = ? AND farm_id = ? AND event_date = ? LIMIT 1',
                [$animalId, $farmId, $values['event_date']]
            );
            if ($duplicate !== null) {
                throw new DomainException('Отёл на эту дату уже записан.');
            }

            $id = Db::insert('calvings', [
                'farm_id' => $farmId,
                'animal_id' => $animalId,
                'event_date' => $values['event_date'],
                'lactation_no' => $values['lactation_no'],
                'calf_sex' => $values['calf_sex'],
                'calf_weight_kg' => $values['calf_weight_kg'],
                'course' => $values['course'],
                'note' => $values['note'],
            ]);

            Audit::log(
                'calving',
                $id,
                'create',
                [
                    'date' => $values['event_date'],
                    'lactation_no' => $values['lactation_no'],
                    'calf_sex' => $values['calf_sex'],
                    'calf_weight_kg' => $values['calf_weight_kg'],
                    'course' => $values['course'],
                    'note' => $values['note'],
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
