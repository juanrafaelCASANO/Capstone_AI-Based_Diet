<?php
session_start();
require_once '../config.php';

header('Content-Type: text/html; charset=utf-8');

if (!isset($_SESSION['user_id'])) {
    http_response_code(401);
    exit('Unauthorized access');
}

$nonce = $csp_nonce ?? (defined('CSP_NONCE') ? CSP_NONCE : base64_encode(random_bytes(16)));
$user_id = (int)$_SESSION['user_id'];
$nutri_id = (int)($_POST['nutritionist_id'] ?? ($_POST['user_id'] ?? 0));

if ($user_id <= 0 || $nutri_id <= 0) {
    exit();
}

try {
    // Idinagdag ang id ASC kasama ng created_at ASC para hindi magkabaligtad ang sunod-sunod
    $query = "SELECT sender_id, receiver_id, message, sender_type, created_at, id
              FROM messages
              WHERE (sender_id = ? AND receiver_id = ?)
                 OR (sender_id = ? AND receiver_id = ?)
              ORDER BY created_at ASC, id ASC";

    $stmt = $conn->prepare($query);
    $stmt->execute([$user_id, $nutri_id, $nutri_id, $user_id]);
    $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
} catch (PDOException $e) {
    error_log("fetch_messages.php error: " . $e->getMessage());
    http_response_code(500);
    exit('Unable to load messages.');
}

if (empty($rows)) {
    exit();
}
?>
<style nonce="<?= htmlspecialchars($nonce, ENT_QUOTES, 'UTF-8') ?>">
.chat-msg-row {
  display: flex;
  width: 100%;
  margin-bottom: 8px;
}

.chat-msg-row--right {
  justify-content: flex-end;
}

.chat-msg-row--left {
  justify-content: flex-start;
}

.chat-bubble {
  padding: 12px 16px;
  border-radius: 18px;
  max-width: 70%;
  word-break: break-word;
}

.chat-bubble--user {
  background: #0d9488;
  color: #ffffff;
  border-bottom-right-radius: 4px;
}

.chat-bubble--kabi {
  background: #e6f7f1;
  color: #0f3a2e;
  border-bottom-left-radius: 4px;
  border: 1px solid #99e2cb;
}

.chat-bubble--nutri {
  background: #ffffff;
  color: #112d25;
  border-bottom-left-radius: 4px;
  border: 1px solid #dbece5;
}

.chat-kabi-label {
  font-size: 10px;
  font-weight: 800;
  text-transform: uppercase;
  letter-spacing: 0.05em;
  color: #0f766e;
  margin-bottom: 4px;
}

.chat-bubble-text {
  font-size: 14px;
  line-height: 1.5;
}

.chat-bubble-time {
  font-size: 10px;
  margin-top: 4px;
  text-align: right;
}

.chat-bubble--user .chat-bubble-time {
  opacity: 0.8;
}

.chat-bubble--kabi .chat-bubble-time {
  color: #4d6b62;
}

.chat-bubble--nutri .chat-bubble-time {
  color: #5c736c;
}
</style>
<?php
foreach ($rows as $row) {
    $raw_message = htmlspecialchars_decode((string)($row['message'] ?? ''), ENT_QUOTES);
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

    $formatted_time = date('g:i A', strtotime((string)$row['created_at']));

    if ($is_user) {
        $raw_message = preg_replace('/<a\s+href="nutritionist_edit_plan\.php[^>]*>.*?<\/a>/i', '', $raw_message);
    }

    // I-escape ang plain text bago i-convert ang newlines sa <br> para safe laban sa XSS
    $message_content = nl2br(htmlspecialchars($raw_message, ENT_QUOTES, 'UTF-8'));

    if ($is_user) {
        echo '<div class="chat-msg-row chat-msg-row--right">';
        echo '  <div class="chat-bubble chat-bubble--user">';
        echo '    <div class="chat-bubble-text">' . $message_content . '</div>';
        echo '    <div class="chat-bubble-time">' . htmlspecialchars($formatted_time, ENT_QUOTES, 'UTF-8') . '</div>';
        echo '  </div>';
        echo '</div>';
    } elseif ($is_kabi) {
        echo '<div class="chat-msg-row chat-msg-row--left">';
        echo '  <div class="chat-bubble chat-bubble--kabi">';
        echo '    <div class="chat-kabi-label">AI ASSISTANT · KABI</div>';
        echo '    <div class="chat-bubble-text">' . $message_content . '</div>';
        echo '    <div class="chat-bubble-time">' . htmlspecialchars($formatted_time, ENT_QUOTES, 'UTF-8') . '</div>';
        echo '  </div>';
        echo '</div>';
    } else {
        echo '<div class="chat-msg-row chat-msg-row--left">';
        echo '  <div class="chat-bubble chat-bubble--nutri">';
        echo '    <div class="chat-bubble-text">' . $message_content . '</div>';
        echo '    <div class="chat-bubble-time">' . htmlspecialchars($formatted_time, ENT_QUOTES, 'UTF-8') . '</div>';
        echo '  </div>';
        echo '</div>';
    }
}
?>