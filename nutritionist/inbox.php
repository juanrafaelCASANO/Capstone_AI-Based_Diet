<?php
session_start();
require_once '../config.php';

if (!isset($_SESSION['user_id']) || ($_SESSION['role'] ?? '') !== 'nutritionist') {
    header("Location: ../auth/login.php");
    exit;
}

$nonce = $csp_nonce ?? (defined('CSP_NONCE') ? CSP_NONCE : base64_encode(random_bytes(16)));
$nutri_id = $_SESSION['user_id'];

$stmt = $conn->prepare("SELECT fullname FROM nutritionist WHERE id = ?");
$stmt->execute([$nutri_id]);
$nutri = $stmt->fetch(PDO::FETCH_ASSOC);

if (!$nutri) {
    session_destroy();
    header("Location: ../auth/login.php?error=user_not_found");
    exit;
}

// Fetch sidebar badge counts
$unread_count = 0;
$pending_appointments_count = 0;
try {
    $count_stmt = $conn->prepare("SELECT COUNT(*) as total FROM messages WHERE receiver_id = ? AND status = 0");
    $count_stmt->execute([$nutri_id]);
    if ($row = $count_stmt->fetch(PDO::FETCH_ASSOC)) {
        $unread_count = (int)$row['total'];
    }

    $app_count_stmt = $conn->prepare("SELECT COUNT(*) as total FROM appointments WHERE nutritionist_id = ? AND status = 'pending'");
    $app_count_stmt->execute([$nutri_id]);
    if ($app_row = $app_count_stmt->fetch(PDO::FETCH_ASSOC)) {
        $pending_appointments_count = (int)$app_row['total'];
    }
} catch (Exception $e) {
}

$inbox_sql = "
    WITH conversations AS (
        SELECT 
            CASE 
                WHEN sender_id = :nutri_id THEN receiver_id 
                ELSE sender_id 
            END AS client_id,
            message,
            created_at,
            sender_id,
            sender_type,
            ROW_NUMBER() OVER(
                PARTITION BY CASE WHEN sender_id = :nutri_id THEN receiver_id ELSE sender_id END 
                ORDER BY created_at DESC
            ) as rn
        FROM messages
        WHERE sender_id = :nutri_id OR receiver_id = :nutri_id
    ),
    unread_counts AS (
        SELECT sender_id AS client_id, COUNT(*) as unread_count
        FROM messages
        WHERE receiver_id = :nutri_id AND status = 0
        GROUP BY sender_id
    )
    SELECT 
        u.id AS client_id,
        u.fullname AS client_name,
        c.message AS last_message,
        c.created_at AS last_message_time,
        c.sender_id AS last_sender_id,
        c.sender_type AS last_sender_type,
        COALESCE(uc.unread_count, 0) AS unread_count
    FROM conversations c
    JOIN users u ON u.id = c.client_id
    LEFT JOIN unread_counts uc ON uc.client_id = c.client_id
    WHERE c.rn = 1
    ORDER BY c.created_at DESC
";

$inbox_stmt = $conn->prepare($inbox_sql);
$inbox_stmt->execute(['nutri_id' => $nutri_id]);
$conversations = $inbox_stmt->fetchAll(PDO::FETCH_ASSOC);
?>
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<title>Inbox | Nutritionist Portal</title>
<link rel="icon" href="data:image/svg+xml,<svg xmlns=%22http://www.w3.org/2000/svg%22 viewBox=%220 0 100 100%22><text y=%22.9em%22 font-size=%2290%22>🩺</text></svg>">
<link rel="preconnect" href="https://fonts.googleapis.com">
<link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
<link href="https://fonts.googleapis.com/css2?family=Plus+Jakarta+Sans:wght@400;500;600;700;800&display=swap" rel="stylesheet">
<link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.5.0/css/all.min.css">

<style nonce="<?= htmlspecialchars($nonce, ENT_QUOTES, 'UTF-8') ?>">
:root {
  --navy: #0f3a2e;
  --navy-2: #0a2820;
  --teal: #0d9488;
  --teal-soft: #ccfbf1;
  --cream: #f4fbf7;
  --card: #ffffff;
  --text: #112d25;
  --muted: #5c736c;
  --border: #dbece5;
  --shadow: 0 10px 30px rgba(15, 58, 46, 0.08);
  --radius: 18px;
  --danger: #dc2626;
}

