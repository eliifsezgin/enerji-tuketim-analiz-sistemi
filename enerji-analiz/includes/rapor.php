<?php
/**
 * rapor.php
 * Aylık özet raporu - veri toplama, PDF üretme ve e-posta gönderme - FAZ 7 (gelişmiş raporlama).
 * aylik_rapor.php (manuel görüntüleme/indirme/gönderme) ve cron/aylik_ozet_cron.php
 * (zamanlanmış otomatik gönderim) tarafından ortak kullanılır.
 *
 * Bu dosya kendi başına config.php'ye bağımlı değildir (fonksiyonlara $pdo
 * parametre olarak geçilir) — hesaplama.php'nin yanına, aynı prensiple yazıldı.
 * FAZ 8 (devam): PDF başlığı ortak eys_pdf_header_html() ile üretiliyor (bkz. logo.php).
 */

require_once __DIR__ . '/../vendor/autoload.php';
require_once __DIR__ . '/hesaplama.php';
require_once __DIR__ . '/logo.php';

use Dompdf\Dompdf;
use Dompdf\Options;
use PHPMailer\PHPMailer\PHPMailer;
use PHPMailer\PHPMailer\Exception as PHPMailerException;

const AY_ADLARI_TR = [
    1 => 'Ocak', 2 => 'Şubat', 3 => 'Mart', 4 => 'Nisan', 5 => 'Mayıs', 6 => 'Haziran',
    7 => 'Temmuz', 8 => 'Ağustos', 9 => 'Eylül', 10 => 'Ekim', 11 => 'Kasım', 12 => 'Aralık',
];

/**
 * Verilen yıl/ay için tüm rapor verisini tek seferde toplar. Ay henüz bitmediyse
 * (örn. cari ay için önizleme istenirse) bitiş tarihi bugünle sınırlanır.
 */
function aylik_ozet_verisi(PDO $pdo, int $yil, int $ay): array {
    $baslangic = sprintf('%04d-%02d-01', $yil, $ay);
    $bitis = date('Y-m-t', strtotime($baslangic));
    $bugun = date('Y-m-d');
    if ($bitis > $bugun) {
        $bitis = $bugun;
    }

    $ozet = istasyon_tuketim_ozeti($pdo, $baslangic, $bitis, true);
    $ozet = donem_fiyati_ekle($pdo, $ozet, $baslangic, $bitis);
    $hedefMap = donem_hedef_map($pdo, $baslangic, $bitis);
    $siraliListe = verimlilige_gore_sirala(verimlilik_ekle($ozet, $hedefMap));

    $genelKwh = array_sum(array_column($ozet, 'toplam_kwh'));
    $genelM3  = array_sum(array_column($ozet, 'toplam_m3'));

    $stmtAnomali = $pdo->prepare(
        "SELECT COUNT(*) FROM readings WHERE is_anomaly = 1 AND reading_date BETWEEN :b AND :bt"
    );
    $stmtAnomali->execute([':b' => $baslangic, ':bt' => $bitis]);
    $anomaliSayisi = (int)$stmtAnomali->fetchColumn();

    $guncelFiyat = guncel_birim_fiyat($pdo);
    $maliyetSonuc = maliyet_satirlari_olustur($ozet, $hedefMap, $guncelFiyat);

    return [
        'yil'            => $yil,
        'ay'             => $ay,
        'ay_adi'         => AY_ADLARI_TR[$ay] ?? (string)$ay,
        'baslangic'      => $baslangic,
        'bitis'          => $bitis,
        'ay_tamamlandi'  => $bitis === date('Y-m-t', strtotime($baslangic)),
        'sirali_liste'   => $siraliListe,
        'genel_kwh'      => $genelKwh,
        'genel_m3'       => $genelM3,
        'anomali_sayisi' => $anomaliSayisi,
        'guncel_fiyat'   => $guncelFiyat,
        'genel_maliyet'  => $maliyetSonuc['genel_maliyet'],
        'genel_tasarruf' => $maliyetSonuc['genel_tasarruf'],
    ];
}

/**
 * aylik_ozet_verisi() çıktısından PDF'e dönüştürülecek HTML gövdesini üretir.
 */
