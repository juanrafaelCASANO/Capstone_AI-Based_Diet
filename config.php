<?php
// Alisin ang X-Powered-By header para hindi ma-leak ang PHP/server info
if (function_exists('header_remove')) {
    header_remove('X-Powered-By');
}

// Security headers para mabawasan ang passive alerts sa ZAP nang hindi sinisira ang app
if (!headers_sent()) {
    header("X-Frame-Options: SAMEORIGIN");
    header("X-Content-Type-Options: nosniff");
    header("Referrer-Policy: strict-origin-when-cross-origin");

    $isHttps = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off')
        || (isset($_SERVER['HTTP_X_FORWARDED_PROTO']) && strtolower((string)$_SERVER['HTTP_X_FORWARDED_PROTO']) === 'https');

    if ($isHttps) {
        header("Strict-Transport-Security: max-age=31536000; includeSubDomains");
    }

    header(
        "Content-Security-Policy: " .
        "default-src 'self'; " .
        "script-src 'self' 'unsafe-inline' https://code.jquery.com https://unpkg.com https://cdnjs.cloudflare.com; " .
        "style-src 'self' 'unsafe-inline' https://fonts.googleapis.com https://cdnjs.cloudflare.com https://unpkg.com; " .
        "font-src 'self' data: https://fonts.gstatic.com https://cdnjs.cloudflare.com; " .
        "img-src 'self' data: blob: https://*.supabase.co https://*.maptiler.com https://*.tile.openstreetmap.org; " .
        "connect-src 'self' https://*.supabase.co https://api.maptiler.com https://cdnjs.cloudflare.com https://fonts.googleapis.com https://fonts.gstatic.com; " .
        "frame-ancestors 'self'; " .
        "base-uri 'self'; " .
        "form-action 'self'; " .
        "object-src 'none';"
    );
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
?>