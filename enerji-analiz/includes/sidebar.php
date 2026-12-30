<?php
/**
 * sidebar.php
 * Tüm yönetici/personel sayfalarında ortak kullanılan sol menü - FAZ 7 (sadeleştirme).
 * Önceden her sayfa kendi <aside class="sidebar">...</aside> bloğunu ayrı ayrı
 * tutuyordu; yeni bir sayfa eklendiğinde diğerlerinin unutulması kolaydı
 * (örn. aylik_rapor.php linki bazı sayfalarda hiç yoktu). Artık tek yerden
 * yönetiliyor — yeni bir sayfa eklemek için sadece $EYS_SIDEBAR_OGELERI
 * dizisine bir satır eklemek yeterli.
 *
 * FAZ 9: 'sayac_okuma' anahtarı ve dosyası 'terfi_okumalari' olarak yeniden
 * adlandırıldı (proje diliyle tutarlılık: "Terfi Merkezi" / "Terfi Merkezleri").
 *
 * FAZ 10: logo dosya adı diğer sayfalarla (login.php, logo.php) tutarlı hale
 * getirildi - eski 'buski-icon.png' bozuk/boş bir dosyaydı, sağlam olan
 * 'buski-icon-teal.png' kullanılıyor.
 *
 * Kullanımı: her sayfada <?= eys_sidebar('dashboard', $girisYapan) ?>
 * 'dashboard' kısmı $EYS_SIDEBAR_OGELERI anahtarlarından biri olmalı — o
 * öge "active" (vurgulu) gösterilir.
 */

const EYS_SIDEBAR_OGELERI = [
    'dashboard'            => ['href' => 'dashboard.php',            'ikon' => '▣', 'etiket' => 'Panel',              'sadece_yonetici' => true],
    'istasyonlar'          => ['href' => 'istasyonlar.php',          'ikon' => '◈', 'etiket' => 'İstasyonlar',        'sadece_yonetici' => true],
    'karsilastirma'        => ['href' => 'karsilastirma.php',        'ikon' => '⇅', 'etiket' => 'Karşılaştır',        'sadece_yonetici' => true],
    'maliyet'              => ['href' => 'maliyet.php',              'ikon' => '₺', 'etiket' => 'Mali Analiz',        'sadece_yonetici' => true],
    'aylik_rapor'          => ['href' => 'aylik_rapor.php',          'ikon' => '🗓', 'etiket' => 'Aylık Rapor',       'sadece_yonetici' => true],
    'yillik_karsilastirma' => ['href' => 'yillik_karsilastirma.php', 'ikon' => '📊', 'etiket' => 'Yıllık Karşılaştırma', 'sadece_yonetici' => true],
    'terfi_okumalari'      => ['href' => 'terfi_okumalari.php',      'ikon' => '✎', 'etiket' => 'Terfi Okumaları',    'sadece_yonetici' => false],
    'toplu_yukleme'        => ['href' => 'toplu_yukleme.php',        'ikon' => '⇪', 'etiket' => 'Toplu Yükleme',      'sadece_yonetici' => false],
    'anomali_ayarlari'     => ['href' => 'anomali_ayarlari.php',     'ikon' => '⚠', 'etiket' => 'Anomali Ayarları',   'sadece_yonetici' => true],
    'kullanici_yonetimi'   => ['href' => 'kullanici_yonetimi.php',   'ikon' => '☺', 'etiket' => 'Kullanıcılar',       'sadece_yonetici' => true],
    'api_anahtarlari'      => ['href' => 'api_anahtarlari.php',      'ikon' => '🔑', 'etiket' => 'API Anahtarları',   'sadece_yonetici' => true],
    'islem_loglari'        => ['href' => 'islem_loglari.php',        'ikon' => '☰', 'etiket' => 'İşlem Logları',      'sadece_yonetici' => true],
];

/**
 * Sol menünün tam HTML'ini (<aside>...</aside>) döner.
 *
 * @param string $aktifSayfa EYS_SIDEBAR_OGELERI'nden bir anahtar (örn. 'dashboard').
 *               Eşleşen öge "active" sınıfıyla vurgulanır. Eşleşme yoksa (örn.
 *               istasyon_detay.php gibi menüde kendi linki olmayan bir sayfa)
 *               hiçbir öge vurgulanmaz — bu geçerli bir kullanımdır.
 * @param array  $girisYapan current_user() çıktısı — full_name, role.
 */
function eys_sidebar(string $aktifSayfa, array $girisYapan): string {
    $yoneticiMi = ($girisYapan['role'] ?? '') === 'yonetici';

    $navHtml = '';
    foreach (EYS_SIDEBAR_OGELERI as $anahtar => $oge) {
        if ($oge['sadece_yonetici'] && !$yoneticiMi) {
            continue;
        }
        $aktifSinif = ($anahtar === $aktifSayfa) ? ' class="active"' : '';
        $navHtml .= sprintf(
            '<a href="%s"%s><span class="ic">%s</span> %s</a>' . "\n",
            htmlspecialchars($oge['href']),
            $aktifSinif,
            $oge['ikon'],
            htmlspecialchars($oge['etiket'])
        );
    }

    $adSoyad = htmlspecialchars($girisYapan['full_name'] ?? '');
    $rolMetin = $yoneticiMi ? 'Yönetici' : 'Personel';

    return <<<HTML
    <aside class="sidebar">
        <div class="sidebar__brand"><img src="../assets/img/buski-icon-teal.png" alt="BUSKI" class="sidebar__logo"> EYS</div>
        <div class="sidebar__sub">Terfi Merkezleri</div>
        <nav>
            {$navHtml}
        </nav>
        <div class="sidebar__user">
            <div class="ad">{$adSoyad}</div>
            <div class="rol">{$rolMetin}</div>
            <a href="logout.php" class="cikis">⏻ Çıkış Yap</a>
        </div>
    </aside>
    HTML;
}