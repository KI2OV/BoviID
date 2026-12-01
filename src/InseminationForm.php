<?php
declare(strict_types=1);

/**
 * Manual insemination entry (form: pages/insemination.php).
 * Field validation is shared with the other event forms via FormInput;
 * create() performs the write in one transaction together with the audit log.
 */
final class InseminationForm
{
    /**
     * Validate and normalize the form input.
     *
     * @param array<string, mixed> $input raw posted values
     * @param array<int, string> $bullsById the farm's bulls [id => display name]
     * @return array{errors: list<string>, values: array{
     *     event_date: ?string, bull_id: ?int, bull_raw: ?string,
     *     technician: ?string, heat_detection: ?string, sexed_semen: ?int,
     *     ultrasound_date: ?string, ultrasound_result: string, note: ?string}}
     */
    public static function validate(array $input, ?string $birthDate, array $bullsById): array
    {
        $errors = [];
        $values = [
            'event_date' => null,
            'bull_id' => null,
            'bull_raw' => null,
            'technician' => null,
            'heat_detection' => null,
            'sexed_semen' => null,
            'ultrasound_date' => null,
            'ultrasound_result' => 'unknown',
            'note' => null,
        ];

        $date = FormInput::date((string)($input['event_date'] ?? ''), $errors, 'Дата осеменения', 'Укажите дату осеменения.');
        if ($date !== null) {
            $values['event_date'] = $date;
            FormInput::checkDateRange($date, $birthDate, $errors, 'Дата осеменения');
        }

        // Bull: a row from the farm's list, or manual text with bull_id NULL
        // (the same pattern as the diagnosis on the treatment form).
        $choice = (string)($input['bull_id'] ?? '');
        if ($choice === 'other') {
            $values['bull_raw'] = FormInput::text((string)($input['bull_raw'] ?? ''), true, 'Бык', 150, $errors);
        } elseif ($choice !== '' && ctype_digit($choice) && isset($bullsById[(int)$choice])) {
            $values['bull_id'] = (int)$choice;
        } else {
            $errors[] = 'Выберите быка из списка или укажите вручную.';
        }

        $values['technician'] = FormInput::text((string)($input['technician'] ?? ''), false, 'Техник', 100, $errors);
        $values['heat_detection'] = FormInput::text((string)($input['heat_detection'] ?? ''), false, 'Течение охоты', 50, $errors);

        // "" = not specified (NULL), "1" = yes, "0" = no.
        $sexed = (string)($input['sexed_semen'] ?? '');
        if ($sexed === '1') {
            $values['sexed_semen'] = 1;
        } elseif ($sexed === '0') {
            $values['sexed_semen'] = 0;
        }

        // Optional ultrasound date, still a past date that is not before birth.
        $ultrasoundRaw = trim((string)($input['ultrasound_date'] ?? ''));
        if ($ultrasoundRaw !== '') {
            $ultrasound = FormInput::date($ultrasoundRaw, $errors, 'Дата УЗИ', 'Укажите дату УЗИ.');
            if ($ultrasound !== null) {
                $values['ultrasound_date'] = $ultrasound;
                FormInput::checkDateRange($ultrasound, $birthDate, $errors, 'Дата УЗИ');
            }
        }

        // An ultrasound cannot precede the insemination it belongs to.
        if ($values['event_date'] !== null
            && $values['ultrasound_date'] !== null
            && $values['ultrasound_date'] < $values['event_date']
        ) {
            $errors[] = 'Дата УЗИ не может быть раньше даты осеменения.';
        }

        $result = (string)($input['ultrasound_result'] ?? '');
        $values['ultrasound_result'] = in_array($result, ['pregnant', 'open', 'unknown'], true)
            ? $result
            : 'unknown';
        $values['note'] = FormInput::text((string)($input['note'] ?? ''), false, 'Примечание', 255, $errors);

        return ['errors' => $errors, 'values' => $values];
    }

    /**
     * Insert the insemination in one transaction: lock the animal row
     * (re-checks farm, status and sex), verify the bull, reject a duplicate
     * for the same date and bull, write the row and the audit entry.
     *
     * @throws DomainException with a Russian message when the row cannot be written
     */
    public static function create(int $farmId, int $animalId, array $values): int
    {
        if ($values['event_date'] === null || ($values['bull_id'] === null && $values['bull_raw'] === null)) {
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
                throw new DomainException('Осеменение можно записывать только для животных в стаде.');
            }
            if ($animal['sex'] === 'M') {
                throw new DomainException('Осеменение нельзя записывать для животного мужского пола.');
            }

            // The bull must belong to this farm (same check as the select).
            if ($values['bull_id'] !== null && Db::value(
                'SELECT 1 FROM bulls WHERE id = ? AND farm_id = ? LIMIT 1',
                [$values['bull_id'], $farmId]
            ) === null) {
                throw new DomainException('Бык не найден.');
            }

            $duplicate = Db::value(
                "SELECT 1 FROM inseminations
                  WHERE animal_id = ? AND farm_id = ? AND event_date = ?
                    AND (bull_id <=> ?)
                    AND LOWER(COALESCE(bull_raw, '')) = LOWER(COALESCE(?, ''))
                  LIMIT 1",
                [$animalId, $farmId, $values['event_date'], $values['bull_id'], $values['bull_raw']]
            );
            if ($duplicate !== null) {
                throw new DomainException('Осеменение на эту дату с этим быком уже записано.');
            }

            $id = Db::insert('inseminations', [
                'farm_id' => $farmId,
                'animal_id' => $animalId,
                'event_date' => $values['event_date'],
                'bull_id' => $values['bull_id'],
                'bull_raw' => $values['bull_raw'],
                'technician' => $values['technician'],
                'heat_detection' => $values['heat_detection'],
                'sexed_semen' => $values['sexed_semen'],
                'ultrasound_date' => $values['ultrasound_date'],
                'ultrasound_result' => $values['ultrasound_result'],
                'note' => $values['note'],
            ]);

            Audit::log(
                'insemination',
                $id,
                'create',
                [
                    'date' => $values['event_date'],
                    'bull_id' => $values['bull_id'],
                    'bull_raw' => $values['bull_raw'],
                    'technician' => $values['technician'],
                    'heat_detection' => $values['heat_detection'],
                    'sexed_semen' => $values['sexed_semen'],
                    'ultrasound_date' => $values['ultrasound_date'],
                    'ultrasound_result' => $values['ultrasound_result'],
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