* {
  box-sizing: border-box;
}

body {
  margin: 0;
  font-family: 'Plus Jakarta Sans', system-ui, -apple-system, BlinkMacSystemFont, "Segoe UI", sans-serif;
  background: var(--cream);
  color: var(--text);
}

button,
a {
  font: inherit;
}

a {
  color: inherit;
  text-decoration: none;
}

.app {
  min-height: 100vh;
  display: flex;
  position: relative;
}

/* Sidebar */
.sidebar {
  width: 260px;
  flex: 0 0 260px;
  height: 100vh;
  position: sticky;
  top: 0;
  background: linear-gradient(180deg, var(--navy), var(--navy-2));
  color: #ffffff;
  padding: 24px 18px;
  display: flex;
  flex-direction: column;
  overflow: hidden;
  z-index: 20;
  transition: transform 0.25s ease;
}

.brand {
  display: flex;
  align-items: center;
  gap: 12px;
  padding: 6px 10px 28px;
  flex-shrink: 0;
}

.brand-icon {
  width: 42px;
  height: 42px;
  border-radius: 13px;
  display: grid;
  place-items: center;
  background: rgba(255, 255, 255, 0.12);
  font-size: 22px;
}

.brand strong {
  display: block;
  font-size: 17px;
  letter-spacing: -0.2px;
}

.brand span {
  display: block;
  color: #99f6e4;
  font-size: 12px;
  margin-top: 2px;
}

.nav-label {
  padding: 0 12px 8px;
  color: #80e0d0;
  text-transform: uppercase;
  font-size: 10px;
  font-weight: 800;
  letter-spacing: 0.11em;
  flex-shrink: 0;
}

.nav {
  display: grid;
  gap: 6px;
  flex-shrink: 0;
}

.nav a {
  display: flex;
  align-items: center;
  gap: 12px;
  padding: 13px 12px;
  border-radius: 12px;
  color: #e6fffa;
  font-size: 14px;
  font-weight: 600;
  transition: background 0.2s ease, transform 0.2s ease;
}

.nav a:hover {
  background: rgba(255, 255, 255, 0.09);
  transform: translateX(2px);
}

.nav a.active {
  background: rgba(255, 255, 255, 0.14);
  color: #ffffff;
}

.nav-icon {
  width: 24px;
  text-align: center;
  font-size: 16px;
}

.nav-badge {
  margin-left: auto;
  background: var(--danger);
  color: #ffffff;
  font-size: 11px;
  font-weight: 800;
  padding: 2px 8px;
  border-radius: 999px;
}

.sidebar-bottom {
  margin-top: auto;
  border-top: 1px solid rgba(255, 255, 255, 0.1);
  padding-top: 16px;
  flex-shrink: 0;
}

.sidebar-bottom a.logout {
  display: flex;
  align-items: center;
  gap: 12px;
  padding: 13px 12px;
  border-radius: 12px;
  color: #f8d7da !important;
  font-size: 14px;
  font-weight: 600;
  transition: background 0.2s ease, transform 0.2s ease;
}

.sidebar-bottom a.logout:hover {
  background: rgba(220, 53, 69, 0.2);
  transform: translateX(2px);
}

.main {
  flex: 1;
  min-width: 0;
  padding: 26px clamp(18px, 4vw, 48px) 44px;
}

.topbar {
  display: flex;
  align-items: center;
  justify-content: space-between;
  gap: 16px;
  margin-bottom: 24px;
}

.topbar-left {
  display: flex;
  align-items: center;
  gap: 12px;
}

.menu-btn {
  display: none;
  border: 1px solid var(--border);
  background: #ffffff;
  width: 44px;
  height: 44px;
  border-radius: 12px;
  cursor: pointer;
  color: var(--text);
  font-size: 18px;
}

.welcome h1 {
  font-size: clamp(24px, 3vw, 32px);
  margin: 0;
  letter-spacing: -0.6px;
}

