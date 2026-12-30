<?php
/**
 * hesaplama.php
 * dashboard.php, karsilastirma.php, Maliyet.php, export_karsilastirma.php ve
 * export_karsilastirma_pdf.php içinde birebir tekrarlanan sorgu ve hesaplama
 * mantığının toplandığı ortak dosya - FAZ 7 (kod sadeleştirme).
 *
 * Bu dosya kendi başına config.php'ye bağımlı değildir (fonksiyonlara $pdo
 * parametre olarak geçilir) — sadece bir yardımcı fonksiyon kütüphanesidir.
 */

/**
 * Seçilen tarih aralığında, aktif istasyonların elektrik/su toplamlarını döner.
 * Dönen her satır: id, name, region, toplam_kwh, toplam_m3 (ham sütun adlarıyla,
 * dashboard.php ve Maliyet.php'nin HTML kısmı bu adları kullanmaya devam eder).
 *
 * @param bool $isimeSirali true ise sonuçlar istasyon adına göre sıralanır
 *                          (dashboard/Maliyet); false ise sıralama sonradan
 *                          verimliliğe göre yapılacaksa gereksizdir (karsilastirma/export).
 */
function istasyon_tuketim_ozeti(PDO $pdo, string $baslangic, string $bitis, bool $isimeSirali = false): array {
    $siralamaSql = $isimeSirali ? ' ORDER BY s.name ASC' : '';

    $stmt = $pdo->prepare(
        "SELECT
            s.id,
            s.name,
            s.region,
            SUM(CASE WHEN m.meter_type = 'electricity' THEN r.value ELSE 0 END) AS toplam_kwh,
            SUM(CASE WHEN m.meter_type = 'water' THEN r.value ELSE 0 END) AS toplam_m3
         FROM stations s
         LEFT JOIN meters m ON m.station_id = s.id AND m.is_active = 1
         LEFT JOIN readings r ON r.meter_id = m.id
            AND r.reading_date BETWEEN :baslangic AND :bitis
         WHERE s.is_active = 1
         GROUP BY s.id, s.name, s.region" . $siralamaSql
    );
    $stmt->execute([':baslangic' => $baslangic, ':bitis' => $bitis]);
    return $stmt->fetchAll();
}

/**
 * Geçerlilik tarihine göre artan sıralı kayıtlardan, verilen günde geçerli olan
 * değeri döner. Gün, tanımlı ilk kayıttan da eskiyse ilk kayıt kullanılır
 * (aksi halde sistem kurulmadan önceki dönemlerin raporu hesaplanamazdı).
 *
 * @param array<int, array{valid_from: string, deger: float}> $kayitlar
 */
function tarihte_gecerli_deger(array $kayitlar, string $tarih): ?float {
    if (empty($kayitlar)) {
        return null;
    }
    $deger = (float)$kayitlar[0]['deger'];
    foreach ($kayitlar as $k) {
        if ($k['valid_from'] > $tarih) {
            break;
        }
        $deger = (float)$k['deger'];
    }
    return $deger;
}

/** Bugüne kadar yürürlüğe girmiş birim fiyatlar (ileri tarihliler hariç), eskiden yeniye. */
function fiyat_kayitlari(PDO $pdo): array {
    $stmt = $pdo->prepare(
        "SELECT valid_from, price_tl_per_kwh AS deger FROM energy_prices
         WHERE valid_from <= :bugun ORDER BY valid_from ASC, id ASC"
    );
    $stmt->execute([':bugun' => date('Y-m-d')]);
    return $stmt->fetchAll(PDO::FETCH_ASSOC);
}

/** Bugüne kadar yürürlüğe girmiş hedefler: [station_id => eskiden yeniye kayıtlar]. */
function hedef_kayitlari(PDO $pdo): array {
    $stmt = $pdo->prepare(
        "SELECT station_id, valid_from, target_kwh_per_m3 AS deger FROM efficiency_targets
         WHERE valid_from <= :bugun ORDER BY valid_from ASC, id ASC"
    );
    $stmt->execute([':bugun' => date('Y-m-d')]);
    return $stmt->fetchAll(PDO::FETCH_GROUP | PDO::FETCH_ASSOC);
}

