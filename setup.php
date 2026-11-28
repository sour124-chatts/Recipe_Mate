<?php
declare(strict_types=1);
require __DIR__ . '/config.php';

$pdo = db();
$userCount = (int) $pdo->query('SELECT COUNT(*) FROM users')->fetchColumn();
$error = '';

if ($userCount > 0) {
    header('Location: index.php');
    exit;
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $token = (string) ($_POST['csrf'] ?? '');
    if (!hash_equals($_SESSION['setup_csrf'] ?? '', $token)) {
        $error = 'Your session expired. Refresh the page and try again.';
    } else {
        $name = trim((string) ($_POST['name'] ?? ''));
        $email = strtolower(trim((string) ($_POST['email'] ?? '')));
        $password = (string) ($_POST['password'] ?? '');
        $confirm = (string) ($_POST['confirm_password'] ?? '');

        if ($name === '' || !filter_var($email, FILTER_VALIDATE_EMAIL)) {
            $error = 'Enter your name and a valid email address.';
        } elseif (strlen($password) < 10) {
            $error = 'Choose a password with at least 10 characters.';
        } elseif ($password !== $confirm) {
            $error = 'The passwords do not match.';
        } else {
            try {
                $stmt = $pdo->prepare("INSERT INTO users (name, email, password_hash, role) VALUES (?, ?, ?, 'admin')");
                $stmt->execute([$name, $email, password_hash($password, PASSWORD_DEFAULT)]);
                session_regenerate_id(true);
                $_SESSION['user_id'] = (int) $pdo->lastInsertId();
                $_SESSION['user_name'] = $name;
                $_SESSION['user_role'] = 'admin';
                header('Location: index.php');
                exit;
            } catch (PDOException $e) {
                $error = 'Could not create the administrator. Check that this email is not already in use.';
            }
        }
    }
}

if (empty($_SESSION['setup_csrf'])) {
    $_SESSION['setup_csrf'] = bin2hex(random_bytes(32));
}
?>
<!doctype html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Set up <?= htmlspecialchars(APP_NAME, ENT_QUOTES, 'UTF-8') ?></title>
    <link rel="stylesheet" href="assets/style.css">
</head>
<body class="auth-page">
<main class="auth-card">
    <a class="brand brand-large" href="setup.php"><span class="brand-mark">P</span> ProjectFlow</a>
    <p class="eyebrow">FIRST-TIME SETUP</p>
    <h1>Create your administrator</h1>
    <p class="muted">This account manages users, projects, and system activity.</p>
    <?php if ($error !== ''): ?><div class="alert alert-error"><?= htmlspecialchars($error, ENT_QUOTES, 'UTF-8') ?></div><?php endif; ?>
    <form method="post" class="stack">
        <input type="hidden" name="csrf" value="<?= htmlspecialchars($_SESSION['setup_csrf'], ENT_QUOTES, 'UTF-8') ?>">
        <label>Your name<input name="name" maxlength="120" required value="<?= htmlspecialchars((string) ($_POST['name'] ?? ''), ENT_QUOTES, 'UTF-8') ?>"></label>
        <label>Email address<input type="email" name="email" maxlength="190" required value="<?= htmlspecialchars((string) ($_POST['email'] ?? ''), ENT_QUOTES, 'UTF-8') ?>"></label>
        <label>Password <span class="hint">10 characters minimum</span><input type="password" name="password" minlength="10" required autocomplete="new-password"></label>
        <label>Confirm password<input type="password" name="confirm_password" minlength="10" required autocomplete="new-password"></label>
        <button class="button button-primary button-full" type="submit">Create administrator account</button>
    </form>
    <p class="small muted">Setup closes automatically after the first administrator is created.</p>
</main>
</body>
</html>
