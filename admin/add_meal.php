<?php
session_start();

// Subukang itaas ang PHP upload at POST limits para sa 5-10MB files
@ini_set('upload_max_filesize', '10M');
@ini_set('post_max_size', '12M');
@ini_set('memory_limit', '128M');
@ini_set('max_execution_time', '60');

require_once '../config.php';

if (!isset($_SESSION['role']) || $_SESSION['role'] !== 'admin') {
    header("Location: ../auth/login.php");
    exit();
}

const MAX_MEAL_PHOTO_BYTES = 10 * 1024 * 1024; // 10 MB

$message = "";
$uploadWarning = "";

/**
 * Nag-a-upload ng meal photo sa Supabase Storage bucket at nagbabalik ng public URL.
 * Kapag may error, nilalagyan nito ang $errorDetail para malinaw kung ano ang nangyari.
 */
function uploadMealPhotoToSupabase(array $file, string $bucket = 'meal-photos', ?string &$errorDetail = null): string {
    $errorDetail = null;

    $supabaseUrl = rtrim((string)(
        getenv('SUPABASE_URL')
        ?: ($_ENV['SUPABASE_URL'] ?? (defined('SUPABASE_URL') ? SUPABASE_URL : ''))
    ), '/');

    $serviceKey = (string)(
        getenv('SUPABASE_KEY')
        ?: ($_ENV['SUPABASE_KEY'] ?? (defined('SUPABASE_KEY') ? SUPABASE_KEY : (
            getenv('SUPABASE_SERVICE_KEY')
            ?: ($_ENV['SUPABASE_SERVICE_KEY'] ?? (defined('SUPABASE_SERVICE_KEY') ? SUPABASE_SERVICE_KEY : ''))
        )))
    );

    if ($supabaseUrl === '' || $serviceKey === '') {
        $errorDetail = "Hindi naka-set ang SUPABASE_URL o SUPABASE_KEY sa environment.";
        return '';
    }

    if (empty($file['tmp_name']) || !is_uploaded_file($file['tmp_name'])) {
        $errorDetail = "Walang valid na temporary uploaded file na natanggap.";
        return '';
    }

    if (!function_exists('curl_init')) {
        $errorDetail = "Hindi naka-enable ang PHP cURL extension sa server.";
        return '';
    }

    $ext = strtolower(pathinfo($file['name'] ?? 'meal.jpg', PATHINFO_EXTENSION));
    $allowedExt = ['jpg', 'jpeg', 'png', 'webp', 'gif'];
    if (!in_array($ext, $allowedExt, true)) {
        $ext = 'jpg';
    }

    $objectName = 'meal_' . time() . '_' . bin2hex(random_bytes(4)) . '.' . $ext;
    $uploadUrl  = $supabaseUrl . '/storage/v1/object/' . rawurlencode($bucket) . '/' . rawurlencode($objectName);

    $fileData = @file_get_contents($file['tmp_name']);
    if ($fileData === false) {
        $errorDetail = "Hindi mabasa ang uploaded file mula sa temporary folder.";
        return '';
    }

    $mimeType = 'image/jpeg';
    if (function_exists('finfo_open')) {
        $finfo = @finfo_open(FILEINFO_MIME_TYPE);
        if ($finfo) {
            $detected = @finfo_file($finfo, $file['tmp_name']);
            if (is_string($detected) && $detected !== '') {
                $mimeType = $detected;
            }
            @finfo_close($finfo);
        }
    } elseif (function_exists('mime_content_type')) {
        $detected = @mime_content_type($file['tmp_name']);
        if (is_string($detected) && $detected !== '') {
            $mimeType = $detected;
        }
    }

    $ch = curl_init($uploadUrl);
    curl_setopt_array($ch, [
        CURLOPT_CUSTOMREQUEST  => 'POST',
        CURLOPT_POSTFIELDS     => $fileData,
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT        => 45,
        CURLOPT_HTTPHEADER     => [
            'Authorization: Bearer ' . $serviceKey,
            'apikey: ' . $serviceKey,
            'Content-Type: ' . $mimeType,
            'x-upsert: true',
        ],
    ]);

    $response = curl_exec($ch);
    $curlErr  = curl_error($ch);
    $httpCode = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);

    if ($response === false) {
        $errorDetail = "cURL error sa Supabase Storage: " . ($curlErr !== '' ? $curlErr : 'Unknown error');
        return '';
    }

    if ($httpCode >= 200 && $httpCode < 300) {
        return $supabaseUrl . '/storage/v1/object/public/' . rawurlencode($bucket) . '/' . rawurlencode($objectName);
    }

    $decoded = json_decode((string)$response, true);
    $apiMsg = is_array($decoded)
        ? (string)($decoded['message'] ?? $decoded['error'] ?? $response)
        : trim((string)$response);

    $errorDetail = "Supabase Storage HTTP {$httpCode}: " . ($apiMsg !== '' ? $apiMsg : 'Upload rejected');
    return '';
}

