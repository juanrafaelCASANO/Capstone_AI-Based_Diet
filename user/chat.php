<?php
session_start();
require_once '../config.php';

if (!isset($_SESSION['user_id'])) {
    header("Location: ../auth/login.php");
    exit;
}

$nonce = $csp_nonce ?? (defined('CSP_NONCE') ? CSP_NONCE : base64_encode(random_bytes(16)));
$user_id = (int)$_SESSION['user_id'];
$nutritionist_id = isset($_GET['nutritionist_id']) ? (int)$_GET['nutritionist_id'] : 0;

if ($nutritionist_id <= 0) {
    header("Location: user_inbox.php");
    exit;
}

$report_msg = "";
$report_error = "";

// Handle Report Submission with Supabase Storage Bucket Upload
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['submit_report'])) {
    $category = trim((string)($_POST['category'] ?? ''));
    $reason = trim((string)($_POST['reason'] ?? ''));
    $uploaded_files = [];

    if (isset($_FILES['attachments']) && !empty($_FILES['attachments']['name'][0])) {
        $file_count = count($_FILES['attachments']['name']);

        // Supabase Credentials
        $supabaseUrl = getenv('SUPABASE_URL') ?: 'YOUR_SUPABASE_URL';
        $supabaseKey = getenv('SUPABASE_SERVICE_KEY') ?: (getenv('SUPABASE_KEY') ?: 'YOUR_SUPABASE_KEY');
        $bucketName = 'nutritionist-files'; // Ang iyong Supabase bucket

        for ($i = 0; $i < $file_count; $i++) {
            if ($_FILES['attachments']['error'][$i] === UPLOAD_ERR_OK) {
                $fileTmpPath = $_FILES['attachments']['tmp_name'][$i];
                $fileName = $_FILES['attachments']['name'][$i];
                $fileType = $_FILES['attachments']['type'][$i] ?: 'application/octet-stream';
                $file_extension = strtolower(pathinfo($fileName, PATHINFO_EXTENSION));

                $allowed_extensions = ['jpg', 'jpeg', 'png', 'gif', 'pdf', 'webp'];
                if (in_array($file_extension, $allowed_extensions, true)) {
                    // Unique filename para sa Supabase storage
                    $remote_filename = 'report_' . $user_id . '_' . time() . '_' . mt_rand(1000, 9999) . '.' . $file_extension;

                    $url = rtrim($supabaseUrl, '/') . "/storage/v1/object/$bucketName/$remote_filename";
                    $fileData = file_get_contents($fileTmpPath);

                    $headers = [
                        "Authorization: Bearer $supabaseKey",
                        "Content-Type: $fileType",
                        "x-upsert: true"
                    ];

                    $ch = curl_init();
                    curl_setopt($ch, CURLOPT_URL, $url);
                    curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
                    curl_setopt($ch, CURLOPT_CUSTOMREQUEST, "POST");
                    curl_setopt($ch, CURLOPT_POSTFIELDS, $fileData);
                    curl_setopt($ch, CURLOPT_HTTPHEADER, $headers);

                    curl_exec($ch);
                    $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
                    curl_close($ch);

                    if ($httpCode === 200 || $httpCode === 201) {
                        // Kunin ang Public URL para diretsong mabasa sa admin panel
                        $publicUrl = rtrim($supabaseUrl, '/') . "/storage/v1/object/public/$bucketName/$remote_filename";
                        $uploaded_files[] = $publicUrl;
                    }
                }
            }
        }
    }

    if ($category === '' || $reason === '') {
        $report_error = "Please select a category and provide a reason for the report.";
    } else {
        try {
            $attachment_json = !empty($uploaded_files) ? json_encode($uploaded_files) : null;

            $rep_stmt = $conn->prepare("INSERT INTO nutritionist_reports (user_id, nutritionist_id, category, reason, attachment, status) VALUES (?, ?, ?, ?, ?, 'pending')");
            $rep_stmt->execute([$user_id, $nutritionist_id, $category, $reason, $attachment_json]);
            $report_msg = "Your report has been successfully submitted to the administrator for review.";
        } catch (Exception $e) {
            error_log("user/chat.php report error: " . $e->getMessage());
            $report_error = "Failed to submit report. Please try again.";
        }
    }
}

// Get user latitude and longitude
$user_lat = 14.3498;
$user_lng = 121.0794;
try {
    $user_loc_stmt = $conn->prepare("SELECT latitude, longitude FROM users WHERE id = ? LIMIT 1");
    $user_loc_stmt->execute([$user_id]);
    $user_data = $user_loc_stmt->fetch(PDO::FETCH_ASSOC);
    if ($user_data && !empty($user_data['latitude']) && !empty($user_data['longitude'])) {
        $user_lat = floatval($user_data['latitude']);
        $user_lng = floatval($user_data['longitude']);
    }
} catch (Exception $e) {
    // Fallback coordinates
}

