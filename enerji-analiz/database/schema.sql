-- ============================================================
-- Enerji Tüketim Analiz Sistemi - Veritabanı Şeması
-- Veritabanı: buski_terfi
-- Faz 0 - Temel 4 tablo
-- ============================================================

CREATE DATABASE IF NOT EXISTS buski_terfi
  CHARACTER SET utf8mb4
  COLLATE utf8mb4_turkish_ci;

USE buski_terfi;

-- ------------------------------------------------------------
-- 1. stations: Terfi merkezlerinin temel bilgileri
-- ------------------------------------------------------------
CREATE TABLE IF NOT EXISTS stations (
    id              INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    name            VARCHAR(150) NOT NULL,
    region          VARCHAR(100) DEFAULT NULL,
    sorumlu_email   VARCHAR(255) DEFAULT NULL,
    pump_count      INT UNSIGNED DEFAULT 0,
    installed_power_kw DECIMAL(10,2) DEFAULT NULL,
    is_active       TINYINT(1) NOT NULL DEFAULT 1,
    created_at      DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at      DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_turkish_ci;

-- ------------------------------------------------------------
-- 2. meters: Her istasyona bağlı sayaçlar (elektrik / su)
-- ------------------------------------------------------------
CREATE TABLE IF NOT EXISTS meters (
    id              INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    station_id      INT UNSIGNED NOT NULL,
    meter_type      ENUM('electricity', 'water') NOT NULL,
    meter_code      VARCHAR(50) DEFAULT NULL,
    unit            VARCHAR(10) NOT NULL,
    is_active       TINYINT(1) NOT NULL DEFAULT 1,
    created_at      DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    CONSTRAINT fk_meters_station
        FOREIGN KEY (station_id) REFERENCES stations(id)
        ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_turkish_ci;

-- ------------------------------------------------------------
-- 3. readings: Gün bazlı sayaç okuma değerleri (ana veri tablosu)
-- ------------------------------------------------------------
CREATE TABLE IF NOT EXISTS readings (
    id              INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    meter_id        INT UNSIGNED NOT NULL,
    reading_date    DATE NOT NULL,
    value           DECIMAL(12,3) NOT NULL,
    entered_by      VARCHAR(100) DEFAULT NULL,
    is_anomaly      TINYINT(1) NOT NULL DEFAULT 0,
    notes           VARCHAR(255) DEFAULT NULL,
    created_at      DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    CONSTRAINT fk_readings_meter
        FOREIGN KEY (meter_id) REFERENCES meters(id)
        ON DELETE CASCADE,
    UNIQUE KEY uniq_meter_date (meter_id, reading_date)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_turkish_ci;

-- ------------------------------------------------------------
-- 4. efficiency_targets: İstasyon bazlı hedef verimlilik (kWh/m3)
-- ------------------------------------------------------------
CREATE TABLE IF NOT EXISTS efficiency_targets (
    id              INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    station_id      INT UNSIGNED NOT NULL,
    target_kwh_per_m3 DECIMAL(8,4) NOT NULL,
    valid_from      DATE NOT NULL,
    valid_to        DATE DEFAULT NULL,
    created_at      DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    CONSTRAINT fk_targets_station
        FOREIGN KEY (station_id) REFERENCES stations(id)
        ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_turkish_ci;

-- ------------------------------------------------------------
-- Test verisi
-- ------------------------------------------------------------
INSERT INTO stations (name, region, pump_count, installed_power_kw) VALUES
('Terfi Merkezi 1', 'Osmangazi', 3, 45.50),
('Terfi Merkezi 2', 'Nilüfer', 2, 30.00),
('Terfi Merkezi 3', 'Yıldırım', 4, 60.00);

INSERT INTO meters (station_id, meter_type, meter_code, unit) VALUES
(1, 'electricity', 'ELK-001', 'kWh'),
(1, 'water', 'SU-001', 'm3'),
(2, 'electricity', 'ELK-002', 'kWh'),
(2, 'water', 'SU-002', 'm3'),
(3, 'electricity', 'ELK-003', 'kWh'),
(3, 'water', 'SU-003', 'm3');

INSERT INTO efficiency_targets (station_id, target_kwh_per_m3, valid_from) VALUES
(1, 0.3500, '2026-01-01'),
(2, 0.4000, '2026-01-01'),
(3, 0.3200, '2026-01-01');