/** İstasyon ve gün bazında elektrik/su toplamları (yalnızca aktif sayaçlar). */
function gunluk_istasyon_tuketimi(PDO $pdo, string $baslangic, string $bitis): array {
    $stmt = $pdo->prepare(
        "SELECT m.station_id, r.reading_date,
                SUM(CASE WHEN m.meter_type = 'electricity' THEN r.value ELSE 0 END) AS kwh,
                SUM(CASE WHEN m.meter_type = 'water' THEN r.value ELSE 0 END) AS m3
         FROM readings r
         JOIN meters m ON m.id = r.meter_id AND m.is_active = 1
         WHERE r.reading_date BETWEEN :baslangic AND :bitis
         GROUP BY m.station_id, r.reading_date"
    );
    $stmt->execute([':baslangic' => $baslangic, ':bitis' => $bitis]);
    return $stmt->fetchAll(PDO::FETCH_ASSOC);
}

/**
 * İstasyon başına BUGÜN geçerli verimlilik hedefini [station_id => hedef] olarak döner.
 * Geçmiş bir dönemi değerlendirirken donem_hedef_map() kullanılmalı.
 */
function guncel_hedef_map(PDO $pdo): array {
    $hedefMap = [];
    foreach (hedef_kayitlari($pdo) as $stationId => $kayitlar) {
        $hedefMap[$stationId] = (float)end($kayitlar)['deger'];
    }
    return $hedefMap;
}

/**
 * Seçilen dönemde geçerli olan hedefi [station_id => hedef] olarak döner. Hedef
 * dönem içinde değiştiyse, günlük su hacmine göre ağırlıklı ortalaması alınır;
 * su okuması yoksa dönem sonundaki hedef kullanılır.
 */
function donem_hedef_map(PDO $pdo, string $baslangic, string $bitis): array {
    $kayitlar = hedef_kayitlari($pdo);
    $hedefM3 = [];
    $toplamM3 = [];
    foreach (gunluk_istasyon_tuketimi($pdo, $baslangic, $bitis) as $g) {
        $id = $g['station_id'];
        $hedef = tarihte_gecerli_deger($kayitlar[$id] ?? [], $g['reading_date']);
        if ($hedef !== null) {
            $hedefM3[$id] = ($hedefM3[$id] ?? 0.0) + (float)$g['m3'] * $hedef;
            $toplamM3[$id] = ($toplamM3[$id] ?? 0.0) + (float)$g['m3'];
        }
    }

    $sonuc = [];
    foreach ($kayitlar as $id => $istasyonKayitlari) {
        $sonuc[$id] = ($toplamM3[$id] ?? 0.0) > 0
            ? $hedefM3[$id] / $toplamM3[$id]
            : tarihte_gecerli_deger($istasyonKayitlari, $bitis);
    }
    return $sonuc;
}

/**
 * istasyon_tuketim_ozeti() satırlarına, o dönemdeki tüketimin ağırlıklı ortalama
 * birim fiyatını ('birim_fiyat') ekler. Her okuma kendi tarihindeki fiyatla
 * çarpılmış olur; fiyat sonradan değişse de geçmiş dönem maliyeti değişmez.
 */
function donem_fiyati_ekle(PDO $pdo, array $ozet, string $baslangic, string $bitis): array {
    $kayitlar = fiyat_kayitlari($pdo);
    $tutar = [];
    $toplamKwh = [];
    foreach (gunluk_istasyon_tuketimi($pdo, $baslangic, $bitis) as $g) {
        $id = $g['station_id'];
        $fiyat = tarihte_gecerli_deger($kayitlar, $g['reading_date']);
        if ($fiyat !== null) {
            $tutar[$id] = ($tutar[$id] ?? 0.0) + (float)$g['kwh'] * $fiyat;
            $toplamKwh[$id] = ($toplamKwh[$id] ?? 0.0) + (float)$g['kwh'];
        }
    }
    foreach ($ozet as &$s) {
        $id = $s['id'];
        $s['birim_fiyat'] = ($toplamKwh[$id] ?? 0.0) > 0
            ? $tutar[$id] / $toplamKwh[$id]
            : tarihte_gecerli_deger($kayitlar, $bitis);
    }
    unset($s);
    return $ozet;
}

/**
 * Yeni bir fiyat/hedefi geçmişe ekler ve bitiş tarihlerini baştan hesaplar; böylece
 * geriye dönük ya da ileri tarihli girişler geçmişi bozmaz. Aynı başlangıç
 * tarihli kayıt varsa yenisi eklenmez, mevcut kaydın değeri düzeltilir.
 * Çağıran taraf işlemi bir transaction içinde yürütmelidir.
 */
