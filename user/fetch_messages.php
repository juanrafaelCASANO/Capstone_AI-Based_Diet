<?php
session_start();
require_once '../config.php';

if (!isset($_SESSION['user_id'])) {
    exit('Unauthorized access');
}

$user_id = intval($_SESSION['user_id']);
$nutri_id = intval($_POST['nutritionist_id'] ?? ($_POST['user_id'] ?? 0));

if (!$user_id || !$nutri_id) {
    exit();
}

// Idinagdag ang id ASC kasama ng created_at ASC para hindi magkabaligtad ang sunod-sunod
$query = "SELECT sender_id, receiver_id, message, sender_type, created_at, id 
          FROM messages 
          WHERE (sender_id = ? AND receiver_id = ?) 
             OR (sender_id = ? AND receiver_id = ?) 
          ORDER BY created_at ASC, id ASC";

$stmt = $conn->prepare($query);
$stmt->execute([$user_id, $nutri_id, $nutri_id, $user_id]);

while ($row = $stmt->fetch(PDO::FETCH_ASSOC)) {
    $raw_message = htmlspecialchars_decode($row['message'] ?? '', ENT_QUOTES);
    $senderType = strtolower(trim((string)($row['sender_type'] ?? '')));

    $is_kabi = (
        in_array($senderType, ['ai', 'kabi', 'bot', 'assistant'], true) ||
        stripos($raw_message, '[Kabi]:') !== false ||
        stripos($raw_message, 'Kabi:') !== false ||
        stripos($raw_message, 'AI Assistant') !== false
    );

    if ($is_kabi) {
        $is_user = false;
    } elseif ($senderType === 'user' || $senderType === 'client') {
        $is_user = true;
    } elseif ($senderType === 'nutritionist') {
        $is_user = false;
    } else {
        $is_user = ((int)$row['sender_id'] === $user_id);
    }

    $formatted_time = date('g:i A', strtotime($row['created_at']));

    if ($is_user) {
        $raw_message = preg_replace('/<a\s+href="nutritionist_edit_plan\.php[^>]*>.*?<\/a>/i', '', $raw_message);
    }
    $message_content = nl2br($raw_message);

    if ($is_user) {
        // KANAN: Sariling mensahe ng User (Teal)
        echo '<div style="display: flex; width: 100%; justify-content: flex-end; margin-bottom: 8px;">';
        echo '  <div style="background: #0d9488; color: #ffffff; padding: 12px 16px; border-radius: 18px; border-bottom-right-radius: 4px; max-width: 70%; word-break: break-word;">';
        echo '    <div style="font-size: 14px; line-height: 1.5;">' . $message_content . '</div>';
        echo '    <div style="font-size: 10px; opacity: 0.8; margin-top: 4px; text-align: right;">' . $formatted_time . '</div>';
        echo '  </div>';
        echo '</div>';
    } elseif ($is_kabi) {
        // KALIWA: Mensahe ni AI Assistant · Kabi
        echo '<div style="display: flex; width: 100%; justify-content: flex-start; margin-bottom: 8px;">';
        echo '  <div style="background: #e6f7f1; color: #0f3a2e; padding: 12px 16px; border-radius: 18px; border-bottom-left-radius: 4px; max-width: 70%; word-break: break-word; border: 1px solid #99e2cb;">';
        echo '    <div style="font-size: 10px; font-weight: 800; text-transform: uppercase; letter-spacing: 0.05em; color: #0f766e; margin-bottom: 4px;">AI ASSISTANT · KABI</div>';
        echo '    <div style="font-size: 14px; line-height: 1.5;">' . $message_content . '</div>';
        echo '    <div style="font-size: 10px; color: #4d6b62; margin-top: 4px; text-align: right;">' . $formatted_time . '</div>';
        echo '  </div>';
        echo '</div>';
    } else {
        // KALIWA: Mensahe ng Nutritionist (White)
        echo '<div style="display: flex; width: 100%; justify-content: flex-start; margin-bottom: 8px;">';
        echo '  <div style="background: #ffffff; color: #112d25; padding: 12px 16px; border-radius: 18px; border-bottom-left-radius: 4px; max-width: 70%; word-break: break-word; border: 1px solid #dbece5;">';
        echo '    <div style="font-size: 14px; line-height: 1.5;">' . $message_content . '</div>';
        echo '    <div style="font-size: 10px; color: #5c736c; margin-top: 4px; text-align: right;">' . $formatted_time . '</div>';
        echo '  </div>';
        echo '</div>';
    }
}
?>