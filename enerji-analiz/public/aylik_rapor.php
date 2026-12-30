<?php
/**
 * aylik_rapor.php
 * Aylık özet raporu - önizleme, PDF/Excel indirme ve manuel e-posta gönderme - FAZ 7 (gelişmiş raporlama).
 * FAZ 7 (devam): sidebar includes/sidebar.php'ye taşındı.
 * FAZ 8 (devam): Excel'e aktar eklendi (export_karsilastirma.php ile aynı yaklaşım).
 * FAZ 8 (devam 2): PDF ve Excel çıktılarına kurum logosu eklendi (bkz. includes/logo.php).
 * Gerçek "otomatik" (zamanlanmış) gönderim için cron/aylik_ozet_cron.php kullanılır;
 * bu sayfa yöneticinin raporu istediği an görüntülemesi/indirmesi/test etmesi içindir.
 */

require_once __DIR__ . '/../includes/config.php';
require_once __DIR__ . '/../includes/pwa.php';
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/csrf.php';
require_role(['yonetici']);
require_once __DIR__ . '/../includes/rapor.php';
require_once __DIR__ . '/../includes/sidebar.php';
require_once __DIR__ . '/../includes/logo.php';
require_once __DIR__ . '/../vendor/autoload.php';

use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
use PhpOffice\PhpSpreadsheet\Style\Alignment;
use PhpOffice\PhpSpreadsheet\Style\Fill;

$girisYapan = current_user();

// --- Seçilen dönem (varsayılan: geçen ay) ---
$simdi = new DateTime('first day of last month');
$yil = (int)($_GET['yil'] ?? $simdi->format('Y'));
$ay  = (int)($_GET['ay'] ?? $simdi->format('n'));
if ($ay < 1 || $ay > 12) {
    $ay = (int)$simdi->format('n');
}
if ($yil < 2020 || $yil > (int)date('Y') + 1) {
    $yil = (int)$simdi->format('Y');
}

$veri = aylik_ozet_verisi($pdo, $yil, $ay);

// --- PDF indirme (?indir=1) — herhangi bir HTML çıktısından önce olmalı ---
if (isset($_GET['indir'])) {
    $pdfBinary = aylik_ozet_pdf_olustur($veri);
    $dosyaAdi = sprintf('aylik_rapor_%04d_%02d.pdf', $yil, $ay);
    header('Content-Type: application/pdf');
    header('Content-Disposition: attachment;filename="' . $dosyaAdi . '"');
    header('Cache-Control: max-age=0');
    echo $pdfBinary;
    exit;
}

