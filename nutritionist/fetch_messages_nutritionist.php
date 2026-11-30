<?php
session_start();
require_once '../config.php';

if (!isset($_SESSION['user_id'])) {
    exit('Unauthorized access');
}

$nutri_id = (int)$_SESSION['user_id'];
$user_id = (int)($_POST['user_id'] ?? 0);

if (!$user_id || !$nutri_id) {
    exit('Missing IDs');
}

// Idinagdag ang id ASC kasama ng created_at ASC para hindi magkabaligtad ang sunod-sunod
$query = "SELECT sender_id, receiver_id, message, sender_type, created_at, id 
          FROM messages 
          WHERE (sender_id = ? AND receiver_id = ?) 
             OR (sender_id = ? AND receiver_id = ?) 
          ORDER BY created_at ASC, id ASC";

$stmt = $conn->prepare($query);
$stmt->execute([$nutri_id, $user_id, $user_id, $nutri_id]);

while ($row = $stmt->fetch(PDO::FETCH_ASSOC)) {
    $rawMessage = $row['message'] ?? '';
    $senderType = strtolower(trim((string)($row['sender_type'] ?? '')));

    $is_kabi = (
        in_array($senderType, ['ai', 'kabi', 'bot', 'assistant'], true) ||
        stripos($rawMessage, '[Kabi]:') !== false ||
        stripos($rawMessage, 'Kabi:') !== false
    );

    if ($is_kabi) {
        $is_nutritionist = false;
    } elseif ($senderType === 'nutritionist') {
        $is_nutritionist = true;
    } elseif ($senderType === 'user' || $senderType === 'client') {
        $is_nutritionist = false;
    } else {
        $is_nutritionist = ((int)$row['sender_id'] === $nutri_id);
    }

    $formatted_time = date('g:i A', strtotime($row['created_at']));
    $decodedMessage = htmlspecialchars_decode($rawMessage, ENT_QUOTES);

    if ($is_kabi) {
        echo '<div class="msg-wrapper kabi-row" style="display: flex; width: 100%; justify-content: flex-end; margin-bottom: 8px;">';
        echo '  <div class="message kabi-bubble" style="background: #e6f7f1 !important; color: #0f3a2e !important; border: 1px solid #99e2cb !important; padding: 12px 16px; border-radius: 18px; border-bottom-right-radius: 4px; max-width: 70%; word-break: break-word;">';
        echo '    <div class="kabi-badge" style="display: inline-block; font-size: 10px; font-weight: 800; text-transform: uppercase; letter-spacing: 0.05em; color: #0f766e; margin-bottom: 4px;">AI Assistant · Kabi</div>';
        echo '    <div style="font-size: 14px; line-height: 1.5;">' . $decodedMessage . '</div>';
        echo '    <div class="msg-meta" style="font-size: 10px; opacity: 0.8; margin-top: 4px; text-align: right; color: #4d6b62;">' . $formatted_time . '</div>';
        echo '  </div>';
        echo '</div>';
    } elseif ($is_nutritionist) {
        echo '<div class="msg-wrapper nutritionist-row" style="display: flex; width: 100%; justify-content: flex-end; margin-bottom: 8px;">';
        echo '  <div class="message nutritionist-bubble" style="background: #0d9488 !important; color: #ffffff !important; padding: 12px 16px; border-radius: 18px; border-bottom-right-radius: 4px; max-width: 70%; word-break: break-word;">';
        echo '    <div style="font-size: 14px; line-height: 1.5;">' . $decodedMessage . '</div>';
        echo '    <div class="msg-meta" style="font-size: 10px; opacity: 0.8; margin-top: 4px; text-align: right; color: rgba(255,255,255,0.8);">' . $formatted_time . '</div>';
        echo '  </div>';
        echo '</div>';
    } else {
        echo '<div class="msg-wrapper user-row" style="display: flex; width: 100%; justify-content: flex-start; margin-bottom: 8px;">';
        echo '  <div class="message user-bubble" style="background: #e9e9eb !important; color: #112d25 !important; padding: 12px 16px; border-radius: 18px; border-bottom-left-radius: 4px; max-width: 70%; word-break: break-word; border: 1px solid #dbece5;">';
        echo '    <div style="font-size: 14px; line-height: 1.5;">' . $decodedMessage . '</div>';
        echo '    <div class="msg-meta" style="font-size: 10px; margin-top: 4px; text-align: right; color: #5c736c;">' . $formatted_time . '</div>';
        echo '  </div>';
        echo '</div>';
    }
}
?>