function gecerlilik_kaydi_ekle(PDO $pdo, string $tablo, float $deger, string $gecerliden, ?int $stationId = null): void {
    $kolonlar = ['energy_prices' => 'price_tl_per_kwh', 'efficiency_targets' => 'target_kwh_per_m3'];
    if (!isset($kolonlar[$tablo])) {
        throw new InvalidArgumentException('Bilinmeyen tablo: ' . $tablo);
    }
    $kolon = $kolonlar[$tablo];
    $kosul = $stationId !== null ? 'WHERE station_id = :station_id' : '';
    $prm   = $stationId !== null ? [':station_id' => $stationId] : [];

    $sec = $pdo->prepare("SELECT id, valid_from FROM $tablo $kosul ORDER BY valid_from ASC, id ASC FOR UPDATE");
    $sec->execute($prm);
    $mevcutId = null;
    foreach ($sec->fetchAll(PDO::FETCH_ASSOC) as $k) {
        if ($k['valid_from'] === $gecerliden) {
            $mevcutId = (int)$k['id'];
        }
    }

    if ($mevcutId !== null) {
        $pdo->prepare("UPDATE $tablo SET $kolon = :deger WHERE id = :id")
            ->execute([':deger' => $deger, ':id' => $mevcutId]);
    } elseif ($stationId !== null) {
        $pdo->prepare("INSERT INTO $tablo (station_id, $kolon, valid_from) VALUES (:station_id, :deger, :gecerliden)")
            ->execute([':station_id' => $stationId, ':deger' => $deger, ':gecerliden' => $gecerliden]);
    } else {
        $pdo->prepare("INSERT INTO $tablo ($kolon, valid_from) VALUES (:deger, :gecerliden)")
            ->execute([':deger' => $deger, ':gecerliden' => $gecerliden]);
    }

    // Her kaydın bitişi, bir sonraki kaydın başlangıcından önceki gündür.
    $sec->execute($prm);
    $kayitlar = $sec->fetchAll(PDO::FETCH_ASSOC);
    $guncelle = $pdo->prepare("UPDATE $tablo SET valid_to = :bitis WHERE id = :id");
    foreach ($kayitlar as $i => $k) {
        $sonraki = $kayitlar[$i + 1]['valid_from'] ?? null;
        $guncelle->execute([
            ':bitis' => $sonraki !== null ? (new DateTime($sonraki))->modify('-1 day')->format('Y-m-d') : null,
            ':id'    => $k['id'],
        ]);
    }
}

/**
 * istasyon_tuketim_ozeti() çıktısını verimlilik/hedef/sapma alanlarıyla zenginleştirir.
 * Dönen her satır: id, name, region, kwh, m3, verimlilik, hedef, sapma
 * (karsilastirma.php ve export dosyalarının kullandığı ortak biçim).
 */
function verimlilik_ekle(array $ozet, array $hedefMap): array {
    $sonuc = [];
    foreach ($ozet as $s) {
        $kwh = (float)$s['toplam_kwh'];
        $m3  = (float)$s['toplam_m3'];
        $verimlilik = $m3 > 0 ? $kwh / $m3 : null;
        $hedef = $hedefMap[$s['id']] ?? null;
        $sapmaYuzde = ($verimlilik !== null && $hedef !== null && $hedef > 0)
            ? (($verimlilik - $hedef) / $hedef) * 100
            : null;

        $sonuc[] = [
            'id'         => $s['id'],
            'name'       => $s['name'],
            'region'     => $s['region'],
            'kwh'        => $kwh,
            'm3'         => $m3,
            'verimlilik' => $verimlilik,
            'hedef'      => $hedef,
            'sapma'      => $sapmaYuzde,
        ];
    }
    return $sonuc;
}

/**
 * verimlilik_ekle() çıktısını en verimsizden en verimliye sıralar; verimlilik
 * hesaplanamayan (su hacmi 0 olan) istasyonlar listenin sonuna atılır.
 */
function verimlilige_gore_sirala(array $liste): array {
    usort($liste, function ($a, $b) {
        if ($a['verimlilik'] === null && $b['verimlilik'] === null) return 0;
        if ($a['verimlilik'] === null) return 1;
        if ($b['verimlilik'] === null) return -1;
        return $b['verimlilik'] <=> $a['verimlilik'];
    });
    return $liste;
}

