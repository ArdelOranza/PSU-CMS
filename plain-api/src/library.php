<?php
declare(strict_types=1);

// Step 9, part 5: media and documents from CmsContentController.
// The list queries are in content.php; sending the files is in files.php.

/**
 * Column values for the text fields that were actually sent (for partial updates).
 * $fields: request name => [column, label, longest allowed].
 */
function sentText(array $fields, array &$errors): array
{
    $values = [];
    foreach ($fields as $name => [$column, $label, $max]) {
        if (array_key_exists($name, input())) {
            $value = clean(input()[$name]);
            $errors[$name] = optionalText($label, $value, $max);
            $values[$column] = $value;
        }
    }
    return $values;
}

function updateRow(string $table, string $idColumn, int $id, array $values): void
{
    if ($values) {
        saveRow($table, $idColumn, $values, $id);
    }
}

/** Delete an uploaded file. Old files in the uploads/ folder are left alone. */
function deleteUpload(string $path): void
{
    if (!str_starts_with($path, 'private/') && !str_starts_with($path, '/storage/')) {
        return;
    }
    $file = storedFile($path);
    if ($file && !unlink($file)) {
        fail(500, 'The uploaded file could not be removed.');
    }
}

const MEDIA_FIELDS = [
    'title' => ['title', 'title', 200],
    'altText' => ['alt_text', 'alt text', 255],
    'caption' => ['caption', 'caption', 255],
    'description' => ['description', 'description', 5000],
];

// Media

function cmsMediaList(array $user): never
{
    respond(mediaList(filters(['q' => 'text'])));
}

function findMedia(int $id): array
{
    return mediaList(['id' => $id])[0] ?? fail(404, 'Media not found.');
}

function mediaMetadata(array $user, int $id): never
{
    respond(findMedia($id));
}

function addMedia(array $user): never
{
    $data = cleanInput('data', 'title', 'altText', 'caption', 'description');
    $errors = ['data' => textError('data', $data['data'], 7500000)];
    foreach (MEDIA_FIELDS as $name => [, $label, $max]) {
        $errors[$name] = optionalText($label, $data[$name], $max);
    }
    stopIfInvalid($errors);

    $file = null;
    db()->beginTransaction();
    try {
        [$id, $file] = storeImage($data['data'], (int) $user['user_id']);
        $values = [];
        foreach (MEDIA_FIELDS as $name => [$column]) {
            $values[$column] = $data[$name];
        }
        updateRow('media', 'media_id', (int) $id, $values);
        db()->commit();
    } catch (Throwable $e) {
        if ($file) {
            unlink($file);
        }
        throw $e;
    }
    respond(findMedia((int) $id), 201);
}

function updateMedia(array $user, int $id): never
{
    findMedia($id);
    limitAuthor($user, 'media', 'media_id', $id, null, 'uploaded_by');
    $errors = [];
    $values = sentText(MEDIA_FIELDS, $errors);
    stopIfInvalid($errors);
    updateRow('media', 'media_id', $id, $values);
    respond(findMedia($id));
}

/** Refused while anything still uses the file. */
function deleteMedia(array $user, int $id): never
{
    limitAuthor($user, 'media', 'media_id', $id, null, 'uploaded_by');
    db()->beginTransaction();
    $media = query('SELECT file_path FROM media WHERE media_id = ? FOR UPDATE', [$id])->fetch()
        ?: fail(404, 'Media not found.');
    $uses = [
        'news' => ['news', 'cover_media_id'],
        'events' => ['events', 'cover_media_id'],
        'collegeLogos' => ['colleges', 'logo_media_id'],
        'collegeHeaders' => ['colleges', 'header_media_id'],
        'facultyPhotos' => ['faculty_staff', 'photo_media_id'],
        'homepageItems' => ['homepage_section_items', 'media_id'],
        'themePreviews' => ['themes', 'preview_media_id'],
        'userAvatars' => ['users', 'avatar_media_id'],
    ];
    $references = [];
    foreach ($uses as $key => [$table, $column]) {
        $references[$key] = (int) value("SELECT COUNT(*) FROM $table WHERE $column = ?", [$id]);
    }
    $references['siteSettingsLogo'] = (int) value(
        "SELECT COUNT(*) FROM site_settings WHERE setting_key = 'logo_media_id' AND setting_value = ?",
        [(string) $id]
    );
    if (array_sum($references) > 0) {
        db()->rollBack();
        respond(['message' => 'This media file is in use. Remove its references before deleting it.',
                 'references' => $references], 409);
    }
    query('DELETE FROM media WHERE media_id = ?', [$id]);
    deleteUpload((string) $media['file_path']);
    db()->commit();
    respond(['deleted' => true]);
}

