<?php
/** Sign-in page (server-rendered; the form posts back to this file). */
require_once __DIR__ . '/includes/bootstrap.php';

if (is_logged_in()) {
    redirect(url('dashboard'));
}

$roles = [
    ['id' => 'admin', 'label' => 'Admin', 'user' => 'admin'],
    ['id' => 'supervisor', 'label' => 'Supervisor', 'user' => 'supervisor_forge'],
    ['id' => 'accounts', 'label' => 'Accounts', 'user' => 'accounts'],
    ['id' => 'hr', 'label' => 'HR', 'user' => 'hr'],
];
$selectedRole = get('role', 'admin');
$defaultUser = 'admin';
foreach ($roles as $r) if ($r['id'] === $selectedRole) $defaultUser = $r['user'];
$error = '';
$username = $defaultUser;

if (is_post()) {
    csrf_verify();
    $username = post('username');
    $password = (string)($_POST['password'] ?? '');
    if ($username === '' || $password === '') {
        $error = 'Enter username and password';
    } else {
        $stmt = $pdo->prepare('SELECT id, name, username, password, role, companyIds FROM users WHERE username = ? LIMIT 1');
        $stmt->execute([$username]);
        $user = $stmt->fetch();
        if (!$user || !password_verify($password, $user['password'])) {
            $error = 'Invalid username or password';
        } else {
            session_regenerate_id(true);
            $ids = $user['companyIds'] !== '' ? explode(',', $user['companyIds']) : [];
            $_SESSION['userId'] = $user['id'];
            $_SESSION['userName'] = $user['name'];
            $_SESSION['role'] = $user['role'];
            $_SESSION['companyIds'] = $ids;
            $_SESSION['companyId'] = $ids[0] ?? null;
            redirect(url('dashboard'));
        }
    }
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<title>Turbo Group ERP | Process Management System</title>
<link href="https://cdnjs.cloudflare.com/ajax/libs/bootstrap/5.3.3/css/bootstrap.min.css" rel="stylesheet">
<link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.5.1/css/all.min.css">
<link href="https://fonts.googleapis.com/css2?family=Inter:wght@400;500;600;700;800&family=JetBrains+Mono:wght@400;500;600&display=swap" rel="stylesheet">
<link href="<?php echo h(asset('css/style.css')); ?>?v=<?php echo filemtime(APP_ROOT . '/assets/css/style.css'); ?>" rel="stylesheet">
</head>
<body>
<div id="loginScreen">
    <div class="login-visual">
      <div class="login-glow"></div>
      <div class="login-embers">
        <span style="left:18%;animation-delay:0s"></span>
        <span style="left:32%;animation-delay:1.2s"></span>
        <span style="left:10%;animation-delay:2.4s"></span>
        <span style="left:24%;animation-delay:3.6s"></span>
      </div>
      <div class="login-visual-content">
        <div class="login-mark">TG</div>
        <h1>Turbo Group ERP</h1>
        <p class="tagline">One system across three plants — raw steel and polymer in, inspected and invoiced product out.</p>
        <div class="login-process">
          <span class="step">Cutting</span><span class="arrow">→</span>
          <span class="step">Forging</span><span class="arrow">→</span>
          <span class="step">Machining</span><span class="arrow">→</span>
          <span class="step">Inspection</span><span class="arrow">→</span>
          <span class="step">Dispatch</span>
        </div>
        <div class="login-plants">
          <div><b>3</b><span>Plants</span></div>
          <div><b>12h</b><span>Shift Cycle</span></div>
          <div><b>GST</b><span>Ready Billing</span></div>
        </div>
      </div>
    </div>
    <div class="login-form-panel">
      <div class="login-card-v2">
        <h4>Sign in</h4>
        <p class="sub">Access your plant's production and accounts workspace</p>
        <div class="role-seg">
          <?php foreach ($roles as $r): ?>
          <a class="opt <?php echo $r['id'] === $selectedRole ? 'active' : ''; ?>" href="?role=<?php echo h($r['id']); ?>" style="text-decoration:none"><?php echo h($r['label']); ?></a>
          <?php endforeach; ?>
        </div>
        <?php if ($error): ?><div class="pp-flash pp-flash-error" style="animation:none"><?php echo h($error); ?></div><?php endif; ?>
        <form method="post" action="login.php?role=<?php echo h($selectedRole); ?>">
          <?php echo csrf_field(); ?>
          <div class="login-input-group"><label>USERNAME</label><input type="text" name="username" value="<?php echo h($username); ?>" required autofocus></div>
          <div class="login-input-group"><label>PASSWORD</label><input type="password" name="password" value="demo1234" required></div>
          <button class="btn-login" type="submit">Sign in</button>
        </form>
      </div>
    </div>
</div>
<script src="<?php echo h(asset('js/ajax-forms.js')); ?>?v=<?php echo filemtime(APP_ROOT . '/assets/js/ajax-forms.js'); ?>"></script>
</body>
</html>
