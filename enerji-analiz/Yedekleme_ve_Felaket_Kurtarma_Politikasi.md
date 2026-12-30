# Yedekleme ve Felaket Kurtarma Politikası

**Enerji Tüketim Analiz Sistemi — BUSKI Terfi Merkezleri**
Hazırlanma tarihi: Ağustos 2026

## Amaç

Sistemin veritabanı (istasyon, sayaç, okuma, kullanıcı, log verileri)
ve proje dosyalarının (kod, `.env` yapılandırması) kaybolması
durumunda, işin en kısa sürede ve en az veri kaybıyla devam
edebilmesini sağlamak.

## Mevcut Durum

Otomatik yedekleme zaten kurulu (roadmap dokümanına göre). Bu belge,
bunun üzerine iki eksik parçayı tamamlar: **düzenli test edilmesi**
(geri yükleme provası) ve **saklama süresi politikasının**
belgelenmesi.

## Ne Yedekleniyor

| Kapsam | İçerik | Öncelik |
|---|---|---|
| Veritabanı (`buski_terfi`) | Tüm tablolar — stations, meters, readings, users, api_anahtarlari, islem_loglari, vb. | **Kritik** |
| `.env` dosyası | DB bilgileri, SMTP ayarları | **Kritik** (ayrı ve güvenli saklanmalı — kaynak kod deposuna dahil edilmemeli) |
| Proje kaynak kodu | `includes/`, `public/`, `cron/`, `assets/` | Orta (kod deposunda/versiyon kontrolünde zaten var varsayılır) |

## Yedekleme Sıklığı (öneri)

| Veri | Sıklık | Saklama Süresi |
|---|---|---|
| Veritabanı — tam yedek | Günlük (gece, düşük trafik saatinde) | Son 30 gün |
| Veritabanı — haftalık arşiv | Haftalık | Son 6 ay |
| `.env` / yapılandırma | Değişiklik olduğunda manuel | Güncel + 1 önceki sürüm |

## Yedeklerin Saklandığı Yer

- Yedekler, üretim sunucusuyla **aynı fiziksel makinede tutulmamalıdır** —
  sunucu arızası/felaketi durumunda yedek de kaybolur.
- Önerilen: ayrı bir depolama (örn. bulut depolama, ayrı bir sunucu,
  veya kurumun mevcut yedekleme altyapısı).
- `.env` dosyası, şifreleri içerdiği için yedek konumunda da erişim
  kısıtlı (şifreli veya sınırlı erişimli bir alanda) tutulmalıdır.

## Geri Yükleme Provası (Test)

Bir yedeğin "var olması" onun **çalıştığı** anlamına gelmez. Bu
nedenle:

- **En az 3 ayda bir**, alınan bir yedek gerçekten geri yüklenerek
  (tercihen test/staging ortamında, üretim ortamı yerine) doğrulanmalı.
- Prova sırasında kontrol edilecekler:
  - Geri yükleme hatasız tamamlandı mı?
  - Uygulama geri yüklenen veriyle normal açılıyor mu (giriş, dashboard)?
  - Kayıt sayıları (istasyon, okuma) beklenen aralıkta mı?
- Prova sonucu (tarih, başarılı/başarısız, varsa alınan aksiyon) kısa
  bir kayıt olarak tutulmalı — örneğin bu belgenin sonuna bir "Prova
  Geçmişi" tablosu eklenerek.

## Felaket Kurtarma — Kurtarma Süresi Hedefleri (öneri)

| Metrik | Hedef | Açıklama |
|---|---|---|
| RPO (Recovery Point Objective) | ≤ 24 saat | Günlük yedekle uyumlu — en kötü ihtimalle son 1 günlük veri kaybı. |
| RTO (Recovery Time Objective) | ≤ 4 saat | Yedekten geri yükleyip sistemi tekrar erişilebilir hale getirme süresi. |

Bu hedefler, sistemin pilot/dahili kullanım ölçeğine göre makul bir
başlangıç noktasıdır — kritik hale geldikçe (örn. tüm terfi
merkezlerine yayıldıkça) sıkılaştırılabilir.

## Felaket Anında İzlenecek Adımlar (özet)

1. Sorunun kapsamını belirle (tek tablo mu, tüm veritabanı mı, tüm
   sunucu mu kaybedildi?).
2. En güncel geçerli yedeği bul (günlük → gerekirse haftalık arşive
   dön).
3. Yedeği ayrı/test ortamında geri yükleyip doğrula.
4. Doğrulanan yedeği üretime uygula.
5. `.env` dosyasını ayrı güvenli konumdan geri getir.
6. Sistemin normal çalıştığını (giriş, sayaç okuma, dashboard) kontrol et.
7. Olayı ve kayıp varsa kapsamını kısaca kayıt altına al (örn. hangi
   tarih aralığındaki veri kayboldu).

## Gözden Geçirme

Bu politika, yedekleme altyapısı değiştiğinde (örn. yeni bir bulut
sağlayıcıya geçiş) veya ilk prova sonrasında elde edilen bulgulara
göre güncellenmelidir.

## Prova Geçmişi

| Tarih | Sonuç | Not |
|---|---|---|
| _(henüz yapılmadı)_ | – | – |
