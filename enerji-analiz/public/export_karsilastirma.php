<?php
/**
 * export_karsilastirma.php
 * İstasyonlar arası karşılaştırma verisini .xlsx olarak indirir - FAZ 3
 * FAZ 7: tekrarlayan sorgu/hesaplama mantığı includes/hesaplama.php'ye taşındı.
 * FAZ 8 (devam): Excel başlığı ortak eys_excel_baslik_ekle() ile üretiliyor (bkz. includes/logo.php).
 */

require_once __DIR__ . '/../vendor/autoload.php';
require_once __DIR__ . '/../includes/config.php';
require_once __DIR__ . '/../includes/auth.php';
require_role(['yonetici']);
require_once __DIR__ . '/../includes/tarih_filtre.php';
require_once __DIR__ . '/../includes/hesaplama.php';
require_once __DIR__ . '/../includes/logo.php';
$araligi = tarih_araligi_al();

use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
use PhpOffice\PhpSpreadsheet\Style\Alignment;
use PhpOffice\PhpSpreadsheet\Style\Fill;

// --- Aynı sorgu ve hesaplama mantığı (karsilastirma.php ile birebir - artık ortak) ---
$ozet = istasyon_tuketim_ozeti($pdo, $araligi['baslangic'], $araligi['bitis']);
$hedefMap = donem_hedef_map($pdo, $araligi['baslangic'], $araligi['bitis']);
$siraliListe = verimlilige_gore_sirala(verimlilik_ekle($ozet, $hedefMap));

// --- Excel dosyasını oluştur ---
$spreadsheet = new Spreadsheet();
$sheet = $spreadsheet->getActiveSheet();
$sheet->setTitle('Karşılaştırma');

$headerRow = eys_excel_baslik_ekle($sheet, 'İstasyonlar Arası Karşılaştırma', "{$araligi['baslangic']} – {$araligi['bitis']}", 'H');

// Başlık satırı
$basliklar = ['#', 'İstasyon', 'Bölge', 'Elektrik (kWh)', 'Su (m³)', 'Verimlilik (kWh/m³)', 'Hedef (kWh/m³)', 'Hedeften Sapma (%)'];
$sheet->fromArray($basliklar, null, "A{$headerRow}");

// Başlık stilini uygula
$sheet->getStyle("A{$headerRow}:H{$headerRow}")->getFont()->setBold(true);
$sheet->getStyle("A{$headerRow}:H{$headerRow}")->getFill()
    ->setFillType(Fill::FILL_SOLID)
    ->getStartColor()->setRGB('0D2E7A');
$sheet->getStyle("A{$headerRow}:H{$headerRow}")->getFont()->getColor()->setRGB('FFFFFF');
$sheet->getStyle("A{$headerRow}:H{$headerRow}")->getAlignment()->setHorizontal(Alignment::HORIZONTAL_CENTER);

// Veri satırları
$satir = $headerRow + 1;
foreach ($siraliListe as $i => $s) {
    $sheet->setCellValue("A{$satir}", $i + 1);
    $sheet->setCellValue("B{$satir}", $s['name']);
    $sheet->setCellValue("C{$satir}", $s['region'] ?? '-');
    $sheet->setCellValue("D{$satir}", round($s['kwh'], 1));
    $sheet->setCellValue("E{$satir}", round($s['m3'], 1));
    $sheet->setCellValue("F{$satir}", $s['verimlilik'] !== null ? round($s['verimlilik'], 3) : '-');
    $sheet->setCellValue("G{$satir}", $s['hedef'] !== null ? round($s['hedef'], 3) : '-');
    $sheet->setCellValue("H{$satir}", $s['sapma'] !== null ? round($s['sapma'], 1) : '-');
    $satir++;
}

// Sütun genişliklerini otomatik ayarla
foreach (range('A', 'H') as $kolon) {
    $sheet->getColumnDimension($kolon)->setAutoSize(true);
}

// Tarih aralığı bilgisini alta ekle
$satir++;
$sheet->setCellValue("A{$satir}", "Tarih Aralığı: {$araligi['baslangic']} – {$araligi['bitis']}");
$sheet->mergeCells("A{$satir}:H{$satir}");
$sheet->getStyle("A{$satir}")->getFont()->setItalic(true);

// --- İndirme başlıkları ve çıktı ---
$dosyaAdi = 'karsilastirma_' . $araligi['baslangic'] . '_' . $araligi['bitis'] . '.xlsx';

header('Content-Type: application/vnd.openxmlformats-officedocument.spreadsheetml.sheet');
header('Content-Disposition: attachment;filename="' . $dosyaAdi . '"');
header('Cache-Control: max-age=0');

$writer = new Xlsx($spreadsheet);
$writer->save('php://output');
exit;