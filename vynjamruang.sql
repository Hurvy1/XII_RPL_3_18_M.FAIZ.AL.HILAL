-- phpMyAdmin SQL Dump
-- version 5.2.0
-- https://www.phpmyadmin.net/
--
-- Host: localhost
-- Generation Time: Dec 11, 2025 at 04:32 AM
-- Server version: 8.0.30
-- PHP Version: 8.1.10

SET SQL_MODE = "NO_AUTO_VALUE_ON_ZERO";
START TRANSACTION;
SET time_zone = "+00:00";


/*!40101 SET @OLD_CHARACTER_SET_CLIENT=@@CHARACTER_SET_CLIENT */;
/*!40101 SET @OLD_CHARACTER_SET_RESULTS=@@CHARACTER_SET_RESULTS */;
/*!40101 SET @OLD_COLLATION_CONNECTION=@@COLLATION_CONNECTION */;
/*!40101 SET NAMES utf8mb4 */;

--
-- Database: `vynjamruang`
--

-- --------------------------------------------------------

--
-- Table structure for table `bookings`
--

CREATE TABLE `bookings` (
  `id` int NOT NULL,
  `user_id` int NOT NULL,
  `room_id` int NOT NULL,
  `date` date NOT NULL,
  `start_time` time NOT NULL,
  `end_time` time NOT NULL,
  `capacity` int NOT NULL DEFAULT '1',
  `status` enum('pending','approved','rejected','ongoing','completed','cancelled') DEFAULT 'pending',
  `created_at` timestamp NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at` timestamp NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;

--
-- Dumping data for table `bookings`
--

INSERT INTO `bookings` (`id`, `user_id`, `room_id`, `date`, `start_time`, `end_time`, `capacity`, `status`, `created_at`, `updated_at`) VALUES
(9, 2, 21, '2025-10-06', '10:42:00', '12:44:00', 17, 'completed', '2025-10-06 03:43:39', '2025-10-31 08:30:25'),
(10, 2, 22, '2025-10-07', '08:55:00', '11:55:00', 199, 'rejected', '2025-10-06 03:49:24', '2025-10-06 03:50:05'),
(11, 2, 22, '2025-10-07', '14:47:00', '16:47:00', 17, 'completed', '2025-10-06 07:49:25', '2025-10-31 08:30:25'),
(12, 2, 21, '2025-10-20', '08:58:00', '09:59:00', 12, 'completed', '2025-10-19 12:58:25', '2025-10-31 08:30:25'),
(13, 6, 21, '2025-10-31', '08:29:00', '10:29:00', 15, 'completed', '2025-10-31 01:30:01', '2025-10-31 08:30:25'),
(14, 2, 22, '2025-10-31', '15:29:00', '17:29:00', 1, 'completed', '2025-10-31 08:30:12', '2025-11-07 10:28:13'),
(15, 6, 21, '2025-11-10', '08:17:00', '10:17:00', 12, 'rejected', '2025-11-07 14:16:51', '2025-11-07 14:20:06'),
(16, 2, 22, '2025-11-11', '10:18:00', '11:19:00', 134, 'completed', '2025-11-07 14:17:27', '2025-11-29 01:42:01'),
(17, 6, 27, '2025-11-12', '10:20:00', '12:20:00', 12, 'pending', '2025-11-07 14:19:31', '2025-11-07 14:19:31'),
(18, 6, 21, '2025-12-01', '09:00:00', '11:00:00', 15, 'completed', '2025-11-29 07:56:12', '2025-12-03 01:05:37'),
(19, 6, 21, '2025-12-04', '09:18:00', '10:20:00', 5, 'completed', '2025-12-03 01:18:21', '2025-12-05 03:15:54'),
(20, 6, 22, '2025-12-03', '08:23:00', '10:18:00', 23, 'rejected', '2025-12-03 01:19:01', '2025-12-05 03:15:40'),
(21, 6, 27, '2025-12-03', '12:19:00', '13:19:00', 20, 'completed', '2025-12-03 01:19:47', '2025-12-05 01:17:10');

-- --------------------------------------------------------

--
-- Table structure for table `rooms`
--

CREATE TABLE `rooms` (
  `id` int NOT NULL,
  `name` varchar(255) NOT NULL,
  `capacity` int NOT NULL DEFAULT '0',
  `description` text,
  `image_url` varchar(255) DEFAULT NULL,
  `status` enum('available','unavailable','maintenance') DEFAULT 'available',
  `created_at` timestamp NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at` timestamp NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;

--
-- Dumping data for table `rooms`
--

INSERT INTO `rooms` (`id`, `name`, `capacity`, `description`, `image_url`, `status`, `created_at`, `updated_at`) VALUES
(21, 'RUANG MEETING', 17, 'Ruang Rapat ini enak, adem, di lantai ter atas, dan ada colokan untuk charge laptop kalian', 'gambar/room-1762511336-e3ac8e.jpg', 'available', '2025-09-29 02:24:26', '2025-11-07 10:28:56'),
(22, 'RUANG RAPAT', 200, 'Ruang Meeting ini enak, adem, di lantai ter atas, dan ada colokan untuk charge laptop kalian', 'gambar/room-1762511318-cec476.jpg', 'available', '2025-09-29 02:25:46', '2025-11-07 10:28:38'),
(27, 'RUANGAN PELATIHAN', 23, 'Ruangan Pelatihan ini tersedia untuk melatih para calon karyawan baru', 'gambar/room-1761873864-475fc5.jpg', 'available', '2025-10-31 01:24:24', '2025-10-31 01:24:24'),
(28, 'RUANG AULA', 1000, 'Ruang Aula, lega, dan adem', 'gambar/room-1761899603-96b397.jpg', 'available', '2025-10-31 08:33:23', '2025-10-31 08:33:23');

-- --------------------------------------------------------

--
-- Table structure for table `users`
--

CREATE TABLE `users` (
  `id` int NOT NULL,
  `username` varchar(50) NOT NULL,
  `nik` varchar(20) NOT NULL,
  `password` varchar(255) NOT NULL,
  `role` enum('admin','user') DEFAULT 'user',
  `created_at` timestamp NULL DEFAULT CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;

--
-- Dumping data for table `users`
--

INSERT INTO `users` (`id`, `username`, `nik`, `password`, `role`, `created_at`) VALUES
(1, 'Hurvy', '089512', '$2y$10$Bo3KVR9aFU2ZGmWMAKo6e.SfwHggCkiL0uSXyxhBnPNPagLd1mnXq', 'admin', '2025-08-11 04:47:23'),
(2, 'Hurvy2', '089513', '$2y$10$CHUhC9RPyYweOanzCsq8POdKHUBFPvLYHBzpoP853pHyZxTG6jVva', 'user', '2025-08-11 04:48:53'),
(3, 'Faiz', '089607', '$2y$10$arszOlA1MdaJziaRmW1nzu3jAFESiFcJoB1QJVbwmoFvD6XtARAnW', 'user', '2025-09-22 06:10:05'),
(4, 'A1', '098765', '$2y$10$Q9OuEoqqCYaZvnSLGFU1auznSehlgDeydwL9Ski7X/aaLB1tFqXti', 'user', '2025-09-22 07:45:05'),
(5, 'A2', '121212', '$2y$10$QJRG8Nt4tAY7zaIq27Cebuh826ZX.nSzDSGgUic6mPV1Z9LZwT6T.', 'user', '2025-09-29 03:48:12'),
(6, 'User', '13579', '$2y$10$FfSV4tZe2podLkeM4UXKTeELDpYPA68BAHhoqic8EVNZFC.6gKmSm', 'user', '2025-10-31 01:25:24'),
(7, 'Admin', '124680', '$2y$10$9ObpzhDdWcMyPk.eGGUgpu7vhpE2Tbs7Ab3eet7nbWoXQ2TdI.Dji', 'admin', '2025-10-31 01:26:21');

--
-- Indexes for dumped tables
--

--
-- Indexes for table `bookings`
--
ALTER TABLE `bookings`
  ADD PRIMARY KEY (`id`),
  ADD KEY `user_id` (`user_id`),
  ADD KEY `room_id` (`room_id`);

--
-- Indexes for table `rooms`
--
ALTER TABLE `rooms`
  ADD PRIMARY KEY (`id`);

--
-- Indexes for table `users`
--
ALTER TABLE `users`
  ADD PRIMARY KEY (`id`),
  ADD UNIQUE KEY `nik` (`nik`);

--
-- AUTO_INCREMENT for dumped tables
--

--
-- AUTO_INCREMENT for table `bookings`
--
ALTER TABLE `bookings`
  MODIFY `id` int NOT NULL AUTO_INCREMENT, AUTO_INCREMENT=22;

--
-- AUTO_INCREMENT for table `rooms`
--
ALTER TABLE `rooms`
  MODIFY `id` int NOT NULL AUTO_INCREMENT, AUTO_INCREMENT=29;

--
-- AUTO_INCREMENT for table `users`
--
ALTER TABLE `users`
  MODIFY `id` int NOT NULL AUTO_INCREMENT, AUTO_INCREMENT=8;

--
-- Constraints for dumped tables
--

--
-- Constraints for table `bookings`
--
ALTER TABLE `bookings`
  ADD CONSTRAINT `bookings_ibfk_1` FOREIGN KEY (`user_id`) REFERENCES `users` (`id`) ON DELETE CASCADE,
  ADD CONSTRAINT `bookings_ibfk_2` FOREIGN KEY (`room_id`) REFERENCES `rooms` (`id`) ON DELETE CASCADE;
COMMIT;

/*!40101 SET CHARACTER_SET_CLIENT=@OLD_CHARACTER_SET_CLIENT */;
/*!40101 SET CHARACTER_SET_RESULTS=@OLD_CHARACTER_SET_RESULTS */;
/*!40101 SET COLLATION_CONNECTION=@OLD_COLLATION_CONNECTION */;
