<?php
declare(strict_types=1);

// Step 9, part 2: campuses, colleges, departments and programs.

/** Is this value already used by another row? $table and columns are fixed by the caller. */
function isTaken(string $table, string $column, mixed $value, string $idColumn, ?int $ignoreId): bool
{
    return (bool) value("SELECT 1 FROM $table WHERE $column = ? AND $idColumn <> ?", [$value, $ignoreId ?? 0]);
}

function rowExists(string $table, string $idColumn, mixed $id): bool
{
    return filter_var($id, FILTER_VALIDATE_INT) !== false
        && (bool) value("SELECT 1 FROM $table WHERE $idColumn = ?", [(int) $id]);
}

/** Trimmed request fields; empty strings become null. */
function cleanInput(string ...$names): array
{
    $data = [];
    foreach ($names as $name) {
        $data[$name] = clean(input()[$name] ?? null);
    }
    return $data;
}

function statusError(mixed $status): ?string
{
    if ($status === null) {
        return 'The status field is required.';
    }
    return in_array($status, ['active', 'inactive'], true) ? null : 'The selected status is invalid.';
}

/** Error for a short code made of the allowed characters. */
function codeError(mixed $code, string $pattern, string $table, string $idColumn, ?int $id): ?string
{
    if ($error = textError('code', $code, 20)) {
        return $error;
    }
    if (!preg_match($pattern, $code)) {
        return 'The code field format is invalid.';
    }
    return isTaken($table, 'code', $code, $idColumn, $id) ? 'The code has already been taken.' : null;
}

function requiredIdError(string $label, mixed $value, string $table, string $idColumn): ?string
{
    if ($value === null) {
        return "The $label field is required.";
    }
    return rowExists($table, $idColumn, $value) ? null : "The selected $label is invalid.";
}

function stopIfInvalid(array $errors): void
{
    if ($errors = array_filter($errors)) {
        invalid($errors);
    }
}

/** Filtered, sorted list, one page at a time. */
function searchRows(string $select, array $searchColumns, array $filters, array $exact, string $order): array
{
    $where = [];
    $params = [];
    if (!empty($filters['q'])) {
        likeAny($searchColumns, $filters['q'], $where, $params);
    }
    foreach ($exact as $filter => $column) {
        if (!empty($filters[$filter])) {
            $where[] = "$column = ?";
            $params[] = $filters[$filter];
        }
    }
    return pageRows($select . whereSql($where) . " ORDER BY $order", $params);
}

const STATUS_FILTER = ['in' => ['active', 'inactive']];

// Campuses

const CAMPUS_SELECT = 'SELECT campus_id AS id, name, code, address, status,
    (SELECT COUNT(*) FROM news WHERE news.campus_id = campuses.campus_id) AS newsCount,
    (SELECT COUNT(*) FROM announcements WHERE announcements.campus_id = campuses.campus_id) AS announcementCount
    FROM campuses';

function campuses(array $user): never
{
    $filters = filters(['q' => 'text', 'status' => STATUS_FILTER]);
    respond(searchRows(CAMPUS_SELECT, ['name', 'code', 'address'], $filters, ['status' => 'status'], 'name, campus_id'));
}

function saveCampus(?int $id = null): never
{
    ['name' => $name, 'code' => $code, 'address' => $address, 'status' => $status]
        = cleanInput('name', 'code', 'address', 'status');
    $errors = [
        'name' => textError('name', $name, 150),
        'code' => optionalText('code', $code, 20),
        'address' => optionalText('address', $address, 255),
        'status' => statusError($status),
    ];
    if (!$errors['name'] && isTaken('campuses', 'name', $name, 'campus_id', $id)) {
        $errors['name'] = 'The name has already been taken.';
    }
    if (!$errors['code']) {
        // No code given: build one from the name.
        $code ??= strtoupper(substr((string) preg_replace('/[^A-Za-z0-9]/', '', (string) $name), 0, 8)) ?: 'CAMPUS';
        if (isTaken('campuses', 'code', $code, 'campus_id', $id)) {
            $errors['code'] = 'The code has already been taken.';
        }
    }
    stopIfInvalid($errors);

    $httpStatus = $id === null ? 201 : 200;
    if ($id === null) {
        query('INSERT INTO campuses (name, code, address, status, created_at, updated_at) VALUES (?, ?, ?, ?, ?, ?)',
            [$name, $code, $address, $status, now(), now()]);
        $id = (int) db()->lastInsertId();
    } else {
        query('UPDATE campuses SET name = ?, code = ?, address = ?, status = ?, updated_at = ? WHERE campus_id = ?',
            [$name, $code, $address, $status, now(), $id]);
    }
    respond(query(CAMPUS_SELECT . ' WHERE campus_id = ?', [$id])->fetch(), $httpStatus);
}

