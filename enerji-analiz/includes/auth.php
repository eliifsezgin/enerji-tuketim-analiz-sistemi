<?php
/**
 * auth.php
 * Oturum yönetimi ve rol kontrolü yardımcı fonksiyonları - FAZ 2
 * Her korumalı sayfanın en başında require_once ile çağrılır.
 * FAZ 9: require_role() 403 sayfasındaki "geri dön" linki sayac_okuma.php'den
 * terfi_okumalari.php'ye güncellendi (dosya adı değişikliğiyle tutarlı).
 */

if (session_status() === PHP_SESSION_NONE) {
    // Çerez güvenliği - FAZ 6: httponly her zaman, secure sadece production'da
    // (localhost/XAMPP'ta HTTPS olmadığından secure=true tarayıcının çerezi
    // reddetmesine yol açar).
    $secureCerez = defined('APP_ENV') && APP_ENV === 'production';
    session_set_cookie_params([
        'lifetime' => 0,
        'path'     => '/',
        'secure'   => $secureCerez,
        'httponly' => true,
        'samesite' => 'Lax',
    ]);
    session_start();
}

// Oturum zaman aşımı - FAZ 6: bu süre boyunca hiç işlem yapılmazsa oturum sonlanır.
const OTURUM_ZAMAN_ASIMI_DAKIKA = 60;
if (isset($_SESSION['son_aktivite']) && (time() - $_SESSION['son_aktivite']) > OTURUM_ZAMAN_ASIMI_DAKIKA * 60) {
    $_SESSION = [];
    session_destroy();
    session_start();
}
$_SESSION['son_aktivite'] = time();

/**
 * Giriş yapmış kullanıcının bilgisini döner, giriş yoksa null.
 */
function current_user(): ?array {
    return $_SESSION['user'] ?? null;
}

/**
 * Oturumdaki kullanıcıyı veritabanıyla eşitler: hesap silinmiş ya da pasife
 * alınmışsa oturumu kapatır, rolü veya adı değiştiyse yenisini oturuma yazar.
 * Böylece pasife alma ve rol değişikliği bir sonraki istekte etkili olur.
 */
function oturumu_dogrula(): void {
    global $pdo;
    $oturum = current_user();
    if (!$oturum || !($pdo instanceof PDO)) {
        return;
    }
    $stmt = $pdo->prepare("SELECT id, username, full_name, role FROM users WHERE id = :id AND is_active = 1");
    $stmt->execute([':id' => $oturum['id']]);
    $guncel = $stmt->fetch(PDO::FETCH_ASSOC);
    if (!$guncel) {
        $_SESSION = [];
        session_regenerate_id(true);
        return;
    }
    $_SESSION['user'] = $guncel;
}

/**
 * Giriş yapılmamışsa login sayfasına yönlendirir ve script'i durdurur.
 */
function require_login(): void {
    oturumu_dogrula();
    if (!current_user()) {
        header('Location: login.php');
        exit;
    }
}

/**
 * Giriş yapılmış olmasının yanında, belirtilen rollerden birine sahip olmayı da zorunlu kılar.
 * Örnek: require_role(['yonetici']);
 */
function require_role(array $izinliRoller): void {
    require_login();
    $kullanici = current_user();
    if (!in_array($kullanici['role'], $izinliRoller, true)) {
        http_response_code(403);
        echo '<!DOCTYPE html><html lang="tr"><head><meta charset="UTF-8"><title>Erişim Engellendi</title></head><body style="font-family:Arial;padding:40px;">';
        echo '<h2>⛔ Erişim Engellendi</h2>';
        echo '<p>Bu sayfayı görüntülemek için yetkiniz yok.</p>';
        echo '<p><a href="terfi_okumalari.php">Terfi Okumaları sayfasına dön</a></p>';
        echo '</body></html>';
        exit;
    }
}

/**
 * Bir işlemi islem_loglari tablosuna kaydeder - FAZ 5 (loglama).
 * $pdo bağlantısı mevcut değilse (örn. config.php henüz include edilmemişse)
 * sessizce hiçbir şey yapmaz — loglama asla ana işlemi bozmamalı.
 *
 * @param string $action örn. 'login', 'reading_add', 'target_set', 'price_set', 'station_add'
 * @param string|null $aciklama insan okunur kısa açıklama
 * @param string|null $kullaniciAdiOverride oturum yokken (örn. başarısız giriş denemesi) log'a
 *        yazılacak kullanıcı adını elle belirtmek için. Verilmezse current_user()'dan alınır.
 *        Bu sayede login_failed kayıtları da İşlem Logları'ndaki "Kullanıcı Adı" filtresiyle
 *        aranabilir hale gelir — önceden bu alan oturum olmadığı için hep boş kalıyordu.
 */
function kaydet_log(string $action, ?string $aciklama = null, ?string $kullaniciAdiOverride = null): void {
    global $pdo, $pdoLog;
    // Kısıtlı log kullanıcısı (FAZ 6 - işlem loglarının değiştirilemezliği) varsa
    // onu kullan (yalnızca INSERT yapabilir); henüz kurulmadıysa normal bağlantıya
    // geri düş — loglama hiçbir zaman durmaz.
    $baglanti = $pdoLog ?? ($pdo ?? null);
    if (!($baglanti instanceof PDO)) {
        return;
    }
    try {
        $kullanici = current_user();
        $stmt = $baglanti->prepare(
            "INSERT INTO islem_loglari (user_id, kullanici_adi, islem_turu, detay, ip_adresi)
             VALUES (:user_id, :kullanici_adi, :islem_turu, :detay, :ip_adresi)"
        );
        $stmt->execute([
            ':user_id'       => $kullanici['id'] ?? null,
            ':kullanici_adi' => $kullaniciAdiOverride ?? ($kullanici['username'] ?? null),
            ':islem_turu'    => $action,
            ':detay'         => $aciklama,
            ':ip_adresi'     => $_SERVER['REMOTE_ADDR'] ?? null,
        ]);
    } catch (PDOException $e) {
        // Loglama başarısız olsa bile asıl işlem etkilenmemeli — sessizce geç.
    }
}