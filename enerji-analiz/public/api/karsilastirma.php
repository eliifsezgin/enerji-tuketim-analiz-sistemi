<?php
/**
 * api/karsilastirma.php
 * GET /api/karsilastirma.php?baslangic=&bitis=
 * -> İstasyonlar arası verimlilik karşılaştırması (en verimsizden en
 *    verimliye sıralı) — karsilastirma.php sayfasıyla birebir aynı veri,
 *    includes/hesaplama.php üzerinden.
 *
 * Başlık: X-API-Key: <anahtarınız>
 */

require_once __DIR__ . '/../../includes/config.php';
require_once __DIR__ . '/../../includes/hesaplama.php';
require_once __DIR__ . '/../../includes/api_yardimci.php';
api_baslat();

$anahtarKaydi = api_anahtari_dogrula($pdo);

$baslangic = $_GET['baslangic'] ?? date('Y-m-d', strtotime('-30 days'));
$bitis     = $_GET['bitis'] ?? date('Y-m-d');

if (!gecerli_tarih_mi($baslangic) || !gecerli_tarih_mi($bitis)) {
    api_hata_gonder('baslangic ve bitis "YYYY-MM-DD" formatında olmalı.', 422);
}

$ozet = istasyon_tuketim_ozeti($pdo, $baslangic, $bitis, false);
$hedefMap = donem_hedef_map($pdo, $baslangic, $bitis);
$siraliListe = verimlilige_gore_sirala(verimlilik_ekle($ozet, $hedefMap));

api_json_gonder([
    'veri'   => $siraliListe,
    'aralik' => ['baslangic' => $baslangic, 'bitis' => $bitis],
]);