.inbox-list {
  display: flex;
  flex-direction: column;
  gap: 12px;
  max-width: 900px;
}

.inbox-card {
  background: var(--card);
  border: 1px solid var(--border);
  border-radius: 16px;
  padding: 16px 20px;
  display: flex;
  align-items: center;
  justify-content: space-between;
  gap: 16px;
  transition: transform 0.2s ease, box-shadow 0.2s ease, border-color 0.2s ease;
  box-shadow: var(--shadow);
}

.inbox-card:hover {
  transform: translateY(-2px);
  border-color: var(--teal);
}

.client-info {
  display: flex;
  align-items: center;
  gap: 16px;
  min-width: 0;
  flex: 1;
}

.avatar {
  width: 48px;
  height: 48px;
  border-radius: 50%;
  background: var(--teal-soft);
  color: var(--teal);
  font-weight: 700;
  display: grid;
  place-items: center;
  font-size: 18px;
  flex-shrink: 0;
}

.details {
  min-width: 0;
  flex: 1;
}

.details strong {
  font-size: 16px;
  display: block;
  color: var(--text);
  overflow: hidden;
  text-overflow: ellipsis;
  white-space: nowrap;
}

.details p {
  font-size: 13px;
  color: var(--muted);
  margin: 4px 0 0;
  max-width: 520px;
  white-space: nowrap;
  overflow: hidden;
  text-overflow: ellipsis;
}

.sender-tag-you {
  color: var(--teal);
  font-weight: 600;
}

.sender-tag-ai {
  color: var(--muted);
  font-weight: 600;
}

.meta-right {
  text-align: right;
  flex-shrink: 0;
}

.badge {
  background: #e11d48;
  color: #ffffff;
  font-size: 12px;
  font-weight: 700;
  padding: 4px 10px;
  border-radius: 99px;
  min-width: 24px;
  display: inline-block;
  text-align: center;
}

.time-stamp {
  font-size: 11px;
  color: var(--muted);
  margin-bottom: 5px;
  display: block;
  text-align: right;
}

.empty-box {
  text-align: center;
  padding: 44px 24px;
  color: var(--muted);
  font-size: 14px;
  background: #ffffff;
  border-radius: 16px;
  border: 1px solid var(--border);
}

.empty-icon {
  font-size: 32px;
  margin-bottom: 12px;
  display: block;
}

/* Logout Modal */
.logout-modal-overlay {
  position: fixed;
  inset: 0;
  background: rgba(15, 58, 46, 0.5);
  backdrop-filter: blur(4px);
  display: flex;
  align-items: center;
  justify-content: center;
  z-index: 9999;
  opacity: 0;
  visibility: hidden;
  transition: opacity 0.25s ease, visibility 0.25s ease;
}

.logout-modal-overlay.active {
  opacity: 1;
  visibility: visible;
}

.logout-modal-card {
  background: #ffffff;
  width: 90%;
  max-width: 380px;
  border-radius: 20px;
  padding: 28px 24px;
  text-align: center;
  box-shadow: 0 20px 40px rgba(0, 0, 0, 0.2);
  transform: scale(0.88);
  transition: transform 0.25s ease;
}

.logout-modal-overlay.active .logout-modal-card {
  transform: scale(1);
}

.logout-modal-icon {
  width: 56px;
  height: 56px;
  background: #fef2f2;
  color: #dc2626;
  font-size: 26px;
  border-radius: 50%;
  display: grid;
  place-items: center;
  margin: 0 auto 16px;
}

.logout-modal-card h3 {
  margin: 0 0 8px;
  font-size: 20px;
  font-weight: 700;
  color: var(--text);
}

.logout-modal-card p {
  margin: 0 0 24px;
  font-size: 14px;
  color: var(--muted);
  line-height: 1.5;
}

.logout-modal-actions {
  display: flex;
  gap: 12px;
}

.btn-modal-cancel {
  flex: 1;
  height: 44px;
  background: var(--cream);
  color: var(--text);
  border: 1px solid var(--border);
  border-radius: 12px;
  font-weight: 650;
  font-size: 14px;
  cursor: pointer;
}

.btn-modal-cancel:hover {
  background: var(--teal-soft);
}

