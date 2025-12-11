    <?php
    session_start();

    // Koneksi database (mysqli)
    $db_host = 'localhost';
    $db_user = 'root';
    $db_pass = '';
    $db_name = 'VynjamRuang';

    $mysqli = @new mysqli($db_host, $db_user, $db_pass, $db_name);
    if ($mysqli->connect_errno) {
        die('Koneksi database gagal: ' . $mysqli->connect_error);
    }

    $error = '';
    $success = '';
    $activeForm = 'login'; // default tampil login

    // Proses Register
    if (isset($_POST['action']) && $_POST['action'] === 'register') {
        $activeForm = 'register';
        $username = trim($_POST['reg_username'] ?? '');
        $nik = trim($_POST['reg_nik'] ?? '');
        $password = $_POST['reg_password'] ?? '';

        if ($username === '' || $nik === '' || $password === '') {
            $error = 'Semua field harus diisi!';
        } elseif (strlen($password) < 6) {
            $error = 'Password minimal 6 karakter!';
        } else {
            // Cek apakah username/nik sudah ada
            $stmt = $mysqli->prepare('SELECT id FROM users WHERE username = ? OR nik = ? LIMIT 1');
            $stmt->bind_param('ss', $username, $nik);
            $stmt->execute();
            $stmt->store_result();
            if ($stmt->num_rows > 0) {
                $error = 'Username atau NIK sudah terdaftar!';
            } else {
                $hashed = password_hash($password, PASSWORD_DEFAULT);
                $role = 'user';
                $ins = $mysqli->prepare('INSERT INTO users (username, nik, password, role) VALUES (?,?,?,?)');
                $ins->bind_param('ssss', $username, $nik, $hashed, $role);
                if ($ins->execute()) {
                    $success = 'Registrasi berhasil! Silakan login.';
                    $activeForm = 'login';
                } else {
                    $error = 'Gagal menyimpan data: ' . $mysqli->error;
                }
                $ins->close();
            }
            $stmt->close();
        }
    }

    // Proses Login
    if (isset($_POST['action']) && $_POST['action'] === 'login') {
        $activeForm = 'login';
        $username = trim($_POST['log_username'] ?? '');
        $password = $_POST['log_password'] ?? '';

        if ($username === '' || $password === '') {
            $error = 'Username dan Password harus diisi!';
        } else {
            $stmt = $mysqli->prepare('SELECT id, username, nik, password, role FROM users WHERE username = ? LIMIT 1');
            $stmt->bind_param('s', $username);
            $stmt->execute();
            $result = $stmt->get_result();
            if ($row = $result->fetch_assoc()) {
                if (password_verify($password, $row['password'])) {
                    $_SESSION['user_id'] = $row['id'];
                    $_SESSION['username'] = $row['username'];
                    $_SESSION['nik'] = $row['nik'];
                    $_SESSION['role'] = $row['role'];
                    if ($row['role'] === 'admin') {
                        header('Location: ../Admin/dashboard_admin.php');
                    } else {
                        header('Location: ../User/dashboard_user.php');
                    }
                    exit;
                } else {
                    $error = 'Username atau Password salah!';
                }
            } else {
                $error = 'Username atau Password salah!';
            }
            $stmt->close();
        }
    }
    ?>
    <!DOCTYPE html>
    <html lang="id">
    <head>
        <meta charset="UTF-8">
        <meta name="viewport" content="width=device-width, initial-scale=1.0">
        <title>Login & Register - VynjamRuang</title>
        <link rel="stylesheet" href="login_register.css?v=<?php echo time(); ?>">
        <link href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.0.0/css/all.min.css" rel="stylesheet">
    </head>
    <body>
        <div class="auth-container<?php echo $activeForm === 'register' ? ' active' : ''; ?>" id="authContainer">
            <!-- Sliding Info Panel -->
            <div class="info-panel">
                <div class="panel-content panel-login" id="panelLogin">
                    <h2>REGISTER</h2>
                    <p>Log In kalau sudah punya akun</p>
                    <p><span class="accent">Register</span> kalau belum punya akun</p>
                    <button class="btn panel-btn" id="toRegister">REGISTER</button>
                </div>
                <div class="panel-content panel-register" id="panelRegister">
                    <h2>SIGN UP</h2>
                    <p>Register kalau belum punya akun</p>
                    <p><span class="accent">Log In</span> kalau Sudah punya akun</p>
                    <button class="btn panel-btn dark" id="toLogin">LOG IN</button>
                </div>
            </div>
            
            
            <!-- Forms Wrapper -->
            <div class="forms">
                <!-- Login Form -->
                <div class="form-box login-box" id="loginBox">
                    <img class="form-logo form-logo-right" src="../Logo_Perusahaan/Logo_Telkomakses.png" alt="Logo Telkom Akses">
                    <h3>LOG IN</h3>
                    <?php if (!empty($success) && $activeForm === 'login'): ?>
                        <div class="alert"><?php echo htmlspecialchars($success); ?></div>
                    <?php endif; ?>
                    <?php if (!empty($error) && $activeForm === 'login'): ?>
                        <div class="alert"><?php echo htmlspecialchars($error); ?></div>
                    <?php endif; ?>
                    <form method="post">
                        <input type="hidden" name="action" value="login">
                        <div class="form-group">
                            <input type="text" name="log_username" placeholder="Username" required value="<?php echo isset($_POST['log_username']) && $activeForm==='login' ? htmlspecialchars($_POST['log_username']) : ''; ?>">
                        </div>
                        <div class="form-group">
                            <input type="password" name="log_password" placeholder="Password" required>
                        </div>
                        <button type="submit" class="btn primary">MASUK</button>
                    </form>
                </div>

                <!-- Register Form -->
                <div class="form-register-box register-box" id="registerBox">
                    <img class="form-logo form-logo-left" src="../Logo_Perusahaan/Logo_Telkomakses.png" alt="Logo Telkom Akses">
                    <h3>REGISTER</h3>
                    <?php if (!empty($success) && $activeForm === 'register'): ?>
                        <div class="alert"><?php echo htmlspecialchars($success); ?></div>
                    <?php endif; ?>
                    <?php if (!empty($error) && $activeForm === 'register'): ?>
                        <div class="alert"><?php echo htmlspecialchars($error); ?></div>
                    <?php endif; ?>
                    <form method="post">
                        <input type="hidden" name="action" value="register">
                        <div class="form-group">
                            <input type="text" name="reg_username" placeholder="Username" required value="<?php echo isset($_POST['reg_username']) && $activeForm==='register' ? htmlspecialchars($_POST['reg_username']) : ''; ?>">
                        </div>
                        <div class="form-group">
                            <input type="text" name="reg_nik" placeholder="NIK" required value="<?php echo isset($_POST['reg_nik']) && $activeForm==='register' ? htmlspecialchars($_POST['reg_nik']) : ''; ?>">
                        </div>
                        <div class="form-group">
                            <input type="password" name="reg_password" placeholder="Password" required>
                        </div>
                        <button type="submit" class="btn secondary">BUAT AKUN</button>
                    </form>
                </div>
            </div>
        </div>

        <script src="login_register.js?v=<?php echo time(); ?>"></script>
    </body>
    </html>


