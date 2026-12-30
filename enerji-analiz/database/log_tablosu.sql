-- =====================================================
-- log_tablosu.sql
-- FAZ 5 - İşlem logu tablosu (kim, ne zaman, ne yaptı)
-- schema.sql ve schema_users.sql'den SONRA çalıştırılmalı
-- (users tablosuna FK veriyor)
-- =====================================================

USE buski_terfi;

CREATE TABLE IF NOT EXISTS islem_loglari (
    id              INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    user_id         INT DEFAULT NULL,
    kullanici_adi   VARCHAR(50) DEFAULT NULL,
    islem_turu      VARCHAR(50) NOT NULL,
    detay           VARCHAR(500) DEFAULT NULL,
    ip_adresi       VARCHAR(45) DEFAULT NULL,
    created_at      DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    CONSTRAINT fk_loglar_user
        FOREIGN KEY (user_id) REFERENCES users(id)
        ON DELETE SET NULL,
    INDEX idx_created_at (created_at),
    INDEX idx_islem_turu (islem_turu)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- Not: user_id silinen bir kullanıcıya ait olsa bile kullanici_adi
-- alanı metin olarak kaldığı için log geçmişi okunabilir kalır.
