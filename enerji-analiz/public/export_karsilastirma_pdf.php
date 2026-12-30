<?php
/**
 * export_karsilastirma_pdf.php
 * İstasyonlar arası karşılaştırma verisini PDF olarak indirir - FAZ 3
 * FAZ 7: tekrarlayan sorgu/hesaplama mantığı includes/hesaplama.php'ye taşındı.
 * FAZ 8 (devam): PDF başlığı ortak eys_pdf_header_html() ile üretiliyor (bkz. includes/logo.php).
 */

require_once __DIR__ . '/../vendor/autoload.php';
require_once __DIR__ . '/../includes/config.php';
require_once __DIR__ . '/../includes/auth.php';
require_role(['yonetici']);
require_once __DIR__ . '/../includes/tarih_filtre.php';
require_once __DIR__ . '/../includes/hesaplama.php';
require_once __DIR__ . '/../includes/logo.php';
$araligi = tarih_araligi_al();

use Dompdf\Dompdf;
use Dompdf\Options;

// --- Aynı sorgu ve hesaplama mantığı (karsilastirma.php ile birebir - artık ortak) ---
$ozet = istasyon_tuketim_ozeti($pdo, $araligi['baslangic'], $araligi['bitis']);
$hedefMap = donem_hedef_map($pdo, $araligi['baslangic'], $araligi['bitis']);
$siraliListe = verimlilige_gore_sirala(verimlilik_ekle($ozet, $hedefMap));

// --- HTML içeriği oluştur (Dompdf, HTML'i PDF'e çevirir) ---
$satirlarHtml = '';
foreach ($siraliListe as $i => $s) {
    $sapmaRenk = '#333333';
    $sapmaMetin = '-';
    if ($s['sapma'] !== null) {
        $sapmaRenk = $s['sapma'] > 0 ? '#c0392b' : '#1e8449';
        $sapmaMetin = ($s['sapma'] > 0 ? '+' : '') . number_format($s['sapma'], 1, ',', '.') . '%';
    }
    $satirlarHtml .= '<tr>
        <td>' . ($i + 1) . '</td>
        <td>' . htmlspecialchars($s['name']) . '</td>
        <td>' . htmlspecialchars($s['region'] ?? '-') . '</td>
        <td class="sayi">' . number_format($s['kwh'], 1, ',', '.') . '</td>
        <td class="sayi">' . number_format($s['m3'], 1, ',', '.') . '</td>
        <td class="sayi">' . ($s['verimlilik'] !== null ? number_format($s['verimlilik'], 3, ',', '.') : '-') . '</td>
        <td class="sayi">' . ($s['hedef'] !== null ? number_format($s['hedef'], 3, ',', '.') : '-') . '</td>
        <td class="sayi" style="color:' . $sapmaRenk . ';">' . $sapmaMetin . '</td>
    </tr>';
}

$olusturmaTarihi = date('d.m.Y H:i');
$altBilgi = "Tarih Aralığı: {$araligi['baslangic']} – {$araligi['bitis']}  •  Oluşturulma: {$olusturmaTarihi}";
$baslikHtml = eys_pdf_header_html('İstasyonlar Arası Karşılaştırma Raporu', $altBilgi);

$html = <<<HTML
<!DOCTYPE html>
<html>
<head>
<meta charset="UTF-8">
<style>
    body { font-family: DejaVu Sans, sans-serif; font-size: 10px; color: #222; }
    .rapor-header { width: 100%; border-collapse: collapse; margin-bottom: 12px; border-bottom: 2px solid #0d2e7a; padding-bottom: 8px; }
    .rapor-header td { border: none; padding: 0; vertical-align: middle; }
    .rapor-header .logo-hucre { width: 46px; }
    .rapor-header .baslik-hucre { padding-left: 14px; }
    .kurum-adi { font-size: 10px; letter-spacing: 1.5px; text-transform: uppercase; color: #0d2e7a; font-weight: 700; margin: 0 0 2px; }
    h1 { font-size: 15px; color: #0d2e7a; margin: 0; }
    .alt-bilgi { color: #666; font-size: 9px; margin: 3px 0 0; }
    table.veri { width: 100%; border-collapse: collapse; margin-top: 10px; }
    th { background-color: #0d2e7a; color: #ffffff; padding: 6px; text-align: left; font-size: 9px; }
    td { padding: 6px; border-bottom: 1px solid #dddddd; font-size: 9px; }
    .sayi { text-align: right; }
    .footer { margin-top: 20px; color: #999; font-size: 8px; }
</style>
</head>
<body>
    {$baslikHtml}
    <table class="veri">
        <thead>
            <tr>
                <th>#</th>
                <th>İstasyon</th>
                <th>Bölge</th>
                <th>Elektrik (kWh)</th>
                <th>Su (m³)</th>
                <th>Verimlilik (kWh/m³)</th>
                <th>Hedef (kWh/m³)</th>
                <th>Hedeften Sapma</th>
            </tr>
        </thead>
        <tbody>
            {$satirlarHtml}
        </tbody>
    </table>
    <div class="footer">BUSKİ — Enerji Tüketim Analiz Sistemi — otomatik oluşturulmuştur.</div>
</body>
</html>
HTML;

// --- PDF oluştur ve indir ---
$options = new Options();
$options->set('defaultFont', 'DejaVu Sans'); // Türkçe karakterler için
$options->set('isRemoteEnabled', false);

$dompdf = new Dompdf($options);
$dompdf->loadHtml($html);
$dompdf->setPaper('A4', 'landscape');
$dompdf->render();

$dosyaAdi = 'karsilastirma_' . $araligi['baslangic'] . '_' . $araligi['bitis'] . '.pdf';
$dompdf->stream($dosyaAdi, ['Attachment' => true]);
exit;