// Get specific nutritionist information including availability status, last_active_at, and coordinates
$nutri_stmt = $conn->prepare("
    SELECT n.id, n.fullname, n.email, n.profile_pic, n.address, 
           n.experience, n.latitude, n.longitude, n.availability_status, n.last_active_at,
           p.specialty AS specialization 
    FROM nutritionist n
    LEFT JOIN nutritionists_profile p ON n.fullname = p.name
    WHERE n.id = ? AND (n.status = 'active' OR n.status = 'approved' OR n.status IS NULL)
");
$nutri_stmt->execute([$nutritionist_id]);
$nutri = $nutri_stmt->fetch(PDO::FETCH_ASSOC);

if (!$nutri) {
    header("Location: user_inbox.php");
    exit;
}

function getInitials($name) {
    $words = preg_split('/\s+/', trim((string)$name), -1, PREG_SPLIT_NO_EMPTY);
    if (count($words) >= 2) {
        return strtoupper(substr($words[0], 0, 1) . substr(end($words), 0, 1));
    }
    return strtoupper(substr((string)$name, 0, 2));
}

function calculateDistance($lat1, $lon1, $lat2, $lon2) {
    if (!$lat1 || !$lon1 || !$lat2 || !$lon2) return 999999;
    $earthRadius = 6371;
    $dLat = deg2rad($lat2 - $lat1);
    $dLon = deg2rad($lon2 - $lon1);
    $a = sin($dLat / 2) * sin($dLat / 2) + cos(deg2rad($lat1)) * cos(deg2rad($lat2)) * sin($dLon / 2) * sin($dLon / 2);
    $c = 2 * atan2(sqrt($a), sqrt(1 - $a));
    return $earthRadius * $c;
}

$distance_val = calculateDistance($user_lat, $user_lng, $nutri['latitude'], $nutri['longitude']);
$dist_label = "";
if ($distance_val < 999999) {
    if ($distance_val < 1) {
        $dist_label = round($distance_val * 1000) . " m away";
    } else {
        $dist_label = round($distance_val, 1) . " km away";
    }
}

$unread_count = 0;
try {
    $count_stmt = $conn->prepare("SELECT COUNT(*) AS total FROM messages WHERE receiver_id = ? AND status = 0");
    $count_stmt->execute([$user_id]);
    $row = $count_stmt->fetch(PDO::FETCH_ASSOC);
    if ($row) {
        $unread_count = (int)$row['total'];
    }
} catch (Exception $e) {
    $unread_count = 0;
}

$last_active = $nutri['last_active_at'] ?? null;
$status_text = "Offline";
$dot_color = "#94a3b8";

if ($last_active) {
    $time_diff = time() - strtotime($last_active);
    if ($time_diff < 180) {
        $status_text = "Active";
        $dot_color = "#10b981";
    } elseif ($time_diff < 3600) {
        $mins = round($time_diff / 60);
        $status_text = "Active {$mins}m ago";
        $dot_color = "#f59e0b";
    } elseif ($time_diff < 86400) {
        $hours = round($time_diff / 3600);
        $status_text = "Active {$hours}h ago";
        $dot_color = "#94a3b8";
    } else {
        $days = round($time_diff / 86400);
        $status_text = "Active {$days}d ago";
        $dot_color = "#94a3b8";
    }
}

$nutriLatVal = floatval($nutri['latitude'] ?? 14.3498);
$nutriLngVal = floatval($nutri['longitude'] ?? 121.0794);
?>
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<title>AI-Based Diet &amp; Nutritional Planner - Nutritionist Chat</title>
<link rel="icon" href="data:image/svg+xml,<svg xmlns=%22http://www.w3.org/2000/svg%22 viewBox=%220 0 100 100%22><text y=%22.9em%22 font-size=%2290%22>🥗</text></svg>">
<link href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.5.0/css/all.min.css" rel="stylesheet">
<link rel="stylesheet" href="https://unpkg.com/leaflet@1.9.3/dist/leaflet.css" />

<style nonce="<?= htmlspecialchars($nonce, ENT_QUOTES, 'UTF-8') ?>">
:root {
  --navy: #173b32;
  --navy-2: #123027;
  --green: #3b8f63;
  --green-soft: #e8f5ed;
  --cream: #f7faf6;
  --card: #fff;
  --text: #193028;
  --muted: #6c7b75;
  --border: #e3ebe6;
  --shadow: 0 10px 30px rgba(27, 61, 48, 0.08);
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
  font-family: Inter, ui-sans-serif, system-ui, -apple-system, BlinkMacSystemFont, "Segoe UI", Arial, sans-serif;
}

body {
  background: var(--cream);
  color: var(--text);
}

button,
input,
select,
textarea {
  font: inherit;
}

button {
  cursor: pointer;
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
  background: linear-gradient(180deg, var(--navy), var(--navy-2));
  color: #fff;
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
  font-size: 23px;
}

.brand strong {
  display: block;
  font-size: 17px;
}

.brand span {
  display: block;
  color: #b9d5ca;
  font-size: 12px;
  margin-top: 2px;
}

.nav-label {
  padding: 0 12px 8px;
  color: #9fc2b4;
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
  text-decoration: none;
  padding: 13px 12px;
  border-radius: 12px;
  color: #d9ebe4;
  font-size: 14px;
  font-weight: 650;
  transition: background 0.2s, transform 0.2s;
  position: relative;
}

.nav a:hover {
  background: rgba(255, 255, 255, 0.09);
  transform: translateX(2px);
}

.nav a.active {
  background: rgba(255, 255, 255, 0.14);
  color: #fff;
}

.nav-icon {
  width: 24px;
  text-align: center;
  font-size: 17px;
}

.nav-badge {
  margin-left: auto;
  background: var(--danger);
  color: #fff;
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
  text-decoration: none;
  padding: 13px 12px;
  border-radius: 12px;
  color: #f8d7da !important;
  font-size: 14px;
  font-weight: 650;
  transition: background 0.2s, transform 0.2s;
}

.sidebar-bottom a.logout:hover {
  background: rgba(220, 53, 69, 0.2);
  transform: translateX(2px);
}

.logout-modal-overlay {
  position: fixed;
  inset: 0;
  background: rgba(23, 59, 50, 0.5);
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
  transform: scale(0.85);
  transition: transform 0.25s cubic-bezier(0.175, 0.885, 0.32, 1.275);
}

.logout-modal-overlay.active .logout-modal-card {
  transform: scale(1);
}

.logout-modal-icon {
  width: 56px;
  height: 56px;
  background: #fff3f1;
  color: #b42318;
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
  transition: background 0.2s;
}

.btn-modal-cancel:hover {
  background: var(--green-soft);
}

.btn-modal-logout {
  flex: 1;
  height: 44px;
  background: #b42318;
  color: #ffffff;
  border: none;
  border-radius: 12px;
  font-weight: 650;
  font-size: 14px;
  display: inline-flex;
  align-items: center;
  justify-content: center;
  text-decoration: none;
  transition: background 0.2s, transform 0.2s;
}

.btn-modal-logout:hover {
  background: #901c12;
  transform: translateY(-1px);
}

.main {
  min-width: 0;
  flex: 1;
  padding: 26px clamp(15px, 4vw, 48px) 40px;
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
  background: #fff;
  width: 44px;
  height: 44px;
  border-radius: 12px;
  color: var(--text);
  font-size: 19px;
}

.eyebrow {
  font-size: 12px;
  font-weight: 800;
  color: var(--green);
  text-transform: uppercase;
  letter-spacing: 0.1em;
}

.topbar h1 {
  font-size: clamp(25px, 3vw, 34px);
  line-height: 1.15;
  margin: 5px 0 0;
  letter-spacing: -0.7px;
}

.profile {
  display: flex;
  align-items: center;
  gap: 10px;
  padding: 7px 11px 7px 7px;
  background: #fff;
  border: 1px solid var(--border);
  border-radius: 999px;
  text-decoration: none;
  transition: border-color 0.2s, box-shadow 0.2s;
}

.profile:hover {
  border-color: #b9d5ca;
  box-shadow: 0 4px 12px rgba(27, 61, 48, 0.06);
}

.avatar-top {
  width: 34px;
  height: 34px;
  border-radius: 50%;
  display: grid;
  place-items: center;
  background: var(--green-soft);
  color: var(--green);
  font-weight: 800;
}

.profile-name {
  font-size: 13px;
  font-weight: 700;
}

.chat-layout {
  width: min(1150px, 100%);
  margin: 0 auto;
  display: grid;
  grid-template-columns: minmax(0, 1fr) 320px;
  gap: 18px;
  min-height: calc(100vh - 125px);
}

.chat-container {
  min-width: 0;
  height: min(700px, calc(100vh - 125px));
  min-height: 520px;
  display: flex;
  flex-direction: column;
  background: #fff;
  border: 1px solid var(--border);
  border-radius: 22px;
  box-shadow: var(--shadow);
  overflow: hidden;
}

.chat-header {
  padding: 16px 19px;
  background: #fff;
  border-bottom: 1px solid var(--border);
  display: flex;
  align-items: center;
  justify-content: space-between;
  gap: 12px;
}

.chat-title {
  display: flex;
  align-items: center;
  gap: 11px;
  min-width: 0;
}

.chat-title-icon {
  width: 40px;
  height: 40px;
  border-radius: 12px;
  background: var(--green-soft);
  display: grid;
  place-items: center;
  font-size: 19px;
}

.chat-title strong {
  display: block;
  font-size: 15px;
}

.chat-title span {
  display: block;
  color: var(--muted);
  font-size: 11px;
  margin-top: 2px;
}

.chat-header-right {
  display: flex;
  align-items: center;
  gap: 12px;
}

.status {
  display: inline-flex;
  align-items: center;
  gap: 6px;
  font-size: 11px;
  font-weight: 750;
  white-space: nowrap;
}

.status-dot {
  width: 7px;
  height: 7px;
  border-radius: 50%;
}

.info-card {
  background: #fff;
  border: 1px solid var(--border);
  border-radius: 20px;
  padding: 20px;
  height: max-content;
  box-shadow: 0 5px 18px rgba(27, 61, 48, 0.04);
  display: flex;
  flex-direction: column;
  gap: 16px;
}

.back-inbox-btn,
.report-nutri-btn,
.view-location-btn {
  display: inline-flex;
  align-items: center;
  justify-content: center;
  gap: 6px;
  width: 100%;
  padding: 10px 12px;
  border-radius: 11px;
  font-size: 13px;
  font-weight: 700;
  cursor: pointer;
  transition: 0.2s;
  text-decoration: none;
}

.back-inbox-btn {
  background: var(--green-soft);
  color: var(--green);
  border: 1px solid #c9ebd8;
  margin-bottom: 2px;
}

.back-inbox-btn:hover {
  background: #d4f2e1;
  transform: translateY(-1px);
}

.view-location-btn {
  background: #f0fdf4;
  color: #08734a;
  border: 1px solid #bbf7d0;
  margin-top: 4px;
}

.view-location-btn:hover {
  background: #dcfce7;
  transform: translateY(-1px);
}

.report-nutri-btn {
  background: #fef2f2;
  color: #dc2626;
  border: 1px solid #fecaca;
  margin-top: 2px;
}

.report-nutri-btn:hover {
  background: #fee2e2;
  transform: translateY(-1px);
}

.nutritionist-profile-display {
  display: flex;
  flex-direction: column;
  align-items: center;
  text-align: center;
  padding-top: 4px;
}

.profile-img-container {
  width: 84px;
  height: 84px;
  border-radius: 50%;
  overflow: hidden;
  border: 3px solid var(--green-soft);
  background: var(--green-soft);
  color: var(--green);
  margin-bottom: 10px;
  display: grid;
  place-items: center;
  box-shadow: 0 4px 12px rgba(0, 0, 0, 0.06);
  font-size: 26px;
  font-weight: 700;
}

.profile-img-container img {
  width: 100%;
  height: 100%;
  object-fit: cover;
}

.nutritionist-name {
  font-size: 16px;
  font-weight: 700;
  color: var(--text);
  margin: 0 0 10px;
}

.distance-badge-profile {
  font-size: 11px;
  font-weight: 700;
  background: #e2f0e9;
  color: #08734a;
  padding: 4px 10px;
  border-radius: 8px;
  display: inline-flex;
  align-items: center;
  gap: 6px;
  margin-bottom: 14px;
}

.details-grid {
  width: 100%;
  display: grid;
  grid-template-columns: 1fr 1fr;
  gap: 8px;
  margin-bottom: 4px;
  text-align: left;
}

.detail-item {
  background: #f8faf8;
  border: 1px solid var(--border);
  padding: 8px 10px;
  border-radius: 10px;
}

.detail-item span {
  display: block;
  font-size: 10px;
  color: var(--muted);
  font-weight: 700;
  text-transform: uppercase;
}

.detail-item strong {
  display: block;
  font-size: 12px;
  color: var(--text);
  margin-top: 2px;
  white-space: nowrap;
  overflow: hidden;
  text-overflow: ellipsis;
}

.chat-body {
  flex: 1;
  min-height: 0;
  padding: 18px;
  overflow-y: auto;
  background: #f2f6f3;
  display: flex;
  flex-direction: column;
  gap: 2px;
  scroll-behavior: smooth;
}

.chat-body:empty:before {
  content: "No messages yet. Start a conversation below.";
  margin: auto;
  color: #83918b;
  font-size: 13px;
  text-align: center;
}

.message {
  max-width: min(76%, 520px);
  margin: 6px 0;
  padding: 11px 14px;
  border-radius: 16px;
  word-wrap: break-word;
  line-height: 1.5;
  font-size: 13px;
}

.user-msg {
  background: var(--green);
  color: #fff;
  align-self: flex-end;
  border-bottom-right-radius: 4px;
  box-shadow: 0 4px 10px rgba(59, 143, 99, 0.12);
}

.nutritionist-msg {
  background: #fff;
  color: var(--text);
  align-self: flex-start;
  border: 1px solid var(--border);
  border-bottom-left-radius: 4px;
  box-shadow: 0 2px 6px rgba(27, 61, 48, 0.04);
}

.chat-footer {
  padding: 12px;
  border-top: 1px solid var(--border);
  background: #fff;
  display: flex;
  align-items: center;
  gap: 8px;
}

.chat-footer input[type=text] {
  flex: 1;
  min-width: 0;
  min-height: 46px;
  padding: 0 15px;
  border-radius: 13px;
  border: 1px solid var(--border);
  outline: none;
  background: #f9fbfa;
  color: var(--text);
  font-size: 14px;
}

.chat-footer input[type=text]:focus {
  border-color: var(--green);
  box-shadow: 0 0 0 3px rgba(59, 143, 99, 0.12);
  background: #fff;
}

.chat-footer button {
  min-width: 82px;
  min-height: 46px;
  padding: 0 16px;
  border: 0;
  border-radius: 13px;
  background: var(--green);
  color: #fff;
  font-weight: 750;
  transition: 0.2s;
}

.chat-footer button:hover {
  transform: translateY(-1px);
  box-shadow: 0 7px 16px rgba(59, 143, 99, 0.18);
}

.chat-footer button:disabled {
  opacity: 0.6;
  cursor: not-allowed;
  transform: none;
  box-shadow: none;
}

.modal-overlay {
  position: fixed;
  inset: 0;
  background: rgba(15, 23, 42, 0.55);
  backdrop-filter: blur(4px);
  display: flex;
  align-items: center;
  justify-content: center;
  z-index: 9999;
  opacity: 0;
  visibility: hidden;
  transition: opacity 0.25s ease, visibility 0.25s ease;
}

.modal-overlay.active {
  opacity: 1;
  visibility: visible;
}

.modal-card {
  background: #ffffff;
  width: 90%;
  max-width: 480px;
  border-radius: 20px;
  padding: 28px;
  box-shadow: 0 25px 50px rgba(0, 0, 0, 0.25);
  transform: scale(0.85);
  transition: transform 0.25s cubic-bezier(0.175, 0.885, 0.32, 1.275);
  text-align: left;
}

.modal-overlay.active .modal-card {
  transform: scale(1);
}

.modal-header {
  display: flex;
  align-items: center;
  justify-content: space-between;
  margin-bottom: 16px;
}

.modal-header h3 {
  font-size: 18px;
  font-weight: 800;
  color: var(--text);
  margin: 0;
}

.close-modal-btn {
  background: none;
  border: none;
  font-size: 18px;
  cursor: pointer;
  color: var(--muted);
}

.modal-address-note {
  margin-bottom: 12px;
  font-size: 13px;
  color: var(--muted);
}

.modal-address-icon {
  color: var(--green);
}

.modal-form-group {
  margin-bottom: 14px;
}

.modal-form-group label {
  display: block;
  font-size: 12px;
  font-weight: 700;
  color: var(--muted);
  text-transform: uppercase;
  margin-bottom: 6px;
}

.modal-form-group select,
.modal-form-group textarea,
.modal-form-group input[type=file] {
  width: 100%;
  padding: 11px 14px;
  border: 1px solid var(--border);
  border-radius: 10px;
  outline: none;
  font-size: 14px;
  color: var(--text);
  background: #f9fbfa;
}

.modal-form-group select:focus,
.modal-form-group textarea:focus {
  border-color: var(--green);
  background: #fff;
}

.modal-form-group textarea {
  resize: vertical;
  min-height: 80px;
}

.modal-form-group input[type=file] {
  padding: 9px;
  cursor: pointer;
  background: #fff;
}

.modal-help-text {
  font-size: 11px;
  color: var(--muted);
  display: block;
  margin-top: 4px;
}

.btn-submit-report {
  width: 100%;
  height: 46px;
  background: #dc2626;
  color: #fff;
  border: none;
  border-radius: 10px;
  font-weight: 700;
  font-size: 14px;
  cursor: pointer;
  transition: background 0.2s;
  box-shadow: 0 4px 12px rgba(220, 38, 38, 0.2);
}

.btn-submit-report:hover {
  background: #b91c1c;
}

.alert-box-success {
  background: #dcfce7;
  color: #15803d;
  padding: 12px;
  border-radius: 10px;
  font-size: 13px;
  margin-bottom: 16px;
  font-weight: 600;
}

.alert-box-error {
  background: #fee2e2;
  color: #991b1b;
  padding: 12px;
  border-radius: 10px;
  font-size: 13px;
  margin-bottom: 16px;
  font-weight: 600;
}

.map-modal-box {
  max-width: 650px !important;
}

#nutritionist-map-container {
  width: 100%;
  height: 350px;
  border-radius: 14px;
  border: 1px solid var(--border);
}

