/**
 * pwa-register.js
 * Service worker'ı kaydeder - FAZ 7 (mobil uyum / PWA).
 * HTTPS gerektirir (localhost hariç) — .env'de APP_ENV=development iken
 * XAMPP/localhost üzerinde http ile de çalışır, production'da HTTPS zaten
 * config.php tarafından zorunlu kılınıyor.
 */
if ('serviceWorker' in navigator) {
    window.addEventListener('load', () => {
        navigator.serviceWorker.register('sw.js').catch(() => {
            // Service worker kaydı başarısız olsa bile uygulama normal şekilde çalışmaya devam etmeli.
        });
    });
}
