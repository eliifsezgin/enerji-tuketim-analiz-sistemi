<?php
/**
 * bildirim.php
 * Anomali tespit edildiğinde yöneticilere e-posta bildirimi - FAZ 7
 * SMTP ayarları .env dosyasından okunur (bkz. config.php). SMTP_HOST boşsa
 * veya ANOMALI_BILDIRIM_EMAIL tanımlı değilse gönderim sessizce atlanır —
 * e-posta yapılandırılmamış olması ana işlevi (okuma kaydı) asla bozmamalı.
 * FAZ 9: davet_email_gonder() eklendi (davet sistemi); ayrıca daha önce bu
 * dosyada _eys_email_gonder()'ın üstündeki yorum bloğunun açılışı (/**)
 * eksik kopyalanmıştı — bu, PHP'nin dosyayı parse edememesine (fatal error)
 * yol açıyordu. Düzeltildi.
 */

require_once __DIR__ . '/../vendor/autoload.php';

use PHPMailer\PHPMailer\PHPMailer;
use PHPMailer\PHPMailer\Exception as PHPMailerException;

/**
 * Bir veya birden fazla anomali kaydı için tek bir özet e-posta gönderir.
 *
 * @param array $anomaliler Her biri şu anahtarları içeren dizi listesi:
 *                           'istasyon', 'tur' (Elektrik/Su), 'tarih', 'deger', 'birim', 'detay'
 */
function anomali_email_gonder(array $anomaliler): void {
    if (empty($anomaliler)) {
        return;
    }
    if (SMTP_HOST === '' || ANOMALI_BILDIRIM_EMAIL === '') {
        // E-posta yapılandırılmamış — sessizce atla, ana akışı etkileme.
        return;
    }

    $aliciListesi = array_filter(array_map('trim', explode(',', ANOMALI_BILDIRIM_EMAIL)));
    if (empty($aliciListesi)) {
        return;
    }

    $satirlarHtml = '';
    foreach ($anomaliler as $a) {
        $satirlarHtml .= sprintf(
            '<tr><td style="padding:6px 10px;border-bottom:1px solid #ddd;">%s</td>'
            . '<td style="padding:6px 10px;border-bottom:1px solid #ddd;">%s</td>'
            . '<td style="padding:6px 10px;border-bottom:1px solid #ddd;">%s</td>'
            . '<td style="padding:6px 10px;border-bottom:1px solid #ddd;">%s %s</td>'
            . '<td style="padding:6px 10px;border-bottom:1px solid #ddd;color:#555;">%s</td></tr>',
            htmlspecialchars($a['istasyon'] ?? '-'),
            htmlspecialchars($a['tur'] ?? '-'),
            htmlspecialchars($a['tarih'] ?? '-'),
            htmlspecialchars((string)($a['deger'] ?? '-')),
            htmlspecialchars($a['birim'] ?? ''),
            htmlspecialchars($a['detay'] ?? '')
        );
    }

    $baslik = count($anomaliler) === 1
        ? '⚠ Anomali Tespit Edildi — Enerji Tüketim Analiz Sistemi'
        : sprintf('⚠ %d Anomali Tespit Edildi — Enerji Tüketim Analiz Sistemi', count($anomaliler));

    $govde = <<<HTML
    <div style="font-family:Arial,sans-serif;font-size:14px;color:#222;">
        <h2 style="color:#0d2e7a;">{$baslik}</h2>
        <p>Aşağıdaki sayaç okuma(ları) geçmiş ortalamadan belirgin şekilde sapma gösterdiği için anomali olarak işaretlendi:</p>
        <table style="border-collapse:collapse;width:100%;max-width:700px;">
            <tr style="background:#0d2e7a;color:#fff;">
                <th style="padding:6px 10px;text-align:left;">İstasyon</th>
                <th style="padding:6px 10px;text-align:left;">Sayaç Türü</th>
                <th style="padding:6px 10px;text-align:left;">Tarih</th>
                <th style="padding:6px 10px;text-align:left;">Değer</th>
                <th style="padding:6px 10px;text-align:left;">Detay</th>
            </tr>
            {$satirlarHtml}
        </table>
        <p style="color:#888;font-size:12px;margin-top:16px;">
            Bu e-posta Enerji Tüketim Analiz Sistemi tarafından otomatik olarak gönderilmiştir.
        </p>
    </div>
    HTML;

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

        $mail->isHTML(true);
        $mail->Subject = $baslik;
        $mail->Body    = $govde;

        $mail->send();
    } catch (PHPMailerException|\Throwable $e) {
        // E-posta gönderimi başarısız olsa bile okuma kaydı zaten yapıldı —
        // ana işlemi asla bozma, sessizce geç. İstenirse burada kaydet_log()
        // ile bir 'email_failed' log kaydı da düşülebilir.
    }
}