.overlay {
  display: none;
}

@media (max-width: 900px) {
  .sidebar {
    width: 240px;
    flex-basis: 240px;
  }

  .chat-layout {
    grid-template-columns: 1fr;
  }

  .info-card {
    order: -1;
  }

  .chat-container {
    height: calc(100vh - 125px);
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
    transform: translateX(-105%);
    box-shadow: 20px 0 40px rgba(0, 0, 0, 0.16);
  }

  .sidebar.open {
    transform: translateX(0);
  }

  .overlay {
    position: fixed;
    inset: 0;
    background: rgba(12, 28, 22, 0.42);
    z-index: 15;
  }

  .overlay.show {
    display: block;
  }

  .main {
    padding: 16px 14px 24px;
  }

  .menu-btn {
    display: grid;
    place-items: center;
  }

  .profile-name {
    display: none;
  }

  .topbar {
    margin-bottom: 15px;
  }

  .chat-layout {
    min-height: calc(100vh - 105px);
  }

  .chat-container {
    height: calc(100vh - 105px);
    min-height: 480px;
    border-radius: 18px;
  }

  .chat-body {
    padding: 13px;
  }

  .message {
    max-width: 87%;
  }
}
</style>
</head>

<body>
<div class="app">
  <div class="overlay" id="overlay" aria-hidden="true"></div>

  <aside class="sidebar" id="sidebar" aria-label="Main navigation">
    <div class="brand">
      <div class="brand-icon">🥗</div>
      <div><strong>AI Diet Planner</strong><span>Personal nutrition assistant</span></div>
    </div>

    <div class="nav-label">Menu</div>
    <nav class="nav">
      <a href="dashboard.php"><span class="nav-icon">⌂</span>Dashboard</a>
      <a href="generate_weekly.php"><span class="nav-icon">▦</span>Weekly Meal Plan</a>
      <a href="leaderboard.php"><span class="nav-icon">🏆</span>Leaderboard</a>
      <a href="user_inbox.php" class="active">
        <span class="nav-icon">📥</span>Inbox
        <?php if ($unread_count > 0): ?>
          <span class="nav-badge" id="sidebar-badge"><?php echo $unread_count; ?></span>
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
          <div class="eyebrow">Nutrition Support</div>
          <h1>Nutritionist Chat</h1>
        </div>
      </div>
      <a class="profile" href="profile.php" title="View &amp; Edit Profile">
        <div class="avatar-top">💬</div>
        <span class="profile-name">Live Chat</span>
      </a>
    </header>

    <section class="chat-layout">
      <section class="chat-container" aria-label="Nutritionist chat">
        <header class="chat-header">
          <div class="chat-title">
            <div class="chat-title-icon">💬</div>
            <div>
              <strong>Chat with <?php echo htmlspecialchars((string)$nutri['fullname'], ENT_QUOTES, 'UTF-8'); ?></strong>
              <span>Verified Nutritionist</span>
            </div>
          </div>
          <div class="chat-header-right">
            <div class="status">
              <span class="status-dot" id="nutriStatusDot" data-color="<?php echo htmlspecialchars($dot_color, ENT_QUOTES, 'UTF-8'); ?>"></span>
              <?php echo htmlspecialchars($status_text, ENT_QUOTES, 'UTF-8'); ?>
            </div>
          </div>
        </header>

        <div class="chat-body" id="chat-box" aria-live="polite"></div>

        <div class="chat-footer">
          <input type="text" id="message" placeholder="Type your message..." autocomplete="off" aria-label="Message">
          <button id="send" type="button">Send</button>
        </div>
      </section>

      <aside class="info-card">
        <a href="user_inbox.php" class="back-inbox-btn">
          <i class="fa-solid fa-arrow-left"></i> Back to Inbox
        </a>

        <div class="nutritionist-profile-display">
          <div class="profile-img-container" id="display-pic-box">
            <?php if (!empty($nutri['profile_pic']) && $nutri['profile_pic'] !== 'default_avatar.png' && file_exists("../uploads/profile_pics/" . basename((string)$nutri['profile_pic']))): ?>
              <?php
                $filename = basename(trim((string)$nutri['profile_pic']));
                $imgSrc = '../uploads/profile_pics/' . $filename;
              ?>
              <img src="<?php echo htmlspecialchars($imgSrc, ENT_QUOTES, 'UTF-8'); ?>" alt="<?php echo htmlspecialchars((string)$nutri['fullname'], ENT_QUOTES, 'UTF-8'); ?>">
            <?php else: ?>
              <?php echo htmlspecialchars(getInitials($nutri['fullname']), ENT_QUOTES, 'UTF-8'); ?>
            <?php endif; ?>
          </div>
          <h3 class="nutritionist-name"><?php echo htmlspecialchars((string)$nutri['fullname'], ENT_QUOTES, 'UTF-8'); ?></h3>

          <?php if (!empty($dist_label)): ?>
            <div class="distance-badge-profile">
              <i class="fa-solid fa-location-dot"></i> <?php echo htmlspecialchars($dist_label, ENT_QUOTES, 'UTF-8'); ?>
            </div>
          <?php endif; ?>

          <div class="details-grid">
            <div class="detail-item">
              <span>Experience</span>
              <strong><?php echo htmlspecialchars(!empty($nutri['experience']) ? $nutri['experience'] : 'N/A', ENT_QUOTES, 'UTF-8'); ?></strong>
            </div>
            <div class="detail-item">
              <span>Specialization</span>
              <strong><?php echo htmlspecialchars(!empty($nutri['specialization']) ? $nutri['specialization'] : 'Clinical Nutrition', ENT_QUOTES, 'UTF-8'); ?></strong>
            </div>
          </div>
        </div>

        <button type="button" class="view-location-btn" id="openMapModalBtn">
          <i class="fa-solid fa-map-location-dot"></i> View Location
        </button>

        <!-- <button type="button" class="report-nutri-btn" id="openReportModalBtn">
          <i class="fa-solid fa-triangle-exclamation"></i> Report Nutritionist
        </button> -->
      </aside>
    </section>
  </main>
