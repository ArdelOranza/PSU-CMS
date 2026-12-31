<?php
declare(strict_types=1);

// Step 9, part 6: faculty, users and user roles from CmsContentController.
// The faculty read query is in content.php.

// Faculty

function listFaculty(array $user): never
{
    respond(facultyData());
}

function findFaculty(int $id): array
{
    $row = query(FACULTY_SELECT . ' WHERE f.faculty_id = ?', [$id])->fetch()
        ?: fail(404, 'Faculty record not found.');
    return facultyJson($row);
}

function showFaculty(array $user, int $id): never
{
    respond(findFaculty($id));
}

function saveFaculty(array $user, ?int $id = null): never
{
    $existing = $id === null ? null
        : (query('SELECT campus_id, photo_media_id, status FROM faculty_staff WHERE faculty_id = ?', [$id])->fetch()
            ?: fail(404, 'Faculty record not found.'));
    $sent = input();
    $data = cleanInput('name', 'firstName', 'middleName', 'lastName', 'position', 'campusId', 'departmentId',
        'email', 'contactNumber', 'education', 'biography', 'summary', 'status', 'photoMediaId', 'photoData');

    // Older forms send one "name" box, or "summary" instead of "biography".
    if (is_string($data['name']) && !array_key_exists('firstName', $sent)) {
        $parts = preg_split('/\s+/', $data['name'], 3);
        $data['firstName'] = $parts[0];
        $data['middleName'] = count($parts) === 3 ? $parts[1] : null;
        $data['lastName'] = count($parts) >= 2 ? end($parts) : null;
    }
    if (array_key_exists('summary', $sent) && !array_key_exists('biography', $sent)) {
        $data['biography'] = $data['summary'];
    }
    if (!array_key_exists('status', $sent)) {
        $data['status'] = $existing['status'] ?? 'active';
    }

    $errors = [
        'firstName' => textError('first name', $data['firstName'], 80),
        'middleName' => optionalText('middle name', $data['middleName'], 80),
        'lastName' => textError('last name', $data['lastName'], 80),
        'position' => textError('position', $data['position'], 150),
        'campusId' => optionalIdError('campus id', $data['campusId'], 'campuses', 'campus_id'),
        'departmentId' => optionalIdError('department id', $data['departmentId'], 'departments', 'department_id'),
        'email' => optionalText('email', $data['email'], 150),
        'contactNumber' => optionalText('contact number', $data['contactNumber'], 30),
        'education' => optionalText('education', $data['education'], 5000),
        'biography' => optionalText('biography', $data['biography'], 10000),
        'status' => statusError($data['status']),
        'photoMediaId' => optionalIdError('photo media id', $data['photoMediaId'], 'media', 'media_id'),
        'photoData' => optionalText('photo data', $data['photoData'], 7500000),
    ];
    if (!$errors['email'] && $data['email'] !== null) {
        if (!filter_var($data['email'], FILTER_VALIDATE_EMAIL)) {
            $errors['email'] = 'The email field must be a valid email address.';
        } elseif (isTaken('faculty_staff', 'email', $data['email'], 'faculty_id', $id)) {
            $errors['email'] = 'The email has already been taken.';
        }
    }
    if ($data['photoMediaId'] !== null && $data['photoData'] !== null) {
        $errors['photoMediaId'] = 'Send either a photo media id or new photo data, not both.';
    }
    stopIfInvalid($errors);

    $departmentCampus = $data['departmentId'] === null ? null
        : (value('SELECT campus_id FROM departments WHERE department_id = ?', [(int) $data['departmentId']]) ?: null);
    if ($data['campusId'] !== null && $departmentCampus && (int) $data['campusId'] !== (int) $departmentCampus) {
        invalid(['campusId' => 'The selected department belongs to a different campus.']);
    }
    $campusId = $data['campusId'] ?? $departmentCampus ?? $existing['campus_id']
        ?? value('SELECT campus_id FROM campuses ORDER BY campus_id LIMIT 1');
    if (!$campusId) {
        fail(422, 'A campus is required for faculty records.');
    }

    // Sending photoMediaId (even empty) sets the photo; leaving it out keeps the current one.
    $photoId = array_key_exists('photoMediaId', $sent) ? $data['photoMediaId'] : ($existing['photo_media_id'] ?? null);
    $newFile = null;
    db()->beginTransaction();
    try {
        if ($data['photoData'] !== null) {
            if (!str_starts_with($data['photoData'], 'data:')) {
                fail(422, 'Select a valid profile image.');
            }
            [$photoId, $newFile] = storeImage($data['photoData'], (int) $user['user_id']);
        }
        $values = [
            'first_name' => $data['firstName'],
            'middle_name' => $data['middleName'],
            'last_name' => $data['lastName'],
            'position' => $data['position'],
            'campus_id' => $campusId,
            'department_id' => $data['departmentId'],
            'photo_media_id' => $photoId,
            'email' => $data['email'],
            'contact_number' => $data['contactNumber'],
            'educational_background' => $data['education'],
            'biography' => $data['biography'],
            'status' => $data['status'],
            'updated_at' => now(),
        ];
        if ($id === null) {
            $values['created_at'] = now();
        }
        $savedId = saveRow('faculty_staff', 'faculty_id', $values, $id);
        db()->commit();
    } catch (Throwable $e) {
        if ($newFile) {
            unlink($newFile);
        }
        throw $e;
    }
    respond(findFaculty($savedId), $id === null ? 201 : 200);
}

