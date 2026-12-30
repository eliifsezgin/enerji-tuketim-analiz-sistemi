<?php
/**
 * toplu_yukleme.php
 * Excel (.xlsx) dosyasından toplu sayaç okuması içe aktarma - FAZ 3
 * terfi_okumalari.php (önceki adıyla sayac_okuma.php) ile aynı doğrulama ve
 * anomali tespiti mantığını kullanır.
 * FAZ 8 (devam): şablon Excel'ine ortak eys_excel_baslik_ekle() ile logo/başlık
 * bloğu eklendi (bkz. includes/logo.php) - diğer Excel raporlarıyla aynı görsel dil.
 * FAZ 10: anomali tespit edilen satırlar artık terfi_okumalari.php'deki tekil
 * giriş akışıyla tutarlı olacak şekilde sessizce kaydedilmiyor. Onay bekleyen
 * satırlar oturumda (session) 30 dakikalığına tutulur; kullanıcı aşağıdan
 * hangilerini kaydetmek istediğini seçip onaylamadan veritabanına yazılmazlar.
 */

require_once __DIR__ . '/../vendor/autoload.php';
require_once __DIR__ . '/../includes/config.php';
require_once __DIR__ . '/../includes/pwa.php';
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/csrf.php';
require_once __DIR__ . '/../includes/bildirim.php';
require_once __DIR__ . '/../includes/hesaplama.php';
require_once __DIR__ . '/../includes/logo.php';
require_once __DIR__ . '/../includes/sidebar.php';

require_login();

use PhpOffice\PhpSpreadsheet\IOFactory;
use PhpOffice\PhpSpreadsheet\Shared\Date as ExcelTarih;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
use PhpOffice\PhpSpreadsheet\Style\Fill;

$girisYapan = current_user();

// --- Onay bekleyen anomalili toplu yükleme satırları - session'da tutulur ---
// Anahtar: rastgele token. Değer: ['zaman'=>unix_ts, 'dosya_adi'=>string, 'satirlar'=>[...]]
const TOPLU_ANOMALI_BEKLEME_SANIYE = 1800; // 30 dakika

if (!isset($_SESSION['toplu_anomali_bekleyen']) || !is_array($_SESSION['toplu_anomali_bekleyen'])) {
    $_SESSION['toplu_anomali_bekleyen'] = [];
}
// Süresi geçmiş bekleyen kayıtları temizle - session şişmesin, ayrıca eski
// bir onay linkiyle beklenmedik bir kaydın yapılmasını da önler.
foreach ($_SESSION['toplu_anomali_bekleyen'] as $eskiToken => $eskiKayit) {
    if (time() - $eskiKayit['zaman'] > TOPLU_ANOMALI_BEKLEME_SANIYE) {
        unset($_SESSION['toplu_anomali_bekleyen'][$eskiToken]);
    }
}

