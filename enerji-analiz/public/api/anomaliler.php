<?php
/**
 * api/anomaliler.php
 * GET /api/anomaliler.php?baslangic=&bitis=&sayfa=
 * -> Anomali olarak işaretlenmiş okumaların listesi (en yeni önce).
 *
 * Başlık: X-API-Key: <anahtarınız>
 */

require_once __DIR__ . '/../../includes/config.php';
require_once __DIR__ . '/../../includes/api_yardimci.php';
api_baslat();

$anahtarKaydi = api_anahtari_dogrula($pdo);

$baslangic = $_GET['baslangic'] ?? date('Y-m-d', strtotime('-30 days'));
$bitis     = $_GET['bitis'] ?? date('Y-m-d');
$sayfa     = max(1, (int)($_GET['sayfa'] ?? 1));
$sayfaBasi = 50;
$offset    = ($sayfa - 1) * $sayfaBasi;

if (!gecerli_tarih_mi($baslangic) || !gecerli_tarih_mi($bitis)) {
    api_hata_gonder('baslangic ve bitis "YYYY-MM-DD" formatında olmalı.', 422);
}

$stmtSayim = $pdo->prepare(
    "SELECT COUNT(*) FROM readings WHERE is_anomaly = 1 AND reading_date BETWEEN :b AND :bt"
);
$stmtSayim->execute([':b' => $baslangic, ':bt' => $bitis]);
$toplam = (int)$stmtSayim->fetchColumn();

$stmt = $pdo->prepare(
    "SELECT r.id, s.name AS istasyon, m.meter_type, m.unit, r.reading_date, r.value, r.notes
     FROM readings r
     JOIN meters m ON m.id = r.meter_id
     JOIN stations s ON s.id = m.station_id
     WHERE r.is_anomaly = 1 AND r.reading_date BETWEEN :b AND :bt
     ORDER BY r.reading_date DESC, r.id DESC
     LIMIT :limit OFFSET :offset"
);
$stmt->bindValue(':b', $baslangic);
$stmt->bindValue(':bt', $bitis);
$stmt->bindValue(':limit', $sayfaBasi, PDO::PARAM_INT);
$stmt->bindValue(':offset', $offset, PDO::PARAM_INT);
$stmt->execute();
$anomaliler = $stmt->fetchAll();

api_json_gonder([
    'veri'      => $anomaliler,
    'toplam'    => $toplam,
    'sayfa'     => $sayfa,
    'sayfa_basi'=> $sayfaBasi,
]);