// --- Excel indirme (?excel=1) — FAZ 8 (devam) — herhangi bir HTML çıktısından önce olmalı ---
if (isset($_GET['excel'])) {
   $spreadsheet = new Spreadsheet();
    $sheet = $spreadsheet->getActiveSheet();
    $sheet->setTitle('Aylık Rapor');

    $headerRow = eys_excel_baslik_ekle($sheet, 'Aylık Özet Raporu', sprintf('%s %d', $veri['ay_adi'], $veri['yil']), 'H');

    $basliklar = ['#', 'İstasyon', 'Bölge', 'Elektrik (kWh)', 'Su (m³)', 'Verimlilik (kWh/m³)', 'Hedef (kWh/m³)', 'Hedeften Sapma (%)'];
    $sheet->fromArray($basliklar, null, "A{$headerRow}");
    $sheet->getStyle("A{$headerRow}:H{$headerRow}")->getFont()->setBold(true);
    $sheet->getStyle("A{$headerRow}:H{$headerRow}")->getFill()
        ->setFillType(Fill::FILL_SOLID)
        ->getStartColor()->setRGB('0D2E7A');
    $sheet->getStyle("A{$headerRow}:H{$headerRow}")->getFont()->getColor()->setRGB('FFFFFF');
    $sheet->getStyle("A{$headerRow}:H{$headerRow}")->getAlignment()->setHorizontal(Alignment::HORIZONTAL_CENTER);

    $satir = $headerRow + 1;
    foreach ($veri['sirali_liste'] as $i => $s) {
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

    foreach (range('A', 'H') as $kolon) {
        $sheet->getColumnDimension($kolon)->setAutoSize(true);
    }

    // Dönem + genel toplamlar bilgisini alta ekle.
    $satir++;
    $sheet->setCellValue("A{$satir}", sprintf('Dönem: %s %d', $veri['ay_adi'], $veri['yil']));
    $sheet->mergeCells("A{$satir}:H{$satir}");
    $sheet->getStyle("A{$satir}")->getFont()->setItalic(true);
    $satir++;
    $genelSatirMetin = sprintf(
        'Toplam Elektrik: %s kWh  |  Toplam Su: %s m³  |  Anomali: %d kayıt',
        number_format($veri['genel_kwh'], 1, ',', '.'),
        number_format($veri['genel_m3'], 1, ',', '.'),
        $veri['anomali_sayisi']
    );
    if ($veri['guncel_fiyat'] !== null) {
        $genelSatirMetin .= sprintf('  |  Toplam Maliyet: %s TL', number_format($veri['genel_maliyet'], 0, ',', '.'));
    }
    $sheet->setCellValue("A{$satir}", $genelSatirMetin);
    $sheet->mergeCells("A{$satir}:H{$satir}");
    $sheet->getStyle("A{$satir}")->getFont()->setItalic(true);

    $dosyaAdi = sprintf('aylik_rapor_%04d_%02d.xlsx', $yil, $ay);

    header('Content-Type: application/vnd.openxmlformats-officedocument.spreadsheetml.sheet');
    header('Content-Disposition: attachment;filename="' . $dosyaAdi . '"');
    header('Cache-Control: max-age=0');

    $writer = new Xlsx($spreadsheet);
    $writer->save('php://output');
    exit;
}

$hata = '';
$basari = '';

// --- Otomatik gönderim ayarlarını kaydet - FAZ 8 (bildirim otomasyonu) ---
$otomasyonBasari = '';
$otomasyonHata = '';
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action']) && $_POST['action'] === 'update_otomasyon_ayarlari') {
    csrf_verify();

    $aktif = isset($_POST['otomatik_aktif']) ? 1 : 0;
    $gonderimGunuRaw = trim($_POST['gonderim_gunu'] ?? '1');
    $gonderimGunu = ctype_digit($gonderimGunuRaw) ? (int)$gonderimGunuRaw : 1;
    $aliciListesiRaw = trim($_POST['alici_listesi'] ?? '');

    if ($gonderimGunu < 1 || $gonderimGunu > 28) {
        $otomasyonHata = 'Gönderim günü 1 ile 28 arasında olmalı (bazı aylarda 29-31 olmayabilir).';
    } else {
        // Alıcı listesini doğrula - virgülle ayrılmış, her biri geçerli e-posta olmalı
        $aliciListesiTemiz = [];
        $gecersizAdresVarMi = false;
        if ($aliciListesiRaw !== '') {
            foreach (array_map('trim', explode(',', $aliciListesiRaw)) as $adres) {
                if ($adres === '') continue;
                if (!filter_var($adres, FILTER_VALIDATE_EMAIL)) {
                    $gecersizAdresVarMi = true;
                    break;
                }
                $aliciListesiTemiz[] = $adres;
            }
        }

        if ($gecersizAdresVarMi) {
            $otomasyonHata = 'Alıcı listesindeki e-posta adreslerinden biri geçersiz. Virgülle ayırarak yazın.';
        } else {
            $stmt = $pdo->prepare(
                "INSERT INTO bildirim_ayarlari (id, aylik_rapor_otomatik_aktif, aylik_rapor_gonderim_gunu, aylik_rapor_alici_listesi)
                 VALUES (1, :aktif, :gun, :liste)
                 ON DUPLICATE KEY UPDATE
                    aylik_rapor_otomatik_aktif = :aktif2,
                    aylik_rapor_gonderim_gunu = :gun2,
                    aylik_rapor_alici_listesi = :liste2"
            );
            $listeDeger = !empty($aliciListesiTemiz) ? implode(',', $aliciListesiTemiz) : null;
            $stmt->execute([
                ':aktif' => $aktif, ':gun' => $gonderimGunu, ':liste' => $listeDeger,
                ':aktif2' => $aktif, ':gun2' => $gonderimGunu, ':liste2' => $listeDeger,
            ]);
            $otomasyonBasari = 'Otomatik gönderim ayarları kaydedildi.';
            kaydet_log('bildirim_ayarlari_guncelle', sprintf(
                'Aylık rapor otomasyonu: %s, gönderim günü: %d, özel alıcı: %s',
                $aktif ? 'aktif' : 'pasif', $gonderimGunu, $listeDeger ?? '(.env varsayılanı)'
            ));
        }
    }
}