function addCampus(array $user): never { saveCampus(); }

function updateCampus(array $user, int $id): never
{
    rowExists('campuses', 'campus_id', $id) || fail(404, 'Campus not found.');
    saveCampus($id);
}

function deleteCampus(array $user, int $id): never
{
    db()->beginTransaction();
    value('SELECT campus_id FROM campuses WHERE campus_id = ? FOR UPDATE', [$id]) || fail(404, 'Campus not found.');
    $tables = [
        'announcements' => 'announcements', 'colleges' => 'colleges',
        'contactSubmissions' => 'contact_submissions', 'departments' => 'departments', 'documents' => 'documents',
        'events' => 'events', 'facultyStaff' => 'faculty_staff', 'faqs' => 'faqs', 'featuredItems' => 'featured_items',
        'feedbackSubmissions' => 'feedback_submissions', 'homepageSections' => 'homepage_sections', 'news' => 'news',
        'pages' => 'pages', 'programCampuses' => 'program_campuses', 'themes' => 'themes', 'users' => 'users',
    ];
    $references = array_map(fn ($t) => (int) value("SELECT COUNT(*) FROM $t WHERE campus_id = ?", [$id]), $tables);
    if (array_sum($references) > 0) {
        respond([
            'message' => 'This campus is in use. Reassign or remove its related records before deleting it.',
            'references' => $references,
        ], 409);
    }
    query('DELETE FROM campuses WHERE campus_id = ?', [$id]);
    db()->commit();
    respond(['deleted' => true]);
}

// Colleges

const COLLEGE_SELECT = 'SELECT c.college_id AS id, c.name, c.slug, c.code, c.description, c.dean_name AS deanName,
    c.email AS contactEmail, c.logo_media_id, c.status,
    (SELECT COUNT(*) FROM departments d WHERE d.college_id = c.college_id) AS departmentCount,
    (SELECT COUNT(*) FROM programs p WHERE p.college_id = c.college_id) AS programCount
    FROM colleges c';

function collegeJson(array $row): array
{
    return [
        'id'              => (int) $row['id'],
        'name'            => $row['name'],
        'slug'            => $row['slug'],
        'code'            => $row['code'],
        'description'     => $row['description'] ?? '',
        'deanName'        => $row['deanName'] ?? '',
        'contactEmail'    => $row['contactEmail'] ?? '',
        'image'           => imageUrl($row['logo_media_id']),
        'status'          => $row['status'],
        'departmentCount' => (int) $row['departmentCount'],
        'programCount'    => (int) $row['programCount'],
    ];
}

function findCollege(int $id): array
{
    return query(COLLEGE_SELECT . ' WHERE c.college_id = ?', [$id])->fetch() ?: fail(404, 'College not found.');
}

function colleges(array $user): never
{
    $filters = filters(['q' => 'text', 'status' => STATUS_FILTER]);
    $rows = searchRows(COLLEGE_SELECT, ['c.name', 'c.code', 'c.dean_name', 'c.email', 'c.description'], $filters,
        ['status' => 'c.status'], 'c.name, c.college_id');
    respond(array_map('collegeJson', $rows));
}

function showCollege(array $user, int $id): never
{
    $record = collegeJson(findCollege($id));
    $record['departments'] = query('SELECT name, code FROM departments WHERE college_id = ? ORDER BY name', [$id])->fetchAll();
    $record['programs'] = query('SELECT name, code FROM programs WHERE college_id = ? ORDER BY name', [$id])->fetchAll();
    respond($record);
}

