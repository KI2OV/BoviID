<?php
declare(strict_types=1);

/**
 * Manual milk test entry (form: pages/milk_test.php).
 * Field validation is shared with the treatment form via FormInput;
 * create() performs the write in one transaction together with the audit log.
 */
final class MilkTestForm
{
    /**
     * Validate and normalize the form input.
     *
     * @param array<string, mixed> $input raw posted values
     * @return array{errors: list<string>, values: array{
     *     date: ?string, milk_kg: ?float, fat_pct: ?float, protein_pct: ?float, scc_thousand: ?int}}
     */
    public static function validate(array $input, ?string $birthDate): array
    {
        $errors = [];
        $values = [
            'date' => null,
            'milk_kg' => null,
            'fat_pct' => null,
            'protein_pct' => null,
            'scc_thousand' => null,
        ];

        $date = FormInput::date((string)($input['test_date'] ?? ''), $errors, 'Дата дойки', 'Укажите дату дойки.');
        if ($date !== null) {
            $values['date'] = $date;
            FormInput::checkDateRange($date, $birthDate, $errors, 'Дата дойки');
        }

        // Ranges fit the column types (DECIMAL(5,1), DECIMAL(4,2), INT UNSIGNED)
        // and reject values no cow can produce; nothing is silently rounded.
        $values['milk_kg'] = FormInput::decimal(
            (string)($input['milk_kg'] ?? ''), true, 'Удой, кг', 0.1, 99.9, 1, $errors
        );
        $values['fat_pct'] = FormInput::decimal(
            (string)($input['fat_pct'] ?? ''), false, 'Жир, %', 0.1, 40.0, 2, $errors
        );
        $values['protein_pct'] = FormInput::decimal(
            (string)($input['protein_pct'] ?? ''), false, 'Белок, %', 0.1, 20.0, 2, $errors
        );
        $values['scc_thousand'] = FormInput::integer(
            (string)($input['scc_thousand'] ?? ''), false, 'Клетки, тыс./мл', 0, 10000, $errors
        );

        return ['errors' => $errors, 'values' => $values];
    }

    /**
     * Insert the test in one transaction: lock the animal row (re-checks farm,
     * status and sex), reject a duplicate for the same date, write the row and
     * the audit entry. Concurrent submits serialize on the row lock.
     *
     * @param array{date: ?string, milk_kg: ?float, fat_pct: ?float, protein_pct: ?float, scc_thousand: ?int} $values
     * @throws DomainException with a Russian message when the row cannot be written
     */
    public static function create(int $farmId, int $animalId, array $values): int
    {
        if ($values['date'] === null || $values['milk_kg'] === null) {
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
                throw new DomainException('Контрольную дойку можно записывать только для животных в стаде.');
            }
            if ($animal['sex'] === 'M') {
                throw new DomainException('Контрольную дойку нельзя записывать для животного мужского пола.');
            }

            $duplicate = Db::value(
                'SELECT 1 FROM milk_tests WHERE animal_id = ? AND farm_id = ? AND test_date = ? LIMIT 1',
                [$animalId, $farmId, $values['date']]
            );
            if ($duplicate !== null) {
                throw new DomainException('Контрольная дойка на эту дату уже записана.');
            }

            $id = Db::insert('milk_tests', [
                'farm_id' => $farmId,
                'animal_id' => $animalId,
                'test_date' => $values['date'],
                'milk_kg' => $values['milk_kg'],
                'fat_pct' => $values['fat_pct'],
                'protein_pct' => $values['protein_pct'],
                'scc_thousand' => $values['scc_thousand'],
            ]);

            Audit::log(
                'milk_test',
                $id,
                'create',
                [
                    'date' => $values['date'],
                    'milk_kg' => $values['milk_kg'],
                    'fat_pct' => $values['fat_pct'],
                    'protein_pct' => $values['protein_pct'],
                    'scc_thousand' => $values['scc_thousand'],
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