// --- Mevcut otomasyon ayarlarını oku (form ön-doldurma için) ---
$otomasyonAyarlari = $pdo->query("SELECT * FROM bildirim_ayarlari WHERE id = 1")->fetch();
if (!$otomasyonAyarlari) {
    // Migration henüz çalıştırılmadıysa varsayılan değerlerle devam et,
    // sayfa çökmesin.
    $otomasyonAyarlari = [
        'aylik_rapor_otomatik_aktif' => 1,
        'aylik_rapor_gonderim_gunu'  => 1,
        'aylik_rapor_alici_listesi'  => null,
    ];
}

// --- Manuel e-posta gönderimi (test / anlık ihtiyaç için) ---
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action']) && $_POST['action'] === 'send_email') {
    csrf_verify();

    $pdfBinary = aylik_ozet_pdf_olustur($veri);
    $sonuc = aylik_ozet_email_gonder($veri, $pdfBinary);
if ($sonuc === 'gonderildi') {
    $basari = sprintf('%s %d raporu e-posta ile gönderildi.', $veri['ay_adi'], $veri['yil']);
    $donemEtiketi = sprintf('[%04d-%02d]', $yil, $ay);
    kaydet_log('aylik_rapor_gonder', sprintf('%s %s %d raporu manuel olarak gönderim: gonderildi', $donemEtiketi, $veri['ay_adi'], $veri['yil']));
}
     elseif ($sonuc === 'atlandi') {
        $hata = 'E-posta ayarları (.env dosyasında SMTP_HOST / ANOMALI_BILDIRIM_EMAIL) tanımlı değil, gönderim atlandı.';
    } else {
        $hata = 'E-posta gönderilirken bir hata oluştu. SMTP bilgilerini kontrol edin.';
    }
}

$turEtiket = ['electricity' => 'Elektrik', 'water' => 'Su'];

// --- Seçim formu için yıl/ay listeleri ---
$yilListesi = range((int)date('Y'), (int)date('Y') - 3);
$ayListesi = AY_ADLARI_TR;
?>
<!DOCTYPE html>
<html lang="tr">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <?= pwa_head_html() ?>
    <title>Aylık Rapor - Enerji Tüketim Analiz Sistemi</title>
    <link rel="stylesheet" href="../assets/style.css">
</head>
<body>
<div class="grid-overlay"></div>
<div class="app-shell">

