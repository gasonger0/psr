-- ============================================================
-- Чистка данных прода после фиксов 2026-12-09/10 (Task 5 плана)
-- ВЫПОЛНЯТЬ ТОЛЬКО ПОСЛЕ ДЕПЛОЯ НОВОГО КОДА и ТОЛЬКО С БЭКАПАМИ (шаг 1)
-- ============================================================

-- Шаг 1: резервные копии (обязательно)
CREATE TABLE slots_backup_20261208 AS SELECT * FROM slots WHERE date = '2026-12-08';
CREATE TABLE lines_extra_backup_20261208 AS SELECT * FROM lines_extra WHERE date = '2026-12-08';
CREATE TABLE products_plan_backup_20261208 AS SELECT * FROM products_plan WHERE date = '2026-12-08';

-- Шаг 2: планы смен 08.12/09.12 несут дату предыдущего дня —
-- перештамповываем дату на колонку date (ночь isDay=0 кончается на следующие сутки)
UPDATE products_plan
SET started_at = TIMESTAMP(date, TIME(started_at)),
    ended_at = CASE
        WHEN isDay = 0 THEN TIMESTAMP(DATE_ADD(date, INTERVAL 1 DAY), TIME(ended_at))
        ELSE TIMESTAMP(date, TIME(ended_at))
    END
WHERE date IN ('2026-12-08', '2026-12-09')
  AND DATE(started_at) <> date;

-- Шаг 3: окна линий — то же самое
UPDATE lines_extra
SET started_at = TIMESTAMP(date, TIME(started_at)),
    ended_at = CASE
        WHEN isDay = 0 THEN TIMESTAMP(DATE_ADD(date, INTERVAL 1 DAY), TIME(ended_at))
        ELSE TIMESTAMP(date, TIME(ended_at))
    END
WHERE date IN ('2026-12-08', '2026-12-09')
  AND DATE(started_at) <> date;

-- Шаг 4: лог «8:00–16:18» (перенос начала линии 14 на 09.12):
-- правильное окно простоя 09.12 08:00 -> 09.12 09:00
UPDATE logs
SET started_at = '2026-12-09 08:00:00',
    ended_at   = '2026-12-09 09:00:00'
WHERE log_id = 29;

-- Шаг 5: инвертированные слоты (созданы старым кодом, данные невосстановимы)
DELETE FROM slots WHERE date = '2026-12-08' AND started_at >= ended_at;

-- Шаг 6: точные дубли (оставить минимальный slot_id)
DELETE s1 FROM slots s1
JOIN slots s2
  ON s2.worker_id = s1.worker_id AND s2.line_id = s1.line_id
 AND s2.started_at = s1.started_at AND s2.ended_at = s1.ended_at
 AND s2.date = s1.date AND s2.isDay = s1.isDay
 AND s2.slot_id < s1.slot_id
WHERE s1.date = '2026-12-08';

-- Шаг 7: проверка (должно вернуть 0 строк в первых двух запросах)
SELECT 'инверсии остались' AS check_name, COUNT(*) c
FROM slots WHERE date = '2026-12-08' AND started_at >= ended_at;

SELECT 'слоты вне окна линии' AS check_name, COUNT(*) c
FROM slots s
LEFT JOIN lines_extra le
  ON le.line_id = s.line_id AND le.date = s.date AND le.isDay = s.isDay
WHERE s.date = '2026-12-08'
  AND (le.line_id IS NULL
       OR s.started_at < le.started_at
       OR s.ended_at > le.ended_at);

SELECT 'лог 29 после правки' AS check_name;
SELECT log_id, line_id, action, started_at, ended_at, date FROM logs WHERE log_id = 29;