</div>

<!-- MAP MODAL -->
<div id="mapModal" class="modal-overlay">
  <div class="modal-card map-modal-box">
    <div class="modal-header">
      <h3>Nutritionist Location</h3>
      <button type="button" class="close-modal-btn" id="closeMapModalBtn" aria-label="Close map modal"><i class="fa-solid fa-xmark"></i></button>
    </div>
    <div class="modal-address-note">
      <i class="fa-solid fa-location-dot modal-address-icon"></i> <strong>Address:</strong> <?php echo htmlspecialchars((string)($nutri['address'] ?? 'Location not specified'), ENT_QUOTES, 'UTF-8'); ?>
    </div>
    <div id="nutritionist-map-container"></div>
  </div>
</div>

<!-- REPORT MODAL -->
<div id="reportModal" class="modal-overlay">
  <div class="modal-card">
    <div class="modal-header">
      <h3>Report Nutritionist</h3>
      <button type="button" class="close-modal-btn" id="closeReportModalBtn" aria-label="Close report modal"><i class="fa-solid fa-xmark"></i></button>
    </div>

    <?php if (!empty($report_msg)): ?>
      <div class="alert-box-success"><i class="fa-solid fa-circle-check"></i> <?php echo htmlspecialchars($report_msg, ENT_QUOTES, 'UTF-8'); ?></div>
    <?php endif; ?>
    <?php if (!empty($report_error)): ?>
      <div class="alert-box-error"><i class="fa-solid fa-triangle-exclamation"></i> <?php echo htmlspecialchars($report_error, ENT_QUOTES, 'UTF-8'); ?></div>
    <?php endif; ?>

    <form method="POST" enctype="multipart/form-data">
      <div class="modal-form-group">
        <label for="reportCategory">Violation Category</label>
        <select id="reportCategory" name="category" required>
          <option value="">Select a reason...</option>
          <option value="Inappropriate behavior or language">Inappropriate behavior or language</option>
          <option value="Medical misinformation or unsafe advice">Medical misinformation or unsafe advice</option>
          <option value="Unprofessional conduct">Unprofessional conduct</option>
          <option value="Others">Others</option>
        </select>
      </div>

      <div class="modal-form-group">
        <label for="reportReason">Detailed Explanation</label>
        <textarea id="reportReason" name="reason" placeholder="Describe the issue or violation in detail..." required></textarea>
      </div>

      <div class="modal-form-group">
        <label for="reportAttachments">Attach Supporting Files (Screenshots / Documents)</label>
        <input id="reportAttachments" type="file" name="attachments[]" multiple accept=".jpg,.jpeg,.png,.gif,.pdf,.webp">
        <small class="modal-help-text">You can select multiple images or PDF files.</small>
      </div>

      <button type="submit" name="submit_report" class="btn-submit-report">Submit Report to Admin</button>
    </form>
  </div>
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

