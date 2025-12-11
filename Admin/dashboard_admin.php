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

// Jika user yang login bukan admin, redirect ke dashboard user
if ($_SESSION['role'] !== 'admin') {
    header('Location: ../User/dashboard_user.php');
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
    
    
    // Sinkronisasi otomatis status booking/ruangan berdasarkan waktu saat ini
    try {
        // 1) Tandai booking yang sudah lewat sebagai completed
        $pdo->exec('UPDATE `bookings`
                    SET `status` = "completed"
                    WHERE `status` IN ("approved","ongoing","dipinjam")
                      AND NOW() > TIMESTAMP(`date`, `end_time`)');

        // 2) Pastikan status ruangan mengikuti kondisi jadwal saat ini
        // 2a) Set borrowed bila ada booking aktif saat ini
        $pdo->exec('UPDATE `rooms` r
                    SET r.`status` = "borrowed"
                    WHERE EXISTS (
                      SELECT 1 FROM `bookings` b
                      WHERE b.`room_id` = r.`id`
                        AND b.`status` IN ("approved","ongoing","dipinjam")
                        AND NOW() BETWEEN TIMESTAMP(b.`date`, b.`start_time`) AND TIMESTAMP(b.`date`, b.`end_time`)
                    )');

        // 2b) Selain itu, set available jika tidak ada booking aktif yang menutupi sekarang
        $pdo->exec('UPDATE `rooms` r
                    SET r.`status` = "available"
                    WHERE NOT EXISTS (
                      SELECT 1 FROM `bookings` b
                      WHERE b.`room_id` = r.`id`
                        AND b.`status` IN ("approved","ongoing","dipinjam")
                        AND NOW() BETWEEN TIMESTAMP(b.`date`, b.`start_time`) AND TIMESTAMP(b.`date`, b.`end_time`)
                    )
                    AND (r.`status` IS NULL OR r.`status` <> "unavailable")');
    } catch (Throwable $t) {
        // Abaikan jika skema berbeda; hanya logging agar tidak mengganggu halaman
        error_log('Auto-sync rooms/bookings failed: ' . $t->getMessage());
    }

    // Ambil data user yang sedang login
    $user_id = $_SESSION['user_id'];
    $stmt = $pdo->prepare("SELECT * FROM users WHERE id = ?");
    $stmt->execute([$user_id]);
    $user = $stmt->fetch();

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

    // Hitung jumlah pengguna yang login (fallback ke total users bila kolom tidak ada)
    $onlineUsers = 0;
    try {
        // Coba pakai last_login dalam 24 jam terakhir sebagai pendekatan
        $onlineUsers = $safeCount($pdo, 'SELECT COUNT(*) FROM users WHERE last_login >= (NOW() - INTERVAL 1 DAY)');
        if ($onlineUsers === 0) {
            // Jika kolom tidak ada atau hasil 0, fallback ke total user agar tidak kosong
            $onlineUsers = $safeCount($pdo, 'SELECT COUNT(*) FROM users');
        }
    } catch (Throwable $t) {
        $onlineUsers = $safeCount($pdo, 'SELECT COUNT(*) FROM users');
    }

    // Hitung data ruangan dan peminjaman
    $totalRooms = $safeCount($pdo, 'SELECT COUNT(*) FROM rooms');
    // Hanya hitung peminjaman yang aktif (tidak termasuk completed, rejected, pending)
    $borrowedRooms = $safeCount($pdo, 'SELECT COUNT(DISTINCT room_id) FROM bookings WHERE status IN ("approved","ongoing","dipinjam") AND date >= CURDATE()');
    $availableRooms = max(0, $totalRooms - $borrowedRooms);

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
            try {
                $bookingStmt = $pdo->prepare('SELECT COUNT(*) FROM bookings WHERE room_id = ? AND status IN ("approved", "ongoing", "pending") AND date >= CURDATE()');
                $bookingStmt->execute([$room['id']]);
                $activeBookings = (int)$bookingStmt->fetchColumn();
            } catch (Throwable $t) {
                $activeBookings = 0;
            }
            
            if ($activeBookings > 0) {
                $rooms[$index]['status'] = 'borrowed';
                $rooms[$index]['status_label'] = 'Sedang Dipinjam';
                $rooms[$index]['can_edit'] = false;
                $rooms[$index]['can_delete'] = false;
                $rooms[$index]['active_bookings'] = $activeBookings;
            } else {
                $rooms[$index]['status'] = $room['status'] ?: 'available';
                $rooms[$index]['status_label'] = $room['status'] === 'available' ? 'Tersedia' : 
                                      ($room['status'] === 'unavailable' ? 'Tidak Tersedia' : 'Pemeliharaan');
                $rooms[$index]['can_edit'] = true;
                $rooms[$index]['can_delete'] = true;
                $rooms[$index]['active_bookings'] = 0;
            }
        }
    } catch (Throwable $t) {
        error_log("ERROR: Failed to load rooms - " . $t->getMessage());
        $rooms = [];
    }

    // Tangani aksi persetujuan/penolakan peminjaman
    if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['booking_action'], $_POST['booking_id'])) {
        $action = $_POST['booking_action'];
        $bookingId = (int) $_POST['booking_id'];
        $flashMessage = '';
        
        try {
            if ($action === 'approve') {
                // Cek apakah peminjaman masih pending
                $checkStmt = $pdo->prepare('SELECT status FROM bookings WHERE id = ?');
                $checkStmt->execute([$bookingId]);
                $booking = $checkStmt->fetch();
                
                if (!$booking || $booking['status'] !== 'pending') {
                    throw new Exception('Peminjaman tidak ditemukan atau sudah diproses');
                }
                
                $upd = $pdo->prepare('UPDATE bookings SET status = "approved" WHERE id = ?');
                $upd->execute([$bookingId]);
                $flashMessage = 'Peminjaman berhasil disetujui.';
            } elseif ($action === 'reject') {
                // Cek apakah peminjaman masih pending
                $checkStmt = $pdo->prepare('SELECT status FROM bookings WHERE id = ?');
                $checkStmt->execute([$bookingId]);
                $booking = $checkStmt->fetch();
                
                if (!$booking || $booking['status'] !== 'pending') {
                    throw new Exception('Peminjaman tidak ditemukan atau sudah diproses');
                }
                
                $upd = $pdo->prepare('UPDATE bookings SET status = "rejected" WHERE id = ?');
                $upd->execute([$bookingId]);
                $flashMessage = 'Peminjaman berhasil ditolak.';
            } elseif ($action === 'complete') {
                // Cek apakah peminjaman sudah approved
                $checkStmt = $pdo->prepare('SELECT status FROM bookings WHERE id = ?');
                $checkStmt->execute([$bookingId]);
                $booking = $checkStmt->fetch();
                
                if (!$booking || $booking['status'] !== 'approved') {
                    throw new Exception('Peminjaman tidak ditemukan atau belum disetujui');
                }
                
                $upd = $pdo->prepare('UPDATE bookings SET status = "completed" WHERE id = ?');
                $upd->execute([$bookingId]);
                $flashMessage = 'Peminjaman berhasil ditandai selesai.';
            }
        } catch (Throwable $t) {
            $flashMessage = 'Operasi gagal: ' . $t->getMessage();
        }
        
        // For AJAX requests, return JSON response
        if (isset($_SERVER['HTTP_X_REQUESTED_WITH']) && strtolower($_SERVER['HTTP_X_REQUESTED_WITH']) == 'xmlhttprequest') {
            header('Content-Type: application/json');
            $isSuccess = strpos($flashMessage, 'Operasi gagal') === false;
            echo json_encode(['success' => $isSuccess, 'message' => $flashMessage]);
        exit;
        }
        
        // For non-AJAX requests, just continue without redirect to prevent resubmit dialog
    }

    // Ambil daftar semua peminjaman (pending, approved, rejected) untuk bulan ini
    $currentMonth = date('Y-m');
    $allBookings = [];
    $pendingCount = 0;
    try {
        $q = 'SELECT b.id, b.user_id, b.room_id, b.date, b.start_time, b.end_time, b.capacity, b.status, b.created_at,
                     u.username, u.nik, r.name AS room_name, r.capacity AS room_capacity,
                     TIMESTAMPDIFF(HOUR, b.start_time, b.end_time) AS duration_hours
              FROM bookings b
              JOIN users u ON u.id = b.user_id
              JOIN rooms r ON r.id = b.room_id
              WHERE DATE_FORMAT(b.created_at, "%Y-%m") = ?
              ORDER BY b.created_at DESC';
        $st = $pdo->prepare($q);
        $st->execute([$currentMonth]);
        $allBookings = $st->fetchAll(PDO::FETCH_ASSOC) ?: [];
        
        // Hitung jumlah pending
        foreach ($allBookings as $booking) {
            if ($booking['status'] === 'pending') {
                $pendingCount++;
            }
        }
    } catch (Throwable $t) {
        $allBookings = [];
        $pendingCount = 0;
    }
    
    // Hitung hari tersisa dalam bulan ini untuk countdown
    $lastDayOfMonth = date('t');
    $currentDay = date('j');
    $daysRemaining = $lastDayOfMonth - $currentDay;
    
    // Auto-delete peminjaman yang sudah lebih dari 1 bulan (opsional - bisa diaktifkan)
    // Uncomment baris di bawah jika ingin auto-delete setelah 1 bulan
    /*
    try {
        $deleteOldBookings = $pdo->prepare('DELETE FROM bookings WHERE created_at < DATE_SUB(NOW(), INTERVAL 1 MONTH)');
        $deleteOldBookings->execute();
        $deletedCount = $deleteOldBookings->rowCount();
        if ($deletedCount > 0) {
            error_log("Auto-deleted $deletedCount old bookings");
        }
    } catch (Throwable $t) {
        error_log("Error auto-deleting old bookings: " . $t->getMessage());
    }
    */
    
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
  <title>Dashboard Admin</title>

  <link rel="preconnect" href="https://fonts.googleapis.com">
