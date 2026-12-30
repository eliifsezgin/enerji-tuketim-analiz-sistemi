<?php
/**
 * eksik_veri_hatirlatici_cron.php
 * Windows Görev Zamanlayıcı ile GÜNLÜK çalıştırılmak üzere tasarlanmıştır - FAZ 8.
 *
 * GÜNCELLEME: Aç/kapa ve "kaç gün kontrol edilsin" ayarları artık panelden
 * (istasyonlar.php > Eksik Veri Hatırlatma Otomasyonu) yönetiliyor,
 * bildirim_ayarlari tablosundan okunuyor - koda sabit yazılı değil.
 *
 * Son eksik_veri_kontrol_gun gün içinde hiç sayaç okuması girilmemiş aktif
 * istasyonları bulur ve atanmış sorumlulara (istasyon_sorumlulari) e-posta
 * hatırlatması gönderir.
 *
 *   php.exe C:\xampp\htdocs\buski_terfi\cron\eksik_veri_hatirlatici_cron.php
 *
 * komutunu Görev Zamanlayıcı'da HER GÜN (örn. 08:00) çalışacak bir görev
 * olarak ekleyin (yedekle.bat / aylik_ozet_cron.php ile aynı desen).
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit('Bu betik yalnızca komut satırından (cron) çalıştırılabilir.');
}

require_once __DIR__ . '/../includes/config.php';
require_once __DIR__ . '/../includes/bildirim.php';

// --- Otomasyon ayarlarını oku ---
$ayarlar = $pdo->query("SELECT * FROM bildirim_ayarlari WHERE id = 1")->fetch();
if (!$ayarlar) {
    echo "[" . date('Y-m-d H:i:s') . "] UYARI: bildirim_ayarlari tablosu bulunamadı, varsayılan (aktif, 3 gün) ile devam ediliyor.\n";
    $ayarlar = ['eksik_veri_otomatik_aktif' => 1, 'eksik_veri_kontrol_gun' => 3];
}

if (!$ayarlar['eksik_veri_otomatik_aktif']) {
    echo "[" . date('Y-m-d H:i:s') . "] Eksik veri hatırlatma otomasyonu panelden kapatılmış, çıkılıyor.\n";
    exit(0);
}

$kontrolGun = max(1, (int)$ayarlar['eksik_veri_kontrol_gun']);
$bitis = date('Y-m-d');
$baslangic = date('Y-m-d', strtotime('-' . ($kontrolGun - 1) . ' days'));

// --- Aktif istasyonlar arasında, seçilen aralıkta hiç okuma girilmemiş olanlar ---
$stmt = $pdo->prepare(
    "SELECT s.id, s.name
     FROM stations s
     WHERE s.is_active = 1
       AND NOT EXISTS (
           SELECT 1 FROM readings r
           JOIN meters m ON m.id = r.meter_id
           WHERE m.station_id = s.id
             AND r.reading_date BETWEEN :baslangic AND :bitis
       )
     ORDER BY s.name ASC"
);
$stmt->execute([':baslangic' => $baslangic, ':bitis' => $bitis]);
$veriGirisiOlmayanlar = $stmt->fetchAll();

if (empty($veriGirisiOlmayanlar)) {
    echo "[" . date('Y-m-d H:i:s') . "] Tüm aktif istasyonlarda veri girişi güncel, gönderim yapılmadı.\n";
    exit(0);
}

$sonuc = eksik_veri_bildirimi_gonder($pdo, $veriGirisiOlmayanlar, $baslangic, $bitis);

try {
    $pdo->prepare(
        "INSERT INTO islem_loglari (user_id, kullanici_adi, islem_turu, detay, ip_adresi)
         VALUES (NULL, 'sistem (cron)', 'eksik_veri_hatirlatma', :detay, NULL)"
    )->execute([
        ':detay' => sprintf(
            'Otomatik kontrol (%d gün): %d istasyon eksik, %d kişiye gönderildi, %d sorumlusuz istasyon.',
            $kontrolGun, count($veriGirisiOlmayanlar), $sonuc['gonderilen_kisi'], $sonuc['sorumlusuz_istasyon']
        ),
    ]);
} catch (PDOException $e) {
    // Loglama başarısız olsa bile script'in çıkışını etkilemesin.
}

echo sprintf(
    "[%s] %d istasyon eksik veri ile bulundu. %d kişiye e-posta gönderildi, %d sorumlusuz istasyon için genel bildirim yapıldı.\n",
    date('Y-m-d H:i:s'),
    count($veriGirisiOlmayanlar),
    $sonuc['gonderilen_kisi'],
    $sonuc['sorumlusuz_istasyon']
);