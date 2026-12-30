<?php
/**
 * pwa.php
 * PWA (Progressive Web App) desteği - FAZ 7 (mobil uyum).
 * Saha personeli sayaç okumayı telefondan girdiği için, uygulamanın ana ekrana
 * eklenebilir ("Ana Ekrana Ekle") bir uygulama gibi davranmasını sağlar.
 *
 * KAPSAM (bilinçli sınırlama):
 * Bu ilk sürüm şunları kapsar:
 *   - Ana ekrana eklenebilirlik (manifest.json + service worker)
 *   - Statik varlıkların (CSS, ikonlar, manifest) önbelleklenmesi — uygulama
 *     kabuğu zayıf bağlantıda daha hızlı açılır.
 * Şunları KAPSAMAZ (bilinçli olarak ileri bir FAZ 7 maddesine bırakıldı):
 *   - Sayaç okuma / toplu yükleme gibi dinamik PHP sayfalarının önbelleklenmesi
 *     — anomali/tüketim verisinin bayat önbellekten gösterilmesi tehlikeli
 *     olacağından bu sayfalar HER ZAMAN ağdan (canlı) çekilir (bkz. sw.js).
 *   - Tam çevrimdışı form doldurma (veri girişini IndexedDB'de kuyruğa alıp
 *     bağlantı gelince senkronize etme — background sync). Bu, ayrı ve daha
 *     büyük bir iş (çakışma çözümü, kuyruk yönetimi) gerektirir.
 *
 * Kullanımı: her sayfanın <head> bölümünde, viewport meta'sından hemen sonra:
 *   <?= pwa_head_html() ?>
 */

function pwa_head_html(): string {
    return <<<HTML
    <link rel="manifest" href="manifest.json">
    <meta name="theme-color" content="#0d2e7a">
    <meta name="mobile-web-app-capable" content="yes">
    <meta name="apple-mobile-web-app-capable" content="yes">
    <meta name="apple-mobile-web-app-status-bar-style" content="black-translucent">
    <meta name="apple-mobile-web-app-title" content="EYS">
    <link rel="icon" href="../assets/icons/icon-192.png">
    <link rel="apple-touch-icon" href="../assets/icons/icon-192.png">
    <script defer src="pwa-register.js"></script>
    HTML;
}
