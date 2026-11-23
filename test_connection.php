
<?php
require_once __DIR__ . "/config/supabase.php";

try {
    $stmt = $supabase->query("
        SELECT
            current_database() AS database_name,
            current_user AS connected_user,
            current_setting('search_path') AS search_path,
            (SELECT COUNT(*) FROM public.messages) AS total_messages
    ");

    $result = $stmt->fetch(PDO::FETCH_ASSOC);

    echo "<pre>";
    print_r($result);
    echo "</pre>";

} catch (Throwable $e) {
    echo "Connection test failed: " . htmlspecialchars($e->getMessage());
}