.btn-modal-logout {
  flex: 1;
  height: 44px;
  background: #dc2626;
  color: #ffffff;
  border: none;
  border-radius: 12px;
  font-weight: 650;
  font-size: 14px;
  display: inline-flex;
  align-items: center;
  justify-content: center;
}

.btn-modal-logout:hover {
  background: #b91c1c;
}

.overlay {
  display: none;
  position: fixed;
  inset: 0;
  background: rgba(10, 40, 32, 0.42);
  z-index: 15;
}

.overlay.show {
  display: block;
}

@media (max-width: 720px) {
  .app {
    display: block;
  }

  .sidebar {
    position: fixed;
    left: 0;
    top: 0;
    bottom: 0;
    transform: translateX(-105%);
    box-shadow: 20px 0 40px rgba(0, 0, 0, 0.16);
  }

  .sidebar.open {
    transform: translateX(0);
  }

  .main {
    padding: 20px 16px 36px;
  }

  .menu-btn {
    display: grid;
    place-items: center;
  }

  .inbox-card {
    flex-direction: column;
    align-items: flex-start;
  }

  .meta-right {
    width: 100%;
    display: flex;
    align-items: center;
    justify-content: space-between;
    text-align: left;
  }

  .time-stamp {
    margin-bottom: 0;
  }
}
</style>
</head>
<body>

<div class="app">
  <div class="overlay" id="overlay" aria-hidden="true"></div>

  <!-- SIDEBAR NAVIGATION -->
  <aside class="sidebar" id="sidebar" aria-label="Main navigation">
    <div class="brand">
      <div class="brand-icon">🩺</div>
      <div>
        <strong>NutriPanel</strong>
        <span>Nutritionist portal</span>
      </div>
    </div>

    <div class="nav-label">Menu</div>
    <nav class="nav">
      <a href="dashboard.php"><span class="nav-icon">⌂</span>Dashboard</a>
      <a href="leaderboard.php"><span class="nav-icon">🏆</span>Leaderboard</a>
      <a href="appointments.php">
        <span class="nav-icon">📅</span>Appointments
        <?php if ($pending_appointments_count > 0): ?>
          <span class="nav-badge"><?php echo $pending_appointments_count; ?></span>
        <?php endif; ?>
      </a>
      <a href="add_meal.php"><span class="nav-icon">🍲</span>Add Meal</a>
      <a href="inbox.php" class="active">
        <span class="nav-icon">📥</span>Inbox
        <?php if ($unread_count > 0): ?>
          <span class="nav-badge"><?php echo $unread_count; ?></span>
        <?php endif; ?>
      </a>
      <a href="profile.php"><span class="nav-icon">👤</span>My Profile</a>
    </nav>
    <div class="sidebar-bottom">
      <a class="logout" href="javascript:void(0);" id="logoutTriggerBtn"><span class="nav-icon">↪</span>Logout</a>
    </div>
  </aside>

  <main class="main">
    <header class="topbar">
      <div class="topbar-left">
        <button class="menu-btn" id="menuBtn" type="button" aria-label="Open navigation" aria-expanded="false">☰</button>
        <div class="welcome">
          <h1>Client Messages</h1>
        </div>
      </div>
    </header>

    <div class="inbox-list">
      <?php if (count($conversations) > 0): ?>
        <?php foreach ($conversations as $chat): ?>
          <a href="chat_reply.php?user_id=<?php echo (int)$chat['client_id']; ?>" class="inbox-card">
            <div class="client-info">
              <div class="avatar">
                <?php echo htmlspecialchars(strtoupper(substr((string)$chat['client_name'], 0, 1)), ENT_QUOTES, 'UTF-8'); ?>
              </div>
              <div class="details">
                <strong><?php echo htmlspecialchars((string)$chat['client_name'], ENT_QUOTES, 'UTF-8'); ?></strong>
                <p>
                  <?php
                    $is_you = (($chat['last_sender_type'] ?? '') === 'nutritionist');
                    if (empty($chat['last_sender_type'])) {
                        $is_you = ((int)$chat['last_sender_id'] === (int)$nutri_id && strpos((string)$chat['last_message'], 'Kabi') === false);
                    }

                    if ($is_you):
                  ?>
                    <span class="sender-tag-you">You: </span>
                  <?php elseif (($chat['last_sender_type'] ?? '') === 'ai' || strpos((string)$chat['last_message'], 'Kabi') !== false): ?>
                    <span class="sender-tag-ai">🤖 Kabi: </span>
                  <?php endif; ?>

                  <?php
                    if (strpos((string)$chat['last_message'], 'Weekly Meal Plan') !== false) {
                        echo '🥗 Shared a Weekly Meal Plan';
                    } else {
                        echo htmlspecialchars((string)$chat['last_message'], ENT_QUOTES, 'UTF-8');
                    }
                  ?>
                </p>
              </div>
            </div>

            <div class="meta-right">
              <span class="time-stamp">
                <?php echo htmlspecialchars(date('M d, g:i a', strtotime((string)$chat['last_message_time'])), ENT_QUOTES, 'UTF-8'); ?>
              </span>
              <?php if ((int)$chat['unread_count'] > 0): ?>
                <span class="badge"><?php echo (int)$chat['unread_count']; ?> new</span>
              <?php endif; ?>
            </div>
          </a>
        <?php endforeach; ?>
      <?php else: ?>
        <div class="empty-box">
          <i class="fa-solid fa-inbox empty-icon"></i>
          No messages found. When clients send you a message, they will appear here.
        </div>
      <?php endif; ?>
    </div>
  </main>
