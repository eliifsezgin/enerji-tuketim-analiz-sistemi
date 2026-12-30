<?php
/**
 * veri_temizleme_cron.php
 * KVKK / veri saklama uyumluluğu - FAZ 8.
 *
 * islem_loglari ve giris_denemeleri tabloları kullanıcı adı ve IP adresi
 * gibi kişisel veri içerir. Bu veriler süresiz saklanamaz — config.php'de
 * tanımlı ISLEM_LOG_SAKLAMA_GUN ve GIRIS_DENEME_SAKLAMA_GUN sürelerini
 * aşan kayıtları bu betik otomatik olarak siler.
 *
 * Bu dosya SADECE komut satırından (CLI) çalıştırılmak içindir — web
 * üzerinden erişilememesi için altta bir kontrol var. Web kökünün
 * (public/) DIŞINDA, proje kök dizininde cron/ klasöründe tutulmalı
 * (aylik_ozet_cron.php ile aynı yerde).
 *
 * Windows (XAMPP) için Görev Zamanlayıcısı kurulumu:
 *   1. Görev Zamanlayıcısı'nı aç → "Temel Görev Oluştur"
 *   2. Tetikleyici: Aylık, her ayın 1. günü, saat 03:00 gibi
 *      (yedekle.bat'ten sonra, aylik_ozet_cron.php'den önce/sonra fark etmez)
 *   3. Eylem: Program başlat
 *      Program:  C:\xampp\php\php.exe
 *      Bağımsız değişkenler: C:\xampp\htdocs\enerji-analiz\cron\veri_temizleme_cron.php
 *   4. Kaydet ve bir kez "Çalıştır" ile manuel test et.
 *
 * NOT: readings (sayaç okuma) verileri bu temizlemenin KAPSAMI DIŞINDADIR —
 * bunlar sistemin ana iş verisidir (geçmiş tüketim/verimlilik analizi için
 * gereklidir) ve kişisel veri sayılmaz (entered_by alanı hariç, o da tek
 * başına dolaylı kimliklendirme sayılabilir ama iş sürekliliği için burada
 * silinmez). Bkz. KVKK_POLITIKASI.md.
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit('Bu betik yalnızca komut satırından (cron) çalıştırılabilir.');
}

require_once __DIR__ . '/../includes/config.php';

echo "[" . date('Y-m-d H:i:s') . "] Veri saklama temizliği başlıyor...\n";

$toplamSilinen = 0;

// --- islem_loglari: ISLEM_LOG_SAKLAMA_GUN'dan eski kayıtları anonimleştir ---
// KVKK politikası gereği (bkz. KVKK_Veri_Saklama_Politikasi.md): kayıt tamamen
// silinmez, kişisel veri alanları (kullanıcı adı, IP) kaldırılır — istatistiksel/
// denetim amaçlı alanlar (islem_turu, created_at) korunur. "kullanici_adi !=
// '[süresi doldu]'" şartı, zaten anonimleştirilmiş kayıtların her çalıştırmada
// tekrar işlenip sayaca dahil edilmesini önler.
try {
    $stmt = $pdo->prepare(
        "UPDATE islem_loglari
         SET kullanici_adi = '[süresi doldu]', ip_adresi = NULL
         WHERE created_at < DATE_SUB(NOW(), INTERVAL " . ISLEM_LOG_SAKLAMA_GUN . " DAY)
           AND (kullanici_adi != '[süresi doldu]' OR kullanici_adi IS NULL OR ip_adresi IS NOT NULL)"
    );
    $stmt->execute();
    $anonimlestirilenLog = $stmt->rowCount();
    $toplamSilinen += $anonimlestirilenLog;
    echo "[" . date('Y-m-d H:i:s') . "] islem_loglari: {$anonimlestirilenLog} kayıt anonimleştirildi (" . ISLEM_LOG_SAKLAMA_GUN . " günden eski).\n";
} catch (PDOException $e) {
    echo "[" . date('Y-m-d H:i:s') . "] HATA (islem_loglari): " . $e->getMessage() . "\n";
}
// --- giris_denemeleri: GIRIS_DENEME_SAKLAMA_GUN'dan eski kayıtları sil ---
try {
    $stmt = $pdo->prepare(
        "DELETE FROM giris_denemeleri WHERE created_at < DATE_SUB(NOW(), INTERVAL " . GIRIS_DENEME_SAKLAMA_GUN . " DAY)"
    );
    $stmt->execute();
    $silinenDeneme = $stmt->rowCount();
    $toplamSilinen += $silinenDeneme;
    echo "[" . date('Y-m-d H:i:s') . "] giris_denemeleri: {$silinenDeneme} kayıt silindi (" . GIRIS_DENEME_SAKLAMA_GUN . " günden eski).\n";
} catch (PDOException $e) {
    echo "[" . date('Y-m-d H:i:s') . "] HATA (giris_denemeleri): " . $e->getMessage() . "\n";
}

// Temizlik işleminin kendisini de logla — şeffaflık için (KVKK'nın hesap
// verebilirlik ilkesi: veri silme işlemleri de izlenebilir olmalı).
try {
    $pdo->prepare(
        "INSERT INTO islem_loglari (user_id, kullanici_adi, islem_turu, detay, ip_adresi)
         VALUES (NULL, 'sistem (cron)', 'veri_temizleme', :detay, NULL)"
    )->execute([
        ':detay' => sprintf('Otomatik veri saklama temizliği: toplam %d kayıt silindi.', $toplamSilinen),
    ]);
} catch (PDOException $e) {
    echo "[" . date('Y-m-d H:i:s') . "] UYARI: temizlik işlemi loglanamadı: " . $e->getMessage() . "\n";
}

echo "[" . date('Y-m-d H:i:s') . "] Tamamlandı. Toplam {$toplamSilinen} kayıt silindi.\n";
exit(0);