function saveCollege(array $user, ?int $id = null): never
{
    $existing = $id === null ? null : findCollege($id);
    $data = cleanInput('name', 'code', 'description', 'deanName', 'contactEmail', 'image', 'status');
    $code = is_string($data['code']) ? strtoupper($data['code']) : $data['code'];
    $errors = [
        'name' => textError('name', $data['name'], 150),
        'code' => codeError($code, '/^[A-Za-z0-9-]+$/D', 'colleges', 'college_id', $id),
        'description' => optionalText('description', $data['description'], 20000),
        'deanName' => optionalText('dean name', $data['deanName'], 150),
        'contactEmail' => optionalText('contact email', $data['contactEmail'], 255),
        'image' => optionalText('image', $data['image'], 7500000),
        'status' => statusError($data['status']),
    ];
    if (!$errors['contactEmail'] && $data['contactEmail'] !== null
        && !filter_var($data['contactEmail'], FILTER_VALIDATE_EMAIL)) {
        $errors['contactEmail'] = 'The contact email field must be a valid email address.';
    }
    stopIfInvalid($errors);

    // A new data: image replaces the logo; an empty one removes it.
    $imageId = keptImage($existing['logo_media_id'] ?? null, 'image', $data['image']);
    $newFile = null;
    db()->beginTransaction();
    try {
        if (str_starts_with((string) $data['image'], 'data:')) {
            [$imageId, $newFile] = storeImage($data['image'], (int) $user['user_id']);
        }
        $values = [
            'name' => $data['name'],
            'code' => $code,
            'campus_id' => value('SELECT campus_id FROM campuses ORDER BY campus_id LIMIT 1') ?: null,
            'description' => sanitizeRichText($data['description'] ?? ''),
            'dean_name' => $data['deanName'],
            'email' => $data['contactEmail'],
            'logo_media_id' => $imageId,
            'status' => $data['status'],
            'updated_at' => now(),
        ];
        if ($id === null) {
            $values += ['created_by' => $user['user_id'],
                        'slug' => uniqueSlug('colleges', $data['name'], 0, 'college_id'), 'created_at' => now()];
        }
        $savedId = saveRow('colleges', 'college_id', $values, $id);
        db()->commit();
    } catch (Throwable $e) {
        if ($newFile) {
            unlink($newFile);
        }
        throw $e;
    }
    respond(collegeJson(findCollege($savedId)), $id === null ? 201 : 200);
}

/** Insert (no id) or update one row; column names are fixed by the caller. */
function saveRow(string $table, string $idColumn, array $values, ?int $id): int
{
    if ($id === null) {
        $columns = implode(', ', array_keys($values));
        $marks = implode(', ', array_fill(0, count($values), '?'));
        query("INSERT INTO $table ($columns) VALUES ($marks)", array_values($values));
        return (int) db()->lastInsertId();
    }
    $set = implode(', ', array_map(fn ($column) => "$column = ?", array_keys($values)));
    query("UPDATE $table SET $set WHERE $idColumn = ?", [...array_values($values), $id]);
    return $id;
}

function addCollege(array $user): never { saveCollege($user); }
function updateCollege(array $user, int $id): never { saveCollege($user, $id); }

function deleteCollege(array $user, int $id): never
{
    findCollege($id);
    $departments = (int) value('SELECT COUNT(*) FROM departments WHERE college_id = ?', [$id]);
    $programs = (int) value('SELECT COUNT(*) FROM programs WHERE college_id = ?', [$id]);
    if ($departments || $programs) {
        respond([
            'message' => 'Move or delete this college’s departments and programs first.',
            'departments' => $departments,
            'programs' => $programs,
        ], 409);
    }
    query('DELETE FROM colleges WHERE college_id = ?', [$id]);
    respond(['deleted' => true]);
}

// Departments