function aylik_ozet_html_olustur(array $veri): string {
    $satirlarHtml = '';
    foreach ($veri['sirali_liste'] as $i => $s) {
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

    $maliyetSatiri = $veri['guncel_fiyat'] !== null
        ? sprintf(
            '<p><b>Toplam Maliyet:</b> %s TL &nbsp;|&nbsp; <b>Hedefe Ulaşılsa Potansiyel Tasarruf:</b> %s TL</p>',
            number_format($veri['genel_maliyet'], 0, ',', '.'),
            number_format($veri['genel_tasarruf'], 0, ',', '.')
        )
        : '<p style="color:#888;">Maliyet hesabı için birim fiyat tanımlanmamış.</p>';

    $olusturmaTarihi = date('d.m.Y H:i');
    $donemMetin = $veri['ay_tamamlandi']
        ? sprintf('%s %d — tam ay', AY_ADLARI_TR[$veri['ay']] ?? $veri['ay'], $veri['yil'])
        : sprintf('%s %d — %s tarihine kadar (ay devam ediyor)', AY_ADLARI_TR[$veri['ay']] ?? $veri['ay'], $veri['yil'], $veri['bitis']);
    $genelKwhMetin = number_format($veri['genel_kwh'], 0, ',', '.');
    $genelM3Metin  = number_format($veri['genel_m3'], 0, ',', '.');
    $anomaliSayisiMetin = (string)$veri['anomali_sayisi'];

    $baslikHtml = eys_pdf_header_html('Aylık Özet Raporu', $donemMetin . '  •  Oluşturulma: ' . $olusturmaTarihi);

    return <<<HTML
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
        .ozet-kutu { background:#f2f6ff; border:1px solid #d3e0f7; border-radius:6px; padding:10px 14px; margin-bottom:14px; }
        .ozet-kutu p { margin: 3px 0; }
        table.veri { width: 100%; border-collapse: collapse; margin-top: 10px; }
        th { background-color: #0d2e7a; color: #ffffff; padding: 6px; text-align: left; font-size: 9px; }
        td { padding: 6px; border-bottom: 1px solid #dddddd; font-size: 9px; }
        .sayi { text-align: right; }
        .footer { margin-top: 20px; color: #999; font-size: 8px; }
    </style>
    </head>
    <body>
        {$baslikHtml}

        <div class="ozet-kutu">
            <p><b>Toplam Elektrik:</b> {$genelKwhMetin} kWh &nbsp;|&nbsp; <b>Toplam Su:</b> {$genelM3Metin} m³</p>
            <p><b>Anomali Olarak İşaretlenen Okuma:</b> {$anomaliSayisiMetin} kayıt</p>
            {$maliyetSatiri}
        </div>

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
}

/**
 * aylik_ozet_verisi() çıktısını Dompdf ile PDF'e çevirir, ham PDF baytlarını döner
 * (indirme için stream, e-posta eki için addStringAttachment ile kullanılabilir).
 */
function aylik_ozet_pdf_olustur(array $veri): string {
    $html = aylik_ozet_html_olustur($veri);

    $options = new Options();
    $options->set('defaultFont', 'DejaVu Sans');
    $options->set('isRemoteEnabled', false);

    $dompdf = new Dompdf($options);
    $dompdf->loadHtml($html);
    $dompdf->setPaper('A4', 'landscape');
    $dompdf->render();

    return $dompdf->output();
}

/**
 * PDF'i e-posta eki olarak ANOMALI_BILDIRIM_EMAIL listesine gönderir (aynı
 * yönetici alıcı listesi anomali bildirimleriyle paylaşılır — ayrı bir alıcı
 * listesi gerekirse .env'e yeni bir değişken eklenip burada okunabilir).
 *
 * @return string 'gonderildi' | 'atlandi' (SMTP/alıcı tanımlı değil) | 'basarisiz'
 */
function aylik_ozet_email_gonder(array $veri, string $pdfBinary): string {
    if (SMTP_HOST === '' || ANOMALI_BILDIRIM_EMAIL === '') {
        return 'atlandi';
    }

    $aliciListesi = array_filter(array_map('trim', explode(',', ANOMALI_BILDIRIM_EMAIL)));
    if (empty($aliciListesi)) {
        return 'atlandi';
    }

    $baslik = sprintf('📊 Aylık Özet Raporu — %s %d — Enerji Tüketim Analiz Sistemi', $veri['ay_adi'], $veri['yil']);
    $dosyaAdi = sprintf('aylik_rapor_%04d_%02d.pdf', $veri['yil'], $veri['ay']);

    $govde = sprintf(
        '<div style="font-family:Arial,sans-serif;font-size:14px;color:#222;">
            <h2 style="color:#0d2e7a;">%s</h2>
            <p>%s %d dönemine ait özet rapor ekte PDF olarak yer almaktadır.</p>
            <p>Toplam elektrik: <b>%s kWh</b> — Toplam su: <b>%s m³</b> — Anomali işaretli kayıt: <b>%d</b></p>
            <p style="color:#888;font-size:12px;margin-top:16px;">Bu e-posta Enerji Tüketim Analiz Sistemi tarafından otomatik olarak gönderilmiştir.</p>
        </div>',
        htmlspecialchars($baslik),
        htmlspecialchars($veri['ay_adi']), $veri['yil'],
        number_format($veri['genel_kwh'], 0, ',', '.'),
        number_format($veri['genel_m3'], 0, ',', '.'),
        $veri['anomali_sayisi']
    );

    try {
        $mail = new PHPMailer(true);
        $mail->isSMTP();
        $mail->Host       = SMTP_HOST;
        $mail->Port       = SMTP_PORT;
        $mail->SMTPAuth   = true;
        $mail->Username   = SMTP_USER;
        $mail->Password   = SMTP_PASS;
        $mail->SMTPSecure = ($mail->Port === 465) ? 'ssl' : 'tls';
        $mail->CharSet    = 'UTF-8';

        $mail->setFrom(SMTP_FROM_EMAIL, SMTP_FROM_NAME);
        foreach ($aliciListesi as $adres) {
            $mail->addAddress($adres);
        }

        $mail->addStringAttachment($pdfBinary, $dosyaAdi, 'base64', 'application/pdf');

        $mail->isHTML(true);
        $mail->Subject = $baslik;
        $mail->Body    = $govde;

        $mail->send();
        return 'gonderildi';
    } catch (PHPMailerException|\Throwable $e) {
        return 'basarisiz';
    }
}