/**
 * Seçilen tarih aralığında hiç veri girişi yapılmamış istasyonlar için, o
 * istasyonlara atanmış sorumlulara (istasyon_sorumlulari tablosu üzerinden)
 * kişiselleştirilmiş bir hatırlatma e-postası gönderir - FAZ 8.
 *
 * Bir kullanıcı birden fazla istasyondan sorumluysa, tek bir e-postada tüm
 * istasyonları listelenir (istasyon başına ayrı e-posta atılmaz).
 *
 * Herhangi bir sorumlusu olmayan istasyonlar varsa, bunlar ayrı bir özet
 * e-postayla ANOMALI_BILDIRIM_EMAIL listesine (mevcut genel bildirim adresi)
 * gönderilir — hiçbir eksik veri sessizce gözden kaçmasın diye.
 *
 * @param PDO   $pdo
 * @param array $istasyonlar   Veri girişi olmayan istasyonlar: her biri
 *                              ['id' => int, 'name' => string] içeren dizi.
 * @param string $baslangic    Aralık başlangıcı (Y-m-d)
 * @param string $bitis        Aralık bitişi (Y-m-d)
 * @return array{gonderilen_kisi: int, sorumlusuz_istasyon: int} gönderim özeti
 */
function eksik_veri_bildirimi_gonder(PDO $pdo, array $istasyonlar, string $baslangic, string $bitis): array {
    $ozet = ['gonderilen_kisi' => 0, 'sorumlusuz_istasyon' => 0];

    if (empty($istasyonlar) || SMTP_HOST === '') {
        return $ozet;
    }

    $istasyonIdListesi = array_column($istasyonlar, 'id');
    $istasyonAdMap = array_column($istasyonlar, 'name', 'id');
    $placeholders = implode(',', array_fill(0, count($istasyonIdListesi), '?'));

    // --- Sorumlusu olan istasyonlar: kullanıcı bazında grupla ---
    $stmt = $pdo->prepare(
        "SELECT isr.station_id, u.id AS user_id, u.full_name, u.email
         FROM istasyon_sorumlulari isr
         JOIN users u ON u.id = isr.user_id
         WHERE isr.station_id IN ($placeholders) AND u.is_active = 1"
    );
    $stmt->execute($istasyonIdListesi);
    $atamalar = $stmt->fetchAll();

    $kullaniciBazliIstasyonlar = []; // user_id => ['full_name'=>, 'email'=>, 'istasyonlar'=>[]]
    $sorumluAtanmisIstasyonIdleri = [];
    foreach ($atamalar as $a) {
        $sorumluAtanmisIstasyonIdleri[$a['station_id']] = true;
        if (empty($a['email'])) {
            continue; // e-postası kayıtlı olmayan sorumluya gönderim yapılamaz
        }
        $uid = (int)$a['user_id'];
        if (!isset($kullaniciBazliIstasyonlar[$uid])) {
            $kullaniciBazliIstasyonlar[$uid] = [
                'full_name'  => $a['full_name'],
                'email'      => $a['email'],
                'istasyonlar'=> [],
            ];
        }
        $kullaniciBazliIstasyonlar[$uid]['istasyonlar'][] = $istasyonAdMap[$a['station_id']] ?? '#' . $a['station_id'];
    }

    foreach ($kullaniciBazliIstasyonlar as $kisi) {
        $satirlar = implode('', array_map(fn($ad) => '<li>' . htmlspecialchars($ad) . '</li>', $kisi['istasyonlar']));
        $govde = <<<HTML
        <div style="font-family:Arial,sans-serif;font-size:14px;color:#222;">
            <h2 style="color:#0d2e7a;">📋 Eksik Sayaç Okuma Hatırlatması</h2>
            <p>Sayın {$kisi['full_name']}, sorumlu olduğunuz aşağıdaki istasyon(lar) için
            {$baslangic} – {$bitis} tarih aralığında hiç sayaç okuma girişi yapılmamış:</p>
            <ul>{$satirlar}</ul>
            <p>Lütfen en kısa sürede Sayaç Okuma sayfasından ilgili girişleri tamamlayın.</p>
            <p style="color:#888;font-size:12px;margin-top:16px;">
                Bu e-posta Enerji Tüketim Analiz Sistemi tarafından otomatik olarak gönderilmiştir.
            </p>
        </div>
        HTML;

        if (_eys_email_gonder([$kisi['email']], '📋 Eksik Sayaç Okuma Hatırlatması - EYS', $govde)) {
            $ozet['gonderilen_kisi']++;
        }
    }

    // --- Sorumlusu olmayan istasyonlar: genel bildirim adresine tek özet ---
    $sorumlusuzAdlar = [];
    foreach ($istasyonlar as $ist) {
        if (!isset($sorumluAtanmisIstasyonIdleri[$ist['id']])) {
            $sorumlusuzAdlar[] = $ist['name'];
        }
    }

    if (!empty($sorumlusuzAdlar) && ANOMALI_BILDIRIM_EMAIL !== '') {
        $ozet['sorumlusuz_istasyon'] = count($sorumlusuzAdlar);
        $genelAliciListesi = array_filter(array_map('trim', explode(',', ANOMALI_BILDIRIM_EMAIL)));
        $satirlar = implode('', array_map(fn($ad) => '<li>' . htmlspecialchars($ad) . '</li>', $sorumlusuzAdlar));
        $govde = <<<HTML
        <div style="font-family:Arial,sans-serif;font-size:14px;color:#222;">
            <h2 style="color:#0d2e7a;">📋 Eksik Sayaç Okuma Hatırlatması — Sorumlusu Atanmamış İstasyonlar</h2>
            <p>{$baslangic} – {$bitis} tarih aralığında hiç veri girişi olmayan, ancak henüz bir
            sorumlusu atanmamış istasyonlar:</p>
            <ul>{$satirlar}</ul>
            <p>Bu istasyonlara İstasyonlar sayfasından bir sorumlu atarsanız, bir sonraki hatırlatma
            doğrudan ilgili kişiye gönderilir.</p>
            <p style="color:#888;font-size:12px;margin-top:16px;">
                Bu e-posta Enerji Tüketim Analiz Sistemi tarafından otomatik olarak gönderilmiştir.
            </p>
        </div>
        HTML;
        _eys_email_gonder($genelAliciListesi, '📋 Sorumlusu Atanmamış İstasyonlar - EYS', $govde);
    }

    return $ozet;
}

