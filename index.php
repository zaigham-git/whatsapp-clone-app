<?php

require_once __DIR__ . '/config/database.php';

if (empty($_SESSION['user_id'])) {
    redirect('auth/login.php');
}

$userId = (int) $_SESSION['user_id'];
$error = '';
$success = '';

try {
    $stmt = $conn->prepare(
        "SELECT id, phone_number, display_name, profile_picture
         FROM users
         WHERE id = ? AND is_verified = 1
         LIMIT 1"
    );
    $stmt->execute([$userId]);
    $currentUser = $stmt->fetch();

    if (!$currentUser) {
        $_SESSION = [];
        session_destroy();
        redirect('auth/login.php');
    }
} catch (PDOException $e) {
    error_log($e->getMessage());
    exit('Unable to load your account.');
}

// STATUS STORAGE (created automatically if it does not exist)
try {
    $conn->exec("CREATE TABLE IF NOT EXISTS statuses (
        id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
        user_id BIGINT UNSIGNED NOT NULL,
        status_type ENUM('text','image','video') NOT NULL DEFAULT 'text',
        text_content TEXT NULL,
        media_path VARCHAR(255) NULL,
        created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
        expires_at DATETIME NOT NULL,
        INDEX idx_status_user_expiry (user_id, expires_at)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
} catch (PDOException $e) {
    error_log('Status table setup: ' . $e->getMessage());
}

// FORM ACTIONS
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verify_csrf();
    $action = $_POST['action'] ?? '';

    try {
        if ($action === 'upload_status') {
            $statusText = trim($_POST['status_text'] ?? '');
            $hasFile = isset($_FILES['status_media']) && $_FILES['status_media']['error'] !== UPLOAD_ERR_NO_FILE;
            $statusType = 'text';
            $mediaPath = null;

            if (!$hasFile && $statusText === '') {
                $error = 'Please write something or choose a photo/video.';
            } elseif (strlen($statusText) > 700) {
                $error = 'Status text must be 700 characters or less.';
            } else {
                if ($hasFile) {
                    if ($_FILES['status_media']['error'] !== UPLOAD_ERR_OK) {
                        $error = 'The file could not be uploaded. Please try again.';
                    } elseif ($_FILES['status_media']['size'] > 16 * 1024 * 1024) {
                        $error = 'Photo/video size must be 16 MB or less.';
                    } else {
                        $tmp = $_FILES['status_media']['tmp_name'];
                        $mime = (new finfo(FILEINFO_MIME_TYPE))->file($tmp);
                        $allowed = [
                            'image/jpeg' => ['jpg', 'image'],
                            'image/png' => ['png', 'image'],
                            'image/webp' => ['webp', 'image'],
                            'image/gif' => ['gif', 'image'],
                            'video/mp4' => ['mp4', 'video'],
                            'video/webm' => ['webm', 'video']
                        ];
                        if (!isset($allowed[$mime])) {
                            $error = 'Only JPG, PNG, WEBP, GIF, MP4 and WEBM files are allowed.';
                        } elseif (str_starts_with($mime, 'image/') && @getimagesize($tmp) === false) {
                            $error = 'The selected image is not valid.';
                        } else {
                            $statusType = $allowed[$mime][1];
                            $rawData = file_get_contents($tmp);
                            if ($rawData === false) {
                                $error = 'Unable to read the selected status file.';
                            } else {
                                $mediaPath = 'data:' . $mime . ';base64,' . base64_encode($rawData);
                            }
                        }
                    }
                }

                if ($error === '') {
                    $save = $conn->prepare("INSERT INTO statuses (user_id, status_type, text_content, media_path, expires_at)
                        VALUES (?, ?, ?, ?, DATE_ADD(NOW(), INTERVAL 24 HOUR))");
                    $save->execute([$userId, $statusType, $statusText !== '' ? $statusText : null, $mediaPath]);
                    redirect('index.php?section=updates&status_uploaded=1');
                }
            }
        } elseif ($action === 'update_profile_picture') {
            if (!isset($_FILES['profile_picture']) || $_FILES['profile_picture']['error'] !== UPLOAD_ERR_OK) {
                $error = 'Please choose a picture to upload.';
            } elseif ($_FILES['profile_picture']['size'] > 3 * 1024 * 1024) {
                $error = 'Picture size must be 3 MB or less.';
            } else {
                $tmpFile = $_FILES['profile_picture']['tmp_name'];
                $finfo = new finfo(FILEINFO_MIME_TYPE);
                $mimeType = $finfo->file($tmpFile);
                $allowedTypes = [
                    'image/jpeg' => 'jpg',
                    'image/png' => 'png',
                    'image/webp' => 'webp'
                ];

                if (!isset($allowedTypes[$mimeType]) || @getimagesize($tmpFile) === false) {
                    $error = 'Only JPG, PNG, and WEBP images are allowed.';
                } else {
                    $uploadDirectory = __DIR__ . '/uploads/profile_pictures';

                    if (!is_dir($uploadDirectory) && !mkdir($uploadDirectory, 0755, true)) {
                        $error = 'Unable to create the profile picture folder.';
                    } else {
                        $fileName = 'user_' . $userId . '_' . bin2hex(random_bytes(8)) . '.' . $allowedTypes[$mimeType];
                        $relativePath = 'uploads/profile_pictures/' . $fileName;
                        $destination = __DIR__ . '/' . $relativePath;

                        if (!move_uploaded_file($tmpFile, $destination)) {
                            $error = 'Picture upload failed. Please try again.';
                        } else {
                            $updatePicture = $conn->prepare(
                                'UPDATE users SET profile_picture = ? WHERE id = ?'
                            );
                            $updatePicture->execute([$relativePath, $userId]);
                            redirect('index.php?profile_picture_updated=1');
                        }
                    }
                }
            }
        } elseif ($action === 'add_contact') {
            $phone = trim($_POST['phone'] ?? '');
            $contactName = trim($_POST['contact_name'] ?? '');

            if (!preg_match('/^\+[1-9][0-9]{7,14}$/', $phone)) {
                $error = 'Enter a valid phone number with country code.';
            } elseif (strlen($contactName) > 100) {
                $error = 'Contact name must not exceed 100 characters.';
            } else {
                $findUser = $conn->prepare(
                    "SELECT id, phone_number, display_name
                     FROM users
                     WHERE phone_number = ? AND is_verified = 1
                     LIMIT 1"
                );
                $findUser->execute([$phone]);
                $contactUser = $findUser->fetch();

                if (!$contactUser) {
                    $error = 'This number is not registered on WhatsApp Clone.';
                } elseif ((int) $contactUser['id'] === $userId) {
                    $error = 'You cannot add your own number.';
                } else {
                    $check = $conn->prepare(
                        "SELECT id FROM contacts
                         WHERE user_id = ? AND contact_user_id = ?
                         LIMIT 1"
                    );
                    $check->execute([$userId, $contactUser['id']]);

                    if ($check->fetch()) {
                        $error = 'This contact is already saved.';
                    } else {
                        $savedName = $contactName !== ''
                            ? $contactName
                            : ($contactUser['display_name'] ?: $contactUser['phone_number']);

                        $insert = $conn->prepare(
                            "INSERT INTO contacts
                            (user_id, contact_user_id, contact_name)
                            VALUES (?, ?, ?)"
                        );
                        $insert->execute([$userId, $contactUser['id'], $savedName]);
                        redirect('index.php?contact_added=1');
                    }
                }
            }
        } elseif ($action === 'remove_contact') {
            $contactId = (int) ($_POST['contact_id'] ?? 0);

            if ($contactId <= 0) {
                $error = 'Invalid contact selected.';
            } else {
                $delete = $conn->prepare(
                    "DELETE FROM contacts WHERE id = ? AND user_id = ?"
                );
                $delete->execute([$contactId, $userId]);
                redirect('index.php?contact_removed=1');
            }
        }
    } catch (PDOException $e) {
        error_log($e->getMessage());
        $error = $e->getCode() === '23000'
            ? 'This contact is already saved.'
            : 'Something went wrong. Please try again.';
    } catch (Throwable $e) {
        error_log($e->getMessage());
        $error = 'Something went wrong. Please try again.';
    }
}

if (isset($_GET['status_uploaded'])) {
    $success = 'Status uploaded successfully. It will disappear after 24 hours.';
}
if (isset($_GET['contact_added'])) {
    $success = 'Contact added successfully.';
}
if (isset($_GET['contact_removed'])) {
    $success = 'Contact removed successfully.';
}
if (isset($_GET['profile_picture_updated'])) {
    $success = 'Profile picture updated successfully.';
    $stmt = $conn->prepare(
        'SELECT id, phone_number, display_name, profile_picture FROM users WHERE id = ? LIMIT 1'
    );
    $stmt->execute([$userId]);
    $currentUser = $stmt->fetch();
}

// FETCH CONTACTS
try {
    $contactsStmt = $conn->prepare(
        "SELECT
            c.id AS contact_id,
            c.contact_name,
            u.id AS user_id,
            u.phone_number,
            u.display_name,
            u.profile_picture,
            u.is_online,
            u.last_seen
         FROM contacts c
         INNER JOIN users u ON u.id = c.contact_user_id
         WHERE c.user_id = ?
         ORDER BY COALESCE(c.contact_name, u.display_name, u.phone_number) ASC"
    );
    $contactsStmt->execute([$userId]);
    $contacts = $contactsStmt->fetchAll();

    // Load every existing private conversation for the Home page chat list.
    $conversationStmt = $conn->prepare(
        "SELECT
            c.id AS chat_id,
            c.updated_at,
            u.id AS other_user_id,
            u.username,
            u.display_name,
            u.phone_number,
            u.profile_picture,
            ct.contact_name,
            (
                SELECT m.message_body
                FROM messages m
                WHERE m.chat_id = c.id
                  AND m.is_deleted = 0
                ORDER BY m.id DESC
                LIMIT 1
            ) AS last_message
         FROM chats c
         INNER JOIN chat_members me
            ON me.chat_id = c.id
           AND me.user_id = ?
           AND me.left_at IS NULL
         INNER JOIN chat_members other_member
            ON other_member.chat_id = c.id
           AND other_member.user_id != ?
           AND other_member.left_at IS NULL
         INNER JOIN users u ON u.id = other_member.user_id
         LEFT JOIN contacts ct
            ON ct.user_id = ?
           AND ct.contact_user_id = other_member.user_id
         WHERE c.chat_type = 'private'
         ORDER BY c.updated_at DESC"
    );
    $conversationStmt->execute([$userId, $userId, $userId]);
    $conversations = $conversationStmt->fetchAll();
    // Jin saved contacts ke sath abhi chat nahi hui, unhein bhi CHATS list mein shamil karein
$existingUserIds = [];
foreach ($conversations as $conv) {
    $existingUserIds[(int) $conv['other_user_id']] = true;
}

$unsentContacts = [];
foreach ($contacts as $ct) {
    if (!isset($existingUserIds[(int) $ct['user_id']])) {
        $unsentContacts[] = $ct;
    }
}
    $chatIdByUser = [];
foreach ($conversations as $conv) {
    $chatIdByUser[(int) $conv['other_user_id']] = (int) $conv['chat_id'];
}
} catch (PDOException $e) {
    error_log($e->getMessage());
    exit('Unable to load contacts.');
}

$userName = !empty($currentUser['display_name'])
    ? $currentUser['display_name']
    : $currentUser['phone_number'];
$userInitial = strtoupper(substr($userName, 0, 1));

// ACTIVE STATUSES: your own status plus statuses from saved contacts
try {
    $statusStmt = $conn->prepare("SELECT s.id, s.user_id, s.status_type, s.text_content, s.media_path, s.created_at,
            COALESCE(NULLIF(u.display_name, ''), u.phone_number) AS status_name, u.profile_picture
        FROM statuses s
        INNER JOIN users u ON u.id = s.user_id
        WHERE s.expires_at > NOW()
          AND (s.user_id = ? OR s.user_id IN (SELECT contact_user_id FROM contacts WHERE user_id = ?))
        ORDER BY s.created_at DESC");
    $statusStmt->execute([$userId, $userId]);
    $activeStatuses = $statusStmt->fetchAll();
} catch (PDOException $e) {
    error_log('Fetch statuses: ' . $e->getMessage());
    $activeStatuses = [];
}

?>
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<title>WhatsApp Clone</title>

<link rel="stylesheet" href="assests/css/style.css">
<link rel="stylesheet" href="assests/css/chat.css">
<link rel="stylesheet" href="assests/css/responsive.css">

<style>
/* HOME PAGE: persistent chat list + active conversation side by side */
.home-chat-heading {
    padding: 12px 16px 8px;
    color: #00a884;
    font-size: 11px;
    font-weight: 700;
    letter-spacing: .5px;
}
.home-chat-list {
    flex: 1 1 auto !important;
    max-height: none !important;
    min-height: 0 !important;
    overflow-y: auto;
    border-bottom: none;
}
.home-chat-row {
    display: flex;
    align-items: center;
    gap: 11px;
    width: 100%;
    padding: 11px 13px;
    border: 0;
    border-bottom: 1px solid rgba(134,150,160,.12);
    background: transparent;
    color: #e9edef;
    text-align: left;
    cursor: pointer;
}
.home-chat-row:hover,
.home-chat-row.active { background: #202c33; }
.home-chat-avatar {
    width: 45px;
    height: 45px;
    flex: 0 0 45px;
    border-radius: 50%;
    overflow: hidden;
    display: flex;
    align-items: center;
    justify-content: center;
    background: #26343c;
    color: #00a884;
    font-weight: 700;
}
.home-chat-avatar img { width: 100%; height: 100%; object-fit: cover; }
.home-chat-details { min-width: 0; flex: 1; display: flex; flex-direction: column; gap: 5px; }
.home-chat-name { color: #e9edef; font-size: 14px; font-weight: 600; }
.home-chat-preview { color: #8696a0; font-size: 12px; white-space: nowrap; overflow: hidden; text-overflow: ellipsis; }
#mainPanel { min-width: 0; overflow: hidden; }
#activeChatFrame { display: none; width: 100%; height: 100%; min-width: 0; min-height: 0; border: 0; background: #0b141a; }
@media (max-width: 760px) {
    .home-chat-list { max-height: 40%; }
    .home-chat-row { gap: 8px; padding: 9px 8px; }
    .home-chat-avatar { width: 37px; height: 37px; flex-basis: 37px; }
}

.nav-sidebar { overflow-y: auto; }
.nav-top { overflow-y: auto; scrollbar-width: none; }
.nav-top::-webkit-scrollbar { display: none; }
.nav-item { flex-shrink: 0; cursor: pointer; }

.nav-bottom {
    display: flex;
    flex-direction: column;
    align-items: center;
    gap: 12px;
    padding-bottom: 12px;
    position: relative;
    z-index: 100;
}
.nav-bottom .nav-item {
    position: relative;
    z-index: 101;
    pointer-events: auto !important;
    cursor: pointer !important;
}


.status-upload-card { background:#111b21; border:1px solid #26343c; border-radius:12px; padding:20px; display:flex; flex-direction:column; gap:12px; max-width:680px; }
.status-upload-card label { color:#e9edef; font-size:14px; font-weight:600; }
.status-upload-card textarea { width:100%; min-height:90px; resize:vertical; background:#202c33; color:#e9edef; border:1px solid #35434b; border-radius:8px; padding:12px; font:inherit; outline:none; }
.status-upload-card textarea:focus { border-color:#00a884; }
.status-upload-card input[type=file] { display:none; }
.status-selected-file { color:#8696a0; font-size:12px; }
.status-help { color:#8696a0; font-size:12px; }
.status-submit { align-self:flex-start; border:0; border-radius:8px; background:#00a884; color:#06251d; padding:11px 20px; font-weight:700; cursor:pointer; }
.status-submit:hover { background:#06cf9b; }
.status-list { display:flex; flex-direction:column; gap:12px; }
.status-entry { display:flex; align-items:flex-start; gap:14px; background:#111b21; border-radius:12px; padding:15px; }
.status-avatar { width:48px; height:48px; border:2px solid #00a884; border-radius:50%; overflow:hidden; display:flex; align-items:center; justify-content:center; flex-shrink:0; color:#00a884; font-weight:700; }
.status-avatar img { width:100%; height:100%; object-fit:cover; }
.status-entry-body { min-width:0; flex:1; color:#e9edef; }
.status-entry-body strong { display:block; font-size:14px; }
.status-entry-body small { display:block; color:#8696a0; font-size:11px; margin-top:4px; }
.status-entry-body p { margin-top:9px; white-space:normal; overflow-wrap:anywhere; }
.status-media-preview { display:block; max-width:min(100%,360px); max-height:420px; object-fit:contain; border-radius:10px; margin-top:10px; background:#000; }

.section-panel {
    width: 100%;
    height: 100%;
    min-height: 0;
    flex-direction: column;
    background: #0b141a;
    color: #e9edef;
    overflow-y: auto;
}
.section-header {
    display: flex;
    align-items: center;
    justify-content: space-between;
    padding: 25px 30px;
    border-bottom: 1px solid #202c33;
    flex-shrink: 0;
}
.section-header h2 { color: #e9edef; font-size: 22px; }
.section-content { padding: 25px 30px; }
.section-empty {
    text-align: center;
    padding: 65px 20px;
    background: #111b21;
    border-radius: 12px;
    margin-top: 20px;
}
.section-empty p { color: #8696a0; font-size: 14px; }
.section-empty h3 { color: #e9edef; margin-bottom: 10px; }

.profile-card {
    display: flex;
    flex-direction: column;
    align-items: center;
    padding: 20px;
}
.profile-large {
    width: 130px;
    height: 130px;
    border-radius: 50%;
    overflow: hidden;
    background: #202c33;
    display: flex;
    align-items: center;
    justify-content: center;
    color: #00a884;
    font-size: 48px;
    margin-bottom: 20px;
}
.profile-large img {
    width: 100%;
    height: 100%;
    object-fit: cover;
}
.profile-upload-form {
    display: flex;
    flex-direction: column;
    align-items: center;
    gap: 12px;
    margin: 5px 0 24px;
}
.profile-upload-form input[type=file] {
    display: none;
}
.profile-upload-button {
    background: #00a884;
    color: #071b16;
    border: 0;
    border-radius: 8px;
    padding: 10px 18px;
    font-weight: 600;
    cursor: pointer;
}
.profile-upload-button:hover { background: #06cf9b; }
.profile-upload-note {
    color: #8696a0;
    font-size: 12px;
    text-align: center;
}
.profile-details {
    background: #111b21;
    border-radius: 12px;
    padding: 22px;
    margin-top: 15px;
}
.profile-detail { padding: 15px 0; }
.profile-detail:not(:last-child) { border-bottom: 1px solid #202c33; }
.profile-detail small {
    display: block;
    color: #8696a0;
    font-size: 12px;
    margin-bottom: 9px;
}
.profile-detail h3 { color: #e9edef; font-size: 15px; font-weight: 500; }

.settings-item {
    display: flex;
    align-items: center;
    gap: 18px;
    width: 100%;
    padding: 18px;
    background: #111b21;
    border: none;
    border-radius: 12px;
    margin-bottom: 12px;
    transition: background 0.2s;
    text-align: left;
    color: inherit;
    cursor: pointer;
    font-family: inherit;
}
.settings-item:hover { background: #202c33; }
.settings-item > div:nth-child(2) { flex: 1; }
.settings-icon {
    width: 45px;
    height: 45px;
    border-radius: 50%;
    background: #202c33;
    display: flex;
    align-items: center;
    justify-content: center;
    font-size: 20px;
    flex-shrink: 0;
}
.settings-item h3 { color: #e9edef; font-size: 15px; margin-bottom: 5px; }
.settings-item p { color: #8696a0; font-size: 12px; }
.settings-arrow { color: #8696a0; font-size: 25px; }
.logout-setting button {
    background: none;
    border: none;
    color: #f15c6d;
    font-size: 15px;
    font-weight: 600;
    cursor: pointer;
    padding: 0;
}
.settings-back {
    background: #202c33;
    color: #00a884;
    border: none;
    border-radius: 8px;
    padding: 12px 18px;
    cursor: pointer;
    font-size: 14px;
    margin-bottom: 25px;
}
.settings-back:hover { background: #2a3942; }
#settingsDetailContent h2 {
    color: #e9edef;
    font-size: 22px;
    margin-bottom: 10px;
}
#settingsDetailContent > p {
    color: #8696a0;
    font-size: 14px;
    margin-bottom: 22px;
}
.settings-detail-row {
    background: #111b21;
    border-bottom: 1px solid #202c33;
    padding: 18px;
    color: #e9edef;
    border-radius: 8px;
    margin-bottom: 10px;
}
.settings-detail-row p {
    color: #8696a0;
    font-size: 12px;
    margin-top: 6px;
}
@media (max-width: 600px) {
    .section-header { padding: 20px; }
    .section-content { padding: 18px; }
}

/* RESTORE HOME LAYOUT: keep the navigation, chat list and conversation panel visible. */
html, body { width:100%; height:100%; min-height:100%; margin:0; }
body { overflow:hidden; background:#0b141a; }
.app { display:flex; flex-direction:row; align-items:stretch; width:100%; height:100vh; min-width:0; min-height:0; overflow:hidden; background:#0b141a; }
.app > .nav-sidebar { display:flex; flex:0 0 84px; flex-direction:column; align-items:center; justify-content:space-between; width:84px; min-width:84px; height:100%; min-height:0; background:#202c33; border-right:1px solid #2a3942; z-index:20; }
.app > #chatSidebar.sidebar { display:flex; flex:0 0 380px; flex-direction:column; width:380px; min-width:300px; max-width:42vw; height:100%; min-height:0; overflow:hidden; background:#111b21; border-right:1px solid #2a3942; }
#chatSidebar .home-chat-list { flex:0 1 42%; min-height:100px; max-height:42%; overflow-y:auto; }
#chatSidebar .chat-list { flex:1 1 auto; min-height:0; overflow-y:auto; }
#mainPanel.chat-area { display:flex; flex:1 1 auto; flex-direction:column; width:0; min-width:0; height:100%; min-height:0; overflow:hidden; position:relative; background:#0b141a; }
#chatWelcome.welcome { display:flex; flex:1 1 auto; flex-direction:column; align-items:center; justify-content:center; width:100%; min-width:0; min-height:0; padding:32px; text-align:center; background:#0b141a; color:#e9edef; }
#chatWelcome h2 { color:#e9edef; margin:0 0 12px; }
#chatWelcome p { color:#8696a0; line-height:1.7; }
#activeChatFrame { flex:1 1 auto; width:100%; height:100%; min-width:0; min-height:0; border:0; background:#0b141a; }
#mainPanel > .section-panel { flex:1 1 auto; width:100%; min-width:0; min-height:0; height:100%; overflow-y:auto; background:#0b141a; }
.nav-sidebar .nav-top, .nav-sidebar .nav-bottom { display:flex; flex-direction:column; align-items:center; gap:14px; width:100%; }
.nav-sidebar .nav-item { display:flex; align-items:center; justify-content:center; width:56px; height:56px; margin:4px 0; border:0; border-radius:14px; background:transparent; color:#cbd5da; font-size:24px; }
.nav-sidebar .nav-item.active, .nav-sidebar .nav-item:hover { background:#35454e; color:#fff; }
@media (max-width:760px) {
  .app > #chatSidebar.sidebar { flex-basis:310px; width:310px; min-width:260px; }
  .app > .nav-sidebar { flex-basis:64px; width:64px; min-width:64px; }
}
@media (max-width:520px) {
  .app > #chatSidebar.sidebar { flex-basis:42%; width:42%; min-width:0; }
  .app > .nav-sidebar { flex-basis:58px; width:58px; min-width:58px; }
  #chatWelcome.welcome { padding:16px; }
}

</style>
</head>

<body>
<div class="app">

    <nav class="nav-sidebar">
        <div class="nav-top">
            <button type="button" class="nav-item active" data-section="chats" title="Chats">💬</button>
            <button type="button" class="nav-item" data-section="updates" title="Updates">◉</button>
            <button type="button" class="nav-item" data-section="calls" title="Calls">☎</button>
        </div>

        <div class="nav-bottom">
            <button type="button" class="nav-item" data-section="settings" title="Settings">⚙</button>
        </div>
    </nav>

    <div class="sidebar" id="chatSidebar">
        <div class="header">
            <h2>Chats</h2>
        </div>

        <?php if ($error): ?>
            <div class="notice error"><?= e($error) ?></div>
        <?php endif; ?>
        <?php if ($success): ?>
            <div class="notice success"><?= e($success) ?></div>
        <?php endif; ?>

        <div class="search">
            <input type="text" id="searchContact" placeholder="Search chats and contacts...">
        </div>

        <div class="home-chat-heading">CHATS (<?= count($conversations) + count($unsentContacts) ?>)</div>
        <div class="home-chat-list" id="homeChatList">
            <?php if (empty($conversations) && empty($unsentContacts)): ?>
                <div class="empty" style="padding:16px;color:#8696a0;">No chats yet. Add a contact from Settings to start a conversation.</div>
            <?php else: ?>
                <?php foreach ($conversations as $conversation): ?>
                    <?php
                    $conversationName = !empty($conversation['contact_name'])
                        ? $conversation['contact_name']
                        : (!empty($conversation['display_name'])
                            ? $conversation['display_name']
                            : (!empty($conversation['username']) ? $conversation['username'] : $conversation['phone_number']));
                    $conversationPreview = $conversation['last_message'] ?? 'No messages yet';
                    $conversationPicture = $conversation['profile_picture'] ?? '';
                    ?>
                    <button type="button" class="home-chat-row"
                        data-chat-id="<?= (int) $conversation['chat_id'] ?>"
                        data-name="<?= e(strtolower($conversationName)) ?>"
                        data-phone="<?= e($conversation['phone_number']) ?>">
                        <span class="home-chat-avatar">
                            <?php if ($conversationPicture): ?>
                                <img src="<?= e($conversationPicture) ?>" alt="">
                            <?php else: ?>
                                <?= e(strtoupper(substr($conversationName, 0, 1))) ?>
                            <?php endif; ?>
                        </span>
                        <span class="home-chat-details">
                            <span class="home-chat-name"><?= e($conversationName) ?></span>
                            <span class="home-chat-preview"><?= e($conversationPreview ?: 'No messages yet') ?></span>
                        </span>
                    </button>
                <?php endforeach; ?>

                <?php foreach ($unsentContacts as $contact): ?>
                    <?php
                    $cName = !empty($contact['contact_name'])
                        ? $contact['contact_name']
                        : (!empty($contact['display_name']) ? $contact['display_name'] : $contact['phone_number']);
                    $cPic = $contact['profile_picture'] ?? '';
                    ?>
                    <form method="POST" action="chats/open_chat.php" class="open-chat-form" style="margin:0;">
                        <input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>">
                        <input type="hidden" name="contact_user_id" value="<?= (int) $contact['user_id'] ?>">
                        <button type="submit" class="home-chat-row"
                            data-name="<?= e(strtolower($cName)) ?>"
                            data-phone="<?= e($contact['phone_number']) ?>">
                            <span class="home-chat-avatar">
                                <?php if ($cPic): ?>
                                    <img src="<?= e($cPic) ?>" alt="">
                                <?php else: ?>
                                    <?= e(strtoupper(substr($cName, 0, 1))) ?>
                                <?php endif; ?>
                            </span>
                            <span class="home-chat-details">
                                <span class="home-chat-name"><?= e($cName) ?></span>
                                <span class="home-chat-preview"><?= e($contact['phone_number']) ?></span>
                            </span>
                        </button>
                    </form>
                <?php endforeach; ?>
            <?php endif; ?>
        </div>
    <?php
    $cName = !empty($contact['contact_name'])
        ? $contact['contact_name']
        : (!empty($contact['display_name']) ? $contact['display_name'] : $contact['phone_number']);
    $cPic = $contact['profile_picture'] ?? '';
    ?>
    <form method="POST" action="chats/open_chat.php" class="open-chat-form" style="margin:0;">
        <input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>">
        <input type="hidden" name="contact_user_id" value="<?= (int) $contact['user_id'] ?>">
        <button type="submit" class="home-chat-row"
            data-name="<?= e(strtolower($cName)) ?>"
            data-phone="<?= e($contact['phone_number']) ?>">
            <span class="home-chat-avatar">
                <?php if ($cPic): ?>
                    <img src="<?= e($cPic) ?>" alt="">
                <?php else: ?>
                    <?= e(strtoupper(substr($cName, 0, 1))) ?>
                <?php endif; ?>
            </span>
            <span class="home-chat-details">
                <span class="home-chat-name"><?= e($cName) ?></span>
                <span class="home-chat-preview"><?= e($contact['phone_number']) ?></span>
            </span>
        </button>
    </form>
<?php endforeach; ?>?>
                        </span>
                        <span class="home-chat-details">
                            <span class="home-chat-name"><?= e($conversationName) ?></span>
                            <span class="home-chat-preview"><?= e($conversationPreview ?: 'No messages yet') ?></span>
                        </span>
                    </button>
                <?php endforeach; ?>
            <?php endif; ?>
        </div>

       
    </div>

    <div class="chat-area" id="mainPanel">
        <div class="welcome" id="chatWelcome">
            <h2>WhatsApp Clone</h2>
            <p>
                All your conversations are listed on the left.<br>
                Select any chat to open it here without leaving the Home page.
            </p>
        </div>
        <iframe id="activeChatFrame" title="Active conversation" allow="camera; microphone; autoplay"></iframe>

        <div class="section-panel" id="updatesPanel" style="display:none;">
            <div class="section-header"><h2>Updates</h2><span>◉</span></div>
            <div class="section-content">
                <?php if ($error): ?><div class="notice error"><?= e($error) ?></div><?php endif; ?>
                <?php if ($success): ?><div class="notice success"><?= e($success) ?></div><?php endif; ?>
                <h3 style="margin-bottom:18px;">Status</h3>
                <form class="status-upload-card" method="POST" action="index.php?section=updates" enctype="multipart/form-data">
                    <input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>">
                    <input type="hidden" name="action" value="upload_status">
                    <label for="statusText">Write a status</label>
                    <textarea id="statusText" name="status_text" maxlength="700" placeholder="What's on your mind?"></textarea>
                    <input id="statusMedia" type="file" name="status_media" accept="image/jpeg,image/png,image/webp,image/gif,video/mp4,video/webm">
                    <span class="status-selected-file" id="statusSelectedFile">No file selected</span>
                    <small class="status-help">JPG, PNG, WEBP, GIF, MP4 or WEBM · Maximum 16 MB · Expires in 24 hours</small>
                    <button type="button" class="status-submit" id="shareStatusButton">＋ Select a file / Share Status</button>
                </form>

                <h3 style="color:#8696a0;font-size:13px;margin:28px 0 15px;">RECENT UPDATES</h3>
                <?php if (empty($activeStatuses)): ?>
                    <div class="section-empty"><h3>No updates yet</h3><p>Your status and your contacts' status updates will appear here.</p></div>
                <?php else: ?>
                    <div class="status-list">
                    <?php foreach ($activeStatuses as $status): ?>
                        <div class="status-entry">
                            <div class="status-avatar"><?php if (!empty($status['profile_picture'])): ?><img src="<?= e($status['profile_picture']) ?>" alt=""><?php else: ?><?= e(strtoupper(substr($status['status_name'], 0, 1))) ?><?php endif; ?></div>
                            <div class="status-entry-body">
                                <strong><?= e((int)$status['user_id'] === $userId ? 'My Status' : $status['status_name']) ?></strong>
                                <small><?= e(date('M j, g:i A', strtotime($status['created_at']))) ?></small>
                                <?php if (!empty($status['text_content'])): ?><p><?= nl2br(e($status['text_content'])) ?></p><?php endif; ?>
                                <?php if (!empty($status['media_path']) && $status['status_type'] === 'image'): ?><img class="status-media-preview" src="<?= e($status['media_path']) ?>" alt="Status photo"><?php elseif (!empty($status['media_path']) && $status['status_type'] === 'video'): ?><video class="status-media-preview" controls preload="metadata"><source src="<?= e($status['media_path']) ?>"></video><?php endif; ?>
                            </div>
                        </div>
                    <?php endforeach; ?>
                    </div>
                <?php endif; ?>
            </div>
        </div>

        <div class="section-panel" id="callsPanel" style="display:none;">
            <div class="section-header"><h2>Calls</h2><span>☎</span></div>
            <div class="section-content">
                <h3 style="margin-bottom:18px;">Recent Calls</h3>
                <div style="display:flex;align-items:center;gap:15px;padding:16px;background:#202c33;border-radius:12px;">
                    <div style="width:48px;height:48px;background:#2a3942;border-radius:50%;display:flex;align-items:center;justify-content:center;color:#00a884;font-size:22px;">☎</div>
                    <div><h4>Your recent calls</h4><p style="color:#8696a0;font-size:12px;margin-top:5px;">Your call history will appear here.</p></div>
                </div>
                <div class="section-empty"><h3>No calls yet</h3><p>Your voice and video call history will appear here.</p></div>
            </div>
        </div>

        <!-- SETTINGS AND ITS INNER PAGES -->
        <div class="section-panel" id="settingsPanel" style="display:none;">
            <div class="section-header">
                <h2 id="settingsHeading">Settings</h2>
                <span>⚙</span>
            </div>
            <div class="section-content">
                <div id="settingsList">
                    <button type="button" class="settings-item" data-setting="add-contact">
                        <div class="settings-icon">➕</div>
                        <div><h3>Add New Contact</h3><p>Add someone using their registered phone number</p></div>
                        <span class="settings-arrow">›</span>
                    </button>
                    <button type="button" class="settings-item" data-setting="account">
                        <div class="settings-icon">👤</div><div><h3>Account</h3><p>Manage your account information</p></div><span class="settings-arrow">›</span>
                    </button>
                    <button type="button" class="settings-item" data-setting="privacy">
                        <div class="settings-icon">🔒</div><div><h3>Privacy</h3><p>Control who can see your information</p></div><span class="settings-arrow">›</span>
                    </button>
                    <button type="button" class="settings-item" data-setting="chats">
                        <div class="settings-icon">💬</div><div><h3>Chats</h3><p>Chat settings and preferences</p></div><span class="settings-arrow">›</span>
                    </button>
                    <button type="button" class="settings-item" data-setting="notifications">
                        <div class="settings-icon">🔔</div><div><h3>Notifications</h3><p>Manage message and call notifications</p></div><span class="settings-arrow">›</span>
                    </button>
                    <button type="button" class="settings-item" data-setting="storage">
                        <div class="settings-icon">📁</div><div><h3>Storage and Data</h3><p>Manage storage and data usage</p></div><span class="settings-arrow">›</span>
                    </button>
                    <button type="button" class="settings-item" data-setting="profile">
                        <div class="settings-icon">👤</div><div><h3>Profile</h3><p>View your name, photo and phone number</p></div><span class="settings-arrow">›</span>
                    </button>
                    <button type="button" class="settings-item" data-setting="help">
                        <div class="settings-icon">❔</div><div><h3>Help</h3><p>Help center and contact support</p></div><span class="settings-arrow">›</span>
                    </button>
                    <form action="auth/logout.php" method="POST" style="margin:0;">
    <input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>">
    <button type="submit" class="settings-item logout-setting">
        <div class="settings-icon">↪</div>
        <div>
            <h3 style="color:#f15c6d;margin:0;">Logout</h3>
            <p style="margin:0;">Log out of your account</p>
        </div>
        <span class="settings-arrow">›</span>
    </button>
</form>
                </div>

                <div id="settingsDetail" style="display:none;">
                    <button type="button" id="settingsBack" class="settings-back">← Back to Settings</button>
                    <div id="settingsDetailContent"></div>
                </div>
            </div>
        </div>
    </div>
</div>

<script>
// CONTACT SEARCH
const searchInput = document.getElementById('searchContact');
if (searchInput) {
    searchInput.addEventListener('input', function () {
        const search = this.value.toLowerCase().trim();
        document.querySelectorAll('.chat-item, .home-chat-row').forEach(function (item) {
            const name = item.dataset.name || '';
            const phone = item.dataset.phone || '';
            item.style.display = name.includes(search) || phone.includes(search) ? 'flex' : 'none';
        });
    });
}

// Open the selected conversation in the Home page's right panel.
const activeChatFrame = document.getElementById('activeChatFrame');
const chatWelcome = document.getElementById('chatWelcome');
document.querySelectorAll('.home-chat-row').forEach(function(row) {
    row.addEventListener('click', function() {
        const chatId = this.dataset.chatId;
        if (!chatId || !activeChatFrame) return;
        document.querySelectorAll('.home-chat-row').forEach(function(item) {
            item.classList.remove('active');
        });
        // Saved contact par click karne se bhi right panel (embed=1) mein chat khulegi
document.querySelectorAll('.open-chat-form').forEach(function(form) {
    form.addEventListener('submit', function(event) {
        const chatId = Number(this.dataset.chatId || 0);
        if (chatId > 0 && activeChatFrame) {
            event.preventDefault();
            document.querySelectorAll('.home-chat-row').forEach(function(item) {
                item.classList.toggle('active', Number(item.dataset.chatId) === chatId);
            });
            activeChatFrame.src = 'chats/chat.php?chat_id=' + encodeURIComponent(chatId) + '&embed=1';
            activeChatFrame.style.display = 'block';
            if (chatWelcome) chatWelcome.style.display = 'none';
            window.showSection('chats');
        }
    });
});
        this.classList.add('active');
        activeChatFrame.src = 'chats/chat.php?chat_id=' + encodeURIComponent(chatId) + '&embed=1';
        activeChatFrame.style.display = 'block';
        if (chatWelcome) chatWelcome.style.display = 'none';
        window.showSection('chats');
    });
});

// MAIN SECTION NAVIGATION
const sidebar = document.getElementById('chatSidebar');
const mainPanel = document.getElementById('mainPanel');

const sections = {
    chats: document.getElementById('chatWelcome'),
    updates: document.getElementById('updatesPanel'),
    calls: document.getElementById('callsPanel'),
    settings: document.getElementById('settingsPanel')
};

window.showSection = function(section) {
    if (!sections[section]) return;

    Object.values(sections).forEach(function(panel) {
        if (panel) panel.style.display = 'none';
    });

    document.querySelectorAll('.nav-item[data-section]').forEach(function(button) {
        button.classList.toggle('active', button.dataset.section === section);
    });

    if (sidebar) sidebar.style.display = section === 'chats' ? 'flex' : 'none';
    if (mainPanel) mainPanel.style.display = 'flex';

    if (section === 'chats') {
        const hasActiveChat = !!(activeChatFrame && activeChatFrame.getAttribute('src'));
        if (sections.chats) sections.chats.style.display = hasActiveChat ? 'none' : 'flex';
        if (activeChatFrame) activeChatFrame.style.display = hasActiveChat ? 'block' : 'none';
    } else {
        sections[section].style.display = 'flex';
        if (activeChatFrame) activeChatFrame.style.display = 'none';
    }

    if (section === 'settings') {
        const list = document.getElementById('settingsList');
        const detail = document.getElementById('settingsDetail');
        const heading = document.getElementById('settingsHeading');
        if (list) list.style.display = 'block';
        if (detail) detail.style.display = 'none';
        if (heading) heading.textContent = 'Settings';
    }
};

document.querySelectorAll('.nav-item[data-section]').forEach(function(button) {
    button.addEventListener('click', function(event) {
        event.preventDefault();
        window.showSection(this.dataset.section);
    });
});

const homeParams = new URLSearchParams(window.location.search);
if (homeParams.get('section') === 'updates') {
    window.showSection('updates');
}
if (homeParams.get('chat_id')) {
    const initialChat = document.querySelector('.home-chat-row[data-chat-id="' + homeParams.get('chat_id') + '"]');
    if (initialChat) initialChat.click();
}

// SETTINGS INNER PAGES
const settingsPages = {
    'add-contact': {
        title: 'Add New Contact',
        description: 'Enter the registered phone number of the person you want to add.'
    },
    account: {
        title: 'Account',
        description: 'Manage your WhatsApp Clone account.',
        items: [
            ['Account Information', 'View your registered account details.'],
            ['Phone Number', 'Your registered phone number: <?= e($currentUser['phone_number']) ?>'],
            ['Security', 'Account security settings.'],
            ['Delete Account', 'Account deletion options are not connected yet.']
        ]
    },
    privacy: {
        title: 'Privacy',
        description: 'Manage your privacy preferences.',
        items: [
            ['Last Seen', 'Control who can see your last seen information.'],
            ['Profile Photo', 'Manage who can view your profile picture.'],
            ['About', 'Control who can see your About information.'],
            ['Blocked Contacts', 'View and manage blocked contacts.']
        ]
    },
    chats: {
        title: 'Chats',
        description: 'Manage your chat preferences.',
        items: [
            ['Theme', 'Chat appearance preferences.'],
            ['Wallpaper', 'Choose your chat background.'],
            ['Chat Backup', 'Backup functionality is not connected yet.'],
            ['Chat History', 'Manage your chat history.']
        ]
    },
    notifications: {
        title: 'Notifications',
        description: 'Manage your notification preferences.',
        items: [
            ['Message Notifications', 'Control message notification preferences.'],
            ['Group Notifications', 'Control group notification preferences.'],
            ['Call Notifications', 'Manage incoming call notifications.'],
            ['Notification Sounds', 'Notification sound preferences.']
        ]
    },
    storage: {
        title: 'Storage and Data',
        description: 'Manage storage and data usage.',
        items: [
            ['Storage Usage', 'View your storage usage.'],
            ['Network Usage', 'Network usage information.'],
            ['Media Auto-Download', 'Manage automatic media downloads.'],
            ['Data Usage', 'Manage your data preferences.']
        ]
    },
    profile: {
        title: 'Profile',
        description: 'Your profile information.',
        photo: `<?php if (!empty($currentUser['profile_picture'])): ?><img src="<?= e($currentUser['profile_picture']) ?>" alt="Profile Picture"><?php else: ?><?= e($userInitial) ?><?php endif; ?>`,
        items: [
            ['Name', '<?= e($userName) ?>'],
            ['Phone Number', '<?= e($currentUser['phone_number']) ?>'],
            ['About', 'Hey there! I am using WhatsApp.']
        ]
    },
    help: {
        title: 'Help',
        description: 'Get help with WhatsApp Clone.',
        items: [
            ['Help Center', 'Help center functionality is not connected yet.'],
            ['Contact Support', 'Support functionality is not connected yet.'],
            ['Terms and Privacy Policy', 'View information about terms and privacy.'],
            ['App Information', 'WhatsApp Clone.']
        ]
    }
};

const settingsList = document.getElementById('settingsList');
const settingsDetail = document.getElementById('settingsDetail');
const settingsDetailContent = document.getElementById('settingsDetailContent');
const settingsHeading = document.getElementById('settingsHeading');
const settingsBack = document.getElementById('settingsBack');

document.querySelectorAll('[data-setting]').forEach(function(button) {
    button.addEventListener('click', function() {
        const settingKey = this.dataset.setting;
        const page = settingsPages[settingKey];
        if (!page) return;

        settingsList.style.display = 'none';
        settingsDetail.style.display = 'block';
        settingsHeading.textContent = page.title;

        let content = '<h2>' + page.title + '</h2><p>' + page.description + '</p>';

        if (settingKey === 'add-contact') {
            content += `
                <div class="add-contact settings-add-contact">
                    <form method="POST" action="index.php">
                        <input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>">
                        <input type="hidden" name="action" value="add_contact">
                        <input type="tel" name="phone" placeholder="Phone number e.g. +923001234567" required>
                        <input type="text" name="contact_name" placeholder="Contact name (optional)" maxlength="100">
                        <button type="submit">Add Contact</button>
                    </form>
                </div>`;
        }

        if (page.photo) {
            content += '<div class="profile-card"><div class="profile-large">' + page.photo + '</div></div>';
        }

        if (settingKey === 'profile') {
            content += `
                <form class="profile-upload-form" action="index.php" method="POST" enctype="multipart/form-data">
                    <input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>">
                    <input type="hidden" name="action" value="update_profile_picture">
                    <input
                        type="file"
                        id="profilePictureInput"
                        name="profile_picture"
                        accept=".jpg,.jpeg,.png,.webp,image/jpeg,image/png,image/webp"
                        required
                    >
                    <button type="button" class="profile-upload-button" id="changeProfilePicture">
                        Change Profile Picture
                    </button>
                    <span class="profile-upload-note">JPG, PNG or WEBP · Maximum 3 MB</span>
                </form>`;
        }

        settingsDetailContent.innerHTML = content;

        // Open the file chooser only after the user clicks Change Profile Picture.
        if (settingKey === 'profile') {
            const changeButton = document.getElementById('changeProfilePicture');
            const pictureInput = document.getElementById('profilePictureInput');

            changeButton.addEventListener('click', function() {
                pictureInput.click();
            });

            pictureInput.addEventListener('change', function() {
                if (this.files && this.files.length > 0) {
                    this.form.submit();
                }
            });
        }

        page.items.forEach(function(item) {
            const row = document.createElement('div');
            row.className = 'settings-detail-row';

            const heading = document.createElement('h3');
            heading.textContent = item[0];

            const paragraph = document.createElement('p');
            paragraph.textContent = item[1];

            row.appendChild(heading);
            row.appendChild(paragraph);
            settingsDetailContent.appendChild(row);
        });
    });
});

if (settingsBack) {
    settingsBack.addEventListener('click', function() {
        settingsDetail.style.display = 'none';
        settingsList.style.display = 'block';
        settingsHeading.textContent = 'Settings';
    });
}
</script>
<script>
document.addEventListener('DOMContentLoaded', function () {
    const statusMedia = document.getElementById('statusMedia');
    const selectedFile = document.getElementById('statusSelectedFile');
    const shareButton = document.getElementById('shareStatusButton');
    const statusForm = statusMedia ? statusMedia.closest('form') : null;
    const statusText = document.getElementById('statusText');

    if (statusMedia && selectedFile && shareButton && statusForm) {
        // One combined button: choose a file, then the status uploads automatically.
        shareButton.addEventListener('click', function () {
            if (statusMedia.files && statusMedia.files.length) {
                statusForm.requestSubmit();
            } else if (statusText && statusText.value.trim() !== '') {
                // Text-only status can also be shared using the same button.
                statusForm.requestSubmit();
            } else {
                statusMedia.click();
            }
        });

        statusMedia.addEventListener('change', function () {
            if (this.files && this.files.length) {
                selectedFile.textContent = this.files[0].name;
                shareButton.textContent = 'Share Status';
                statusForm.requestSubmit();
            } else {
                selectedFile.textContent = 'No file selected';
                shareButton.textContent = '＋ Select a file / Share Status';
            }
        });
    }
});
</script>
</body>
</html>