/**
 * Şu an geçerli kWh birim fiyatını (TL/kWh) döner, tanımlı değilse null.
 */
function guncel_birim_fiyat(PDO $pdo): ?float {
    $kayitlar = fiyat_kayitlari($pdo);
    return !empty($kayitlar) ? (float)end($kayitlar)['deger'] : null;
}

/**
 * İstasyon tüketim özetinden (istasyon_tuketim_ozeti çıktısı) maliyet ve
 * "hedefte olsaydı" tasarruf tahminini hesaplar - Maliyet.php'ye özgü.
 *
 * @param float $hedefCarpani Hedef değerine uygulanan çarpan - FAZ 7 (çoklu
 *              senaryo). 1.0 = mevcut hedefin aynısı, 1.0'dan küçük = daha sıkı
 *              (iyimser) bir hedef varsayımı, 1.0'dan büyük = daha gevşek
 *              (kötümser/muhafazakâr) bir hedef varsayımı. Yalnızca tasarruf
 *              hesabını etkiler — gerçek maliyet (mevcut tüketim × fiyat)
 *              senaryodan bağımsızdır ve değişmez.
 *
 * @return array{satirlar: array, genel_maliyet: float, genel_tasarruf: float}
 */
function maliyet_satirlari_olustur(array $ozet, array $hedefMap, ?float $guncelFiyat, float $hedefCarpani = 1.0): array {
    $satirlar = [];
    $genelMaliyet = 0.0;
    $genelTasarruf = 0.0;

    foreach ($ozet as $s) {
        $kwh = (float)$s['toplam_kwh'];
        $m3  = (float)$s['toplam_m3'];
        $hedef = $hedefMap[$s['id']] ?? null;
        $hedefEfektif = ($hedef !== null) ? $hedef * $hedefCarpani : null;

        // donem_fiyati_ekle() çağrıldıysa dönemin kendi fiyatı, yoksa verilen fiyat.
        $fiyat = $guncelFiyat !== null ? (float)($s['birim_fiyat'] ?? $guncelFiyat) : null;
        $maliyet = ($fiyat !== null) ? $kwh * $fiyat : null;

        // Hedefe ulaşılsaydı tüketilecek kWh: su hacmi × efektif hedef verimlilik
        $hedefKwh = ($hedefEfektif !== null) ? $m3 * $hedefEfektif : null;
        $tasarrufKwh = ($hedefKwh !== null && $kwh > $hedefKwh) ? ($kwh - $hedefKwh) : 0.0;
        $tasarrufTl = ($fiyat !== null) ? $tasarrufKwh * $fiyat : null;

        if ($maliyet !== null) {
            $genelMaliyet += $maliyet;
        }
        if ($tasarrufTl !== null) {
            $genelTasarruf += $tasarrufTl;
        }

        $satirlar[] = [
            'name'         => $s['name'],
            'region'       => $s['region'],
            'kwh'          => $kwh,
            'm3'           => $m3,
            'hedef'        => $hedef,
            'maliyet'      => $maliyet,
            'tasarruf_kwh' => $tasarrufKwh,
            'tasarruf_tl'  => $tasarrufTl,
        ];
    }

    return [
        'satirlar'       => $satirlar,
        'genel_maliyet'  => $genelMaliyet,
        'genel_tasarruf' => $genelTasarruf,
    ];
}

/**
 * Mali analizde kullanılan sabit hedef senaryoları - FAZ 7 (çoklu hedef/fiyat
 * senaryosu). Her senaryo, mevcut verimlilik hedeflerine uygulanacak bir
 * çarpan tanımlar. Gerçek zaman dilimi bazlı (gündüz/gece) tarife verisi şu an
 * veri modelinde (readings günlük toplam, saatlik değil) tutulmadığından, bu
 * ilk sürüm "iyimser / mevcut / kötümser hedef" karşılaştırmasına odaklanır.
 */
function hedef_senaryolari(): array {
    return [
        'iyimser' => [
            'etiket'    => 'İyimser',
            'carpan'    => 0.85,
            'aciklama'  => 'Hedefin %15 altına inilebilse (ör. ekipman/verimlilik iyileştirmesiyle) elde edilecek tasarruf.',
        ],
        'mevcut' => [
            'etiket'    => 'Mevcut Hedef',
            'carpan'    => 1.00,
            'aciklama'  => 'İstasyonlar için şu an tanımlı olan hedeflere göre hesaplanan tasarruf.',
        ],
        'kotumser' => [
            'etiket'    => 'Kötümser',
            'carpan'    => 1.15,
            'aciklama'  => 'Hedefin %15 üzerinde, daha muhafazakâr bir seviyede kalınsa bile elde edilecek tasarruf.',
        ],
    ];
}