// --- Şablon indirme (?sablon=1) ---
// Sütun sırası "Son Okumalar" tablosuyla birebir aynı: Tarih, İstasyon, Sayaç Türü,
// Değer, Giren, Not. "Giren" bilgi amaçlıdır — manuel formdaki gibi içe aktarma
// sırasında her zaman oturum açan kullanıcının adı esas alınır (Excel'deki değer
// dikkate alınmaz), böylece kimse başkası adına kayıt giremez.
if (isset($_GET['sablon'])) {
    $istasyonlarSablon = $pdo->query("SELECT name FROM stations ORDER BY name ASC")->fetchAll(PDO::FETCH_COLUMN);

    $sablon = new Spreadsheet();
    $sheet = $sablon->getActiveSheet();
    $sheet->setTitle('Toplu Okuma');

    // --- Logo/başlık bloğu - diğer Excel raporlarıyla ortak (includes/logo.php) ---
    $headerRow = eys_excel_baslik_ekle($sheet, 'Toplu Sayaç Okuma Şablonu', 'BUSKİ - Enerji Tüketim Analiz Sistemi', 'F');

    $basliklar = ['Tarih (YYYY-MM-DD)', 'İstasyon', 'Sayaç Türü', 'Değer', 'Giren', 'Not'];
    $sheet->fromArray($basliklar, null, "A{$headerRow}");
    $sheet->getStyle("A{$headerRow}:F{$headerRow}")->getFont()->setBold(true);
    $sheet->getStyle("A{$headerRow}:F{$headerRow}")->getFill()->setFillType(Fill::FILL_SOLID)->getStartColor()->setRGB('0D2E7A');
    $sheet->getStyle("A{$headerRow}:F{$headerRow}")->getFont()->getColor()->setRGB('FFFFFF');

    $ilkVeriSatiri = $headerRow + 1;

    // Örnek satır - kullanıcı formatı görsün. "Giren" sütunu bilgi amaçlı, oturum
    // açan kullanıcının adıyla önceden dolduruluyor.
    $sheet->fromArray([date('Y-m-d'), $istasyonlarSablon[0] ?? 'Terfi Merkezi 1', 'Elektrik', 42.5, $girisYapan['full_name'], ''], null, "A{$ilkVeriSatiri}");

    // --- Dropdown'lar: İstasyon (B) ve Sayaç Türü (C) - örnek satırdan sonraki 499 satır ---
    $sonSatir = $ilkVeriSatiri + 498;
    $istasyonListesiFormula = "\"" . implode(',', $istasyonlarSablon) . "\"";

    for ($satirNo = $ilkVeriSatiri; $satirNo <= $sonSatir; $satirNo++) {
        $validationIstasyon = $sheet->getCell("B{$satirNo}")->getDataValidation();
        $validationIstasyon->setType(\PhpOffice\PhpSpreadsheet\Cell\DataValidation::TYPE_LIST);
        $validationIstasyon->setErrorStyle(\PhpOffice\PhpSpreadsheet\Cell\DataValidation::STYLE_STOP);
        $validationIstasyon->setAllowBlank(true);
        $validationIstasyon->setShowDropDown(true);
        $validationIstasyon->setShowErrorMessage(true);
        $validationIstasyon->setErrorTitle('Geçersiz istasyon');
        $validationIstasyon->setError('Lütfen listeden bir istasyon seçin.');
        $validationIstasyon->setFormula1($istasyonListesiFormula);

        $validationTur = $sheet->getCell("C{$satirNo}")->getDataValidation();
        $validationTur->setType(\PhpOffice\PhpSpreadsheet\Cell\DataValidation::TYPE_LIST);
        $validationTur->setErrorStyle(\PhpOffice\PhpSpreadsheet\Cell\DataValidation::STYLE_STOP);
        $validationTur->setAllowBlank(true);
        $validationTur->setShowDropDown(true);
        $validationTur->setShowErrorMessage(true);
        $validationTur->setErrorTitle('Geçersiz tür');
        $validationTur->setError('Lütfen "Elektrik" veya "Su" seçin.');
        $validationTur->setFormula1('"Elektrik,Su"');
    }

    // "Giren" sütunu (E) salt-bilgi amaçlıdır, sistem her durumda oturum açan
    // kullanıcıyı esas alır - kilitli/gri görünüm için doldurma rengi verilir.
    $sheet->getStyle("E{$ilkVeriSatiri}:E{$sonSatir}")->getFill()->setFillType(Fill::FILL_SOLID)->getStartColor()->setRGB('EEEEEE');

    foreach (range('A', 'F') as $kolon) {
        $sheet->getColumnDimension($kolon)->setAutoSize(true);
    }

    header('Content-Type: application/vnd.openxmlformats-officedocument.spreadsheetml.sheet');
    header('Content-Disposition: attachment;filename="toplu_okuma_sablonu.xlsx"');
    header('Cache-Control: max-age=0');
    (new Xlsx($sablon))->save('php://output');
    exit;
}

$hata = '';
$basari = '';
$sonuclar = []; // her satır için: ['satir' => int, 'durum' => 'basarili|anomali_bekliyor|hata', 'mesaj' => string]