const HEAD_NAME = "CONCAT(COALESCE(f.first_name, ''), ' ', COALESCE(f.middle_name, ''), ' ', COALESCE(f.last_name, ''))";

const DEPARTMENT_SELECT = 'SELECT d.department_id AS id, d.name, d.slug, d.code, d.college_id AS collegeId,
    c.name AS collegeName, c.code AS collegeCode, d.head_faculty_id AS headId,
    TRIM(' . HEAD_NAME . ') AS headName, d.description, d.status,
    (SELECT COUNT(*) FROM programs p WHERE p.department_id = d.department_id) AS programCount
    FROM departments d
    JOIN colleges c ON c.college_id = d.college_id
    LEFT JOIN faculty_staff f ON f.faculty_id = d.head_faculty_id';

function findDepartment(int $id): array
{
    return query(DEPARTMENT_SELECT . ' WHERE d.department_id = ?', [$id])->fetch()
        ?: fail(404, 'Department not found.');
}

function departments(array $user): never
{
    $filters = filters(['q' => 'text', 'college' => ['colleges', 'college_id'], 'status' => STATUS_FILTER]);
    respond(searchRows(DEPARTMENT_SELECT,
        ['d.name', 'd.code', HEAD_NAME, 'c.name', 'c.code', 'd.description'], $filters,
        ['college' => 'd.college_id', 'status' => 'd.status'], 'c.name, d.name, d.department_id'));
}

function showDepartment(array $user, int $id): never
{
    $department = findDepartment($id);
    $department['programs'] = query('SELECT name, code FROM programs WHERE department_id = ? ORDER BY name', [$id])->fetchAll();
    $department['staff'] = query(
        "SELECT TRIM(CONCAT(COALESCE(first_name, ''), ' ', COALESCE(middle_name, ''), ' ', COALESCE(last_name, ''))) AS name,
                position
         FROM faculty_staff WHERE department_id = ? OR faculty_id = ? ORDER BY last_name",
        [$id, $department['headId'] ?: 0]
    )->fetchAll();
    respond($department);
}

function saveDepartment(array $user, ?int $id = null): never
{
    if ($id !== null) {
        findDepartment($id);
    }
    $data = cleanInput('name', 'code', 'collegeId', 'headFacultyId', 'description', 'status');
    $code = is_string($data['code']) ? strtoupper($data['code']) : $data['code'];
    stopIfInvalid([
        'name' => textError('name', $data['name'], 150),
        'code' => codeError($code, '/^[A-Za-z0-9-]+$/D', 'departments', 'department_id', $id),
        'collegeId' => requiredIdError('college id', $data['collegeId'], 'colleges', 'college_id'),
        'headFacultyId' => $data['headFacultyId'] === null
            || rowExists('faculty_staff', 'faculty_id', $data['headFacultyId'])
            ? null : 'The selected head faculty id is invalid.',
        'description' => optionalText('description', $data['description'], 255),
        'status' => statusError($data['status']),
    ]);
    $collegeId = (int) $data['collegeId'];

    db()->beginTransaction();
    $campusId = value('SELECT campus_id FROM colleges WHERE college_id = ?', [$collegeId])
        ?: value('SELECT campus_id FROM campuses ORDER BY campus_id LIMIT 1');
    $campusId || fail(422, 'A campus is required for departments.');
    $values = [
        'name' => $data['name'],
        'code' => $code,
        'college_id' => $collegeId,
        'campus_id' => $campusId,
        'head_faculty_id' => $data['headFacultyId'],
        'description' => sanitizeRichText($data['description'] ?? ''),
        'status' => $data['status'],
        'updated_at' => now(),
    ];
    $oldCollegeId = null;
    if ($id === null) {
        $values += ['created_by' => $user['user_id'],
                    'slug' => uniqueSlug('departments', $data['name'], 0, 'department_id'), 'created_at' => now()];
    } else {
        $oldCollegeId = (int) value('SELECT college_id FROM departments WHERE department_id = ?', [$id]);
    }
    $savedId = saveRow('departments', 'department_id', $values, $id);
    // Programs move with their department.
    if ($id !== null && $oldCollegeId !== $collegeId) {
        query('UPDATE programs SET college_id = ?, updated_at = ? WHERE department_id = ?', [$collegeId, now(), $id]);
    }
    db()->commit();
    respond(findDepartment($savedId), $id === null ? 201 : 200);
}

