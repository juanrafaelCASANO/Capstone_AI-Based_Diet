<?php
session_start();
require_once '../config.php';

$nonce = $csp_nonce ?? (defined('CSP_NONCE') ? CSP_NONCE : base64_encode(random_bytes(16)));

if (!isset($_SESSION['user_id'])) {
    header("Location: ../auth/login.php");
    exit;
}

$account_id = (int)$_SESSION['user_id'];
$session_role = strtolower((string)($_SESSION['role'] ?? ''));

function dbTableExists($conn, $tableName) {
    try {
        $stmt = $conn->prepare("SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = CURRENT_SCHEMA() AND table_name = ?");
        $stmt->execute([$tableName]);
        return (int)$stmt->fetchColumn() > 0;
    } catch (Exception $e) {
        return false;
    }
}

function dbTableColumns($conn, $tableName) {
    try {
        $stmt = $conn->prepare("SELECT column_name FROM information_schema.columns WHERE table_schema = CURRENT_SCHEMA() AND table_name = ?");
        $stmt->execute([$tableName]);
        return $stmt->fetchAll(PDO::FETCH_COLUMN);
    } catch (Exception $e) {
        return [];
    }
}

function computeBmiDetails($heightCm, $weightKg) {
    $h = (float)$heightCm;
    $w = (float)$weightKg;
    if ($h <= 0 || $w <= 0) {
        return null;
    }
    $heightM = $h / 100.0;
    $bmi = round($w / ($heightM * $heightM), 1);

    if ($bmi < 18.5) {
        $category = 'Underweight';
        $badgeClass = 'warning';
        $guidance = 'Below standard range; consider nutrient-dense calorie surplus guidance.';
    } elseif ($bmi < 25.0) {
        $category = 'Normal';
        $badgeClass = 'active';
        $guidance = 'Within standard healthy BMI range for general wellness.';
    } elseif ($bmi < 30.0) {
        $category = 'Overweight';
        $badgeClass = 'warning';
        $guidance = 'Above standard range; moderate calorie balance and activity may help.';
    } else {
        $category = 'Obese';
        $badgeClass = 'inactive';
        $guidance = 'Higher BMI range; structured plan and professional guidance recommended.';
    }

    return [
        'bmi' => number_format($bmi, 1, '.', ''),
        'category' => $category,
        'badge_class' => $badgeClass,
        'guidance' => $guidance
    ];
}

function computeGoalDetails($age, $heightCm, $weightKg) {
    $bmiInfo = computeBmiDetails($heightCm, $weightKg);
    if (!$bmiInfo) {
        return [
            'goal_code' => 'maintain',
            'goal_label' => 'Maintain Weight',
            'bmi' => null,
            'category' => ''
        ];
    }

    $bmiVal = (float)$bmiInfo['bmi'];
    $ageVal = max(0, (int)$age);
    $upperNormalThreshold = ($ageVal >= 60) ? 27.0 : 25.0;

    if ($bmiVal < 18.5) {
        $code = 'gain';
        $label = 'Gain Muscle';
    } elseif ($bmiVal >= $upperNormalThreshold) {
        $code = 'lose';
        $label = 'Lose Weight';
    } else {
        $code = 'maintain';
        $label = 'Maintain Weight';
    }

    return [
        'goal_code' => $code,
        'goal_label' => $label,
        'bmi' => $bmiInfo['bmi'],
        'category' => $bmiInfo['category']
    ];
}

function formatGoalText($rawGoal) {
    $g = strtolower(trim((string)$rawGoal));
    if (strpos($g, 'lose') !== false || strpos($g, 'loss') !== false) {
        return 'Lose Weight';
    }
    if (strpos($g, 'gain') !== false || strpos($g, 'muscle') !== false) {
        return 'Gain Muscle';
    }
    return 'Maintain Weight';
}

function validateLicenseFormat($certText) {
    $clean = trim((string)$certText);
    if ($clean === '') {
        return ['valid' => false, 'note' => 'Unverified / Missing license or certification details'];
    }
    $upper = strtoupper($clean);
    $hasCred = preg_match('/\b(RND|PRC|LICENSE|LIC|REG|CERT|RDN|CNS|NUTRITIONIST|DIETITIAN)\b/', $upper);
    $hasDigits = preg_match('/\d{4,}/', $clean);
    if ($hasCred || $hasDigits) {
        return ['valid' => true, 'note' => 'Format check passed (pending admin verification)'];
    }
    return ['valid' => false, 'note' => 'Include credential/license ID (e.g., PRC/RND + license number)'];
}

function isValidImageUpload(string $tmpPath, string $ext): bool {
    if (!is_uploaded_file($tmpPath)) {
        return false;
    }
    $imgInfo = @getimagesize($tmpPath);
    if ($imgInfo === false) {
        return false;
    }
    $allowedMimeByExt = [
        'jpg'  => ['image/jpeg'],
        'jpeg' => ['image/jpeg'],
        'png'  => ['image/png'],
        'gif'  => ['image/gif'],
    ];
    $allowedMimes = $allowedMimeByExt[$ext] ?? [];
    if (empty($allowedMimes) || !in_array($imgInfo['mime'] ?? '', $allowedMimes, true)) {
        return false;
    }
    if (class_exists('finfo')) {
        $finfo = new finfo(FILEINFO_MIME_TYPE);
        $detectedMime = $finfo->file($tmpPath);
        if ($detectedMime && !in_array($detectedMime, $allowedMimes, true)) {
            return false;
        }
    }
    return true;
}

$is_nutritionist = ($session_role === 'nutritionist');
$nutriRow = null;
$userRow = null;

if (!$is_nutritionist) {
    $chkNutri = $conn->prepare("SELECT * FROM nutritionist WHERE id = ? LIMIT 1");
    $chkNutri->execute([$account_id]);
    $nutriRow = $chkNutri->fetch(PDO::FETCH_ASSOC);

    $chkUser = $conn->prepare("SELECT * FROM users WHERE id = ? LIMIT 1");
    $chkUser->execute([$account_id]);
    $userRow = $chkUser->fetch(PDO::FETCH_ASSOC);

    if ($session_role === 'user' && $userRow) {
        $is_nutritionist = false;
    } elseif ($nutriRow && !$userRow) {
        $is_nutritionist = true;
    } elseif ($userRow) {
        $is_nutritionist = false;
    } elseif ($nutriRow) {
        $is_nutritionist = true;
    } else {
        http_response_code(404);
        die("Profile not found.");
    }
} else {
    $chkNutri = $conn->prepare("SELECT * FROM nutritionist WHERE id = ? LIMIT 1");
    $chkNutri->execute([$account_id]);
    $nutriRow = $chkNutri->fetch(PDO::FETCH_ASSOC);
    if (!$nutriRow) {
        http_response_code(404);
        die("Profile not found.");
    }
}

