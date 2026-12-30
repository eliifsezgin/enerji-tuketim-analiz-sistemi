<?php
/**
 * api/istasyonlar.php
 * GET /api/istasyonlar.php            -> aktif istasyonların listesi
 * GET /api/istasyonlar.php?id=5       -> tek bir istasyonun detayı
 * GET /api/istasyonlar.php?sadece_aktif=0 -> pasif istasyonlar da dahil
 *
 * Başlık: X-API-Key: <anahtarınız> (zorunlu, salt-okunur anahtar yeterli)
 */

require_once __DIR__ . '/../../includes/config.php';
require_once __DIR__ . '/../../includes/api_yardimci.php';
api_baslat();

$anahtarKaydi = api_anahtari_dogrula($pdo);

$id = isset($_GET['id']) ? (int)$_GET['id'] : null;

if ($id) {
    $stmt = $pdo->prepare(
        "SELECT id, name, region, pump_count, installed_power_kw, is_active
         FROM stations WHERE id = :id"
    );
    $stmt->execute([':id' => $id]);
    $istasyon = $stmt->fetch();

    if (!$istasyon) {
        api_hata_gonder('İstasyon bulunamadı.', 404);
    }
    api_json_gonder(['veri' => $istasyon]);
}

$sadeceAktif = ($_GET['sadece_aktif'] ?? '1') !== '0';
$sql = "SELECT id, name, region, pump_count, installed_power_kw, is_active FROM stations";
if ($sadeceAktif) {
    $sql .= " WHERE is_active = 1";
}
$sql .= " ORDER BY name ASC";

$istasyonlar = $pdo->query($sql)->fetchAll();

api_json_gonder(['veri' => $istasyonlar, 'toplam' => count($istasyonlar)]);