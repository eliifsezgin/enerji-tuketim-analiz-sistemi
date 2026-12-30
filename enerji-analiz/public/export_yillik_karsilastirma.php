<?php
/**
 * export_yillik_karsilastirma.php
 * Yıllık Karşılaştırma sayfasındaki "Ay Bazlı Detay" tablosunu .xlsx olarak indirir.
 * FAZ 8 (devam): Excel başlığı ortak eys_excel_baslik_ekle() ile üretiliyor (bkz. includes/logo.php).
 */

require_once __DIR__ . '/../vendor/autoload.php';
require_once __DIR__ . '/../includes/config.php';
require_once __DIR__ . '/../includes/auth.php';
require_role(['yonetici']);
require_once __DIR__ . '/../includes/hesaplama.php';
require_once __DIR__ . '/../includes/logo.php';

use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
use PhpOffice\PhpSpreadsheet\Style\Alignment;
use PhpOffice\PhpSpreadsheet\Style\Fill;

// --- Aynı yıl seçimi ve sınır kontrolü ---
$buYil = (int)date('Y');
$yil1 = (int)($_GET['yil1'] ?? ($buYil - 1));
$yil2 = (int)($_GET['yil2'] ?? $buYil);
if ($yil1 < 2020 || $yil1 > $buYil + 1) {
    $yil1 = $buYil - 1;
}
if ($yil2 < 2020 || $yil2 > $buYil + 1) {
    $yil2 = $buYil;
}

// --- Aynı sorgu ve hesaplama mantığı ---
$ozetYil1 = yillik_aylik_ozet($pdo, $yil1);
$ozetYil2 = yillik_aylik_ozet($pdo, $yil2);
$karsilastirma = yillik_karsilastirma_olustur($ozetYil1, $ozetYil2);

$genelKwh1 = array_sum(array_column($ozetYil1, 'kwh'));
$genelKwh2 = array_sum(array_column($ozetYil2, 'kwh'));
$genelM3_1 = array_sum(array_column($ozetYil1, 'm3'));
$genelM3_2 = array_sum(array_column($ozetYil2, 'm3'));

$genelKwhFark = ($genelKwh1 > 0) ? (($genelKwh2 - $genelKwh1) / $genelKwh1) * 100 : null;
$genelM3Fark  = ($genelM3_1 > 0) ? (($genelM3_2 - $genelM3_1) / $genelM3_1) * 100 : null;

$ayAdlari = [
    1 => 'Ocak', 2 => 'Şubat', 3 => 'Mart', 4 => 'Nisan', 5 => 'Mayıs', 6 => 'Haziran',
    7 => 'Temmuz', 8 => 'Ağustos', 9 => 'Eylül', 10 => 'Ekim', 11 => 'Kasım', 12 => 'Aralık',
];

// --- Excel dosyasını oluştur ---
$spreadsheet = new Spreadsheet();
$sheet = $spreadsheet->getActiveSheet();
$sheet->setTitle('Yıllık Karşılaştırma');

$headerRow = eys_excel_baslik_ekle($sheet, 'Yıllık Karşılaştırma', "{$yil1} vs {$yil2}", 'G');

$basliklar = ['Ay', "{$yil1} (kWh)", "{$yil2} (kWh)", 'Elektrik Fark (%)', "{$yil1} (m³)", "{$yil2} (m³)", 'Su Fark (%)'];
$sheet->fromArray($basliklar, null, "A{$headerRow}");

$sheet->getStyle("A{$headerRow}:G{$headerRow}")->getFont()->setBold(true);
$sheet->getStyle("A{$headerRow}:G{$headerRow}")->getFill()
    ->setFillType(Fill::FILL_SOLID)
    ->getStartColor()->setRGB('0D2E7A');
$sheet->getStyle("A{$headerRow}:G{$headerRow}")->getFont()->getColor()->setRGB('FFFFFF');
$sheet->getStyle("A{$headerRow}:G{$headerRow}")->getAlignment()->setHorizontal(Alignment::HORIZONTAL_CENTER);

$satir = $headerRow + 1;
foreach ($karsilastirma as $ay => $s) {
    $sheet->setCellValue("A{$satir}", $ayAdlari[$ay]);
    $sheet->setCellValue("B{$satir}", round($s['kwh1'], 0));
    $sheet->setCellValue("C{$satir}", round($s['kwh2'], 0));
    $sheet->setCellValue("D{$satir}", $s['kwh_fark_yuzde'] !== null ? round($s['kwh_fark_yuzde'], 1) : '-');
    $sheet->setCellValue("E{$satir}", round($s['m3_1'], 0));
    $sheet->setCellValue("F{$satir}", round($s['m3_2'], 0));
    $sheet->setCellValue("G{$satir}", $s['m3_fark_yuzde'] !== null ? round($s['m3_fark_yuzde'], 1) : '-');
    $satir++;
}

// Genel toplam satırı
$sheet->setCellValue("A{$satir}", 'Genel Toplam');
$sheet->setCellValue("B{$satir}", round($genelKwh1, 0));
$sheet->setCellValue("C{$satir}", round($genelKwh2, 0));
$sheet->setCellValue("E{$satir}", round($genelM3_1, 0));
$sheet->setCellValue("F{$satir}", round($genelM3_2, 0));
$sheet->getStyle("A{$satir}:G{$satir}")->getFont()->setBold(true);

foreach (range('A', 'G') as $kolon) {
    $sheet->getColumnDimension($kolon)->setAutoSize(true);
}

$satir += 2;
$sheet->setCellValue("A{$satir}", "Karşılaştırılan Yıllar: {$yil1} vs {$yil2}");
$sheet->mergeCells("A{$satir}:G{$satir}");
$sheet->getStyle("A{$satir}")->getFont()->setItalic(true);

$satir++;
$genelDegisimMetni = sprintf(
    'Genel Değişim (%d → %d): Elektrik: %s%% | Su: %s%%',
    $yil1,
    $yil2,
    $genelKwhFark !== null ? number_format($genelKwhFark, 1, ',', '.') : sprintf('- (%d için veri yok)', $yil1),
    $genelM3Fark !== null ? number_format($genelM3Fark, 1, ',', '.') : sprintf('- (%d için veri yok)', $yil1)
);
$sheet->setCellValue("A{$satir}", $genelDegisimMetni);
$sheet->mergeCells("A{$satir}:G{$satir}");
$sheet->getStyle("A{$satir}")->getFont()->setItalic(true);

// --- İndirme başlıkları ve çıktı ---
$dosyaAdi = 'yillik_karsilastirma_' . $yil1 . '_' . $yil2 . '.xlsx';

header('Content-Type: application/vnd.openxmlformats-officedocument.spreadsheetml.sheet');
header('Content-Disposition: attachment;filename="' . $dosyaAdi . '"');
header('Cache-Control: max-age=0');

$writer = new Xlsx($spreadsheet);
$writer->save('php://output');
exit;