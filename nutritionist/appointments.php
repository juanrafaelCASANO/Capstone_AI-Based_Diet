<?php
session_start();
require_once '../config.php';

if (!isset($_SESSION['user_id'])) {
    header("Location: ../auth/login.php");
    exit;
}

$nonce = $csp_nonce ?? (defined('CSP_NONCE') ? CSP_NONCE : base64_encode(random_bytes(16)));
$nutritionist_id = $_SESSION['user_id'];

$action_success = "";
$action_error = "";

// Handle status updates securely using direct button actions
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $appointment_id = (int)($_POST['appointment_id'] ?? 0);
    $new_status = '';
    $cancellation_reason = null;

    if (isset($_POST['action_confirm'])) {
        $new_status = 'confirmed';
    } elseif (isset($_POST['action_cancel'])) {
        $new_status = 'cancelled';
        $reason_input = trim($_POST['cancellation_reason'] ?? '');
        $cancellation_reason = ($reason_input !== '') ? $reason_input : 'Cancelled by nutritionist.';
    } elseif (isset($_POST['action_complete'])) {
        $new_status = 'completed';
    }

    if (!empty($new_status) && $appointment_id > 0) {
        try {
            if ($new_status === 'cancelled') {
                try {
                    $update_stmt = $conn->prepare("
                        UPDATE appointments 
                        SET status = ?, cancellation_reason = ? 
                        WHERE id = ? AND nutritionist_id = ?
                    ");
                    $update_stmt->execute([$new_status, $cancellation_reason, $appointment_id, $nutritionist_id]);
                } catch (Exception $colErr) {
                    $update_stmt = $conn->prepare("UPDATE appointments SET status = ? WHERE id = ? AND nutritionist_id = ?");
                    $update_stmt->execute([$new_status, $appointment_id, $nutritionist_id]);
                }
            } else {
                $update_stmt = $conn->prepare("UPDATE appointments SET status = ? WHERE id = ? AND nutritionist_id = ?");
                $update_stmt->execute([$new_status, $appointment_id, $nutritionist_id]);
            }
            $action_success = "Appointment status successfully updated to " . ucfirst($new_status) . "!";
        } catch (Exception $e) {
            $action_error = "Failed to update appointment: " . $e->getMessage();
        }
    }
}

// Fetch all appointments for this nutritionist
try {
    $app_sql = "
        SELECT 
            a.id, 
            a.appointment_date, 
            a.appointment_time, 
            a.status, 
            a.notes, 
            a.cancellation_reason,
            a.created_at,
            u.fullname AS user_name,
            u.email AS user_email
        FROM appointments a
        JOIN users u ON a.user_id = u.id
        WHERE a.nutritionist_id = ?
        ORDER BY a.appointment_date ASC, a.appointment_time ASC
    ";
    $app_stmt = $conn->prepare($app_sql);
    $app_stmt->execute([$nutritionist_id]);
    $appointments = $app_stmt->fetchAll(PDO::FETCH_ASSOC);
} catch (Exception $e) {
    try {
        $app_sql = "
            SELECT 
                a.id, 
                a.appointment_date, 
                a.appointment_time, 
                a.status, 
                a.notes, 
                NULL AS cancellation_reason,
                a.created_at,
                u.fullname AS user_name,
                u.email AS user_email
            FROM appointments a
            JOIN users u ON a.user_id = u.id
            WHERE a.nutritionist_id = ?
            ORDER BY a.appointment_date ASC, a.appointment_time ASC
        ";
        $app_stmt = $conn->prepare($app_sql);
        $app_stmt->execute([$nutritionist_id]);
        $appointments = $app_stmt->fetchAll(PDO::FETCH_ASSOC);
    } catch (Exception $ex) {
        $appointments = [];
        $action_error = "Error fetching appointments: " . $ex->getMessage();
    }
}

// Get unread count and pending appointments count for sidebar badges
$unread_count = 0;
$pending_appointments_count = 0;
try {
    $count_stmt = $conn->prepare("SELECT COUNT(*) as total FROM messages WHERE receiver_id = ? AND status = 0");
    $count_stmt->execute([$nutritionist_id]);
    $row = $count_stmt->fetch(PDO::FETCH_ASSOC);
    if ($row) {
        $unread_count = (int)$row['total'];
    }

    $app_count_stmt = $conn->prepare("SELECT COUNT(*) as total FROM appointments WHERE nutritionist_id = ? AND status = 'pending'");
    $app_count_stmt->execute([$nutritionist_id]);
    if ($app_row = $app_count_stmt->fetch(PDO::FETCH_ASSOC)) {
        $pending_appointments_count = (int)$app_row['total'];
    }
} catch (Exception $e) {
    $unread_count = 0;
    $pending_appointments_count = 0;
}

