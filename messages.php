
<?php
session_start();

header("Cache-Control: no-store, no-cache, must-revalidate, max-age=0");
header("Pragma: no-cache");
header("Expires: 0");

if (!isset($_SESSION["user_id"])) {
    header("Location: login.php");
    exit();
}

require_once __DIR__ . "/config/supabase.php";

if (!isset($supabase) || !($supabase instanceof PDO)) {
    die("Database connection is unavailable.");
}

$current_user_id = (int)$_SESSION["user_id"];

function h($value) {
    return htmlspecialchars((string)$value, ENT_QUOTES, "UTF-8");
}

/* =========================================================
   CURRENT USER
========================================================= */

$user_stmt = $supabase->prepare("
    SELECT id, name, email, student_id
    FROM public.users
    WHERE id = :id
    LIMIT 1
");

$user_stmt->execute([":id" => $current_user_id]);
$current_user = $user_stmt->fetch(PDO::FETCH_ASSOC);

if (!$current_user) {
    session_destroy();
    header("Location: login.php");
    exit();
}

$profile_initial = strtoupper(substr(trim($current_user["name"]), 0, 1));

/* =========================================================
   SEND MESSAGE
========================================================= */

if ($_SERVER["REQUEST_METHOD"] === "POST" && isset($_POST["send_message"])) {

    $receiver_id = (int)($_POST["receiver_id"] ?? 0);
    $item_id = (int)($_POST["item_id"] ?? 0);
    $message = trim($_POST["message"] ?? "");

    try {

        if (
            $receiver_id <= 0 ||
            $item_id <= 0 ||
            $receiver_id === $current_user_id
        ) {
            throw new Exception("Invalid conversation.");
        }

        if ($message === "") {
            throw new Exception("Message cannot be empty.");
        }

        // Verify that the receiver and item exist.
        $verify_stmt = $supabase->prepare("
            SELECT
                (SELECT COUNT(*) FROM public.users WHERE id = :receiver_id) AS receiver_exists,
                (SELECT COUNT(*) FROM public.items WHERE id = :item_id) AS item_exists
        ");

        $verify_stmt->execute([
            ":receiver_id" => $receiver_id,
            ":item_id" => $item_id
        ]);

        $verification = $verify_stmt->fetch(PDO::FETCH_ASSOC);

        if (
            (int)$verification["receiver_exists"] === 0 ||
            (int)$verification["item_exists"] === 0
        ) {
            throw new Exception("The selected user or item does not exist.");
        }

        $insert = $supabase->prepare("
            INSERT INTO public.messages
                (sender_id, receiver_id, item_id, message, is_read)
            VALUES
                (:sender, :receiver, :item, :message, FALSE)
        ");

        $insert->execute([
            ":sender" => $current_user_id,
            ":receiver" => $receiver_id,
            ":item" => $item_id,
            ":message" => $message
        ]);

        $_SESSION["message_status"] = "success";

    } catch (Throwable $e) {

        error_log("RTU Send Message Error: " . $e->getMessage());
        $_SESSION["message_status"] = "error";
    }

    header("Location: messages.php?user=" . $receiver_id . "&item=" . $item_id);
    exit();
}

/* =========================================================
   SELECTED CONVERSATION
========================================================= */

$selected_user = (int)($_GET["user"] ?? 0);
$selected_item = (int)($_GET["item"] ?? 0);

$selected_person = null;
$selected_item_data = null;
$chat_messages = [];

$messages_error = false;
$conversations_error = false;

/* =========================================================
   USER ID SEARCH
========================================================= */

$search_notice = "";

if (isset($_GET["search_user_id"])) {

    $search_id = (int)$_GET["search_user_id"];

    if ($search_id <= 0) {

        $search_notice = "Please enter a valid User ID.";

    } elseif ($search_id === $current_user_id) {

        $search_notice = "You cannot search for your own account.";

    } else {

        try {

            $search_user_stmt = $supabase->prepare("
                SELECT id, name
                FROM public.users
                WHERE id = :id
                LIMIT 1
            ");

            $search_user_stmt->execute([":id" => $search_id]);
            $found_user = $search_user_stmt->fetch(PDO::FETCH_ASSOC);

            if (!$found_user) {

                $search_notice = "No RTU user found with that ID.";

            } else {

                // Find the most recent item-based conversation.
                $existing_chat_stmt = $supabase->prepare("
                    SELECT item_id
                    FROM public.messages
                    WHERE (
                        (sender_id = :sender_one AND receiver_id = :receiver_one)
                        OR
                        (sender_id = :sender_two AND receiver_id = :receiver_two)
                    )
                    AND item_id IS NOT NULL
                    ORDER BY created_at DESC, id DESC
                    LIMIT 1
                ");

                $existing_chat_stmt->execute([
                    ":sender_one" => $current_user_id,
                    ":receiver_one" => $search_id,
                    ":sender_two" => $search_id,
                    ":receiver_two" => $current_user_id
                ]);

                $found_item_id = $existing_chat_stmt->fetchColumn();

                if ($found_item_id) {

                    header(
                        "Location: messages.php?user=" .
                        $search_id . "&item=" . (int)$found_item_id
                    );
                    exit();

                } else {

                    $search_notice = "User found, but no previous conversation exists with this user.";
                }
            }

        } catch (Throwable $e) {

            error_log("RTU User Search Error: " . $e->getMessage());
            $search_notice = "Unable to search for this user.";
        }
    }
}

/* =========================================================
   LOAD CONVERSATION LIST
   DIRECT MESSAGE FETCH - NO JOINS
========================================================= */

$conversations = [];

try {

    $conversation_stmt = $supabase->prepare("
        SELECT
            id,
            sender_id,
            receiver_id,
            item_id,
            message,
            created_at
        FROM public.messages
        WHERE sender_id = :sender_id
           OR receiver_id = :receiver_id
        ORDER BY created_at DESC, id DESC
    ");

    $conversation_stmt->execute([
        ":sender_id" => $current_user_id,
        ":receiver_id" => $current_user_id
    ]);

    $all_messages = $conversation_stmt->fetchAll(PDO::FETCH_ASSOC);

    $seen_conversations = [];
    $user_cache = [];
    $item_cache = [];

    foreach ($all_messages as $row) {

        $sender = (int)$row["sender_id"];
        $receiver = (int)$row["receiver_id"];
        $item_id = (int)$row["item_id"];

        $other_user_id = ($sender === $current_user_id)
            ? $receiver
            : $sender;

        if (
            $other_user_id <= 0 ||
            $other_user_id === $current_user_id ||
            $item_id <= 0
        ) {
            continue;
        }

        $conversation_key = $other_user_id . "_" . $item_id;

        // Results are newest first. Keep only the newest preview.
        if (isset($seen_conversations[$conversation_key])) {
            continue;
        }

        $seen_conversations[$conversation_key] = true;

        /* GET OTHER USER */

        if (!array_key_exists($other_user_id, $user_cache)) {

            $person_stmt = $supabase->prepare("
                SELECT id, name
                FROM public.users
                WHERE id = :id
                LIMIT 1
            ");

            $person_stmt->execute([":id" => $other_user_id]);

            $user_cache[$other_user_id] =
                $person_stmt->fetch(PDO::FETCH_ASSOC) ?: null;
        }

        /* GET ITEM */

        if (!array_key_exists($item_id, $item_cache)) {

            $item_stmt = $supabase->prepare("
                SELECT id, item_name, item_type
                FROM public.items
                WHERE id = :id
                LIMIT 1
            ");

            $item_stmt->execute([":id" => $item_id]);

            $item_cache[$item_id] =
                $item_stmt->fetch(PDO::FETCH_ASSOC) ?: null;
        }

        $other_user = $user_cache[$other_user_id];
        $item_data = $item_cache[$item_id];

        $conversations[] = [
            "other_user_id" => $other_user_id,
            "item_id" => $item_id,
            "other_user_name" => $other_user["name"] ?? "Unknown user",
            "item_name" => $item_data["item_name"] ?? "Item unavailable",
            "item_type" => $item_data["item_type"] ?? "",
            "latest_message" => $row["message"] ?? "",
            "latest_time" => $row["created_at"] ?? ""
        ];
    }

} catch (Throwable $e) {

    $conversations_error = true;

    error_log(
        "RTU Conversation List Error | User: " .
        $current_user_id . " | " . $e->getMessage()
    );
}

/* =========================================================
   LOAD SELECTED CHAT
========================================================= */

if (
    $selected_user > 0 &&
    $selected_item > 0 &&
    $selected_user !== $current_user_id
) {

    try {

        $person_stmt = $supabase->prepare("
            SELECT id, name, student_id
            FROM public.users
            WHERE id = :id
            LIMIT 1
        ");

        $person_stmt->execute([":id" => $selected_user]);
        $selected_person = $person_stmt->fetch(PDO::FETCH_ASSOC);

        $item_stmt = $supabase->prepare("
            SELECT id, item_name, item_type
            FROM public.items
            WHERE id = :id
            LIMIT 1
        ");

        $item_stmt->execute([":id" => $selected_item]);
        $selected_item_data = $item_stmt->fetch(PDO::FETCH_ASSOC);

        $chat_stmt = $supabase->prepare("
            SELECT
                id,
                sender_id,
                receiver_id,
                item_id,
                message,
                created_at
            FROM public.messages
            WHERE item_id = :item_id
            AND (
                (sender_id = :current_sender AND receiver_id = :other_receiver)
                OR
                (sender_id = :other_sender AND receiver_id = :current_receiver)
            )
            ORDER BY created_at ASC, id ASC
        ");

        $chat_stmt->execute([
            ":item_id" => $selected_item,
            ":current_sender" => $current_user_id,
            ":other_receiver" => $selected_user,
            ":other_sender" => $selected_user,
            ":current_receiver" => $current_user_id
        ]);

        $chat_messages = $chat_stmt->fetchAll(PDO::FETCH_ASSOC);

        // Mark incoming messages as read.
        $read_stmt = $supabase->prepare("
            UPDATE public.messages
            SET is_read = TRUE
            WHERE sender_id = :sender
            AND receiver_id = :receiver
            AND item_id = :item
            AND is_read = FALSE
        ");

        $read_stmt->execute([
            ":sender" => $selected_user,
            ":receiver" => $current_user_id,
            ":item" => $selected_item
        ]);

    } catch (Throwable $e) {

        $messages_error = true;
        error_log("RTU Selected Chat Error: " . $e->getMessage());
    }
}

/* =========================================================
   UNREAD COUNT
========================================================= */

$total_unread = 0;

try {

    $unread_stmt = $supabase->prepare("
        SELECT COUNT(*)
        FROM public.messages
        WHERE receiver_id = :user_id
        AND is_read = FALSE
    ");

    $unread_stmt->execute([":user_id" => $current_user_id]);
    $total_unread = (int)$unread_stmt->fetchColumn();

} catch (Throwable $e) {

    error_log("RTU Unread Count Error: " . $e->getMessage());
}

/* =========================================================
   NOTIFICATION COUNT
========================================================= */

$notification_unread = 0;

try {

    $notification_stmt = $supabase->prepare("
        SELECT COUNT(*)
        FROM public.notifications
        WHERE user_id = :user_id
        AND is_read = FALSE
        AND type = 'ai_match'
    ");

    $notification_stmt->execute([":user_id" => $current_user_id]);
    $notification_unread = (int)$notification_stmt->fetchColumn();

} catch (Throwable $e) {

    error_log("RTU Notification Count Error: " . $e->getMessage());
}

?>
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<title>Messages - RTU Lost and Found</title>

<style>
* {
    box-sizing: border-box;
}

body {
    margin: 0;
    font-family: Arial, Helvetica, sans-serif;
    background: #f1f5f9;
    color: #172033;
}

/* NAVBAR */

.navbar {
    width: 100%;
    min-height: 70px;
    background: linear-gradient(135deg, #0f2f5f, #164a8a);
    color: white;
    display: flex;
    align-items: center;
    justify-content: space-between;
    padding: 10px 28px;
    border-bottom: 4px solid #d4af37;
    box-shadow: 0 4px 15px rgba(15,47,95,.20);
    position: relative;
    z-index: 1000;
}

.brand {
    display: flex;
    align-items: center;
    gap: 10px;
    text-decoration: none;
    color: white;
}

.brand-title {
    font-size: 21px;
    font-weight: bold;
    white-space: nowrap;
}

.brand-logo {
    width: 46px;
    height: 46px;
    object-fit: contain;
}

.profile-container {
    position: relative;
}

.profile-button {
    display: flex;
    align-items: center;
    gap: 9px;
    background: transparent;
    border: none;
    color: white;
    cursor: pointer;
    padding: 5px 7px;
    border-radius: 30px;
}

.profile-button:hover {
    background: rgba(255,255,255,.12);
}

.profile-name {
    font-size: 14px;
    font-weight: 600;
}

.profile-circle {
    width: 40px;
    height: 40px;
    border-radius: 50%;
    background: #d4af37;
    color: #0f2f5f;
    display: flex;
    align-items: center;
    justify-content: center;
    font-weight: bold;
    border: 2px solid white;
}

.profile-dropdown {
    position: absolute;
    top: calc(100% + 12px);
    right: 0;
    width: 300px;
    background: white;
    border-radius: 14px;
    box-shadow: 0 10px 35px rgba(0,0,0,.2);
    border: 1px solid #e2e8f0;
    overflow: hidden;
    display: none;
}

.profile-dropdown.show {
    display: block;
}

.profile-header {
    padding: 18px;
    border-bottom: 1px solid #e5e7eb;
}

.profile-header strong {
    display: block;
    color: #172554;
    margin-bottom: 5px;
}

.profile-header span {
    color: #64748b;
    font-size: 12px;
}

.dropdown-links {
    padding: 8px;
}

.dropdown-link {
    display: flex;
    align-items: center;
    justify-content: space-between;
    padding: 12px;
    color: #334155;
    text-decoration: none;
    border-radius: 8px;
    font-size: 14px;
    font-weight: 600;
}

.dropdown-link:hover {
    background: #eff6ff;
    color: #164a8a;
}

.dropdown-badge {
    background: #dc2626;
    color: white;
    border-radius: 20px;
    padding: 3px 8px;
    font-size: 11px;
}

.signout {
    color: #b91c1c;
}

/* PAGE */

.page {
    width: 100%;
    max-width: 1280px;
    margin: 30px auto;
    padding: 0 20px;
}

.page-title {
    margin-bottom: 20px;
}

.page-title h1 {
    margin: 0 0 6px;
    font-size: 29px;
    color: #0b3d91;
}

.page-title p {
    margin: 0;
    color: #64748b;
    font-size: 14px;
}

/* MESSAGING LAYOUT */

.messaging-container {
    width: 100%;
    height: 650px;
    background: white;
    border-radius: 14px;
    overflow: hidden;
    display: grid;
    grid-template-columns: 340px minmax(0,1fr);
    border: 1px solid #dbe3ef;
    box-shadow: 0 6px 24px rgba(15,23,42,.10);
}

.conversations {
    min-width: 0;
    background: white;
    border-right: 1px solid #dbe3ef;
    overflow-y: auto;
}

.conversations-header {
    padding: 18px 20px;
    background: linear-gradient(135deg,#f8fafc,#eef4fb);
    border-bottom: 3px solid #d4af37;
    position: sticky;
    top: 0;
    z-index: 5;
}

.conversations-header h2 {
    margin: 0;
    color: #0b3d91;
    font-size: 19px;
}

/* USER ID SEARCH */

.user-search-form {
    display: flex;
    gap: 7px;
    margin-top: 13px;
}

.user-search-form input {
    width: 100%;
    min-width: 0;
    padding: 10px;
    border: 1px solid #cbd5e1;
    border-radius: 7px;
    outline: none;
    font-size: 13px;
}

.user-search-form input:focus {
    border-color: #0b3d91;
}

.user-search-form button {
    padding: 0 13px;
    border: none;
    border-radius: 7px;
    background: #0b3d91;
    color: white;
    font-weight: bold;
    cursor: pointer;
}

.user-search-form button:hover {
    background: #164a8a;
}

.search-notice {
    margin-top: 10px;
    padding: 9px;
    border-radius: 6px;
    background: #fff7ed;
    color: #9a3412;
    font-size: 12px;
}

/* CONVERSATION ITEMS */

.conversation {
    display: block;
    color: inherit;
    text-decoration: none;
    padding: 15px 18px;
    border-bottom: 1px solid #edf1f5;
}

.conversation:hover {
    background: #f8fafc;
    border-left: 4px solid #d4af37;
    padding-left: 14px;
}

.conversation.active {
    background: #eef5ff;
    border-left: 4px solid #0b3d91;
    padding-left: 14px;
}

.conversation-top {
    display: flex;
    align-items: center;
    justify-content: space-between;
    gap: 10px;
}

.conversation-name {
    font-weight: 700;
    font-size: 14px;
}

.conversation-time {
    font-size: 10px;
    color: #94a3b8;
    white-space: nowrap;
}

.conversation-item {
    margin-top: 5px;
    color: #0b3d91;
    font-size: 12px;
    font-weight: 600;
}

.conversation-preview {
    margin-top: 6px;
    color: #64748b;
    font-size: 13px;
    white-space: nowrap;
    overflow: hidden;
    text-overflow: ellipsis;
}

.no-conversations {
    padding: 45px 20px;
    text-align: center;
    color: #64748b;
    font-size: 14px;
}

/* CHAT */

.chat {
    min-width: 0;
    min-height: 0;
    display: flex;
    flex-direction: column;
    background: white;
}

.chat-header {
    flex-shrink: 0;
    min-height: 76px;
    padding: 14px 22px;
    border-bottom: 1px solid #dbe3ef;
    display: flex;
    align-items: center;
    justify-content: space-between;
    gap: 15px;
}

.chat-person {
    display: flex;
    align-items: center;
    gap: 12px;
}

.avatar {
    width: 44px;
    height: 44px;
    border-radius: 50%;
    background: linear-gradient(135deg,#0b3d91,#1769d1);
    border: 2px solid #d4af37;
    color: white;
    display: flex;
    align-items: center;
    justify-content: center;
    font-size: 17px;
    font-weight: 800;
}

.chat-person h3 {
    margin: 0;
    font-size: 16px;
}

.chat-person p {
    margin: 3px 0 0;
    color: #64748b;
    font-size: 12px;
}

.item-link {
    color: #0b3d91;
    background: #f0f6ff;
    border: 1px solid #c9dcf7;
    text-decoration: none;
    font-size: 12px;
    font-weight: 700;
    padding: 8px 11px;
    border-radius: 8px;
}

.messages-area {
    flex: 1;
    min-height: 0;
    overflow-y: auto;
    padding: 25px;
    background: linear-gradient(180deg,#f8fafc,#f1f5f9);
}

.message-row {
    display: flex;
    width: 100%;
    margin-bottom: 18px;
}

.message-row.mine {
    justify-content: flex-end;
}

.message-row.theirs {
    justify-content: flex-start;
}

.message-bubble {
    max-width: 65%;
    padding: 11px 14px;
    border-radius: 16px;
    font-size: 14px;
    line-height: 1.5;
    overflow-wrap: anywhere;
}

.mine .message-bubble {
    background: linear-gradient(135deg,#0b3d91,#1769d1);
    color: white;
    border-bottom-right-radius: 5px;
}

.theirs .message-bubble {
    background: white;
    color: #172033;
    border: 1px solid #dbe3ef;
    border-bottom-left-radius: 5px;
}

.message-time {
    margin-top: 4px;
    color: #94a3b8;
    font-size: 10px;
}

.mine .message-time {
    text-align: right;
}

/* MESSAGE INPUT */

.message-form {
    flex-shrink: 0;
    border-top: 1px solid #dbe3ef;
    padding: 14px 18px;
    background: white;
    display: flex;
    align-items: flex-end;
    gap: 10px;
}

.message-form textarea {
    flex: 1;
    resize: none;
    border: 1px solid #cbd5e1;
    border-radius: 10px;
    padding: 11px 13px;
    font-family: Arial, sans-serif;
    font-size: 14px;
    min-height: 44px;
    max-height: 120px;
    outline: none;
}

.message-form textarea:focus {
    border-color: #0b3d91;
}

.send-button {
    min-height: 44px;
    border: none;
    background: linear-gradient(135deg,#0b3d91,#1769d1);
    color: white;
    border-radius: 10px;
    padding: 0 20px;
    font-weight: 700;
    cursor: pointer;
}

.send-button:hover {
    background: #164a8a;
}

.no-chat {
    flex: 1;
    display: flex;
    align-items: center;
    justify-content: center;
    text-align: center;
    padding: 40px;
    color: #64748b;
}

.no-chat h2 {
    color: #0b3d91;
    font-size: 20px;
}

/* STATUS */

.status-notice {
    padding: 12px 16px;
    border-radius: 8px;
    margin-bottom: 15px;
    font-size: 13px;
    font-weight: 600;
}

.status-notice.success {
    background: #ecfdf5;
    color: #047857;
}

.status-notice.error {
    background: #fef2f2;
    color: #b91c1c;
}

/* RESPONSIVE */

@media(max-width:900px) {
    .messaging-container {
        grid-template-columns: 290px minmax(0,1fr);
    }
}

@media(max-width:700px) {
    .navbar {
        padding: 10px 15px;
    }

    .brand-title {
        font-size: 18px;
    }

    .brand-logo {
        width: 42px;
        height: 42px;
    }

    .profile-name {
        display: none;
    }

    .page {
        margin: 20px auto;
        padding: 0 10px;
    }

    .messaging-container {
        grid-template-columns: 1fr;
        height: auto;
    }

    .conversations {
        max-height: 300px;
        border-right: none;
        border-bottom: 1px solid #dbe3ef;
    }

    .chat {
        min-height: 550px;
    }

    .message-bubble {
        max-width: 80%;
    }
}
</style>
</head>

<body>

<nav class="navbar">

    <a href="dashboard.php" class="brand">
        <span class="brand-title">RTU Lost and Found</span>
        <img src="uploads/rtulogo.png" alt="RTU Logo" class="brand-logo">
    </a>

    <div class="profile-container">

        <button type="button" class="profile-button" id="profileButton">
            <span class="profile-name"><?php echo h($current_user["name"]); ?></span>
            <span class="profile-circle"><?php echo h($profile_initial); ?></span>
        </button>

        <div class="profile-dropdown" id="profileDropdown">

            <div class="profile-header">
                <strong><?php echo h($current_user["name"]); ?></strong>
                <span><?php echo h($current_user["email"]); ?></span>
            </div>

            <div class="dropdown-links">

                <a href="messages.php" class="dropdown-link">
                    Messages
                    <?php if ($total_unread > 0): ?>
                        <span class="dropdown-badge"><?php echo $total_unread; ?></span>
                    <?php endif; ?>
                </a>

                <a href="notifications.php" class="dropdown-link">
                    Notifications
                    <?php if ($notification_unread > 0): ?>
                        <span class="dropdown-badge"><?php echo $notification_unread; ?></span>
                    <?php endif; ?>
                </a>

                <a href="logout.php" class="dropdown-link signout">Sign Out</a>

            </div>
        </div>
    </div>
</nav>

<div class="page">

    <div class="page-title">
        <h1>Messages</h1>
        <p>Contact other RTU users regarding lost and found items.</p>
    </div>

    <?php if (isset($_SESSION["message_status"])): ?>

        <?php
        $status = $_SESSION["message_status"];
        unset($_SESSION["message_status"]);
        ?>

        <div class="status-notice <?php echo $status === "success" ? "success" : "error"; ?>">
            <?php
            echo $status === "success"
                ? "Message sent successfully."
                : "Unable to send your message.";
            ?>
        </div>

    <?php endif; ?>

    <div class="messaging-container">

        <div class="conversations">

            <div class="conversations-header">

                <h2>Conversations</h2>

                <form method="GET" action="messages.php" class="user-search-form">

                    <input
                        type="number"
                        name="search_user_id"
                        placeholder="Enter User ID..."
                        min="1"
                        required
                    >

                    <button type="submit">Search</button>

                </form>

                <?php if ($search_notice !== ""): ?>
                    <div class="search-notice">
                        <?php echo h($search_notice); ?>
                    </div>
                <?php endif; ?>

            </div>

            <?php if ($conversations_error): ?>

                <div class="no-conversations">
                    Unable to load conversations. Please check the PHP error log.
                </div>

            <?php elseif (empty($conversations)): ?>

                <div class="no-conversations">
                    No conversations yet.
                </div>

            <?php else: ?>

                <?php foreach ($conversations as $conversation): ?>

                    <?php
                    $active =
                        $selected_user === (int)$conversation["other_user_id"] &&
                        $selected_item === (int)$conversation["item_id"];
                    ?>

                    <a
                        class="conversation <?php echo $active ? "active" : ""; ?>"
                        href="messages.php?user=<?php echo (int)$conversation["other_user_id"]; ?>&item=<?php echo (int)$conversation["item_id"]; ?>"
                    >

                        <div class="conversation-top">

                            <div class="conversation-name">
                                <?php echo h($conversation["other_user_name"]); ?>
                            </div>

                            <div class="conversation-time">
                                <?php
                                echo !empty($conversation["latest_time"])
                                    ? date("M d, g:i A", strtotime($conversation["latest_time"]))
                                    : "";
                                ?>
                            </div>

                        </div>

                        <div class="conversation-item">
                            <?php echo h($conversation["item_name"]); ?>
                        </div>

                        <div class="conversation-preview">
                            <?php echo h($conversation["latest_message"]); ?>
                        </div>

                    </a>

                <?php endforeach; ?>

            <?php endif; ?>

        </div>

        <?php if ($selected_user > 0 && $selected_item > 0): ?>

            <div class="chat">

                <div class="chat-header">

                    <div class="chat-person">

                        <div class="avatar">
                            <?php
                            echo $selected_person
                                ? h(strtoupper(substr($selected_person["name"], 0, 1)))
                                : "?";
                            ?>
                        </div>

                        <div>

                            <h3>
                                <?php
                                echo $selected_person
                                    ? h($selected_person["name"])
                                    : "Conversation";
                                ?>
                            </h3>

                            <p>
                                <?php
                                echo $selected_person
                                    ? h($selected_person["student_id"] ?? "RTU User")
                                    : "Item ID: " . $selected_item;
                                ?>
                            </p>

                        </div>

                    </div>

                    <?php if ($selected_item_data): ?>
                        <a
                            class="item-link"
                            href="item.php?id=<?php echo (int)$selected_item; ?>"
                        >
                            View Item
                        </a>
                    <?php endif; ?>

                </div>

                <div class="messages-area" id="messagesArea">

                    <?php if ($messages_error): ?>

                        <div class="no-chat">
                            Unable to load messages.
                        </div>

                    <?php elseif (empty($chat_messages)): ?>

                        <div class="no-chat">
                            <div>
                                <h2>Start a conversation</h2>
                                <p>Send a message about this item.</p>
                            </div>
                        </div>

                    <?php else: ?>

                        <?php foreach ($chat_messages as $msg): ?>

                            <?php
                            $mine = (int)$msg["sender_id"] === $current_user_id;
                            ?>

                            <div class="message-row <?php echo $mine ? "mine" : "theirs"; ?>">

                                <div>

                                    <div class="message-bubble">
                                        <?php echo nl2br(h($msg["message"])); ?>
                                    </div>

                                    <div class="message-time">
                                        <?php
                                        echo date(
                                            "M d, g:i A",
                                            strtotime($msg["created_at"])
                                        );
                                        ?>
                                    </div>

                                </div>

                            </div>

                        <?php endforeach; ?>

                    <?php endif; ?>

                </div>

                <form method="POST" class="message-form" id="messageForm">

                    <input type="hidden" name="send_message" value="1">

                    <input
                        type="hidden"
                        name="receiver_id"
                        value="<?php echo $selected_user; ?>"
                    >

                    <input
                        type="hidden"
                        name="item_id"
                        value="<?php echo $selected_item; ?>"
                    >

                    <textarea
                        name="message"
                        id="messageInput"
                        placeholder="Type a message..."
                        required
                    ></textarea>

                    <button type="submit" class="send-button">
                        Send
                    </button>

                </form>

            </div>

        <?php else: ?>

            <div class="chat">

                <div class="no-chat">
                    <div>
                        <h2>Select a conversation</h2>
                        <p>Choose a conversation from the left to view messages.</p>
                    </div>
                </div>

            </div>

        <?php endif; ?>

    </div>

</div>

<script>
const profileButton = document.getElementById("profileButton");
const profileDropdown = document.getElementById("profileDropdown");

profileButton.addEventListener("click", function(event) {
    event.stopPropagation();
    profileDropdown.classList.toggle("show");
});

document.addEventListener("click", function(event) {
    if (
        !profileDropdown.contains(event.target) &&
        !profileButton.contains(event.target)
    ) {
        profileDropdown.classList.remove("show");
    }
});

const messagesArea = document.getElementById("messagesArea");

if (messagesArea) {
    messagesArea.scrollTop = messagesArea.scrollHeight;
}

const messageInput = document.getElementById("messageInput");
const messageForm = document.getElementById("messageForm");

if (messageInput && messageForm) {

    messageInput.addEventListener("input", function() {
        this.style.height = "44px";
        this.style.height = Math.min(this.scrollHeight, 120) + "px";
    });

    messageInput.addEventListener("keydown", function(event) {

        if (event.key === "Enter" && !event.shiftKey) {
            event.preventDefault();
            messageForm.requestSubmit();
        }

    });
}
</script>

</body>
</html>
