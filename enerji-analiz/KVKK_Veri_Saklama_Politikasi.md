# KVKK / Veri Saklama Politikası

**Enerji Tüketim Analiz Sistemi — BUSKI Terfi Merkezleri**
Hazırlanma tarihi: Ağustos 2026

## Kapsam

Bu belge, sistemde kişisel veri (kullanıcı adı, IP adresi) içeren iki
tabloyu kapsar: `islem_loglari` ve `giris_denemeleri`. `readings`
(sayaç okumaları) tablosu doğrudan kişisel veri içermez — yalnızca
`entered_by` alanı personel adını tutar, bu nedenle o alan da bu
politikanın kapsamına dahildir.

## Hangi Kişisel Veri Tutuluyor

| Tablo | Alan | Veri Türü |
|---|---|---|
| `islem_loglari` | `kullanici_adi` | Kullanıcı adı |
| `islem_loglari` | `ip_adresi` | IP adresi |
| `giris_denemeleri` | `denenen_kullanici` | Kullanıcı adı (başarısız girişte de) |
| `giris_denemeleri` | `ip_adresi` | IP adresi |
| `readings` | `entered_by` | Personel adı |

## Saklama Süresi

| Veri | Önerilen Saklama Süresi | Gerekçe |
|---|---|---|
| `islem_loglari` | **2 yıl** | İşlem geçmişi/denetim izi için makul süre; şüpheli bir olayın geriye dönük incelenebilmesini sağlar. |
| `giris_denemeleri` | **90 gün** | Yalnızca rate-limiting/güvenlik amaçlı; uzun süre saklanmasının ek bir faydası yok. |
| `readings.entered_by` | Ana kayıtla birlikte (süresiz/iş ihtiyacına göre) | Tüketim verisinin bir parçası; ayrıca silinmez. |

**Not:** Bu süreler öneridir — kurumunuzun resmî KVKK saklama süreleri
politikası varsa (BUSKI'nin genel veri saklama takvimi), onunla
uyumlu hale getirilmelidir.

## Erişim Politikası

- `islem_loglari` ve `giris_denemeleri` verilerine yalnızca **yönetici**
  rolündeki kullanıcılar erişebilir (mevcut `require_role(['yonetici'])`
  koruması zaten bunu sağlıyor).
- Bu veriler API üzerinden dışarı açılmamıştır (API katmanı yalnızca
  istasyon/okuma/karşılaştırma/anomali verisi sunar) — ek bir işlem
  gerekmiyor.
- Veritabanına doğrudan erişim (phpMyAdmin/DB kullanıcı hesabı) yalnızca
  sistem yöneticisiyle sınırlı tutulmalıdır.

## Silme / Anonimleştirme

Saklama süresi dolan kayıtlar için iki seçenek:

1. **Tamamen silme** — basit, ama geçmiş denetim izini de kaybettirir.
2. **Anonimleştirme** — `kullanici_adi`/`denenen_kullanici` ve
   `ip_adresi` alanlarını `NULL` veya `"[süresi doldu]"` gibi bir
   değerle değiştirip `islem_turu`/`created_at` gibi istatistiksel
   alanları korumak. Denetim/analiz amaçlı geçmişi korurken kişisel
   veriyi kaldırır.

Öneri: **Anonimleştirme** — hem KVKK gereksinimini karşılar hem de
geçmiş işlem istatistiklerini kaybetmezsiniz.

### Uygulama önerisi (ileride otomatikleştirilebilir)

Bu ilk sürümde manuel/periyodik bir bakım görevi olarak uygulanabilir
— örneğin `aylik_ozet_cron.php` gibi zamanlanmış bir görevle benzer
şekilde, ayda bir çalışacak bir `veri_temizlik_cron.php` eklenerek:

```sql
UPDATE islem_loglari
SET kullanici_adi = '[süresi doldu]', ip_adresi = NULL
WHERE created_at < DATE_SUB(NOW(), INTERVAL 2 YEAR);

DELETE FROM giris_denemeleri
WHERE created_at < DATE_SUB(NOW(), INTERVAL 90 DAY);
```

Bu otomasyonun kod olarak eklenmesini isterseniz ayrı bir adımda
(cron dosyası olarak) hazırlanabilir — bu belge yalnızca politikayı
tanımlar, henüz kod içermez.

## Gözden Geçirme

Bu politika, kurumun genel KVKK uygulamaları veya sistemin kapsamı
(örn. yeni kişisel veri alanları eklenmesi) değiştiğinde yeniden
gözden geçirilmelidir.