$message = "";
$error = "";
$show_form = false;

$userCols = !$is_nutritionist ? dbTableColumns($conn, 'users') : [];
$heightColName = in_array('height', $userCols, true) ? 'height' : (in_array('height_cm', $userCols, true) ? 'height_cm' : null);
$weightColName = in_array('weight', $userCols, true) ? 'weight' : (in_array('weight_kg', $userCols, true) ? 'weight_kg' : null);
$hasGoalCol = in_array('goal', $userCols, true);
$hasAgeCol = in_array('age', $userCols, true);
$hasBmiCol = in_array('bmi', $userCols, true);
$hasBmiCatCol = in_array('bmi_category', $userCols, true);
$hasUserPicCol = in_array('profile_pic', $userCols, true);

if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['update_profile'])) {
    $show_form = true;

    $fullname = trim((string)($_POST['fullname'] ?? ''));
    $email = trim((string)($_POST['email'] ?? ''));
    $phone = trim((string)($_POST['phone'] ?? ''));

    if ($fullname === '' || $email === '') {
        $error = "Full Name and Email are required.";
    } elseif (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
        $error = "Please enter a valid email address.";
    } else {
        $uploadedFileName = null;

        if (isset($_FILES['profile_pic']) && $_FILES['profile_pic']['error'] === UPLOAD_ERR_OK) {
            $allowed_exts = ['jpg', 'jpeg', 'png', 'gif'];
            $file_name = (string)$_FILES['profile_pic']['name'];
            $file_tmp = (string)$_FILES['profile_pic']['tmp_name'];
            $file_size = (int)($_FILES['profile_pic']['size'] ?? 0);
            $file_ext = strtolower(pathinfo($file_name, PATHINFO_EXTENSION));

            if ($file_size > 5 * 1024 * 1024) {
                $error = "Image file must not exceed 5 MB.";
            } elseif (!in_array($file_ext, $allowed_exts, true) || !isValidImageUpload($file_tmp, $file_ext)) {
                $error = "Invalid image file. Only genuine JPG, PNG, and GIF images are allowed.";
            } else {
                $prefix = $is_nutritionist ? 'nutri_' : 'user_';
                $new_file_name = $prefix . $account_id . '_' . time() . '_' . bin2hex(random_bytes(4)) . '.' . $file_ext;
                $upload_dir = '../uploads/profile_pics/';

                if (!is_dir($upload_dir)) {
                    @mkdir($upload_dir, 0775, true);
                }

                if (move_uploaded_file($file_tmp, $upload_dir . $new_file_name)) {
                    $uploadedFileName = $new_file_name;
                } else {
                    $error = "Failed to upload image. Check folder permissions.";
                }
            }
        } elseif (isset($_FILES['profile_pic']) && $_FILES['profile_pic']['error'] !== UPLOAD_ERR_NO_FILE) {
            $error = "Upload error occurred while selecting the image.";
        }

        if ($error === "") {
            if ($is_nutritionist) {
                $experience = trim((string)($_POST['experience'] ?? ''));
                $certification = trim((string)($_POST['certification'] ?? ''));

                $setClauses = ["fullname = ?", "email = ?", "phone = ?", "experience = ?", "certification = ?"];
                $params = [$fullname, $email, $phone, $experience, $certification];

                if ($uploadedFileName !== null) {
                    $setClauses[] = "profile_pic = ?";
                    $params[] = $uploadedFileName;
                }

                $params[] = $account_id;
                $sql = "UPDATE nutritionist SET " . implode(", ", $setClauses) . " WHERE id = ?";
                $update = $conn->prepare($sql);

                if ($update->execute($params)) {
                    $message = "Profile updated successfully!";
                    $show_form = false;
                } else {
                    $error = "Failed to update profile in database.";
                }
            } else {
                $heightRaw = $_POST['height_cm'] ?? ($_POST['height'] ?? '');
                $weightRaw = $_POST['weight_kg'] ?? ($_POST['weight'] ?? '');
                $heightInput = trim((string)$heightRaw);
                $weightInput = trim((string)$weightRaw);

                $heightVal = null;
                $weightVal = null;
                $computedBmi = null;
                $computedGoal = null;

                if ($heightInput !== '') {
                    if (!is_numeric($heightInput) || (float)$heightInput < 50 || (float)$heightInput > 260) {
                        $error = "Height must be between 50 cm and 260 cm.";
                    } else {
                        $heightVal = round((float)$heightInput, 2);
                    }
                }

                if ($error === "" && $weightInput !== '') {
                    if (!is_numeric($weightInput) || (float)$weightInput < 20 || (float)$weightInput > 400) {
                        $error = "Weight must be between 20 kg and 400 kg.";
                    } else {
                        $weightVal = round((float)$weightInput, 2);
                    }
                }

                $existingAge = ($hasAgeCol && isset($userRow['age']) && is_numeric($userRow['age'])) ? (int)$userRow['age'] : 0;

                if ($error === "" && $heightVal !== null && $weightVal !== null) {
                    $computedBmi = computeBmiDetails($heightVal, $weightVal);
                    $computedGoal = computeGoalDetails($existingAge, $heightVal, $weightVal);
                }

                if ($error === "") {
                    $setClauses = ["fullname = ?", "email = ?"];
                    $params = [$fullname, $email];

                    if (in_array('phone', $userCols, true)) {
                        $setClauses[] = "phone = ?";
                        $params[] = $phone;
                    }
                    if ($hasUserPicCol && $uploadedFileName !== null) {
                        $setClauses[] = "profile_pic = ?";
                        $params[] = $uploadedFileName;
                    }
                    if ($heightColName !== null) {
                        $setClauses[] = "\"{$heightColName}\" = ?";
                        $params[] = $heightVal;
                    }
                    if ($weightColName !== null) {
                        $setClauses[] = "\"{$weightColName}\" = ?";
                        $params[] = $weightVal;
                    }
                    if ($hasBmiCol) {
                        $setClauses[] = "bmi = ?";
                        $params[] = $computedBmi ? (float)$computedBmi['bmi'] : null;
                    }
                    if ($hasBmiCatCol) {
                        $setClauses[] = "bmi_category = ?";
                        $params[] = $computedBmi ? $computedBmi['category'] : null;
                    }
                    if ($hasGoalCol && $computedGoal !== null) {
                        $setClauses[] = "goal = ?";
                        $params[] = $computedGoal['goal_code'];
                    }

                    $params[] = $account_id;
                    $sql = "UPDATE users SET " . implode(", ", $setClauses) . " WHERE id = ?";
                    $update = $conn->prepare($sql);

                    if ($update->execute($params)) {
                        if ($computedBmi && dbTableExists($conn, 'bmi_history')) {
                            try {
                                $histCols = dbTableColumns($conn, 'bmi_history');
                                if (in_array('user_id', $histCols, true) && in_array('bmi', $histCols, true)) {
                                    $insCols = ['user_id', 'bmi'];
                                    $insVals = [$account_id, (float)$computedBmi['bmi']];
                                    if (in_array('height_cm', $histCols, true)) { $insCols[] = 'height_cm'; $insVals[] = $heightVal; }
                                    elseif (in_array('height', $histCols, true)) { $insCols[] = 'height'; $insVals[] = $heightVal; }
                                    if (in_array('weight_kg', $histCols, true)) { $insCols[] = 'weight_kg'; $insVals[] = $weightVal; }
                                    elseif (in_array('weight', $histCols, true)) { $insCols[] = 'weight'; $insVals[] = $weightVal; }
                                    if (in_array('bmi_category', $histCols, true)) {
                                        $insCols[] = 'bmi_category';
                                        $insVals[] = $computedBmi['category'];
                                    }
                                    $quotedCols = implode(', ', array_map(fn($c) => "\"{$c}\"", $insCols));
                                    $placeholders = implode(', ', array_fill(0, count($insCols), '?'));
                                    $histStmt = $conn->prepare("INSERT INTO \"bmi_history\" ({$quotedCols}) VALUES ({$placeholders})");
                                    $histStmt->execute($insVals);
                                }
                            } catch (Exception $e) {
                                // Ignore optional history table errors
                            }
                        }
                        $message = $computedGoal
                            ? ("Profile, BMI, and Goal (" . $computedGoal['goal_label'] . ") updated successfully!")
                            : "Profile and BMI details updated successfully!";
                        $show_form = false;
                    } else {
                        $error = "Failed to update profile in database.";
                    }
                }
            }
        }
    }
}

