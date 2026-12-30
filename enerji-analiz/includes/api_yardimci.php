<?php
/**
 * api_yardimci.php
 * REST API için ortak yardımcılar - FAZ 8 (API katmanı).
 * - JSON yanıt üretimi (başarı/hata formatı standart)
 * - API anahtarı doğrulama (X-API-Key header)
 * - CORS başlıkları (tarayıcı tabanlı istemciler için)
 *
 * Tasarım notu: Bu sistem küçük/dahili bir uygulama olduğu için "temiz"
 * REST URL'leri (örn. /api/istasyonlar/5) yerine mevcut uygulamanın
 * kullandığı sorgu parametresi deseni (örn. istasyonlar.php?id=5) tercih
 * edildi — bu, Apache mod_rewrite / .htaccess kurulumu gerektirmez ve
 * XAMPP'ta ek yapılandırma olmadan doğrudan çalışır.
 *
 * Bu dosya bilerek auth.php'yi (oturum/session) YÜKLEMEZ — API istemcileri
 * (SCADA, mobil uygulama, sunucu-sunucu entegrasyon) durum bilgisiz
 * (stateless) çalışmalı; her istekte session çerezi başlatmak hem
 * gereksiz hem de istemci tarafında çerez yönetimi beklentisi yaratır.
 */

/**
 * CORS ön-uçuş (preflight) isteklerini yanıtlar ve tüm API isteklerine
 * temel CORS başlıklarını ekler. Her API dosyasının en başında çağrılmalı.
 */
function api_baslat(): void {
    header('Access-Control-Allow-Origin: *');
    header('Access-Control-Allow-Headers: X-API-Key, Content-Type');
    header('Access-Control-Allow-Methods: GET, POST, OPTIONS');

    if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') {
        http_response_code(204);
        exit;
    }
}

function api_json_gonder($veri, int $httpKodu = 200): never {
    http_response_code($httpKodu);
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode($veri, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}

function api_hata_gonder(string $mesaj, int $httpKodu = 400): never {
    api_json_gonder(['hata' => $mesaj], $httpKodu);
}

/**
 * İstek başlığındaki X-API-Key değerini doğrular. Geçersizse/eksikse
 * doğrudan hata JSON'u basıp scripti sonlandırır. Geçerliyse anahtar
 * kaydını (id, aciklama, yazma_izni) döner.
 */
function api_anahtari_dogrula(PDO $pdo): array {
    $anahtar = $_SERVER['HTTP_X_API_KEY'] ?? '';
    if ($anahtar === '') {
        api_hata_gonder('API anahtarı eksik. İstek başlığına "X-API-Key: <anahtarınız>" ekleyin.', 401);
    }

    $hash = hash('sha256', $anahtar);
    $stmt = $pdo->prepare(
        "SELECT id, aciklama, yazma_izni FROM api_anahtarlari
         WHERE anahtar_hash = :hash AND is_active = 1"
    );
    $stmt->execute([':hash' => $hash]);
    $kayit = $stmt->fetch();

    if (!$kayit) {
        api_hata_gonder('Geçersiz veya devre dışı API anahtarı.', 401);
    }

    // Son kullanım zamanını güncelle (izleme/denetim amaçlı) — başarısız
    // olsa bile isteği engellemesin diye ayrı bir try/catch içinde.
    try {
        $pdo->prepare("UPDATE api_anahtarlari SET son_kullanim_at = NOW() WHERE id = :id")
            ->execute([':id' => $kayit['id']]);
    } catch (PDOException $e) {
        // sessizce geç
    }

    return $kayit;
}

/**
 * Yazma (POST) gerektiren uç noktalarda çağrılır — anahtarın salt-okunur
 * değil, yazma izinli olduğunu da doğrular.
 */
function api_yazma_izni_gerekli(array $anahtarKaydi): void {
    if (!$anahtarKaydi['yazma_izni']) {
        api_hata_gonder('Bu API anahtarı salt-okunur — yazma işlemi için yazma izinli bir anahtar gerekir.', 403);
    }
}