
<?php
require_once 'db.php';

try {
    $stmt = $pdo->query("SELECT DATABASE()");
    $database = $stmt->fetchColumn();

    echo "Database connection successful!";
    echo "<br>Connected database: " . $database;

} catch (PDOException $e) {
    echo "Database test failed: " . $e->getMessage();
}
?>