/**
 * Yeni davet edilen bir kullanıcıya aktivasyon (şifre belirleme) linki
 * içeren bir e-posta gönderir - FAZ 9 (davet sistemi).
 *
 * @param string $aliciEmail
 * @param string $adSoyad
 * @param string $aktivasyonLinki  tam URL, örn. https://.../aktivasyon.php?token=...
 * @param string $davetEdenAdi     daveti gönderen yöneticinin adı (bilgi amaçlı)
 * @return bool gönderim başarılı mı
 */
function davet_email_gonder(string $aliciEmail, string $adSoyad, string $aktivasyonLinki, string $davetEdenAdi): bool {
    $konu = 'EYS Hesabınız Oluşturuldu - Aktivasyon Gerekli';
    $govde = sprintf(
        '<div style="font-family:Arial,sans-serif;font-size:14px;color:#222;">'
        . '<h2 style="color:#0d2e7a;">⚡ EYS Hesabınız Oluşturuldu</h2>'
        . '<p>Sayın %s,</p>'
        . '<p>%s tarafından Enerji Tüketim Analiz Sistemi\'nde sizin için bir hesap oluşturuldu. '
        . 'Hesabınızı etkinleştirmek ve kendi şifrenizi belirlemek için aşağıdaki bağlantıya tıklayın:</p>'
        . '<p style="margin:24px 0;"><a href="%s" style="background:#0d2e7a;color:#fff;padding:12px 24px;border-radius:6px;text-decoration:none;display:inline-block;">Hesabımı Etkinleştir</a></p>'
        . '<p style="color:#888;font-size:12px;">Bu bağlantı düğmeye tıklayamıyorsanız şu adresi tarayıcınıza yapıştırın:<br>%s</p>'
        . '<p style="color:#888;font-size:12px;">Bu bağlantı 3 gün içinde geçerliliğini yitirir. Bu daveti siz talep etmediyseniz bu e-postayı yok sayabilirsiniz.</p>'
        . '<p style="color:#888;font-size:12px;margin-top:16px;">Bu e-posta Enerji Tüketim Analiz Sistemi tarafından otomatik olarak gönderilmiştir.</p>'
        . '</div>',
        htmlspecialchars($adSoyad), htmlspecialchars($davetEdenAdi),
        htmlspecialchars($aktivasyonLinki), htmlspecialchars($aktivasyonLinki)
    );

    return _eys_email_gonder([$aliciEmail], $konu, $govde);
}

