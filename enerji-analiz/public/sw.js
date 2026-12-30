/**
 * sw.js
 * EYS Service Worker - FAZ 7 (mobil uyum / PWA).
 *
 * Kapsam bilinçli olarak dardır: sadece STATİK varlıkları (CSS, ikonlar,
 * manifest, bu dosyaların kendisi) önbellekler. dashboard.php, sayac_okuma.php
 * gibi dinamik PHP sayfaları BİLEREK önbelleklenmez — anomali/tüketim gibi
 * verinin bayat bir önbellekten gösterilmesi, kullanıcıyı yanlış yönlendirip
 * hatalı karar almasına yol açabilir. Bu sayfalar her zaman ağdan (canlı)
 * çekilir; ağ yoksa tarayıcının standart "çevrimdışı" hatası gösterilir.
 */

const CACHE_ADI = 'eys-kabuk-v1';

const ONBELLEK_DOSYALARI = [
    '../assets/style.css',
    'manifest.json',
    '../assets/icons/icon-192.png',
    '../assets/icons/icon-512.png',
];

self.addEventListener('install', (event) => {
    event.waitUntil(
        caches.open(CACHE_ADI)
            .then((cache) => cache.addAll(ONBELLEK_DOSYALARI))
            .catch(() => {
                // Bir varlık yoksa kurulum başarısız olmasın — sessizce geç.
            })
    );
    self.skipWaiting();
});

self.addEventListener('activate', (event) => {
    event.waitUntil(
        caches.keys().then((anahtarlar) =>
            Promise.all(
                anahtarlar
                    .filter((anahtar) => anahtar !== CACHE_ADI)
                    .map((anahtar) => caches.delete(anahtar))
            )
        )
    );
    self.clients.claim();
});

/**
 * Bir isteğin "statik varlık" olup olmadığını yola bakarak belirler.
 * PHP sayfaları (dashboard.php, sayac_okuma.php, ?indir=1 gibi query'ler vb.)
 * bu kapsamın dışında tutulur.
 */
function statikVarlikMi(url) {
    return /\.(css|png|jpg|jpeg|svg|ico|webmanifest)$/i.test(url.pathname)
        || url.pathname.endsWith('manifest.json');
}

self.addEventListener('fetch', (event) => {
    const istekUrl = new URL(event.request.url);

    if (event.request.method !== 'GET' || !statikVarlikMi(istekUrl)) {
        return; // Varsayılan tarayıcı davranışına bırak — her zaman ağdan çek.
    }

    // Stale-while-revalidate: önce önbellekten hızlıca göster, arka planda
    // ağdan güncel sürümü çekip önbelleği tazele.
    event.respondWith(
        caches.match(event.request).then((onbellekYaniti) => {
            const agIstegi = fetch(event.request)
                .then((agYaniti) => {
                    if (agYaniti && agYaniti.ok) {
                        const kopya = agYaniti.clone();
                        caches.open(CACHE_ADI).then((cache) => cache.put(event.request, kopya));
                    }
                    return agYaniti;
                })
                .catch(() => onbellekYaniti);
            return onbellekYaniti || agIstegi;
        })
    );
});