function addFaculty(array $user): never { saveFaculty($user); }
function updateFaculty(array $user, int $id): never { saveFaculty($user, $id); }

function deleteFaculty(array $user, int $id): never
{
    findFaculty($id);
    if (value('SELECT 1 FROM departments WHERE head_faculty_id = ?', [$id])) {
        fail(409, 'Remove this person as a department head before deleting the record.');
    }
    query('DELETE FROM faculty_staff WHERE faculty_id = ?', [$id]);
    respond(['deleted' => true]);
}

// Users (administrators only)

const USER_SELECT = 'SELECT u.user_id AS id, u.full_name AS fullName, u.email, u.role_id AS roleId,
        r.name AS role, u.status
    FROM users u LEFT JOIN roles r ON r.role_id = u.role_id';

const BUILT_IN_ROLES = ['super administrator', 'administrator', 'editor', 'author'];

function listUsers(array $user): never
{
    $filters = filters([
        'q' => 'text',
        'roleId' => ['roles', 'role_id'],
        'status' => ['in' => ['active', 'inactive']],
    ]);
    $where = [];
    $params = [];
    if (!empty($filters['q'])) {
        likeAny(['u.full_name', 'u.email', 'r.name', 'u.role'], $filters['q'], $where, $params);
    }
    foreach (['roleId' => 'u.role_id', 'status' => 'u.status'] as $key => $column) {
        if (!empty($filters[$key])) {
            $where[] = "$column = ?";
            $params[] = $filters[$key];
        }
    }
    respond(pageRows(USER_SELECT . whereSql($where) . ' ORDER BY u.full_name, u.user_id', $params));
}

function findUserRecord(int $id): array
{
    return query(USER_SELECT . ' WHERE u.user_id = ?', [$id])->fetch() ?: fail(404, 'User not found.');
}

function showUser(array $user, int $id): never
{
    respond(findUserRecord($id));
}

/** Ids of active administrators, locked until the transaction ends. */
function activeAdministratorIds(): array
{
    $rows = query(
        "SELECT u.user_id FROM users u LEFT JOIN roles r ON r.role_id = u.role_id
         WHERE u.status = 'active'
           AND LOWER(COALESCE(NULLIF(TRIM(u.role), ''), r.name, ''))
               IN ('admin', 'administrator', 'super administrator')
         ORDER BY u.user_id FOR UPDATE"
    )->fetchAll(PDO::FETCH_COLUMN);

    return array_map('intval', $rows);
}

