<?php
/**
 * export_dashboard.php
 * Panel (dashboard.php) sayfasındaki "İstasyon Bazlı Özet" tablosunu .xlsx
 * olarak indirir - FAZ 8. export_karsilastirma.php ile birebir aynı desen.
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

// --- Aynı sorgu ve hesaplama mantığı (dashboard.php ile aynı veri kaynağı) ---
$ozet = istasyon_tuketim_ozeti($pdo, $araligi['baslangic'], $araligi['bitis'], true);
$hedefMap = donem_hedef_map($pdo, $araligi['baslangic'], $araligi['bitis']);
$liste = verimlilik_ekle($ozet, $hedefMap); // dashboard.php'deki gibi isim sırasıyla, verimliliğe göre YENİDEN sıralanmaz

// --- Excel dosyasını oluştur ---
$spreadsheet = new Spreadsheet();
$sheet = $spreadsheet->getActiveSheet();
$sheet->setTitle('Panel Özeti');

$headerRow = eys_excel_baslik_ekle($sheet, 'Panel Özeti', "{$araligi['baslangic']} – {$araligi['bitis']}", 'G');

$basliklar = ['İstasyon', 'Bölge', 'Elektrik (kWh)', 'Su (m³)', 'Verimlilik (kWh/m³)', 'Hedef (kWh/m³)', 'Durum'];
$sheet->fromArray($basliklar, null, "A{$headerRow}");

$sheet->getStyle("A{$headerRow}:G{$headerRow}")->getFont()->setBold(true);
$sheet->getStyle("A{$headerRow}:G{$headerRow}")->getFill()
    ->setFillType(Fill::FILL_SOLID)
    ->getStartColor()->setRGB('0D2E7A');
$sheet->getStyle("A{$headerRow}:G{$headerRow}")->getFont()->getColor()->setRGB('FFFFFF');
$sheet->getStyle("A{$headerRow}:G{$headerRow}")->getAlignment()->setHorizontal(Alignment::HORIZONTAL_CENTER);

$satir = $headerRow + 1;
foreach ($liste as $s) {
    $durum = '-';
    if ($s['sapma'] !== null) {
        $durum = $s['sapma'] > 0 ? 'Hedef Üstü' : 'Hedefte';
    }

    $sheet->setCellValue("A{$satir}", $s['name']);
    $sheet->setCellValue("B{$satir}", $s['region'] ?? '-');
    $sheet->setCellValue("C{$satir}", round($s['kwh'], 1));
    $sheet->setCellValue("D{$satir}", round($s['m3'], 1));
    $sheet->setCellValue("E{$satir}", $s['verimlilik'] !== null ? round($s['verimlilik'], 3) : '-');
    $sheet->setCellValue("F{$satir}", $s['hedef'] !== null ? round($s['hedef'], 3) : '-');
    $sheet->setCellValue("G{$satir}", $durum);
    $satir++;
}

foreach (range('A', 'G') as $kolon) {
    $sheet->getColumnDimension($kolon)->setAutoSize(true);
}

$satir++;
$sheet->setCellValue("A{$satir}", "Tarih Aralığı: {$araligi['baslangic']} – {$araligi['bitis']}");
$sheet->mergeCells("A{$satir}:G{$satir}");
$sheet->getStyle("A{$satir}")->getFont()->setItalic(true);

// --- İndirme başlıkları ve çıktı ---
$dosyaAdi = 'panel_ozeti_' . $araligi['baslangic'] . '_' . $araligi['bitis'] . '.xlsx';

header('Content-Type: application/vnd.openxmlformats-officedocument.spreadsheetml.sheet');
header('Content-Disposition: attachment;filename="' . $dosyaAdi . '"');
header('Cache-Control: max-age=0');

$writer = new Xlsx($spreadsheet);
$writer->save('php://output');
exit;