/**
 * hedef_senaryolari() tanımlarını kullanarak her senaryo için toplam potansiyel
 * tasarrufu hesaplar. $guncelFiyat tanımlı değilse boş dizi döner (Maliyet.php
 * bu durumda zaten senaryo panelini göstermiyor).
 *
 * @return array<string, array{etiket:string, aciklama:string, carpan:float, tasarruf:float}>
 */
function senaryo_karsilastirmasi_olustur(array $ozet, array $hedefMap, ?float $guncelFiyat): array {
    if ($guncelFiyat === null) {
        return [];
    }

    $sonuclar = [];
    foreach (hedef_senaryolari() as $anahtar => $tanim) {
        $hesap = maliyet_satirlari_olustur($ozet, $hedefMap, $guncelFiyat, $tanim['carpan']);
        $sonuclar[$anahtar] = [
            'etiket'   => $tanim['etiket'],
            'aciklama' => $tanim['aciklama'],
            'carpan'   => $tanim['carpan'],
            'tasarruf' => $hesap['genel_tasarruf'],
        ];
    }
    return $sonuclar;
}

/**
 * Belirtilen yılın her ayı için aktif istasyonların toplam elektrik (kWh) ve
 * su (m³) tüketimini döner - FAZ 7 (yıllık karşılaştırma).
 * Dönen dizi: [1 => ['kwh'=>.., 'm3'=>..], 2 => [...], ..., 12 => [...]]
 * Veri olmayan aylar için kwh/m3 sıfır olarak döner (grafik/tablo boşluksuz kalsın diye).
 */
function yillik_aylik_ozet(PDO $pdo, int $yil): array {
    $stmt = $pdo->prepare(
        "SELECT
            MONTH(r.reading_date) AS ay,
            SUM(CASE WHEN m.meter_type = 'electricity' THEN r.value ELSE 0 END) AS toplam_kwh,
            SUM(CASE WHEN m.meter_type = 'water' THEN r.value ELSE 0 END) AS toplam_m3
         FROM readings r
         JOIN meters m ON m.id = r.meter_id AND m.is_active = 1
         JOIN stations s ON s.id = m.station_id AND s.is_active = 1
         WHERE YEAR(r.reading_date) = :yil
         GROUP BY MONTH(r.reading_date)"
    );
    $stmt->execute([':yil' => $yil]);
    $satirlar = $stmt->fetchAll(PDO::FETCH_ASSOC);

    $sonuc = [];
    for ($ay = 1; $ay <= 12; $ay++) {
        $sonuc[$ay] = ['kwh' => 0.0, 'm3' => 0.0];
    }
    foreach ($satirlar as $s) {
        $ay = (int)$s['ay'];
        $sonuc[$ay] = [
            'kwh' => (float)$s['toplam_kwh'],
            'm3'  => (float)$s['toplam_m3'],
        ];
    }
    return $sonuc;
}

/**
 * İki yılın aylık özetlerini (yillik_aylik_ozet çıktıları) birleştirip her ay
 * için yıl1 -> yıl2 fark yüzdesini hesaplar - yillik_karsilastirma.php'ye özgü.
 * Yıl1 değeri 0 ise (o ay hiç veri yoksa) fark yüzdesi null döner (bölme hatası
 * olmasın ve tabloda '-' gösterilebilsin diye).
 *
 * @return array 1..12 => ['kwh1'=>, 'kwh2'=>, 'kwh_fark_yuzde'=>?float,
 *                         'm3_1'=>, 'm3_2'=>, 'm3_fark_yuzde'=>?float]
 */