function saveUser(array $user, ?int $id = null): never
{
    if ($id !== null) {
        findUserRecord($id);
    }
    $data = cleanInput('fullName', 'email', 'roleId', 'status');
    // Passwords are never trimmed. An empty one on update keeps the current password.
    $password = input()['password'] ?? null;
    $password = $password === '' ? null : $password;

    $errors = [
        'fullName' => textError('full name', $data['fullName'], 150),
        'email' => textError('email', $data['email'], 150),
        'roleId' => requiredIdError('role id', $data['roleId'], 'roles', 'role_id'),
        'status' => statusError($data['status']),
    ];
    if (!$errors['email']) {
        if (!filter_var($data['email'], FILTER_VALIDATE_EMAIL)) {
            $errors['email'] = 'The email field must be a valid email address.';
        } elseif (isTaken('users', 'email', $data['email'], 'user_id', $id)) {
            $errors['email'] = 'The email has already been taken.';
        }
    }
    if (($password === null && $id === null)
        || ($password !== null && (!is_string($password) || !validNewPassword($password)))) {
        $errors['password'] = 'The password must be 12 to 1024 characters.';
    }
    stopIfInvalid($errors);

    $campusId = value('SELECT campus_id FROM campuses ORDER BY campus_id LIMIT 1')
        ?: fail(422, 'A campus is required for users.');
    $parts = preg_split('/\s+/', $data['fullName'], 2);
    $values = [
        'full_name' => $data['fullName'],
        'first_name' => mb_substr($parts[0], 0, 80),
        'last_name' => mb_substr($parts[1] ?? '', 0, 80),
        'role_id' => (int) $data['roleId'],
        'email' => $data['email'],
        'role' => null,
        'status' => $data['status'],
        'updated_at' => now(),
    ];
    if ($password !== null) {
        $values['password_hash'] = hashPassword($password);
    }

    db()->beginTransaction();
    if ($id === null) {
        $base = substr(strtolower((string) preg_replace('/[^a-z0-9]+/i', '.', $data['fullName'])), 0, 45) ?: 'user';
        $username = $base;
        for ($suffix = 2; value('SELECT 1 FROM users WHERE username = ?', [$username]); $suffix++) {
            $username = $base . $suffix;
        }
        // The campus is only set for new users; editing keeps it.
        $values += ['campus_id' => $campusId, 'username' => $username, 'created_at' => now()];
    } else {
        $admins = activeAdministratorIds();
        $role = strtolower(trim((string) value('SELECT name FROM roles WHERE role_id = ?', [(int) $data['roleId']])));
        $removesAdmin = $data['status'] !== 'active'
            || !in_array($role, ['admin', 'administrator', 'super administrator'], true);
        if ($removesAdmin && count($admins) <= 1 && in_array($id, $admins, true)) {
            fail(422, 'The final active administrator cannot be deactivated or demoted.');
        }
    }
    $savedId = saveRow('users', 'user_id', $values, $id);
    db()->commit();

    // Changing your own password here should not sign you out.
    if ($password !== null && $savedId === (int) $user['user_id']) {
        $_SESSION['stamp'] = passwordStamp($values['password_hash']);
    }
    respond(findUserRecord($savedId), $id === null ? 201 : 200);
}

function addUser(array $user): never { saveUser($user); }
function updateUser(array $user, int $id): never { saveUser($user, $id); }

function deleteUser(array $user, int $id): never
{
    findUserRecord($id);
    if ($id === (int) $user['user_id']) {
        fail(422, 'You cannot delete the currently signed-in account.');
    }
    db()->beginTransaction();
    $admins = activeAdministratorIds();
    if (count($admins) <= 1 && in_array($id, $admins, true)) {
        fail(422, 'The final active administrator cannot be deleted.');
    }
    try {
        query('DELETE FROM users WHERE user_id = ?', [$id]);
    } catch (PDOException $e) {
        if ($e->getCode() !== '23000') {
            throw $e;
        }
        // The database keeps accounts that own content.
        db()->rollBack();
        fail(409, 'This user has created content and cannot be deleted. Set the account to inactive instead.');
    }
    db()->commit();
    respond(['deleted' => true]);
}

// Roles

function listUserRoles(array $user): never
{
    $rows = query(
        'SELECT r.role_id AS roleId, r.name, COUNT(u.user_id) AS userCount
         FROM roles r LEFT JOIN users u ON u.role_id = r.role_id
         GROUP BY r.role_id, r.name ORDER BY r.name'
    )->fetchAll();

    respond(array_map(fn (array $role) => [
        'roleId' => (int) $role['roleId'],
        'name' => (string) $role['name'],
        'userCount' => (int) $role['userCount'],
        'canRename' => !in_array(strtolower((string) $role['name']), BUILT_IN_ROLES, true),
    ], $rows));
}

function renameUserRole(array $user): never
{
    $data = cleanInput('currentName', 'name');
    stopIfInvalid([
        'currentName' => textError('current name', $data['currentName'], 50),
        'name' => textError('name', $data['name'], 50),
    ]);
    $role = query('SELECT role_id, name FROM roles WHERE name = ?', [$data['currentName']])->fetch()
        ?: fail(404, 'The role no longer exists.');
    if (in_array(strtolower((string) $role['name']), BUILT_IN_ROLES, true)) {
        fail(422, 'Built-in roles cannot be renamed.');
    }
    if (isTaken('roles', 'name', $data['name'], 'role_id', (int) $role['role_id'])) {
        fail(422, 'A role with this name already exists.');
    }
    $count = (int) value('SELECT COUNT(*) FROM users WHERE role_id = ?', [$role['role_id']]);

    db()->beginTransaction();
    query('UPDATE roles SET name = ? WHERE role_id = ?', [$data['name'], $role['role_id']]);
    query('UPDATE users SET role = NULL, updated_at = ? WHERE role_id = ?', [now(), $role['role_id']]);
    db()->commit();

    respond(['name' => $data['name'], 'userCount' => $count]);
}
