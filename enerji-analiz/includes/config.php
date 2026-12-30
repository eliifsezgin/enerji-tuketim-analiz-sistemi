<?php
/**
 * config.php
 * Veritabanı bağlantısı - PDO ile
 * Enerji Tüketim Analiz Sistemi - FAZ 6 (ortam bazlı .env yapılandırması)
 * FAZ 9: Anomali eşik değerleri artık sabit kod yerine veritabanından
 * (anomali_ayarlari tablosu) okunuyor — bkz. $pdo bağlantısından sonraki blok.
 * FAZ 8 (devam): Aylık rapor e-posta bildirimi ayarları (alıcı listesi +
 * otomatik gönderim açık/kapalı + hangi gün gönderilsin) artık .env yerine
 * veritabanından (bildirim_ayarlari tablosu) okunuyor — Bildirim Ayarları
 * panelinden yönetici tarafından değiştirilebiliyor. SMTP kimlik bilgileri
 * (host/kullanıcı/şifre) bilinçli olarak .env'de KALDI — bunlar sunucu
 * seviyesinde bir sır, web panelinden değiştirilebilir bir ayar değil.
 */

/**
 * Basit .env dosyası okuyucu (harici kütüphane gerektirmez).
 * .env dosyası proje kök dizininde (includes/ ile aynı seviyede, public/'in de
 * kardeşi) olmalı — yani includes/../.env
 */
function env_yukle(string $path): void {
    if (!file_exists($path)) {
        return;
    }
    foreach (file($path, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) as $satir) {
        $satir = trim($satir);
        if ($satir === '' || str_starts_with($satir, '#') || !str_contains($satir, '=')) {
            continue;
        }
        [$anahtar, $deger] = explode('=', $satir, 2);
        $anahtar = trim($anahtar);
        $deger   = trim($deger, " \t\n\r\0\x0B\"'");
        if (!array_key_exists($anahtar, $_ENV)) {
            $_ENV[$anahtar] = $deger;
            putenv("$anahtar=$deger");
        }
    }
}

function env_al(string $anahtar, $varsayilan = null) {
    return $_ENV[$anahtar] ?? (getenv($anahtar) !== false ? getenv($anahtar) : $varsayilan);
}

/**
 * Metnin YYYY-MM-DD biçiminde ve takvimde gerçekten var olan bir tarih olup
 * olmadığını kontrol eder. createFromFormat() tek başına 2026-02-31 gibi
 * tarihleri kabul edip sonraki aya kaydırır; geri biçimlendirip karşılaştırmak bunu yakalar.
 */
function gecerli_tarih_mi($tarih): bool {
    if (!is_string($tarih)) {
        return false;
    }
    $dt = DateTime::createFromFormat('!Y-m-d', $tarih);
    return $dt !== false && $dt->format('Y-m-d') === $tarih;
}

env_yukle(__DIR__ . '/../.env');

// --- Ortam: 'development' | 'production' ---
define('APP_ENV', env_al('APP_ENV', 'production'));

// Hata gösterimi: sadece development ortamında ekrana basılır.
// production'da hatalar kullanıcıdan gizlenir, sadece sunucu log dosyasına yazılır.
if (APP_ENV === 'development') {
    error_reporting(E_ALL);
    ini_set('display_errors', 1);
} else {
    error_reporting(E_ALL);
    ini_set('display_errors', 0);
    ini_set('log_errors', 1);
}

// Türkiye saat dilimi
date_default_timezone_set('Europe/Istanbul');

