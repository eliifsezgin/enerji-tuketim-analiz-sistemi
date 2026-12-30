<?php

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../includes/hesaplama.php';

/**
 * includes/hesaplama.php içindeki, veritabanına bağımlı OLMAYAN saf
 * fonksiyonlar için birim testleri - FAZ 7 (otomatik test altyapısı).
 *
 * Kapsam bilinçli olarak sınırlı: istasyon_tuketim_ozeti(), guncel_hedef_map(),
 * guncel_birim_fiyat(), yillik_aylik_ozet() gibi PDO gerektiren fonksiyonlar
 * burada test edilmiyor — onlar gerçek bir veritabanı bağlantısı (entegrasyon
 * testi) gerektirir. Bu dosya, girdi/çıktısı tamamen dizi/sayı olan ve bu
 * yüzden regresyona en açık olan hesaplama mantığına odaklanır.
 */
final class HesaplamaTest extends TestCase
{
    // ---------------------------------------------------------------
    // anomali_tespit_et() — en kritik iş mantığı: yanlış pozitif/negatif
    // burada olursa ya gereksiz e-posta/anomali damgası ya da gerçek bir
    // anomalinin kaçırılması sonucunu doğurur.
    // ---------------------------------------------------------------

    public function test_yeterli_gecmis_yoksa_anomali_degildir(): void
    {
        // ANOMALI_MIN_GECMIS_OKUMA=5 varsayımıyla, 3 geçmiş okuma yetersiz.
        $sonuc = anomali_tespit_et(
            deger: 1000.0,
            gecmisOrtalama: 50.0,
            gecmisAdet: 3,
            minGecmisOkuma: 5,
            esikYuzde: 30.0,
            pencereGun: 30
        );
        $this->assertFalse($sonuc['anomali']);
        $this->assertSame('', $sonuc['aciklama']);
    }

    public function test_gecmis_ortalama_null_ise_anomali_degildir(): void
    {
        $sonuc = anomali_tespit_et(
            deger: 500.0,
            gecmisOrtalama: null,
            gecmisAdet: 10,
            minGecmisOkuma: 5,
            esikYuzde: 30.0,
            pencereGun: 30
        );
        $this->assertFalse($sonuc['anomali']);
    }

    public function test_esigin_altindaki_sapma_anomali_degildir(): void
    {
        // Ortalama 100, değer 120 -> %20 sapma, eşik %30 -> anomali DEĞİL.
        $sonuc = anomali_tespit_et(
            deger: 120.0,
            gecmisOrtalama: 100.0,
            gecmisAdet: 10,
            minGecmisOkuma: 5,
            esikYuzde: 30.0,
            pencereGun: 30
        );
        $this->assertFalse($sonuc['anomali']);
        $this->assertEqualsWithDelta(20.0, $sonuc['sapma_yuzde'], 0.0001);
    }

    public function test_tam_esik_deger_anomali_sayilmaz(): void
    {
        // Sapma tam olarak eşiğe eşitse ( <= esikYuzde ) anomali sayılmamalı —
        // kod "$sapmaYuzde > $esikYuzde" karşılaştırması kullanıyor.
        $sonuc = anomali_tespit_et(
            deger: 130.0, // ortalama 100'den %30 sapma
            gecmisOrtalama: 100.0,
            gecmisAdet: 10,
            minGecmisOkuma: 5,
            esikYuzde: 30.0,
            pencereGun: 30
        );
        $this->assertFalse($sonuc['anomali']);
    }

    public function test_esigin_uzerindeki_sapma_anomali_olarak_isaretlenir_yukari_yon(): void
    {
        // Ortalama 100, değer 150 -> %50 sapma, eşik %30 -> anomali VE yön "üzerinde".
        $sonuc = anomali_tespit_et(
            deger: 150.0,
            gecmisOrtalama: 100.0,
            gecmisAdet: 10,
            minGecmisOkuma: 5,
            esikYuzde: 30.0,
            pencereGun: 30
        );
        $this->assertTrue($sonuc['anomali']);
        $this->assertSame('üzerinde', $sonuc['yon']);
        $this->assertEqualsWithDelta(50.0, $sonuc['sapma_yuzde'], 0.0001);
        $this->assertStringContainsString('üzerinde', $sonuc['aciklama']);
    }

    public function test_esigin_altina_dusen_sapma_asagi_yon_olarak_isaretlenir(): void
    {
        // Ortalama 100, değer 40 -> %60 sapma, eşik %30 -> anomali VE yön "altında".
        $sonuc = anomali_tespit_et(
            deger: 40.0,
            gecmisOrtalama: 100.0,
            gecmisAdet: 10,
            minGecmisOkuma: 5,
            esikYuzde: 30.0,
            pencereGun: 30
        );
        $this->assertTrue($sonuc['anomali']);
        $this->assertSame('altında', $sonuc['yon']);
    }