<script src="https://code.jquery.com/jquery-3.6.0.min.js" nonce="<?= htmlspecialchars($nonce, ENT_QUOTES, 'UTF-8') ?>"></script>
<script src="https://unpkg.com/leaflet@1.9.3/dist/leaflet.js" nonce="<?= htmlspecialchars($nonce, ENT_QUOTES, 'UTF-8') ?>"></script>
<script nonce="<?= htmlspecialchars($nonce, ENT_QUOTES, 'UTF-8') ?>">
let nutriMap = null;
let nutriMarker = null;
const nutriLat = <?php echo json_encode($nutriLatVal); ?>;
const nutriLng = <?php echo json_encode($nutriLngVal); ?>;
const nutriName = <?php echo json_encode((string)($nutri['fullname'] ?? 'Nutritionist')); ?>;
const user_id = <?php echo json_encode($user_id); ?>;
const nutritionist_id = <?php echo json_encode($nutritionist_id); ?>;
const shouldOpenReportModal = <?php echo (!empty($report_msg) || !empty($report_error)) ? 'true' : 'false'; ?>;

function openMapModal() {
  document.getElementById('mapModal')?.classList.add('active');
  setTimeout(function () {
    if (!nutriMap) {
      nutriMap = L.map('nutritionist-map-container').setView([nutriLat, nutriLng], 15);
      L.tileLayer('https://api.maptiler.com/maps/streets-v2/{z}/{x}/{y}.png?key=ZkO2ll8wJho8o1zc1Sug', {
        maxZoom: 19,
        attribution: '&copy; MapTiler &copy; OpenStreetMap contributors'
      }).addTo(nutriMap);

      const safeName = $('<div>').text(nutriName).html();
      nutriMarker = L.marker([nutriLat, nutriLng]).addTo(nutriMap)
        .bindPopup('<b>' + safeName + '</b><br>Nutritionist Location')
        .openPopup();
    } else {
      nutriMap.invalidateSize();
      nutriMap.setView([nutriLat, nutriLng], 15);
    }
  }, 250);
}

