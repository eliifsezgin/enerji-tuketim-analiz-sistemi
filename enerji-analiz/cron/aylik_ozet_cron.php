<?php
/**
 * aylik_ozet_cron.php
 * Geçen ayın özet raporunu otomatik olarak e-postayla gönderir - FAZ 7.
 * FAZ 8: Artık Aylık Rapor sayfasındaki "Otomatik Gönderim Ayarları"
 * panelinden yönetilen iki ayarı dikkate alır (config.php > bildirim_ayarlari
 * tablosundan okunan sabitler):
 *   - AYLIK_RAPOR_OTOMATIK_AKTIF: kapalıysa script hiçbir şey yapmadan çıkar.
 *   - AYLIK_RAPOR_GONDERIM_GUNU: bu betiğin GÜNLÜK tetiklenmesi beklenir;
 *     script kendi içinde "bugün doğru gün mü?" kontrolü yapar. Böylece
 *     gönderim gününü değiştirmek için sunucudaki Görev Zamanlayıcı'ya asla
 *     tekrar dokunmak gerekmez — sadece panelden değiştirilir.
 *
 * Bu dosya SADECE komut satırından (CLI) çalıştırılmak içindir — web üzerinden
 * erişilememesi için altta bir kontrol var. Web kökünün (public/) DIŞINDA,
 * proje kök dizininde bir cron/ klasöründe tutulmalı: includes/ ve public/
 * ile aynı seviyede.
 *
 * Windows (XAMPP) için Görev Zamanlayıcısı kurulumu:
 *   1. Görev Zamanlayıcısı'nı aç → "Temel Görev Oluştur"
 *   2. Tetikleyici: GÜNLÜK, saat 06:00 gibi (artık aylık değil — hangi günde
 *      gerçek gönderim yapılacağı panelden, AYLIK_RAPOR_GONDERIM_GUNU ile
 *      belirleniyor, script bunu kendi içinde kontrol ediyor)
 *   3. Eylem: Program başlat
 *      Program:  C:\xampp\php\php.exe
 *      Bağımsız değişkenler: C:\xampp\htdocs\enerji-analiz\cron\aylik_ozet_cron.php
 *   4. Kaydet ve bir kez "Çalıştır" ile manuel test et.
 *
 * Linux/cPanel cron için (varsa):
 *   0 6 * * * /usr/bin/php /path/to/proje/cron/aylik_ozet_cron.php
 *
 * Mükerrer gönderim koruması (FAZ 7 - devam):
 * Görev Zamanlayıcısı/cron yanlışlıkla iki kez tetiklenirse ya da biri elle
 * "Çalıştır" derse, aynı ay için raporun iki kez e-postayla gitmesini
 * önlemek amacıyla, gönderim öncesi islem_loglari tablosunda bu ay için
 * daha önce BAŞARILI bir "aylik_rapor_gonder" (cron kaynaklı) kaydı olup
 * olmadığı kontrol edilir. Varsa script sessizce durur.
 * Not: Bu, tek sunucu/tek zamanlayıcı senaryosu için yeterlidir. Birden
 * fazla sunucudan aynı anda (yarış durumu) tetiklenme riski varsa, ayrıca
 * bir dosya kilidi (flock) veya DB seviyesinde UNIQUE kısıt eklenmelidir.
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit('Bu betik yalnızca komut satırından (cron) çalıştırılabilir.');
}

require_once __DIR__ . '/../includes/config.php';
require_once __DIR__ . '/../includes/rapor.php';

// --- Otomatik gönderim paneli üzerinden kapatılmış mı? ---
if (!AYLIK_RAPOR_OTOMATIK_AKTIF) {
    echo "[" . date('Y-m-d H:i:s') . "] Otomatik aylık rapor gönderimi Aylık Rapor sayfasındaki panelden kapatılmış, çıkılıyor.\n";
    exit(0);
}

// --- Bugün, panelde belirlenen gönderim günü mü? ---
$bugunGun = (int)date('j');
if ($bugunGun !== AYLIK_RAPOR_GONDERIM_GUNU) {
    echo "[" . date('Y-m-d H:i:s') . "] Bugün ayın {$bugunGun}. günü, panelde ayarlı gönderim günü ise " . AYLIK_RAPOR_GONDERIM_GUNU . ". Bugün gönderim yapılmayacak.\n";
    exit(0);
}

// --- Geçen ay ---
$gecenAy = new DateTime('first day of last month');
$yil = (int)$gecenAy->format('Y');
$ay  = (int)$gecenAy->format('n');

// Log kayıtlarında makine tarafından okunabilir dönem etiketi (mükerrer
// gönderim kontrolü ve gerekirse ileride raporlama/arama için).
$donemEtiketi = sprintf('[%04d-%02d]', $yil, $ay);

echo "[" . date('Y-m-d H:i:s') . "] Aylık özet raporu hazırlanıyor: {$ay}/{$yil}\n";

// --- Mükerrer gönderim kontrolü ---
try {
    $stmtKontrol = $pdo->prepare(
    "SELECT COUNT(*) FROM islem_loglari
     WHERE islem_turu = 'aylik_rapor_gonder'
       AND detay LIKE :etiket
       AND detay LIKE '%: gonderildi'"
);
    $stmtKontrol->execute([':etiket' => $donemEtiketi . '%']);
    if ((int)$stmtKontrol->fetchColumn() > 0) {
        echo "[" . date('Y-m-d H:i:s') . "] {$donemEtiketi} dönemi için rapor daha önce başarıyla gönderilmiş, tekrar gönderilmiyor.\n";
        exit(0);
    }
} catch (PDOException $e) {
    // Kontrol sorgusu başarısız olsa bile (örn. tablo henüz yoksa) akışı
    // durdurmuyoruz — en kötü ihtimalle mükerrer kontrolü atlanmış olur,
    // ama rapor yine de gönderilmeye çalışılır.
    echo "[" . date('Y-m-d H:i:s') . "] UYARI: mükerrer gönderim kontrolü yapılamadı: " . $e->getMessage() . "\n";
}

try {
    $veri = aylik_ozet_verisi($pdo, $yil, $ay);
    $pdfBinary = aylik_ozet_pdf_olustur($veri);
    $sonuc = aylik_ozet_email_gonder($veri, $pdfBinary);

    // Loglama: auth.php'deki kaydet_log() oturum/CLI ortamına bağımlı olduğundan
    // (current_user() session gerektirir), burada doğrudan basit bir insert yapılır.
    try {
        // FAZ 6 - işlem loglarının değiştirilemezliği: kısıtlı log kullanıcısı
        // varsa onunla yaz, yoksa normal bağlantıya geri düş.
        $stmt = ($pdoLog ?? $pdo)->prepare(
            "INSERT INTO islem_loglari (user_id, kullanici_adi, islem_turu, detay, ip_adresi)
             VALUES (NULL, 'sistem (cron)', 'aylik_rapor_gonder', :detay, NULL)"
        );
        $stmt->execute([':detay' => sprintf('%s %s %d raporu otomatik gönderim: %s', $donemEtiketi, $veri['ay_adi'], $yil, $sonuc)]);
    } catch (PDOException $e) {
        // Loglama başarısız olsa bile asıl işlem tamamlandı, sessizce geç.
    }

    switch ($sonuc) {
        case 'gonderildi':
            echo "[" . date('Y-m-d H:i:s') . "] Rapor başarıyla gönderildi.\n";
            exit(0);
        case 'atlandi':
            echo "[" . date('Y-m-d H:i:s') . "] UYARI: SMTP/alıcı e-postası yapılandırılmamış, gönderim atlandı.\n";
            exit(1);
        default:
            echo "[" . date('Y-m-d H:i:s') . "] HATA: E-posta gönderimi başarısız oldu.\n";
            exit(1);
    }
} catch (Throwable $e) {
    echo "[" . date('Y-m-d H:i:s') . "] HATA: " . $e->getMessage() . "\n";
    exit(1);
}