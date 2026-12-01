-- BoviID demo users: Docker/local demo only. Do NOT run on the production server.
-- Passwords: admin123 / zoo123 / vet123 / op123 / man123
SET NAMES utf8mb4;

-- ---------------------------------------------------------------- users
-- Demo passwords: admin123 / zoo123 / vet123 / op123 / man123
INSERT INTO users (id, farm_id, login, pass_hash, full_name, role) VALUES
(1, 1, 'admin',    '$2y$10$o4qZdLeMxo2aCcmTIUm9uOx7WtpCJtBf0.wAp1G20lUuoCz5rYzL2', 'Администратор', 'admin'),
(2, 1, 'zootech',  '$2y$10$wDg4hLNOyUe59OlSSK20SehZYe2P9/vSZhNwDjlchman6UYow0xF.', 'Зоотехник', 'zootech'),
(3, 1, 'vet',      '$2y$10$qoWgjLXn0e0Pdc9kbAdOF.BkuY.S/jnhHsIDT8jKioOK2aicGrlWO', 'Ветврач', 'vet'),
(4, 1, 'operator', '$2y$10$QcQ726tVpADmYswpeW2MEu.C5VksPXD7n3qDRLXCMx7EL/L6SWNay', 'Оператор доения', 'operator'),
(5, 1, 'manager',  '$2y$10$rHcOPNYGtYHKGMAddY6gA.stcBgiCrWG7wiDGb3PhBY0FqSoETp5W', 'Руководитель', 'manager')
ON DUPLICATE KEY UPDATE pass_hash = VALUES(pass_hash), full_name = VALUES(full_name), role = VALUES(role);
