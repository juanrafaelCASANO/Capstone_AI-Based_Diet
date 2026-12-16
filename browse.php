<?php
require_once 'config.php';

$nonce = $csp_nonce ?? (defined('CSP_NONCE') ? CSP_NONCE : base64_encode(random_bytes(16)));

$type = isset($_GET['type']) && $_GET['type'] === 'nutritionists' ? 'nutritionists' : 'meals';
$goal = isset($_GET['goal']) ? trim($_GET['goal']) : '';
$specialty = isset($_GET['specialty']) ? trim($_GET['specialty']) : '';

function getInitials($name) {
    $words = preg_split('/\s+/', trim((string)$name));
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
    <title>Browse · AI-Based Diet & Nutritional Planner</title>
    <link rel="icon" href="data:image/svg+xml,<svg xmlns=%22http://www.w3.org/2000/svg%22 viewBox=%220 0 100 100%22><text y=%22.9em%22 font-size=%2290%22>🥗</text></svg>">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
    <link href="https://fonts.googleapis.com/css2?family=Inter:wght@400;500;600;700;800&display=swap" rel="stylesheet">

    <style nonce="<?= htmlspecialchars($nonce, ENT_QUOTES, 'UTF-8') ?>">
        :root {
            --primary: #16a36a;
            --primary-dark: #08734a;
            --primary-soft: #e9f8f0;
            --primary-pale: #f3fbf7;
            --ink: #071a12;
            --muted: #5f7269;
            --line: rgba(7, 26, 18, 0.09);
            --white: #ffffff;
            --bg: #f7fbf9;
            --shadow: 0 16px 40px rgba(7, 50, 30, 0.07);
            --shadow-hover: 0 24px 56px rgba(7, 50, 30, 0.13);
        }

        * {
            box-sizing: border-box;
            margin: 0;
            padding: 0;
        }

        html {
            scroll-behavior: smooth;
        }

        body {
            font-family: "Inter", system-ui, -apple-system, BlinkMacSystemFont, "Segoe UI", Roboto, sans-serif;
            background:
                radial-gradient(circle at 8% 12%, rgba(22, 163, 106, 0.08), transparent 28rem),
                radial-gradient(circle at 92% 16%, rgba(8, 115, 74, 0.06), transparent 26rem),
                var(--bg);
            color: var(--ink);
            line-height: 1.5;
            overflow-x: hidden;
        }

        a {
            text-decoration: none;
            color: inherit;
        }

        button,
        input,
        select {
            font: inherit;
        }

        /* Navbar */
        .navbar {
            position: sticky;
            top: 0;
            z-index: 1000;
            min-height: 74px;
            padding: 12px clamp(18px, 5vw, 72px);
            display: flex;
            align-items: center;
            justify-content: space-between;
            gap: 20px;
            background: rgba(255, 255, 255, 0.88);
            border-bottom: 1px solid var(--line);
            backdrop-filter: blur(16px);
            -webkit-backdrop-filter: blur(16px);
            transition: box-shadow 0.25s ease, background 0.25s ease;
        }

        .navbar.scrolled {
            background: rgba(255, 255, 255, 0.96);
            box-shadow: 0 8px 28px rgba(7, 26, 18, 0.07);
        }

        .logo {
            display: inline-flex;
            align-items: center;
            gap: 10px;
            color: var(--primary-dark);
            font-weight: 800;
            font-size: 19px;
            letter-spacing: -0.35px;
            white-space: nowrap;
        }

        .logo-emoji {
            font-size: 24px;
            line-height: 1;
        }

        .nav-links {
            display: flex;
            align-items: center;
            gap: 6px;
        }

        .nav-links a {
            padding: 9px 14px;
            border-radius: 11px;
            color: #334e43;
            font-size: 14px;
            font-weight: 600;
            transition: background 0.2s ease, color 0.2s ease;
        }

        .nav-links a:not(.btn-primary):hover {
            color: var(--primary-dark);
            background: var(--primary-soft);
        }

        .btn-primary,
        .btn {
            border: 0;
            cursor: pointer;
            display: inline-flex;
            align-items: center;
            justify-content: center;
            gap: 8px;
            background: linear-gradient(135deg, var(--primary), var(--primary-dark));
            color: #ffffff !important;
            font-weight: 700;
            box-shadow: 0 8px 20px rgba(22, 163, 106, 0.18);
            transition: transform 0.2s ease, box-shadow 0.2s ease, filter 0.2s ease;
        }

        .btn-primary {
            padding: 10px 18px !important;
            border-radius: 12px !important;
            font-size: 14px;
        }

        .btn-primary:hover,
        .btn:hover {
            transform: translateY(-2px);
            box-shadow: 0 14px 28px rgba(22, 163, 106, 0.26);
            filter: saturate(1.06);
        }

        .mobile-toggle {
            display: none;
            width: 42px;
            height: 42px;
            border: 1px solid var(--line);
            border-radius: 11px;
            background: #ffffff;
            cursor: pointer;
            align-items: center;
            justify-content: center;
            flex-direction: column;
            gap: 5px;
        }

        .mobile-toggle span {
            width: 19px;
            height: 2px;
            border-radius: 2px;
            background: var(--ink);
            transition: transform 0.25s ease, opacity 0.25s ease;
        }

        .mobile-toggle.active span:nth-child(1) {
            transform: translateY(7px) rotate(45deg);
        }

        .mobile-toggle.active span:nth-child(2) {
            opacity: 0;
        }

        .mobile-toggle.active span:nth-child(3) {
            transform: translateY(-7px) rotate(-45deg);
        }

        /* Main Container */
        .container {
            width: min(1180px, calc(100% - 40px));
            margin: 0 auto;
            padding: 40px 0 84px;
        }

        .page-header {
            margin-bottom: 24px;
        }

        .page-eyebrow {
            display: inline-block;
            font-size: 12px;
            font-weight: 800;
            text-transform: uppercase;
            letter-spacing: 0.09em;
            color: var(--primary-dark);
            background: var(--primary-soft);
            padding: 5px 11px;
            border-radius: 999px;
            margin-bottom: 10px;
        }

        .page-header h1 {
            font-size: clamp(26px, 3.4vw, 36px);
            font-weight: 800;
            letter-spacing: -0.6px;
            color: var(--ink);
            margin-bottom: 6px;
        }

        .page-header p {
            color: var(--muted);
            font-size: 14.5px;
            max-width: 620px;
        }

        /* Tabs */
        .toolbar-top {
            display: flex;
            align-items: center;
            justify-content: space-between;
            gap: 16px;
            flex-wrap: wrap;
            margin-bottom: 20px;
        }

        .tabs {
            display: inline-flex;
            gap: 6px;
            padding: 6px;
            border: 1px solid var(--line);
            border-radius: 16px;
            background: #ffffff;
            box-shadow: 0 8px 24px rgba(7, 26, 18, 0.04);
        }

        .tab {
            padding: 10px 18px;
            border-radius: 11px;
            color: #425d52;
            font-size: 14px;
            font-weight: 700;
            transition: background 0.2s ease, color 0.2s ease, box-shadow 0.2s ease;
            white-space: nowrap;
        }

        .tab.active {
            color: #ffffff;
            background: linear-gradient(135deg, var(--primary), var(--primary-dark));
            box-shadow: 0 6px 16px rgba(22, 163, 106, 0.22);
        }

        .tab:not(.active):hover {
            color: var(--primary-dark);
            background: var(--primary-soft);
        }

        /* Filter Panel */
        .filter-panel {
            display: flex;
            align-items: center;
            justify-content: space-between;
            gap: 14px;
            flex-wrap: wrap;
            margin-bottom: 24px;
            padding: 14px 18px;
            border: 1px solid var(--line);
            border-radius: 16px;
            background: rgba(255, 255, 255, 0.9);
            box-shadow: 0 8px 24px rgba(7, 26, 18, 0.04);
        }

        .filter-label {
            color: #3f574d;
            font-size: 13.5px;
            font-weight: 700;
        }

        .select-wrap {
            position: relative;
            min-width: 200px;
        }

        .select-wrap::after {
            content: "▾";
            position: absolute;
            right: 14px;
            top: 50%;
            transform: translateY(-50%);
            color: var(--muted);
            pointer-events: none;
            font-size: 13px;
        }

        select {
            width: 100%;
            appearance: none;
            -webkit-appearance: none;
            padding: 10px 36px 10px 14px;
            border: 1px solid #d5e2da;
            border-radius: 11px;
            outline: none;
            color: #1f3b2f;
            background: #ffffff;
            cursor: pointer;
            font-size: 13.5px;
            font-weight: 600;
            transition: border-color 0.2s ease, box-shadow 0.2s ease;
        }

        select:focus,
        select:hover {
            border-color: var(--primary);
            box-shadow: 0 0 0 3px rgba(22, 163, 106, 0.12);
        }

        /* Grid & Cards */
        .grid {
            display: grid;
            grid-template-columns: repeat(3, minmax(0, 1fr));
            gap: 22px;
            align-items: stretch;
        }

        .card {
            position: relative;
            overflow: hidden;
            padding: 20px;
            border: 1px solid var(--line);
            border-radius: 22px;
            background: #ffffff;
            box-shadow: var(--shadow);
            transition: transform 0.25s ease, box-shadow 0.25s ease, border-color 0.25s ease;
            display: flex;
            flex-direction: column;
            height: 100%;
        }

        .card:hover {
            transform: translateY(-5px);
            box-shadow: var(--shadow-hover);
            border-color: rgba(22, 163, 106, 0.25);
        }

        .meal-thumb-wrap {
            width: 100%;
            height: 190px;
            border-radius: 15px;
            overflow: hidden;
            background: var(--primary-pale);
            margin-bottom: 14px;
            flex-shrink: 0;
        }

        .meal-image {
            width: 100%;
            height: 100%;
            object-fit: cover;
            display: block;
            transition: transform 0.35s ease;
        }

        .card:hover .meal-image {
            transform: scale(1.03);
        }

        .tag {
            display: inline-flex;
            align-items: center;
            padding: 5px 10px;
            border-radius: 999px;
            background: var(--primary-soft);
            color: var(--primary-dark);
            font-size: 11.5px;
            font-weight: 700;
            width: max-content;
        }

        .card h3 {
            margin: 10px 0 6px;
            color: var(--ink);
            font-size: 18px;
            font-weight: 700;
            line-height: 1.3;
        }

        .card p {
            color: var(--muted);
            font-size: 13.5px;
            line-height: 1.6;
            flex-grow: 1;
            margin-bottom: 14px;
        }

        .calories {
            display: flex;
            align-items: center;
            gap: 6px;
            margin-bottom: 14px;
            color: #1f3b2f;
            font-size: 13px;
            font-weight: 700;
        }

        .btn {
            width: 100%;
            margin-top: auto;
            padding: 11px 16px;
            border-radius: 12px;
            font-size: 13.5px;
        }

        /* Nutritionist Card */
        .nutritionist-card {
            text-align: center;
            padding: 26px 22px 22px;
            display: flex;
            flex-direction: column;
            align-items: center;
        }

        .avatar,
        .avatar-initials {
            width: 104px;
            height: 104px;
            display: block;
            margin: 0 auto 14px;
            border-radius: 50%;
            border: 4px solid #e7f7ee;
            box-shadow: 0 10px 24px rgba(7, 26, 18, 0.09);
            flex-shrink: 0;
        }

        .avatar {
            object-fit: cover;
        }

        .avatar-initials {
            background: var(--primary-soft);
            color: var(--primary-dark);
            display: flex;
            align-items: center;
            justify-content: center;
            font-size: 32px;
            font-weight: 800;
        }

        .nutritionist-card h3 {
            margin-top: 2px;
        }

        .nutritionist-card .cert-text {
            color: var(--primary-dark);
            font-size: 13px;
            font-weight: 700;
            margin-bottom: 6px;
            flex-grow: 0;
        }

        .experience {
            color: var(--muted);
            font-size: 13px;
            font-weight: 600;
            margin-bottom: 16px;
        }

        .no-results {
            grid-column: 1 / -1;
            text-align: center;
            padding: 56px 24px;
            border: 1px dashed #c8d8cf;
            border-radius: 20px;
            background: rgba(255, 255, 255, 0.85);
            color: var(--muted);
            font-size: 14.5px;
            font-weight: 600;
        }

        @media (max-width: 980px) {
            .navbar {
                padding: 12px 20px;
            }

            .mobile-toggle {
                display: flex;
            }

            .nav-links {
                position: absolute;
                top: calc(100% + 8px);
                left: 16px;
                right: 16px;
                display: flex;
                flex-direction: column;
                align-items: stretch;
                gap: 4px;
                padding: 12px;
                border: 1px solid var(--line);
                border-radius: 16px;
                background: #ffffff;
                box-shadow: 0 18px 40px rgba(7, 26, 18, 0.12);
                opacity: 0;
                visibility: hidden;
                transform: translateY(-6px);
                transition: opacity 0.2s ease, transform 0.2s ease, visibility 0.2s ease;
            }

            .nav-links.open {
                opacity: 1;
                visibility: visible;
                transform: translateY(0);
            }

            .nav-links a {
                width: 100%;
                text-align: left;
            }

            .btn-primary {
                margin-left: 0 !important;
                margin-top: 4px;
            }

            .container {
                padding-top: 30px;
            }

            .grid {
                grid-template-columns: repeat(2, minmax(0, 1fr));
            }
        }

        @media (max-width: 680px) {
            .navbar {
                min-height: 66px;
                padding: 10px 16px;
            }

            .logo {
                font-size: 17px;
            }

            .container {
                width: min(100% - 28px, 600px);
                padding: 24px 0 56px;
            }

            .tabs {
                width: 100%;
            }

            .tab {
                flex: 1;
                text-align: center;
                padding: 10px 12px;
                font-size: 13px;
            }

            .filter-panel {
                flex-direction: column;
                align-items: stretch;
            }

            .select-wrap {
                width: 100%;
                min-width: 0;
            }

            .grid {
                grid-template-columns: 1fr;
                gap: 16px;
            }

            .meal-thumb-wrap {
                height: 195px;
            }
        }
    </style>
</head>
<body>
    <header class="navbar">
        <a class="logo" href="index.php">
            <span class="logo-emoji">🥗</span>
            <span>AI Diet Planner</span>
        </a>
        <nav class="nav-links" aria-label="Main navigation">
            <a href="index.php">Home</a>
            <a href="about.php">About</a>
            <a href="contact.php">Contact Us</a>
            <a href="auth/login.php">Sign In</a>
            <a href="auth/register.php" class="btn-primary">Get Started</a>
        </nav>
    </header>

    <main class="container">
        <div class="page-header">
            <span class="page-eyebrow">Explore Directory</span>
            <h1><?= $type === 'meals' ? 'Curated Meal Plans' : 'Verified Nutritionists' ?></h1>
            <p>
                <?= $type === 'meals'
                    ? 'Browse sample meal plans across different nutrition goals before building your personalized plan.'
                    : 'Connect with qualified nutritionists for guidance on your diet and health goals.' ?>
            </p>
        </div>

        <div class="toolbar-top">
            <div class="tabs" role="tablist">
                <a href="browse.php?type=meals" class="tab <?= $type === 'meals' ? 'active' : '' ?>">🥗 Meal Plans</a>
                <a href="browse.php?type=nutritionists" class="tab <?= $type === 'nutritionists' ? 'active' : '' ?>">👩‍⚕️ Nutritionists</a>
            </div>
        </div>

        <?php if ($type === 'meals'): ?>
            <div class="filter-panel">
                <span class="filter-label">Filter meal plans by goal</span>
                <form method="GET" action="browse.php" id="goalFilterForm" class="select-wrap">
                    <input type="hidden" name="type" value="meals">
                    <select name="goal" id="goalFilterSelect" aria-label="Filter meal plans by goal">
                        <option value="">All Goals</option>
                        <option value="Weight Loss" <?= $goal === 'Weight Loss' ? 'selected' : '' ?>>Weight Loss</option>
                        <option value="Muscle Building" <?= $goal === 'Muscle Building' ? 'selected' : '' ?>>Muscle Building</option>
                        <option value="Balanced" <?= $goal === 'Balanced' ? 'selected' : '' ?>>Balanced</option>
                    </select>
                </form>
            </div>

            <div class="grid">
            <?php
            if ($goal !== '') {
                $sql = "SELECT * FROM meal_plans WHERE goal = ? ORDER BY id DESC";
                $stmt = $conn->prepare($sql);
                $stmt->execute([$goal]);
            } else {
                $sql = "SELECT * FROM meal_plans ORDER BY id DESC";
                $stmt = $conn->prepare($sql);
                $stmt->execute();
            }

            $meals = $stmt->fetchAll(PDO::FETCH_ASSOC);

            $fallbackSvg = 'data:image/svg+xml;utf8,' . rawurlencode(
                '<svg xmlns="http://www.w3.org/2000/svg" width="600" height="360" viewBox="0 0 600 360">'
                . '<rect width="600" height="360" fill="#e9f8f0"/>'
                . '<text x="50%" y="45%" dominant-baseline="middle" text-anchor="middle" font-size="52">🥗</text>'
                . '<text x="50%" y="62%" dominant-baseline="middle" text-anchor="middle" font-family="Inter,sans-serif" font-size="16" font-weight="700" fill="#08734a">Meal Plan Preview</text>'
                . '</svg>'
            );

            if (!empty($meals)):
                foreach ($meals as $row):
                    $rawPhoto = trim((string)($row['photo'] ?? ''));
                    $img = $fallbackSvg;

                    if ($rawPhoto !== '') {
                        if (preg_match('#^https?://#i', $rawPhoto)) {
                            $img = $rawPhoto;
                        } else {
                            $cleanPath = ltrim($rawPhoto, '/');
                            if (file_exists(__DIR__ . '/' . $cleanPath)) {
                                $img = $cleanPath;
                            } elseif (file_exists(__DIR__ . '/uploads/meals/' . basename($cleanPath))) {
                                $img = 'uploads/meals/' . basename($cleanPath);
                            }
                        }
                    }

                    $descFull = trim((string)($row['description'] ?? ''));
                    $descShort = mb_strlen($descFull) > 85 ? mb_substr($descFull, 0, 85) . '...' : $descFull;
            ?>
                <article class="card meal-card">
                    <div class="meal-thumb-wrap">
                        <img src="<?= htmlspecialchars($img, ENT_QUOTES, 'UTF-8') ?>"
                             alt="<?= htmlspecialchars((string)($row['title'] ?? 'Meal Plan'), ENT_QUOTES, 'UTF-8') ?>"
                             class="meal-image"
                             data-fallback="<?= htmlspecialchars($fallbackSvg, ENT_QUOTES, 'UTF-8') ?>">
                    </div>
                    <span class="tag"><?= htmlspecialchars((string)($row['goal'] ?? 'Balanced'), ENT_QUOTES, 'UTF-8') ?></span>
                    <h3><?= htmlspecialchars((string)($row['title'] ?? 'Meal Plan'), ENT_QUOTES, 'UTF-8') ?></h3>
                    <p><?= htmlspecialchars($descShort, ENT_QUOTES, 'UTF-8') ?></p>
                    <div class="calories"><span>🔥</span> <?= (int)($row['calories'] ?? 0) ?> kcal/day</div>
                    <a href="auth/login.php" class="btn">View Plan</a>
                </article>
            <?php
                endforeach;
            else:
            ?>
                <div class="no-results">No meal plans found for this filter.</div>
            <?php endif; ?>
            </div>

        <?php else: ?>

            <div class="grid">
            <?php
            if ($specialty !== '') {
                $sql = "SELECT * FROM nutritionist WHERE certification = ? AND (status = 'approved' OR status = 'active' OR status IS NULL) ORDER BY id DESC";
                $stmt = $conn->prepare($sql);
                $stmt->execute([$specialty]);
            } else {
                $sql = "SELECT * FROM nutritionist WHERE status = 'approved' OR status = 'active' OR status IS NULL ORDER BY id DESC";
                $stmt = $conn->prepare($sql);
                $stmt->execute();
            }

            $nutritionists = $stmt->fetchAll(PDO::FETCH_ASSOC);

            if (!empty($nutritionists)):
                foreach ($nutritionists as $row):
                    $filename = trim((string)($row['profile_pic'] ?? ''));
                    $has_valid_image = false;
                    $profile_img = "";

                    if ($filename !== '' && $filename !== 'default_avatar.png') {
                        if (preg_match('#^(https?://|/)#i', $filename)) {
                            $profile_img = $filename;
                            $has_valid_image = true;
                        } else {
                            $cleanPic = ltrim($filename, '/');
                            if (file_exists(__DIR__ . "/uploads/profile_pics/" . basename($cleanPic))) {
                                $profile_img = "uploads/profile_pics/" . basename($cleanPic);
                                $has_valid_image = true;
                            } elseif (file_exists(__DIR__ . "/" . $cleanPic)) {
                                $profile_img = $cleanPic;
                                $has_valid_image = true;
                            }
                        }
                    }
            ?>
                <article class="card nutritionist-card">
                    <?php if ($has_valid_image): ?>
                        <img src="<?= htmlspecialchars($profile_img, ENT_QUOTES, 'UTF-8') ?>"
                             class="avatar"
                             alt="<?= htmlspecialchars((string)($row['fullname'] ?? 'Nutritionist'), ENT_QUOTES, 'UTF-8') ?>">
                    <?php else: ?>
                        <div class="avatar-initials">
                            <?= htmlspecialchars(getInitials($row['fullname'] ?? 'N'), ENT_QUOTES, 'UTF-8') ?>
                        </div>
                    <?php endif; ?>

                    <h3><?= htmlspecialchars((string)($row['fullname'] ?? 'Nutritionist'), ENT_QUOTES, 'UTF-8') ?></h3>
                    <p class="cert-text"><?= htmlspecialchars((string)($row['certification'] ?? 'Certified Nutritionist'), ENT_QUOTES, 'UTF-8') ?></p>
                    <div class="experience">
                        <?= (int)($row['experience'] ?? 0) ?> years experience
                    </div>
                    <a href="auth/login.php" class="btn">Consult Expert <span>→</span></a>
                </article>
            <?php
                endforeach;
            else:
            ?>
                <div class="no-results">No nutritionists found.</div>
            <?php endif; ?>
            </div>

        <?php endif; ?>
    </main>

<script nonce="<?= htmlspecialchars($nonce, ENT_QUOTES, 'UTF-8') ?>">
document.addEventListener('DOMContentLoaded', () => {
    const navbar = document.querySelector('.navbar');
    const navLinks = document.querySelector('.nav-links');

    if (navbar && navLinks) {
        const toggle = document.createElement('button');
        toggle.className = 'mobile-toggle';
        toggle.type = 'button';
        toggle.setAttribute('aria-label', 'Toggle navigation');
        toggle.setAttribute('aria-expanded', 'false');
        toggle.innerHTML = '<span></span><span></span><span></span>';
        navbar.appendChild(toggle);

        toggle.addEventListener('click', () => {
            const open = navLinks.classList.toggle('open');
            toggle.classList.toggle('active', open);
            toggle.setAttribute('aria-expanded', open ? 'true' : 'false');
        });

        navLinks.querySelectorAll('a').forEach(link => {
            link.addEventListener('click', () => {
                navLinks.classList.remove('open');
                toggle.classList.remove('active');
                toggle.setAttribute('aria-expanded', 'false');
            });
        });

        document.addEventListener('click', e => {
            if (!navbar.contains(e.target)) {
                navLinks.classList.remove('open');
                toggle.classList.remove('active');
                toggle.setAttribute('aria-expanded', 'false');
            }
        });
    }

    const updateNavbar = () => {
        if (navbar) navbar.classList.toggle('scrolled', window.scrollY > 12);
    };
    updateNavbar();
    window.addEventListener('scroll', updateNavbar, { passive: true });

    const goalSelect = document.getElementById('goalFilterSelect');
    const goalForm = document.getElementById('goalFilterForm');
    if (goalSelect && goalForm) {
        goalSelect.addEventListener('change', () => goalForm.submit());
    }

    document.querySelectorAll('img.meal-image[data-fallback]').forEach(img => {
        img.addEventListener('error', function () {
            const fb = this.getAttribute('data-fallback');
            if (fb && this.src !== fb) {
                this.src = fb;
            }
        });
    });
});
</script>
</body>
</html>
