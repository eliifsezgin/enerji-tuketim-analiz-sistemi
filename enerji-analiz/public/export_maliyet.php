<?php
/**
 * export_maliyet.php
 * Mali Analiz (maliyet.php) sayfasındaki "İstasyon Bazlı Maliyet ve Tasarruf
 * Tahmini" tablosunu .xlsx olarak indirir - FAZ 8.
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

// --- Aynı sorgu ve hesaplama mantığı (maliyet.php ile aynı veri kaynağı) ---
$guncelFiyat = guncel_birim_fiyat($pdo);
$ozet = istasyon_tuketim_ozeti($pdo, $araligi['baslangic'], $araligi['bitis'], true);
$ozet = donem_fiyati_ekle($pdo, $ozet, $araligi['baslangic'], $araligi['bitis']);
$hedefMap = donem_hedef_map($pdo, $araligi['baslangic'], $araligi['bitis']);
$maliyetSonuc = maliyet_satirlari_olustur($ozet, $hedefMap, $guncelFiyat);
$satirlar = $maliyetSonuc['satirlar'];

// --- Excel dosyasını oluştur ---
$spreadsheet = new Spreadsheet();
$sheet = $spreadsheet->getActiveSheet();
$sheet->setTitle('Mali Analiz');

$headerRow = eys_excel_baslik_ekle($sheet, 'Mali Analiz', "{$araligi['baslangic']} – {$araligi['bitis']}", 'G');

if ($guncelFiyat === null) {
    // maliyet.php de bu durumda tabloyu hiç göstermiyor — export de tutarlı
    // olsun diye boş bir tablo yerine tek satırlık bir açıklama döner.
    $sheet->setCellValue("A{$headerRow}", 'Maliyet hesaplaması için önce Mali Analiz sayfasından bir birim fiyat (TL/kWh) tanımlanmalı.');
    $sheet->getStyle("A{$headerRow}")->getFont()->setItalic(true);
} else {
    $basliklar = ['İstasyon', 'Bölge', 'Elektrik (kWh)', 'Maliyet (TL)', 'Hedef (kWh/m³)', 'Potansiyel Tasarruf (kWh)', 'Potansiyel Tasarruf (TL)'];
    $sheet->fromArray($basliklar, null, "A{$headerRow}");

    $sheet->getStyle("A{$headerRow}:G{$headerRow}")->getFont()->setBold(true);
    $sheet->getStyle("A{$headerRow}:G{$headerRow}")->getFill()
        ->setFillType(Fill::FILL_SOLID)
        ->getStartColor()->setRGB('0D2E7A');
    $sheet->getStyle("A{$headerRow}:G{$headerRow}")->getFont()->getColor()->setRGB('FFFFFF');
    $sheet->getStyle("A{$headerRow}:G{$headerRow}")->getAlignment()->setHorizontal(Alignment::HORIZONTAL_CENTER);

    $satirNo = $headerRow + 1;
    foreach ($satirlar as $r) {
        $sheet->setCellValue("A{$satirNo}", $r['name']);
        $sheet->setCellValue("B{$satirNo}", $r['region'] ?? '-');
        $sheet->setCellValue("C{$satirNo}", round($r['kwh'], 1));
        $sheet->setCellValue("D{$satirNo}", $r['maliyet'] !== null ? round($r['maliyet'], 0) : '-');
        $sheet->setCellValue("E{$satirNo}", $r['hedef'] !== null ? round($r['hedef'], 3) : '-');
        $sheet->setCellValue("F{$satirNo}", round($r['tasarruf_kwh'], 1));
        $sheet->setCellValue("G{$satirNo}", $r['tasarruf_tl'] !== null ? round($r['tasarruf_tl'], 0) : '-');
        $satirNo++;
    }

    foreach (range('A', 'G') as $kolon) {
        $sheet->getColumnDimension($kolon)->setAutoSize(true);
    }

    // Genel toplamlar
    $satirNo++;
    $sheet->setCellValue("A{$satirNo}", 'Genel Toplam');
    $sheet->setCellValue("D{$satirNo}", round($maliyetSonuc['genel_maliyet'], 0));
    $sheet->setCellValue("G{$satirNo}", round($maliyetSonuc['genel_tasarruf'], 0));
    $sheet->getStyle("A{$satirNo}:G{$satirNo}")->getFont()->setBold(true);

    // Birim fiyat + tarih aralığı bilgisini alta ekle
    $satirNo += 2;
    $sheet->setCellValue("A{$satirNo}", sprintf('Güncel Birim Fiyat: %s TL/kWh (maliyetler, okuma tarihinde geçerli olan fiyatla hesaplanır)', number_format($guncelFiyat, 4, ',', '.')));
    $sheet->mergeCells("A{$satirNo}:G{$satirNo}");
    $sheet->getStyle("A{$satirNo}")->getFont()->setItalic(true);

    $satirNo++;
    $sheet->setCellValue("A{$satirNo}", "Tarih Aralığı: {$araligi['baslangic']} – {$araligi['bitis']}");
    $sheet->mergeCells("A{$satirNo}:G{$satirNo}");
    $sheet->getStyle("A{$satirNo}")->getFont()->setItalic(true);
}

// --- İndirme başlıkları ve çıktı ---
$dosyaAdi = 'mali_analiz_' . $araligi['baslangic'] . '_' . $araligi['bitis'] . '.xlsx';

header('Content-Type: application/vnd.openxmlformats-officedocument.spreadsheetml.sheet');
header('Content-Disposition: attachment;filename="' . $dosyaAdi . '"');
header('Cache-Control: max-age=0');

$writer = new Xlsx($spreadsheet);
$writer->save('php://output');
exit;