    public function test_negatif_veya_sifir_ortalama_anomali_sayilmaz(): void
    {
        // gecmisOrtalama <= 0 durumu (teorik olarak DB'de oluşmamalı ama
        // fonksiyon savunmacı davranmalı) bölme hatasına yol açmamalı.
        $sonuc = anomali_tespit_et(
            deger: 10.0,
            gecmisOrtalama: 0.0,
            gecmisAdet: 10,
            minGecmisOkuma: 5,
            esikYuzde: 30.0,
            pencereGun: 30
        );
        $this->assertFalse($sonuc['anomali']);
    }

    // ---------------------------------------------------------------
    // verimlilik_ekle()
    // ---------------------------------------------------------------

    public function test_verimlilik_hesaplanir_ve_sapma_dogru_bulunur(): void
    {
        $ozet = [
            ['id' => 1, 'name' => 'TM1', 'region' => 'X', 'toplam_kwh' => '200', 'toplam_m3' => '100'],
        ];
        $hedefMap = [1 => 1.5];

        $sonuc = verimlilik_ekle($ozet, $hedefMap);

        $this->assertCount(1, $sonuc);
        $this->assertEqualsWithDelta(2.0, $sonuc[0]['verimlilik'], 0.0001); // 200/100
        $this->assertEqualsWithDelta(1.5, $sonuc[0]['hedef'], 0.0001);
        // (2.0 - 1.5) / 1.5 * 100 = %33.33
        $this->assertEqualsWithDelta(33.333, $sonuc[0]['sapma'], 0.01);
    }

    public function test_su_hacmi_sifirsa_verimlilik_null_doner(): void
    {
        $ozet = [
            ['id' => 1, 'name' => 'TM1', 'region' => 'X', 'toplam_kwh' => '50', 'toplam_m3' => '0'],
        ];
        $sonuc = verimlilik_ekle($ozet, []);

        $this->assertNull($sonuc[0]['verimlilik']);
        $this->assertNull($sonuc[0]['sapma']);
    }

    public function test_hedef_tanimli_degilse_sapma_null_doner(): void
    {
        $ozet = [
            ['id' => 1, 'name' => 'TM1', 'region' => 'X', 'toplam_kwh' => '50', 'toplam_m3' => '10'],
        ];
        $sonuc = verimlilik_ekle($ozet, []); // hedefMap boş

        $this->assertEqualsWithDelta(5.0, $sonuc[0]['verimlilik'], 0.0001);
        $this->assertNull($sonuc[0]['hedef']);
        $this->assertNull($sonuc[0]['sapma']);
    }

    // ---------------------------------------------------------------
    // verimlilige_gore_sirala()
    // ---------------------------------------------------------------

    public function test_siralama_en_verimsizden_en_verimliye(): void
    {
        $liste = [
            ['name' => 'Verimli', 'verimlilik' => 0.5],
            ['name' => 'Verimsiz', 'verimlilik' => 2.0],
            ['name' => 'Orta', 'verimlilik' => 1.0],
        ];

        $sirali = verimlilige_gore_sirala($liste);

        $this->assertSame(['Verimsiz', 'Orta', 'Verimli'], array_column($sirali, 'name'));
    }

    public function test_verimlilik_null_olanlar_listenin_sonuna_atilir(): void
    {
        $liste = [
            ['name' => 'VeriYok', 'verimlilik' => null],
            ['name' => 'Verimli', 'verimlilik' => 0.5],
        ];

        $sirali = verimlilige_gore_sirala($liste);

        $this->assertSame('Verimli', $sirali[0]['name']);
        $this->assertSame('VeriYok', $sirali[1]['name']);
    }

    // ---------------------------------------------------------------
    // maliyet_satirlari_olustur()
    // ---------------------------------------------------------------

    public function test_maliyet_ve_tasarruf_dogru_hesaplanir(): void
    {
        // 100 kWh tüketim, hedef 0.4 kWh/m3, su hacmi 100 m3 -> hedefte
        // tüketilecek kWh = 40. Gerçek 100 > 40, tasarruf potansiyeli 60 kWh.
        $ozet = [
            ['id' => 1, 'name' => 'TM1', 'region' => 'X', 'toplam_kwh' => '100', 'toplam_m3' => '100'],
        ];
        $hedefMap = [1 => 0.4];
        $fiyat = 2.0; // TL/kWh

        $sonuc = maliyet_satirlari_olustur($ozet, $hedefMap, $fiyat);

        $this->assertEqualsWithDelta(200.0, $sonuc['genel_maliyet'], 0.0001); // 100 kWh * 2 TL
        $this->assertEqualsWithDelta(60.0, $sonuc['satirlar'][0]['tasarruf_kwh'], 0.0001);
        $this->assertEqualsWithDelta(120.0, $sonuc['genel_tasarruf'], 0.0001); // 60 kWh * 2 TL
    }

    public function test_hedefin_altinda_kalan_istasyonda_tasarruf_sifirdir(): void
    {
        // Gerçek tüketim (50) hedefte olması gerekenden (100*0.4=40) az değil,
        // fazla değilse tasarruf 0 olmalı. Burada gerçek < hedef durumunu test
        // ediyoruz: 30 kWh gerçek, hedef 40 kWh -> zaten hedefin altında.
        $ozet = [
            ['id' => 1, 'name' => 'TM1', 'region' => 'X', 'toplam_kwh' => '30', 'toplam_m3' => '100'],
        ];
        $hedefMap = [1 => 0.4];

        $sonuc = maliyet_satirlari_olustur($ozet, $hedefMap, 2.0);

        $this->assertEqualsWithDelta(0.0, $sonuc['satirlar'][0]['tasarruf_kwh'], 0.0001);
    }

