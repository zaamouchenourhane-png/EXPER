<?php

header('Content-Type: application/json; charset=utf-8');

require_once 'db.php';
require_once 'lib.php';
require_once 'translate_lib.php';

// Translating a post into 3 languages can take a few seconds
@set_time_limit(90);


/* =========================================
   1. JSON RESPONSE FUNCTION
   ========================================= */

function sendResponse($status, $message, $extra = [])
{
    echo json_encode(
        array_merge([
            'status' => $status,
            'message' => $message
        ], $extra),
        JSON_UNESCAPED_UNICODE
    );

    exit;
}


/* =========================================
   2. CHECK REQUEST METHOD
   ========================================= */

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    sendResponse('error', 'Invalid request method.');
}


/* =========================================
   3. GET FORM DATA
   ========================================= */

$section     = $_POST['section'] ?? '';
$title       = trim($_POST['title'] ?? '');
$wilaya      = trim($_POST['wilaya'] ?? '');
$field       = trim($_POST['field'] ?? '');
$description = trim($_POST['description'] ?? '');
$contact     = trim($_POST['contact'] ?? '');
$event_date  = $_POST['event_date'] ?? null;
$expires_at  = trim($_POST['expires_at'] ?? '');
$orgName     = trim($_POST['organization_name'] ?? '');


/* =========================================
   4. VALIDATE SECTION
   ========================================= */

if (!isset(EXP_SECTIONS[$section])) {
    sendResponse('error', 'Unknown publishing section.');
}

$table = EXP_SECTIONS[$section];


/* =========================================
   5. VALIDATE REQUIRED FIELDS (server side)
   ========================================= */

if ($title === '' || $wilaya === '' || $field === '' || $description === '') {
    sendResponse('error', 'Please fill in all required fields.');
}

if (mb_strlen($title) > 255 || mb_strlen($wilaya) > 100 || mb_strlen($field) > 150 || mb_strlen($description) > 5000) {
    sendResponse('error', 'One of the fields is too long.');
}

if ($section === 'event') {
    if (empty($event_date) || !exp_valid_date($event_date)) {
        sendResponse('error', 'Please select the event date.');
    }
}

/* Expiration date: required, in the future, at most 2 years ahead */
if ($expires_at === '' || !exp_valid_date($expires_at)) {
    sendResponse('error', 'Please select the expiration date of your announcement.');
}

if ($expires_at <= exp_today()) {
    sendResponse('error', 'The expiration date must be after today.');
}

if ($expires_at > date('Y-m-d', strtotime('+2 years'))) {
    sendResponse('error', 'The expiration date cannot be more than 2 years away.');
}

if (mb_strlen($orgName) > 180) {
    sendResponse('error', 'The organisation name is too long.');
}


/* Contact: a valid email OR a phone number */
$isEmail = filter_var($contact, FILTER_VALIDATE_EMAIL) !== false;

$isPhone = preg_match('/^\+?[0-9\s\-().]{8,20}$/', $contact) === 1
    && strlen(preg_replace('/\D/', '', $contact)) >= 8;

if ($contact === '' || strlen($contact) > 150 || (!$isEmail && !$isPhone)) {
    sendResponse('error', 'Please enter a valid phone number or email address.');
}


/* =========================================
   6. UPLOAD SETTINGS
   ========================================= */

$uploadDirectory  = __DIR__ . '/uploads/';
$privateDirectory = __DIR__ . '/private_uploads/';   // verification documents: never public
$imagePath        = null;
$uploadedFilePath = null;
$docPath          = null;
$docFilePath      = null;
$docMime          = null;
$docOriginal      = null;
$maxFileSize      = 5 * 1024 * 1024; // 5 MB

function cleanupFiles(...$paths)
{
    foreach ($paths as $p) {
        if ($p !== null && file_exists($p)) {
            @unlink($p);
        }
    }
}


/* =========================================
   7. HANDLE OPTIONAL IMAGE
   ========================================= */

if (isset($_FILES['image']) && $_FILES['image']['error'] !== UPLOAD_ERR_NO_FILE) {

    $file = $_FILES['image'];

    if ($file['error'] !== UPLOAD_ERR_OK) {
        sendResponse('error', 'Image upload failed. Please try again.');
    }

    if ($file['size'] > $maxFileSize) {
        sendResponse('error', 'Image size must not exceed 5 MB.');
    }

    if (!is_uploaded_file($file['tmp_name'])) {
        sendResponse('error', 'Invalid uploaded image.');
    }

    // Detect the real image type
    $finfo    = new finfo(FILEINFO_MIME_TYPE);
    $mimeType = $finfo->file($file['tmp_name']);

    $allowedTypes = [
        'image/jpeg' => 'jpg',
        'image/png'  => 'png',
        'image/webp' => 'webp',
        'image/gif'  => 'gif'
    ];

    if (!isset($allowedTypes[$mimeType])) {
        sendResponse('error', 'Only JPG, PNG, WEBP and GIF images are allowed.');
    }

    if (!is_dir($uploadDirectory) && !mkdir($uploadDirectory, 0755, true)) {
        sendResponse('error', 'Could not create the uploads directory.');
    }

    $filename    = bin2hex(random_bytes(16)) . '.' . $allowedTypes[$mimeType];
    $destination = $uploadDirectory . $filename;

    if (!move_uploaded_file($file['tmp_name'], $destination)) {
        sendResponse('error', 'Could not save the uploaded image.');
    }

    $imagePath        = 'uploads/' . $filename;
    $uploadedFilePath = $destination;
}


