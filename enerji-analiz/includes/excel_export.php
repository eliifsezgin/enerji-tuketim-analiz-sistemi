<?php
/**
 * excel_export.php
 * Kullanıcı Yönetimi gibi "sayfa içi ?excel=1 ile indir" akışını kullanan
 * sayfalar için ortak, genel amaçlı Excel (.xlsx) dışa aktarma yardımcısı - FAZ 9.
 *
 * export_karsilastirma.php gibi AYRI bir export dosyası değildir — çağıran
 * sayfanın (örn. kullanici_yonetimi.php) kendi akışı içinde, veriler zaten
 * elde edildikten sonra çağrılır; tekrar sorgu çalıştırmaz, sadece hazır
 * satırları .xlsx'e döker.
 *
 * Bu dosyayı require eden sayfa vendor/autoload.php'yi ayrıca require etmek
 * ZORUNDA DEĞİLDİR — burada gerekiyorsa kendisi yükler.
 *
 * FAZ 10: başlık artık export_karsilastirma.php / export_dashboard.php ile
 * BİREBİR aynı ortak eys_excel_baslik_ekle() (bkz. includes/logo.php) ile
 * üretiliyor - önceden burada logosuz, düz A1'den başlayan bir başlık satırı
 * kullanılıyordu; bu yüzden Kullanıcılar Excel'i diğer raporlarla görsel
 * olarak tutarsızdı (logo/başlık bloğu eksikti).
 */

if (!class_exists(\PhpOffice\PhpSpreadsheet\Spreadsheet::class)) {
    require_once __DIR__ . '/../vendor/autoload.php';
}
require_once __DIR__ . '/logo.php';

use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
use PhpOffice\PhpSpreadsheet\Style\Alignment;
use PhpOffice\PhpSpreadsheet\Style\Fill;

/**
 * 1-tabanlı sütun sayısını Excel harf gösterimine çevirir (1 -> A, 27 -> AA, ...).
 * excel_disa_aktar()'ın başlık aralığını (örn. "A1:H1") dinamik kurabilmesi için.
 */
function eys_excel_kolon_harfi(int $kolonSayisi): string {
    $harf = '';
    while ($kolonSayisi > 0) {
        $kalan = ($kolonSayisi - 1) % 26;
        $harf = chr(65 + $kalan) . $harf;
        $kolonSayisi = intdiv($kolonSayisi - 1, 26);
    }
    return $harf;
}

/**
 * Verilen başlık + satır dizisini .xlsx olarak tarayıcıya indirir ve script'i
 * sonlandırır. Herhangi bir HTML çıktısından ÖNCE çağrılmalıdır.
 *
 * @param string   $dosyaAdiKok  İndirilen dosyanın adı için önek, örn. 'kullanicilar'
 *                                -> kullanicilar_2026-08-13.xlsx
 * @param string[] $basliklar    Sütun başlıkları, sırayla.
 * @param array<int, array<int, scalar>> $satirlar  Her satır, $basliklar ile
 *                                aynı sırada/sayıda hücre değeri içeren bir dizi.
 * @param string   $sayfaAdi     Excel sekmesinin adı (Excel kısıtı: 31 karakteri
 *                                aşamaz, aşarsa otomatik kırpılır) - aynı zamanda
 *                                logo/başlık bloğundaki rapor başlığı olarak kullanılır.
 * @param string   $altBaslik    Logo/başlık bloğunda ana başlığın altında gösterilecek
 *                                ikinci satır (örn. tarih aralığı). Opsiyonel.
 */
function excel_disa_aktar(string $dosyaAdiKok, array $basliklar, array $satirlar, string $sayfaAdi, string $altBaslik = ''): void {
    $spreadsheet = new Spreadsheet();
    $sheet = $spreadsheet->getActiveSheet();
    $sheet->setTitle(mb_substr($sayfaAdi, 0, 31));

    $sonKolon = eys_excel_kolon_harfi(count($basliklar));

    // Diğer export dosyalarıyla (export_karsilastirma.php, export_dashboard.php
    // vb.) ortak logo/başlık bloğu - FAZ 10.
    $headerRow = eys_excel_baslik_ekle($sheet, $sayfaAdi, $altBaslik, $sonKolon);

    $sheet->fromArray($basliklar, null, "A{$headerRow}");
    $sheet->getStyle("A{$headerRow}:{$sonKolon}{$headerRow}")->getFont()->setBold(true);
    $sheet->getStyle("A{$headerRow}:{$sonKolon}{$headerRow}")->getFill()
        ->setFillType(Fill::FILL_SOLID)
        ->getStartColor()->setRGB('0D2E7A');
    $sheet->getStyle("A{$headerRow}:{$sonKolon}{$headerRow}")->getFont()->getColor()->setRGB('FFFFFF');
    $sheet->getStyle("A{$headerRow}:{$sonKolon}{$headerRow}")->getAlignment()->setHorizontal(Alignment::HORIZONTAL_CENTER);

    $satirNo = $headerRow + 1;
    foreach ($satirlar as $satir) {
        $sheet->fromArray(array_values($satir), null, "A{$satirNo}");
        $satirNo++;
    }

    foreach (range('A', $sonKolon) as $kolon) {
        $sheet->getColumnDimension($kolon)->setAutoSize(true);
    }

    $dosyaAdi = $dosyaAdiKok . '_' . date('Y-m-d') . '.xlsx';

    header('Content-Type: application/vnd.openxmlformats-officedocument.spreadsheetml.sheet');
    header('Content-Disposition: attachment;filename="' . $dosyaAdi . '"');
    header('Cache-Control: max-age=0');

    $writer = new Xlsx($spreadsheet);
    $writer->save('php://output');
    exit;
}