-- =====================================================
-- schema_users.sql
-- FAZ 2 - Kullanıcı girişi ve rol ayrımı için tablo
-- =====================================================

CREATE TABLE IF NOT EXISTS users (
    id              INT AUTO_INCREMENT PRIMARY KEY,
    username        VARCHAR(50) NOT NULL UNIQUE,
    password_hash   VARCHAR(255) NOT NULL,
    invitation_token      VARCHAR(64) DEFAULT NULL UNIQUE,
    invitation_expires_at DATETIME DEFAULT NULL,
    full_name       VARCHAR(100) NOT NULL,
    email           VARCHAR(150) DEFAULT NULL,
    role            ENUM('personel','yonetici') NOT NULL DEFAULT 'personel',
    is_active       TINYINT(1) NOT NULL DEFAULT 1,
    created_at      DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;