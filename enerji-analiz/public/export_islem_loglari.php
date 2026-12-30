<?php
/**
 * export_islem_loglari.php
 * İşlem loglarını (mevcut filtrelerle) .xlsx olarak indirir.
 * export_karsilastirma.php ile aynı desen kullanılır.
 * FAZ 8 (devam): Excel başlığı ortak eys_excel_baslik_ekle() ile üretiliyor (bkz. includes/logo.php).
 */

require_once __DIR__ . '/../vendor/autoload.php';
require_once __DIR__ . '/../includes/config.php';
require_once __DIR__ . '/../includes/auth.php';
require_role(['yonetici']);
require_once __DIR__ . '/../includes/logo.php';

use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
use PhpOffice\PhpSpreadsheet\Style\Alignment;
use PhpOffice\PhpSpreadsheet\Style\Fill;

// --- islem_loglari.php ile birebir aynı filtre mantığı ---
$filtreKullanici = trim($_GET['kullanici'] ?? '');
$filtreTur       = trim($_GET['tur'] ?? '');
$filtreBaslangic = trim($_GET['baslangic'] ?? '');
$filtreBitis     = trim($_GET['bitis'] ?? '');

$kosullar = [];
$parametreler = [];

if ($filtreKullanici !== '') {
    $kosullar[] = 'kullanici_adi LIKE :kullanici';
    $parametreler[':kullanici'] = '%' . $filtreKullanici . '%';
}
if ($filtreTur !== '') {
    $kosullar[] = 'islem_turu = :tur';
    $parametreler[':tur'] = $filtreTur;
}
if ($filtreBaslangic !== '' && gecerli_tarih_mi($filtreBaslangic)) {
    $kosullar[] = 'created_at >= :baslangic';
    $parametreler[':baslangic'] = $filtreBaslangic . ' 00:00:00';
}
if ($filtreBitis !== '' && gecerli_tarih_mi($filtreBitis)) {
    $kosullar[] = 'created_at <= :bitis';
    $parametreler[':bitis'] = $filtreBitis . ' 23:59:59';
}

$whereSql = !empty($kosullar) ? ('WHERE ' . implode(' AND ', $kosullar)) : '';

// --- Aynı işlem türü etiketleri (islem_loglari.php ile tutarlı) ---
$islemTuruEtiket = [
    'login'               => 'Giriş',
    'login_failed'        => 'Başarısız Giriş',
    'reading_add'         => 'Okuma Eklendi',
    'target_set'          => 'Hedef Belirlendi',
    'price_set'           => 'Fiyat Belirlendi',
    'station_add'         => 'İstasyon Eklendi',
    'station_toggle'      => 'İstasyon Durumu Değişti',
    'user_add'            => 'Kullanıcı Eklendi',
    'user_toggle'         => 'Kullanıcı Durumu Değişti',
    'toplu_yukleme'       => 'Toplu Yükleme',
    'aylik_rapor_gonder'  => 'Aylık Rapor Gönderildi',
    'api_anahtar_olustur' => 'API Anahtarı Oluşturuldu',
    'api_anahtar_iptal'   => 'API Anahtarı İptal Edildi',
];

// --- Kayıtları çek (dışa aktarımda sayfalama yok, filtreye uyan hepsi) ---
$stmt = $pdo->prepare(
    "SELECT created_at, kullanici_adi, islem_turu, detay, ip_adresi
     FROM islem_loglari
     $whereSql
     ORDER BY created_at DESC, id DESC"
);
$stmt->execute($parametreler);
$loglar = $stmt->fetchAll();

// --- Excel dosyasını oluştur ---
$spreadsheet = new Spreadsheet();
$sheet = $spreadsheet->getActiveSheet();
$sheet->setTitle('İşlem Logları');

$headerRow = eys_excel_baslik_ekle($sheet, 'İşlem Logları', 'Dışa aktarım: ' . date('d.m.Y H:i'), 'E');

$basliklar = ['Tarih', 'Kullanıcı', 'İşlem Türü', 'Detay', 'IP Adresi'];
$sheet->fromArray($basliklar, null, "A{$headerRow}");

$sheet->getStyle("A{$headerRow}:E{$headerRow}")->getFont()->setBold(true);
$sheet->getStyle("A{$headerRow}:E{$headerRow}")->getFill()
    ->setFillType(Fill::FILL_SOLID)
    ->getStartColor()->setRGB('0D2E7A');
$sheet->getStyle("A{$headerRow}:E{$headerRow}")->getFont()->getColor()->setRGB('FFFFFF');
$sheet->getStyle("A{$headerRow}:E{$headerRow}")->getAlignment()->setHorizontal(Alignment::HORIZONTAL_CENTER);

$satir = $headerRow + 1;
foreach ($loglar as $l) {
    $sheet->setCellValue("A{$satir}", $l['created_at']);
    $sheet->setCellValue("B{$satir}", $l['kullanici_adi'] ?? '-');
    $sheet->setCellValue("C{$satir}", $islemTuruEtiket[$l['islem_turu']] ?? $l['islem_turu']);
    $sheet->setCellValue("D{$satir}", $l['detay'] ?? '-');
    $sheet->setCellValue("E{$satir}", $l['ip_adresi'] ?? '-');
    $satir++;
}

foreach (range('A', 'E') as $kolon) {
    $sheet->getColumnDimension($kolon)->setAutoSize(true);
}

// Uygulanan filtreleri alta not olarak ekle (denetim amaçlı - hangi filtrelerle indirildiği)
$filtreOzet = [];
if ($filtreKullanici !== '') $filtreOzet[] = "Kullanıcı: {$filtreKullanici}";
if ($filtreTur !== '') $filtreOzet[] = "Tür: " . ($islemTuruEtiket[$filtreTur] ?? $filtreTur);
if ($filtreBaslangic !== '') $filtreOzet[] = "Başlangıç: {$filtreBaslangic}";
if ($filtreBitis !== '') $filtreOzet[] = "Bitiş: {$filtreBitis}";

$satir++;
$sheet->setCellValue("A{$satir}", !empty($filtreOzet) ? ('Uygulanan filtreler: ' . implode(' | ', $filtreOzet)) : 'Filtre uygulanmadı - tüm kayıtlar.');
$sheet->mergeCells("A{$satir}:E{$satir}");
$sheet->getStyle("A{$satir}")->getFont()->setItalic(true);

// --- İndirme başlıkları ve çıktı ---
$dosyaAdi = 'islem_loglari_' . date('Y-m-d_His') . '.xlsx';

header('Content-Type: application/vnd.openxmlformats-officedocument.spreadsheetml.sheet');
header('Content-Disposition: attachment;filename="' . $dosyaAdi . '"');
header('Cache-Control: max-age=0');

$writer = new Xlsx($spreadsheet);
$writer->save('php://output');
exit;