<?= eys_sidebar('aylik_rapor', $girisYapan) ?>

    <main class="main">
        <div class="page-eyebrow">Raporlama</div>
        <h1 class="page-title">Aylık Özet Raporu</h1>

        <?php if ($hata): ?>
            <div class="hata">✘ <?= htmlspecialchars($hata) ?></div>
        <?php endif; ?>
        <?php if ($basari): ?>
            <div class="basari">✔ <?= htmlspecialchars($basari) ?></div>
        <?php endif; ?>

        <div class="panel">
            <h2>Dönem Seç</h2>
            <form method="GET" action="aylik_rapor.php" style="display:flex; flex-wrap:wrap; gap:12px; align-items:flex-end;">
                <div>
                    <label for="ay">Ay</label>
                    <select id="ay" name="ay">
                        <?php foreach ($ayListesi as $ayNo => $ayAdi): ?>
                            <option value="<?= $ayNo ?>" <?= $ay === $ayNo ? 'selected' : '' ?>><?= $ayAdi ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div>
                    <label for="yil">Yıl</label>
                    <select id="yil" name="yil">
                        <?php foreach ($yilListesi as $y): ?>
                            <option value="<?= $y ?>" <?= $yil === $y ? 'selected' : '' ?>><?= $y ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div>
                    <button type="submit">Göster</button>
                </div>
            </form>
            <?php if (!$veri['ay_tamamlandi']): ?>
                <p style="color:var(--text-muted); margin-top:10px; font-size:0.85rem;">
                    Not: seçilen ay henüz tamamlanmadı — rapor <?= htmlspecialchars($veri['bitis']) ?> tarihine kadarki verilere göre hesaplandı.
                </p>
            <?php endif; ?>
        </div>

        <div class="panel">
            <h2><?= htmlspecialchars($veri['ay_adi']) ?> <?= $veri['yil'] ?> Özeti</h2>
            <p style="margin-top:-6px;">
                <a href="aylik_rapor.php?yil=<?= $yil ?>&ay=<?= $ay ?>&indir=1" class="detay">⬇ PDF İndir</a>
                <span style="color:var(--text-muted); margin:0 8px;">|</span>
                <a href="aylik_rapor.php?yil=<?= $yil ?>&ay=<?= $ay ?>&excel=1" class="detay">⬇ Excel'e Aktar</a>
            </p>

            <div class="meter-grid">
                <div class="meter-card meter-card--elektrik">
                    <div class="meter-card__label">Toplam Elektrik</div>
                    <div class="meter-card__value"><?= number_format($veri['genel_kwh'], 0, ',', '.') ?><span class="unit">kWh</span></div>
                </div>
                <div class="meter-card meter-card--su">
                    <div class="meter-card__label">Toplam Su</div>
                    <div class="meter-card__value"><?= number_format($veri['genel_m3'], 0, ',', '.') ?><span class="unit">m³</span></div>
                </div>
                <div class="meter-card <?= $veri['anomali_sayisi'] > 0 ? 'meter-card--danger' : 'meter-card--ok' ?>">
                    <div class="meter-card__label">Anomali</div>
                    <div class="meter-card__value"><?= $veri['anomali_sayisi'] ?><span class="unit">kayıt</span></div>
                </div>
                <?php if ($veri['guncel_fiyat'] !== null): ?>
                <div class="meter-card meter-card--ok">
                    <div class="meter-card__label">Toplam Maliyet</div>
                    <div class="meter-card__value"><?= number_format($veri['genel_maliyet'], 0, ',', '.') ?><span class="unit">TL</span></div>
                </div>
                <?php endif; ?>
            </div>

            <table>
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
                <?php foreach ($veri['sirali_liste'] as $i => $s): ?>
                <tr>
                    <td class="mono">#<?= $i + 1 ?></td>
                    <td><?= htmlspecialchars($s['name']) ?></td>
                    <td><?= htmlspecialchars($s['region'] ?? '-') ?></td>
                    <td class="mono"><?= number_format($s['kwh'], 1, ',', '.') ?></td>
                    <td class="mono"><?= number_format($s['m3'], 1, ',', '.') ?></td>
                    <td class="mono"><?= $s['verimlilik'] !== null ? number_format($s['verimlilik'], 3, ',', '.') : '-' ?></td>
                    <td class="mono"><?= $s['hedef'] !== null ? number_format($s['hedef'], 3, ',', '.') : '-' ?></td>
                    <td>
                        <?php if ($s['sapma'] !== null): ?>
                            <span class="durum-etiket durum-etiket--<?= $s['sapma'] > 0 ? 'danger' : 'ok' ?>">
                                <span class="led <?= $s['sapma'] > 0 ? 'led--danger' : 'led--ok' ?>"></span>
                                <?= $s['sapma'] > 0 ? '+' : '' ?><?= number_format($s['sapma'], 1, ',', '.') ?>%
                            </span>
                        <?php else: ?>
                            -
                        <?php endif; ?>
                    </td>
                </tr>
                <?php endforeach; ?>
            </table>
        </div>

        <div class="panel">
            <h2>Otomatik Gönderim Ayarları</h2>
            <p style="color:var(--text-muted); margin-top:-6px; font-size:0.9rem;">
                Her ay otomatik olarak gönderilecek özet rapor için zamanlama ve alıcı listesini buradan yönetin.
                Sunucu tarafında Görev Zamanlayıcı'nın <b>her gün</b> çalışacak şekilde ayarlı olması yeterli —
                script burada belirlediğiniz güne geldiğinde gönderim yapar, aksi halde sessizce bekler.
            </p>
            <?php if ($otomasyonHata): ?>
                <div class="hata">✘ <?= htmlspecialchars($otomasyonHata) ?></div>
            <?php endif; ?>
            <?php if ($otomasyonBasari): ?>
                <div class="basari">✔ <?= htmlspecialchars($otomasyonBasari) ?></div>
            <?php endif; ?>
            <form method="POST" action="aylik_rapor.php?yil=<?= $yil ?>&ay=<?= $ay ?>">
                <?= csrf_field() ?>
                <input type="hidden" name="action" value="update_otomasyon_ayarlari">

                <label style="display:flex; align-items:center; gap:8px; font-weight:400;">
                    <input type="checkbox" name="otomatik_aktif" value="1" style="width:auto;"
                           <?= $otomasyonAyarlari['aylik_rapor_otomatik_aktif'] ? 'checked' : '' ?>>
                    Otomatik aylık rapor gönderimi aktif
                </label>

                <label for="gonderim_gunu">Ayın Kaçında Gönderilsin</label>
                <input type="number" id="gonderim_gunu" name="gonderim_gunu" min="1" max="28"
                       value="<?= (int)$otomasyonAyarlari['aylik_rapor_gonderim_gunu'] ?>">

                <label for="alici_listesi">Özel Alıcı Listesi <span style="font-weight:400; color:var(--text-muted);">(opsiyonel — boş bırakılırsa .env dosyasındaki ANOMALI_BILDIRIM_EMAIL kullanılır)</span></label>
                <input type="text" id="alici_listesi" name="alici_listesi" placeholder="ornek1@eposta.com, ornek2@eposta.com"
                       value="<?= htmlspecialchars($otomasyonAyarlari['aylik_rapor_alici_listesi'] ?? '') ?>">

                <button type="submit">Ayarları Kaydet</button>
            </form>
        </div>

        <div class="panel">
            <h2>E-posta ile Gönder</h2>
            <p style="color:var(--text-muted); margin-top:-6px; font-size:0.9rem;">
                Bu raporu, .env dosyasındaki <code>ANOMALI_BILDIRIM_EMAIL</code> listesindeki (veya yukarıda
                tanımlanmışsa özel listedeki) adreslere PDF eki olarak hemen gönderir. Otomatik/zamanlanmış
                gönderim için yukarıdaki "Otomatik Gönderim Ayarları" panelini kullanın.
            </p>
            <form method="POST" action="aylik_rapor.php?yil=<?= $yil ?>&ay=<?= $ay ?>">
                <?= csrf_field() ?>
                <input type="hidden" name="action" value="send_email">
                <button type="submit">✉ Şimdi E-postayla Gönder</button>
            </form>
        </div>
    </main>
</div>
</body>
</html>