if (isset($_POST['add_meal'])) {
    $title = trim($_POST['title'] ?? '');
    $description = trim($_POST['description'] ?? '');
    $goal = trim($_POST['goal'] ?? 'Weight Loss');
    $calories = (int)($_POST['calories'] ?? 0);

    $photo_path = "";
    $hasSelectedPhoto = !empty($_FILES['photo']['name']);
    $uploadErrorCode  = (int)($_FILES['photo']['error'] ?? UPLOAD_ERR_NO_FILE);
    $uploadedSize     = (int)($_FILES['photo']['size'] ?? 0);

    if ($hasSelectedPhoto && $uploadErrorCode === UPLOAD_ERR_OK) {
        if ($uploadedSize > MAX_MEAL_PHOTO_BYTES) {
            $uploadWarning = "Lumampas sa 10 MB limit ang napiling meal photo.";
        } else {
            $supabaseErr = null;
            $photo_path = uploadMealPhotoToSupabase($_FILES['photo'], 'meal-photos', $supabaseErr);

            if ($photo_path === '') {
                $target_dir = "../uploads/meals/";
                if (!is_dir($target_dir)) {
                    @mkdir($target_dir, 0777, true);
                }

                $file_name = time() . "_" . preg_replace("/[^A-Za-z0-9._-]/", "_", basename($_FILES["photo"]["name"]));
                $target_file = $target_dir . $file_name;

                if (@move_uploaded_file($_FILES["photo"]["tmp_name"], $target_file)) {
                    $photo_path = "uploads/meals/" . $file_name;
                    $uploadWarning = "Na-save sa local folder ang image dahil nag-fail ang Supabase Storage upload (" . ($supabaseErr ?? 'check bucket/key') . "). Hindi ito magiging persistent kung mag-restart ang server.";
                } else {
                    $uploadWarning = "Hindi na-upload ang image: " . ($supabaseErr ?? 'Unknown upload failure');
                }
            }
        }
    } elseif ($hasSelectedPhoto && $uploadErrorCode !== UPLOAD_ERR_NO_FILE) {
        if ($uploadErrorCode === UPLOAD_ERR_INI_SIZE || $uploadErrorCode === UPLOAD_ERR_FORM_SIZE) {
            $uploadWarning = "Masyadong malaki ang file para sa kasalukuyang server limit (maximum 10 MB). Subukang pumili ng mas magaan na larawan.";
        } else {
            $uploadWarning = "File upload error code: {$uploadErrorCode}.";
        }
    }

    if ($uploadWarning === '') {
        try {
            $id_stmt = $conn->query("SELECT COALESCE(MAX(id), 0) + 1 AS next_id FROM meal_plans");
            $next_id = (int)$id_stmt->fetchColumn();

            $stmt = $conn->prepare("INSERT INTO meal_plans (id, title, description, goal, calories, photo) VALUES (?, ?, ?, ?, ?, ?)");

            if ($stmt->execute([$next_id, $title, $description, $goal, $calories, $photo_path])) {
                header("Location: meals.php?msg=added");
                exit();
            } else {
                $message = "Error occurred while adding meal.";
            }
        } catch (PDOException $e) {
            $message = "Database error: " . $e->getMessage();
        }
    } else {
        $message = $uploadWarning;
    }
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<title>Add New Meal Plan | AI Diet Planner</title>
<link href="https://fonts.googleapis.com/css2?family=Inter:wght@400;500;600;700;800&display=swap" rel="stylesheet">
<link href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.5.0/css/all.min.css" rel="stylesheet">
<style>
:root {
  --sidebar-bg: #0f172a;
  --sidebar-hover: #1e293b;
  --sidebar-active: #1d283a;
  --bg: #f8fafc;
  --card: #ffffff;
  --text: #0f172a;
  --muted: #64748b;
  --border: #e2e8f0;
  --green: #16a34a;
  --green-hover: #15803d;
  --blue-soft: #dbeafe;
  --blue: #2563eb;
  --danger-bg: #fef2f2;
  --danger-text: #b91c1c;
  --danger-border: #fecaca;
  --shadow: 0 4px 20px rgba(15, 23, 42, 0.04);
}

* {
  box-sizing: border-box;
}

body {
  margin: 0;
  font-family: 'Inter', system-ui, -apple-system, sans-serif;
  background: var(--bg);
  color: var(--text);
}

a {
  color: inherit;
  text-decoration: none;
}

.admin-layout {
  min-height: 100vh;
  display: flex;
}

/* SIDEBAR */
.sidebar {
  width: 240px;
  flex: 0 0 240px;
  background: var(--sidebar-bg);
  color: #e2e8f0;
  display: flex;
  flex-direction: column;
  padding: 20px 14px;
  position: sticky;
  top: 0;
  height: 100vh;
}

.brand {
  display: flex;
  align-items: center;
  gap: 10px;
  padding: 4px 8px 24px;
}

.brand-badge {
  width: 34px;
  height: 34px;
  border-radius: 10px;
  background: rgba(59, 130, 246, 0.16);
  color: #60a5fa;
  display: grid;
  place-items: center;
  font-size: 16px;
}

.brand strong {
  display: block;
  font-size: 14px;
  font-weight: 700;
  color: #fff;
}

.brand span {
  display: block;
  font-size: 11px;
  color: #94a3b8;
  margin-top: 1px;
}

.nav-section {
  font-size: 10px;
  font-weight: 700;
  letter-spacing: 0.08em;
  text-transform: uppercase;
  color: #64748b;
  padding: 12px 10px 8px;
}

.nav-list {
  display: flex;
  flex-direction: column;
  gap: 4px;
}

.nav-item {
  display: flex;
  align-items: center;
  gap: 10px;
  padding: 10px 12px;
  border-radius: 8px;
  font-size: 13px;
  font-weight: 500;
  color: #cbd5e1;
  transition: background 0.15s, color 0.15s;
}

.nav-item:hover {
  background: var(--sidebar-hover);
  color: #fff;
}

.nav-item.active {
  background: var(--sidebar-active);
  color: #fff;
  font-weight: 600;
}

.nav-item i {
  width: 16px;
  text-align: center;
  font-size: 13px;
  opacity: 0.9;
}

.sidebar-footer {
  margin-top: auto;
  padding-top: 16px;
  border-top: 1px solid rgba(148, 163, 184, 0.12);
}

.admin-profile {
  display: flex;
  align-items: center;
  gap: 10px;
  padding: 8px 6px 12px;
}

.admin-avatar {
  width: 32px;
  height: 32px;
  border-radius: 50%;
  background: #2563eb;
  color: #fff;
  font-size: 12px;
  font-weight: 700;
  display: grid;
  place-items: center;
  flex-shrink: 0;
}

.admin-profile strong {
  display: block;
  font-size: 12.5px;
  color: #f8fafc;
}

.admin-profile span {
  display: block;
  font-size: 11px;
  color: #94a3b8;
}

.sign-out-link {
  display: flex;
  align-items: center;
  gap: 10px;
  padding: 9px 12px;
  border-radius: 8px;
  font-size: 13px;
  color: #cbd5e1;
  transition: background 0.15s, color 0.15s;
}

.sign-out-link:hover {
  background: rgba(239, 68, 68, 0.12);
  color: #fca5a5;
}

/* MAIN CONTENT */
.main-content {
  flex: 1;
  min-width: 0;
  padding: 28px 36px 48px;
}

.page-header {
  display: flex;
  align-items: center;
  justify-content: space-between;
  gap: 16px;
  flex-wrap: wrap;
  margin-bottom: 24px;
}

.header-left {
  display: flex;
  align-items: center;
  gap: 14px;
}

.header-icon {
  width: 44px;
  height: 44px;
  border-radius: 12px;
  background: var(--blue-soft);
  color: var(--blue);
  display: grid;
  place-items: center;
  font-size: 18px;
}

.page-header h1 {
  margin: 0;
  font-size: 24px;
  font-weight: 800;
  letter-spacing: -0.02em;
  color: var(--text);
}

.page-header p {
  margin: 3px 0 0;
  font-size: 13px;
  color: var(--muted);
}

.header-actions {
  display: flex;
  align-items: center;
  gap: 10px;
}

.btn-outline {
  display: inline-flex;
  align-items: center;
  gap: 7px;
  padding: 9px 14px;
  border-radius: 8px;
  background: #fff;
  border: 1px solid var(--border);
  color: #334155;
  font-size: 13px;
  font-weight: 600;
  transition: background 0.15s, border-color 0.15s;
}

.btn-outline:hover {
  background: #f1f5f9;
  border-color: #cbd5e1;
}

/* FORM CARD */
.form-container {
  max-width: 780px;
}

.alert-error {
  background: var(--danger-bg);
  color: var(--danger-text);
  border: 1px solid var(--danger-border);
  padding: 12px 16px;
  border-radius: 12px;
  font-size: 13.5px;
  font-weight: 600;
  margin-bottom: 18px;
  display: flex;
  align-items: center;
  gap: 10px;
  line-height: 1.45;
}

.meal-form-card {
  background: var(--card);
  border: 1px solid var(--border);
  border-radius: 16px;
  box-shadow: var(--shadow);
  padding: 28px;
}

.card-section-title {
  font-size: 16px;
  font-weight: 700;
  color: var(--text);
  margin: 0 0 4px;
}

.card-section-sub {
  font-size: 12.5px;
  color: var(--muted);
  margin: 0 0 22px;
  padding-bottom: 16px;
  border-bottom: 1px solid #f1f5f9;
}

.form-grid {
  display: grid;
  grid-template-columns: repeat(2, minmax(0, 1fr));
  gap: 18px;
}

.form-group {
  display: flex;
  flex-direction: column;
  gap: 7px;
}

.form-group.full-width {
  grid-column: 1 / -1;
}

.form-group label {
  font-size: 12.5px;
  font-weight: 700;
  color: #334155;
}

.field-hint {
  font-size: 11.5px;
  color: var(--muted);
}

.form-control,
.form-select,
.form-textarea {
  width: 100%;
  padding: 11px 13px;
  border-radius: 10px;
  border: 1px solid var(--border);
  background: #fff;
  color: var(--text);
  font-family: inherit;
  font-size: 13.5px;
  outline: none;
  transition: border-color 0.15s, box-shadow 0.15s;
}

.form-control:focus,
.form-select:focus,
.form-textarea:focus {
  border-color: var(--green);
  box-shadow: 0 0 0 3px rgba(22, 163, 74, 0.12);
}

.form-textarea {
  min-height: 110px;
  resize: vertical;
  line-height: 1.5;
}

.photo-upload-box {
  border: 1.5px dashed #cbd5e1;
  border-radius: 12px;
  padding: 16px;
  background: #f8fafc;
  display: flex;
  flex-direction: column;
  gap: 12px;
}

.photo-preview-wrap {
  display: none;
  align-items: center;
  gap: 14px;
  background: #fff;
  border: 1px solid var(--border);
  border-radius: 10px;
  padding: 10px;
}

.photo-preview-wrap.active {
  display: flex;
}

.photo-preview-wrap img {
  width: 64px;
  height: 64px;
  border-radius: 10px;
  object-fit: cover;
  border: 1px solid var(--border);
}

.photo-preview-meta strong {
  display: block;
  font-size: 13px;
  color: var(--text);
}

.photo-preview-meta span {
  font-size: 11.5px;
  color: var(--muted);
}

.form-actions {
  display: flex;
  align-items: center;
  justify-content: flex-end;
  gap: 12px;
  margin-top: 24px;
  padding-top: 20px;
  border-top: 1px solid #f1f5f9;
}

.btn-cancel-link {
  padding: 10px 16px;
  border-radius: 8px;
  border: 1px solid var(--border);
  background: #fff;
  color: #475569;
  font-size: 13.5px;
  font-weight: 600;
  transition: background 0.15s;
}

.btn-cancel-link:hover {
  background: #f1f5f9;
}

.btn-save-meal {
  display: inline-flex;
  align-items: center;
  gap: 8px;
  padding: 10px 20px;
  border-radius: 8px;
  border: none;
  background: var(--green);
  color: #fff;
  font-size: 13.5px;
  font-weight: 700;
  cursor: pointer;
  transition: background 0.15s, transform 0.15s;
}

.btn-save-meal:hover {
  background: var(--green-hover);
  transform: translateY(-1px);
}

.btn-save-meal:disabled {
  opacity: 0.7;
  cursor: not-allowed;
  transform: none;
}

@media (max-width: 900px) {
  .sidebar {
    display: none;
  }
  .main-content {
    padding: 20px 18px 36px;
  }
}

@media (max-width: 640px) {
  .form-grid {
    grid-template-columns: 1fr;
  }
  .meal-form-card {
    padding: 20px;
  }
  .form-actions {
    flex-direction: column-reverse;
    align-items: stretch;
  }
  .btn-cancel-link,
  .btn-save-meal {
    justify-content: center;
  }
}
</style>
</head>
<body>
<div class="admin-layout">
  <aside class="sidebar">
    <div class="brand">
      <div class="brand-badge"><i class="fa-solid fa-leaf"></i></div>
      <div>
        <strong>AI Diet Planner</strong>
        <span>Administration</span>
      </div>
    </div>

    <div class="nav-section">Main Menu</div>
    <nav class="nav-list">
      <a href="dashboard.php" class="nav-item">
        <i class="fa-solid fa-table-cells-large"></i> Dashboard
      </a>
      <a href="meals.php" class="nav-item active">
        <i class="fa-solid fa-utensils"></i> Meal Management
      </a>
      <a href="accounts.php" class="nav-item">
        <i class="fa-solid fa-users"></i> Accounts
      </a>
      <a href="reports.php" class="nav-item">
        <i class="fa-solid fa-chart-column"></i> Reports
      </a>
      <a href="activity_logs.php" class="nav-item">
        <i class="fa-solid fa-clock-rotate-left"></i> Activity Logs
      </a>
    </nav>

    <div class="sidebar-footer">
      <div class="admin-profile">
        <div class="admin-avatar">A</div>
        <div>
          <strong>Admin User</strong>
          <span>System Administrator</span>
        </div>
      </div>
      <a href="../auth/logout.php" class="sign-out-link">
        <i class="fa-solid fa-arrow-right-from-bracket"></i> Sign Out
      </a>
    </div>
  </aside>

  <main class="main-content">
    <header class="page-header">
      <div class="header-left">
        <div class="header-icon"><i class="fa-solid fa-plus"></i></div>
        <div>
          <h1>Add New Meal Plan</h1>
          <p>Create a new meal entry and assign its nutrition goal and calorie target.</p>
        </div>
      </div>
      <div class="header-actions">
        <a href="dashboard.php" class="btn-outline">
          <i class="fa-solid fa-arrow-left"></i> Dashboard
        </a>
        <a href="meals.php" class="btn-outline">
          <i class="fa-solid fa-list"></i> Manage Meals
        </a>
      </div>
    </header>

    <div class="form-container">
      <?php if (!empty($message)): ?>
        <div class="alert-error">
          <i class="fa-solid fa-circle-exclamation"></i>
          <span><?php echo htmlspecialchars($message); ?></span>
        </div>
      <?php endif; ?>

      <div class="meal-form-card">
        <h2 class="card-section-title">Meal Details</h2>
        <p class="card-section-sub">Fill in the meal information below before saving to the database.</p>

        <form id="addMealForm" method="POST" enctype="multipart/form-data">
          <input type="hidden" name="add_meal" value="1">
          <div class="form-grid">
            <div class="form-group">
              <label for="title">Meal Title</label>
              <input type="text" id="title" name="title" class="form-control" required placeholder="e.g. Keto Breakfast">
            </div>

            <div class="form-group">
              <label for="goal">Goal</label>
              <select id="goal" name="goal" class="form-select">
                <option value="Weight Loss">Weight Loss</option>
                <option value="Muscle Building">Muscle Building</option>
                <option value="Balanced">Balanced</option>
              </select>
            </div>

            <div class="form-group">
              <label for="calories">Calories (kcal)</label>
              <input type="number" id="calories" name="calories" class="form-control" min="1" required placeholder="e.g. 357">
            </div>

            <div class="form-group">
              <label for="photo">Meal Photo (Up to 10 MB)</label>
              <div class="photo-upload-box">
                <input type="file" id="photo" name="photo" accept="image/*">
                <span class="field-hint">Supported: JPG, PNG, WEBP, GIF (up to 10 MB). Large photos are auto-optimized if needed.</span>
                <div class="photo-preview-wrap" id="photoPreviewWrap">
                  <img id="photoPreviewImg" src="" alt="Preview">
                  <div class="photo-preview-meta">
                    <strong id="photoFileName">Selected photo</strong>
                    <span id="photoFileMeta">Ready to upload</span>
                  </div>
                </div>
              </div>
            </div>

            <div class="form-group full-width">
              <label for="description">Description</label>
              <textarea id="description" name="description" class="form-textarea" rows="4" placeholder="Describe the ingredients, portion notes, or nutritional highlights..."></textarea>
            </div>
          </div>

          <div class="form-actions">
            <a href="meals.php" class="btn-cancel-link">Cancel</a>
            <button type="submit" id="saveMealBtn" class="btn-save-meal">
              <i class="fa-solid fa-check"></i> Save Meal Plan
            </button>
          </div>
        </form>
      </div>
    </div>
  </main>
</div>

<script>
const MAX_BYTES = 10 * 1024 * 1024; // 10 MB
const TARGET_UPLOAD_BYTES = 1.5 * 1024 * 1024; // ~1.5 MB safe threshold for strict hosts

const formEl = document.getElementById('addMealForm');
const saveBtn = document.getElementById('saveMealBtn');
const photoInput = document.getElementById('photo');
const previewWrap = document.getElementById('photoPreviewWrap');
const previewImg = document.getElementById('photoPreviewImg');
const previewName = document.getElementById('photoFileName');
const previewMeta = document.getElementById('photoFileMeta');

function formatSize(bytes) {
  if (!bytes || bytes <= 0) return '0 KB';
  if (bytes < 1024 * 1024) return (bytes / 1024).toFixed(1) + ' KB';
  return (bytes / (1024 * 1024)).toFixed(2) + ' MB';
}

function optimizeImageIfNeeded(file) {
  return new Promise((resolve) => {
    if (!file || !file.type || !file.type.startsWith('image/') || file.type === 'image/gif') {
      resolve(file);
      return;
    }

    if (file.size <= TARGET_UPLOAD_BYTES) {
      resolve(file);
      return;
    }

    const img = new Image();
    const reader = new FileReader();

    reader.onload = (e) => {
      img.onload = () => {
        const maxDim = 1600;
        let width = img.width;
        let height = img.height;

        if (width > maxDim || height > maxDim) {
          if (width >= height) {
            height = Math.round((height * maxDim) / width);
            width = maxDim;
          } else {
            width = Math.round((width * maxDim) / height);
            height = maxDim;
          }
        }

        const canvas = document.createElement('canvas');
        canvas.width = width;
        canvas.height = height;
        const ctx = canvas.getContext('2d');
        if (!ctx) {
          resolve(file);
          return;
        }
        ctx.drawImage(img, 0, 0, width, height);

        const mime = file.type === 'image/png' ? 'image/jpeg' : file.type;
        canvas.toBlob((blob) => {
          if (!blob || blob.size >= file.size) {
            resolve(file);
            return;
          }
          const baseName = file.name.replace(/\.[^.]+$/, '');
          const newExt = mime === 'image/webp' ? 'webp' : 'jpg';
          const optimizedFile = new File([blob], `${baseName}.${newExt}`, {
            type: mime,
            lastModified: Date.now(),
          });
          resolve(optimizedFile);
        }, mime, 0.82);
      };
      img.onerror = () => resolve(file);
      img.src = e.target.result;
    };

    reader.onerror = () => resolve(file);
    reader.readAsDataURL(file);
  });
}

if (photoInput) {
  photoInput.addEventListener('change', function() {
    const file = this.files && this.files[0];
    if (!file) {
      previewWrap.classList.remove('active');
      previewImg.src = '';
      return;
    }

    if (file.size > MAX_BYTES) {
      alert('Ang napiling larawan ay lampas sa 10 MB limit.');
      this.value = '';
      previewWrap.classList.remove('active');
      previewImg.src = '';
      return;
    }

    previewName.textContent = file.name;
    previewMeta.textContent = `Size: ${formatSize(file.size)} · Ready to upload`;

    const reader = new FileReader();
    reader.onload = function(e) {
      previewImg.src = e.target.result;
      previewWrap.classList.add('active');
    };
    reader.readAsDataURL(file);
  });
}

if (formEl) {
  formEl.addEventListener('submit', async function(e) {
    const file = photoInput && photoInput.files && photoInput.files[0];
    if (!file) return;

    if (file.size > MAX_BYTES) {
      e.preventDefault();
      alert('Ang napiling larawan ay lampas sa 10 MB limit.');
      return;
    }

    if (file.size > TARGET_UPLOAD_BYTES) {
      e.preventDefault();
      if (saveBtn) {
        saveBtn.disabled = true;
        saveBtn.innerHTML = '<i class="fa-solid fa-spinner fa-spin"></i> Preparing Photo...';
      }

      const processedFile = await optimizeImageIfNeeded(file);
      const dt = new DataTransfer();
      dt.items.add(processedFile);
      photoInput.files = dt.files;

      formEl.submit();
    }
  });
}
</script>
</body>
</html>