// --- HTTPS zorunluluğu - FAZ 6 ---
// Yalnızca production ortamında etkindir; localhost/XAMPP'ta (development) devre dışıdır.
// Canlı sunucuya taşındığında .env dosyasında APP_ENV=production yapıldığı an otomatik aktifleşir.
// Komut satırında (cron betikleri) HTTPS kavramı yoktur; yönlendirme yalnızca web isteklerine uygulanır.
if (APP_ENV === 'production' && PHP_SAPI !== 'cli') {
    $httpsAktif = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off')
        || (($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https');
    if (!$httpsAktif) {
        $yonlendirilecekUrl = 'https://' . ($_SERVER['HTTP_HOST'] ?? '') . ($_SERVER['REQUEST_URI'] ?? '');
        header('Location: ' . $yonlendirilecekUrl, true, 301);
        exit;
    }
    // HSTS: tarayıcıya bir sonraki ziyaretlerde doğrudan HTTPS kullanmasını söyler.
    header('Strict-Transport-Security: max-age=31536000; includeSubDomains');
}

// --- Veritabanı ayarları (.env dosyasından okunur) ---
define('DB_HOST', env_al('DB_HOST', 'localhost'));
define('DB_NAME', env_al('DB_NAME', 'buski_terfi'));
define('DB_USER', env_al('DB_USER', 'root'));
define('DB_PASS', env_al('DB_PASS', ''));
define('DB_CHARSET', 'utf8mb4');

// --- SMTP ayarları - FAZ 7 ---
// Bunlar bilinçli olarak .env'de kalıyor (sunucu sırrı, web panelinden
// değiştirilebilir bir kullanıcı ayarı değil). .env dosyasına eklenmesi
// gereken satırlar (örnek):
//   SMTP_HOST=smtp-relay.brevo.com
//   SMTP_PORT=587
//   SMTP_USER=xxxxxx@smtp-brevo.com
//   SMTP_PASS=xxxxxxxxxxxxxxxx
//   SMTP_FROM_EMAIL=eys@buski.example
//   SMTP_FROM_NAME=Enerji Tüketim Analiz Sistemi
// SMTP_HOST boş bırakılırsa (tanımlanmazsa) bildirim gönderimi sessizce atlanır —
// e-posta ayarları yapılmadan sistemin geri kalanı etkilenmez.
define('SMTP_HOST', env_al('SMTP_HOST', ''));
define('SMTP_PORT', (int)env_al('SMTP_PORT', 587));
define('SMTP_USER', env_al('SMTP_USER', ''));
define('SMTP_PASS', env_al('SMTP_PASS', ''));
define('SMTP_FROM_EMAIL', env_al('SMTP_FROM_EMAIL', 'eys@localhost'));
define('SMTP_FROM_NAME', env_al('SMTP_FROM_NAME', 'Enerji Tüketim Analiz Sistemi'));
// NOT: ANOMALI_BILDIRIM_EMAIL burada TANIMLANMIYOR — artık $pdo bağlantısından
// sonraki "Bildirim ayarları" bloğunda, veritabanından okunarak tanımlanıyor.

// --- Giriş güvenliği ayarları - FAZ 6 / FAZ 6 (devam - kullanıcı bazlı kilit) ---
define('GIRIS_MAX_DENEME', 5);       // Bir kullanıcı adı için bu kadar başarısız denemeden sonra o kullanıcı kilitlenir
define('GIRIS_MAX_DENEME_IP', 20);   // Aynı IP'den (farklı kullanıcı adlarıyla) toplam bu kadar başarısız denemeden sonra o IP kilitlenir
define('GIRIS_KILIT_DAKIKA', 3);    // Kilit süresi (dakika) - her iki durum için de geçerli

// --- KVKK / veri saklama ayarları - FAZ 8 ---
// islem_loglari: kim ne zaman ne yaptı (kullanıcı adı + IP dahil) kayıtları.
// Hesap verebilirlik için tutulur ama süresiz saklanmaz — cron/veri_temizleme_cron.php
// bu süreyi aşan kayıtları otomatik siler. Detaylar için KVKK_POLITIKASI.md'ye bakın.
define('ISLEM_LOG_SAKLAMA_GUN', 730);

// giris_denemeleri: sadece hız sınırlama (rate limiting) için tutulur; bu amaç
// için gerekenden fazla süre saklanması KVKK'nın "amaçla sınırlılık" ilkesine
// aykırı olur, bu yüzden çok daha kısa bir süre sonra silinir.
define('GIRIS_DENEME_SAKLAMA_GUN', 90);

$dsn = "mysql:host=" . DB_HOST . ";dbname=" . DB_NAME . ";charset=" . DB_CHARSET;

$options = [
    PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
    PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
    PDO::ATTR_EMULATE_PREPARES   => false,
];

try {
    $pdo = new PDO($dsn, DB_USER, DB_PASS, $options);
} catch (PDOException $e) {
    if (APP_ENV === 'development') {
        die('Veritabanı bağlantı hatası: ' . $e->getMessage());
    }
    die('Veritabanı bağlantı hatası. Lütfen sistem yöneticisiyle iletişime geçin.');
}

// --- Anomali tespiti ayarları - FAZ 9 ---
// Önceden sabit kod (define ile) tanımlıydı; artık anomali_ayarlari.php
// panelinden yönetici tarafından değiştirilebiliyor ve anomali_ayarlari
// tablosunda (id=1, tek satır) tutuluyor. Tablo henüz oluşturulmadıysa veya
// satır boşsa (ör. migrasyon çalıştırılmadan önceki bir ortam), sistemin
// geri kalanının etkilenmemesi için eski sabit varsayılanlara düşülür.
$anomaliAyarVarsayilan = ['esik_yuzde' => 30.0, 'min_gecmis_okuma' => 5, 'pencere_gun' => 30];
try {
    $anomaliAyarSatiri = $pdo->query(
        "SELECT esik_yuzde, min_gecmis_okuma, pencere_gun FROM anomali_ayarlari WHERE id = 1"
    )->fetch();
} catch (PDOException $e) {
    $anomaliAyarSatiri = false; // Tablo henüz yok — varsayılana düş.
}
$anomaliAyarlari = $anomaliAyarSatiri ?: $anomaliAyarVarsayilan;

define('ANOMALI_ESIK_YUZDE', (float)$anomaliAyarlari['esik_yuzde']);
define('ANOMALI_MIN_GECMIS_OKUMA', (int)$anomaliAyarlari['min_gecmis_okuma']);
define('ANOMALI_PENCERE_GUN', (int)$anomaliAyarlari['pencere_gun']);

// --- Bildirim ayarları (alıcı e-posta listesi + aylık rapor otomasyonu) - FAZ 8 ---
// bildirim_ayarlari tablosu (id=1, tek satır) Aylık Rapor sayfasındaki
// "Otomatik Gönderim Ayarları" panelinden yönetiliyor. Sütun adları o panelin
// gerçek INSERT/UPDATE sorgusuyla birebir eşleşmeli:
//   aylik_rapor_alici_listesi (NULL/boşsa .env > ANOMALI_BILDIRIM_EMAIL'e düşülür)
//   aylik_rapor_otomatik_aktif
//   aylik_rapor_gonderim_gunu
// Tablo/satır henüz yoksa (migrasyon çalıştırılmadan önceki bir ortam), eski
// .env değerlerine düşülür ki sistem hiç bozulmasın.
$bildirimAyarVarsayilan = [
    'aylik_rapor_alici_listesi'  => null,
    'aylik_rapor_otomatik_aktif' => 1,
    'aylik_rapor_gonderim_gunu'  => 1,
];
try {
    $bildirimAyarSatiri = $pdo->query(
        "SELECT aylik_rapor_alici_listesi, aylik_rapor_otomatik_aktif, aylik_rapor_gonderim_gunu
         FROM bildirim_ayarlari WHERE id = 1"
    )->fetch();
} catch (PDOException $e) {
    $bildirimAyarSatiri = false; // Tablo yok / sütun uyuşmuyor — .env değerine düş.
}
$bildirimAyarlari = $bildirimAyarSatiri ?: $bildirimAyarVarsayilan;

// Özel alıcı listesi tanımlıysa (NULL veya boş değilse) onu kullan; aksi
// halde aylik_rapor.php'deki "opsiyonel, boş bırakılırsa .env kullanılır"
// davranışıyla birebir aynı şekilde .env > ANOMALI_BILDIRIM_EMAIL'e düş.
$ozelAliciListesi = $bildirimAyarlari['aylik_rapor_alici_listesi'] ?? null;
define('ANOMALI_BILDIRIM_EMAIL', ($ozelAliciListesi !== null && $ozelAliciListesi !== '')
    ? (string)$ozelAliciListesi
    : env_al('ANOMALI_BILDIRIM_EMAIL', ''));
define('AYLIK_RAPOR_OTOMATIK_AKTIF', (bool)$bildirimAyarlari['aylik_rapor_otomatik_aktif']);
define('AYLIK_RAPOR_GONDERIM_GUNU', (int)$bildirimAyarlari['aylik_rapor_gonderim_gunu']);

// --- Kısıtlı log kullanıcısı (FAZ 6 - işlem loglarının değiştirilemezliği) ---
define('DB_LOG_USER', env_al('DB_LOG_USER', ''));
define('DB_LOG_PASS', env_al('DB_LOG_PASS', ''));

$pdoLog = null;
if (DB_LOG_USER !== '') {
    try {
        $pdoLog = new PDO($dsn, DB_LOG_USER, DB_LOG_PASS, $options);
    } catch (PDOException $e) {
        if (APP_ENV === 'development') {
            error_log('UYARI: $pdoLog (DB_LOG_USER) bağlantısı kurulamadı: ' . $e->getMessage());
        }
    }
}