if ($is_nutritionist) {
    $stmt = $conn->prepare("SELECT * FROM nutritionist WHERE id = ?");
    $stmt->execute([$account_id]);
    $profile = $stmt->fetch(PDO::FETCH_ASSOC);
} else {
    $stmt = $conn->prepare("SELECT * FROM users WHERE id = ?");
    $stmt->execute([$account_id]);
    $profile = $stmt->fetch(PDO::FETCH_ASSOC);
}

if (!$profile) {
    http_response_code(404);
    die("Profile not found.");
}

$unread_count = 0;
$pending_appointments_count = 0;

try {
    $stmt = $conn->prepare("SELECT COUNT(*) as total FROM messages WHERE receiver_id = ? AND status = 0");
    $stmt->execute([$account_id]);
    $row = $stmt->fetch(PDO::FETCH_ASSOC);
    if ($row) {
        $unread_count = (int)$row['total'];
    }

    if ($is_nutritionist && dbTableExists($conn, 'appointments')) {
        $app_count_stmt = $conn->prepare("SELECT COUNT(*) as total FROM appointments WHERE nutritionist_id = ? AND status = 'pending'");
        $app_count_stmt->execute([$account_id]);
        if ($app_row = $app_count_stmt->fetch(PDO::FETCH_ASSOC)) {
            $pending_appointments_count = (int)$app_row['total'];
        }
    }
} catch (Exception $e) {
    $unread_count = 0;
    $pending_appointments_count = 0;
}

$displayName = (string)($profile['fullname'] ?? ($is_nutritionist ? 'Nutritionist' : 'User'));
$displayEmail = (string)($profile['email'] ?? '');
$displayPhone = (string)($profile['phone'] ?? '');
$safePicName = basename(trim((string)($profile['profile_pic'] ?? '')));
$hasProfilePic = ($safePicName !== '' && file_exists('../uploads/profile_pics/' . $safePicName));
$profilePicUrl = $hasProfilePic ? ('../uploads/profile_pics/' . rawurlencode($safePicName)) : '';

$rawHeight = $profile['height'] ?? ($profile['height_cm'] ?? null);
$rawWeight = $profile['weight'] ?? ($profile['weight_kg'] ?? null);
$profileAge = (isset($profile['age']) && is_numeric($profile['age'])) ? (int)$profile['age'] : 0;

$heightDisplay = (!$is_nutritionist && $rawHeight !== null && $rawHeight !== '' && is_numeric($rawHeight) && (float)$rawHeight > 0) ? (float)$rawHeight : null;
$weightDisplay = (!$is_nutritionist && $rawWeight !== null && $rawWeight !== '' && is_numeric($rawWeight) && (float)$rawWeight > 0) ? (float)$rawWeight : null;
$bmiInfo = (!$is_nutritionist && $heightDisplay !== null && $weightDisplay !== null) ? computeBmiDetails($heightDisplay, $weightDisplay) : null;
$goalInfo = (!$is_nutritionist && $heightDisplay !== null && $weightDisplay !== null) ? computeGoalDetails($profileAge, $heightDisplay, $weightDisplay) : null;
$currentGoalLabel = !$is_nutritionist
    ? (!empty($profile['goal']) ? formatGoalText($profile['goal']) : ($goalInfo['goal_label'] ?? 'Maintain Weight'))
    : '';

$certCheck = $is_nutritionist ? validateLicenseFormat($profile['certification'] ?? '') : null;

$initialChar = function_exists('mb_substr')
    ? strtoupper(mb_substr($displayName, 0, 1, 'UTF-8'))
    : strtoupper(substr($displayName, 0, 1));
