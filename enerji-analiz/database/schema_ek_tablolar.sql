-- ============================================================
-- schema_ek_tablolar.sql
-- FAZ 7-9 ile eklenen tablolar: birim fiyat, API anahtarları, istasyon
-- sorumluları, anomali ve bildirim ayarları.
-- Kurulum sırası: schema.sql, schema_users.sql, log_tablosu.sql,
-- giris_denemeleri.sql, schema_ek_tablolar.sql
-- Tekrar çalıştırılabilir; mevcut tablolara ve verilere dokunmaz, eski
-- kurulumlarda eksik kalan sütunları da ekler (MariaDB gerekir).
-- phpMyAdmin'de buski_terfi veritabanı seçiliyken çalıştırın.
-- ============================================================

ALTER TABLE users
    ADD COLUMN IF NOT EXISTS invitation_token VARCHAR(64) DEFAULT NULL UNIQUE AFTER password_hash,
    ADD COLUMN IF NOT EXISTS invitation_expires_at DATETIME DEFAULT NULL AFTER invitation_token,
    ADD COLUMN IF NOT EXISTS email VARCHAR(150) DEFAULT NULL AFTER full_name;

ALTER TABLE stations
    ADD COLUMN IF NOT EXISTS sorumlu_email VARCHAR(255) DEFAULT NULL AFTER region;

CREATE TABLE IF NOT EXISTS energy_prices (
    id               INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    price_tl_per_kwh DECIMAL(8,4) NOT NULL,
    valid_from       DATE NOT NULL,
    valid_to         DATE DEFAULT NULL,
    created_at       DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_turkish_ci;

CREATE TABLE IF NOT EXISTS api_anahtarlari (
    id                INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    anahtar_hash      CHAR(64) NOT NULL,
    anahtar_onizleme  VARCHAR(16) NOT NULL,
    aciklama          VARCHAR(150) NOT NULL,
    yazma_izni        TINYINT(1) NOT NULL DEFAULT 0,
    olusturan_user_id INT DEFAULT NULL,
    is_active         TINYINT(1) NOT NULL DEFAULT 1,
    son_kullanim_at   DATETIME DEFAULT NULL,
    created_at        DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    UNIQUE KEY uniq_anahtar_hash (anahtar_hash),
    CONSTRAINT fk_api_anahtar_user
        FOREIGN KEY (olusturan_user_id) REFERENCES users(id)
        ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_turkish_ci;

CREATE TABLE IF NOT EXISTS istasyon_sorumlulari (
    id         INT AUTO_INCREMENT PRIMARY KEY,
    station_id INT UNSIGNED NOT NULL,
    user_id    INT NOT NULL,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    UNIQUE KEY uniq_station_user (station_id, user_id),
    CONSTRAINT fk_sorumlu_station
        FOREIGN KEY (station_id) REFERENCES stations(id)
        ON DELETE CASCADE,
    CONSTRAINT fk_sorumlu_user
        FOREIGN KEY (user_id) REFERENCES users(id)
        ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS anomali_ayarlari (
    id               TINYINT UNSIGNED NOT NULL DEFAULT 1 PRIMARY KEY,
    esik_yuzde       DECIMAL(5,2) NOT NULL DEFAULT 30.00,
    min_gecmis_okuma SMALLINT UNSIGNED NOT NULL DEFAULT 5,
    pencere_gun      SMALLINT UNSIGNED NOT NULL DEFAULT 30,
    updated_by       VARCHAR(255) DEFAULT NULL,
    updated_at       TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_turkish_ci;

CREATE TABLE IF NOT EXISTS bildirim_ayarlari (
    id                         INT NOT NULL PRIMARY KEY,
    aylik_rapor_otomatik_aktif TINYINT(1) NOT NULL DEFAULT 1,
    aylik_rapor_gonderim_gunu  TINYINT NOT NULL DEFAULT 1,
    aylik_rapor_alici_listesi  TEXT DEFAULT NULL,
    eksik_veri_otomatik_aktif  TINYINT(1) NOT NULL DEFAULT 1,
    eksik_veri_kontrol_gun     TINYINT NOT NULL DEFAULT 3,
    updated_at                 TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

INSERT IGNORE INTO anomali_ayarlari (id) VALUES (1);
INSERT IGNORE INTO bildirim_ayarlari (id) VALUES (1);
