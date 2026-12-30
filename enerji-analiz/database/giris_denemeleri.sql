-- ============================================================
-- giris_denemeleri.sql
-- FAZ 6 - Giriş denemesi sınırlama (rate limiting) için tablo
-- phpMyAdmin > buski_terfi > SQL sekmesinde çalıştırın.
-- ============================================================

CREATE TABLE IF NOT EXISTS giris_denemeleri (
    id                INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    ip_adresi         VARCHAR(45) NOT NULL,
    denenen_kullanici VARCHAR(50) DEFAULT NULL,
    basarili          TINYINT(1) NOT NULL DEFAULT 0,
    created_at        DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    INDEX idx_ip_created (ip_adresi, created_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_turkish_ci;