// Bu istekte (bu POST sonucunda) gösterilecek onay bekleyen anomali listesi.
$bekleyenAnomaliToken = null;
$bekleyenAnomaliSatirlar = [];

// --- Dosya yükleme güvenlik ayarları - FAZ 6 ---
const TOPLU_YUKLEME_MAX_BOYUT_BYTE = 5 * 1024 * 1024; // 5 MB
const TOPLU_YUKLEME_IZINLI_MIME = [
    'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet', // .xlsx
    'application/vnd.ms-excel',                                          // .xls
    'application/zip',                                                   // bazı sunucular .xlsx'i zip olarak tanır
];

// --- Geçerli "İstasyon|Tür" -> sayaç id haritası (+ bildirim e-postası için ek bilgiler) ---
// Şablon artık terfi_okumalari.php'deki gibi İstasyon + Sayaç Türü seçimi kullanıyor
// (ham sayaç kodu yerine), bu yüzden eşleştirme anahtarı da buna göre kuruluyor.
$sayacHarita = [];
$sayacDetay = [];
$turEtiketYerel = ['electricity' => 'Elektrik', 'water' => 'Su'];
$turTersEslesme = ['ELEKTRIK' => 'electricity', 'ELEKTRİK' => 'electricity', 'SU' => 'water'];

$stmtSayaclar = $pdo->query(
    "SELECT m.id, m.meter_code, m.meter_type, m.unit, s.name AS station_name
     FROM meters m JOIN stations s ON s.id = m.station_id
     WHERE m.is_active = 1"
);
foreach ($stmtSayaclar as $r) {
    $anahtar = mb_strtoupper(trim($r['station_name'])) . '|' . $r['meter_type'];
    $sayacHarita[$anahtar] = (int)$r['id'];
    $sayacDetay[(int)$r['id']] = [
        'station_name' => $r['station_name'],
        'meter_type'   => $r['meter_type'],
        'meter_code'   => $r['meter_code'],
        'unit'         => $r['unit'],
    ];
}

// --- Onay bekleyen anomalili satırların kaydedilmesi (kullanıcı seçtiklerini onayladı) ---
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action']) && $_POST['action'] === 'confirm_anomalies') {
    csrf_verify();

    $token = trim($_POST['token'] ?? '');
    $secilenIndeksler = array_map('intval', $_POST['onayli'] ?? []);

    if ($token === '' || !isset($_SESSION['toplu_anomali_bekleyen'][$token])) {
        $hata = 'Onay bekleyen kayıt bulunamadı ya da süresi doldu (' . (int)(TOPLU_ANOMALI_BEKLEME_SANIYE / 60) . ' dakika). Lütfen dosyayı tekrar yükleyin.';
    } else {
        $bekleyenKayit = $_SESSION['toplu_anomali_bekleyen'][$token];
        $kaydedilen = 0;
        $reddedilen = 0;
        $anomaliEmailListesi = [];

        foreach ($bekleyenKayit['satirlar'] as $idx => $satirVeri) {
            if (!in_array($idx, $secilenIndeksler, true)) {
                $reddedilen++; // işareti kaldırılmış - kaydedilmeyecek
                continue;
            }
            try {
                $stmtEkle = $pdo->prepare(
                    "INSERT INTO readings (meter_id, reading_date, value, entered_by, is_anomaly, notes)
                     VALUES (:meter_id, :reading_date, :value, :entered_by, 1, :notes)"
                );
                $stmtEkle->execute([
                    ':meter_id'     => $satirVeri['meter_id'],
                    ':reading_date' => $satirVeri['reading_date'],
                    ':value'        => $satirVeri['value'],
                    ':entered_by'   => $satirVeri['entered_by'],
                    ':notes'        => $satirVeri['notes'] !== '' ? $satirVeri['notes'] : null,
                ]);
                $kaydedilen++;
                $anomaliEmailListesi[] = [
                    'istasyon' => $satirVeri['istasyon'],
                    'tur'      => $satirVeri['tur'],
                    'tarih'    => $satirVeri['reading_date'],
                    'deger'    => $satirVeri['value'],
                    'birim'    => $satirVeri['birim'],
                    'detay'    => $satirVeri['aciklama'],
                ];
            } catch (PDOException $e) {
                // Muhtemelen onay beklerken aynı sayaç/tarih için başka bir kayıt
                // girilmiş - sessizce atla, toplam sayıya "reddedilen" olarak yansır.
                $reddedilen++;
            }
        }

        if (!empty($anomaliEmailListesi)) {
            anomali_email_gonder($anomaliEmailListesi);
        }

        kaydet_log('toplu_yukleme_anomali_onay', sprintf(
            '%s dosyasından onay bekleyen anomalili satırlar: %d kaydedildi, %d kaydedilmedi.',
            $bekleyenKayit['dosya_adi'], $kaydedilen, $reddedilen
        ));

        unset($_SESSION['toplu_anomali_bekleyen'][$token]);

        $basari = "$kaydedilen anomalili satır kaydedildi.";
        if ($reddedilen > 0) {
            $basari .= " $reddedilen satır kaydedilmedi (işareti kaldırılmış ya da bu arada başka bir kayıt girilmiş).";
        }
    }
}