function closeMapModal() {
  document.getElementById('mapModal')?.classList.remove('active');
}

function showLogoutModal() {
  document.getElementById('logoutModal')?.classList.add('active');
}

function closeLogoutModal() {
  document.getElementById('logoutModal')?.classList.remove('active');
}

function openReportModal() {
  document.getElementById('reportModal')?.classList.add('active');
}

function closeReportModal() {
  document.getElementById('reportModal')?.classList.remove('active');
}

function markMessagesAsRead() {
  if (!nutritionist_id || !user_id) return;
  $.post('mark_read_user.php', { nutritionist_id: nutritionist_id, user_id: user_id }, function (response) {
    if (String(response).trim() === 'success') {
      const badge = $('#sidebar-badge');
      if (badge.length) {
        badge.fadeOut(200, function () { $(this).remove(); });
      }
    }
  });
}

function fetchMessages() {
  if (!nutritionist_id) return;
  $.post('fetch_messages.php', { user_id: user_id, nutritionist_id: nutritionist_id }, function (data) {
    const box = $('#chat-box');
    if (!box.length) return;
    const wasNearBottom = box[0].scrollHeight - box.scrollTop() - box.outerHeight() < 80;
    box.html(data);
    if (wasNearBottom) box.scrollTop(box[0].scrollHeight);
  });
}