<link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
<link href="https://fonts.googleapis.com/css2?family=Be+Vietnam+Pro:wght@300;400;500;600;700;800;900&family=Montserrat:ital,wght@0,100..900;1,100..900&family=Roboto+Condensed:ital,wght@0,100..900;1,100..900&display=swap" rel="stylesheet">

  <!-- Icons -->
  <link href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.5.0/css/all.min.css" rel="stylesheet"/>

  <!-- Custom CSS -->
  <link href="../Admin/style.css?v=<?php echo time(); ?>&t=<?php echo microtime(true); ?>&r=<?php echo rand(1000,9999); ?>&cache=<?php echo md5(time()); ?>" rel="stylesheet">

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
        <a href="#" class="sidebar-btn">
          <i class="fa-solid fa-door-open"></i>
          <span class="btn-text">Ruangan</span>
        </a>
        <a href="#" class="sidebar-btn">
          <i class="fa-solid fa-users"></i>
          <span class="btn-text">Pengguna</span>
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
          <h4 class="mb-0">Dashboard Admin</h4>
          <small class="text-muted">Kelola ruangan dan peminjaman dengan mudah</small>
        </div>
        <div class="d-flex align-items-center gap-3">
          <div class="dropdown">
            <button class="dropdown-toggle" id="dropdownToggle" type="button">
              <i class="fa-regular fa-user me-2"></i> <?php echo htmlspecialchars($user['username']); ?>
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
            <h5 class="modal-title"><?php echo htmlspecialchars($user['username']); ?></h5>
            <p class="modal-subtitle">NIK: <?php echo htmlspecialchars($user['nik']); ?></p>
              </div>
          <hr class="modal-divider">
          <div class="modal-info">
            <div class="info-item">
              <strong>Username:</strong> <?php echo htmlspecialchars($user['username']); ?>
            </div>
            <div class="info-item">
              <strong>NIK:</strong> <?php echo htmlspecialchars($user['nik']); ?>
          </div>
            <div class="info-item">
              <strong>Role:</strong> <?php echo ucfirst(htmlspecialchars($user['role'])); ?>
        </div>
            <div class="info-item">
              <strong>Bergabung sejak:</strong> <?php echo date('d F Y', strtotime($user['created_at'])); ?>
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
                  <div class="stat-icon bg-primary"><i class="fa-solid fa-users"></i></div>
                  <div>
                    <h4><?php echo (int)$onlineUsers; ?></h4>
                    <small class="text-muted">Pengguna Aktif</small>
                  </div>
                </div>
              </div>
            </div>
            <div class="col-xl-3 col-md-6">
              <div class="stat-card">
                <div class="d-flex">
                  <div class="stat-icon bg-info"><i class="fa-solid fa-door-open"></i></div>
                  <div>
                    <h4><?php echo (int)$totalRooms; ?></h4>
                    <small class="text-muted">Total Ruangan</small>
                  </div>
                </div>
              </div>
            </div>
            <div class="col-xl-3 col-md-6">
              <div class="stat-card">
                <div class="d-flex">
                  <div class="stat-icon bg-warning"><i class="fa-solid fa-key"></i></div>
                  <div>
                    <h4><?php echo (int)$borrowedRooms; ?></h4>
                    <small class="text-muted">Sedang Dipinjam</small>
                  </div>
                </div>
              </div>
            </div>
            <div class="col-xl-3 col-md-6">
              <div class="stat-card">
                <div class="d-flex">
                  <div class="stat-icon bg-success"><i class="fa-solid fa-circle-check"></i></div>
                  <div>
                    <h4><?php echo (int)$availableRooms; ?></h4>
                    <small class="text-muted">Siap Dipinjam</small>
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
                    <div class="room-actions">
                      <button class="btn btn-outline-primary btn-sm" onclick="viewRoomDetails(<?php echo (int)$room['id']; ?>)">
                        <i class="fa-solid fa-eye me-2"></i> Detail
                      </button>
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


        <!-- PEMINJAMAN (admin) -->
        <section id="section-peminjaman" style="display:none" class="fade-in">
          <!-- Header yang Rapi -->
          <div class="row mb-4">
            <div class="col-12">
              <div class="d-flex align-items-center justify-content-between">
                <div>
                  <h4 class="mb-1 text-primary">
                    <i class="fa-solid fa-calendar-check me-2"></i> Pengajuan Peminjaman
                  </h4>
                  <small class="text-muted">Kelola semua pengajuan peminjaman ruangan</small>
              </div>
                <div class="d-flex align-items-center gap-3">
                  <span class="badge bg-warning"><?php echo $pendingCount; ?> Menunggu Persetujuan</span>
                  <!-- Countdown hanya di bagian peminjaman -->
                  <div class="countdown-mini">
                    <div class="countdown-display">
                      <div class="countdown-number"><?php echo $daysRemaining; ?></div>
                      <div class="countdown-label">Hari</div>
                    </div>
                    <small class="text-muted">Reset Bulanan</small>
                  </div>
                <button class="btn btn-outline-secondary" id="btnCetakLaporan">
                  <i class="fa-solid fa-print me-2"></i> Cetak Laporan
                </button>
                </div>
              </div>
            </div>
          </div>


          <!-- Filter Tabs -->
          <div class="row mb-3">
            <div class="col-12">
              <div class="booking-filter-tabs">
                <button class="filter-tab active" data-filter="all">
                  <i class="fa-solid fa-list me-2"></i> Semua (<?php echo count($allBookings); ?>)
                </button>
                <button class="filter-tab" data-filter="pending">
                  <i class="fa-solid fa-clock me-2"></i> Menunggu (<?php echo $pendingCount; ?>)
                </button>
                <button class="filter-tab" data-filter="approved">
                  <i class="fa-solid fa-check me-2"></i> Disetujui (<?php echo count(array_filter($allBookings, function($b) { return $b['status'] === 'approved'; })); ?>)
                </button>
                <button class="filter-tab" data-filter="rejected">
                  <i class="fa-solid fa-times me-2"></i> Ditolak (<?php echo count(array_filter($allBookings, function($b) { return $b['status'] === 'rejected'; })); ?>)
                </button>
              </div>
            </div>
          </div>
          <div class="row mb-3">
            <div class="col-md-4 ms-auto">
              <select id="filterRoom" class="form-select form-select-sm">
                <option value="">Semua Ruangan</option>
              </select>
            </div>
          </div>


          <!-- Tabel Peminjaman -->
          <div class="data-table">
            <div class="table-responsive">
              <table class="table booking-table">
                <thead>
                  <tr>
                    <th>ID</th>
                    <th>Pengguna</th>
                    <th>NIK</th>
                    <th>Ruangan</th>
                    <th>Tanggal</th>
                    <th>Waktu</th>  
                    <th>Kapasitas</th>
                    <th>Status</th>
                    <th>Tanggal Ajuan</th>
                    <th>Aksi</th>
                  </tr>
                </thead>
                <tbody>
                  <?php if (!empty($allBookings)): ?>
                    <?php foreach ($allBookings as $b): ?>
                      <tr class="booking-row" data-status="<?php echo $b['status']; ?>">
                        <td>
                          <div class="booking-id">
                            <span class="id-number">#<?php echo (int)$b['id']; ?></span>
                          </div>
                        </td>
                        <td>
                          <div class="d-flex align-items-center">
                            </div>
                            <div>
                              <strong><?php echo htmlspecialchars($b['username'] ?? ''); ?></strong>
                            </div>
                          </div>
                        </td>
                        <td>
                          <span class="nik-badge"><?php echo htmlspecialchars($b['nik'] ?? ''); ?></span>
                        </td>
                        <td>
                          <div class="room-info">
                            <strong><?php echo htmlspecialchars($b['room_name'] ?? ''); ?></strong>
                          </div>
                        </td>
                        <td>
                          <div class="date-info">
                            <strong><?php 
                              $monthNames = [
                                'Jan' => 'Jan', 'Feb' => 'Feb', 'Mar' => 'Mar', 'Apr' => 'Apr',
                                'May' => 'Mei', 'Jun' => 'Jun', 'Jul' => 'Jul', 'Aug' => 'Agu',
                                'Sep' => 'Sep', 'Oct' => 'Okt', 'Nov' => 'Nov', 'Dec' => 'Des'
                              ];
                              $dateFormatted = date('d M Y', strtotime($b['date']));
                              $monthEnglish = date('M', strtotime($b['date']));
                              $dateFormatted = str_replace($monthEnglish, $monthNames[$monthEnglish] ?? $monthEnglish, $dateFormatted);
                              echo $dateFormatted;
                            ?></strong>
                            <br><small class="text-muted"><?php 
                              $dayNames = [
                                'Monday' => 'Senin',
                                'Tuesday' => 'Selasa', 
                                'Wednesday' => 'Rabu',
                                'Thursday' => 'Kamis',
                                'Friday' => 'Jumat',
                                'Saturday' => 'Sabtu',
                                'Sunday' => 'Minggu'
                              ];
                              $dayEnglish = date('l', strtotime($b['date']));
                              echo $dayNames[$dayEnglish] ?? $dayEnglish;
                            ?></small>
                          </div>
                        </td>
                        <td>
                          <div class="time-info">
                            <strong><?php echo date('H:i', strtotime($b['start_time'])); ?> - <?php echo date('H:i', strtotime($b['end_time'])); ?></strong>
                            <br><small class="text-muted"><?php echo (int)($b['duration_hours'] ?? 0); ?> jam</small>
                          </div>
                        </td>
                        <td>
                          <span class="capacity-badge"><?php echo (int)($b['capacity'] ?? 0); ?> orang</span>
                        </td>
                        <td>
                          <?php 
                          $status = $b['status'] ?? 'pending';
                          if ($status === 'approved'): ?>
                            <span class="status-badge approved">
                              <i class="fa-solid fa-check me-2"></i>Disetujui
                            </span>
                          <?php elseif ($status === 'completed'): ?>
                            <span class="status-badge completed">
                              <i class="fa-solid fa-check-circle me-2"></i>Selesai
                            </span>
                          <?php elseif ($status === 'rejected'): ?>
                            <span class="status-badge rejected">
                              <i class="fa-solid fa-times me-2"></i>Ditolak
                            </span>
                          <?php else: ?>
                            <span class="status-badge pending">
                              <i class="fa-solid fa-clock me-2"></i>Menunggu
                            </span>
                          <?php endif; ?>
                        </td>
                        <td>
                          <div class="submission-info">
                            <small><?php 
                              $monthNames = [
                                'Jan' => 'Jan', 'Feb' => 'Feb', 'Mar' => 'Mar', 'Apr' => 'Apr',
                                'May' => 'Mei', 'Jun' => 'Jun', 'Jul' => 'Jul', 'Aug' => 'Agu',
                                'Sep' => 'Sep', 'Oct' => 'Okt', 'Nov' => 'Nov', 'Dec' => 'Des'
                              ];
                              $dateFormatted = date('d M Y', strtotime($b['created_at']));
                              $monthEnglish = date('M', strtotime($b['created_at']));
                              $dateFormatted = str_replace($monthEnglish, $monthNames[$monthEnglish] ?? $monthEnglish, $dateFormatted);
                              echo $dateFormatted;
                            ?></small>
                            <br><small class="text-muted"><?php echo date('H:i', strtotime($b['created_at'])); ?></small>
                          </div>
                        </td>
                        <td>
                          <?php if ($status === 'pending'): ?>
                            <div class="action-buttons">
                          <button class="btn btn-success btn-sm" onclick="handleBookingAction(<?php echo (int)$b['id']; ?>, 'approve')" title="Setujui">
                                <i class="fa-solid fa-check"></i>
                          </button>
                          <button class="btn btn-danger btn-sm" onclick="handleBookingAction(<?php echo (int)$b['id']; ?>, 'reject')" title="Tolak">
                                <i class="fa-solid fa-xmark"></i>
                          </button>
                            </div>
                          <?php elseif ($status === 'approved'): ?>
                            <div class="action-buttons">
                          <button class="btn btn-primary btn-sm" onclick="handleBookingAction(<?php echo (int)$b['id']; ?>, 'complete')" title="Tandai Selesai">
                                <i class="fa-solid fa-check-circle"></i>
                          </button>
                            </div>
                          <?php elseif ($status === 'completed'): ?>
                            <div class="action-completed">
                              <small class="text-muted">
                                <i class="fa-solid fa-check-circle me-1"></i>Selesai
                              </small>
                            </div>
                          <?php else: ?>
                            <div class="action-completed">
                              <small class="text-muted">
                                <i class="fa-solid fa-times me-1"></i>Ditolak
                              </small>
                            </div>
                          <?php endif; ?>
                        </td>
                      </tr>
                    <?php endforeach; ?>
                  <?php else: ?>
                    <tr><td colspan="10" class="text-center py-5">
                      <div class="empty-state">
                        <i class="fa-solid fa-calendar-check fa-3x text-muted mb-3"></i>
                        <h5 class="text-muted">Belum ada pengajuan peminjaman</h5>
                        <p class="text-muted">Pengajuan peminjaman akan muncul di sini</p>
                      </div>
                    </td></tr>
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
                         data-join-date="<?php echo date('d M Y', strtotime($userData['created_at'])); ?>">
                      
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
                          <span>Bergabung: <?php echo date('d M Y', strtotime($userData['created_at'])); ?></span>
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
      document.querySelectorAll('#section-dashboard .stat-card[data-room-id]')
        .forEach(card => card.addEventListener('click', () => openRoomDetail(card)));
      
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
    
    // Handle Booking Action (Approve/Reject) with custom modal
    function handleBookingAction(bookingId, action) {
      const modal = document.getElementById('bookingActionModal');
      const titleEl = document.getElementById('bookingActionTitle');
      const subtitleEl = document.getElementById('bookingActionSubtitle');
      const iconEl = document.getElementById('bookingActionIcon');
      const confirmBtn = document.getElementById('confirmBookingAction');
      const cancelBtn = document.getElementById('cancelBookingAction');

      if (!modal || !titleEl || !subtitleEl || !iconEl || !confirmBtn || !cancelBtn) return;

      // Setup content based on action
      if (action === 'approve') {
        iconEl.className = 'fa-solid fa-check';
        modal.querySelector('.modal-icon').style.backgroundColor = '#019B39';
        titleEl.textContent = 'Setujui Peminjaman?';
        subtitleEl.textContent = 'Tindakan ini akan menyetujui pengajuan peminjaman.';
        confirmBtn.className = 'btn btn-success';
        confirmBtn.innerHTML = '<i class="fa-solid fa-check me-2"></i> Setujui';
      } else {
        iconEl.className = 'fa-solid fa-xmark';
        modal.querySelector('.modal-icon').style.backgroundColor = '#FF1919';
        titleEl.textContent = 'Tolak Peminjaman?';
        subtitleEl.textContent = 'Tindakan ini akan menolak pengajuan peminjaman.';
        confirmBtn.className = 'btn btn-danger';
        confirmBtn.innerHTML = '<i class="fa-solid fa-xmark me-2"></i> Tolak';
      }

      // Open modal
      modal.classList.add('show');

      // Ensure previous listeners cleared
      const newConfirm = function() {
        // Show loading state on table action buttons
        const buttons = document.querySelectorAll(`button[onclick*="${bookingId}"]`);
        buttons.forEach(btn => { btn.disabled = true; btn.innerHTML = '<i class="fa-solid fa-spinner fa-spin"></i>'; });

        const formData = new FormData();
        formData.append('booking_action', action);
        formData.append('booking_id', bookingId);

        fetch('dashboard_admin.php', {
          method: 'POST',
          body: formData,
          headers: { 'X-Requested-With': 'XMLHttpRequest' }
        })
        .then(r => r.json())
        .then(data => {
          if (data.success) {
            showToast('success', 'Berhasil!', data.message);
            setTimeout(() => window.location.reload(), 1200);
          } else {
            showToast('error', 'Error!', data.message);
            buttons.forEach(btn => {
              btn.disabled = false;
              btn.innerHTML = action === 'approve' ? '<i class="fa-solid fa-check"></i>' : '<i class="fa-solid fa-xmark"></i>';
            });
          }
        })
        .catch(err => {
          console.error(err);
          showToast('error', 'Error!', 'Terjadi kesalahan saat memproses');
          buttons.forEach(btn => {
            btn.disabled = false;
            btn.innerHTML = action === 'approve' ? '<i class="fa-solid fa-check"></i>' : '<i class="fa-solid fa-xmark"></i>';
          });
        })
        .finally(() => {
          modal.classList.remove('show');
          confirmBtn.removeEventListener('click', newConfirm);
        });
      };

      confirmBtn.addEventListener('click', newConfirm);
      cancelBtn.onclick = () => { modal.classList.remove('show'); confirmBtn.removeEventListener('click', newConfirm); };
      modal.addEventListener('click', function(e){ if (e.target === modal) { modal.classList.remove('show'); confirmBtn.removeEventListener('click', newConfirm); } });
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
          <i class="fa-solid fa-right-from-bracket me-2"></i> Ya, Keluar
        </button>
      </div>
    </div>
  </div>
  
  <!-- Toast Container -->
  <div class="toast-container" id="toastContainer"></div>

  <!-- Booking Action Modal (Approve/Reject) -->
  <div class="modal" id="bookingActionModal">
    <div class="modal-content">
      <button class="modal-close" id="closeBookingAction" onclick="document.getElementById('bookingActionModal').classList.remove('show')">
        <i class="fa-solid fa-xmark"></i>
      </button>
      <div class="modal-header">
        <div class="modal-icon" style="background:#019B39;">
          <i id="bookingActionIcon" class="fa-solid fa-check"></i>
        </div>
        <h3 class="modal-title" id="bookingActionTitle">Setujui Peminjaman?</h3>
        <p class="modal-subtitle" id="bookingActionSubtitle">Tindakan ini akan menyetujui pengajuan peminjaman.</p>
      </div>
      <hr class="modal-divider">
      <p class="modal-description">Pastikan jadwal tidak bertabrakan sebelum melanjutkan.</p>
      <div class="modal-actions">
        <button class="btn btn-light" id="cancelBookingAction"><i class="fa-solid fa-times me-2"></i> Batal</button>
        <button class="btn btn-success" id="confirmBookingAction"><i class="fa-solid fa-check me-2"></i> Setujui</button>
      </div>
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
      
      // Countdown Timer
      function updateCountdown() {
        const now = new Date();
        const lastDayOfMonth = new Date(now.getFullYear(), now.getMonth() + 1, 0).getDate();
        const currentDay = now.getDate();
        const daysRemaining = lastDayOfMonth - currentDay;
        
        // Update countdown di bagian peminjaman saja
        const countdownNumbers = document.querySelectorAll('#section-peminjaman .countdown-number');
        countdownNumbers.forEach(element => {
          element.textContent = daysRemaining;
        });
        
        // Update countdown every hour
        setTimeout(updateCountdown, 3600000);
      }
      
      // Start countdown timer
      updateCountdown();
      
      // Booking Filter Tabs + Filter Ruangan
      const filterTabs = document.querySelectorAll('.filter-tab');
      const bookingRows = Array.from(document.querySelectorAll('.booking-row'));
      const roomFilter = document.getElementById('filterRoom');

      let currentStatusFilter = 'all';
      let currentRoomFilter = '';

      // Isi dropdown ruangan berdasarkan data yang ada di tabel
      if (roomFilter && bookingRows.length > 0) {
        const roomSet = new Set();
        bookingRows.forEach(row => {
          const roomCell = row.querySelector('td:nth-child(4)');
          if (roomCell) {
            const name = (roomCell.innerText || '').trim();
            if (name) roomSet.add(name);
          }
        });

        const rooms = Array.from(roomSet).sort((a, b) => a.localeCompare(b));
        rooms.forEach(name => {
          const opt = document.createElement('option');
          opt.value = name;
          opt.textContent = name;
          roomFilter.appendChild(opt);
        });
      }

      function applyBookingFilters() {
        bookingRows.forEach(row => {
          const status = row.getAttribute('data-status');
          const roomCell = row.querySelector('td:nth-child(4)');
          const roomName = roomCell ? (roomCell.innerText || '').trim() : '';

          const matchStatus = (currentStatusFilter === 'all' || status === currentStatusFilter);
          const matchRoom = (!currentRoomFilter || roomName === currentRoomFilter);

          row.style.display = (matchStatus && matchRoom) ? '' : 'none';
        });
      }

      filterTabs.forEach(tab => {
        tab.addEventListener('click', function() {
          // Remove active class from all tabs
          filterTabs.forEach(t => t.classList.remove('active'));
          // Add active class to clicked tab
          this.classList.add('active');

          currentStatusFilter = this.getAttribute('data-filter') || 'all';
          applyBookingFilters();
        });
      });

      if (roomFilter) {
        roomFilter.addEventListener('change', function() {
          currentRoomFilter = this.value || '';
          applyBookingFilters();
        });
      }

      // Utility loader untuk CDN berantai
      function loadScriptSequential(urls) {
        return new Promise((resolve, reject) => {
          const tryNext = (index) => {
            if (index >= urls.length) { reject(new Error('Semua CDN gagal dimuat')); return; }
            const url = urls[index];
            const s = document.createElement('script');
            s.src = url;
            s.async = true;
            s.onload = () => resolve(true);
            s.onerror = () => { s.remove(); tryNext(index + 1); };
            document.head.appendChild(s);
          };
          tryNext(0);
        });
      }

      async function ensurePdfLibs() {
        const needJsPDF = !(window.jspdf && window.jspdf.jsPDF);
        const needAutoTable = !(window.jspdf && window.jspdf.jsPDF && window.jspdf.jsPDF.API && window.jspdf.jsPDF.API.autoTable);
        try {
          if (needJsPDF) {
            await loadScriptSequential([
              'https://cdn.jsdelivr.net/npm/jspdf@2.5.1/dist/jspdf.umd.min.js',
              'https://unpkg.com/jspdf@2.5.1/dist/jspdf.umd.min.js',
              'https://cdnjs.cloudflare.com/ajax/libs/jspdf/2.5.1/jspdf.umd.min.js'
            ]);
          }
          if (needAutoTable) {
            await loadScriptSequential([
              'https://cdn.jsdelivr.net/npm/jspdf-autotable@3.8.4/dist/jspdf.plugin.autotable.min.js',
              'https://unpkg.com/jspdf-autotable@3.8.4/dist/jspdf.plugin.autotable.min.js',
              'https://cdnjs.cloudflare.com/ajax/libs/jspdf-autotable/3.8.4/jspdf.plugin.autotable.min.js'
            ]);
          }
          return true;
        } catch (e) {
          return false;
        }
      }

      // Cetak Laporan Peminjaman (PDF)
      function formatDateTime(dt) {
        const d = new Date(dt);
        const pad = (n) => (n < 10 ? '0' + n : n);
        return `${pad(d.getDate())}-${pad(d.getMonth() + 1)}-${d.getFullYear()} ${pad(d.getHours())}:${pad(d.getMinutes())}`;
      }

      function getCellText(el) {
        if (!el) return '';
        return (el.innerText || '').replace(/\s+/g, ' ').trim();
      }

      // Helper: muat logo sebagai dataURL untuk dipakai di PDF
      async function loadLogoData() {
        try {
          // Path logo perusahaan (disimpan di folder Logo_Perusahaan)
          const LOGO_SRC = '../Logo_Perusahaan/Logo_Telkomakses.png';

          return await new Promise((resolve) => {
            const img = new Image();
            img.crossOrigin = 'anonymous';
            img.onload = () => {
              const canvas = document.createElement('canvas');
              canvas.width = img.naturalWidth || img.width;
              canvas.height = img.naturalHeight || img.height;
              const ctx = canvas.getContext('2d');
              ctx.drawImage(img, 0, 0);
              const dataUrl = canvas.toDataURL('image/png');
              resolve({
                dataUrl,
                width: canvas.width,
                height: canvas.height
              });
            };
            img.onerror = () => resolve(null);
            img.src = LOGO_SRC;
          });
        } catch (e) {
          return null;
        }
      }

      // (Tidak ada fallback ke print agar selalu diarahkan ke download PDF)

      async function generateBookingReportPDF() {
        const ready = await ensurePdfLibs();
        if (!ready || !window.jspdf || !window.jspdf.jsPDF) {
          alert('Gagal memuat library PDF dari semua CDN. Coba lagi atau periksa blokir jaringan.');
          return;
        }

        // Coba muat logo (jika gagal, laporan tetap bisa dicetak tanpa logo)
        const logo = await loadLogoData();

        const { jsPDF } = window.jspdf;
        // Ubah menjadi orientasi portrait agar tampilan lebih rapi
        const doc = new jsPDF({ orientation: 'portrait', unit: 'pt', format: 'a4' });

        const pageWidth = doc.internal.pageSize.getWidth();
        const pageHeight = doc.internal.pageSize.getHeight();
        const nowText = formatDateTime(new Date());

        // Logo perusahaan di kiri atas (jika berhasil dimuat)
        if (logo && logo.dataUrl) {
          const desiredHeight = 70; // tinggi logo pada PDF (diperbesar)
          const scale = desiredHeight / logo.height;
          const logoWidth = logo.width * scale;
          const logoX = 50; // margin kiri 50pt
          const logoY = 20; // lebih dekat ke tepi atas
          try {
            doc.addImage(logo.dataUrl, 'PNG', logoX, logoY, logoWidth, desiredHeight);
          } catch (e) {
            // Abaikan kesalahan logo, jangan ganggu proses cetak
          }
        }

        // Kop surat PT Telkom Akses Cibitung (rata kanan)
        doc.setFontSize(12);
        doc.setFont(undefined, 'bold');
        doc.text('PT Telkom Akses Cibitung', pageWidth - 50, 50, { align: 'right' });
        doc.setFontSize(9);
        doc.setFont(undefined, 'normal');
        doc.text('Unit / Cabang Cibitung', pageWidth - 50, 65, { align: 'right' });
        // Garis pemisah kop dengan judul laporan
        doc.setLineWidth(0.5);
        doc.line(50, 75, pageWidth - 50, 75);

        // Judul laporan di tengah
        doc.setFontSize(14);
        doc.setFont(undefined, 'bold');
        doc.text('Laporan Riwayat Peminjaman Ruangan', pageWidth / 2, 100, { align: 'center' });
        doc.setFontSize(10);
        doc.setFont(undefined, 'normal');
        doc.text(`Tanggal: ${nowText}`, pageWidth / 2, 118, { align: 'center' });

        const table = document.querySelector('#section-peminjaman table.booking-table');
        if (!table) {
          alert('Tabel peminjaman tidak ditemukan.');
          return;
        }

        const headers = ['ID','Pengguna','NIK','Ruangan','Tanggal','Waktu','Kapasitas','Status','Tanggal Ajuan'];

        const rows = Array.from(table.querySelectorAll('tbody tr'))
          .filter(r => r.style.display !== 'none')
          .map(r => {
            const cells = r.querySelectorAll('td');
            const id = getCellText(cells[0]).replace(/^#/, '');
            const pengguna = getCellText(cells[1]);
            const nik = getCellText(cells[2]);
            const ruangan = getCellText(cells[3]);
            const tanggal = getCellText(cells[4]);
            const waktu = getCellText(cells[5]);
            const kapasitas = getCellText(cells[6]);
            const status = getCellText(cells[7]);
            const tglAjuan = getCellText(cells[8]);
            return [id, pengguna, nik, ruangan, tanggal, waktu, kapasitas, status, tglAjuan];
          });

        if (rows.length === 0) {
          alert('Tidak ada data untuk dicetak pada filter saat ini.');
          return;
        }

        doc.autoTable({
          head: [headers],
          body: rows,
          startY: 140,
          margin: { left: 40, right: 40 },
          styles: {
            fontSize: 9,
            cellPadding: 4,
            lineWidth: 0.3,
            lineColor: [0, 0, 0]
          },
          headStyles: {
            fillColor: [255, 115, 29],
            textColor: 255,
            lineWidth: 0.4,
            lineColor: [0, 0, 0]
          },
          theme: 'grid',
        });

        doc.setFontSize(10);
        // Posisi tanda tangan disesuaikan dengan akhir tabel (lastAutoTable.finalY)
        const signCenterX = pageWidth - 120; // sedikit masuk dari kanan
        const tableEndY = (doc.lastAutoTable && doc.lastAutoTable.finalY) ? doc.lastAutoTable.finalY : 140;
        const baseY = Math.min(tableEndY + 80, pageHeight - 120);

        // Ambil hanya tanggal (tanpa jam) dari nowText (format: dd-mm-yyyy hh:mm)
        const printDate = (nowText || '').split(' ')[0] || '';
        const line1 = printDate ? `Bekasi, ${printDate}, Admin` : 'Bekasi, Admin';

        // Baris pertama: Bekasi, <tanggal>, Admin (satu baris sejajar)
        doc.text(line1, signCenterX, baseY, { align: 'center' });
        // Baris kedua: garis tanda tangan
        doc.text('(___________________)', signCenterX, baseY + 40, { align: 'center' });

        doc.save(`Laporan_Peminjaman_${nowText.replace(/[:\s]/g, '-')}.pdf`);
      }

      const btnCetak = document.getElementById('btnCetakLaporan');
      if (btnCetak) {
        btnCetak.addEventListener('click', function() {
          // Indikator kecil selama loading CDN
          const original = btnCetak.innerHTML;
          btnCetak.innerHTML = '<i class="fa-solid fa-spinner fa-spin me-2"></i> Menyiapkan...';
          btnCetak.disabled = true;
          generateBookingReportPDF().finally(() => {
            btnCetak.innerHTML = original;
            btnCetak.disabled = false;
          });
        });
      }
  </script>
</body>
</html>