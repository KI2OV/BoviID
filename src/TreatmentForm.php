<?php
declare(strict_types=1);

/**
 * Manual treatment entry (form: pages/treatment.php).
 * Field validation is shared with the milk test form via FormInput;
 * create() performs the write in one transaction together with the audit log.
 */
final class TreatmentForm
{
    /**
     * Validate and normalize the form input.
     *
     * @param array<string, mixed> $input raw posted values
     * @param array<int, string> $diagnosesById the farm's diagnoses [id => canonical name]
     * @return array{errors: list<string>, values: array{
     *     event_date: ?string, diagnosis_id: ?int, diagnosis_raw: ?string,
     *     drug: ?string, dose: ?string, route: ?string,
     *     course_days: ?int, milk_withdrawal_days: ?int}}
     */
    public static function validate(array $input, ?string $birthDate, array $diagnosesById): array
    {
        $errors = [];
        $values = [
            'event_date' => null,
            'diagnosis_id' => null,
            'diagnosis_raw' => null,
            'drug' => null,
            'dose' => null,
            'route' => null,
            'course_days' => null,
            'milk_withdrawal_days' => null,
        ];

        $date = FormInput::date((string)($input['event_date'] ?? ''), $errors, 'Дата лечения', 'Укажите дату лечения.');
        if ($date !== null) {
            $values['event_date'] = $date;
            FormInput::checkDateRange($date, $birthDate, $errors, 'Дата лечения');
        }

        // Diagnosis: a row from the farm's list, or custom text with diagnosis_id NULL.
        $choice = (string)($input['diagnosis_id'] ?? '');
        if ($choice === 'other') {
            $values['diagnosis_id'] = null;
            $values['diagnosis_raw'] = FormInput::text((string)($input['diagnosis_raw'] ?? ''), true, 'Диагноз', 200, $errors);
        } elseif ($choice !== '' && ctype_digit($choice) && isset($diagnosesById[(int)$choice])) {
            $values['diagnosis_id'] = (int)$choice;
            $values['diagnosis_raw'] = $diagnosesById[(int)$choice];
        } else {
            // Empty select value, a tampered id, or an id from another farm.
            $errors[] = 'Выберите диагноз из списка или укажите свой.';
        }

        $values['drug'] = FormInput::text((string)($input['drug'] ?? ''), true, 'Препарат', 200, $errors);
        $values['dose'] = FormInput::text((string)($input['dose'] ?? ''), false, 'Доза', 100, $errors);
        $values['route'] = FormInput::text((string)($input['route'] ?? ''), false, 'Способ введения', 50, $errors);
        $values['course_days'] = FormInput::integer(
            (string)($input['course_days'] ?? ''), false, 'Курс, дней', 0, 365, $errors
        );
        $values['milk_withdrawal_days'] = FormInput::integer(
            (string)($input['milk_withdrawal_days'] ?? ''), false, 'Ожидание по молоку, дней', 0, 365, $errors
        );

        return ['errors' => $errors, 'values' => $values];
    }

    /**
     * Insert the case in one transaction: lock the animal row (re-checks farm
     * and status), verify the diagnosis and reject a duplicate for the same
     * date and drug, write the row and the audit entry.
     *
     * @throws DomainException with a Russian message when the row cannot be written
     */
    public static function create(int $farmId, int $animalId, array $values): int
    {
        if ($values['event_date'] === null || $values['drug'] === null) {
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
                throw new DomainException('Лечение можно записывать только для животных в стаде.');
            }

            // Canonical diagnosis name, verified inside the transaction.
            $diagnosisRaw = $values['diagnosis_raw'];
            if ($values['diagnosis_id'] !== null) {
                $name = Db::value(
                    'SELECT name FROM diagnoses WHERE id = ? AND farm_id = ?',
                    [$values['diagnosis_id'], $farmId]
                );
                if ($name === null) {
                    throw new DomainException('Диагноз не найден.');
                }
                $diagnosisRaw = $name;
            }

            $drug = trim((string)$values['drug']);
            $duplicate = Db::value(
                'SELECT 1 FROM vet_cases
                  WHERE animal_id = ? AND farm_id = ? AND event_date = ?
                    AND LOWER(TRIM(drug)) = LOWER(?) LIMIT 1',
                [$animalId, $farmId, $values['event_date'], $drug]
            );
            if ($duplicate !== null) {
                throw new DomainException('Лечение на эту дату с этим препаратом уже записано.');
            }

            $user = Auth::user();
            $vetName = trim((string)($user['full_name'] ?? ''));
            if ($vetName !== '') {
                // vet_name is VARCHAR(100), users.full_name is VARCHAR(150).
                $vetName = function_exists('mb_substr') ? mb_substr($vetName, 0, 100) : substr($vetName, 0, 100);
            } else {
                $vetName = null;
            }

            $id = Db::insert('vet_cases', [
                'farm_id' => $farmId,
                'animal_id' => $animalId,
                'match_quality' => 'exact',
                'animal_ref' => null,
                'event_date' => $values['event_date'],
                'diagnosis_id' => $values['diagnosis_id'],
                'diagnosis_raw' => $diagnosisRaw,
                'drug' => $drug,
                'dose' => $values['dose'],
                'route' => $values['route'],
                'course_days' => $values['course_days'],
                'milk_withdrawal_days' => $values['milk_withdrawal_days'],
                'vet_name' => $vetName,
            ]);

            Audit::log(
                'treatment',
                $id,
                'create',
                [
                    'date' => $values['event_date'],
                    'diagnosis' => $diagnosisRaw,
                    'drug' => $drug,
                    'dose' => $values['dose'],
                    'route' => $values['route'],
                    'course_days' => $values['course_days'],
                    'milk_withdrawal_days' => $values['milk_withdrawal_days'],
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