function yillik_karsilastirma_olustur(array $ozetYil1, array $ozetYil2): array {
    $sonuc = [];
    for ($ay = 1; $ay <= 12; $ay++) {
        $kwh1 = $ozetYil1[$ay]['kwh'] ?? 0.0;
        $kwh2 = $ozetYil2[$ay]['kwh'] ?? 0.0;
        $m3_1 = $ozetYil1[$ay]['m3'] ?? 0.0;
        $m3_2 = $ozetYil2[$ay]['m3'] ?? 0.0;

        $kwhFark = ($kwh1 > 0) ? (($kwh2 - $kwh1) / $kwh1) * 100 : null;
        $m3Fark  = ($m3_1 > 0) ? (($m3_2 - $m3_1) / $m3_1) * 100 : null;

        $sonuc[$ay] = [
            'kwh1' => $kwh1, 'kwh2' => $kwh2, 'kwh_fark_yuzde' => $kwhFark,
            'm3_1' => $m3_1, 'm3_2' => $m3_2, 'm3_fark_yuzde' => $m3Fark,
        ];
    }
    return $sonuc;
}

/**
 * Basit doğrusal regresyon (en küçük kareler yöntemi) - FAZ 7 (trend tahmini).
 * $noktalar: [x => y] şeklinde, x ekseni gün indeksi (0,1,2,...), y ekseni
 * ölçüm değeri olan bir dizi. null değerler otomatik atlanır.
 * En az 2 geçerli nokta yoksa, ya da tüm x değerleri aynıysa (eğim tanımsız
 * olur) null döner.
 *
 * @param array<int, float|null> $noktalar
 * @return array{egim: float, kesisim: float}|null
 */
function dogrusal_trend(array $noktalar): ?array {
    $xToplam = 0.0; $yToplam = 0.0; $xyToplam = 0.0; $xkareToplam = 0.0; $n = 0;
    foreach ($noktalar as $x => $y) {
        if ($y === null) {
            continue;
        }
        $x = (float)$x;
        $y = (float)$y;
        $xToplam += $x;
        $yToplam += $y;
        $xyToplam += $x * $y;
        $xkareToplam += $x * $x;
        $n++;
    }
    if ($n < 2) {
        return null;
    }
    $payda = ($n * $xkareToplam) - ($xToplam * $xToplam);
    if (abs($payda) < 1e-9) {
        return null;
    }
    $egim = (($n * $xyToplam) - ($xToplam * $yToplam)) / $payda;
    $kesisim = ($yToplam - ($egim * $xToplam)) / $n;
    return ['egim' => $egim, 'kesisim' => $kesisim];
}

/**
 * Tarih bazlı bir seriden (reading_date => değer) basit doğrusal trend
 * projeksiyonu üretir - istasyon_detay.php'nin "Tüketim Trendi" grafiğinde
 * kullanılır. Serideki ilk tarihi gün 0 kabul edip trendi hesaplar, ardından
 * son tarihten itibaren $ileriGunSayisi kadar günü ileri projekte eder.
 * Negatif tüketim mantıksız olduğundan, tahmin değerleri 0'ın altına inmez.
 *
 * @param array<string, float> $gunlukDegerler tarih (Y-m-d) => değer (null olmayan)
 * @return array{egim_gunluk: float, tahmin_tarihleri: string[], tahmin_degerleri: float[]}|null
 */
function trend_projeksiyonu_olustur(array $gunlukDegerler, int $ileriGunSayisi = 14): ?array {
    if (empty($gunlukDegerler)) {
        return null;
    }

    $tarihler = array_keys($gunlukDegerler);
    $ilkTarih = new DateTime(reset($tarihler));

    $noktalar = [];
    foreach ($gunlukDegerler as $tarih => $deger) {
        $gunFarki = (int)$ilkTarih->diff(new DateTime($tarih))->days;
        $noktalar[$gunFarki] = $deger;
    }

    $trend = dogrusal_trend($noktalar);
    if ($trend === null) {
        return null;
    }

    $sonGunIndeksi = max(array_keys($noktalar));
    $sonTarih = new DateTime(end($tarihler));

    $tahminTarihleri = [];
    $tahminDegerleri = [];
    for ($i = 1; $i <= $ileriGunSayisi; $i++) {
        $gunIndeksi = $sonGunIndeksi + $i;
        $tahminTarih = (clone $sonTarih)->modify("+{$i} day");
        $tahminDeger = ($trend['egim'] * $gunIndeksi) + $trend['kesisim'];
        $tahminTarihleri[] = $tahminTarih->format('Y-m-d');
        $tahminDegerleri[] = max(0.0, $tahminDeger);
    }

    return [
        'egim_gunluk'      => $trend['egim'],
        'tahmin_tarihleri' => $tahminTarihleri,
        'tahmin_degerleri' => $tahminDegerleri,
    ];
}