// --- Yeni dosya yükleme / içe aktarma ---
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_FILES['excel_dosya'])) {
    csrf_verify();

    $dosya = $_FILES['excel_dosya'];

    if ($dosya['error'] !== UPLOAD_ERR_OK) {
        $hata = 'Dosya yüklenirken bir hata oluştu.';
    } elseif ($dosya['size'] > TOPLU_YUKLEME_MAX_BOYUT_BYTE) {
        $hata = 'Dosya çok büyük (en fazla 5 MB olmalı).';
    } else {
        $uzanti = strtolower(pathinfo($dosya['name'], PATHINFO_EXTENSION));

        $finfo = finfo_open(FILEINFO_MIME_TYPE);
        $gercekMime = $finfo ? finfo_file($finfo, $dosya['tmp_name']) : false;
        if ($finfo) {
            finfo_close($finfo);
        }

        if (!in_array($uzanti, ['xlsx', 'xls'], true)) {
            $hata = 'Lütfen .xlsx veya .xls uzantılı bir dosya yükleyin.';
        } elseif ($gercekMime === false || !in_array($gercekMime, TOPLU_YUKLEME_IZINLI_MIME, true)) {
            $hata = 'Dosya içeriği geçerli bir Excel dosyasıyla eşleşmiyor. Lütfen dosyayı kontrol edin.';
        } else {
            try {
                $spreadsheet = IOFactory::load($dosya['tmp_name']);
                // Ham değerler okunur (biçimlendirilmemiş): "1.234,50" gibi görünen
                // sayılar sayı olarak gelir. Gerçek Excel tarih hücreleri ise seri
                // numarası olarak geldiğinden YYYY-MM-DD metnine çevrilir.
                $yuklenenSayfa = $spreadsheet->getActiveSheet();
                $satirlar = $yuklenenSayfa->toArray(null, true, false, false);
                foreach ($satirlar as $i => $satir) {
                    if (is_int($satir[0] ?? null) || is_float($satir[0] ?? null)) {
                        if (ExcelTarih::isDateTime($yuklenenSayfa->getCell('A' . ($i + 1)))) {
                            $satirlar[$i][0] = ExcelTarih::excelToDateTimeObject($satir[0])->format('Y-m-d');
                        }
                    }
                }

                // Şablonun artık logo/başlık bloğu (3 satır) + tablo başlığı (1 satır)
                // içermesi nedeniyle, gerçek veri satırları dosyanın en başında değil.
                // "Tarih (YYYY-MM-DD)" başlık hücresini bularak veri başlangıcını
                // otomatik tespit ediyoruz - kullanıcı üstteki satırları silse de
                // (ör. eski format bir dosya yüklese de) makul ölçüde tolere eder.
                $veriBaslangicIndeksi = 0;
                foreach ($satirlar as $i => $satir) {
                    $ilkHucre = trim((string)($satir[0] ?? ''));
                    if (stripos($ilkHucre, 'Tarih') === 0) {
                        $veriBaslangicIndeksi = $i + 1;
                        break;
                    }
                    // Başlık satırı bulunamadıysa (ör. çok eski/elle hazırlanmış
                    // bir dosya), ilk hücresi geçerli bir tarih olan satırdan
                    // itibaren veri kabul edilir.
                    if (gecerli_tarih_mi($ilkHucre)) {
                        $veriBaslangicIndeksi = $i;
                        break;
                    }
                }
                $satirlar = array_slice($satirlar, $veriBaslangicIndeksi, null, true);

                $bugun = date('Y-m-d');
                $bekleyenAnomaliSatirlarYeni = [];

                foreach ($satirlar as $excelSatirNo => $satir) {
                    $satirNo = $excelSatirNo + 1; // Excel 1-indeksli, gösterimde kullanıcı bunu görecek

                    $tarihRaw = trim((string)($satir[0] ?? ''));
                    $istasyonAdi = trim((string)($satir[1] ?? ''));
                    $turRaw = mb_strtoupper(trim((string)($satir[2] ?? '')));
                    $degerRaw = trim((string)($satir[3] ?? ''));
                    // $satir[4] = "Giren" sütunu - bilgi amaçlıdır, dikkate alınmaz.
                    // Kayıt her zaman oturum açan kullanıcı ($girisYapan) adına girilir.
                    $not = trim((string)($satir[5] ?? ''));

                    if ($tarihRaw === '' && $istasyonAdi === '' && $turRaw === '' && $degerRaw === '') {
                        continue; // tamamen boş satır - sessizce atla
                    }

                    if (!isset($turTersEslesme[$turRaw])) {
                        $sonuclar[] = ['satir' => $satirNo, 'durum' => 'hata', 'mesaj' => "Geçersiz sayaç türü: \"$turRaw\" (Elektrik veya Su olmalı)"];
                        continue;
                    }
                    $meterTypeKod = $turTersEslesme[$turRaw];

                    $eslesmeAnahtari = mb_strtoupper($istasyonAdi) . '|' . $meterTypeKod;
                    if (!isset($sayacHarita[$eslesmeAnahtari])) {
                        $sonuclar[] = ['satir' => $satirNo, 'durum' => 'hata', 'mesaj' => "Bu istasyon/tür için aktif sayaç bulunamadı: \"$istasyonAdi\" - \"{$turEtiketYerel[$meterTypeKod]}\""];
                        continue;
                    }
                    $meterId = $sayacHarita[$eslesmeAnahtari];

                    if (!gecerli_tarih_mi($tarihRaw)) {
                        $sonuclar[] = ['satir' => $satirNo, 'durum' => 'hata', 'mesaj' => "Geçersiz tarih: \"$tarihRaw\" (YYYY-MM-DD biçiminde ya da Excel tarih hücresi olmalı)"];
                        continue;
                    }
                    $tarih = $tarihRaw;

                    if ($tarih > $bugun) {
                        $sonuclar[] = ['satir' => $satirNo, 'durum' => 'hata', 'mesaj' => 'Okuma tarihi gelecekte olamaz.'];
                        continue;
                    }

                    if (!is_numeric($degerRaw) || (float)$degerRaw < 0) {
                        $sonuclar[] = ['satir' => $satirNo, 'durum' => 'hata', 'mesaj' => "Geçersiz değer: \"$degerRaw\""];
                        continue;
                    }
                    $deger = (float)$degerRaw;

                    if ($deger > 1000000) {
                        $sonuclar[] = ['satir' => $satirNo, 'durum' => 'hata', 'mesaj' => 'Değer gerçekçi görünmüyor (1.000.000 üzerinde).'];
                        continue;
                    }

                    if (mb_strlen($not) > 255) {
                        $not = mb_substr($not, 0, 255);
                    }

                    // --- Anomali tespiti: terfi_okumalari.php ile ortak, tek yerde
                    // tanımlı anomali_kontrolu_yap() fonksiyonu (includes/hesaplama.php) ---
                    $sonucAnomali = anomali_kontrolu_yap($pdo, $meterId, $tarih, $deger);
                    $anomaliMi = $sonucAnomali['anomali'];
                    $anomaliDetay = $anomaliMi ? $sonucAnomali['aciklama'] : '';

                    if ($anomaliMi) {
                        // terfi_okumalari.php'deki tekil giriş akışıyla tutarlı olması
                        // için hemen kaydedilmez - onay bekleyen listeye eklenir.
                        $detayBilgi = $sayacDetay[$meterId] ?? null;
                        $bekleyenAnomaliSatirlarYeni[] = [
                            'satir_no'     => $satirNo,
                            'meter_id'     => $meterId,
                            'reading_date' => $tarih,
                            'value'        => $deger,
                            'entered_by'   => $girisYapan['full_name'],
                            'notes'        => $not,
                            'aciklama'     => $anomaliDetay,
                            'istasyon'     => $detayBilgi['station_name'] ?? $istasyonAdi,
                            'tur'          => $detayBilgi ? ($turEtiketYerel[$detayBilgi['meter_type']] ?? $detayBilgi['meter_type']) : ($turEtiketYerel[$meterTypeKod] ?? $meterTypeKod),
                            'birim'        => $detayBilgi['unit'] ?? '',
                        ];
                        $sonuclar[] = [
                            'satir' => $satirNo,
                            'durum' => 'anomali_bekliyor',
                            'mesaj' => 'Alışılmadık değer — henüz kaydedilmedi, onay bekliyor. ' . $anomaliDetay,
                        ];
                        continue;
                    }

                    try {
                        $stmtEkle = $pdo->prepare(
                            "INSERT INTO readings (meter_id, reading_date, value, entered_by, is_anomaly, notes)
                             VALUES (:meter_id, :reading_date, :value, :entered_by, 0, :notes)"
                        );
                        $stmtEkle->execute([
                            ':meter_id'     => $meterId,
                            ':reading_date' => $tarih,
                            ':value'        => $deger,
                            ':entered_by'   => $girisYapan['full_name'],
                            ':notes'        => $not !== '' ? $not : null,
                        ]);
                        $sonuclar[] = ['satir' => $satirNo, 'durum' => 'basarili', 'mesaj' => 'Kaydedildi.'];
                    } catch (PDOException $e) {
                        if ($e->getCode() == 23000) {
                            $sonuclar[] = ['satir' => $satirNo, 'durum' => 'hata', 'mesaj' => 'Bu sayaç için bu tarihte zaten bir kayıt var, atlandı.'];
                        } else {
                            $sonuclar[] = ['satir' => $satirNo, 'durum' => 'hata', 'mesaj' => 'Veritabanı hatası, kaydedilemedi.'];
                        }
                    }
                }

                // Anomalili satırlar varsa: onay bekleyen listeye (session) kaydet ve
                // bu istekte kullanıcıya göster.
                if (!empty($bekleyenAnomaliSatirlarYeni)) {
                    $token = bin2hex(random_bytes(12));
                    $_SESSION['toplu_anomali_bekleyen'][$token] = [
                        'zaman'     => time(),
                        'dosya_adi' => $dosya['name'],
                        'satirlar'  => $bekleyenAnomaliSatirlarYeni,
                    ];
                    $bekleyenAnomaliToken = $token;
                    $bekleyenAnomaliSatirlar = $bekleyenAnomaliSatirlarYeni;
                }

                // İşlem logu: tekil sayaç okuması girişi (terfi_okumalari.php) her zaman
                // loglanıyordu, ama toplu yükleme hiç loglanmıyordu — en yüksek hacimli
                // veri girişi yöntemi işlem geçmişinde görünmüyordu. Burada satır satır
                // değil, tek bir özet kayıt olarak loglanır. Anomalili satırlar henüz
                // kaydedilmediği için ayrıca "onay bekliyor" olarak belirtilir; gerçek
                // kayıt anı, onaylandığında ayrı bir log kaydı (toplu_yukleme_anomali_onay)
                // ile tutulur.
                $basariliSayisiLog = count(array_filter($sonuclar, fn($s) => $s['durum'] === 'basarili'));
                $anomaliSayisiLog  = count($bekleyenAnomaliSatirlarYeni);
                $hataliSayisiLog   = count(array_filter($sonuclar, fn($s) => $s['durum'] === 'hata'));
                kaydet_log('toplu_yukleme', sprintf(
                    '%s: %d başarılı, %d anomali (onay bekliyor), %d hatalı/atlandı.',
                    $dosya['name'],
                    $basariliSayisiLog,
                    $anomaliSayisiLog,
                    $hataliSayisiLog
                ));
            } catch (Exception $e) {
                $hata = 'Dosya okunamadı. Excel şablonuna uygun bir dosya yüklediğinizden emin olun.';
            }
        }
    }
}

