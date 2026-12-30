# Enerji Tüketim Analiz Sistemi

> Bu proje staj kapsamında geliştirilmiştir. İçindeki tüm veriler örnektir, gerçek kayıt içermez.

Su terfi istasyonlarının elektrik ve su sayacı okumalarını kaydeden, enerji verimliliğini (kWh/m³) izleyen web uygulaması. PHP ve MariaDB ile yazıldı.

## Özellikler

- İstasyon, sayaç okuma ve toplu veri yükleme
- Verimlilik panosu, istasyon ve yıl karşılaştırmaları, maliyet analizi
- Excel ve PDF raporları
- Anomali ve eksik veri bildirimleri
- Personel ve yönetici rolleri, davetle hesap açma, işlem kayıtları
- API anahtarlı erişim ve telefona kurulabilen arayüz (PWA)

## Kurulum (XAMPP)

Gerekenler: PHP 8.2, MariaDB ve Composer.

1. `enerji-analiz` klasörünü `C:\xampp\htdocs` içine kopyalayın.
2. Bu klasörde `composer install` çalıştırın.
3. `.env.example` dosyasını `.env` adıyla kopyalayıp değerleri doldurun.
4. phpMyAdmin'de `database/` içindeki dosyaları şu sırayla çalıştırın. İlk dosya `buski_terfi` veritabanını oluşturur, sonrakilerde bu veritabanı seçili olmalıdır.
   1. `schema.sql`
   2. `schema_users.sql`
   3. `log_tablosu.sql`
   4. `giris_denemeleri.sql`
   5. `schema_ek_tablolar.sql`
5. Uygulamayı açın: `http://localhost/enerji-analiz/public/login.php`

Dosyalardaki istasyon ve sayaç kayıtları test verisidir.

## İlk yönetici

Şifrenizin özetini üretin:

```
php -r "echo password_hash('SIFRENIZ', PASSWORD_DEFAULT);"
```

Çıkan değerle şu sorguyu çalıştırın:

```sql
INSERT INTO users (username, password_hash, full_name, role) VALUES ('yonetici', 'URETILEN_OZET', 'Ad Soyad', 'yonetici');
```

## Testler

```
vendor/bin/phpunit
```

## Belgeler

- [API](enerji-analiz/README_API.md)
- [KVKK veri saklama politikası](enerji-analiz/KVKK_Veri_Saklama_Politikasi.md)
- [Yedekleme ve felaket kurtarma politikası](enerji-analiz/Yedekleme_ve_Felaket_Kurtarma_Politikasi.md)
