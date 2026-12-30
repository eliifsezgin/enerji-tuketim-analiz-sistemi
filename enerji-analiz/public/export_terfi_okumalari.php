<?php
/**
 * export_terfi_okumalari.php
 * Terfi Okumaları sayfasındaki "Son Okumalar" listesini .xlsx olarak indirir.
 * FAZ 8 (devam): Excel başlığı ortak eys_excel_baslik_ekle() ile üretiliyor (bkz. includes/logo.php).
 * ÖNEMLİ: require_login() kullanılır (require_role DEĞİL) çünkü personel de erişebiliyor.
 */

require_once __DIR__ . '/../vendor/autoload.php';
require_once __DIR__ . '/../includes/config.php';
require_once __DIR__ . '/../includes/auth.php';
require_login();
require_once __DIR__ . '/../includes/logo.php';

use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
use PhpOffice\PhpSpreadsheet\Style\Alignment;
use PhpOffice\PhpSpreadsheet\Style\Fill;

// --- Aynı filtre okuma mantığı (terfi_okumalari.php ile birebir aynı) ---
$filtreIstasyon  = (int)($_GET['filtre_istasyon'] ?? 0);
$filtreBaslangic = trim($_GET['filtre_baslangic'] ?? '');
$filtreBitis     = trim($_GET['filtre_bitis'] ?? '');
$filtreGiren     = trim($_GET['filtre_giren'] ?? '');
$filtreNot       = trim($_GET['filtre_not'] ?? '');

$kosullar = [];
$parametreler = [];

if ($filtreIstasyon > 0) {
    $kosullar[] = 's.id = :filtre_istasyon';
    $parametreler[':filtre_istasyon'] = $filtreIstasyon;
}
if ($filtreBaslangic !== '' && gecerli_tarih_mi($filtreBaslangic)) {
    $kosullar[] = 'r.reading_date >= :filtre_baslangic';
    $parametreler[':filtre_baslangic'] = $filtreBaslangic;
}
if ($filtreBitis !== '' && gecerli_tarih_mi($filtreBitis)) {
    $kosullar[] = 'r.reading_date <= :filtre_bitis';
    $parametreler[':filtre_bitis'] = $filtreBitis;
}
if ($filtreGiren !== '') {
    $kosullar[] = 'r.entered_by = :filtre_giren';
    $parametreler[':filtre_giren'] = $filtreGiren;
}
if ($filtreNot !== '') {
    $kosullar[] = 'r.notes LIKE :filtre_not';
    $parametreler[':filtre_not'] = '%' . $filtreNot . '%';
}

$whereSql = !empty($kosullar) ? ('WHERE ' . implode(' AND ', $kosullar)) : '';

// --- Aynı sorgu, SAYFALAMA OLMADAN (filtrelere uyan tüm kayıtlar) ---
$stmt = $pdo->prepare(
    "SELECT r.reading_date, r.value, r.entered_by, r.notes, r.is_anomaly,
            m.meter_code, m.meter_type, m.unit, s.name AS station_name
     FROM readings r
     JOIN meters m ON m.id = r.meter_id
     JOIN stations s ON s.id = m.station_id
     $whereSql
     ORDER BY r.reading_date DESC, r.id DESC"
);
$stmt->execute($parametreler);
$okumalar = $stmt->fetchAll();

$turEtiket = ['electricity' => 'Elektrik', 'water' => 'Su'];

// --- Excel dosyasını oluştur ---
$spreadsheet = new Spreadsheet();
$sheet = $spreadsheet->getActiveSheet();
$sheet->setTitle('Terfi Okumaları');

$headerRow = eys_excel_baslik_ekle($sheet, 'Terfi Okumaları', 'Dışa aktarım: ' . date('d.m.Y H:i'), 'I');

$basliklar = ['Tarih', 'İstasyon', 'Sayaç Türü', 'Sayaç Kodu', 'Değer', 'Birim', 'Giren', 'Not', 'Anomali'];
$sheet->fromArray($basliklar, null, "A{$headerRow}");