function sendMessage() {
  const input = $('#message');
  const send = $('#send');
  const msg = input.val();

  if (msg.trim() !== '' && nutritionist_id) {
    send.prop('disabled', true).text('Sending…');

    $.post('send_message.php', {
      user_id: user_id,
      nutritionist_id: nutritionist_id,
      message: msg
    }, function (response) {
      if (String(response).trim() === 'success') {
        input.val('');
        fetchMessages();
      } else {
        alert('Server returned: ' + response);
      }
    }).fail(function (xhr, status, error) {
      alert('Request Failed: ' + error);
    }).always(function () {
      send.prop('disabled', false).text('Send');
      input.trigger('focus');
    });
  }
}

document.addEventListener('DOMContentLoaded', function () {
  const statusDot = document.getElementById('nutriStatusDot');
  if (statusDot && statusDot.dataset.color) {
    statusDot.style.backgroundColor = statusDot.dataset.color;
  }

  if (shouldOpenReportModal) {
    openReportModal();
  }

  document.getElementById('openMapModalBtn')?.addEventListener('click', openMapModal);
  document.getElementById('closeMapModalBtn')?.addEventListener('click', closeMapModal);
  document.getElementById('mapModal')?.addEventListener('click', function (e) {
    if (e.target === this) closeMapModal();
  });

  document.getElementById('openReportModalBtn')?.addEventListener('click', openReportModal);
  document.getElementById('closeReportModalBtn')?.addEventListener('click', closeReportModal);
  document.getElementById('reportModal')?.addEventListener('click', function (e) {
    if (e.target === this) closeReportModal();
  });

  document.getElementById('logoutTriggerBtn')?.addEventListener('click', function (e) {
    e.preventDefault();
    showLogoutModal();
  });
  document.getElementById('cancelLogoutBtn')?.addEventListener('click', closeLogoutModal);
  document.getElementById('logoutModal')?.addEventListener('click', function (e) {
    if (e.target === this) closeLogoutModal();
  });

  document.addEventListener('keydown', function (e) {
    if (e.key === 'Escape') {
      closeMapModal();
      closeReportModal();
      closeLogoutModal();
    }
  });

  $('#send').on('click', sendMessage);
  $('#message').on('keypress', function (e) {
    if (e.which === 13 && !e.shiftKey) {
      e.preventDefault();
      sendMessage();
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

  markMessagesAsRead();
  setInterval(fetchMessages, 2000);
  fetchMessages();
});
</script>
</body>
</html>
