-- Rule verification: SCC > 400 on the validation period.
-- Window: a mastitis vet record strictly after the test date, up to +45 days.
-- Expected: 807 flagged tests, 99 with a mastitis record (12.27%).
-- Replace farm_id / dates only if the split changes.

SELECT
    COUNT(*) AS flagged,
    SUM(EXISTS(
        SELECT 1
          FROM vet_cases v
         WHERE v.animal_id = m.animal_id
           AND v.diagnosis_id = 1              -- canonical "Мастит" (all synonyms mapped)
           AND v.event_date > m.test_date
           AND v.event_date <= DATE_ADD(m.test_date, INTERVAL 45 DAY)
    )) AS positives
FROM milk_tests m
WHERE m.farm_id = 1
  AND m.scc_thousand > 400
  AND m.test_date BETWEEN '2025-01-01' AND '2026-09-14';