/**
 * Bir okuma değerinin, aynı sayacın geçmiş ortalamasına göre anomali olup
 * olmadığını saf (veritabanına bağımsız) olarak hesaplar - FAZ 7 (test
 * altyapısı). sayac_okuma.php ve toplu_yukleme.php'de birebir kopyalanmış
 * olan mantığın ortak, birim testi yazılabilir hale getirilmiş versiyonu.
 *
 * @param float      $deger           Yeni girilen okuma değeri.
 * @param float|null $gecmisOrtalama  Aynı sayacın pencere içindeki geçmiş
 *                                    okumalarının ortalaması (yoksa null).
 * @param int        $gecmisAdet      Pencere içindeki geçmiş okuma sayısı.
 * @param int        $minGecmisOkuma  Anomali kararı verebilmek için gereken
 *                                    asgari geçmiş okuma sayısı (ANOMALI_MIN_GECMIS_OKUMA).
 * @param float      $esikYuzde       Anomali sayılması için gereken asgari
 *                                    sapma yüzdesi (ANOMALI_ESIK_YUZDE).
 * @param int        $pencereGun      Sadece açıklama metninde kullanılır (ANOMALI_PENCERE_GUN).
 *
 * @return array{anomali: bool, sapma_yuzde: float|null, yon: string|null, aciklama: string}
 */
function anomali_tespit_et(
    float $deger,
    ?float $gecmisOrtalama,
    int $gecmisAdet,
    int $minGecmisOkuma,
    float $esikYuzde,
    int $pencereGun
): array {
    // Yeterli geçmiş veri yoksa veya ortalama sıfır/negatifse anomali kararı
    // verilemez — bir sayaç için henüz yeterli tarihçe olmadığında ilk
    // okumaları yanlışlıkla anomali olarak damgalamamak için bilinçli davranış.
    if ($gecmisOrtalama === null || $gecmisAdet < $minGecmisOkuma || $gecmisOrtalama <= 0) {
        return ['anomali' => false, 'sapma_yuzde' => null, 'yon' => null, 'aciklama' => ''];
    }

    $sapmaYuzde = abs($deger - $gecmisOrtalama) / $gecmisOrtalama * 100;

    if ($sapmaYuzde <= $esikYuzde) {
        return ['anomali' => false, 'sapma_yuzde' => $sapmaYuzde, 'yon' => null, 'aciklama' => ''];
    }

    $yon = $deger > $gecmisOrtalama ? 'üzerinde' : 'altında';
    $aciklama = sprintf(
        'Son %d günlük ortalama (%s) değerinin %%%.0f %s.',
        $pencereGun, number_format($gecmisOrtalama, 2, ',', '.'), $sapmaYuzde, $yon
    );

    return ['anomali' => true, 'sapma_yuzde' => $sapmaYuzde, 'yon' => $yon, 'aciklama' => $aciklama];
}
/**
 * Bir sayaç için, verilen tarihteki yeni okumanın anomali olup olmadığını
 * uçtan uca kontrol eder: geçmiş ortalamayı veritabanından çeker ve
 * anomali_tespit_et() ile karar verir - FAZ 7 (devam, kod sadeleştirme).
 * sayac_okuma.php, toplu_yukleme.php ve api/okumalar.php'de birebir
 * kopyalanmış olan "geçmiş ortalama" sorgusunun ortak hali.
 *
 * ANOMALI_MIN_GECMIS_OKUMA, ANOMALI_ESIK_YUZDE, ANOMALI_PENCERE_GUN
 * sabitlerinin (config.php > define()) zaten yüklenmiş olması beklenir.
 *
 * @return array{anomali: bool, sapma_yuzde: float|null, yon: string|null, aciklama: string}
 */
function anomali_kontrolu_yap(PDO $pdo, int $meterId, string $tarih, float $deger): array {
    $stmt = $pdo->prepare(
        "SELECT AVG(value) AS ortalama, COUNT(*) AS adet
         FROM readings
         WHERE meter_id = :meter_id
           AND reading_date < :tarih
           AND reading_date >= DATE_SUB(:tarih2, INTERVAL " . ANOMALI_PENCERE_GUN . " DAY)"
    );
    $stmt->execute([
        ':meter_id' => $meterId,
        ':tarih'    => $tarih,
        ':tarih2'   => $tarih,
    ]);
    $gecmis = $stmt->fetch();

    if (!$gecmis) {
        return ['anomali' => false, 'sapma_yuzde' => null, 'yon' => null, 'aciklama' => ''];
    }

    return anomali_tespit_et(
        $deger,
        $gecmis['ortalama'] !== null ? (float)$gecmis['ortalama'] : null,
        (int)$gecmis['adet'],
        ANOMALI_MIN_GECMIS_OKUMA,
        (float)ANOMALI_ESIK_YUZDE,
        ANOMALI_PENCERE_GUN
    );
}

