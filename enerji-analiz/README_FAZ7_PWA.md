> **Not (FAZ 9 sonrası güncellik notu):** Bu belge FAZ 7 sırasında yazılmış
> bir değişiklik kaydıdır ve aşağıda o günkü dosya adlarıyla anlatılmıştır.
> Sonraki fazlarda bazı dosyalar yeniden adlandırıldı:
> - `sayac_okuma.php` → `terfi_okumalari.php` (FAZ 9)
> - `Kullanici_yonetimi.php` → `kullanici_yonetimi.php`, `Maliyet.php` → `maliyet.php`
>   (bu paketin kendisiyle, aşağıda anlatıldığı gibi)
>
> Ayrıca FAZ 9/10 ile birlikte `aktivasyon.php` ve `toplu_yukleme.php` gibi
> yeni sayfalar da eklendi; bu sayfalar da `pwa_head_html()` kullanıyor,
> aşağıdaki 12 sayfalık listeye onlar dahil değil çünkü o listede henüz
> yoklardı. Kısacası: aşağıdaki metin o anki değişikliğin doğru bir kaydıdır,
> ama "şu an hangi dosya hangi isimde" sorusunun güncel cevabı için projedeki
> gerçek dosya adlarına bakın.

# FAZ 7 (devam) — Mobil Uyum / PWA + Kritik Düzeltme

Bu pakette iki ayrı değişiklik var. Aşağıdaki dosyaları kendi proje
dizininizdeki karşılıklarının üzerine kopyalayabilirsiniz (klasör yapısı
projenizle birebir aynı: `includes/`, `public/`, `assets/`, `cron/`).

## 1. Kritik düzeltme: dosya adı büyük/küçük harf uyuşmazlığı

Mevcut kodda tüm `require_once` çağrıları küçük harfliydi
(`csrf.php`, `sidebar.php`, `hesaplama.php`, `rapor.php`, `bildirim.php`)
ama gerçek dosyalar büyük harfle başlıyordu (`Csrf.php`, `Sidebar.php`, vb.).
Windows/XAMPP'ta (case-insensitive dosya sistemi) sorun çıkmıyordu, ama
**Linux/cPanel canlı sunucuya taşındığında** (case-sensitive dosya sistemi)
neredeyse her sayfa `require_once` fatal hatasıyla çökerdi.

Bu pakette `includes/` altındaki dosyalar küçük harfe çevrildi:
`csrf.php`, `sidebar.php`, `hesaplama.php`, `rapor.php`, `bildirim.php`.
Ayrıca `Kullanici_yonetimi.php` → `kullanici_yonetimi.php` ve
`Maliyet.php` → `maliyet.php` olarak yeniden adlandırıldı (sidebar linkleri
zaten küçük harf bekliyordu).

**Yapmanız gereken:** kendi sunucunuzda/deponuzda bu dosyaları silip bu
pakettekilerle (küçük harfli adlarla) değiştirin — içerikleri PWA
eklentisi dışında değişmedi.

## 2. Mobil uyum / PWA

### Eklenen dosyalar
- `includes/pwa.php` — `pwa_head_html()` fonksiyonu; manifest linki,
  tema rengi, iOS/Android "ana ekrana ekle" meta etiketlerini üretir.
- `public/manifest.json` — Web App Manifest (isim, ikonlar, tema rengi,
  `start_url: login.php`).
- `public/sw.js` — Service worker. **Sadece statik varlıkları**
  (CSS, ikonlar, manifest) önbellekler; `dashboard.php`,
  `sayac_okuma.php` gibi dinamik sayfalar bilerek önbellek dışı
  bırakıldı — anomali/tüketim verisinin bayat önbellekten gösterilmesi
  yanlış karara yol açabilir.
- `public/pwa-register.js` — service worker'ı kaydeden küçük script.
- `assets/icons/icon-192.png`, `icon-512.png`,
  `icon-maskable-192.png`, `icon-maskable-512.png` — marka renkleriyle
  (`#0d2e7a` → `#0aa8ff` gradyan, sarı ⚡) üretilen uygulama ikonları.

### Değiştirilen dosyalar
`public/` altındaki HTML üreten 12 sayfaya (login, dashboard, istasyonlar,
istasyon_detay, karsilastirma, maliyet, sayac_okuma, toplu_yukleme,
islem_loglari, kullanici_yonetimi, aylik_rapor, yillik_karsilastirma)
iki satır eklendi:
```php
require_once __DIR__ . '/../includes/pwa.php';
```
ve `<head>` içinde viewport meta'sından hemen sonra:
```php
<?= pwa_head_html() ?>
```
`export_karsilastirma.php`, `export_karsilastirma_pdf.php` ve
`logout.php` HTML üretmediği için dokunulmadı.

`assets/style.css` sonuna mobil için üç iyileştirme eklendi:
- Geniş tablolar artık panel içinde yatay kaydırılabiliyor (`:has(table)`
  ile, sayfa taşmıyor).
- Buton/link/form alanları dokunmatik ekranda asgari ~44px yüksekliğe
  getirildi.
- PWA olarak (standalone modda) açıldığında çentikli telefonlarda
  `env(safe-area-inset-top)` ile üst boşluk ayarlandı.

### Kapsam dışı bırakılanlar (bilinçli)
Roadmap'te "PWA (çevrimdışı form doldurma)" olarak geçen tam çevrimdışı
veri girişi (formu IndexedDB'de kuyruğa alıp bağlantı gelince
senkronize etme — background sync) bu pakette YOK. Bu, ayrı bir
kuyruk/çakışma-çözümü mekanizması gerektiren, kendi başına bir iş —
isterseniz ayrı bir adımda ele alalım.

### Test etme
1. Dosyaları kendi proje klasörünüze kopyalayın (yollar birebir aynı
   kalsın: `includes/`, `public/`, `assets/`).
2. XAMPP/tarayıcıda bir sayfayı açın (ör. `login.php`).
3. Chrome DevTools → Application → Manifest ve Service Workers
   sekmelerinden kaydın başarılı olduğunu doğrulayın.
4. Adres çubuğunda "Yükle" simgesi (veya mobilde "Ana ekrana ekle")
   görünmeli.
5. HTTPS gerektirir — localhost istisna, ama canlıda `config.php`
   zaten HTTPS'i zorunlu kılıyor, o yüzden production'da otomatik çalışır.