/* =========================================
   7A. OPTIONAL ORGANISATION VERIFICATION DOCUMENT
   (stored OUTSIDE the public uploads folder; only an admin can open it)
   ========================================= */

if ($orgName !== '' && isset($_FILES['organization_document'])
    && $_FILES['organization_document']['error'] !== UPLOAD_ERR_NO_FILE) {

    $doc = $_FILES['organization_document'];

    if ($doc['error'] !== UPLOAD_ERR_OK || $doc['size'] > $maxFileSize || !is_uploaded_file($doc['tmp_name'])) {
        cleanupFiles($uploadedFilePath);
        sendResponse('error', 'The verification document could not be uploaded (max 5 MB).');
    }

    $finfo   = new finfo(FILEINFO_MIME_TYPE);
    $docMime = $finfo->file($doc['tmp_name']);

    $docTypes = [
        'application/pdf' => 'pdf',
        'image/jpeg'      => 'jpg',
        'image/png'       => 'png',
    ];

    if (!isset($docTypes[$docMime])) {
        cleanupFiles($uploadedFilePath);
        sendResponse('error', 'The verification document must be a PDF, JPG or PNG file.');
    }

    if (!is_dir($privateDirectory) && !mkdir($privateDirectory, 0755, true)) {
        cleanupFiles($uploadedFilePath);
        sendResponse('error', 'Could not create the documents directory.');
    }

    $docName     = bin2hex(random_bytes(16)) . '.' . $docTypes[$docMime];
    $docFilePath = $privateDirectory . $docName;

    if (!move_uploaded_file($doc['tmp_name'], $docFilePath)) {
        cleanupFiles($uploadedFilePath);
        sendResponse('error', 'Could not save the verification document.');
    }

    $docPath     = $docName;
    $docOriginal = mb_substr(preg_replace('/[^\p{L}\p{N}._ -]/u', '_', basename($doc['name'])), 0, 200);
}


/* =========================================
   7B. TRANSLATE THE POST (EN / FR / AR)
   ========================================= */

$translationsJson = null;

try {

    $translations = exp_build_translations([
        'title'       => $title,
        'field'       => $field,
        'description' => $description
    ]);

    if (!empty($translations)) {

        $json = json_encode($translations, JSON_UNESCAPED_UNICODE);

        // The "translations" column is created automatically the first time
        if ($json !== false && exp_ensure_translations_column($pdo, $table)) {
            $translationsJson = $json;
        }
    }

} catch (Throwable $translationError) {

    // A translation problem must never stop the publication
    error_log('Experlunte translation error: ' . $translationError->getMessage());
}


/* =========================================
   8. SAVE DATA IN MYSQL  (status = pending, awaiting admin approval)
   ========================================= */

try {

    $pdo->beginTransaction();

    /*
     * Organisation: a NEW "pending" organisation record is created for this
     * request. It never reuses (and never inherits the badge of) an existing
     * verified organisation: only an administrator can link a post to a
     * verified organisation.
     */
    $organizationId = null;

    if ($orgName !== '') {
        $orgStmt = $pdo->prepare(
            "INSERT INTO organizations (name, contact, wilaya, status) VALUES (?, ?, ?, 'pending')"
        );
        $orgStmt->execute([$orgName, $contact, $wilaya]);
        $organizationId = (int) $pdo->lastInsertId();

        if ($docPath !== null) {
            $docStmt = $pdo->prepare(
                "INSERT INTO organization_documents (organization_id, file_path, original_name, mime_type)
                 VALUES (?, ?, ?, ?)"
            );
            $docStmt->execute([$organizationId, $docPath, $docOriginal, $docMime]);
        }
    }

    $columns = ['title', 'wilaya', 'field'];
    $values  = [$title, $wilaya, $field];

    if ($section === 'event') {
        $columns[] = 'event_date';
        $values[]  = $event_date;
    }

    array_push($columns, 'description', 'contact', 'image', 'status', 'expires_at', 'organization_id');
    array_push($values, $description, $contact, $imagePath, 'pending', $expires_at, $organizationId);

    if ($translationsJson !== null) {
        $columns[] = 'translations';
        $values[]  = $translationsJson;
    }

    $sql = "INSERT INTO `$table` (`" . implode('`, `', $columns) . "`) VALUES ("
        . implode(', ', array_fill(0, count($values), '?')) . ")";

    $stmt = $pdo->prepare($sql);
    $stmt->execute($values);

    $newId = $pdo->lastInsertId();

    $pdo->commit();


    /* Platform counter: +1 for every submitted post (never decreases) */
    try {
        $pdo->exec("
            INSERT INTO site_stats (stat_key, stat_value)
            VALUES ('people_total', 1)
            ON DUPLICATE KEY UPDATE stat_value = stat_value + 1
        ");
    } catch (Throwable $statsError) {
        error_log('Experlunte stats error: ' . $statsError->getMessage());
    }


    /* =========================================
       9. SUCCESS RESPONSE
       ========================================= */

    sendResponse('success', 'Submitted successfully! Your announcement is awaiting approval.', [
        'id'           => $newId,
        'status'       => 'success',
        'pending'      => true,
        'translations' => $translationsJson !== null
    ]);

} catch (Throwable $e) {

    if ($pdo->inTransaction()) {
        $pdo->rollBack();
    }

    // Remove the uploaded files if the database insert fails
    cleanupFiles($uploadedFilePath, $docFilePath);

    error_log('Experlunte publishing error: ' . $e->getMessage());

    sendResponse('error', 'Database error. Could not save your publication.');
}