<?php
// Per-request nonce para hindi magka-undefined error ang mga page na may nonce attributes
$csp_nonce = base64_encode(random_bytes(16));
if (!defined('CSP_NONCE')) {
    define('CSP_NONCE', $csp_nonce);
}

// Supabase Production & Local Fallback Configuration
$host = getenv('DB_HOST') ?: "db.mbsjtesmrowfilvxcaqb.supabase.co";
$port = getenv('DB_PORT') ?: "5432";
$dbname = getenv('DB_NAME') ?: "postgres";
$user = getenv('DB_USER') ?: "postgres";
$password = getenv('DB_PASS') ?: "8-ps7u,_LDe,ppj";

try {
    // Koneksyon gamit ang PDO para sa PostgreSQL na may SSL mode para sa Supabase
    $dsn = "pgsql:host=$host;port=$port;dbname=$dbname;sslmode=require";

    $conn = new PDO($dsn, $user, $password);
    $conn->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);

    // Itakda ang timezone ng database sa Philippine Standard Time
    $conn->exec("SET timezone = 'Asia/Manila';");
} catch (PDOException $e) {
    die("Connection failed: " . $e->getMessage());
}

// Itakda ang timezone ng PHP sa Philippine Standard Time
date_default_timezone_set('Asia/Manila');

// ============================================================
// FIREBASE 2FA / AUTH CONFIGURATION
// ============================================================
define('FIREBASE_API_KEY', getenv('FIREBASE_API_KEY') ?: 'YOUR_FIREBASE_API_KEY');
define('FIREBASE_AUTH_DOMAIN', 'ai-based-diet.firebaseapp.com');
define('FIREBASE_PROJECT_ID', 'ai-based-diet');
define('FIREBASE_STORAGE_BUCKET', 'ai-based-diet.firebasestorage.app');
define('FIREBASE_MESSAGING_SENDER_ID', '285856196933');
define('FIREBASE_APP_ID', '1:285856196933:web:4cce0bcbd56aa4c8bf762c');

// ============================================================
// TEXTBEE SMS API CONFIGURATION
// ============================================================
define('TEXTBEE_API_KEY', getenv('TEXTBEE_API_KEY') ?: 'txb_RzvRMjAwraDf2Eu2x1briQl88qgiNmQQ');

// ============================================================
// USDA FOODDATA CENTRAL API CONFIGURATION
// ============================================================
define('USDA_FDC_API_KEY', getenv('USDA_FDC_API_KEY') ?: '9bbFnLtgC6KwDFQw8FrqjwMbzJQdJczLgwdwbCbw');