$basariliSayisi        = count(array_filter($sonuclar, fn($s) => $s['durum'] === 'basarili'));
$anomaliBekliyorSayisi = count(array_filter($sonuclar, fn($s) => $s['durum'] === 'anomali_bekliyor'));
$hataliSayisi           = count(array_filter($sonuclar, fn($s) => $s['durum'] === 'hata'));
?>
<!DOCTYPE html>
<html lang="tr">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <?= pwa_head_html() ?>
    <title>Toplu Yükleme - Enerji Tüketim Analiz Sistemi</title>
    <link rel="stylesheet" href="../assets/style.css">
</head>
<body>
<div class="grid-overlay"></div>
<div class="app-shell">

    <?= eys_sidebar('toplu_yukleme', $girisYapan) ?>

    <main class="main">
        <div class="page-eyebrow">Veri Girişi</div>
        <h1 class="page-title">Toplu Sayaç Okuma Yükleme</h1>

        <?php if ($hata): ?>
            <div class="hata">✘ <?= htmlspecialchars($hata) ?></div>
        <?php endif; ?>
        <?php if ($basari): ?>
            <div class="basari">✔ <?= htmlspecialchars($basari) ?></div>
        <?php endif; ?>

        <?php if ($bekleyenAnomaliToken && !empty($bekleyenAnomaliSatirlar)): ?>
        <div class="panel" style="border-color:var(--accent-warn, #ff8a00);">
            <h2>⚠ <?= count($bekleyenAnomaliSatirlar) ?> satırda alışılmadık değer tespit edildi</h2>
            <p style="margin:0 0 16px; color:var(--text-muted);">
                Bu satırlar henüz kaydedilmedi. Aşağıda listelenen satırları gözden
                geçirin; kaydetmek istemediklerinizin işaretini kaldırıp
                <b>"Seçilenleri Kaydet"</b>e basın. Bu onayı
                <?= (int)(TOPLU_ANOMALI_BEKLEME_SANIYE / 60) ?> dakika içinde
                vermezseniz, dosyayı tekrar yüklemeniz gerekir.
            </p>
            <form method="POST" action="toplu_yukleme.php">
                <?= csrf_field() ?>
                <input type="hidden" name="action" value="confirm_anomalies">
                <input type="hidden" name="token" value="<?= htmlspecialchars($bekleyenAnomaliToken) ?>">
                <table>
                    <tr>
                        <th></th>
                        <th>Excel Satırı</th>
                        <th>İstasyon</th>
                        <th>Tür</th>
                        <th>Tarih</th>
                        <th>Değer</th>
                        <th>Açıklama</th>
                    </tr>
                    <?php foreach ($bekleyenAnomaliSatirlar as $idx => $s): ?>
                    <tr>
                        <td><input type="checkbox" name="onayli[]" value="<?= (int)$idx ?>" checked></td>
                        <td class="mono">#<?= (int)$s['satir_no'] ?></td>
                        <td><?= htmlspecialchars($s['istasyon']) ?></td>
                        <td>
                            <span class="rozet <?= $s['tur'] === 'Elektrik' ? 'rozet-elektrik' : 'rozet-su' ?>">
                                <?= htmlspecialchars($s['tur']) ?>
                            </span>
                        </td>
                        <td class="mono"><?= htmlspecialchars($s['reading_date']) ?></td>
                        <td class="mono"><?= number_format((float)$s['value'], 3, ',', '.') ?> <?= htmlspecialchars($s['birim']) ?></td>
                        <td><?= htmlspecialchars($s['aciklama']) ?></td>
                    </tr>
                    <?php endforeach; ?>
                </table>
                <button type="submit" style="margin-top:14px;">Seçilenleri Kaydet</button>
            </form>
        </div>
        <?php endif; ?>

        <div class="panel">
            <h2>Excel ile Toplu Yükleme</h2>
            <p style="color:var(--text-muted); margin-top:-6px; font-size:0.9rem;">
                Şablonu indirip doldurun, ardından buradan yükleyin. Sütunlar: <b>Tarih (YYYY-MM-DD)</b>,
                <b>İstasyon</b> (açılır listeden seçin), <b>Sayaç Türü</b> (Elektrik/Su),
                <b>Değer</b>, <b>Giren</b> (bilgi amaçlı — sistem her zaman sizin adınızı kullanır),
                <b>Not</b> (opsiyonel). Alışılmadık görünen değerler otomatik kaydedilmez,
                yükleme sonunda onayınıza sunulur.
            </p>
            <a href="toplu_yukleme.php?sablon=1" class="detay" style="display:inline-block; margin-bottom:16px;">⬇ Şablonu İndir</a>

            <form method="POST" action="toplu_yukleme.php" enctype="multipart/form-data">
                <?= csrf_field() ?>
                <label for="excel_dosya">Excel Dosyası (.xlsx) *</label>
                <input type="file" id="excel_dosya" name="excel_dosya" accept=".xlsx,.xls" required>
                <button type="submit">Yükle ve İçe Aktar</button>
            </form>
        </div>

        <?php if (!empty($sonuclar)): ?>
        <div class="panel">
            <h2>Yükleme Sonucu</h2>
            <p style="margin-top:-6px;">
                <span class="durum-etiket durum-etiket--ok"><span class="led led--ok"></span> <?= $basariliSayisi ?> başarılı</span>
                <?php if ($anomaliBekliyorSayisi > 0): ?>
                &nbsp;<span class="durum-etiket durum-etiket--danger"><span class="led led--danger"></span> <?= $anomaliBekliyorSayisi ?> anomali (onay bekliyor)</span>
                <?php endif; ?>
                <?php if ($hataliSayisi > 0): ?>
                &nbsp;<span class="durum-etiket durum-etiket--danger"><span class="led led--danger"></span> <?= $hataliSayisi ?> hatalı/atlandı</span>
                <?php endif; ?>
            </p>
            <table>
                <tr><th>Excel Satırı</th><th>Durum</th><th>Mesaj</th></tr>
                <?php foreach ($sonuclar as $s): ?>
                <tr>
                    <td class="mono">#<?= $s['satir'] ?></td>
                    <td>
                        <?php if ($s['durum'] === 'basarili'): ?>
                            <span class="aktif"><span class="led led--ok"></span> Başarılı</span>
                        <?php elseif ($s['durum'] === 'anomali_bekliyor'): ?>
                            <span class="durum-etiket durum-etiket--danger" title="Henüz kaydedilmedi"><span class="led led--danger"></span> Onay Bekliyor</span>
                        <?php else: ?>
                            <span class="pasif"><span class="led led--danger"></span> Hata</span>
                        <?php endif; ?>
                    </td>
                    <td><?= htmlspecialchars($s['mesaj']) ?></td>
                </tr>
                <?php endforeach; ?>
            </table>
        </div>
        <?php endif; ?>
    </main>
</div>
</body>
</html>