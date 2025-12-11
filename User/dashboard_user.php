<?php
session_start();

// Prevent caching and resubmit
header("Cache-Control: no-cache, no-store, must-revalidate, max-age=0");
header("Pragma: no-cache");
header("Expires: 0");
header("Last-Modified: " . gmdate("D, d M Y H:i:s") . " GMT");
header("ETag: " . md5(time() . rand()));
header("Vary: *");
header("Cache-Control: private, no-cache, no-store, must-revalidate");

// Cek apakah user sudah login
if (!isset($_SESSION['user_id'])) {
    header('Location: ../Login/login_register.php');
    exit;
}

// Jika user yang login adalah admin, redirect ke dashboard admin
if ($_SESSION['role'] === 'admin') {
    header('Location: ../Admin/dashboard_admin.php');
    exit;
}

// Koneksi database untuk ambil data user
$host = 'localhost';
$dbname = 'vynjamruang';
$username = 'root';
$password = '';

try {
    $pdo = new PDO("mysql:host=$host;dbname=$dbname", $username, $password);
    $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
    
    
    // Ambil data user yang sedang login
    $user_id = $_SESSION['user_id'];
    $stmt = $pdo->prepare("SELECT * FROM users WHERE id = ?");
    $stmt->execute([$user_id]);
    $user = $stmt->fetch();
    
    // Pastikan user ditemukan
    if (!$user) {
        session_destroy();
        header('Location: ../Login/login_register.php');
        exit;
    }

    // Helper untuk membentuk URL aset yang bisa diakses dari folder Admin/
    if (!function_exists('assetUrl')) {
        function assetUrl(?string $path): string {
            $path = $path ?? '';
            if ($path === '') return '';
            // Jika path tidak mengandung slash, anggap file di folder 'gambar/'
            if (strpos($path, '/') === false) {
                $path = 'gambar/' . $path;
            }
            // absolute or protocol
            if (preg_match('#^(https?:)?//#', $path) || str_starts_with($path, '/')) {
                return $path;
            }
            return '../' . ltrim($path, '/');
        }
    }
    
    // Helper aman untuk COUNT(*)
    $safeCount = function (PDO $pdo, string $sql, array $params = []) {
        try {
            $s = $pdo->prepare($sql);
            $s->execute($params);
            return (int) $s->fetchColumn();
        } catch (Throwable $t) {
            return 0;
        }
    };

    // Hitung statistik peminjaman user untuk bulan ini
    $currentMonth = date('Y-m');
    $totalBookings = $safeCount($pdo, 'SELECT COUNT(*) FROM bookings WHERE user_id = ? AND DATE_FORMAT(created_at, "%Y-%m") = ?', [$user_id, $currentMonth]);
    $approvedBookings = $safeCount($pdo, 'SELECT COUNT(*) FROM bookings WHERE user_id = ? AND status = "approved" AND DATE_FORMAT(created_at, "%Y-%m") = ?', [$user_id, $currentMonth]);
    $rejectedBookings = $safeCount($pdo, 'SELECT COUNT(*) FROM bookings WHERE user_id = ? AND status = "rejected" AND DATE_FORMAT(created_at, "%Y-%m") = ?', [$user_id, $currentMonth]);
    $completedBookings = $safeCount($pdo, 'SELECT COUNT(*) FROM bookings WHERE user_id = ? AND status = "approved" AND date < CURDATE() AND DATE_FORMAT(created_at, "%Y-%m") = ?', [$user_id, $currentMonth]);
    
    // Hitung hari tersisa dalam bulan ini untuk countdown
    $lastDayOfMonth = date('t');
    $currentDay = date('j');
    $daysRemaining = $lastDayOfMonth - $currentDay;

    // Ambil kolom tabel rooms untuk kompatibilitas skema yang berbeda
    $roomColumns = [];
    try {
        $colsStmt = $pdo->query('SHOW COLUMNS FROM rooms');
        $roomColumns = array_map(function($row){ return $row['Field']; }, $colsStmt->fetchAll(PDO::FETCH_ASSOC));
    } catch (Throwable $t) {
        $roomColumns = [];
    }

    // CRUD Ruangan
    $flashMessage = '';
    if (!function_exists('handleRoomImageUpload')) {
        function handleRoomImageUpload(): string {
            // Check if file was uploaded
            if (!isset($_FILES['image_file']) || $_FILES['image_file']['error'] !== UPLOAD_ERR_OK) {
                return '';
            }
            
            $tmp = $_FILES['image_file']['tmp_name'];
            $size = $_FILES['image_file']['size'] ?? 0;
            
            // Check file size (max 5MB)
            if ($size <= 0 || $size > 5 * 1024 * 1024) {
                return '';
            }
            
            // Check if file is a valid image
            $info = @getimagesize($tmp);
            if (!$info) {
                return '';
            }
            
            $mime = $info['mime'] ?? '';
            $allowed = ['image/jpeg','image/png','image/webp'];
            if (!in_array($mime, $allowed, true)) {
                return '';
            }

            $rootDir = dirname(__DIR__);
            // Simpan ke folder web-accessible 'gambar'
            $uploadDir = $rootDir . '/gambar';
            
            // Create upload directory if it doesn't exist
            if (!is_dir($uploadDir)) {
                if (!@mkdir($uploadDir, 0775, true)) {
                    return '';
                }
            }

            // Generate unique filename
            $ext = $mime === 'image/png' ? 'png' : ($mime === 'image/webp' ? 'webp' : 'jpg');
            $filename = 'room-'.time().'-'.bin2hex(random_bytes(3)).'.'.$ext;
            $dstPath = $uploadDir . '/' . $filename;

            // Try to process image (resize to square)
            $srcW = $info[0];
            $srcH = $info[1];
            
            if (function_exists('imagecreatetruecolor') && function_exists('imagecopyresampled')) {
                $outW = 800; // final square size
            $square = min($srcW, $srcH);
            $srcX = (int) max(0, ($srcW - $square) / 2);
            $srcY = (int) max(0, ($srcH - $square) / 2);

            $create = function($mime, $file) {
                switch ($mime) {
                    case 'image/jpeg': return imagecreatefromjpeg($file);
                    case 'image/png': return imagecreatefrompng($file);
                    case 'image/webp': return function_exists('imagecreatefromwebp') ? imagecreatefromwebp($file) : null;
                }
                return null;
            };
                
            $srcImg = $create($mime, $tmp);
                if ($srcImg) {
            $dstImg = imagecreatetruecolor($outW, $outW);
            imagecopyresampled($dstImg, $srcImg, 0, 0, $srcX, $srcY, $outW, $outW, $square, $square);
                    
                    // Save as JPEG
                    $jpegFilename = 'room-'.time().'-'.bin2hex(random_bytes(3)).'.jpg';
                    $jpegPath = $uploadDir . '/' . $jpegFilename;
                    
                    if (imagejpeg($dstImg, $jpegPath, 85)) {
            imagedestroy($srcImg);
            imagedestroy($dstImg);
                        // Kembalikan path yang bisa diakses browser
                        return 'gambar/' . $jpegFilename;
                    }
                    
                    imagedestroy($srcImg);
                    imagedestroy($dstImg);
                }
            }
            
            // Fallback: just move the original file
            if (@move_uploaded_file($tmp, $dstPath)) {
                // Kembalikan path yang bisa diakses browser
                return 'gambar/' . $filename;
            }
            
            return '';
        }
    }

    // --- PERBAIKAN: Tampilkan pesan error jika gagal tambah ruangan ---
    if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['room_action'])) {
        $action = $_POST['room_action'];
        $rid = isset($_POST['room_id']) ? (int)$_POST['room_id'] : 0;
        $name = trim($_POST['name'] ?? '');
        $capacity = (int)($_POST['capacity'] ?? 0);
        $description = trim($_POST['description'] ?? '');
        $status = trim($_POST['status'] ?? 'available');
        $uploadedUrl = handleRoomImageUpload();
        
        try {
            if ($action === 'check_name') {
                // Check if room name exists for real-time validation
                $checkStmt = $pdo->prepare('SELECT COUNT(*) FROM rooms WHERE name = ?');
                $checkStmt->execute([$name]);
                $exists = $checkStmt->fetchColumn() > 0;
                
                if (isset($_SERVER['HTTP_X_REQUESTED_WITH']) && strtolower($_SERVER['HTTP_X_REQUESTED_WITH']) == 'xmlhttprequest') {
                    header('Content-Type: application/json');
                    echo json_encode(['exists' => $exists]);
                    exit;
                }
            } elseif ($action === 'create') {
                // Check if room name already exists
                $checkStmt = $pdo->prepare('SELECT COUNT(*) FROM rooms WHERE name = ?');
                $checkStmt->execute([$name]);
                $exists = $checkStmt->fetchColumn() > 0;
                
                if ($exists) {
                    $flashMessage = 'Error: Nama ruangan sudah ada. Gunakan nama yang berbeda.';
                } else {
                // Susun kolom secara dinamis agar tidak gagal jika kolom tertentu tidak ada
                $cols = ['name','capacity','description'];
                $vals = [$name, $capacity, $description];
                if (in_array('image_url', $roomColumns, true)) { $cols[] = 'image_url'; $vals[] = $uploadedUrl; }
                if (in_array('status', $roomColumns, true)) { $cols[] = 'status'; $vals[] = $status; }
                $placeholders = implode(',', array_fill(0, count($cols), '?'));
                $sql = 'INSERT INTO rooms ('.implode(',', $cols).') VALUES ('.$placeholders.')';
                $ins = $pdo->prepare($sql);
                $ins->execute($vals);
                $flashMessage = 'Ruangan berhasil ditambahkan.';
                }
            } elseif ($action === 'update' && $rid > 0) {
                // Check if room name already exists (excluding current room)
                $checkStmt = $pdo->prepare('SELECT COUNT(*) FROM rooms WHERE name = ? AND id != ?');
                $checkStmt->execute([$name, $rid]);
                $exists = $checkStmt->fetchColumn() > 0;
                
                if ($exists) {
                    $flashMessage = 'Error: Nama ruangan sudah ada. Gunakan nama yang berbeda.';
                } else {
                $sets = ['name = ?','capacity = ?','description = ?'];
                $vals = [$name, $capacity, $description];
                if ($uploadedUrl !== '' && in_array('image_url', $roomColumns, true)) { $sets[] = 'image_url = ?'; $vals[] = $uploadedUrl; }
                if (in_array('status', $roomColumns, true)) { $sets[] = 'status = ?'; $vals[] = $status; }
                $vals[] = $rid;
                $sql = 'UPDATE rooms SET '.implode(',', $sets).' WHERE id = ?';
                $upd = $pdo->prepare($sql);
                $upd->execute($vals);
                $flashMessage = 'Ruangan berhasil diperbarui.';
                }
            } elseif ($action === 'update_image' && $rid > 0) {
                // Handle image upload only
                if ($uploadedUrl !== '' && in_array('image_url', $roomColumns, true)) {
                    $upd = $pdo->prepare('UPDATE rooms SET image_url = ? WHERE id = ?');
                    $upd->execute([$uploadedUrl, $rid]);
                    $flashMessage = 'Gambar ruangan berhasil diupload.';
                    if (isset($_SERVER['HTTP_X_REQUESTED_WITH']) && strtolower($_SERVER['HTTP_X_REQUESTED_WITH']) == 'xmlhttprequest') {
                        header('Content-Type: application/json');
                        echo json_encode(['success' => true, 'message' => $flashMessage, 'image_url' => $uploadedUrl, 'room_id' => $rid]);
                        exit;
                    }
                } else {
                    $flashMessage = 'Gagal mengupload gambar. Pastikan file valid dan tidak lebih dari 5MB.';
                }
            } elseif ($action === 'delete' && $rid > 0) {
                // Check if room has active bookings
                $bookingCheck = $pdo->prepare('SELECT COUNT(*) FROM bookings WHERE room_id = ? AND status IN ("approved", "ongoing", "pending") AND date >= CURDATE()');
                $bookingCheck->execute([$rid]);
                $hasActiveBookings = $bookingCheck->fetchColumn() > 0;
                
                if ($hasActiveBookings) {
                    $flashMessage = 'Error: Tidak dapat menghapus ruangan yang memiliki peminjaman aktif.';
                } else {
                $del = $pdo->prepare('DELETE FROM rooms WHERE id=?');
                $del->execute([$rid]);
                $flashMessage = 'Ruangan berhasil dihapus.';
                }
            }
        } catch (Throwable $t) {
            $flashMessage = 'Operasi gagal: '.$t->getMessage();
        }
        
        // For AJAX requests, return JSON response
        if (isset($_SERVER['HTTP_X_REQUESTED_WITH']) && strtolower($_SERVER['HTTP_X_REQUESTED_WITH']) == 'xmlhttprequest') {
            header('Content-Type: application/json');
            $isSuccess = strpos($flashMessage, 'Error:') === false;
            echo json_encode(['success' => $isSuccess, 'message' => $flashMessage]);
            exit;
        }
    }

    // Ambil daftar ruangan dengan status peminjaman
    $rooms = [];
    try {
        // Query sederhana untuk mengambil semua ruangan
        $rs = $pdo->query('SELECT * FROM rooms ORDER BY id ASC');
        $rooms = $rs->fetchAll(PDO::FETCH_ASSOC) ?: [];
        
        
        // Update status ruangan berdasarkan peminjaman
        foreach ($rooms as $index => $room) {
            // Cek apakah ada peminjaman aktif untuk ruangan ini
            $activeBookings = 0;
            $currentUserBooking = false;
            try {
                // Cek peminjaman aktif
                $bookingStmt = $pdo->prepare('SELECT COUNT(*) FROM bookings WHERE room_id = ? AND status IN ("approved", "ongoing", "pending") AND date >= CURDATE()');
                $bookingStmt->execute([$room['id']]);
                $activeBookings = (int)$bookingStmt->fetchColumn();
                
                // Cek apakah user saat ini memiliki peminjaman aktif untuk ruangan ini
                $userBookingStmt = $pdo->prepare('SELECT COUNT(*) FROM bookings WHERE room_id = ? AND user_id = ? AND status IN ("approved", "ongoing", "pending") AND date >= CURDATE()');
                $userBookingStmt->execute([$room['id'], $user_id]);
                $currentUserBooking = $userBookingStmt->fetchColumn() > 0;
            } catch (Throwable $t) {
                $activeBookings = 0;
                $currentUserBooking = false;
            }
            
            if ($activeBookings > 0) {
                $rooms[$index]['status'] = 'borrowed';
                $rooms[$index]['status_label'] = 'Sedang Dipinjam';
                $rooms[$index]['can_book'] = $currentUserBooking; // User bisa pinjam jika dia yang meminjam
                $rooms[$index]['active_bookings'] = $activeBookings;
            } else {
                $rooms[$index]['status'] = $room['status'] ?: 'available';
                $rooms[$index]['status_label'] = $room['status'] === 'available' ? 'Tersedia' : 
                                      ($room['status'] === 'unavailable' ? 'Tidak Tersedia' : 'Pemeliharaan');
                $rooms[$index]['can_book'] = $room['status'] === 'available';
                $rooms[$index]['active_bookings'] = 0;
            }
        }
    } catch (Throwable $t) {
        error_log("ERROR: Failed to load rooms - " . $t->getMessage());
        $rooms = [];
    }

    // Tangani peminjaman ruangan oleh user
    if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['booking_action'])) {
        $action = $_POST['booking_action'];
        $flashMessage = '';
        
        try {
            if ($action === 'create_booking') {
                $roomId = (int)($_POST['room_id'] ?? 0);
                $bookingDate = trim($_POST['booking_date'] ?? '');
                $startTime = trim($_POST['start_time'] ?? '');
                $endTime = trim($_POST['end_time'] ?? '');
                $capacity = (int)($_POST['capacity'] ?? 0);
                
                // Validasi input
                if (!$roomId || !$bookingDate || !$startTime || !$endTime || !$capacity) {
                    throw new Exception('Semua field harus diisi');
                }
                
                // Validasi tanggal tidak boleh di masa lalu
                if (strtotime($bookingDate) < strtotime(date('Y-m-d'))) {
                    throw new Exception('Tanggal peminjaman tidak boleh di masa lalu');
                }
                
                // Validasi tidak boleh pinjam pada weekend
                $dayOfWeek = date('N', strtotime($bookingDate));
                if ($dayOfWeek == 6 || $dayOfWeek == 7) {
                    throw new Exception('Peminjaman tidak bisa dilakukan pada hari Sabtu dan Minggu');
                }
                
                // Validasi waktu
                if (strtotime($startTime) >= strtotime($endTime)) {
                    throw new Exception('Waktu mulai harus lebih awal dari waktu selesai');
                }
                
                // Validasi waktu minimal 1 jam
                $duration = strtotime($endTime) - strtotime($startTime);
                if ($duration < 3600) {
                    throw new Exception('Durasi peminjaman minimal 1 jam');
                }
                
                // Validasi waktu maksimal 8 jam
                if ($duration > 28800) {
                    throw new Exception('Durasi peminjaman maksimal 8 jam');
                }
                
                // Validasi jam kerja (08:00 - 17:00)
                $startHour = (int)date('H', strtotime($startTime));
                $endHour = (int)date('H', strtotime($endTime));
                if ($startHour < 8 || $endHour > 17) {
                    throw new Exception('Peminjaman hanya bisa dilakukan pada jam kerja (08:00 - 17:00)');
                }
                
                // Ambil data ruangan untuk validasi kapasitas
                $roomStmt = $pdo->prepare('SELECT capacity FROM rooms WHERE id = ?');
                $roomStmt->execute([$roomId]);
                $room = $roomStmt->fetch();
                
                if (!$room) {
                    throw new Exception('Ruangan tidak ditemukan');
                }
                
                if ($capacity > $room['capacity']) {
                    throw new Exception('Jumlah orang melebihi kapasitas ruangan (' . $room['capacity'] . ' orang)');
                }
                
                // Cek konflik peminjaman - lebih ketat
                $conflictStmt = $pdo->prepare('
                    SELECT COUNT(*) FROM bookings 
                    WHERE room_id = ? 
                    AND date = ? 
                    AND status IN ("pending", "approved", "ongoing") 
                    AND (
                        (start_time < ? AND end_time > ?) OR 
                        (start_time < ? AND end_time > ?) OR 
                        (start_time >= ? AND end_time <= ?)
                    )
                ');
                $conflictStmt->execute([$roomId, $bookingDate, $endTime, $startTime, $startTime, $endTime, $startTime, $endTime]);
                $hasConflict = $conflictStmt->fetchColumn() > 0;
                
                if ($hasConflict) {
                    throw new Exception('Ruangan sudah dipinjam pada waktu tersebut');
                }
                
                // Cek apakah user sudah meminjam ruangan lain pada waktu yang sama
                $userConflictStmt = $pdo->prepare('
                    SELECT COUNT(*) FROM bookings 
                    WHERE user_id = ? 
                    AND date = ? 
                    AND status IN ("pending", "approved", "ongoing") 
                    AND (
                        (start_time < ? AND end_time > ?) OR 
                        (start_time < ? AND end_time > ?) OR 
                        (start_time >= ? AND end_time <= ?)
                    )
                ');
                $userConflictStmt->execute([$user_id, $bookingDate, $endTime, $startTime, $startTime, $endTime, $startTime, $endTime]);
                $userHasConflict = $userConflictStmt->fetchColumn() > 0;
                
                if ($userHasConflict) {
                    throw new Exception('Anda sudah memiliki peminjaman pada waktu tersebut');
                }
                
                // Cek apakah user sudah memiliki peminjaman yang disetujui pada hari yang sama
                $sameDayBookingStmt = $pdo->prepare('
                    SELECT COUNT(*) FROM bookings 
                    WHERE user_id = ? 
                    AND date = ? 
                    AND status = "approved"
                ');
                $sameDayBookingStmt->execute([$user_id, $bookingDate]);
                $sameDayBooking = $sameDayBookingStmt->fetchColumn() > 0;
                
                if ($sameDayBooking) {
                    throw new Exception('Anda sudah memiliki peminjaman yang disetujui pada hari tersebut');
                }
                
                // Insert peminjaman
                $insertStmt = $pdo->prepare('
                    INSERT INTO bookings (user_id, room_id, date, start_time, end_time, capacity, status, created_at) 
                    VALUES (?, ?, ?, ?, ?, ?, "pending", NOW())
                ');
                $insertStmt->execute([$user_id, $roomId, $bookingDate, $startTime, $endTime, $capacity]);
                
                $flashMessage = 'Peminjaman berhasil diajukan. Menunggu persetujuan admin.';
            }
        } catch (Throwable $t) {
            $flashMessage = 'Error: ' . $t->getMessage();
        }
        
        // For AJAX requests, return JSON response
        if (isset($_SERVER['HTTP_X_REQUESTED_WITH']) && strtolower($_SERVER['HTTP_X_REQUESTED_WITH']) == 'xmlhttprequest') {
            header('Content-Type: application/json');
            $isSuccess = strpos($flashMessage, 'Error:') === false;
            echo json_encode(['success' => $isSuccess, 'message' => $flashMessage]);
        exit;
        }
    }

    // Ambil daftar peminjaman user yang sedang login
    $userBookings = [];
    try {
        $q = 'SELECT b.id, b.room_id, b.date, b.start_time, b.end_time, b.capacity, b.status, b.created_at,
                     r.name AS room_name, r.capacity AS room_capacity
              FROM bookings b
              JOIN rooms r ON r.id = b.room_id
              WHERE b.user_id = ?
              ORDER BY b.date DESC, b.start_time DESC';
        $st = $pdo->prepare($q);
        $st->execute([$user_id]);
        $userBookings = $st->fetchAll(PDO::FETCH_ASSOC) ?: [];
    } catch (Throwable $t) {
        $userBookings = [];
    }
    
} catch(PDOException $e) {
    error_log("DATABASE ERROR: " . $e->getMessage());
    die("Koneksi gagal: " . $e->getMessage());
}
?>
<!DOCTYPE html>
<html lang="id">
<head>
  <meta charset="UTF-8" />
  <meta name="viewport" content="width=device-width, initial-scale=1" />
  <meta http-equiv="Cache-Control" content="no-cache, no-store, must-revalidate, max-age=0" />
  <meta http-equiv="Pragma" content="no-cache" />
  <meta http-equiv="Expires" content="0" />
  <meta http-equiv="Last-Modified" content="<?php echo gmdate("D, d M Y H:i:s") . " GMT"; ?>" />
  <meta http-equiv="ETag" content="<?php echo md5(time() . rand()); ?>" />
  <meta http-equiv="Vary" content="*" />
  <title>Dashboard User</title>

  <link rel="preconnect" href="https://fonts.googleapis.com">
<link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
<link href="https://fonts.googleapis.com/css2?family=Be+Vietnam+Pro:wght@300;400;500;600;700;800;900&family=Montserrat:ital,wght@0,100..900;1,100..900&family=Roboto+Condensed:ital,wght@0,100..900;1,100..900&display=swap" rel="stylesheet">

  <!-- Icons -->
  <link href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.5.0/css/all.min.css" rel="stylesheet"/>

  <!-- Custom CSS -->
  <link href="../User/style.css?v=<?php echo time(); ?>&t=<?php echo microtime(true); ?>&r=<?php echo rand(1000,9999); ?>&cache=<?php echo md5(time()); ?>" rel="stylesheet">
  
  
  
</head>
<body>
  <div class="main-container">
    <!-- Sidebar -->
    <div class="sidebar" id="sidebar">
      <button class="toggle-btn" id="toggleBtn" title="Toggle Sidebar">
        <i class="fa-solid fa-chevron-right"></i>
      </button>
      


      <div class="sidebar-header">
        <div class="brand-text">VynjamRuang</div>
      </div>
      
      <div class="sidebar-buttons">
        <a href="#" class="sidebar-btn">
          <i class="fa-solid fa-gauge"></i>
          <span class="btn-text">Dashboard</span>
        </a>
        <a href="#" class="sidebar-btn">
          <i class="fa-solid fa-calendar-check"></i>
          <span class="btn-text">Peminjaman</span>
        </a>
      </div>

      <nav class="sidebar-nav">
        <!-- Sidebar content will be added here later -->
      </nav>
    </div>



    <!-- Content Area -->
    <div class="content-area" id="contentArea">
      <!-- Topbar -->
      <div class="topbar">
        <div>
          <h4 class="mb-0">Dashboard User</h4>
          <small class="text-muted">Ruangan mana yang mau dipinjam hari ini?</small>
        </div>
        <div class="d-flex align-items-center gap-3">
          <div class="dropdown">
            <button class="dropdown-toggle" id="dropdownToggle" type="button">
              <i class="fa-regular fa-user me-2"></i> <?php echo htmlspecialchars($user['username'] ?? ''); ?>
            </button>
            <ul class="dropdown-menu" id="dropdownMenu">
              <li><a class="dropdown-item" href="#" id="profilBtn"><i class="fa-solid fa-id-badge me-2"></i> Profil</a></li>
              <li><hr class="dropdown-divider"></li>
              <li><a class="dropdown-item text-danger" href="#" id="logoutBtn"><i class="fa-solid fa-right-from-bracket me-2"></i> Keluar</a></li>
            </ul>
          </div>
        </div>
      </div>

      <!-- Modal Profil -->
      <div class="modal" id="profilModal">
        <div class="modal-content">
          <button class="modal-close" id="closeProfilModal">
            <i class="fa-solid fa-xmark"></i>
          </button>
          <div class="modal-header">
            <div class="modal-icon">
              <i class="fa-regular fa-user"></i>
              </div>
            <h5 class="modal-title"><?php echo htmlspecialchars($user['username'] ?? ''); ?></h5>
            <p class="modal-subtitle">NIK: <?php echo htmlspecialchars($user['nik'] ?? ''); ?></p>
              </div>
          <hr class="modal-divider">
          <div class="modal-info">
            <div class="info-item">
              <strong>Username:</strong> <?php echo htmlspecialchars($user['username'] ?? ''); ?>
            </div>
            <div class="info-item">
              <strong>NIK:</strong> <?php echo htmlspecialchars($user['nik'] ?? ''); ?>
          </div>
            <div class="info-item">
              <strong>Role:</strong> <?php echo ucfirst(htmlspecialchars($user['role'] ?? '')); ?>
        </div>
            <div class="info-item">
              <strong>Bergabung sejak:</strong> <?php echo date('d F Y', strtotime($user['created_at'] ?? 'now')); ?>
              </div>
            </div>
          </div>
        </div>
        
      <!-- Flash Message -->
      <?php if (!empty($flashMessage)): ?>
        <div class="flash-message success">
          <div class="d-flex align-items-center">
            <i class="fa-solid fa-check-circle me-2"></i>
            <span><?php echo htmlspecialchars($flashMessage); ?></span>
          </div>
        </div>
      <?php endif; ?>

      <!-- Sections -->
      <div class="dashboard-content">
        <!-- DASHBOARD -->
        <section id="section-dashboard" class="fade-in">
          <!-- Statistics Cards -->
          <div class="row">
            <div class="col-xl-3 col-md-6">
              <div class="stat-card">
                <div class="d-flex">
                  <div class="stat-icon bg-primary"><i class="fa-solid fa-calendar-check"></i></div>
                  <div>
                    <small class="text-muted">Total Pengajuan</small>
                    <h4><?php echo (int)$totalBookings; ?></h4>
                    <small class="text-muted">Bulan <?php echo date('F Y'); ?></small>
                  </div>
                </div>
              </div>
            </div>
            <div class="col-xl-3 col-md-6">
              <div class="stat-card">
                <div class="d-flex">
                  <div class="stat-icon bg-success"><i class="fa-solid fa-check-circle"></i></div>
                  <div>
                    <small class="text-muted">Disetujui</small>
                    <h4><?php echo (int)$approvedBookings; ?></h4>
                    <small class="text-muted">Bulan <?php echo date('F Y'); ?></small>
                  </div>
                </div>
              </div>
            </div>
            <div class="col-xl-3 col-md-6">
              <div class="stat-card">
                <div class="d-flex">
                  <div class="stat-icon bg-danger"><i class="fa-solid fa-times-circle"></i></div>
                  <div>
                    <small class="text-muted">Ditolak</small>
                    <h4><?php echo (int)$rejectedBookings; ?></h4>
                    <small class="text-muted">Bulan <?php echo date('F Y'); ?></small>
                  </div>
                </div>
              </div>
            </div>
            <div class="col-xl-3 col-md-6">
              <div class="stat-card">
                <div class="d-flex">
                  <div class="stat-icon bg-info"><i class="fa-solid fa-clock"></i></div>
                  <div>
                    <small class="text-muted">Selesai</small>
                    <h4><?php echo (int)$completedBookings; ?></h4>
                    <small class="text-muted">Bulan <?php echo date('F Y'); ?></small>
                  </div>
                </div>
              </div>
            </div>
          </div>
          
          <!-- Countdown Card -->
          <div class="row mt-4">
            <div class="col-12">
              <div class="stat-card">
                <div class="d-flex align-items-center justify-content-between">
                  <div class="d-flex align-items-center">
                    <div class="stat-icon bg-warning me-3">
                      <i class="fa-solid fa-calendar-days"></i>
                    </div>
                    <div>
                      <h5 class="mb-1">Countdown Reset Bulanan</h5>
                      <p class="text-muted mb-0">Statistik akan direset pada awal bulan berikutnya</p>
                    </div>
                  </div>
                  <div class="text-end">
                    <div class="countdown-display">
                      <div class="countdown-text">Sisa <?php echo $daysRemaining; ?> hari</div>
                    </div>
                  </div>
                </div>
              </div>
            </div>
          </div>

          <!-- Room Cards -->
          <div class="row">
            <?php if (!empty($rooms)): ?>
              <?php foreach ($rooms as $index => $room): ?>
                <div class="col-xl-6 col-lg-6 col-md-6 mb-4">
                  <div class="room-card stat-card" style="position: relative; height: 100%;"
                       data-room-id="<?php echo (int)$room['id']; ?>"
                       data-room-name="<?php echo htmlspecialchars($room['name'] ?? 'Ruangan ' . ($index + 1)); ?>"
                       data-room-capacity="<?php echo (int)($room['capacity'] ?? 0); ?>"
                       data-room-desc="<?php echo htmlspecialchars($room['description'] ?? ''); ?>"
                       data-room-status="<?php echo htmlspecialchars($room['status'] ?? 'available'); ?>"
                       data-room-image="<?php echo htmlspecialchars(assetUrl($room['image_url'] ?? '')); ?>">
                    
                       <!-- Status Badge -->
                       <div class="status-badge">
                         <?php if ($room['status'] === 'borrowed'): ?>
                           <span class="badge bg-danger"><i class="fa-solid fa-lock me-2"></i>Dipinjam</span>
                         <?php elseif ($room['status'] === 'available'): ?>
                           <span class="badge bg-success"><i class="fa-solid fa-check me-2"></i>Tersedia</span>
                         <?php elseif ($room['status'] === 'unavailable'): ?>
                           <span class="badge bg-secondary"><i class="fa-solid fa-times me-2"></i>Tidak Tersedia</span>
                         <?php else: ?>
                           <span class="badge bg-warning"><i class="fa-solid fa-tools me-2"></i>Pemeliharaan</span>
                         <?php endif; ?>
                       </div>
                       
                    <!-- Gambar Ruangan -->
                    <div class="room-image-container">
                      <?php if (!empty($room['image_url'])): ?>
                        <img src="<?php echo htmlspecialchars(assetUrl($room['image_url'])); ?>" 
                             alt="<?php echo htmlspecialchars($room['name'] ?? 'Ruangan'); ?>"
                             class="room-image"
                             onerror="this.style.display='none';" />
                      <?php else: ?>
                        <div class="no-image-placeholder">
                          <i class="fa-solid fa-image"></i>
                          <span>Tidak ada gambar</span>
                        </div>
                      <?php endif; ?>
                    </div>
                    
                    <!-- Info Ruangan -->
                    <div class="room-info">
                      <div class="d-flex align-items-start mb-2">
                        <div class="flex-grow-1">
                          <h5 class="room-name"><?php echo htmlspecialchars($room['name'] ?? 'Ruangan'); ?></h5>
                          <div class="room-meta">
                            <span class="meta-item">
                              <i class="fa-solid fa-users me-2"></i>
                              Kapasitas: <?php echo (int)($room['capacity'] ?? 0); ?>
                            </span>
                            <?php if ($room['active_bookings'] > 0): ?>
                              <span class="meta-item text-warning">
                                <i class="fa-solid fa-clock me-2"></i>
                                <?php echo (int)$room['active_bookings']; ?> peminjaman aktif
                              </span>
                            <?php endif; ?>
                          </div>
                        </div>
                      </div>
                    </div>
                    
                    <?php if (!empty($room['description'])): ?>
                      <div class="room-description">
                        <p><?php echo htmlspecialchars(substr($room['description'], 0, 100)) . (strlen($room['description']) > 100 ? '...' : ''); ?></p>
                      </div>
                    <?php endif; ?>
                    
                    <!-- Action Buttons -->
                    <div class="room-actions" onclick="event.stopPropagation();">
                      <button class="btn btn-outline-primary btn-sm" onclick="event.stopPropagation(); viewRoomDetails(<?php echo (int)$room['id']; ?>)">
                        <i class="fa-solid fa-eye me-2"></i> Detail
                      </button>
                      <?php if ($room['can_book']): ?>
                        <button class="btn btn-success btn-sm" onclick="event.stopPropagation(); openBookingModal(<?php echo (int)$room['id']; ?>, '<?php echo htmlspecialchars($room['name'] ?? ''); ?>', <?php echo (int)($room['capacity'] ?? 0); ?>)">
                          <i class="fa-solid fa-calendar-plus me-2"></i> Pinjam
                        </button>
                      <?php else: ?>
                        <button class="btn btn-secondary btn-sm" disabled onclick="event.stopPropagation();">
                          <i class="fa-solid fa-lock me-2"></i> Tidak Tersedia
                        </button>
                      <?php endif; ?>
                    </div>
                  </div>
                </div>
              <?php endforeach; ?>
            <?php else: ?>
              <div class="col-12">
                <div class="stat-card text-center py-5">
                  <i class="fa-solid fa-door-open fa-3x text-muted mb-3"></i>
                  <h5 class="text-muted">Belum ada ruangan</h5>
                  <p class="text-muted">Mulai dengan menambahkan ruangan pertama Anda</p>
                </div>
              </div>
            <?php endif; ?>
          </div>
        </section>

        <!-- PEMINJAMAN (user) -->
        <section id="section-peminjaman" style="display:none" class="fade-in">
          <div class="data-table">
            <div class="table-header">
              <div class="d-flex">
                <h6><i class="fa-solid fa-calendar-check me-2"></i> Riwayat Peminjaman Saya</h6>
              </div>
            </div>
            <div class="table-responsive">
              <table class="table">
                <thead>
                  <tr>
                    <th>ID</th>
                    <th>Ruangan</th>
                    <th>Tanggal</th>
                    <th>Waktu</th>  
                    <th>Kapasitas</th>
                    <th>Status</th>
                    <th>Tanggal Ajuan</th>
                  </tr>
                </thead>
                <tbody>
                  <?php if (!empty($userBookings)): ?>
                    <?php foreach ($userBookings as $b): ?>
                      <tr>
                        <td>#<?php echo (int)$b['id']; ?></td>
                        <td><?php echo htmlspecialchars($b['room_name'] ?? ''); ?></td>
                        <td><?php echo htmlspecialchars($b['date'] ?? ''); ?></td>
                        <td><?php echo htmlspecialchars(($b['start_time'] ?? '').' - '.($b['end_time'] ?? '')); ?></td>
                        <td><?php echo (int)($b['capacity'] ?? 0); ?> / <?php echo (int)($b['room_capacity'] ?? 0); ?></td>
                        <td>
                          <?php 
                          $status = $b['status'] ?? 'pending';
                          if ($status === 'approved'): ?>
                            <span class="badge" style="background-color: #019B39; color: white;"><i class="fa-solid fa-check me-2"></i>Diterima</span>
                          <?php elseif ($status === 'rejected'): ?>
                            <span class="badge" style="background-color: #FF1919; color: white;"><i class="fa-solid fa-times me-2"></i>Ditolak</span>
                          <?php else: ?>
                            <span class="badge" style="background-color: #FD802E; color: white;"><i class="fa-solid fa-clock me-2"></i>Menunggu</span>
                          <?php endif; ?>
                        </td>
                        <td><?php 
                          $monthNames = [
                            'Jan' => 'Jan', 'Feb' => 'Feb', 'Mar' => 'Mar', 'Apr' => 'Apr',
                            'May' => 'Mei', 'Jun' => 'Jun', 'Jul' => 'Jul', 'Aug' => 'Agu',
                            'Sep' => 'Sep', 'Oct' => 'Okt', 'Nov' => 'Nov', 'Dec' => 'Des'
                          ];
                          $dateFormatted = date('d M Y H:i', strtotime($b['created_at']));
                          $monthEnglish = date('M', strtotime($b['created_at']));
                          $dateFormatted = str_replace($monthEnglish, $monthNames[$monthEnglish] ?? $monthEnglish, $dateFormatted);
                          echo $dateFormatted;
                        ?></td>
                      </tr>
                    <?php endforeach; ?>
                  <?php else: ?>
                    <tr><td colspan="7"><small class="text-muted">Belum ada peminjaman.</small></td></tr>
                  <?php endif; ?>
                </tbody>
              </table>
            </div>
          </div>
        </section>

        <!-- RUANGAN (CRUD admin) -->
        <section id="section-ruangan" style="display:none" class="fade-in">
          <!-- Form Tambah Ruangan -->
          <div class="row">
            <div class="col-12">
              <div class="stat-card">
                <div class="d-flex justify-content-between align-items-center mb-4">
                  <div>
                    <h4 class="mb-1 text-primary"><i class="fa-solid fa-plus-circle me-2"></i>TAMBAH RUANGAN</h4>
                    <small class="text-muted">Lengkapi form di bawah untuk menambahkan ruangan baru</small>
                  </div>
                  <button class="btn btn-outline-primary" id="toggleAddForm">
                    <i class="fa-solid fa-chevron-down me-2"></i>Buka Form
                  </button>
                </div>
                
                <div id="addRoomForm" class="room-add-form" style="display:none;">
                  <form method="post" enctype="multipart/form-data" id="createRoomForm">
                  <input type="hidden" name="room_action" value="create" />
                    
                    <div class="form-grid form-grid-2 mb-3">
                      <div>
                        <label class="form-label">Nama Ruangan <span class="text-danger">*</span></label>
                        <input type="text" name="name" placeholder="Maksimal 100 karakter" required 
                               class="form-control" maxlength="100" />
                      </div>
                      <div>
                        <label class="form-label">Kapasitas <span class="text-danger">*</span></label>
                        <input type="number" min="1" max="1000" name="capacity" placeholder="1-1000" required 
                               class="form-control" />
                      </div>
                    </div>
                    
                    <div class="form-grid form-grid-2 mb-3">
                      <div>
                        <label class="form-label">Status Ruangan <span class="text-danger">*</span></label>
                        <select name="status" class="form-select" required>
                          <option value="">Pilih Status</option>
                          <option value="available">Tersedia</option>
                          <option value="unavailable">Tidak Tersedia</option>
                        </select>
                      </div>
                      <div>
                        <label class="form-label">Gambar Ruangan</label>
                        <input type="file" name="image_file" accept="image/png,image/jpeg,image/webp" 
                               class="form-control" id="roomImageInput" />
                        <small class="text-muted">Format: JPG, PNG, WEBP. Maksimal 5MB</small>
                        <div id="imagePreview" style="margin-top:10px; display:none;">
                          <img id="previewImg" style="max-width:200px; max-height:150px; border-radius:8px; border:2px solid #dee2e6;" />
                        </div>
                      </div>
                    </div>
                    
                    <div class="form-grid form-grid-1 mb-4">
                      <div>
                        <label class="form-label">Deskripsi Ruangan</label>
                        <textarea name="description" rows="4" 
                                  placeholder="Deskripsi lengkap ruangan, fasilitas yang tersedia, dll... Maksimal 5000 karakter" 
                                  class="form-control" maxlength="5000"></textarea>
                      </div>
                    </div>
                    
                    <div class="d-flex gap-3 justify-content-end">
                      <button type="submit" class="btn btn-success" id="addRoomBtn">
                        Tambah
                      </button>
                    </div>
                </form>
                </div>
              </div>
            </div>
          </div>

          <!-- Header Daftar Ruangan -->
          <div class="row">
            <div class="col-12">
              <div class="d-flex justify-content-between align-items-center mb-4">
                <div>
                  <h4 style="margin:0; color: #2c3e50;"><i class="fa-solid fa-list me-2"></i>Daftar Ruangan</h4>
                  <small class="text-muted">Kelola semua ruangan yang tersedia</small>
                </div>
                <div class="d-flex gap-2">
                  <span class="badge bg-primary"><?php echo count($rooms); ?> Ruangan</span>
                </div>
              </div>
            </div>
          </div>

          <!-- Daftar Ruangan -->
          <div class="row" id="roomsGrid">
            <?php if (!empty($rooms)): ?>
              <?php foreach ($rooms as $room): ?>
                <!-- Card Ruangan -->
                <div class="col-xl-6 col-lg-6 col-md-6 mb-4">
                  <div class="room-card stat-card" style="position: relative; height: 100%;"
                       data-room-id="<?php echo (int)$room['id']; ?>"
                       data-room-name="<?php echo htmlspecialchars($room['name'] ?? ''); ?>"
                       data-room-capacity="<?php echo (int)($room['capacity'] ?? 0); ?>"
                       data-room-desc="<?php echo htmlspecialchars($room['description'] ?? ''); ?>"
                       data-room-status="<?php echo htmlspecialchars($room['status'] ?? 'available'); ?>"
                       data-room-image="<?php echo htmlspecialchars(assetUrl($room['image_url'] ?? '')); ?>">
                    
                    <!-- Status Badge -->
                    <div class="status-badge">
                      <?php if ($room['status'] === 'borrowed'): ?>
                        <span class="badge bg-danger"><i class="fa-solid fa-lock me-2"></i>Dipinjam</span>
                      <?php elseif ($room['status'] === 'available'): ?>
                        <span class="badge bg-success"><i class="fa-solid fa-check me-2"></i>Tersedia</span>
                      <?php elseif ($room['status'] === 'unavailable'): ?>
                        <span class="badge bg-secondary"><i class="fa-solid fa-times me-2"></i>Tidak Tersedia</span>
                      <?php else: ?>
                        <span class="badge bg-warning"><i class="fa-solid fa-tools me-2"></i>Pemeliharaan</span>
                      <?php endif; ?>
                    </div>
                    
                    <!-- Gambar Ruangan -->
                    <div class="room-image-container">
                      <?php if (!empty($room['image_url'])): ?>
                        <img src="<?php echo htmlspecialchars(assetUrl($room['image_url'])); ?>" 
                             alt="<?php echo htmlspecialchars($room['name'] ?? 'Ruangan'); ?>"
                             class="room-image"
                             onerror="this.style.display='none';" />
                      <?php else: ?>
                        <div class="no-image-placeholder">
                          <i class="fa-solid fa-image"></i>
                          <span>Tidak ada gambar</span>
                        </div>
                      <?php endif; ?>
                    </div>
                    
                    <!-- Info Ruangan -->
                    <div class="room-info">
                      <div class="d-flex align-items-start mb-2">
                        <div class="flex-grow-1">
                          <h5 class="room-name"><?php echo htmlspecialchars($room['name'] ?? 'Ruangan'); ?></h5>
                          <div class="room-meta">
                            <span class="meta-item">
                              <i class="fa-solid fa-users me-2"></i>
                              Kapasitas: <?php echo (int)($room['capacity'] ?? 0); ?>
                            </span>
                            <?php if ($room['active_bookings'] > 0): ?>
                              <span class="meta-item text-warning">
                                <i class="fa-solid fa-clock me-2"></i>
                                <?php echo (int)$room['active_bookings']; ?> peminjaman aktif
                              </span>
                            <?php endif; ?>
                          </div>
                        </div>
                      </div>
                    </div>
                    
                    <?php if (!empty($room['description'])): ?>
                      <div class="room-description">
                        <p><?php echo htmlspecialchars(substr($room['description'], 0, 100)) . (strlen($room['description']) > 100 ? '...' : ''); ?></p>
                      </div>
                    <?php endif; ?>
                    
                    <!-- Action Buttons -->
                    <div class="room-actions">
                      <?php if ($room['can_edit']): ?>
                        <button class="btn btn-outline-primary btn-sm" onclick="toggleEditForm(<?php echo (int)$room['id']; ?>)">
                          <i class="fa-solid fa-edit me-2"></i> Edit
                        </button>
                        <button class="btn btn-outline-info btn-sm" onclick="viewRoomDetails(<?php echo (int)$room['id']; ?>)">
                          <i class="fa-solid fa-eye me-2"></i> Detail
                        </button>
                        <?php if ($room['can_delete']): ?>
                          <button class="btn btn-outline-danger btn-sm" onclick="deleteRoom(<?php echo (int)$room['id']; ?>)">
                            <i class="fa-solid fa-trash me-2"></i> Hapus
                          </button>
                        <?php endif; ?>
                      <?php else: ?>
                        <div class="alert alert-warning alert-sm mb-0">
                          <i class="fa-solid fa-lock me-2"></i>
                          <strong>Ruangan sedang dipinjam!</strong> Tidak dapat diedit.
                        </div>
                      <?php endif; ?>
                    </div>
                  </div>
                </div>
                
                <!-- Form Edit di bawah Card Ruangan -->
                <?php if ($room['can_edit']): ?>
                  <div class="col-12 mb-4">
                    <div id="editForm_<?php echo (int)$room['id']; ?>" class="room-edit-form" style="display:none;">
                      <div class="edit-form-container">
                        <div class="edit-form-header">
                          <h6 class="mb-0 text-primary">
                            <i class="fa-solid fa-edit me-2"></i>Edit Ruangan: <?php echo htmlspecialchars($room['name'] ?? ''); ?>
                          </h6>
                        </div>
                        
                        <form method="post" enctype="multipart/form-data" class="edit-form-content">
                          <input type="hidden" name="room_action" value="update" />
                          <input type="hidden" name="room_id" value="<?php echo (int)$room['id']; ?>" />
                          
                          <!-- Nama dan Kapasitas -->
                          <div class="form-row mb-3">
                            <div class="form-group">
                              <label class="form-label small">Nama Ruangan <span class="text-danger">*</span></label>
                              <input type="text" name="name" value="<?php echo htmlspecialchars($room['name'] ?? ''); ?>" 
                                     class="form-control form-control-sm" required maxlength="100" />
                            </div>
                            <div class="form-group">
                              <label class="form-label small">Kapasitas <span class="text-danger">*</span></label>
                              <input type="number" min="1" max="1000" name="capacity" value="<?php echo (int)($room['capacity'] ?? 0); ?>" 
                                     class="form-control form-control-sm" required />
                            </div>
                          </div>
                          
                          <!-- Upload Gambar -->
                          <div class="form-row mb-3">
                            <div class="form-group">
                              <label class="form-label small">Gambar Baru</label>
                              <input type="file" name="image_file" accept="image/png,image/jpeg,image/webp" 
                                     class="form-control form-control-sm" />
                              <small class="text-muted">Opsional, kosongkan jika tidak ingin mengubah</small>
                            </div>
                          </div>
                          
                          <!-- Deskripsi -->
                          <div class="form-row mb-3">
                            <div class="form-group">
                              <label class="form-label small">Deskripsi</label>
                              <textarea name="description" rows="3" 
                                        placeholder="Deskripsi ruangan..." 
                                        class="form-control form-control-sm" maxlength="500"><?php echo htmlspecialchars($room['description'] ?? ''); ?></textarea>
                              <small class="text-muted">Opsional, kosongkan jika tidak ingin mengubah Deskripsi</small>
                            </div>
                          </div>
                          
                          <!-- Action Buttons -->
                          <div class="form-actions">
                            <button type="submit" class="btn btn-success btn-sm">
                              <i class="fa-solid fa-save me-2"></i> Simpan
                            </button>
                            <button type="button" class="btn btn-light btn-sm" onclick="toggleEditForm(<?php echo (int)$room['id']; ?>)">
                              <i class="fa-solid fa-times me-2"></i> Batal
                            </button>
                          </div>
                        </form>
                      </div>
                    </div>
                  </div>
                <?php endif; ?>
              <?php endforeach; ?>
            <?php else: ?>
              <div class="col-12">
                <div class="stat-card text-center py-5">
                  <i class="fa-solid fa-door-open fa-3x text-muted mb-3"></i>
                  <h5 class="text-muted">Belum ada ruangan</h5>
                  <p class="text-muted">Mulai dengan menambahkan ruangan pertama Anda</p>
                  <button class="btn btn-primary" onclick="document.getElementById('toggleAddForm').click()">
                  <i class="fa-solid fa-plus me-2"></i>Tambah Ruangan Pertama
                  </button>
                </div>
              </div>
            <?php endif; ?>
          </div>
        </section>

        
        <!-- PENGGUNA -->
        <section id="section-pengguna" style="display:none" class="fade-in">
          <div class="row">
            <?php
            // Get all users from database
            $allUsers = [];
            try {
              $userStmt = $pdo->query('SELECT id, username, nik, role, created_at FROM users ORDER BY created_at DESC');
              $allUsers = $userStmt->fetchAll(PDO::FETCH_ASSOC) ?: [];
            } catch (Throwable $t) {
              $allUsers = [];
            }
            ?>
            
            <?php if (!empty($allUsers)): ?>
              <?php foreach ($allUsers as $userData): ?>
                <div class="col-xl-3 col-md-6 col-lg-4 mb-4">
                  <div class="user-card-wrapper">
                    <div class="user-card <?php echo $userData['role']; ?>" 
                         data-username="<?php echo htmlspecialchars($userData['username']); ?>"
                         data-nik="<?php echo htmlspecialchars($userData['nik'] ?? ''); ?>"
                         data-role="<?php echo htmlspecialchars($userData['role']); ?>"
                         data-join-date="<?php 
                           $monthNames = [
                             'Jan' => 'Jan', 'Feb' => 'Feb', 'Mar' => 'Mar', 'Apr' => 'Apr',
                             'May' => 'Mei', 'Jun' => 'Jun', 'Jul' => 'Jul', 'Aug' => 'Agu',
                             'Sep' => 'Sep', 'Oct' => 'Okt', 'Nov' => 'Nov', 'Dec' => 'Des'
                           ];
                           $dateFormatted = date('d M Y', strtotime($userData['created_at']));
                           $monthEnglish = date('M', strtotime($userData['created_at']));
                           $dateFormatted = str_replace($monthEnglish, $monthNames[$monthEnglish] ?? $monthEnglish, $dateFormatted);
                           echo $dateFormatted;
                         ?>">
                      
                      <!-- User Avatar -->
                      <div class="user-avatar">
                        <div class="avatar-icon">
                          <i class="fa-solid fa-user"></i>
                        </div>
                      </div>
                      
                      <!-- User Info -->
                      <div class="user-info">
                        <h5 class="user-name"><?php echo htmlspecialchars($userData['username']); ?></h5>
                        <div class="user-role">
                          <span class="role-badge">
                            <?php echo ucfirst($userData['role']); ?>
                          </span>
                        </div>
                        <div class="user-join-date">
                          <i class="fa-solid fa-calendar-alt me-2"></i>
                          <span>Bergabung: <?php 
                            $monthNames = [
                              'Jan' => 'Jan', 'Feb' => 'Feb', 'Mar' => 'Mar', 'Apr' => 'Apr',
                              'May' => 'Mei', 'Jun' => 'Jun', 'Jul' => 'Jul', 'Aug' => 'Agu',
                              'Sep' => 'Sep', 'Oct' => 'Okt', 'Nov' => 'Nov', 'Dec' => 'Des'
                            ];
                            $dateFormatted = date('d M Y', strtotime($userData['created_at']));
                            $monthEnglish = date('M', strtotime($userData['created_at']));
                            $dateFormatted = str_replace($monthEnglish, $monthNames[$monthEnglish] ?? $monthEnglish, $dateFormatted);
                            echo $dateFormatted;
                          ?></span>
                        </div>
                      </div>
                      
                      <!-- Card Hover Effect -->
                      <div class="card-hover-overlay"></div>
                    </div>
                  </div>
                </div>
              <?php endforeach; ?>
            <?php else: ?>
              <div class="col-12">
                <div class="stat-card text-center py-5">
                  <i class="fa-solid fa-users fa-3x text-muted mb-3"></i>
                  <h5 class="text-muted">Belum ada pengguna</h5>
                  <p class="text-muted">Data pengguna akan muncul di sini</p>
                </div>
              </div>
            <?php endif; ?>
          </div>
        </section>
      </div>
    </div>
  </div>
  
  <script>
    document.addEventListener('DOMContentLoaded', function() {
      const sidebar = document.getElementById('sidebar');
      const toggleBtn = document.getElementById('toggleBtn');
      const contentArea = document.getElementById('contentArea');
      const dropdownToggle = document.getElementById('dropdownToggle');
      const dropdownMenu = document.getElementById('dropdownMenu');
      
      // Toggle sidebar
      toggleBtn.addEventListener('click', function() {
        sidebar.classList.toggle('collapsed');
        
        // Update content area margin
        if (sidebar.classList.contains('collapsed')) {
          contentArea.classList.add('expanded');
        } else {
          contentArea.classList.remove('expanded');
        }
      });
      
      // Dropdown toggle - class-based to allow CSS animation
      dropdownToggle.addEventListener('click', function(e) {
        e.preventDefault();
        e.stopPropagation();
        dropdownMenu.classList.toggle('show');
      });
      
      // Close dropdown when clicking outside
      document.addEventListener('click', function(event) {
        if (!dropdownToggle.contains(event.target) && !dropdownMenu.contains(event.target)) {
          dropdownMenu.classList.remove('show');
        }
      });

      // Profil Modal functionality
      const profilBtn = document.getElementById('profilBtn');
      const profilModal = document.getElementById('profilModal');
      const closeProfilModal = document.getElementById('closeProfilModal');

      profilBtn.addEventListener('click', function(e) {
        e.preventDefault();
        profilModal.classList.add('show');
        dropdownMenu.classList.remove('show');
      });

      closeProfilModal.addEventListener('click', function() {
        profilModal.classList.remove('show');
      });

      profilModal.addEventListener('click', function(e) {
        if (e.target === profilModal) {
          profilModal.classList.remove('show');
        }
      });
      
      // Mobile sidebar toggle
      if (window.innerWidth <= 768) {
        sidebar.classList.add('collapsed');
        contentArea.classList.add('expanded');
      }
      
      // Handle window resize
      window.addEventListener('resize', function() {
        if (window.innerWidth <= 768) {
          sidebar.classList.add('collapsed');
          contentArea.classList.add('expanded');
        }
      });
      
      // Logout Modal functionality
      const logoutBtn = document.getElementById('logoutBtn');
      const logoutModal = document.getElementById('logoutModal');
      const closeLogoutModal = document.getElementById('closeLogoutModal');
      const cancelLogout = document.getElementById('cancelLogout');
      const confirmLogout = document.getElementById('confirmLogout');

      logoutBtn.addEventListener('click', function(e) {
          e.preventDefault();
        logoutModal.classList.add('show');
        dropdownMenu.classList.remove('show');
      });

      closeLogoutModal.addEventListener('click', function() {
        logoutModal.classList.remove('show');
      });

      cancelLogout.addEventListener('click', function() {
        logoutModal.classList.remove('show');
      });

      confirmLogout.addEventListener('click', function() {
        window.location.href = '../Login/login_register.php';
      });

      logoutModal.addEventListener('click', function(e) {
        if (e.target === logoutModal) {
          logoutModal.classList.remove('show');
        }
      });

      // Navigasi sidebar -> tampilkan section
      const sectionMap = {
        'Dashboard': document.getElementById('section-dashboard'),
        'Peminjaman': document.getElementById('section-peminjaman'),
        'Ruangan': document.getElementById('section-ruangan'),
        'Pengguna': document.getElementById('section-pengguna')
      };
      const sidebarLinks = document.querySelectorAll('.sidebar-buttons .sidebar-btn');
      function showSectionByText(text) {
        Object.values(sectionMap).forEach(sec => sec && (sec.style.display = 'none'));
        const sec = sectionMap[text];
        if (sec) sec.style.display = 'block';
      }
      sidebarLinks.forEach(link => {
        link.addEventListener('click', (e) => {
          e.preventDefault();
          sidebarLinks.forEach(l => l.classList.remove('active'));
          link.classList.add('active');
          const label = link.querySelector('.btn-text')?.textContent?.trim() || '';
          showSectionByText(label);
        });
      });
      // Default: tampilkan Dashboard
      showSectionByText('Dashboard');
      
      // Fungsi untuk delete room dengan modal konfirmasi
      window.deleteRoom = function(roomId) {
        const deleteModal = document.getElementById('deleteRoomModal');
        const confirmBtn = document.getElementById('confirmDeleteRoom');
        const roomIdInput = document.getElementById('deleteRoomId');
        
        roomIdInput.value = roomId;
        deleteModal.classList.add('show');
      };
      
      // Handle konfirmasi delete dengan AJAX
      const confirmDeleteBtn = document.getElementById('confirmDeleteRoom');
      const cancelDeleteBtn = document.getElementById('cancelDeleteRoom');
      const closeDeleteModal = document.getElementById('closeDeleteRoomModal');
      
      if (confirmDeleteBtn) {
        confirmDeleteBtn.addEventListener('click', function() {
          const roomId = document.getElementById('deleteRoomId').value;
          const roomName = document.querySelector(`[data-room-id="${roomId}"]`)?.getAttribute('data-room-name') || 'ruangan ini';
          
          // Show loading state
          const originalText = this.innerHTML;
          this.innerHTML = '<i class="fa-solid fa-spinner fa-spin me-2"></i>Menghapus...';
          this.disabled = true;
          
          // Prepare form data
          const formData = new FormData();
          formData.append('room_action', 'delete');
          formData.append('room_id', roomId);
          
          // Submit via AJAX
          fetch('dashboard_admin.php', {
            method: 'POST',
            body: formData,
            headers: {
              'X-Requested-With': 'XMLHttpRequest'
            }
          })
          .then(response => response.json())
          .then(data => {
            if (data.success) {
              showToast('success', 'Berhasil!', data.message);
              // Close modal
              document.getElementById('deleteRoomModal').classList.remove('show');
              // Reload page to show updated data
              setTimeout(() => {
                window.location.reload();
              }, 1500);
            } else {
              showToast('error', 'Error!', data.message);
            }
          })
          .catch(error => {
            console.error('Error:', error);
            showToast('error', 'Error!', 'Terjadi kesalahan saat menghapus');
          })
          .finally(() => {
            // Reset button state
            this.innerHTML = originalText;
            this.disabled = false;
          });
        });
      }
      
      if (cancelDeleteBtn) {
        cancelDeleteBtn.addEventListener('click', function() {
          document.getElementById('deleteRoomModal').classList.remove('show');
        });
      }
      
      if (closeDeleteModal) {
        closeDeleteModal.addEventListener('click', function() {
          document.getElementById('deleteRoomModal').classList.remove('show');
        });
      }

      // Modal detail ruangan (admin hanya lihat info)
      const roomDetailModal = document.getElementById('roomDetailModal');
      const closeRoomDetail = document.getElementById('closeRoomDetail');
      const roomImageEl = document.getElementById('roomImg');
      const roomTitleEl = document.getElementById('roomTitle');
      const roomMetaEl = document.getElementById('roomMeta');
      const roomDescEl = document.getElementById('roomDesc');
      
      function openRoomDetail(card) {
        const name = card.getAttribute('data-room-name') || 'Ruangan';
        const capacity = card.getAttribute('data-room-capacity') || '0';
        const desc = card.getAttribute('data-room-desc') || '';
        const status = card.getAttribute('data-room-status') || 'available';
        const image = card.getAttribute('data-room-image') || '';
        const statusLabel = (status === 'available') ? 'Tersedia' : (status === 'unavailable' ? 'Tidak Tersedia' : 'Pemeliharaan');
        
        roomTitleEl.textContent = name;
        roomMetaEl.textContent = `Kapasitas ${capacity} | Status: ${statusLabel}`;
        roomDescEl.textContent = desc || 'Tidak ada deskripsi.';
        
        // Tampilkan gambar jika ada
        if (image && image.trim() !== '') {
          roomImageEl.src = image;
          roomImageEl.style.display = 'block';
          console.log('Setting image src to:', image);
        } else {
          roomImageEl.style.display = 'none';
          console.log('No image provided');
        }
        
        roomDetailModal.classList.add('show');
      }
      closeRoomDetail.addEventListener('click', () => roomDetailModal.classList.remove('show'));
      roomDetailModal.addEventListener('click', (e) => { if (e.target === roomDetailModal) roomDetailModal.classList.remove('show'); });
      
      // Event listener untuk room cards dengan pengecekan area yang diklik
      document.querySelectorAll('#section-dashboard .stat-card[data-room-id]')
        .forEach(card => {
          card.addEventListener('click', (e) => {
            // Cek apakah yang diklik adalah tombol atau area tombol
            if (e.target.closest('.room-actions') || e.target.closest('button')) {
              return; // Jangan buka modal detail jika yang diklik adalah tombol
            }
            openRoomDetail(card);
          });
        });
      
      // Toggle Add Room Form with Smooth Animation
      const toggleAddForm = document.getElementById('toggleAddForm');
      const addRoomForm = document.getElementById('addRoomForm');
      
      if (toggleAddForm && addRoomForm) {
        toggleAddForm.addEventListener('click', function() {
          const isVisible = addRoomForm.classList.contains('show');
          
          // Add click animation to button
          this.style.transform = 'scale(0.95)';
          setTimeout(() => {
            this.style.transform = '';
          }, 150);
          
          if (!isVisible) {
            // Show form with animation
            addRoomForm.style.display = 'block';
            // Force reflow to ensure display change is applied
            addRoomForm.offsetHeight;
            addRoomForm.classList.add('show');
            toggleAddForm.innerHTML = '<i class="fa-solid fa-chevron-up me-2"></i>Tutup Form';
            
            // Add icon rotation animation
            const icon = toggleAddForm.querySelector('i');
            if (icon) {
              icon.style.transform = 'rotate(180deg)';
              icon.style.transition = 'transform 0.3s ease';
            }
            
            // Animate form inputs with staggered delay
            const formInputs = addRoomForm.querySelectorAll('.form-control, .form-select, textarea');
            formInputs.forEach((input, index) => {
              input.style.opacity = '0';
              input.style.transform = 'translateY(20px)';
              setTimeout(() => {
                input.style.transition = 'all 0.4s cubic-bezier(0.4, 0, 0.2, 1)';
                input.style.opacity = '1';
                input.style.transform = 'translateY(0)';
              }, 200 + (index * 100));
            });
          } else {
            // Hide form with animation
            addRoomForm.classList.remove('show');
            toggleAddForm.innerHTML = '<i class="fa-solid fa-chevron-down me-2"></i>Buka Form';
            
            // Add icon rotation animation
            const icon = toggleAddForm.querySelector('i');
            if (icon) {
              icon.style.transform = 'rotate(0deg)';
              icon.style.transition = 'transform 0.3s ease';
            }
            
            // Hide form after animation completes
            setTimeout(() => {
              if (!addRoomForm.classList.contains('show')) {
                addRoomForm.style.display = 'none';
              }
            }, 400);
          }
        });
      }
      
      // Reset Form with Animation
      const resetForm = document.getElementById('resetForm');
      const createRoomForm = document.getElementById('createRoomForm');
      
      if (resetForm && createRoomForm) {
        resetForm.addEventListener('click', function() {
          // Add click animation
          this.style.transform = 'scale(0.95)';
          setTimeout(() => {
            this.style.transform = '';
          }, 150);
          
          createRoomForm.reset();
          const imagePreview = document.getElementById('imagePreview');
          if (imagePreview) {
            imagePreview.style.display = 'none';
          }
          
          // Animate form reset
          const formInputs = createRoomForm.querySelectorAll('.form-control, .form-select, textarea');
          formInputs.forEach((input, index) => {
            input.style.transform = 'scale(0.98)';
            setTimeout(() => {
              input.style.transition = 'transform 0.2s ease';
              input.style.transform = 'scale(1)';
            }, index * 50);
          });
        });
      }
      
      // Image Preview with Animation
      const roomImageInput = document.getElementById('roomImageInput');
      if (roomImageInput) {
        roomImageInput.addEventListener('change', function(e) {
          const file = e.target.files[0];
          const preview = document.getElementById('imagePreview');
          const previewImg = document.getElementById('previewImg');
          
          if (file && preview && previewImg) {
            const reader = new FileReader();
            reader.onload = function(e) {
              previewImg.src = e.target.result;
              preview.style.display = 'block';
              
              // Animate image preview appearance
              preview.style.opacity = '0';
              preview.style.transform = 'scale(0.8)';
              preview.style.transition = 'all 0.3s cubic-bezier(0.4, 0, 0.2, 1)';
              
              setTimeout(() => {
                preview.style.opacity = '1';
                preview.style.transform = 'scale(1)';
              }, 50);
            };
            reader.readAsDataURL(file);
          } else if (preview) {
            // Animate image preview removal
            preview.style.transition = 'all 0.3s ease';
            preview.style.opacity = '0';
            preview.style.transform = 'scale(0.8)';
            setTimeout(() => {
              preview.style.display = 'none';
            }, 300);
          }
        });
      }
      
      // Real-time room name validation
      const roomNameInput = document.querySelector('input[name="name"]');
      if (roomNameInput) {
        let validationTimeout;
        roomNameInput.addEventListener('input', function() {
          clearTimeout(validationTimeout);
          const name = this.value.trim();
          
          if (name.length >= 3) {
            validationTimeout = setTimeout(() => {
              // Check if room name exists
              fetch('dashboard_admin.php', {
                method: 'POST',
                headers: {
                  'Content-Type': 'application/x-www-form-urlencoded',
                  'X-Requested-With': 'XMLHttpRequest'
                },
                body: `room_action=check_name&name=${encodeURIComponent(name)}`
              })
              .then(response => response.json())
              .then(data => {
                const submitBtn = document.querySelector('button[type="submit"]');
                if (data.exists) {
                  this.style.borderColor = '#dc3545';
                  if (submitBtn) {
                    submitBtn.disabled = true;
                    submitBtn.title = 'Nama ruangan sudah ada';
                  }
                } else {
                  this.style.borderColor = '#28a745';
                  if (submitBtn) {
                    submitBtn.disabled = false;
                    submitBtn.title = '';
                  }
                }
              })
              .catch(error => {
                console.error('Validation error:', error);
              });
            }, 500);
          } else {
            this.style.borderColor = '';
            const submitBtn = document.querySelector('button[type="submit"]');
            if (submitBtn) {
              submitBtn.disabled = false;
              submitBtn.title = '';
            }
          }
        });
      }
      
      // Form Validation & AJAX Submission
      if (createRoomForm) {
        createRoomForm.addEventListener('submit', function(e) {
          e.preventDefault(); // Prevent default form submission
          
          const name = this.querySelector('input[name="name"]').value.trim();
          const capacity = parseInt(this.querySelector('input[name="capacity"]').value);
          const status = this.querySelector('select[name="status"]').value;
          const description = this.querySelector('textarea[name="description"]').value.trim();
          const imageFile = this.querySelector('input[name="image_file"]').files[0];
          
          // Validation
          if (!name || name.length < 3) {
            showToast('error', 'Error!', 'Nama ruangan minimal 3 karakter');
            return false;
          }
          
          if (!capacity || capacity < 1 || capacity > 1000) {
            showToast('error', 'Error!', 'Kapasitas harus antara 1-1000 orang');
            return false;
          }
          
          if (!status) {
            showToast('error', 'Error!', 'Pilih status ruangan');
            return false;
          }
          
          // Show loading state with animation
          const submitBtn = this.querySelector('button[type="submit"]');
          const originalText = submitBtn.innerHTML;
          
          // Add loading animation
          submitBtn.style.transform = 'scale(0.95)';
          submitBtn.style.transition = 'all 0.2s ease';
          setTimeout(() => {
            submitBtn.style.transform = 'scale(1)';
            submitBtn.innerHTML = '<i class="fa-solid fa-spinner fa-spin me-2"></i>Menyimpan...';
            submitBtn.disabled = true;
          }, 100);
          
          // Prepare form data
          const formData = new FormData();
          formData.append('room_action', 'create');
          formData.append('name', name);
          formData.append('capacity', capacity);
          formData.append('status', status);
          formData.append('description', description);
          if (imageFile) {
            formData.append('image_file', imageFile);
          }
          
          // Submit via AJAX
          fetch('dashboard_admin.php', {
            method: 'POST',
            body: formData,
            headers: {
              'X-Requested-With': 'XMLHttpRequest'
            }
          })
          .then(response => response.json())
          .then(data => {
            if (data.success) {
              showToast('success', 'Berhasil!', data.message);
              // Reset form
              this.reset();
              const imagePreview = document.getElementById('imagePreview');
              if (imagePreview) {
                imagePreview.style.display = 'none';
              }
              // Reload page to show updated data
              setTimeout(() => {
                window.location.reload();
              }, 1500);
            } else {
              showToast('error', 'Error!', data.message);
            }
          })
          .catch(error => {
            console.error('Error:', error);
            showToast('error', 'Error!', 'Terjadi kesalahan saat menyimpan');
          })
          .finally(() => {
            // Reset button state
            submitBtn.innerHTML = originalText;
            submitBtn.disabled = false;
          });
        });
      }
    });
    
    // Toggle Edit Form
    function toggleEditForm(roomId) {
      // Close all other edit forms first
      const allEditForms = document.querySelectorAll('.room-edit-form');
      allEditForms.forEach(form => {
        if (form.id !== 'editForm_' + roomId) {
          form.style.display = 'none';
        }
      });
      
      const editForm = document.getElementById('editForm_' + roomId);
      if (editForm) {
        const isVisible = editForm.style.display !== 'none';
        editForm.style.display = isVisible ? 'none' : 'block';
        
        if (!isVisible) {
          // Scroll to form
          editForm.scrollIntoView({ behavior: 'smooth', block: 'nearest' });
          
          // Add AJAX submit handler for edit form
          const editFormElement = editForm.querySelector('form');
          if (editFormElement && !editFormElement.hasAttribute('data-ajax-handled')) {
            editFormElement.setAttribute('data-ajax-handled', 'true');
            editFormElement.addEventListener('submit', function(e) {
              e.preventDefault();
              
              const name = this.querySelector('input[name="name"]').value.trim();
              const capacity = parseInt(this.querySelector('input[name="capacity"]').value);
              const description = this.querySelector('textarea[name="description"]').value.trim();
              const imageFile = this.querySelector('input[name="image_file"]').files[0];
              
              // Validation
              if (!name || name.length < 3) {
                showToast('error', 'Error!', 'Nama ruangan minimal 3 karakter');
                return false;
              }
              
              if (!capacity || capacity < 1 || capacity > 1000) {
                showToast('error', 'Error!', 'Kapasitas harus antara 1-1000 orang');
                return false;
              }
              
              // Show loading state
              const submitBtn = this.querySelector('button[type="submit"]');
              const originalText = submitBtn.innerHTML;
              submitBtn.innerHTML = '<i class="fa-solid fa-spinner fa-spin me-2"></i>Menyimpan...';
              submitBtn.disabled = true;
              
              // Prepare form data
              const formData = new FormData();
              formData.append('room_action', 'update');
              formData.append('room_id', roomId);
              formData.append('name', name);
              formData.append('capacity', capacity);
              formData.append('description', description);
              if (imageFile) {
                formData.append('image_file', imageFile);
              }
              
              // Submit via AJAX
              fetch('dashboard_admin.php', {
                method: 'POST',
                body: formData,
                headers: {
                  'X-Requested-With': 'XMLHttpRequest'
                }
              })
              .then(response => response.json())
              .then(data => {
                if (data.success) {
                  showToast('success', 'Berhasil!', data.message);
                  // Hide edit form
                  editForm.style.display = 'none';
                  // Reload page to show updated data
                  setTimeout(() => {
                    // Force reload with aggressive cache busting
                    const timestamp = Date.now();
                    const random = Math.random();
                    window.location.href = window.location.pathname + '?v=' + timestamp + '&t=' + random + '&r=' + Math.floor(Math.random() * 10000);
                  }, 1500);
                } else {
                  showToast('error', 'Error!', data.message);
                }
              })
              .catch(error => {
                console.error('Error:', error);
                showToast('error', 'Error!', 'Terjadi kesalahan saat menyimpan');
              })
              .finally(() => {
                // Reset button state
                submitBtn.innerHTML = originalText;
                submitBtn.disabled = false;
              });
            });
          }
        }
      }
    }
    
    // View Room Details
    function viewRoomDetails(roomId) {
      // Find room data from the page
      const roomCard = document.querySelector(`[data-room-id="${roomId}"]`);
      if (roomCard) {
        const name = roomCard.getAttribute('data-room-name') || 'Ruangan';
        const capacity = roomCard.getAttribute('data-room-capacity') || '0';
        const desc = roomCard.getAttribute('data-room-desc') || '';
        const status = roomCard.getAttribute('data-room-status') || 'available';
        const image = roomCard.getAttribute('data-room-image') || '';
        
        const statusLabel = (status === 'available') ? 'Tersedia' : 
                           (status === 'unavailable') ? 'Tidak Tersedia' : 
                           (status === 'borrowed') ? 'Sedang Dipinjam' : 'Pemeliharaan';
        
        // Update modal content
        const roomTitleEl = document.getElementById('roomTitle');
        const roomMetaEl = document.getElementById('roomMeta');
        const roomDescEl = document.getElementById('roomDesc');
        const roomImageEl = document.getElementById('roomImg');
        
        if (roomTitleEl) roomTitleEl.textContent = name;
        if (roomMetaEl) roomMetaEl.textContent = `Kapasitas ${capacity} | Status: ${statusLabel}`;
        if (roomDescEl) roomDescEl.textContent = desc || 'Tidak ada deskripsi.';
        
        // Show/hide image
        if (roomImageEl) {
          if (image && image.trim() !== '') {
            roomImageEl.src = image;
            roomImageEl.style.display = 'block';
          } else {
            roomImageEl.style.display = 'none';
          }
        }
        
        // Show modal
        const roomDetailModal = document.getElementById('roomDetailModal');
        if (roomDetailModal) {
          roomDetailModal.classList.add('show');
        }
      }
    }
    
    // Toggle View Mode (Grid/List)
    function toggleViewMode() {
      const viewModeBtn = document.getElementById('viewModeBtn');
      const roomsGrid = document.getElementById('roomsGrid');
      
      if (viewModeBtn && roomsGrid) {
        const isGrid = roomsGrid.classList.contains('grid-view');
        
        if (isGrid) {
          // Switch to list view
          roomsGrid.classList.remove('grid-view');
          roomsGrid.classList.add('list-view');
          viewModeBtn.innerHTML = '<i class="fa-solid fa-list me-2"></i> List View';
        } else {
          // Switch to grid view
          roomsGrid.classList.remove('list-view');
          roomsGrid.classList.add('grid-view');
          viewModeBtn.innerHTML = '<i class="fa-solid fa-th-large me-2"></i> Grid View';
        }
      }
    }
    
    // Handle Booking Action (Approve/Reject)
    function handleBookingAction(bookingId, action) {
      const actionText = action === 'approve' ? 'menyetujui' : 'menolak';
      const confirmMessage = `Apakah Anda yakin ingin ${actionText} peminjaman ini?`;
      
      if (confirm(confirmMessage)) {
        // Show loading state
        const buttons = document.querySelectorAll(`button[onclick*="${bookingId}"]`);
        buttons.forEach(btn => {
          btn.disabled = true;
          btn.innerHTML = '<i class="fa-solid fa-spinner fa-spin"></i>';
        });
        
        // Prepare form data
        const formData = new FormData();
        formData.append('booking_action', action);
        formData.append('booking_id', bookingId);
        
        // Submit via AJAX
        fetch('dashboard_admin.php', {
          method: 'POST',
          body: formData,
          headers: {
            'X-Requested-With': 'XMLHttpRequest'
          }
        })
        .then(response => response.json())
        .then(data => {
          if (data.success) {
            showToast('success', 'Berhasil!', data.message);
            // Reload page to show updated data
            setTimeout(() => {
              window.location.reload();
            }, 1500);
          } else {
            showToast('error', 'Error!', data.message);
            // Reset button state
            buttons.forEach(btn => {
              btn.disabled = false;
              btn.innerHTML = action === 'approve' ? '<i class="fa-solid fa-check"></i>' : '<i class="fa-solid fa-xmark"></i>';
            });
          }
        })
        .catch(error => {
          console.error('Error:', error);
          showToast('error', 'Error!', 'Terjadi kesalahan saat memproses');
          // Reset button state
          buttons.forEach(btn => {
            btn.disabled = false;
            btn.innerHTML = action === 'approve' ? '<i class="fa-solid fa-check"></i>' : '<i class="fa-solid fa-xmark"></i>';
          });
        });
      }
    }
    
  </script>

  <!-- Room Detail Modal -->
  <div class="modal" id="roomDetailModal">
    <div class="modal-content">
      <button class="modal-close" id="closeRoomDetail">
        <i class="fa-solid fa-xmark"></i>
      </button>
      <div class="modal-header">
        <div class="modal-icon"><i class="fa-solid fa-door-open"></i></div>
        <h3 class="modal-title" id="roomTitle">Detail Ruangan</h3>
        <p class="modal-subtitle" id="roomMeta"></p>
      </div>
      <hr class="modal-divider">
      <img id="roomImg" alt="Gambar Ruangan" style="width:100%;border-radius:10px;display:none;margin:10px 0;" />
      <p class="modal-description" id="roomDesc"></p>
      <!-- Admin tidak perlu tombol pinjam ruangan -->
    </div>
  </div>
  
  <!-- Delete Room Confirmation Modal -->
  <div class="modal" id="deleteRoomModal">
    <div class="modal-content">
      <button class="modal-close" id="closeDeleteRoomModal">
        <i class="fa-solid fa-xmark"></i>
      </button>
      
      <div class="modal-header">
        <div class="modal-icon">
          <i class="fa-solid fa-trash"></i>
        </div>
        <h3 class="modal-title">Konfirmasi Hapus Ruangan</h3>
        <p class="modal-subtitle">Apakah Anda yakin ingin menghapus ruangan ini?</p>
      </div>
      
      <hr class="modal-divider">
      
      <p class="modal-description">
        Tindakan ini tidak dapat dibatalkan. Semua data ruangan akan dihapus secara permanen.
      </p>
      
      <div class="modal-actions">
        <button class="btn btn-light" id="cancelDeleteRoom">
          <i class="fa-solid fa-times me-2"></i> Batal
        </button>
        <button class="btn btn-danger" id="confirmDeleteRoom">
          <i class="fa-solid fa-trash me-2"></i> Ya, Hapus
        </button>
      </div>
      
      <input type="hidden" id="deleteRoomId" value="">
    </div>
  </div>
  
  <!-- Upload Image Modal -->
  <div class="modal" id="uploadImageModal">
    <div class="modal-content">
      <button class="modal-close" id="closeUploadImageModal">
        <i class="fa-solid fa-xmark"></i>
      </button>
      
      <div class="modal-header">
        <div class="modal-icon">
          <i class="fa-solid fa-image"></i>
        </div>
        <h3 class="modal-title" id="uploadImageTitle">Upload Gambar Ruangan</h3>
        <p class="modal-subtitle">Pilih gambar untuk ruangan ini</p>
      </div>
      
      <hr class="modal-divider">
      
      <form method="post" enctype="multipart/form-data" id="uploadImageForm">
        <input type="hidden" name="room_action" value="update_image" />
        <input type="hidden" name="room_id" id="uploadRoomId" value="" />
        
        <div class="mb-3">
          <label class="form-label">Pilih Gambar</label>
          <input type="file" name="image_file" accept="image/png,image/jpeg,image/webp" 
                 class="form-control" id="imageFileInput" required />
          <small class="text-muted">Format: JPG, PNG, WEBP. Maksimal 5MB</small>
        </div>
        
        <div id="imagePreview" style="margin: 15px 0; display: none;">
          <img id="previewImage" style="max-width: 100%; max-height: 200px; border-radius: 8px; border: 2px solid #dee2e6;" />
        </div>
        
        <div class="modal-actions">
          <button type="button" class="btn btn-light" id="cancelUploadImage">
            <i class="fa-solid fa-times me-2"></i> Batal
          </button>
          <button type="submit" class="btn btn-success">
            <i class="fa-solid fa-upload me-2"></i> Upload Gambar
          </button>
        </div>
      </form>
    </div>
  </div>
  
  <!-- Logout Confirmation Modal -->
  <div class="modal" id="logoutModal">
    <div class="modal-content">
      <button class="modal-close" id="closeLogoutModal">
        <i class="fa-solid fa-xmark"></i>
      </button>
      
      <div class="modal-header">
        <div class="modal-icon">
          <i class="fa-solid fa-right-from-bracket"></i>
        </div>
        <h3 class="modal-title">Konfirmasi Keluar</h3>
        <p class="modal-subtitle">Apakah Anda yakin ingin keluar?</p>
      </div>
      
      <hr class="modal-divider">
      
      <p class="modal-description">
        Anda akan keluar dari sistem dan diarahkan ke halaman login. Pastikan semua data telah tersimpan.
      </p>
      
      <div class="modal-actions">
        <button class="btn btn-light" id="cancelLogout">
          <i class="fa-solid fa-times me-2"></i> Batal
        </button>
        <button class="btn btn-danger" id="confirmLogout">
          <i class="fa-solid fa-sign-out-alt me-2"></i> Ya, Keluar
        </button>
      </div>
    </div>
  </div>
  
  <!-- Toast Container -->
  <div class="toast-container" id="toastContainer"></div>
  
  <!-- Booking Modal -->
  <div class="modal" id="bookingModal">
    <div class="modal-content">
      <button class="modal-close" id="closeBookingModal">
        <i class="fa-solid fa-xmark"></i>
      </button>
      
      <div class="modal-header">
        <div class="modal-icon">
          <i class="fa-solid fa-calendar-plus"></i>
        </div>
        <h3 class="modal-title" id="bookingTitle">Pinjam Ruangan</h3>
        <p class="modal-subtitle" id="bookingSubtitle">Lengkapi form di bawah untuk meminjam ruangan</p>
      </div>
      
      <hr class="modal-divider">
      
      <form method="post" id="bookingForm">
        <input type="hidden" name="booking_action" value="create_booking" />
        <input type="hidden" name="room_id" id="bookingRoomId" value="" />
        
        <div class="mb-3">
          <label class="form-label">Tanggal Peminjaman <span class="text-danger">*</span></label>
          <input type="date" name="booking_date" id="bookingDate" class="form-control" required />
          <small class="text-muted">Tanggal tidak boleh di masa lalu</small>
        </div>
        
        <div class="row mb-3">
          <div class="col-md-6">
            <label class="form-label">Waktu Mulai <span class="text-danger">*</span></label>
            <input type="time" name="start_time" id="startTime" class="form-control" required />
          </div>
          <div class="col-md-6">
            <label class="form-label">Waktu Selesai <span class="text-danger">*</span></label>
            <input type="time" name="end_time" id="endTime" class="form-control" required />
          </div>
        </div>
        
        <div class="mb-3">
          <label class="form-label">Jumlah Orang <span class="text-danger">*</span></label>
          <input type="number" name="capacity" id="bookingCapacity" min="1" class="form-control" required />
          <small class="text-muted">Maksimal: <span id="maxCapacity">0</span> orang</small>
        </div>
        
        <div class="modal-actions">
          <button type="button" class="btn btn-light" id="cancelBooking">
            <i class="fa-solid fa-times me-2"></i> Batal
          </button>
          <button type="submit" class="btn btn-success">
            <i class="fa-solid fa-calendar-plus me-2"></i> Ajukan Peminjaman
          </button>
        </div>
      </form>
    </div>
  </div>
  
  <!-- User Detail Modal -->
  <div class="modal" id="userDetailModal">
    <div class="modal-content">
      <button class="modal-close" id="closeUserDetail">
        <i class="fa-solid fa-xmark"></i>
      </button>
      
      <div class="modal-header">
        <div class="modal-icon user-avatar-modal">
          <i class="fa-solid fa-user"></i>
        </div>
        <h3 class="modal-title" id="userDetailName">User Name</h3>
        <p class="modal-subtitle" id="userDetailNIK">NIK: 123456789</p>
      </div>
      
      <hr class="modal-divider">
      
      <div class="modal-info">
        <div class="info-item">
          <strong>Username:</strong> <span id="userDetailUsername">username</span>
        </div>
        <div class="info-item">
          <strong>NIK:</strong> <span id="userDetailNIKValue">123456789</span>
        </div>
        <div class="info-item">
          <strong>Role:</strong> <span id="userDetailRole">User</span>
        </div>
        <div class="info-item">
          <strong>Bergabung sejak:</strong> <span id="userDetailJoinDate">01 Januari 2025</span>
        </div>
      </div>
    </div>
  </div>
  
  <script>
    // Toast Notification System
    function showToast(type, title, message, duration = 5000) {
      const container = document.getElementById('toastContainer');
      if (!container) return;
      
      const toast = document.createElement('div');
      toast.className = `toast ${type}`;
      
      const iconMap = {
        success: 'fa-check',
        error: 'fa-times',
        warning: 'fa-exclamation-triangle',
        info: 'fa-info'
      };
      
      toast.innerHTML = `
        <button class="toast-close" onclick="closeToast(this)">
          <i class="fa-solid fa-times"></i>
        </button>
        <div class="toast-header">
          <div class="toast-icon">
            <i class="fa-solid ${iconMap[type] || 'fa-info'}"></i>
          </div>
          <h6 class="toast-title">${title}</h6>
        </div>
        <p class="toast-message">${message}</p>
      `;
      
      container.appendChild(toast);
      
      // Auto remove after duration
      setTimeout(() => {
        closeToast(toast.querySelector('.toast-close'));
      }, duration);
    }
    
    function closeToast(closeBtn) {
      const toast = closeBtn.closest('.toast');
      if (toast) {
        toast.style.animation = 'slideOutRight 0.3s ease';
        setTimeout(() => {
          if (toast.parentNode) {
            toast.parentNode.removeChild(toast);
          }
        }, 300);
      }
    }
    
    // Enhanced form submission with toast feedback
    document.addEventListener('DOMContentLoaded', function() {
      // Handle form submissions
      const forms = document.querySelectorAll('form[method="post"]');
      forms.forEach(form => {
        form.addEventListener('submit', function(e) {
          const submitBtn = this.querySelector('button[type="submit"]');
          if (submitBtn) {
            const originalText = submitBtn.innerHTML;
            submitBtn.innerHTML = '<i class="fa-solid fa-spinner fa-spin me-2"></i>Memproses...';
            submitBtn.disabled = true;
            
            // Re-enable button after 3 seconds (fallback)
            setTimeout(() => {
              submitBtn.innerHTML = originalText;
              submitBtn.disabled = false;
            }, 3000);
          }
        });
      });
      
      // Show success toast if there's a flash message
      <?php if (!empty($flashMessage)): ?>
        showToast('success', 'Berhasil!', '<?php echo addslashes($flashMessage); ?>');
      <?php endif; ?>
      
      // Countdown Timer
      function updateCountdown() {
        const now = new Date();
        const lastDayOfMonth = new Date(now.getFullYear(), now.getMonth() + 1, 0).getDate();
        const currentDay = now.getDate();
        const daysRemaining = lastDayOfMonth - currentDay;
        
        const countdownText = document.querySelector('.countdown-text');
        if (countdownText) {
          countdownText.textContent = `Sisa ${daysRemaining} hari`;
        }
        
        // Update countdown every hour
        setTimeout(updateCountdown, 3600000);
      }
      
      // Start countdown timer
      updateCountdown();
      
      // Prevent form resubmission on page refresh
      if (window.history.replaceState) {
        window.history.replaceState(null, null, window.location.href);
      }
      
      // Handle browser back/forward buttons
      window.addEventListener('popstate', function(event) {
        // Clear any form data that might cause resubmit
        const forms = document.querySelectorAll('form');
        forms.forEach(form => {
          form.reset();
        });
      });
      
      // Clear form data on page load to prevent resubmit
      window.addEventListener('beforeunload', function() {
        const forms = document.querySelectorAll('form');
        forms.forEach(form => {
          form.reset();
        });
      });
    });
    
    // Enhanced delete confirmation with room name
    window.deleteRoom = function(roomId) {
      const roomCard = document.querySelector(`[data-room-id="${roomId}"]`);
      const roomName = roomCard ? roomCard.getAttribute('data-room-name') : 'ruangan ini';
      
      const deleteModal = document.getElementById('deleteRoomModal');
      const confirmBtn = document.getElementById('confirmDeleteRoom');
      const roomIdInput = document.getElementById('deleteRoomId');
      
      if (deleteModal && roomIdInput) {
        // Update modal content with room name
        const modalTitle = deleteModal.querySelector('.modal-title');
        const modalDescription = deleteModal.querySelector('.modal-description');
        
        if (modalTitle) {
          modalTitle.textContent = `Konfirmasi Hapus Ruangan "${roomName}"`;
        }
        
        if (modalDescription) {
          modalDescription.innerHTML = `
            <strong>Peringatan:</strong> Tindakan ini tidak dapat dibatalkan. 
            Semua data ruangan <strong>"${roomName}"</strong> akan dihapus secara permanen, 
            termasuk riwayat peminjaman yang terkait.
          `;
        }
        
        roomIdInput.value = roomId;
        deleteModal.classList.add('show');
        
        // Reset confirm button state
        if (confirmBtn) {
          confirmBtn.innerHTML = '<i class="fa-solid fa-trash me-2"></i> Ya, Hapus';
          confirmBtn.disabled = false;
        }
      }
    };
    
    // Upload Room Image Function
    window.uploadRoomImage = function(roomId) {
      const roomCard = document.querySelector(`[data-room-id="${roomId}"]`);
      const roomName = roomCard ? roomCard.getAttribute('data-room-name') : 'ruangan ini';
      
      const uploadModal = document.getElementById('uploadImageModal');
      const uploadTitle = document.getElementById('uploadImageTitle');
      const uploadRoomId = document.getElementById('uploadRoomId');
      const imageFileInput = document.getElementById('imageFileInput');
      const imagePreview = document.getElementById('imagePreview');
      const previewImage = document.getElementById('previewImage');
      const uploadForm = document.getElementById('uploadImageForm');
      
      if (uploadModal && uploadRoomId) {
        // Update modal title with room name
        if (uploadTitle) {
          uploadTitle.textContent = `Upload Gambar - ${roomName}`;
        }
        
        uploadRoomId.value = roomId;
        uploadModal.classList.add('show');
        
        // Reset form
        if (imageFileInput) {
          imageFileInput.value = '';
        }
        if (imagePreview) {
          imagePreview.style.display = 'none';
        }
        
        // Add AJAX submit handler for upload form
        if (uploadForm && !uploadForm.hasAttribute('data-ajax-handled')) {
          uploadForm.setAttribute('data-ajax-handled', 'true');
          uploadForm.addEventListener('submit', function(e) {
            e.preventDefault();
            
            const file = this.querySelector('input[name="image_file"]').files[0];
            if (!file) {
              showToast('error', 'Error!', 'Pilih file gambar terlebih dahulu');
              return false;
            }
            
            // Show loading state
            const submitBtn = this.querySelector('button[type="submit"]');
            const originalText = submitBtn.innerHTML;
            submitBtn.innerHTML = '<i class="fa-solid fa-spinner fa-spin me-2"></i>Uploading...';
            submitBtn.disabled = true;
            
            // Prepare form data
            const formData = new FormData();
            formData.append('room_action', 'update_image');
            formData.append('room_id', roomId);
            formData.append('image_file', file);
            
            // Submit via AJAX
            fetch('dashboard_admin.php', {
              method: 'POST',
              body: formData,
              headers: {
                'X-Requested-With': 'XMLHttpRequest'
              }
            })
            .then(response => response.json())
            .then(data => {
              if (data.success) {
                showToast('success', 'Berhasil!', data.message);
                // Close modal
                uploadModal.classList.remove('show');
                // Reload page to show updated data
                setTimeout(() => {
                  window.location.reload();
                }, 1500);
              } else {
                showToast('error', 'Error!', data.message);
              }
            })
            .catch(error => {
              console.error('Error:', error);
              showToast('error', 'Error!', 'Terjadi kesalahan saat upload');
            })
            .finally(() => {
              // Reset button state
              submitBtn.innerHTML = originalText;
              submitBtn.disabled = false;
            });
          });
        }
      }
    };
    
    // Handle image preview in upload modal
    const imageFileInput = document.getElementById('imageFileInput');
    if (imageFileInput) {
      imageFileInput.addEventListener('change', function(e) {
        const file = e.target.files[0];
        const preview = document.getElementById('imagePreview');
        const previewImg = document.getElementById('previewImage');
        
        if (file && preview && previewImg) {
          const reader = new FileReader();
          reader.onload = function(e) {
            previewImg.src = e.target.result;
            preview.style.display = 'block';
          };
          reader.readAsDataURL(file);
        } else if (preview) {
          preview.style.display = 'none';
        }
      });
    }
    
      // Handle upload image modal close
      const closeUploadImageModal = document.getElementById('closeUploadImageModal');
      const cancelUploadImage = document.getElementById('cancelUploadImage');
      const uploadImageModal = document.getElementById('uploadImageModal');
      
      if (closeUploadImageModal) {
        closeUploadImageModal.addEventListener('click', function() {
          uploadImageModal.classList.remove('show');
        });
      }
      
      if (cancelUploadImage) {
        cancelUploadImage.addEventListener('click', function() {
          uploadImageModal.classList.remove('show');
        });
      }
      
      if (uploadImageModal) {
        uploadImageModal.addEventListener('click', function(e) {
          if (e.target === uploadImageModal) {
            uploadImageModal.classList.remove('show');
          }
        });
      }
      
      // User Detail Modal functionality
      const userDetailModal = document.getElementById('userDetailModal');
      const closeUserDetail = document.getElementById('closeUserDetail');
      const userDetailName = document.getElementById('userDetailName');
      const userDetailNIK = document.getElementById('userDetailNIK');
      const userDetailUsername = document.getElementById('userDetailUsername');
      const userDetailNIKValue = document.getElementById('userDetailNIKValue');
      const userDetailRole = document.getElementById('userDetailRole');
      const userDetailJoinDate = document.getElementById('userDetailJoinDate');
      const userAvatarModal = document.querySelector('.user-avatar-modal');
      
      // Function to open user detail modal
      function openUserDetail(userCard) {
        const username = userCard.getAttribute('data-username');
        const nik = userCard.getAttribute('data-nik') || username;
        const role = userCard.getAttribute('data-role');
        const joinDate = userCard.getAttribute('data-join-date');
        
        // Update modal content
        userDetailName.textContent = username;
        userDetailNIK.textContent = `NIK: ${nik}`;
        userDetailUsername.textContent = username;
        userDetailNIKValue.textContent = nik;
        userDetailRole.textContent = role.charAt(0).toUpperCase() + role.slice(1);
        userDetailJoinDate.textContent = joinDate;
        
        // Update avatar color based on role
        userAvatarModal.className = `user-avatar-modal ${role}`;
        
        // Show modal
        userDetailModal.classList.add('show');
      }
      
      // Close user detail modal
      if (closeUserDetail) {
        closeUserDetail.addEventListener('click', function() {
          userDetailModal.classList.remove('show');
        });
      }
      
      // Close modal when clicking outside
      if (userDetailModal) {
        userDetailModal.addEventListener('click', function(e) {
          if (e.target === userDetailModal) {
            userDetailModal.classList.remove('show');
          }
        });
      }
      
      // Add click event to user cards
      document.addEventListener('click', function(e) {
        const userCard = e.target.closest('.user-card');
        if (userCard) {
          e.preventDefault();
          openUserDetail(userCard);
        }
      });
      
      // Booking Modal functionality
      const bookingModal = document.getElementById('bookingModal');
      const closeBookingModal = document.getElementById('closeBookingModal');
      const cancelBooking = document.getElementById('cancelBooking');
      const bookingForm = document.getElementById('bookingForm');
      
      // Open booking modal
      window.openBookingModal = function(roomId, roomName, maxCapacity) {
        const modal = document.getElementById('bookingModal');
        const title = document.getElementById('bookingTitle');
        const subtitle = document.getElementById('bookingSubtitle');
        const roomIdInput = document.getElementById('bookingRoomId');
        const maxCapacitySpan = document.getElementById('maxCapacity');
        const capacityInput = document.getElementById('bookingCapacity');
        const dateInput = document.getElementById('bookingDate');
        
        if (modal && roomIdInput) {
          // Set minimum date to today
          const today = new Date().toISOString().split('T')[0];
          dateInput.min = today;
          dateInput.value = today;
          
          // Update modal content
          title.textContent = `Pinjam Ruangan: ${roomName}`;
          subtitle.textContent = `Kapasitas maksimal: ${maxCapacity} orang`;
          maxCapacitySpan.textContent = maxCapacity;
          capacityInput.max = maxCapacity;
          capacityInput.value = 1;
          
          roomIdInput.value = roomId;
          modal.classList.add('show');
        }
      };
      
      // Close booking modal
      if (closeBookingModal) {
        closeBookingModal.addEventListener('click', function() {
          bookingModal.classList.remove('show');
        });
      }
      
      if (cancelBooking) {
        cancelBooking.addEventListener('click', function() {
          bookingModal.classList.remove('show');
        });
      }
      
      if (bookingModal) {
        bookingModal.addEventListener('click', function(e) {
          if (e.target === bookingModal) {
            bookingModal.classList.remove('show');
          }
        });
      }
      
      // Handle booking form submission
      if (bookingForm) {
        bookingForm.addEventListener('submit', function(e) {
          e.preventDefault();
          
          const formData = new FormData(this);
          const submitBtn = this.querySelector('button[type="submit"]');
          const originalText = submitBtn.innerHTML;
          
          // Show loading state
          submitBtn.innerHTML = '<i class="fa-solid fa-spinner fa-spin me-2"></i>Mengajukan...';
          submitBtn.disabled = true;
          
          // Submit via AJAX
          fetch('dashboard_user.php', {
            method: 'POST',
            body: formData,
            headers: {
              'X-Requested-With': 'XMLHttpRequest'
            }
          })
          .then(response => response.json())
          .then(data => {
            if (data.success) {
              showToast('success', 'Berhasil!', data.message);
              // Close modal
              bookingModal.classList.remove('show');
              // Reset form
              this.reset();
              // Reload page to show updated data
              setTimeout(() => {
                window.location.reload();
              }, 1500);
            } else {
              showToast('error', 'Error!', data.message);
            }
          })
          .catch(error => {
            console.error('Error:', error);
            showToast('error', 'Error!', 'Terjadi kesalahan saat mengajukan peminjaman');
          })
          .finally(() => {
            // Reset button state
            submitBtn.innerHTML = originalText;
            submitBtn.disabled = false;
          });
        });
      }
  </script>
</body>
</html>
