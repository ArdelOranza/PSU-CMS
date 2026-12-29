-- Checks that v_psu_glance_stats follows added and deactivated records.
-- Run the whole file in one session, after `php artisan migrate`.
-- Everything is rolled back, so no test rows are kept.
START TRANSACTION;

SELECT '1. before' AS step, v.* FROM v_psu_glance_stats v;

INSERT INTO campuses (code, name, status) VALUES ('ZZTEST', 'ZZ Test Campus', 'active');
INSERT INTO colleges (campus_id, created_by, name, code, status)
SELECT campus_id, (SELECT MIN(user_id) FROM users), 'ZZ Test College', 'ZZTEST', 'active' FROM campuses WHERE code = 'ZZTEST';
INSERT INTO departments (college_id, campus_id, created_by, name, code, status)
SELECT college_id, campus_id, created_by, 'ZZ Test Department', 'ZZTEST', 'active' FROM colleges WHERE code = 'ZZTEST';
INSERT INTO programs (college_id, created_by, name, code, status)
SELECT college_id, created_by, 'ZZ Test Program', 'ZZTEST', 'active' FROM colleges WHERE code = 'ZZTEST';
INSERT INTO faculty_staff (campus_id, first_name, last_name, status)
SELECT campus_id, 'ZZTest', 'ZZTest', 'active' FROM campuses WHERE code = 'ZZTEST';

SELECT '2. after adding (each +1)' AS step, v.* FROM v_psu_glance_stats v;

UPDATE faculty_staff SET status = 'inactive' WHERE first_name = 'ZZTest' AND last_name = 'ZZTest';
UPDATE programs      SET status = 'inactive' WHERE code = 'ZZTEST';
UPDATE departments   SET status = 'inactive' WHERE code = 'ZZTEST';
UPDATE colleges      SET status = 'inactive' WHERE code = 'ZZTEST';
UPDATE campuses      SET status = 'inactive' WHERE code = 'ZZTEST';

SELECT '3. after deactivating (same as before)' AS step, v.* FROM v_psu_glance_stats v;

ROLLBACK;
