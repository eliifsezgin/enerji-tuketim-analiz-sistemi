# API Katmanı — Kullanım Kılavuzu

Enerji Tüketim Analiz Sistemi — FAZ 8

## Genel Bakış

Bu API, sistemin dışındaki uygulamaların (SCADA, mobil uygulama, kurum
içi başka yazılımlar) verilere erişebilmesi ve — izinliyse — yeni sayaç
okuması ekleyebilmesi için eklendi.

- Tüm uç noktalar **JSON** döner.
- Kimlik doğrulama **API anahtarı** ile yapılır (kullanıcı adı/şifre
  değil) — her istekte `X-API-Key` başlığı gönderilmelidir.
- URL'ler "temiz" REST biçiminde değil (`/api/istasyonlar/5` gibi),
  mevcut uygulamanın kullandığı sorgu parametresi deseniyle uyumlu
  (`istasyonlar.php?id=5` gibi) — bu, Apache mod_rewrite/.htaccess
  kurulumu gerektirmeden XAMPP'ta doğrudan çalışır.

## API Anahtarı Alma

Yönetici olarak giriş yapıp sol menüden **"API Anahtarları"**
sayfasına gidin, açıklama girip "Anahtar Oluştur"a basın. Anahtar
**sadece o an bir kez** gösterilir — kopyalayıp güvenli bir yere
kaydedin. İki tür anahtar vardır:

- **Sadece Okuma:** GET uç noktalarını kullanabilir.
- **Okuma + Yazma:** Ayrıca yeni sayaç okuması ekleyebilir (POST).

## Temel URL

```
http://sunucu-adresiniz/enerji-analiz/public/api/
```

(localhost'ta test için: `http://localhost/enerji-analiz/public/api/`)

## Kimlik Doğrulama

Her istekte şu başlığı ekleyin:

```
X-API-Key: eys_xxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxx
```

Eksik veya geçersiz anahtar → `401 Unauthorized` ve
`{"hata": "..."}` yanıtı döner.

---

## Uç Noktalar

### `GET /api/istasyonlar.php`
Aktif istasyonların listesi.

Parametreler: `id` (opsiyonel, tek istasyon detayı), `sadece_aktif`
(varsayılan `1`, `0` verilirse pasifler de dahil olur).

```
GET /api/istasyonlar.php
GET /api/istasyonlar.php?id=3
```

Örnek yanıt:
```json
{
  "veri": [
    {"id": 1, "name": "Terfi Merkezi 1", "region": "Osmangazi",
     "pump_count": 3, "installed_power_kw": "45.50", "is_active": 1}
  ],
  "toplam": 7
}
```

### `GET /api/okumalar.php`
Sayaç okumalarını listeler.

Parametreler: `istasyon_id`, `baslangic` (`YYYY-MM-DD`, varsayılan
son 30 gün), `bitis`, `sayfa` (100 kayıt/sayfa).

```
GET /api/okumalar.php?istasyon_id=3&baslangic=2026-07-01&bitis=2026-07-31
```

### `POST /api/okumalar.php` — **yazma izinli anahtar gerekir**
Yeni bir sayaç okuması ekler. Gövde `application/json`:

```json
{
  "meter_code": "ELK-003",
  "reading_date": "2026-08-09",
  "value": 245.5,
  "notes": "SCADA otomatik gönderim"
}
```

- Anomali tespiti otomatik çalışır (sistemdeki manuel giriş ve toplu
  yükleme ile birebir aynı mantık); anomali işaretlenirse yönetici(ler)e
  e-posta bildirimi de gönderilir.
- Aynı sayaç + tarih için ikinci bir kayıt denenirse `409 Conflict` döner.

Başarılı yanıt (`201 Created`):
```json
{"veri": {"id": 142, "meter_code": "ELK-003", "reading_date": "2026-08-09", "value": 245.5, "is_anomaly": false}}
```

### `GET /api/karsilastirma.php`
İstasyonlar arası verimlilik karşılaştırması (en verimsizden en
verimliye sıralı) — `karsilastirma.php` sayfasıyla birebir aynı veri.

Parametreler: `baslangic`, `bitis` (varsayılan son 30 gün).

### `GET /api/anomaliler.php`
Anomali işaretli okumaların listesi.

Parametreler: `baslangic`, `bitis`, `sayfa` (50 kayıt/sayfa).

---

## Hata Formatı

Tüm hatalar aynı biçimde döner:

```json
{"hata": "İnsan tarafından okunabilir açıklama"}
```

| HTTP Kodu | Anlamı |
|---|---|
| 400 | Geçersiz istek gövdesi |
| 401 | API anahtarı eksik/geçersiz |
| 403 | Anahtar salt-okunur, yazma yetkisi yok |
| 404 | Kayıt bulunamadı |
| 409 | Çakışma (aynı sayaç+tarih zaten var) |
| 422 | Alan doğrulama hatası (eksik/hatalı format) |
| 500 | Sunucu/veritabanı hatası |

## Örnek: curl ile test

```bash
curl -H "X-API-Key: eys_..." "http://localhost/enerji-analiz/public/api/istasyonlar.php"

curl -X POST -H "X-API-Key: eys_..." -H "Content-Type: application/json" \
  -d '{"meter_code":"ELK-001","reading_date":"2026-08-09","value":410.2}' \
  "http://localhost/enerji-analiz/public/api/okumalar.php"
```

## Kapsam dışı bırakılanlar (bilinçli, ileride eklenebilir)

- **Hız sınırlama (rate limiting):** Şu an API anahtarı başına istek
  sınırı yok. Dış sistemlere geniş çaplı erişim açılacaksa eklenmelidir.
- **Sayfa/istasyon/kullanıcı yönetimi uç noktaları:** Şu an API sadece
  okuma verisi ve karşılaştırma/anomali görüntülemeye odaklı; istasyon
  ekleme, kullanıcı yönetimi gibi işlemler API'ye açılmadı (bilinçli —
  bu işlemler hâlâ web arayüzünden, CSRF korumalı formlarla yapılmalı).
