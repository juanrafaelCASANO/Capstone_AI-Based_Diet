<?php
require_once 'config.php';

$nonce = $csp_nonce ?? (defined('CSP_NONCE') ? CSP_NONCE : base64_encode(random_bytes(16)));

$success_status = false;
$error_message = '';

if ($_SERVER["REQUEST_METHOD"] === "POST") {
    $name = trim((string)($_POST['name'] ?? ''));
    $email = trim((string)($_POST['email'] ?? ''));
    $message = trim((string)($_POST['message'] ?? ''));

    if ($name === '' || $email === '' || $message === '') {
        $error_message = 'Please fill in all required fields.';
    } elseif (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
        $error_message = 'Please enter a valid email address.';
    } elseif (!isset($conn)) {
        $error_message = 'Database connection is not initialized in config.php.';
    } else {
        try {
            $sql = "INSERT INTO contact_messages (name, email, message) VALUES (:name, :email, :message)";

            if ($conn instanceof PDO) {
                $stmt = $conn->prepare($sql);
                $stmt->execute([
                    ':name' => $name,
                    ':email' => $email,
                    ':message' => $message
                ]);
                $success_status = true;
            } elseif (class_exists('mysqli') && ($conn instanceof mysqli)) {
                $mysqliSql = "INSERT INTO contact_messages (name, email, message) VALUES (?, ?, ?)";
                $stmt = $conn->prepare($mysqliSql);
                if (!$stmt) {
                    throw new Exception($conn->error);
                }
                $stmt->bind_param("sss", $name, $email, $message);
                if (!$stmt->execute()) {
                    throw new Exception($stmt->error);
                }
                $stmt->close();
                $success_status = true;
            } else {
                $error_message = 'Unsupported database connection type in config.php.';
            }
        } catch (Throwable $e) {
            $error_message = 'Error sending message: ' . $e->getMessage();
        }
    }
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <title>Contact Us - AI-Based Diet & Nutritional Planner</title>
    <link rel="icon" href="data:image/svg+xml,<svg xmlns=%22http://www.w3.org/2000/svg%22 viewBox=%220 0 100 100%22><text y=%22.9em%22 font-size=%2290%22>🥗</text></svg>">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <meta name="theme-color" content="#071a12">
    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
    <link href="https://fonts.googleapis.com/css2?family=DM+Sans:wght@400;500;600;700&family=Manrope:wght@500;600;700;800&display=swap" rel="stylesheet">

    <style nonce="<?= htmlspecialchars($nonce, ENT_QUOTES, 'UTF-8') ?>">
        :root {
            --bg: #f5f8f6;
            --surface: #ffffff;
            --surface-2: #f1f6f3;
            --text: #102019;
            --muted: #5f7068;
            --line: rgba(16, 32, 25, 0.10);
            --primary: #16a36a;
            --primary-dark: #08734a;
            --primary-soft: #e3f6ed;
            --danger: #b42318;
            --danger-soft: #fef3f2;
            --dark: #071a12;
            --dark-2: #0d281d;
            --shadow: 0 24px 64px rgba(7, 26, 18, 0.08);
            --radius: 26px;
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
            font-family: 'DM Sans', system-ui, -apple-system, BlinkMacSystemFont, "Segoe UI", sans-serif;
            background:
                radial-gradient(circle at 12% 10%, rgba(22, 163, 106, 0.08), transparent 28rem),
                radial-gradient(circle at 88% 15%, rgba(8, 115, 74, 0.06), transparent 26rem),
                var(--bg);
            color: var(--text);
            overflow-x: hidden;
            line-height: 1.5;
        }

        body.menu-open {
            overflow: hidden;
        }

        a {
            text-decoration: none;
            color: inherit;
        }

        button,
        input,
        textarea {
            font: inherit;
        }

        img {
            max-width: 100%;
            display: block;
        }

        .page-shell {
            width: min(1440px, 100%);
            margin: 0 auto;
        }

        /* Navbar */
        .navbar {
            position: sticky;
            top: 0;
            z-index: 1000;
            height: 76px;
            display: flex;
            align-items: center;
            justify-content: space-between;
            padding: 0 clamp(18px, 5vw, 72px);
            background: rgba(255, 255, 255, 0.88);
            border-bottom: 1px solid rgba(16, 32, 25, 0.07);
            backdrop-filter: blur(16px);
            -webkit-backdrop-filter: blur(16px);
            transition: box-shadow 0.25s ease, background 0.25s ease;
        }

        .navbar.scrolled {
            box-shadow: 0 10px 30px rgba(7, 26, 18, 0.07);
            background: rgba(255, 255, 255, 0.96);
        }

        .logo {
            display: inline-flex;
            align-items: center;
            gap: 11px;
            font-family: 'Manrope', sans-serif;
            font-size: 19px;
            font-weight: 800;
            letter-spacing: -0.35px;
            white-space: nowrap;
        }

        .logo-mark {
            width: 38px;
            height: 38px;
            display: grid;
            place-items: center;
            border-radius: 12px;
            background: linear-gradient(145deg, #20bd7a, #078452);
            box-shadow: 0 8px 20px rgba(22, 163, 106, 0.22);
            font-size: 20px;
        }

        .logo span {
            color: var(--dark);
        }

        .nav-links {
            display: flex;
            align-items: center;
            gap: 6px;
        }

        .nav-links a {
            padding: 9px 14px;
            border-radius: 11px;
            color: #3f5048;
            font-weight: 600;
            font-size: 14px;
            transition: background 0.2s ease, color 0.2s ease;
        }

        .nav-links a:not(.btn-primary):hover,
        .nav-links a.nav-link-active:not(.btn-primary) {
            color: var(--primary-dark);
            background: var(--primary-soft);
        }

        .btn-primary {
            display: inline-flex;
            align-items: center;
            justify-content: center;
            gap: 8px;
            padding: 0 20px;
            border-radius: 13px;
            font-weight: 700;
            font-size: 14px;
            cursor: pointer;
            border: none;
            color: #ffffff !important;
            background: linear-gradient(135deg, #19ad70, #078151);
            box-shadow: 0 10px 24px rgba(8, 129, 81, 0.2);
            transition: transform 0.2s ease, box-shadow 0.2s ease, filter 0.2s ease;
        }

        .btn-primary:hover {
            transform: translateY(-2px);
            box-shadow: 0 14px 28px rgba(8, 129, 81, 0.28);
            filter: saturate(1.05);
        }

        .nav-links .btn-primary {
            margin-left: 6px;
            padding: 0 17px;
            min-height: 42px;
        }

        .menu-toggle {
            display: none;
            width: 44px;
            height: 44px;
            border: 1px solid var(--line);
            border-radius: 12px;
            background: #ffffff;
            cursor: pointer;
            align-items: center;
            justify-content: center;
            flex-direction: column;
            gap: 5px;
        }

        .menu-toggle span {
            width: 19px;
            height: 2px;
            border-radius: 4px;
            background: var(--dark);
            transition: transform 0.25s ease, opacity 0.25s ease;
        }

        .menu-toggle.active span:nth-child(1) {
            transform: translateY(7px) rotate(45deg);
        }

        .menu-toggle.active span:nth-child(2) {
            opacity: 0;
        }

        .menu-toggle.active span:nth-child(3) {
            transform: translateY(-7px) rotate(-45deg);
        }

        /* Contact Section */
        .contact-hero {
            min-height: calc(100vh - 76px);
            padding: clamp(32px, 5vw, 68px) clamp(18px, 5vw, 72px);
            display: flex;
            align-items: center;
            justify-content: center;
        }

        .contact-card {
            width: 100%;
            max-width: 640px;
            padding: clamp(28px, 4.5vw, 46px);
            border-radius: var(--radius);
            background: #ffffff;
            border: 1px solid var(--line);
            box-shadow: var(--shadow);
        }

        .contact-eyebrow {
            display: inline-block;
            font-size: 12px;
            font-weight: 700;
            text-transform: uppercase;
            letter-spacing: 0.08em;
            color: var(--primary-dark);
            background: var(--primary-soft);
            padding: 5px 11px;
            border-radius: 999px;
            margin-bottom: 12px;
        }

        .contact-card h1 {
            font-family: 'Manrope', sans-serif;
            font-size: clamp(30px, 3.8vw, 40px);
            font-weight: 800;
            letter-spacing: -1px;
            color: var(--dark);
            margin-bottom: 10px;
        }

        .contact-card p.subtitle {
            color: var(--muted);
            font-size: 15px;
            line-height: 1.6;
            margin-bottom: 28px;
        }

        .form-group {
            margin-bottom: 20px;
        }

        .form-group label {
            display: block;
            font-weight: 600;
            font-size: 14px;
            color: var(--dark-2);
            margin-bottom: 7px;
        }

        .form-control {
            width: 100%;
            padding: 13px 16px;
            border-radius: 13px;
            border: 1px solid rgba(16, 32, 25, 0.13);
            background: var(--surface-2);
            font-size: 14.5px;
            color: var(--text);
            transition: border-color 0.2s ease, background 0.2s ease, box-shadow 0.2s ease;
        }

        .form-control:focus {
            outline: none;
            border-color: var(--primary);
            background: #ffffff;
            box-shadow: 0 0 0 4px var(--primary-soft);
        }

        .form-control::placeholder {
            color: #93a19b;
        }

        textarea.form-control {
            resize: vertical;
            min-height: 132px;
        }

        .submit-btn {
            width: 100%;
            margin-top: 8px;
            font-size: 15px;
            min-height: 50px;
        }

        .alert-success,
        .alert-error {
            display: flex;
            align-items: center;
            gap: 12px;
            padding: 14px 18px;
            border-radius: 13px;
            margin-bottom: 24px;
            font-weight: 600;
            font-size: 14px;
        }

        .alert-success {
            background: var(--primary-soft);
            color: var(--primary-dark);
            border: 1px solid rgba(22, 163, 106, 0.22);
        }

        .alert-error {
            background: var(--danger-soft);
            color: var(--danger);
            border: 1px solid rgba(180, 35, 24, 0.22);
        }

        .alert-icon {
            width: 26px;
            height: 26px;
            background: var(--primary);
            color: #ffffff;
            display: grid;
            place-items: center;
            border-radius: 50%;
            font-size: 12px;
            font-weight: 700;
            flex-shrink: 0;
        }

        .alert-error .alert-icon {
            background: var(--danger);
        }

        @media (max-width: 980px) {
            .navbar {
                height: 70px;
            }

            .nav-links {
                position: fixed;
                left: 16px;
                right: 16px;
                top: 76px;
                padding: 12px;
                display: flex;
                flex-direction: column;
                align-items: stretch;
                gap: 4px;
                background: rgba(255, 255, 255, 0.98);
                border: 1px solid var(--line);
                border-radius: 18px;
                box-shadow: 0 20px 50px rgba(7, 26, 18, 0.14);
                backdrop-filter: blur(16px);
                opacity: 0;
                visibility: hidden;
                transform: translateY(-10px);
                transition: opacity 0.2s ease, transform 0.2s ease, visibility 0.2s ease;
            }

            .nav-links.open {
                opacity: 1;
                visibility: visible;
                transform: none;
            }

            .nav-links a {
                width: 100%;
                padding: 12px 14px;
            }

            .nav-links .btn-primary {
                margin: 4px 0 0;
            }

            .menu-toggle {
                display: flex;
            }
        }

        @media (max-width: 640px) {
            .logo {
                font-size: 16px;
            }

            .logo-mark {
                width: 36px;
                height: 36px;
                border-radius: 11px;
                font-size: 18px;
            }

            .contact-hero {
                padding: 28px 16px;
                align-items: flex-start;
            }

            .contact-card {
                padding: 24px 18px;
                border-radius: 22px;
            }
        }
    </style>
</head>

<body>
<div class="page-shell">

    <header class="navbar" id="navbar">
        <a href="index.php" class="logo" aria-label="AI Diet Planner home">
            <span class="logo-mark">🥗</span>
            <span>AI Diet Planner</span>
        </a>

        <button class="menu-toggle" id="menuToggle" type="button" aria-label="Toggle navigation" aria-expanded="false">
            <span></span><span></span><span></span>
        </button>

        <nav class="nav-links" id="navLinks" aria-label="Main navigation">
            <a href="browse.php">Browse</a>
            <a href="about.php">About</a>
            <a href="contact.php" class="nav-link-active">Contact Us</a>
            <a href="auth/login.php">Sign In</a>
            <a href="auth/register.php" class="btn-primary">Get Started <span>→</span></a>
        </nav>
    </header>

    <main>
        <section class="contact-hero">
            <div class="contact-card">
                <span class="contact-eyebrow">Support &amp; Inquiries</span>
                <h1>Contact Us</h1>
                <p class="subtitle">Have questions, feedback, or need assistance? Our team is here to help you with your nutrition journey.</p>

                <?php if ($success_status): ?>
                    <div class="alert-success" role="status">
                        <div class="alert-icon">✓</div>
                        <div>Your message has been sent! Our team will get back to you soon.</div>
                    </div>
                <?php elseif ($error_message !== ''): ?>
                    <div class="alert-error" role="alert">
                        <div class="alert-icon">!</div>
                        <div><?php echo htmlspecialchars($error_message, ENT_QUOTES, 'UTF-8'); ?></div>
                    </div>
                <?php endif; ?>

                <form method="POST" action="contact.php">
                    <div class="form-group">
                        <label for="name">Full Name</label>
                        <input type="text"
                               id="name"
                               name="name"
                               class="form-control"
                               placeholder="Enter your full name"
                               value="<?php echo !$success_status ? htmlspecialchars((string)($_POST['name'] ?? ''), ENT_QUOTES, 'UTF-8') : ''; ?>"
                               required>
                    </div>

                    <div class="form-group">
                        <label for="email">Email Address</label>
                        <input type="email"
                               id="email"
                               name="email"
                               class="form-control"
                               placeholder="Enter your email address"
                               value="<?php echo !$success_status ? htmlspecialchars((string)($_POST['email'] ?? ''), ENT_QUOTES, 'UTF-8') : ''; ?>"
                               required>
                    </div>

                    <div class="form-group">
                        <label for="message">Message</label>
                        <textarea id="message"
                                  name="message"
                                  class="form-control"
                                  placeholder="How can we help you?"
                                  required><?php echo !$success_status ? htmlspecialchars((string)($_POST['message'] ?? ''), ENT_QUOTES, 'UTF-8') : ''; ?></textarea>
                    </div>

                    <button type="submit" class="btn-primary submit-btn">Send Message <span>→</span></button>
                </form>
            </div>
        </section>
    </main>
</div>

<script nonce="<?= htmlspecialchars($nonce, ENT_QUOTES, 'UTF-8') ?>">
(() => {
    const navbar = document.getElementById('navbar');
    const menuToggle = document.getElementById('menuToggle');
    const navLinks = document.getElementById('navLinks');

    function closeMenu() {
        navLinks?.classList.remove('open');
        menuToggle?.classList.remove('active');
        menuToggle?.setAttribute('aria-expanded', 'false');
        document.body.classList.remove('menu-open');
    }

    menuToggle?.addEventListener('click', () => {
        if (!navLinks || !menuToggle) return;
        const isOpen = navLinks.classList.toggle('open');
        menuToggle.classList.toggle('active', isOpen);
        menuToggle.setAttribute('aria-expanded', isOpen ? 'true' : 'false');
        document.body.classList.toggle('menu-open', isOpen);
    });

    navLinks?.querySelectorAll('a').forEach(link => {
        link.addEventListener('click', closeMenu);
    });

    window.addEventListener('resize', () => {
        if (window.innerWidth > 980) closeMenu();
    });

    const updateNavbar = () => {
        navbar?.classList.toggle('scrolled', window.scrollY > 10);
    };
    updateNavbar();
    window.addEventListener('scroll', updateNavbar, { passive: true });
})();
</script>
</body>
</html>