function getInitials($name): string {
    $words = explode(' ', trim((string)$name));
    if (count($words) >= 2) {
        return strtoupper(substr($words[0], 0, 1) . substr(end($words), 0, 1));
    }
    return strtoupper(substr((string)$name, 0, 2));
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<title>Manage Appointments - NutriPanel</title>
<link rel="icon" href="data:image/svg+xml,<svg xmlns=%22http://www.w3.org/2000/svg%22 viewBox=%220 0 100 100%22><text y=%22.9em%22 font-size=%2290%22>🩺</text></svg>">
<link rel="preconnect" href="https://fonts.googleapis.com">
<link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
<link href="https://fonts.googleapis.com/css2?family=Plus+Jakarta+Sans:wght@400;500;600;700;800&display=swap" rel="stylesheet">
<link href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.5.0/css/all.min.css" rel="stylesheet">

<style nonce="<?= htmlspecialchars($nonce, ENT_QUOTES, 'UTF-8') ?>">
:root {
  --navy: #0f3a2e;
  --navy-2: #0a2820;
  --teal: #0d9488;
  --teal-soft: #ccfbf1;
  --teal-dark: #0f766e;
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

html,
body {
  margin: 0;
  min-height: 100%;
  font-family: 'Plus Jakarta Sans', system-ui, -apple-system, BlinkMacSystemFont, "Segoe UI", sans-serif;
}

body {
  background: var(--cream);
  color: var(--text);
}

button,
input,
textarea,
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

.sidebar {
  width: 260px;
  flex: 0 0 260px;
  min-height: 100vh;
  position: sticky;
  top: 0;
  align-self: flex-start;
  background: linear-gradient(180deg, var(--navy), var(--navy-2));
  color: #ffffff;
  padding: 24px 18px;
  display: flex;
  flex-direction: column;
  z-index: 20;
  transition: transform 0.25s ease;
}

.brand {
  display: flex;
  align-items: center;
  gap: 12px;
  padding: 6px 10px 28px;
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
  letter-spacing: 0.11em;
  font-size: 10px;
  font-weight: 800;
}

.nav {
  display: grid;
  gap: 6px;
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
  position: relative;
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
  transition: background 0.2s ease;
}

.sidebar-bottom a.logout:hover {
  background: rgba(220, 53, 69, 0.2);
}

.main {
  min-width: 0;
  flex: 1;
  padding: 26px clamp(15px, 4vw, 48px) 44px;
}

.topbar {
  display: flex;
  align-items: center;
  justify-content: space-between;
  gap: 16px;
  margin-bottom: 22px;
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

.eyebrow {
  font-size: 12px;
  font-weight: 800;
  color: var(--teal);
  text-transform: uppercase;
  letter-spacing: 0.1em;
}

.topbar h1 {
  font-size: clamp(24px, 3vw, 34px);
  line-height: 1.15;
  margin: 5px 0 0;
  letter-spacing: -0.6px;
}

.alert-banner {
  padding: 13px 16px;
  border-radius: 12px;
  font-size: 13.5px;
  font-weight: 600;
  margin-bottom: 18px;
  display: flex;
  align-items: center;
  gap: 10px;
}

.alert-banner.success {
  background: #e6fffa;
  color: #0f766e;
  border: 1px solid #99f6e4;
}

.alert-banner.error {
  background: #fef2f2;
  color: #dc2626;
  border: 1px solid #fecaca;
}

.appointments-grid {
  display: grid;
  grid-template-columns: repeat(auto-fill, minmax(320px, 1fr));
  gap: 20px;
}

.appointment-card {
  background: var(--card);
  border: 1px solid var(--border);
  border-radius: 20px;
  padding: 22px;
  box-shadow: var(--shadow);
  display: flex;
  flex-direction: column;
  justify-content: space-between;
  transition: transform 0.2s ease, border-color 0.2s ease;
}

.appointment-card:hover {
  transform: translateY(-2px);
  border-color: var(--teal);
}

.client-info-row {
  display: flex;
  align-items: center;
  gap: 12px;
  margin-bottom: 16px;
  padding-bottom: 14px;
  border-bottom: 1px solid var(--border);
}

.client-avatar {
  width: 44px;
  height: 44px;
  border-radius: 50%;
  background: var(--teal-soft);
  color: var(--teal-dark);
  font-weight: 700;
  display: grid;
  place-items: center;
  font-size: 14px;
  overflow: hidden;
  flex-shrink: 0;
}

.client-details {
  min-width: 0;
  flex: 1;
}

.client-details strong {
  display: block;
  font-size: 15px;
  color: var(--text);
  overflow: hidden;
  text-overflow: ellipsis;
  white-space: nowrap;
}

.client-details span {
  display: block;
  font-size: 12px;
  color: var(--muted);
  overflow: hidden;
  text-overflow: ellipsis;
  white-space: nowrap;
}

.status-badge {
  display: inline-block;
  font-size: 11px;
  font-weight: 800;
  padding: 4px 10px;
  border-radius: 99px;
  text-transform: uppercase;
  letter-spacing: 0.05em;
  flex-shrink: 0;
}

.status-badge.pending {
  background: #fef3c7;
  color: #b45309;
}

.status-badge.confirmed {
  background: #d1fae5;
  color: #065f46;
}

.status-badge.completed {
  background: #e0f2fe;
  color: #0369a1;
}

.status-badge.cancelled {
  background: #fee2e2;
  color: #991b1b;
}

.appointment-meta {
  display: grid;
  gap: 8px;
  margin-bottom: 16px;
  font-size: 13.5px;
}

.meta-item {
  display: flex;
  align-items: center;
  gap: 10px;
  color: var(--text);
}

.meta-item i {
  color: var(--teal);
  width: 16px;
  text-align: center;
}

.notes-box {
  background: var(--cream);
  padding: 12px;
  border-radius: 12px;
  font-size: 13px;
  color: var(--muted);
  margin-bottom: 12px;
  border: 1px solid var(--border);
  line-height: 1.5;
}

.notes-box strong {
  color: var(--text);
  display: block;
  margin-bottom: 4px;
  font-size: 11.5px;
  text-transform: uppercase;
  letter-spacing: 0.05em;
}

.cancel-reason-box {
  background: #fef2f2;
  padding: 12px;
  border-radius: 12px;
  font-size: 13px;
  color: #991b1b;
  margin-bottom: 16px;
  border: 1px solid #fecaca;
  line-height: 1.5;
}

.cancel-reason-box strong {
  color: #b91c1c;
  display: block;
  margin-bottom: 4px;
  font-size: 11.5px;
  text-transform: uppercase;
  letter-spacing: 0.05em;
}

.card-actions {
  display: flex;
  gap: 8px;
  margin-top: auto;
  padding-top: 14px;
  border-top: 1px solid var(--border);
}

.action-form-row {
  display: flex;
  gap: 8px;
  width: 100%;
}

.btn-action {
  flex: 1;
  padding: 9px 12px;
  border-radius: 10px;
  font-size: 12.5px;
  font-weight: 700;
  cursor: pointer;
  border: none;
  display: inline-flex;
  align-items: center;
  justify-content: center;
  gap: 6px;
  transition: background 0.2s ease, transform 0.15s ease;
}

.btn-action:hover {
  transform: translateY(-1px);
}

.btn-confirm {
  background: #10b981;
  color: #ffffff;
}

.btn-confirm:hover {
  background: #059669;
}

.btn-complete {
  background: #0284c7;
  color: #ffffff;
}

.btn-complete:hover {
  background: #0369a1;
}

.btn-cancel {
  background: #fee2e2;
  color: #dc2626;
  border: 1px solid #fecaca;
}

.btn-cancel:hover {
  background: #fecaca;
}

.status-final-note {
  font-size: 12px;
  color: var(--muted);
  text-align: center;
  width: 100%;
  padding: 6px;
}

.empty-box {
  text-align: center;
  padding: 50px 20px;
  background: var(--card);
  border-radius: 20px;
  border: 1px solid var(--border);
  color: var(--muted);
  grid-column: 1 / -1;
}

.empty-icon {
  font-size: 36px;
  margin-bottom: 12px;
  display: block;
}

/* Modals */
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
  padding: 16px;
}

.logout-modal-overlay.active {
  opacity: 1;
  visibility: visible;
}

.logout-modal-card {
  background: #ffffff;
  width: 100%;
  max-width: 400px;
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
  margin: 0 0 20px;
  font-size: 14px;
  color: var(--muted);
  line-height: 1.5;
}

.cancel-form-group {
  text-align: left;
  margin-bottom: 18px;
}

.cancel-form-group label {
  display: block;
  font-size: 12.5px;
  font-weight: 700;
  color: var(--text);
  margin-bottom: 6px;
}

.cancel-form-group textarea {
  width: 100%;
  min-height: 92px;
  padding: 11px 13px;
  border-radius: 12px;
  border: 1px solid var(--border);
  background: var(--cream);
  color: var(--text);
  font-size: 13.5px;
  resize: vertical;
  outline: none;
}

.cancel-form-group textarea:focus {
  border-color: var(--danger);
  background: #ffffff;
}

.logout-modal-actions {
  display: flex;
  gap: 12px;
}

.logout-modal-actions .btn-modal-cancel {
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

.logout-modal-actions .btn-modal-cancel:hover {
  background: var(--teal-soft);
}

.logout-modal-actions .btn-modal-logout {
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
  cursor: pointer;
}

.logout-modal-actions .btn-modal-logout:hover {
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
    padding: 17px 15px 35px;
  }

  .menu-btn {
    display: grid;
    place-items: center;
  }

  .appointments-grid {
    grid-template-columns: 1fr;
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
      <a href="appointments.php" class="active">
        <span class="nav-icon">📅</span>Appointments
        <?php if ($pending_appointments_count > 0): ?>
          <span class="nav-badge"><?php echo $pending_appointments_count; ?></span>
        <?php endif; ?>
      </a>
      <a href="add_meal.php"><span class="nav-icon">🍲</span>Add Meal</a>
      <a href="inbox.php">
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
        <div>
          <div class="eyebrow">Schedule Management</div>
          <h1>Client Appointments</h1>
        </div>
      </div>
    </header>

    <?php if (!empty($action_success)): ?>
      <div class="alert-banner success"><i class="fa-solid fa-circle-check"></i> <?php echo htmlspecialchars($action_success, ENT_QUOTES, 'UTF-8'); ?></div>
    <?php endif; ?>
    <?php if (!empty($action_error)): ?>
      <div class="alert-banner error"><i class="fa-solid fa-triangle-exclamation"></i> <?php echo htmlspecialchars($action_error, ENT_QUOTES, 'UTF-8'); ?></div>
    <?php endif; ?>

    <div class="appointments-grid">
      <?php if (count($appointments) > 0): ?>
        <?php foreach ($appointments as $app): ?>
          <div class="appointment-card">
            <div>
              <div class="client-info-row">
                <div class="client-avatar">
                  <?php echo htmlspecialchars(getInitials($app['user_name']), ENT_QUOTES, 'UTF-8'); ?>
                </div>
                <div class="client-details">
                  <strong><?php echo htmlspecialchars($app['user_name'], ENT_QUOTES, 'UTF-8'); ?></strong>
                  <span><?php echo htmlspecialchars($app['user_email'], ENT_QUOTES, 'UTF-8'); ?></span>
                </div>
                <span class="status-badge <?php echo htmlspecialchars($app['status'], ENT_QUOTES, 'UTF-8'); ?>"><?php echo htmlspecialchars($app['status'], ENT_QUOTES, 'UTF-8'); ?></span>
              </div>

              <div class="appointment-meta">
                <div class="meta-item">
                  <i class="fa-regular fa-calendar"></i>
                  <span><strong>Date:</strong> <?php echo htmlspecialchars(date('F d, Y', strtotime($app['appointment_date'])), ENT_QUOTES, 'UTF-8'); ?></span>
                </div>
                <div class="meta-item">
                  <i class="fa-regular fa-clock"></i>
                  <span><strong>Time:</strong> <?php echo htmlspecialchars(date('g:i A', strtotime($app['appointment_time'])), ENT_QUOTES, 'UTF-8'); ?></span>
                </div>
              </div>

              <?php if (!empty($app['notes'])): ?>
                <div class="notes-box">
                  <strong>Consultation Notes / Goal:</strong>
                  <?php echo htmlspecialchars($app['notes'], ENT_QUOTES, 'UTF-8'); ?>
                </div>
              <?php endif; ?>

              <?php if (strtolower((string)$app['status']) === 'cancelled' && !empty($app['cancellation_reason'])): ?>
                <div class="cancel-reason-box">
                  <strong>Cancellation Reason:</strong>
                  <?php echo htmlspecialchars($app['cancellation_reason'], ENT_QUOTES, 'UTF-8'); ?>
                </div>
              <?php endif; ?>
            </div>

            <div class="card-actions">
              <?php if ($app['status'] === 'pending'): ?>
                <form method="POST" class="action-form-row">
                  <input type="hidden" name="appointment_id" value="<?php echo (int)$app['id']; ?>">
                  <button type="submit" name="action_confirm" value="1" class="btn-action btn-confirm" title="Confirm Appointment">
                    <i class="fa-solid fa-check"></i> Confirm
                  </button>
                  <button type="button"
                          class="btn-action btn-cancel"
                          title="Cancel Appointment"
                          data-cancel-id="<?php echo (int)$app['id']; ?>"
                          data-cancel-client="<?php echo htmlspecialchars($app['user_name'], ENT_QUOTES, 'UTF-8'); ?>">
                    <i class="fa-solid fa-xmark"></i> Cancel
                  </button>
                </form>
              <?php elseif ($app['status'] === 'confirmed'): ?>
                <form method="POST" class="action-form-row">
                  <input type="hidden" name="appointment_id" value="<?php echo (int)$app['id']; ?>">
                  <button type="submit" name="action_complete" value="1" class="btn-action btn-complete" title="Mark as Completed">
                    <i class="fa-solid fa-flag-checkered"></i> Complete
                  </button>
                  <button type="button"
                          class="btn-action btn-cancel"
                          title="Cancel Appointment"
                          data-cancel-id="<?php echo (int)$app['id']; ?>"
                          data-cancel-client="<?php echo htmlspecialchars($app['user_name'], ENT_QUOTES, 'UTF-8'); ?>">
                    <i class="fa-solid fa-xmark"></i> Cancel
                  </button>
                </form>
              <?php else: ?>
                <span class="status-final-note">
                  Appointment is <?php echo htmlspecialchars($app['status'], ENT_QUOTES, 'UTF-8'); ?>
                </span>
              <?php endif; ?>
            </div>
          </div>
        <?php endforeach; ?>
      <?php else: ?>
        <div class="empty-box">
          <i class="fa-regular fa-calendar-xmark empty-icon"></i>
          No appointment requests found yet.
        </div>
      <?php endif; ?>
    </div>
  </main>
</div>

<!-- CANCEL APPOINTMENT REASON MODAL -->
<div id="cancelAppointmentModal" class="logout-modal-overlay">
  <div class="logout-modal-card">
    <div class="logout-modal-icon">✕</div>
    <h3>Cancel Appointment</h3>
    <p>Provide a reason why you are cancelling <strong id="cancelClientName">this client's</strong> consultation so they know.</p>
    <form method="POST">
      <input type="hidden" name="appointment_id" id="cancelAppointmentId">
      <div class="cancel-form-group">
        <label for="cancellationReasonInput">Cancellation Notes / Reason</label>
        <textarea id="cancellationReasonInput" name="cancellation_reason" placeholder="e.g., Schedule conflict, emergency consultation, please rebook on another time..." required></textarea>
      </div>
      <div class="logout-modal-actions">
        <button type="button" class="btn-modal-cancel" id="closeCancelModalBtn">Keep Booking</button>
        <button type="submit" name="action_cancel" value="1" class="btn-modal-logout">Confirm Cancel</button>
      </div>
    </form>
  </div>
</div>

<!-- LOGOUT MODAL -->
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
  const cancelModal = document.getElementById('cancelAppointmentModal');
  const cancelAppointmentIdInput = document.getElementById('cancelAppointmentId');
  const cancelClientNameEl = document.getElementById('cancelClientName');
  const cancellationReasonInput = document.getElementById('cancellationReasonInput');
  const closeCancelModalBtn = document.getElementById('closeCancelModalBtn');

  function openCancelModal(appointmentId, clientName) {
    if (cancelAppointmentIdInput) cancelAppointmentIdInput.value = appointmentId;
    if (cancelClientNameEl) cancelClientNameEl.textContent = clientName + "'s";
    if (cancellationReasonInput) cancellationReasonInput.value = '';
    cancelModal?.classList.add('active');
    setTimeout(function () {
      cancellationReasonInput?.focus();
    }, 120);
  }

  function closeCancelModal() {
    cancelModal?.classList.remove('active');
  }

  document.querySelectorAll('[data-cancel-id]').forEach(function (btn) {
    btn.addEventListener('click', function () {
      openCancelModal(
        this.getAttribute('data-cancel-id'),
        this.getAttribute('data-cancel-client') || 'this client'
      );
    });
  });

  closeCancelModalBtn?.addEventListener('click', closeCancelModal);

  cancelModal?.addEventListener('click', function (e) {
    if (e.target === this) closeCancelModal();
  });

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
    if (e.key === 'Escape') {
      closeCancelModal();
      closeLogoutModal();
    }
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
});
</script>

</body>
</html>