    public function test_fiyat_tanimsizsa_maliyet_null_doner(): void
    {
        $ozet = [
            ['id' => 1, 'name' => 'TM1', 'region' => 'X', 'toplam_kwh' => '100', 'toplam_m3' => '100'],
        ];
        $sonuc = maliyet_satirlari_olustur($ozet, [1 => 0.4], null);

        $this->assertNull($sonuc['satirlar'][0]['maliyet']);
        $this->assertEqualsWithDelta(0.0, $sonuc['genel_maliyet'], 0.0001);
    }

    public function test_hedef_carpani_iyimser_senaryoda_daha_fazla_tasarruf_gosterir(): void
    {
        $ozet = [
            ['id' => 1, 'name' => 'TM1', 'region' => 'X', 'toplam_kwh' => '100', 'toplam_m3' => '100'],
        ];
        $hedefMap = [1 => 0.5];

        $mevcut = maliyet_satirlari_olustur($ozet, $hedefMap, 2.0, 1.0);
        $iyimser = maliyet_satirlari_olustur($ozet, $hedefMap, 2.0, 0.85); // hedefin %15 altı

        // Daha sıkı (düşük) bir hedef, daha fazla potansiyel tasarruf göstermeli.
        $this->assertGreaterThan($mevcut['genel_tasarruf'], $iyimser['genel_tasarruf']);
    }

    // ---------------------------------------------------------------
    // dogrusal_trend()
    // ---------------------------------------------------------------

    public function test_mukemmel_dogrusal_veride_egim_ve_kesisim_dogru_bulunur(): void
    {
        // y = 2x + 1 -> x=0..4 için y = 1,3,5,7,9
        $noktalar = [0 => 1.0, 1 => 3.0, 2 => 5.0, 3 => 7.0, 4 => 9.0];

        $trend = dogrusal_trend($noktalar);

        $this->assertNotNull($trend);
        $this->assertEqualsWithDelta(2.0, $trend['egim'], 0.0001);
        $this->assertEqualsWithDelta(1.0, $trend['kesisim'], 0.0001);
    }

    public function test_tek_nokta_ile_trend_hesaplanamaz(): void
    {
        $this->assertNull(dogrusal_trend([0 => 5.0]));
    }

    public function test_null_degerler_atlanir(): void
    {
        $noktalar = [0 => 1.0, 1 => null, 2 => 5.0, 3 => null, 4 => 9.0];
        // Kalan noktalar (0,1),(2,5),(4,9) hâlâ y=2x+1 doğrusunda.
        $trend = dogrusal_trend($noktalar);

        $this->assertNotNull($trend);
        $this->assertEqualsWithDelta(2.0, $trend['egim'], 0.0001);
    }

    public function test_ayni_x_degerleriyle_trend_hesaplanamaz(): void
    {
        // Tüm x değerleri aynıysa (0) eğim tanımsızdır.
        $noktalar = [0 => 1.0, 0 => 2.0];
        $this->assertNull(dogrusal_trend($noktalar));
    }

    // ---------------------------------------------------------------
    // yillik_karsilastirma_olustur()
    // ---------------------------------------------------------------

    public function test_yillik_fark_yuzdesi_dogru_hesaplanir(): void
    {
        $yil1 = [1 => ['kwh' => 100.0, 'm3' => 50.0]];
        for ($ay = 2; $ay <= 12; $ay++) {
            $yil1[$ay] = ['kwh' => 0.0, 'm3' => 0.0];
        }
        $yil2 = [1 => ['kwh' => 150.0, 'm3' => 40.0]];
        for ($ay = 2; $ay <= 12; $ay++) {
            $yil2[$ay] = ['kwh' => 0.0, 'm3' => 0.0];
        }

        $sonuc = yillik_karsilastirma_olustur($yil1, $yil2);

        $this->assertEqualsWithDelta(50.0, $sonuc[1]['kwh_fark_yuzde'], 0.0001);  // +%50
        $this->assertEqualsWithDelta(-20.0, $sonuc[1]['m3_fark_yuzde'], 0.0001);  // -%20
    }

    public function test_ilk_yil_verisi_yoksa_fark_yuzdesi_null_doner(): void
    {
        $yil1 = [];
        $yil2 = [];
        for ($ay = 1; $ay <= 12; $ay++) {
            $yil1[$ay] = ['kwh' => 0.0, 'm3' => 0.0];
            $yil2[$ay] = ['kwh' => 100.0, 'm3' => 50.0];
        }

        $sonuc = yillik_karsilastirma_olustur($yil1, $yil2);

        // yil1 ay verisi 0 olduğu için bölme yapılmaz, null dönmeli.
        $this->assertNull($sonuc[1]['kwh_fark_yuzde']);
        $this->assertNull($sonuc[1]['m3_fark_yuzde']);
    }
}