$sheet->getStyle("A{$headerRow}:I{$headerRow}")->getFont()->setBold(true);
$sheet->getStyle("A{$headerRow}:I{$headerRow}")->getFill()
    ->setFillType(Fill::FILL_SOLID)
    ->getStartColor()->setRGB('0D2E7A');
$sheet->getStyle("A{$headerRow}:I{$headerRow}")->getFont()->getColor()->setRGB('FFFFFF');
$sheet->getStyle("A{$headerRow}:I{$headerRow}")->getAlignment()->setHorizontal(Alignment::HORIZONTAL_CENTER);

$satir = $headerRow + 1;
foreach ($okumalar as $r) {
    $girenMetin = $r['entered_by'] ?? '-';
    if ($girenMetin !== '-' && str_starts_with($girenMetin, 'API:')) {
        $girenMetin = 'API: ' . trim(substr($girenMetin, 4));
    }

    $sheet->setCellValue("A{$satir}", $r['reading_date']);
    $sheet->setCellValue("B{$satir}", $r['station_name']);
    $sheet->setCellValue("C{$satir}", $turEtiket[$r['meter_type']] ?? $r['meter_type']);
    $sheet->setCellValue("D{$satir}", $r['meter_code']);
    $sheet->setCellValue("E{$satir}", round((float)$r['value'], 3));
    $sheet->setCellValue("F{$satir}", $r['unit']);
    $sheet->setCellValue("G{$satir}", $girenMetin);
    $sheet->setCellValue("H{$satir}", $r['notes'] ?? '-');
    $sheet->setCellValue("I{$satir}", $r['is_anomaly'] ? 'Evet' : 'Hayır');
    $satir++;
}

foreach (range('A', 'I') as $kolon) {
    $sheet->getColumnDimension($kolon)->setAutoSize(true);
}

// Uygulanan filtreleri alta not olarak ekle
$satir++;
$filtreNotlari = [];
if ($filtreIstasyon > 0) {
    $istasyonAdi = $pdo->prepare("SELECT name FROM stations WHERE id = :id");
    $istasyonAdi->execute([':id' => $filtreIstasyon]);
    $ad = $istasyonAdi->fetchColumn();
    $filtreNotlari[] = 'İstasyon: ' . ($ad ?: '#' . $filtreIstasyon);
}
if ($filtreBaslangic !== '') $filtreNotlari[] = 'Başlangıç: ' . $filtreBaslangic;
if ($filtreBitis !== '')     $filtreNotlari[] = 'Bitiş: ' . $filtreBitis;
if ($filtreGiren !== '')     $filtreNotlari[] = 'Giren: ' . $filtreGiren;
if ($filtreNot !== '')       $filtreNotlari[] = 'Not içeriyor: ' . $filtreNot;

$filtreOzetMetni = !empty($filtreNotlari)
    ? 'Uygulanan Filtreler: ' . implode(' | ', $filtreNotlari)
    : 'Uygulanan Filtreler: (yok — tüm kayıtlar)';
$sheet->setCellValue("A{$satir}", $filtreOzetMetni);
$sheet->mergeCells("A{$satir}:I{$satir}");
$sheet->getStyle("A{$satir}")->getFont()->setItalic(true);

$satir++;
$sheet->setCellValue("A{$satir}", sprintf('Toplam %d kayıt', count($okumalar)));
$sheet->mergeCells("A{$satir}:I{$satir}");
$sheet->getStyle("A{$satir}")->getFont()->setItalic(true);

// --- İndirme başlıkları ve çıktı ---
$dosyaAdi = 'terfi_okumalari_' . date('Y-m-d') . '.xlsx';

header('Content-Type: application/vnd.openxmlformats-officedocument.spreadsheetml.sheet');
header('Content-Disposition: attachment;filename="' . $dosyaAdi . '"');
header('Cache-Control: max-age=0');

$writer = new Xlsx($spreadsheet);
$writer->save('php://output');
exit;