/**
 * Ortak e-posta gönderim yardımcısı - anomali_email_gonder(),
 * eksik_veri_bildirimi_gonder() ve davet_email_gonder() aynı SMTP/PHPMailer
 * kurulumunu paylaşır.
 *
 * @param string[] $aliciListesi
 */
function _eys_email_gonder(array $aliciListesi, string $konu, string $govdeHtml): bool {
    $aliciListesi = array_filter($aliciListesi, fn($a) => filter_var($a, FILTER_VALIDATE_EMAIL));
    if (empty($aliciListesi) || SMTP_HOST === '') {
        return false;
    }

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

        $mail->isHTML(true);
        $mail->Subject = $konu;
        $mail->Body    = $govdeHtml;

        $mail->send();
        return true;
    } catch (PHPMailerException|\Throwable $e) {
        return false;
    }
}

/**
 * Aylık özet raporunu, panelde ayarlanmış ÖZEL bir alıcı listesine PDF eki
 * ile gönderir - FAZ 8 (bildirim otomasyonu).
 *
 * .env dosyasındaki ANOMALI_BILDIRIM_EMAIL adresine gönderen mevcut
 * aylik_ozet_email_gonder() fonksiyonuna (includes/rapor.php) dokunulmadı;
 * bu fonksiyon SADECE panelden özel bir alıcı listesi tanımlandığında
 * cron/aylik_ozet_cron.php tarafından onun yerine çağrılır. Özel liste
 * tanımlı değilse cron eskisi gibi aylik_ozet_email_gonder()'ı kullanmaya
 * devam eder — davranış değişmez.
 *
 * @param array  $veri       aylik_ozet_verisi() çıktısı
 * @param string $pdfBinary  aylik_ozet_pdf_olustur() çıktısı
 * @param array  $aliciListesi e-posta adresleri
 * @return bool gönderim başarılı mı
 */
function aylik_ozet_email_ozel_liste_gonder(array $veri, string $pdfBinary, array $aliciListesi, int $ay): bool {
    $aliciListesi = array_filter($aliciListesi, fn($a) => filter_var($a, FILTER_VALIDATE_EMAIL));
    if (empty($aliciListesi) || SMTP_HOST === '') {
        return false;
    }

    $konu = sprintf('%s %d Aylık Özet Raporu - EYS', $veri['ay_adi'], $veri['yil']);
    $govde = sprintf(
        '<div style="font-family:Arial,sans-serif;font-size:14px;color:#222;">'
        . '<h2 style="color:#0d2e7a;">📊 %s %d Aylık Özet Raporu</h2>'
        . '<p>Ekte %s %d dönemine ait aylık tüketim özet raporunu bulabilirsiniz.</p>'
        . '<p style="color:#888;font-size:12px;margin-top:16px;">'
        . 'Bu e-posta Enerji Tüketim Analiz Sistemi tarafından, panelde tanımlanmış '
        . 'özel alıcı listesine otomatik olarak gönderilmiştir.</p>'
        . '</div>',
        htmlspecialchars($veri['ay_adi']), $veri['yil'], htmlspecialchars($veri['ay_adi']), $veri['yil']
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

        $mail->isHTML(true);
        $mail->Subject = $konu;
        $mail->Body    = $govde;
        $mail->addStringAttachment($pdfBinary, sprintf('aylik_rapor_%04d_%02d.pdf', $veri['yil'], $ay));

        $mail->send();
        return true;
    } catch (PHPMailerException|\Throwable $e) {
        return false;
    }
}