// Documents

function cmsDocumentList(array $user): never
{
    respond(documentList(filters(['q' => 'text', 'category' => ['document_categories', 'category_id']])));
}

/** A single document has no downloadCount or uploadedBy, as in Laravel. */
function findDocument(int $id): array
{
    $row = documentList(['id' => $id])[0] ?? fail(404, 'Document not found.');
    unset($row['downloadCount'], $row['uploadedBy']);
    return $row;
}

/** Details for the edit form. /api/documents/{id} itself sends the file. */
function documentMetadata(array $user, int $id): never
{
    respond(findDocument($id));
}

function categoryError(mixed $id): ?string
{
    return optionalIdError('category id', $id, 'document_categories', 'category_id');
}

const ACCESS_LEVELS = ['public', 'private'];

function addDocument(array $user): never
{
    $data = cleanInput('title', 'categoryId', 'description', 'fileName', 'data', 'accessLevel');
    $data['accessLevel'] ??= 'private';
    limitAccessLevel($user, $data['accessLevel']);
    stopIfInvalid([
        'title' => optionalText('title', $data['title'], 255),
        'categoryId' => categoryError($data['categoryId']),
        'description' => optionalText('description', $data['description'], 5000),
        'fileName' => textError('file name', $data['fileName'], 255),
        'data' => textError('data', $data['data'], ATTACHMENT_MAX_CHARS),
        'accessLevel' => choiceError('access level', $data['accessLevel'], ACCESS_LEVELS),
    ]);

    $file = null;
    db()->beginTransaction();
    try {
        [$id, $file] = storeDocument(['name' => $data['fileName'], 'data' => $data['data']],
            (int) $user['user_id'], $data);
        db()->commit();
    } catch (Throwable $e) {
        if ($file) {
            unlink($file);
        }
        throw $e;
    }
    respond(findDocument($id), 201);
}

function updateDocument(array $user, int $id): never
{
    findDocument($id);
    limitAuthorDocument($user, $id);
    $errors = [];
    $values = sentText([
        'title' => ['title', 'title', 255],
        'description' => ['description', 'description', 5000],
    ], $errors);
    // The title column cannot be empty.
    if (array_key_exists('title', $values) && $values['title'] === null) {
        $errors['title'] = 'The title field is required.';
    }
    if (array_key_exists('categoryId', input())) {
        $values['category_id'] = clean(input()['categoryId']);
        $errors['categoryId'] = categoryError($values['category_id']);
    }
    if (array_key_exists('accessLevel', input())) {
        $values['access_level'] = clean(input()['accessLevel']);
        $errors['accessLevel'] = choiceError('access level', $values['access_level'], ACCESS_LEVELS);
        limitAccessLevel($user, $values['access_level']);
    }
    stopIfInvalid($errors);
    updateRow('documents', 'document_id', $id, $values);
    respond(findDocument($id));
}

/** Refused while an announcement still has it attached. */
function deleteDocument(array $user, int $id): never
{
    $document = query('SELECT file_path FROM documents WHERE document_id = ?', [$id])->fetch()
        ?: fail(404, 'Document not found.');
    limitAuthorDocument($user, $id);
    $references = (int) value('SELECT COUNT(*) FROM announcements WHERE attachment_document_id = ?', [$id]);
    if ($references) {
        respond(['message' => 'This document is attached to one or more announcements. '
                 . 'Remove those references before deleting it.', 'references' => $references], 409);
    }
    db()->beginTransaction();
    query('DELETE FROM documents WHERE document_id = ?', [$id]);
    deleteUpload((string) $document['file_path']);
    db()->commit();
    respond(['deleted' => true]);
}
