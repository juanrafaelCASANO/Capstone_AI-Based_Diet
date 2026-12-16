<?php
session_start();
require_once '../config.php';

if (!isset($_SESSION['user_id']) || ($_SESSION['role'] ?? '') !== 'nutritionist') {
    header("Location: ../auth/login.php");
    exit;
}

$nonce = $csp_nonce ?? (defined('CSP_NONCE') ? CSP_NONCE : base64_encode(random_bytes(16)));
$nutri_id = $_SESSION['user_id'];

$message = "";
$error = "";

// Fetch nutritionist record (falls back to users table if nutritionist table is not used)
$nutri = null;
$sourceTable = 'nutritionist';

try {
    $stmt = $conn->prepare("
        SELECT
            id,
            fullname,
            email,
            phone,
            status,
            availability_status,
            created_at
        FROM nutritionist
        WHERE id = ?
    ");
    $stmt->execute([$nutri_id]);
    $nutri = $stmt->fetch(PDO::FETCH_ASSOC);

    if (!$nutri || ($nutri['status'] ?? 'active') !== 'active') {
        session_destroy();
        header("Location: ../auth/login.php?error=account_inactive");
        exit;
    }
} catch (Exception $e) {
    $sourceTable = 'users';
    $stmt = $conn->prepare("
        SELECT
            id,
            fullname,
            email,
            phone,
            role,
            created_at
        FROM users
        WHERE id = ?
    ");
    $stmt->execute([$nutri_id]);
    $nutri = $stmt->fetch(PDO::FETCH_ASSOC);

    if (!$nutri) {
        session_destroy();
        header("Location: ../auth/login.php?error=user_not_found");
        exit;
    }
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['update_profile'])) {
    $fullname = trim($_POST['fullname'] ?? '');
    $email    = trim($_POST['email'] ?? '');
    $phone    = trim($_POST['phone'] ?? '');

    if ($fullname === '') {
        $error = "Full name is required.";
    } elseif ($email === '') {
        $error = "Email is required.";
    } elseif (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
        $error = "Please enter a valid email address.";
    } elseif ($phone === '') {
        $error = "Phone number is required.";
    }

    if ($error === '') {
        $check = $conn->prepare("
            SELECT id
            FROM {$sourceTable}
            WHERE email = ?
            AND id != ?
        ");
        $check->execute([$email, $nutri_id]);

        if ($check->rowCount() > 0) {
            $error = "That email is already registered to another account.";
        }
    }

    if ($error === '') {
        $update = $conn->prepare("
            UPDATE {$sourceTable} SET
                fullname = ?,
                email = ?,
                phone = ?
            WHERE id = ?
        ");

        $updateSuccess = $update->execute([
            $fullname,
            $email,
            $phone,
            $nutri_id
        ]);

        if ($updateSuccess) {
            $message = "Your nutritionist profile has been updated successfully!";
            if ($sourceTable === 'nutritionist') {
                $stmt = $conn->prepare("
                    SELECT
                        id,
                        fullname,
                        email,
                        phone,
                        status,
                        availability_status,
                        created_at
                    FROM nutritionist
                    WHERE id = ?
                ");
            } else {
                $stmt = $conn->prepare("
                    SELECT
                        id,
                        fullname,
                        email,
                        phone,
                        role,
                        created_at
                    FROM users
                    WHERE id = ?
                ");
            }
            $stmt->execute([$nutri_id]);
            $nutri = $stmt->fetch(PDO::FETCH_ASSOC);
        } else {
            $error = "Something went wrong while updating your profile.";
        }
    }
}

$displayName = $nutri['fullname'] ?? 'Nutritionist';
$initial = strtoupper(substr($displayName, 0, 1));
$availabilityText = ucfirst(str_replace('_', ' ', $nutri['availability_status'] ?? 'available'));
?>
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<title>My Profile | NutriPanel Nutritionist Portal</title>
<link rel="icon" href="data:image/svg+xml,<svg xmlns=%22http://www.w3.org/2000/svg%22 viewBox=%220 0 100 100%22><text y=%22.9em%22 font-size=%2290%22>🩺</text></svg>">
<link rel="preconnect" href="https://fonts.googleapis.com">
<link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
<link href="https://fonts.googleapis.com/css2?family=Plus+Jakarta+Sans:wght@400;500;600;700;800&display=swap" rel="stylesheet">
<link href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.5.0/css/all.min.css" rel="stylesheet">
<style nonce="<?= htmlspecialchars($nonce, ENT_QUOTES, 'UTF-8') ?>">
:root {
  --navy: #0f3a2e;
  --navy-2: #165242;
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
  --danger-bg: #fef2f2;
}

* {
  box-sizing: border-box;
}

html {
  scroll-behavior: smooth;
}

body {
  margin: 0;
  font-family: 'Plus Jakarta Sans', system-ui, -apple-system, BlinkMacSystemFont, "Segoe UI", sans-serif;
  background: var(--cream);
  color: var(--text);
}

button,
input,
select,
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
}

.sidebar {
  width: 260px;
  flex: 0 0 260px;
  min-height: 100vh;
  position: sticky;
  top: 0;
  align-self: flex-start;
  background: linear-gradient(180deg, var(--navy), #0a2820);
  color: #ffffff;
  padding: 24px 18px;
  display: flex;
  flex-direction: column;
  transition: transform 0.25s ease;
  z-index: 20;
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
  transition: background 0.2s ease, transform 0.2s ease;
}

.sidebar-bottom a.logout:hover {
  background: rgba(220, 53, 69, 0.2);
  transform: translateX(2px);
}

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

.main {
  min-width: 0;
  flex: 1;
  padding: 26px clamp(18px, 4vw, 48px) 48px;
}

.topbar {
  display: flex;
  align-items: center;
  justify-content: space-between;
  gap: 16px;
  margin-bottom: 26px;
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

.welcome h1 {
  font-size: clamp(24px, 3vw, 34px);
  line-height: 1.15;
  margin: 5px 0 0;
  letter-spacing: -0.6px;
}

.profile {
  display: flex;
  align-items: center;
  gap: 10px;
  padding: 7px 12px 7px 7px;
  background: #ffffff;
  border: 1px solid var(--border);
  border-radius: 999px;
}

.avatar-sm {
  width: 34px;
  height: 34px;
  border-radius: 50%;
  display: grid;
  place-items: center;
  background: var(--teal-soft);
  color: var(--teal-dark);
  font-weight: 800;
}

.profile-name {
  font-size: 13px;
  font-weight: 700;
  max-width: 160px;
  overflow: hidden;
  text-overflow: ellipsis;
  white-space: nowrap;
}

.alert {
  padding: 15px 18px;
  border-radius: 14px;
  margin-bottom: 22px;
  font-size: 14px;
  font-weight: 600;
  display: flex;
  align-items: center;
  gap: 10px;
}

.alert-success {
  background: var(--teal-soft);
  color: var(--navy);
  border: 1px solid #99f6e4;
}

.alert-error {
  background: var(--danger-bg);
  color: var(--danger);
  border: 1px solid #fca5a5;
}

.profile-layout {
  display: grid;
  grid-template-columns: 300px minmax(0, 1fr);
  gap: 24px;
  align-items: start;
}

.card {
  background: var(--card);
  border: 1px solid var(--border);
  border-radius: var(--radius);
  padding: 26px;
  box-shadow: 0 5px 18px rgba(15, 58, 46, 0.04);
}

.profile-card {
  text-align: center;
}

.avatar-lg {
  width: 90px;
  height: 90px;
  margin: 0 auto 16px;
  border-radius: 50%;
  background: var(--teal-soft);
  color: var(--teal-dark);
  display: grid;
  place-items: center;
  font-size: 36px;
  font-weight: 800;
  border: 3px solid #ffffff;
  box-shadow: 0 0 0 3px var(--teal-soft);
}

.profile-card h2 {
  margin: 0 0 6px;
  font-size: 20px;
  letter-spacing: -0.3px;
}

.profile-card p {
  margin: 0 0 16px;
  color: var(--muted);
  font-size: 13px;
  word-break: break-word;
}

.badge {
  display: inline-flex;
  align-items: center;
  gap: 6px;
  padding: 6px 14px;
  border-radius: 999px;
  background: var(--teal-soft);
  color: var(--teal-dark);
  font-size: 12px;
  font-weight: 750;
}

.account-summary {
  margin-top: 20px;
  padding-top: 20px;
  border-top: 1px solid var(--border);
  text-align: left;
  display: grid;
  gap: 12px;
}

.summary-item span {
  display: block;
  font-size: 11px;
  color: var(--muted);
  text-transform: uppercase;
  font-weight: 700;
  letter-spacing: 0.05em;
}

.summary-item strong {
  font-size: 13px;
  color: var(--text);
}

.form-card h2 {
  margin: 0 0 6px;
  font-size: 22px;
  letter-spacing: -0.3px;
}

.form-description {
  margin: 0 0 24px;
  color: var(--muted);
  font-size: 14px;
  line-height: 1.5;
}

.section-title {
  display: flex;
  align-items: center;
  gap: 8px;
  font-size: 15px;
  font-weight: 750;
  color: var(--navy);
  margin-bottom: 16px;
  padding-bottom: 8px;
  border-bottom: 1px solid var(--border);
}

.form-grid {
  display: grid;
  grid-template-columns: repeat(2, minmax(0, 1fr));
  gap: 16px;
}

.form-group {
  display: flex;
  flex-direction: column;
  gap: 6px;
}

.form-group.full {
  grid-column: 1 / -1;
}

.form-group label {
  font-size: 13px;
  font-weight: 700;
  color: var(--text);
}

.form-group input {
  width: 100%;
  padding: 11px 14px;
  border: 1px solid var(--border);
  border-radius: 12px;
  background: #ffffff;
  color: var(--text);
  outline: none;
  transition: border-color 0.2s ease, box-shadow 0.2s ease;
}

.form-group input:focus {
  border-color: var(--teal);
  box-shadow: 0 0 0 3px rgba(13, 148, 136, 0.16);
}

.form-actions {
  display: flex;
  justify-content: flex-end;
  padding-top: 16px;
}

.btn {
  display: inline-flex;
  align-items: center;
  justify-content: center;
  gap: 8px;
  min-height: 46px;
  padding: 0 22px;
  border-radius: 12px;
  border: 1px solid transparent;
  font-weight: 750;
  font-size: 14px;
  cursor: pointer;
  transition: transform 0.2s ease, box-shadow 0.2s ease, background 0.2s ease;
}

.btn:hover {
  transform: translateY(-1px);
}

.btn-primary {
  background: var(--teal);
  color: #ffffff;
  box-shadow: 0 8px 18px rgba(13, 148, 136, 0.22);
}

.btn-primary:hover {
  background: var(--teal-dark);
}

.overlay {
  display: none;
}

@media (max-width: 900px) {
  .sidebar {
    width: 240px;
    flex-basis: 240px;
  }

  .profile-layout {
    grid-template-columns: 1fr;
  }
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
    min-height: 100vh;
    transform: translateX(-105%);
    box-shadow: 20px 0 40px rgba(0, 0, 0, 0.16);
  }

  .sidebar.open {
    transform: translateX(0);
  }

  .overlay {
    position: fixed;
    inset: 0;
    background: rgba(10, 40, 32, 0.42);
    z-index: 15;
  }

  .overlay.show {
    display: block;
  }

  .main {
    padding: 17px 15px 35px;
  }

  .menu-btn {
    display: grid;
    place-items: center;
  }

  .profile-name {
    display: none;
  }

  .form-grid {
    grid-template-columns: 1fr;
  }
}
</style>
</head>

<body>
<div class="app">
  <div class="overlay" id="overlay" aria-hidden="true"></div>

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
      <a href="appointments.php"><span class="nav-icon">📅</span>Appointments</a>
      <a href="add_meal.php"><span class="nav-icon">🍲</span>Add Meal</a>
      <a href="inbox.php"><span class="nav-icon">📥</span>Inbox</a>
      <a href="profile.php" class="active"><span class="nav-icon">👤</span>My Profile</a>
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
          <div class="eyebrow">Practitioner Settings</div>
          <h1>My Profile 👤</h1>
        </div>
      </div>
      <div class="profile" title="Signed-in nutritionist">
        <div class="avatar-sm">
          <?php echo htmlspecialchars($initial, ENT_QUOTES, 'UTF-8'); ?>
        </div>
        <span class="profile-name"><?php echo htmlspecialchars($displayName, ENT_QUOTES, 'UTF-8'); ?></span>
      </div>
    </header>

    <?php if ($message !== ''): ?>
      <div class="alert alert-success">
        <span>✅</span>
        <span><?php echo htmlspecialchars($message, ENT_QUOTES, 'UTF-8'); ?></span>
      </div>
    <?php endif; ?>

    <?php if ($error !== ''): ?>
      <div class="alert alert-error">
        <span>❌</span>
        <span><?php echo htmlspecialchars($error, ENT_QUOTES, 'UTF-8'); ?></span>
      </div>
    <?php endif; ?>

    <div class="profile-layout">
      <aside class="card profile-card">
        <div class="avatar-lg">
          <?php echo htmlspecialchars($initial, ENT_QUOTES, 'UTF-8'); ?>
        </div>
        <h2><?php echo htmlspecialchars($displayName, ENT_QUOTES, 'UTF-8'); ?></h2>
        <p><?php echo htmlspecialchars($nutri['email'] ?? '', ENT_QUOTES, 'UTF-8'); ?></p>
        <span class="badge">● Active Practitioner</span>

        <div class="account-summary">
          <div class="summary-item">
            <span>Practitioner ID</span>
            <strong>#<?php echo htmlspecialchars((string)$nutri['id'], ENT_QUOTES, 'UTF-8'); ?></strong>
          </div>
          <div class="summary-item">
            <span>Availability</span>
            <strong><?php echo htmlspecialchars($availabilityText, ENT_QUOTES, 'UTF-8'); ?></strong>
          </div>
          <div class="summary-item">
            <span>Member Since</span>
            <strong><?php echo htmlspecialchars((string)($nutri['created_at'] ?? 'N/A'), ENT_QUOTES, 'UTF-8'); ?></strong>
          </div>
        </div>
      </aside>

      <section class="card form-card">
        <h2>Edit Practitioner Details</h2>
        <p class="form-description">Keep your contact and account information up to date for client consultations and notifications.</p>

        <form method="POST" action="profile.php">
          <div class="section-title">🩺 Practitioner Information</div>
          <div class="form-grid">
            <div class="form-group full">
              <label for="fullname">Full Name</label>
              <input type="text" id="fullname" name="fullname" value="<?php echo htmlspecialchars($nutri['fullname'] ?? '', ENT_QUOTES, 'UTF-8'); ?>" required>
            </div>
            <div class="form-group">
              <label for="email">Email Address</label>
              <input type="email" id="email" name="email" value="<?php echo htmlspecialchars($nutri['email'] ?? '', ENT_QUOTES, 'UTF-8'); ?>" required>
            </div>
            <div class="form-group">
              <label for="phone">Phone Number</label>
              <input type="text" id="phone" name="phone" maxlength="15" value="<?php echo htmlspecialchars($nutri['phone'] ?? '', ENT_QUOTES, 'UTF-8'); ?>" required>
            </div>
          </div>

          <div class="form-actions">
            <button type="submit" name="update_profile" class="btn btn-primary">💾 Save Changes</button>
          </div>
        </form>
      </section>
    </div>
  </main>
</div>

<div id="logoutModal" class="logout-modal-overlay">
  <div class="logout-modal-card">
    <div class="logout-modal-icon">🚪</div>
    <h3>Confirm Logout</h3>
    <p>Are you sure you want to log out of your session?</p>
    <div class="logout-modal-actions">
      <button type="button" class="btn-modal-cancel" data-logout-action="close">Cancel</button>
      <a href="../auth/logout.php" class="btn-modal-logout">Yes, Logout</a>
    </div>
  </div>
</div>

<script nonce="<?= htmlspecialchars($nonce, ENT_QUOTES, 'UTF-8') ?>">
function showLogoutModal() {
  const modal = document.getElementById('logoutModal');
  if (modal) modal.classList.add('active');
}

function closeLogoutModal() {
  const modal = document.getElementById('logoutModal');
  if (modal) modal.classList.remove('active');
}

document.addEventListener('DOMContentLoaded', function () {
  const logoutModal = document.getElementById('logoutModal');
  const logoutTriggerBtn = document.getElementById('logoutTriggerBtn');

  if (logoutTriggerBtn) {
    logoutTriggerBtn.addEventListener('click', function (e) {
      e.preventDefault();
      showLogoutModal();
    });
  }

  document.querySelectorAll('[data-logout-action="close"]').forEach(function (btn) {
    btn.addEventListener('click', closeLogoutModal);
  });

  if (logoutModal) {
    logoutModal.addEventListener('click', function (e) {
      if (e.target === this) {
        closeLogoutModal();
      }
    });
  }

  document.addEventListener('keydown', function (e) {
    if (e.key === 'Escape') {
      closeLogoutModal();
    }
  });

  const sidebar = document.getElementById('sidebar');
  const overlay = document.getElementById('overlay');
  const menuBtn = document.getElementById('menuBtn');

  if (!sidebar || !overlay || !menuBtn) return;

  function setMenu(open) {
    sidebar.classList.toggle('open', open);
    overlay.classList.toggle('show', open);
    menuBtn.setAttribute('aria-expanded', String(open));
    overlay.setAttribute('aria-hidden', String(!open));
  }

  menuBtn.addEventListener('click', function () {
    setMenu(!sidebar.classList.contains('open'));
  });

  overlay.addEventListener('click', function () {
    setMenu(false);
  });

  sidebar.querySelectorAll('a').forEach(function (link) {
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
