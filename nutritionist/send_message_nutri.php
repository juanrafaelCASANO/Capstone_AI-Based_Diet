<?php
session_start();
require_once '../config.php';

header('Content-Type: text/plain; charset=utf-8');

ini_set('display_errors', 0);
error_reporting(E_ALL);

if ($_SERVER['REQUEST_METHOD'] !== 'POST' || !isset($_SESSION['user_id']) || ($_SESSION['role'] ?? '') !== 'nutritionist') {
    http_response_code(403);
    echo "Invalid Request";
    exit;
}

$sender_id = (int)$_SESSION['user_id'];
$receiver_id = (int)($_POST['receiver_id'] ?? 0);
$message = trim((string)($_POST['message'] ?? ''));

if ($message === '' || $sender_id <= 0 || $receiver_id <= 0) {
    http_response_code(400);
    echo "Invalid Request";
    exit;
}

if (mb_strlen($message) > 2000) {
    http_response_code(400);
    echo "Message is too long.";
    exit;
}

try {
    $stmt = $conn->prepare("
        INSERT INTO messages (sender_id, receiver_id, message, sender_type, status, created_at)
        VALUES (?, ?, ?, 'nutritionist', 0, CURRENT_TIMESTAMP)
    ");

    if ($stmt->execute([$sender_id, $receiver_id, $message])) {
        echo "success";
        exit;
    }

    http_response_code(500);
    echo "Failed to send message.";
    exit;
} catch (PDOException $e) {
    error_log("send_message_nutri error: " . $e->getMessage());
    http_response_code(500);
    echo "Database Error";
    exit;
}