function addDepartment(array $user): never { saveDepartment($user); }
function updateDepartment(array $user, int $id): never { saveDepartment($user, $id); }

function deleteDepartment(array $user, int $id): never
{
    findDepartment($id);
    if (value('SELECT 1 FROM programs WHERE department_id = ? LIMIT 1', [$id])) {
        fail(409, 'Move or delete academic programs in this department first.');
    }
    query('DELETE FROM departments WHERE department_id = ?', [$id]);
    respond(['deleted' => true]);
}

// Programs

const PROGRAM_SELECT = 'SELECT p.program_id AS id, p.name, p.slug, p.code, p.degree_level AS degreeLevel,
    p.college_id AS collegeId, c.name AS collegeName, c.code AS collegeCode, p.department_id AS departmentId,
    d.name AS departmentName, p.description, p.status
    FROM programs p
    JOIN colleges c ON c.college_id = p.college_id
    JOIN departments d ON d.department_id = p.department_id';

function findProgram(int $id): array
{
    return query(PROGRAM_SELECT . ' WHERE p.program_id = ?', [$id])->fetch() ?: fail(404, 'Program not found.');
}

function programs(array $user): never
{
    $filters = filters(['q' => 'text', 'college' => ['colleges', 'college_id'], 'level' => 'text',
                        'status' => STATUS_FILTER]);
    respond(searchRows(PROGRAM_SELECT,
        ['p.name', 'p.code', 'p.degree_level', 'c.name', 'c.code', 'd.name', 'p.description'], $filters,
        ['college' => 'p.college_id', 'level' => 'p.degree_level', 'status' => 'p.status'], 'p.name, p.program_id'));
}

function showProgram(array $user, int $id): never
{
    respond(findProgram($id));
}

function saveProgram(array $user, ?int $id = null): never
{
    if ($id !== null) {
        findProgram($id);
    }
    $data = cleanInput('name', 'code', 'degreeLevel', 'collegeId', 'departmentId', 'description', 'status');
    stopIfInvalid([
        'name' => textError('name', $data['name'], 150),
        'code' => codeError($data['code'], '/^[A-Za-z0-9 .-]+$/D', 'programs', 'program_id', $id),
        'degreeLevel' => textError('degree level', $data['degreeLevel'], 30),
        'collegeId' => requiredIdError('college id', $data['collegeId'], 'colleges', 'college_id'),
        'departmentId' => requiredIdError('department id', $data['departmentId'], 'departments', 'department_id'),
        'description' => optionalText('description', $data['description'], 255),
        'status' => statusError($data['status']),
    ]);
    if (!value('SELECT 1 FROM departments WHERE department_id = ? AND college_id = ?',
        [(int) $data['departmentId'], (int) $data['collegeId']])) {
        fail(422, 'Choose a department in the selected college.');
    }

    $values = [
        'name' => $data['name'],
        'code' => $data['code'],
        'degree_level' => $data['degreeLevel'],
        'college_id' => (int) $data['collegeId'],
        'department_id' => (int) $data['departmentId'],
        'description' => sanitizeRichText($data['description'] ?? ''),
        'status' => $data['status'],
        'updated_at' => now(),
    ];
    if ($id === null) {
        $values += ['created_by' => $user['user_id'],
                    'slug' => uniqueSlug('programs', $data['name'], 0, 'program_id'), 'created_at' => now()];
    }
    $savedId = saveRow('programs', 'program_id', $values, $id);
    respond(findProgram($savedId), $id === null ? 201 : 200);
}

function addProgram(array $user): never { saveProgram($user); }
function updateProgram(array $user, int $id): never { saveProgram($user, $id); }

function deleteProgram(array $user, int $id): never
{
    findProgram($id);
    query('DELETE FROM programs WHERE program_id = ?', [$id]);
    respond(['deleted' => true]);
}