?>
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<title>My Profile | <?php echo $is_nutritionist ? 'Nutritionist Portal' : 'AI Diet Planner'; ?></title>
<link rel="icon" href="data:image/svg+xml,<svg xmlns=%22http://www.w3.org/2000/svg%22 viewBox=%220 0 100 100%22><text y=%22.9em%22 font-size=%2290%22><?php echo $is_nutritionist ? '🩺' : '🥗'; ?></text></svg>">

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
  --shadow: 0 10px 30px rgba(15,58,46,.08);
  --radius: 18px;
  --danger: #dc2626;
  --danger-bg: #fef2f2;
  --success: #16a34a;
  --success-bg: #dcfce7;
  --warning: #d97706;
  --warning-bg: #fef3c7;
}

* { box-sizing: border-box; }
html { scroll-behavior: smooth; }
body {
  margin: 0;
  font-family: Inter, ui-sans-serif, system-ui, -apple-system, BlinkMacSystemFont, "Segoe UI", Arial, sans-serif;
  background: var(--cream);
  color: var(--text);
}
button, a { font: inherit; }
a { color: inherit; }

.app { min-height: 100vh; display: flex; }

/* SIDEBAR */
.sidebar {
  width: 260px;
  flex: 0 0 260px;
  min-height: 100vh;
  position: sticky;
  top: 0;
  align-self: flex-start;
  background: linear-gradient(180deg, var(--navy), #0a2820);
  color: #fff;
  padding: 24px 18px;
  display: flex;
  flex-direction: column;
  transition: transform .25s ease;
  z-index: 20;
}
.brand {
  display: flex; align-items: center; gap: 12px;
  padding: 6px 10px 28px;
}
.brand-icon {
  width: 42px; height: 42px; border-radius: 13px;
  display: grid; place-items: center; background: rgba(255,255,255,.12);
  font-size: 23px;
}
.brand strong { display: block; font-size: 17px; letter-spacing: -.2px; }
.brand span { display: block; color: #99f6e4; font-size: 12px; margin-top: 2px; }
.nav-label {
  padding: 0 12px 8px; color: #80e0d0;
  text-transform: uppercase; letter-spacing: .11em; font-size: 10px; font-weight: 800;
}
.nav { display: grid; gap: 6px; }
.nav a {
  display: flex; align-items: center; gap: 12px;
  text-decoration: none; padding: 13px 12px; border-radius: 12px;
  color: #e6fffa; font-size: 14px; font-weight: 650;
  transition: background .2s, transform .2s;
  position: relative;
}
.nav a:hover { background: rgba(255,255,255,.09); transform: translateX(2px); }
.nav a.active { background: rgba(255,255,255,.14); color: #fff; }
.nav-icon { width: 24px; text-align: center; font-size: 17px; }

.nav-badge {
  margin-left: auto;
  background: var(--danger);
  color: #fff;
  font-size: 11px;
  font-weight: 800;
  padding: 2px 8px;
  border-radius: 999px;
}

.sidebar-bottom { margin-top: auto; border-top: 1px solid rgba(255,255,255,.1); padding-top: 16px; }
.sidebar-bottom button.logout {
  display: flex; align-items: center; gap: 12px; width: 100%; background: transparent; border: 0;
  text-align: left; padding: 13px 12px; border-radius: 12px; color: #f8d7da; font-size: 14px; font-weight: 650;
  cursor: pointer; transition: background .2s, transform .2s;
}
.sidebar-bottom button.logout:hover { background: rgba(220,53,69,.2); transform: translateX(2px); }

/* LOGOUT MODAL STYLES */
.logout-modal-overlay {
  position: fixed; inset: 0; background: rgba(15, 58, 46, 0.5); backdrop-filter: blur(4px);
  display: flex; align-items: center; justify-content: center; z-index: 9999;
  opacity: 0; visibility: hidden; transition: opacity 0.25s ease, visibility 0.25s ease;
}
.logout-modal-overlay.active { opacity: 1; visibility: visible; }
.logout-modal-card {
  background: #ffffff; width: 90%; max-width: 380px; border-radius: 20px; padding: 28px 24px;
  text-align: center; box-shadow: 0 20px 40px rgba(0, 0, 0, 0.2); transform: scale(0.85);
  transition: transform 0.25s cubic-bezier(0.175, 0.885, 0.32, 1.275);
}
.logout-modal-overlay.active .logout-modal-card { transform: scale(1); }
.logout-modal-icon {
  width: 56px; height: 56px; background: #fef2f2; color: #dc2626; font-size: 26px;
  border-radius: 50%; display: grid; place-items: center; margin: 0 auto 16px;
}
.logout-modal-card h3 { margin: 0 0 8px; font-size: 20px; font-weight: 700; color: #112d25; }
.logout-modal-card p { margin: 0 0 24px; font-size: 14px; color: #5c736c; line-height: 1.5; }
.logout-modal-actions { display: flex; gap: 12px; }
.btn-modal-cancel {
  flex: 1; height: 44px; background: #f4fbf7; color: #112d25; border: 1px solid #dbece5;
  border-radius: 12px; font-weight: 650; font-size: 14px; cursor: pointer; transition: background 0.2s;
}
.btn-modal-cancel:hover { background: #e6fffa; }
.btn-modal-logout {
  flex: 1; height: 44px; background: #dc2626; color: #ffffff; border: none; border-radius: 12px;
  font-weight: 650; font-size: 14px; display: inline-flex; align-items: center; justify-content: center;
  text-decoration: none; transition: background 0.2s, transform 0.2s;
}
.btn-modal-logout:hover { background: #b91c1c; transform: translateY(-1px); }

/* MAIN CONTENT AREA */
.main { min-width: 0; flex: 1; padding: 26px clamp(18px,4vw,48px) 48px; }
.topbar { display: flex; align-items: center; justify-content: space-between; gap: 16px; margin-bottom: 26px; }
.topbar-left { display: flex; align-items: center; gap: 12px; }
.menu-btn {
  display: none; border: 1px solid var(--border); background: #fff;
  width: 44px; height: 44px; border-radius: 12px; cursor: pointer; color: var(--text);
}
.eyebrow { font-size: 12px; font-weight: 800; color: var(--teal); text-transform: uppercase; letter-spacing: .1em; }
.welcome h1 { font-size: clamp(25px,3vw,36px); line-height: 1.15; margin: 5px 0 0; letter-spacing: -.8px; }

.profile-link {
  display: flex; align-items: center; gap: 10px; padding: 7px 11px 7px 7px;
  background: #fff; border: 1px solid var(--border); border-radius: 999px;
  text-decoration: none; transition: border-color .2s, box-shadow .2s;
}
.profile-link:hover { border-color: #99f6e4; box-shadow: 0 4px 12px rgba(13,148,136,.08); }
.avatar-small { width: 34px; height: 34px; border-radius: 50%; display: grid; place-items: center; background: var(--teal-soft); color: var(--teal-dark); font-weight: 800; overflow: hidden; }
.avatar-small img { width: 100%; height: 100%; object-fit: cover; }
.profile-name { font-size: 13px; font-weight: 700; max-width: 150px; overflow: hidden; text-overflow: ellipsis; white-space: nowrap; }

/* ALERT MESSAGES */
.alert {
  padding: 16px 20px; border-radius: 14px; margin-bottom: 24px; font-size: 14px;
  font-weight: 600; display: flex; align-items: center; gap: 10px;
}
.alert-success { background: var(--success-bg); color: var(--success); border: 1px solid #bbf7d0; }
.alert-error { background: var(--danger-bg); color: var(--danger); border: 1px solid #fecaca; }

/* DASHBOARD PROFILE CARDS & LAYOUT */
.profile-grid {
  display: grid;
  grid-template-columns: 320px 1fr;
  gap: 24px;
  align-items: start;
}

.card {
  background: var(--card);
  border: 1px solid var(--border);
  border-radius: var(--radius);
  padding: 28px;
  box-shadow: 0 5px 18px rgba(15,58,46,.04);
}
.panel-hidden { display: none; }

/* LEFT SIDEBAR HERO PROFILE */
.profile-sidebar-card {
  text-align: center;
}
.avatar-large-wrap {
  position: relative;
  width: 120px;
  height: 120px;
  margin: 0 auto 18px;
  border-radius: 50%;
  overflow: hidden;
  background: var(--teal-soft);
  display: grid;
  place-items: center;
  color: var(--teal-dark);
  font-size: 40px;
  font-weight: 800;
  border: 4px solid #fff;
  box-shadow: var(--shadow);
}
.avatar-large-wrap img {
  width: 100%;
  height: 100%;
  object-fit: cover;
}
.profile-sidebar-card h2 {
  font-size: 22px;
  margin: 0 0 6px;
  letter-spacing: -.5px;
}

.status-badge {
  display: inline-flex;
  align-items: center;
  gap: 6px;
  padding: 6px 14px;
  border-radius: 999px;
  font-size: 13px;
  font-weight: 750;
  text-transform: capitalize;
  margin-bottom: 18px;
}
.status-badge.active { background: var(--success-bg); color: var(--success); }
.status-badge.inactive { background: var(--danger-bg); color: var(--danger); }
.status-badge.pending { background: var(--warning-bg); color: var(--warning); }
.status-badge.warning { background: var(--warning-bg); color: var(--warning); }

.bmi-summary-box {
  background: var(--cream);
  border: 1px solid var(--border);
  border-radius: 14px;
  padding: 14px;
  margin-bottom: 18px;
  text-align: left;
}
.bmi-summary-top {
  display: flex;
  justify-content: space-between;
  align-items: baseline;
  margin-bottom: 4px;
}
.bmi-summary-label {
  font-size: 11px;
  font-weight: 800;
  text-transform: uppercase;
  color: var(--muted);
}
.bmi-summary-val {
  font-size: 22px;
  font-weight: 800;
  color: var(--text);
}
.bmi-summary-sub {
  font-size: 12px;
  color: var(--muted);
  line-height: 1.4;
}

/* DETAILS DATA GRID */
.details-header {
  border-bottom: 1px solid var(--border);
  padding-bottom: 16px;
  margin-bottom: 22px;
  display: flex;
  justify-content: space-between;
  align-items: center;
}
.details-header h3 { margin: 0; font-size: 20px; }

.info-grid {
  display: grid;
  grid-template-columns: repeat(2, minmax(0, 1fr));
  gap: 20px;
}

.info-item {
  background: var(--cream);
  padding: 16px;
  border-radius: 14px;
  border: 1px solid var(--border);
}
.info-item.span-full {
  grid-column: 1 / -1;
}
.info-item label {
  display: block;
  font-size: 11px;
  font-weight: 800;
  text-transform: uppercase;
  color: var(--muted);
  letter-spacing: .05em;
  margin-bottom: 6px;
}
.info-item div {
  font-size: 15px;
  font-weight: 650;
  color: var(--text);
  word-break: break-word;
}
.info-sub {
  display: block;
  font-size: 12px;
  color: var(--muted);
  margin-top: 4px;
  font-weight: 500;
}

/* FORM GRID */
.form-grid { display: grid; grid-template-columns: repeat(2, minmax(0, 1fr)); gap: 16px; }
.form-group { display: flex; flex-direction: column; gap: 6px; }
.form-group.full { grid-column: 1 / -1; }
.form-group label { font-size: 13px; font-weight: 700; color: var(--text); }
.form-group input {
  width: 100%; padding: 11px 14px; border: 1px solid var(--border); border-radius: 12px;
  background: #fff; color: var(--text); outline: none; transition: border-color .2s, box-shadow .2s;
}
.form-group input[type="file"] { padding: 8px 14px; background: var(--cream); cursor: pointer; }
.form-group input:focus {
  border-color: var(--teal); box-shadow: 0 0 0 3px rgba(13,148,136,.15);
}
.file-hint { font-size: 11px; color: var(--muted); margin-top: 2px; }

.live-bmi-preview {
  background: var(--cream);
  border: 1px solid var(--border);
  border-radius: 12px;
  padding: 12px 14px;
  font-size: 13px;
  color: var(--text);
}

.form-actions {
  display: flex;
  gap: 12px;
  margin-top: 24px;
}
.form-actions .btn {
  flex: 1;
}

.btn {
  display: inline-flex; align-items: center; justify-content: center; gap: 8px;
  min-height: 46px; padding: 0 20px; border-radius: 12px; border: 1px solid transparent;
  text-decoration: none; font-weight: 750; font-size: 14px; cursor: pointer;
  transition: transform .2s, box-shadow .2s, background .2s;
  width: 100%;
}
.btn:hover { transform: translateY(-1px); }
.btn-primary { background: var(--teal); color: #fff; box-shadow: 0 8px 18px rgba(13,148,136,.25); }
.btn-secondary-cancel { background: #f4fbf7; color: #112d25; border: 1px solid #dbece5; }

/* RESPONSIVE MEDIA QUERIES */
.overlay { display: none; }
@media(max-width: 900px) {
  .sidebar { width: 240px; flex-basis: 240px; }
  .profile-grid { grid-template-columns: 1fr; }
}
@media(max-width: 720px) {
  .app { display: block; }
  .sidebar {
    position: fixed; left: 0; top: 0; bottom: 0; min-height: 100vh;
    transform: translateX(-105%); box-shadow: 20px 0 40px rgba(0,0,0,.16);
  }
  .sidebar.open { transform: translateX(0); }
  .overlay {
    position: fixed; inset: 0; background: rgba(10,40,32,.42); z-index: 15;
  }
  .overlay.show { display: block; }
  .main { padding: 17px 15px 35px; }
  .menu-btn { display: grid; place-items: center; }
  .topbar { align-items: center; margin-bottom: 20px; }
  .profile-name { display: none; }
  .info-grid, .form-grid { grid-template-columns: 1fr; }
  .form-actions { flex-direction: column; }
}
</style>
</head>

<body>
<div class="app">
  <div class="overlay" id="overlay" aria-hidden="true"></div>

  <!-- SIDEBAR NAVIGATION -->
  <aside class="sidebar" id="sidebar" aria-label="Main navigation">
    <div class="brand">
      <div class="brand-icon"><?php echo $is_nutritionist ? '🩺' : '🥗'; ?></div>
      <div>
        <strong><?php echo $is_nutritionist ? 'NutriPanel' : 'AI Diet Planner'; ?></strong>
        <span><?php echo $is_nutritionist ? 'Nutritionist portal' : 'Personal nutrition assistant'; ?></span>
      </div>
    </div>

    <div class="nav-label">Menu</div>
    <?php if ($is_nutritionist): ?>
      <nav class="nav">
        <a href="dashboard.php"><span class="nav-icon">⌂</span>Dashboard</a>
        <a href="leaderboard.php"><span class="nav-icon">🏆</span>Leaderboard</a>
        <a href="appointments.php">
          <span class="nav-icon">📅</span>Appointments
          <?php if($pending_appointments_count > 0): ?>
            <span class="nav-badge"><?php echo $pending_appointments_count; ?></span>
          <?php endif; ?>
        </a>
        <a href="add_meal.php"><span class="nav-icon">🍲</span>Add Meal</a>
        <a href="inbox.php">
          <span class="nav-icon">📥</span>Inbox
          <?php if($unread_count > 0): ?>
            <span class="nav-badge"><?php echo $unread_count; ?></span>
          <?php endif; ?>
        </a>
        <a href="profile.php" class="active"><span class="nav-icon">👤</span>My Profile</a>
      </nav>
    <?php else: ?>
      <nav class="nav">
        <a href="dashboard.php"><span class="nav-icon">⌂</span>Dashboard</a>
        <a href="generate_weekly.php"><span class="nav-icon">▦</span>Weekly Meal Plan</a>
        <a href="leaderboard.php"><span class="nav-icon">🏆</span>Leaderboard</a>
        <a href="user_inbox.php">
          <span class="nav-icon">📥</span>Inbox
          <?php if($unread_count > 0): ?>
            <span class="nav-badge"><?php echo $unread_count; ?></span>
          <?php endif; ?>
        </a>
        <a href="profile.php" class="active"><span class="nav-icon">👤</span>My Profile</a>
      </nav>
    <?php endif; ?>

    <div class="sidebar-bottom">
      <button type="button" class="logout" id="openLogoutBtn"><span class="nav-icon">↪</span>Logout</button>
    </div>
  </aside>

  <!-- MAIN CONTENT -->
  <main class="main">
    <header class="topbar">
      <div class="topbar-left">
        <button class="menu-btn" id="menuBtn" type="button" aria-label="Open navigation" aria-expanded="false">☰</button>
        <div class="welcome">
          <div class="eyebrow">Account Settings</div>
          <h1>My Profile</h1>
        </div>
      </div>
      <a class="profile-link" href="profile.php" title="View Profile">
        <div class="avatar-small">
          <?php if ($hasProfilePic): ?>
            <img src="<?= htmlspecialchars($profilePicUrl, ENT_QUOTES, 'UTF-8'); ?>" alt="Profile">
          <?php else: ?>
            <?= htmlspecialchars($initialChar, ENT_QUOTES, 'UTF-8'); ?>
          <?php endif; ?>
        </div>
        <span class="profile-name"><?= htmlspecialchars($displayName, ENT_QUOTES, 'UTF-8'); ?></span>
      </a>
    </header>

    <?php if ($message !== ""): ?>
      <div class="alert alert-success">
        <span>✅</span>
        <span><?= htmlspecialchars($message, ENT_QUOTES, 'UTF-8'); ?></span>
      </div>
    <?php endif; ?>

    <?php if ($error !== ""): ?>
      <div class="alert alert-error">
        <span>❌</span>
        <span><?= htmlspecialchars($error, ENT_QUOTES, 'UTF-8'); ?></span>
      </div>
    <?php endif; ?>

    <div class="profile-grid">
      <!-- LEFT PROFILE SUMMARY CARD -->
      <div class="card profile-sidebar-card">
        <div class="avatar-large-wrap">
          <?php if ($hasProfilePic): ?>
            <img src="<?= htmlspecialchars($profilePicUrl, ENT_QUOTES, 'UTF-8'); ?>" alt="Profile Picture">
          <?php else: ?>
            <?= htmlspecialchars($initialChar, ENT_QUOTES, 'UTF-8'); ?>
          <?php endif; ?>
        </div>
        <h2><?= htmlspecialchars($displayName, ENT_QUOTES, 'UTF-8'); ?></h2>

        <?php if ($is_nutritionist): ?>
          <?php
            $status = strtolower((string)($profile['status'] ?? 'active'));
            $status_class = ($status === 'active') ? 'active' : (($status === 'inactive') ? 'inactive' : 'pending');
          ?>
          <div class="status-badge <?= htmlspecialchars($status_class, ENT_QUOTES, 'UTF-8'); ?>">
            <span><?= ($status === 'active') ? '●' : '○'; ?></span>
            <?= htmlspecialchars(ucfirst($status), ENT_QUOTES, 'UTF-8'); ?>
          </div>
        <?php elseif ($bmiInfo): ?>
          <div class="status-badge <?= htmlspecialchars($bmiInfo['badge_class'], ENT_QUOTES, 'UTF-8'); ?>">
            <span>●</span>
            BMI: <?= htmlspecialchars($bmiInfo['bmi'], ENT_QUOTES, 'UTF-8'); ?> (<?= htmlspecialchars($bmiInfo['category'], ENT_QUOTES, 'UTF-8'); ?>)
          </div>
          <div class="bmi-summary-box">
            <div class="bmi-summary-top">
              <span class="bmi-summary-label">Current BMI &amp; Goal</span>
              <span class="bmi-summary-val"><?= htmlspecialchars($bmiInfo['bmi'], ENT_QUOTES, 'UTF-8'); ?></span>
            </div>
            <div class="bmi-summary-sub">
              <strong>Goal:</strong> <?= htmlspecialchars($currentGoalLabel, ENT_QUOTES, 'UTF-8'); ?><br>
              <?= htmlspecialchars($bmiInfo['guidance'], ENT_QUOTES, 'UTF-8'); ?>
            </div>
          </div>
        <?php else: ?>
          <div class="status-badge warning">
            <span>○</span>
            BMI Not Set
          </div>
          <div class="bmi-summary-box">
            <div class="bmi-summary-top">
              <span class="bmi-summary-label">Current BMI</span>
              <span class="bmi-summary-val">--</span>
            </div>
            <div class="bmi-summary-sub">Add height (cm) and weight (kg) to calculate your BMI and goal.</div>
          </div>
        <?php endif; ?>

        <button type="button" id="editProfileBtn" class="btn btn-primary">✏️ Edit Profile Details</button>
      </div>

      <!-- RIGHT DETAILS CARD (READ-ONLY) -->
      <div class="card <?= $show_form ? 'panel-hidden' : ''; ?>" id="readOnlyProfile">
        <div class="details-header">
          <h3><?= $is_nutritionist ? 'Practitioner Information' : 'Account & Body Metrics'; ?></h3>
        </div>

        <div class="info-grid">
          <div class="info-item">
            <label>Full Name</label>
            <div><?= htmlspecialchars($displayName, ENT_QUOTES, 'UTF-8'); ?></div>
          </div>

          <div class="info-item">
            <label>Email Address</label>
            <div><?= htmlspecialchars($displayEmail, ENT_QUOTES, 'UTF-8'); ?></div>
          </div>

          <div class="info-item">
            <label>Phone Number</label>
            <div><?= htmlspecialchars($displayPhone !== '' ? $displayPhone : 'N/A', ENT_QUOTES, 'UTF-8'); ?></div>
          </div>

          <?php if ($is_nutritionist): ?>
            <div class="info-item">
              <label>Years of Experience</label>
              <div><?= htmlspecialchars((string)($profile['experience'] ?? 'N/A'), ENT_QUOTES, 'UTF-8'); ?></div>
            </div>

            <div class="info-item span-full">
              <label>Certification / License</label>
              <div><?= htmlspecialchars((string)($profile['certification'] ?? 'N/A'), ENT_QUOTES, 'UTF-8'); ?></div>
              <span class="info-sub"><?= htmlspecialchars((string)($certCheck['note'] ?? ''), ENT_QUOTES, 'UTF-8'); ?></span>
            </div>
          <?php else: ?>
            <div class="info-item">
              <label>BMI &amp; Fitness Goal</label>
              <div>
                <?php if ($bmiInfo): ?>
                  <?= htmlspecialchars($bmiInfo['bmi'], ENT_QUOTES, 'UTF-8'); ?> kg/m² — <?= htmlspecialchars($bmiInfo['category'], ENT_QUOTES, 'UTF-8'); ?> (<?= htmlspecialchars($currentGoalLabel, ENT_QUOTES, 'UTF-8'); ?>)
                <?php else: ?>
                  N/A (Set height &amp; weight)
                <?php endif; ?>
              </div>
              <?php if ($bmiInfo): ?>
                <span class="info-sub"><?= htmlspecialchars($bmiInfo['guidance'], ENT_QUOTES, 'UTF-8'); ?></span>
              <?php endif; ?>
            </div>

            <div class="info-item">
              <label>Height</label>
              <div><?= $heightDisplay !== null ? htmlspecialchars(rtrim(rtrim(number_format($heightDisplay, 2, '.', ''), '0'), '.'), ENT_QUOTES, 'UTF-8') . ' cm' : 'N/A'; ?></div>
            </div>

            <div class="info-item">
              <label>Weight</label>
              <div><?= $weightDisplay !== null ? htmlspecialchars(rtrim(rtrim(number_format($weightDisplay, 2, '.', ''), '0'), '.'), ENT_QUOTES, 'UTF-8') . ' kg' : 'N/A'; ?></div>
            </div>
          <?php endif; ?>

          <div class="info-item span-full">
            <label>Member Since</label>
            <div><?= !empty($profile['created_at']) ? htmlspecialchars(date("F d, Y", strtotime((string)$profile['created_at'])), ENT_QUOTES, 'UTF-8') : 'N/A'; ?></div>
          </div>
        </div>
      </div>

      <!-- RIGHT DETAILS CARD (EDIT FORM) -->
      <div class="card <?= $show_form ? '' : 'panel-hidden'; ?>" id="editProfileForm">
        <div class="details-header">
          <h3><?= $is_nutritionist ? 'Edit Practitioner Information' : 'Edit Profile & Body Metrics'; ?></h3>
        </div>

        <form method="POST" action="profile.php" enctype="multipart/form-data">
          <div class="form-grid">
            <div class="form-group full">
              <label for="fullname">Full Name</label>
              <input type="text" id="fullname" name="fullname" value="<?= htmlspecialchars($displayName, ENT_QUOTES, 'UTF-8'); ?>" required>
            </div>

            <div class="form-group">
              <label for="email">Email Address</label>
              <input type="email" id="email" name="email" value="<?= htmlspecialchars($displayEmail, ENT_QUOTES, 'UTF-8'); ?>" required>
            </div>

            <div class="form-group">
              <label for="phone">Phone Number</label>
              <input type="text" id="phone" name="phone" value="<?= htmlspecialchars($displayPhone, ENT_QUOTES, 'UTF-8'); ?>">
            </div>

            <?php if ($is_nutritionist): ?>
              <div class="form-group">
                <label for="experience">Years of Experience</label>
                <input type="text" id="experience" name="experience" placeholder="e.g. 5 Years" value="<?= htmlspecialchars((string)($profile['experience'] ?? ''), ENT_QUOTES, 'UTF-8'); ?>">
              </div>

              <div class="form-group">
                <label for="certification">Certification / License</label>
                <input type="text" id="certification" name="certification" placeholder="e.g. RND, PRC License #123456" value="<?= htmlspecialchars((string)($profile['certification'] ?? ''), ENT_QUOTES, 'UTF-8'); ?>">
                <span class="file-hint">Include credential/license reference for verification review.</span>
              </div>
            <?php else: ?>
              <div class="form-group">
                <label for="height_cm">Height (cm)</label>
                <input type="number" step="0.1" min="50" max="260" id="height_cm" name="height_cm" placeholder="e.g. 168" value="<?= $heightDisplay !== null ? htmlspecialchars((string)$heightDisplay, ENT_QUOTES, 'UTF-8') : ''; ?>">
              </div>

              <div class="form-group">
                <label for="weight_kg">Weight (kg)</label>
                <input type="number" step="0.1" min="20" max="400" id="weight_kg" name="weight_kg" placeholder="e.g. 62" value="<?= $weightDisplay !== null ? htmlspecialchars((string)$weightDisplay, ENT_QUOTES, 'UTF-8') : ''; ?>">
              </div>

              <div class="form-group full">
                <div class="live-bmi-preview" id="liveBmiPreview" data-age="<?= (int)$profileAge; ?>">
                  <?= $bmiInfo ? ('Preview BMI: <strong>' . htmlspecialchars($bmiInfo['bmi'], ENT_QUOTES, 'UTF-8') . '</strong> (' . htmlspecialchars($bmiInfo['category'], ENT_QUOTES, 'UTF-8') . ') • Auto Goal: <strong>' . htmlspecialchars((string)($goalInfo['goal_label'] ?? $currentGoalLabel), ENT_QUOTES, 'UTF-8') . '</strong>') : 'Enter both height (cm) and weight (kg) to preview BMI and goal.'; ?>
                </div>
              </div>
            <?php endif; ?>

            <div class="form-group full">
              <label for="profile_pic">Profile Picture</label>
              <input type="file" id="profile_pic" name="profile_pic" accept="image/png, image/jpeg, image/jpg, image/gif">
              <span class="file-hint">Leave blank if you do not want to change the current photo (max 5 MB).</span>
            </div>
          </div>

          <div class="form-actions">
            <button type="submit" name="update_profile" class="btn btn-primary">💾 Save Changes</button>
            <button type="button" id="cancelEditBtn" class="btn btn-secondary-cancel">Cancel</button>
          </div>
        </form>
      </div>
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
function escapeHtml(value) {
  return String(value ?? '')
    .replace(/&/g, '&amp;')
    .replace(/</g, '&lt;')
    .replace(/>/g, '&gt;')
    .replace(/"/g, '&quot;')
    .replace(/'/g, '&#039;');
}

document.getElementById('editProfileBtn')?.addEventListener('click', function() {
  document.getElementById('readOnlyProfile')?.classList.add('panel-hidden');
  document.getElementById('editProfileForm')?.classList.remove('panel-hidden');
});

document.getElementById('cancelEditBtn')?.addEventListener('click', function() {
  document.getElementById('editProfileForm')?.classList.add('panel-hidden');
  document.getElementById('readOnlyProfile')?.classList.remove('panel-hidden');
});

function updateLiveBmiPreview() {
  const hInput = document.getElementById('height_cm');
  const wInput = document.getElementById('weight_kg');
  const preview = document.getElementById('liveBmiPreview');
  if (!hInput || !wInput || !preview) return;

  const h = parseFloat(hInput.value);
  const w = parseFloat(wInput.value);
  const age = parseInt(preview.getAttribute('data-age') || '0', 10) || 0;

  if (!Number.isFinite(h) || !Number.isFinite(w) || h < 50 || h > 260 || w < 20 || w > 400) {
    preview.textContent = 'Enter both height (cm) and weight (kg) to preview BMI and goal.';
    return;
  }

  const hm = h / 100;
  const bmi = (w / (hm * hm)).toFixed(1);
  const val = parseFloat(bmi);
  let cat = 'Normal';
  if (val < 18.5) cat = 'Underweight';
  else if (val >= 25.0 && val < 30.0) cat = 'Overweight';
  else if (val >= 30.0) cat = 'Obese';

  const upperNormal = (age >= 60) ? 27.0 : 25.0;
  let goalLabel = 'Maintain Weight';
  if (val < 18.5) goalLabel = 'Gain Muscle';
  else if (val >= upperNormal) goalLabel = 'Lose Weight';

  preview.innerHTML = 'Preview BMI: <strong>' + escapeHtml(bmi) + '</strong> (' + escapeHtml(cat) + ') • Auto Goal: <strong>' + escapeHtml(goalLabel) + '</strong>';
}

document.getElementById('height_cm')?.addEventListener('input', updateLiveBmiPreview);
document.getElementById('weight_kg')?.addEventListener('input', updateLiveBmiPreview);

function showLogoutModal() {
  document.getElementById('logoutModal')?.classList.add('active');
}

function closeLogoutModal() {
  document.getElementById('logoutModal')?.classList.remove('active');
}

document.getElementById('openLogoutBtn')?.addEventListener('click', showLogoutModal);
document.getElementById('cancelLogoutBtn')?.addEventListener('click', closeLogoutModal);

document.getElementById('logoutModal')?.addEventListener('click', function(e) {
  if (e.target === this) {
    closeLogoutModal();
  }
});

document.addEventListener('keydown', function(e) {
  if (e.key === 'Escape') {
    closeLogoutModal();
  }
});

(function(){
  const sidebar = document.getElementById('sidebar');
  const overlay = document.getElementById('overlay');
  const menuBtn = document.getElementById('menuBtn');

  function setMenu(open){
    sidebar?.classList.toggle('open', open);
    overlay?.classList.toggle('show', open);
    menuBtn?.setAttribute('aria-expanded', String(open));
    overlay?.setAttribute('aria-hidden', String(!open));
  }

  menuBtn?.addEventListener('click', function(){
    setMenu(!sidebar?.classList.contains('open'));
  });

  overlay?.addEventListener('click', function(){ setMenu(false); });

  sidebar?.querySelectorAll('a').forEach(function(link){
    link.addEventListener('click', function(){
      if(window.innerWidth <= 720) setMenu(false);
    });
  });

  window.addEventListener('resize', function(){
    if(window.innerWidth > 720) setMenu(false);
  });
})();
</script>
</body>
</html>