/**
 * Ay sonu hedef aşımı erken uyarısı - FAZ 8.
 * Mevcut ayın bugüne kadarki (ay başından itibaren) ortalama günlük kWh ve m³
 * tüketimini alıp, bu hız ay sonuna kadar aynen devam ederse ay sonunda
 * ulaşılacak toplamı basit doğrusal ölçekleme ile tahmin eder (regresyon değil,
 * "günlük ortalama × kalan gün" mantığı — az veriyle de kararlı çalışır).
 * Sadece PROJEKSİYONA göre hedefini aşması beklenen istasyonları döner.
 *
 * Ayın ilk birkaç gününde (varsayılan: 3 günden az veri varken) tahmin
 * güvenilir olmadığından hiç hesaplama yapılmaz — 'yeterli_veri' => false
 * ile bu durum ayrı olarak bildirilir, çağıran taraf isterse bir not gösterebilir.
 *
 * @param array<int,float> $hedefMap guncel_hedef_map() çıktısı
 * @return array{uyarilar: array, gun_gecen: int, gun_toplam: int, yeterli_veri: bool}
 */
function ay_sonu_hedef_uyarilari(PDO $pdo, array $hedefMap, int $minGunSayisi = 3): array {
    $bugun = new DateTime('today');
    $ayBaslangicTarih = (clone $bugun)->modify('first day of this month');
    $ayBitisTarih     = (clone $bugun)->modify('last day of this month');
    $gunToplam = (int)$ayBitisTarih->format('j');
    $gunGecen  = (int)$bugun->format('j');

    if ($gunGecen < $minGunSayisi) {
        return ['uyarilar' => [], 'gun_gecen' => $gunGecen, 'gun_toplam' => $gunToplam, 'yeterli_veri' => false];
    }

    $ozet = istasyon_tuketim_ozeti($pdo, $ayBaslangicTarih->format('Y-m-d'), $bugun->format('Y-m-d'), true);

    $uyarilar = [];
    foreach ($ozet as $s) {
        $hedef    = $hedefMap[$s['id']] ?? null;
        $kwhSimdi = (float)$s['toplam_kwh'];
        $m3Simdi  = (float)$s['toplam_m3'];

        // Hedefi olmayan ya da bu ay hiç su okuması girilmemiş (verimlilik
        // hesaplanamayan) istasyonlar için bir tahmin yapılamaz.
        if ($hedef === null || $m3Simdi <= 0) {
            continue;
        }

        $projeksiyonKwh = ($kwhSimdi / $gunGecen) * $gunToplam;
        $projeksiyonM3  = ($m3Simdi / $gunGecen) * $gunToplam;
        $projeksiyonVerimlilik = $projeksiyonM3 > 0 ? $projeksiyonKwh / $projeksiyonM3 : null;

        // Sadece ay sonunda hedefi AŞMASI beklenenler listelenir — henüz
        // aşmamış ya da aşması hiç beklenmeyen istasyonlar sessizce atlanır.
        if ($projeksiyonVerimlilik === null || $projeksiyonVerimlilik <= $hedef) {
            continue;
        }

        $uyarilar[] = [
            'id'                     => $s['id'],
            'name'                   => $s['name'],
            'region'                 => $s['region'],
            'kwh_simdi'              => $kwhSimdi,
            'm3_simdi'               => $m3Simdi,
            'projeksiyon_kwh'        => $projeksiyonKwh,
            'projeksiyon_m3'         => $projeksiyonM3,
            'projeksiyon_verimlilik' => $projeksiyonVerimlilik,
            'hedef'                  => $hedef,
            'sapma_yuzde'            => (($projeksiyonVerimlilik - $hedef) / $hedef) * 100,
        ];
    }

    usort($uyarilar, fn($a, $b) => $b['sapma_yuzde'] <=> $a['sapma_yuzde']);

    return [
        'uyarilar'     => $uyarilar,
        'gun_gecen'    => $gunGecen,
        'gun_toplam'   => $gunToplam,
        'yeterli_veri' => true,
    ];
}