</div>

<!-- LOGOUT CONFIRMATION MODAL -->
<div id="logoutModal" class="logout-modal-overlay">
  <div class="logout-modal-card">
    <div class="logout-modal-icon">🚪</div>
    <h3>Confirm Logout</h3>
    <p>Are you sure you want to log out of your session?</p>
    <div class="logout-modal-actions">
      <button type="button" class="btn-modal-cancel" id="cancelLogoutBtn">Cancel</button>
      <a href="../auth/logout.php" class="btn-modal-logout">Yes, Logout</a>
    </div>
  </div>
</div>

<script nonce="<?= htmlspecialchars($nonce, ENT_QUOTES, 'UTF-8') ?>">
document.addEventListener('DOMContentLoaded', function () {
  const logoutModal = document.getElementById('logoutModal');
  const logoutTriggerBtn = document.getElementById('logoutTriggerBtn');
  const cancelLogoutBtn = document.getElementById('cancelLogoutBtn');

  function showLogoutModal() {
    logoutModal?.classList.add('active');
  }

  function closeLogoutModal() {
    logoutModal?.classList.remove('active');
  }

  logoutTriggerBtn?.addEventListener('click', function (e) {
    e.preventDefault();
    showLogoutModal();
  });

  cancelLogoutBtn?.addEventListener('click', closeLogoutModal);

  logoutModal?.addEventListener('click', function (e) {
    if (e.target === this) closeLogoutModal();
  });

  document.addEventListener('keydown', function (e) {
    if (e.key === 'Escape') closeLogoutModal();
  });

  const sidebar = document.getElementById('sidebar');
  const overlay = document.getElementById('overlay');
  const menuBtn = document.getElementById('menuBtn');

  function setMenu(open) {
    if (!sidebar || !overlay || !menuBtn) return;
    sidebar.classList.toggle('open', open);
    overlay.classList.toggle('show', open);
    menuBtn.setAttribute('aria-expanded', String(open));
    overlay.setAttribute('aria-hidden', String(!open));
  }

  menuBtn?.addEventListener('click', function () {
    setMenu(!sidebar.classList.contains('open'));
  });

  overlay?.addEventListener('click', function () {
    setMenu(false);
  });

  sidebar?.querySelectorAll('a').forEach(function (link) {
    link.addEventListener('click', function () {
      if (window.innerWidth <= 720) setMenu(false);
    });
  });

  window.addEventListener('resize', function () {
    if (window.innerWidth > 720) setMenu(false);
  });

  // Silent background heartbeat for active status
  setInterval(function () {
    fetch('update_activity.php', { method: 'POST', credentials: 'same-origin' })
      .catch(function () {});
  }, 60000);
});
</script>

</body>
</html>