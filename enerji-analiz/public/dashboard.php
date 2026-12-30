<?php
/**
 * dashboard.php
 * Genel bakış - tüm istasyonların son 30 günlük tüketim ve verimlilik özeti - FAZ 1
 * FAZ 7: tekrarlayan sorgu mantığı includes/hesaplama.php'ye, sidebar includes/sidebar.php'ye taşındı.
 * FAZ 8: "Ay Sonu Tahmini — Hedef Aşımı Uyarısı" paneli eklendi
 * (includes/hesaplama.php > ay_sonu_hedef_uyarilari()). Bu panel, üstteki tarih
 * filtresinden (Son 30 Gün vb.) bağımsızdır — her zaman İÇİNDE BULUNULAN
 * takvim ayını baz alır, çünkü "ay sonu" kavramı ancak böyle anlamlı olur.
 */

require_once __DIR__ . '/../includes/config.php';
require_once __DIR__ . '/../includes/pwa.php';
require_once __DIR__ . '/../includes/auth.php';
require_role(['yonetici']);
require_once __DIR__ . '/../includes/csrf.php';
require_once __DIR__ . '/../includes/bildirim.php';
require_once __DIR__ . '/../includes/tarih_filtre.php';
require_once __DIR__ . '/../includes/hesaplama.php';
require_once __DIR__ . '/../includes/sidebar.php';
$araligi = tarih_araligi_al();

$girisYapan = current_user();
$hatirlatmaBasari = '';

// --- Son 30 günlük istasyon bazlı toplam tüketimler ---
$ozet = istasyon_tuketim_ozeti($pdo, $araligi['baslangic'], $araligi['bitis'], true);

// --- Seçilen dönemde geçerli verimlilik hedefleri ---
$hedefMap = donem_hedef_map($pdo, $araligi['baslangic'], $araligi['bitis']);

// --- Genel toplamlar ---
$genelKwh = array_sum(array_column($ozet, 'toplam_kwh'));
$genelM3  = array_sum(array_column($ozet, 'toplam_m3'));

// --- Veri girişi olmayan istasyonlar (seçilen aralıkta hiç okuma yok) ---
$veriGirisiOlmayanlar = array_filter($ozet, function ($s) {
    return (float)$s['toplam_kwh'] === 0.0 && (float)$s['toplam_m3'] === 0.0;
});

// --- Ay sonu hedef aşımı erken uyarısı - FAZ 8 ---
$ayProjeksiyon = ay_sonu_hedef_uyarilari($pdo, guncel_hedef_map($pdo));

// --- Sorumlulara hatırlatma e-postası gönderme (manuel tetikleme) - FAZ 8 ---
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action']) && $_POST['action'] === 'send_missing_data_reminder') {
    csrf_verify();
    $istasyonListesiGonder = array_map(fn($s) => ['id' => (int)$s['id'], 'name' => $s['name']], $veriGirisiOlmayanlar);
    $sonuc = eksik_veri_bildirimi_gonder($pdo, $istasyonListesiGonder, $araligi['baslangic'], $araligi['bitis']);
    if ($sonuc['gonderilen_kisi'] > 0 || $sonuc['sorumlusuz_istasyon'] > 0) {
        $hatirlatmaBasari = sprintf(
            '✔ Hatırlatma gönderildi: %d sorumluya kişisel e-posta%s.',
            $sonuc['gonderilen_kisi'],
            $sonuc['sorumlusuz_istasyon'] > 0 ? sprintf(', %d sorumlusuz istasyon için genel bildirim adresine özet e-posta', $sonuc['sorumlusuz_istasyon']) : ''
        );
    } else {
        $hatirlatmaBasari = '⚠ Gönderilecek bir şey bulunamadı (SMTP yapılandırılmamış olabilir veya kayıtlı e-posta yok).';
    }
    kaydet_log('eksik_veri_hatirlatma', sprintf(
        'Manuel tetikleme: %d istasyon, %d kişiye gönderildi, %d sorumlusuz istasyon.',
        count($veriGirisiOlmayanlar), $sonuc['gonderilen_kisi'], $sonuc['sorumlusuz_istasyon']
    ));
}

// --- Son 30 günde işaretlenen anomali sayısı ---
$stmt = $pdo->prepare(
    "SELECT COUNT(*) FROM readings
     WHERE is_anomaly = 1 AND reading_date BETWEEN :baslangic AND :bitis"
);
$stmt->execute([':baslangic' => $araligi['baslangic'], ':bitis' => $araligi['bitis']]);
$anomaliSayisi = (int)$stmt->fetchColumn();

// --- Son anomaliler (en yeni 10) ---
$sonAnomaliler = $pdo->query(
    "SELECT r.reading_date, r.value, m.meter_type, m.unit, s.name AS station_name
     FROM readings r
     JOIN meters m ON m.id = r.meter_id
     JOIN stations s ON s.id = m.station_id
     WHERE r.is_anomaly = 1
     ORDER BY r.reading_date DESC, r.id DESC
     LIMIT 10"
)->fetchAll();
$turEtiket = ['electricity' => 'Elektrik', 'water' => 'Su'];
?>
<!DOCTYPE html>
<html lang="tr">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <?= pwa_head_html() ?>
    <title>Panel - Enerji Tüketim Analiz Sistemi</title>
    <link rel="stylesheet" href="../assets/style.css">
</head>
<body>
<div class="grid-overlay"></div>
<div class="app-shell">

<?= eys_sidebar('dashboard', $girisYapan) ?>

    <main class="main">
        <div class="page-eyebrow">Genel Bakış</div>
        <h1 class="page-title">Tüketim Özeti</h1>
<?= tarih_filtre_form_html($araligi, 'dashboard.php') ?>
<a href="export_dashboard.php?aralik=<?= urlencode($araligi['secim']) ?>&baslangic=<?= urlencode($araligi['baslangic']) ?>&bitis=<?= urlencode($araligi['bitis']) ?>"
   class="detay" style="display:inline-block; margin-top:10px;">
    ⬇ Excel'e Aktar
</a>
<p style="color:var(--text-muted); margin-top:8px; font-size:0.9rem;">
    <?= htmlspecialchars($araligi['baslangic']) ?> – <?= htmlspecialchars($araligi['bitis']) ?> arası
</p>

        <div class="meter-grid">
            <div class="meter-card meter-card--elektrik">
                <div class="meter-card__label">Toplam Elektrik Tüketimi</div>
                <div class="meter-card__value"><?= number_format($genelKwh, 0, ',', '.') ?><span class="unit">kWh</span></div>
            </div>
            <div class="meter-card meter-card--su">
                <div class="meter-card__label">Toplam Su Debisi</div>
                <div class="meter-card__value"><?= number_format($genelM3, 0, ',', '.') ?><span class="unit">m³</span></div>
            </div>
            <div class="meter-card meter-card--ok">
                <div class="meter-card__label">Aktif İstasyon</div>
                <div class="meter-card__value"><?= count($ozet) ?><span class="unit">adet</span></div>
            </div>
            <div class="meter-card <?= $anomaliSayisi > 0 ? 'meter-card--danger' : 'meter-card--ok' ?>">
                <div class="meter-card__label">Anomali (Seçilen Aralık)</div>
                <div class="meter-card__value"><?= $anomaliSayisi ?><span class="unit">kayıt</span></div>
            </div>
        </div>
        <?php if (!empty($veriGirisiOlmayanlar)): ?>
<div class="uyari">
    ⚠ <strong><?= count($veriGirisiOlmayanlar) ?> istasyonda</strong> seçilen aralıkta (<?= htmlspecialchars($araligi['baslangic']) ?> – <?= htmlspecialchars($araligi['bitis']) ?>) hiç veri girişi yok:
    <?php
        $isimler = array_map(fn($s) => htmlspecialchars($s['name']), $veriGirisiOlmayanlar);
        echo implode(', ', $isimler);
    ?>
    <form method="POST" action="dashboard.php<?= htmlspecialchars($_SERVER['QUERY_STRING'] ? '?' . $_SERVER['QUERY_STRING'] : '') ?>" style="margin-top:10px;">
        <?= csrf_field() ?>
        <input type="hidden" name="action" value="send_missing_data_reminder">
        <button type="submit">📧 Sorumlulara Hatırlatma Gönder</button>
    </form>
</div>
<?php endif; ?>
<?php if ($hatirlatmaBasari): ?>
<div class="basari"><?= htmlspecialchars($hatirlatmaBasari) ?></div>
<?php endif; ?>

        <?php if ($ayProjeksiyon['yeterli_veri'] && !empty($ayProjeksiyon['uyarilar'])): ?>
        <div class="panel">
            <h2>⏱ Ay Sonu Tahmini — Hedef Aşımı Uyarısı</h2>
            <p style="color:var(--text-muted); margin-top:-6px; font-size:0.9rem;">
                Bu ayın <?= $ayProjeksiyon['gun_gecen'] ?>. gününe kadarki ortalama tüketim hızı ay sonuna
                (<?= $ayProjeksiyon['gun_toplam'] ?>. gün) kadar aynen devam ederse, aşağıdaki istasyonların
                verimlilik hedefini aşması bekleniyor. Bu bir tahmindir, kesin sonuç değildir.
            </p>
            <table>
                <tr>
                    <th>İstasyon</th>
                    <th>Bölge</th>
                    <th>Bu Ay Şu Ana Kadar (kWh / m³)</th>
                    <th>Ay Sonu Tahmini (kWh/m³)</th>
                    <th>Hedef (kWh/m³)</th>
                    <th>Beklenen Sapma</th>
                </tr>
                <?php foreach ($ayProjeksiyon['uyarilar'] as $u): ?>
                <tr>
                    <td><?= htmlspecialchars($u['name']) ?></td>
                    <td><?= htmlspecialchars($u['region'] ?? '-') ?></td>
                    <td class="mono"><?= number_format($u['kwh_simdi'], 1, ',', '.') ?> / <?= number_format($u['m3_simdi'], 1, ',', '.') ?></td>
                    <td class="mono"><?= number_format($u['projeksiyon_verimlilik'], 3, ',', '.') ?></td>
                    <td class="mono"><?= number_format($u['hedef'], 3, ',', '.') ?></td>
                    <td>
                        <span class="durum-etiket durum-etiket--danger">
                            <span class="led led--danger"></span>
                            +<?= number_format($u['sapma_yuzde'], 1, ',', '.') ?>%
                        </span>
                    </td>
                </tr>
                <?php endforeach; ?>
            </table>
        </div>
        <?php elseif ($ayProjeksiyon['yeterli_veri']): ?>
        <div class="panel">
            <h2>⏱ Ay Sonu Tahmini</h2>
            <p style="color:var(--text-muted); margin:0;">
                Bu ayın <?= $ayProjeksiyon['gun_gecen'] ?>. gününe kadarki tüketim hızına göre, hedefini aşması beklenen istasyon yok.
            </p>
        </div>
        <?php endif; ?>

        <?php if (!empty($sonAnomaliler)): ?>
        <div class="panel">
            <h2>⚠ Son Anomaliler</h2>
            <table>
                <tr>
                    <th>Tarih</th>
                    <th>İstasyon</th>
                    <th>Sayaç Türü</th>
                    <th>Değer</th>
                </tr>
                <?php foreach ($sonAnomaliler as $a): ?>
                <tr>
                    <td class="mono"><?= htmlspecialchars($a['reading_date']) ?></td>
                    <td><?= htmlspecialchars($a['station_name']) ?></td>
                    <td>
                        <span class="rozet <?= $a['meter_type'] === 'electricity' ? 'rozet-elektrik' : 'rozet-su' ?>">
                            <?= $turEtiket[$a['meter_type']] ?? $a['meter_type'] ?>
                        </span>
                    </td>
                    <td class="mono"><?= number_format((float)$a['value'], 3, ',', '.') ?> <?= htmlspecialchars($a['unit'] ?? '') ?></td>
                </tr>
                <?php endforeach; ?>
            </table>
        </div>
        <?php endif; ?>

        <div class="panel">
            <h2>İstasyon Bazlı Özet</h2>
            <?php if (empty($ozet)): ?>
                <p style="color:var(--text-muted);">Aktif istasyon bulunmuyor.</p>
            <?php else: ?>
            <table>
                <tr>
                    <th>İstasyon</th>
                    <th>Bölge</th>
                    <th>Elektrik (kWh)</th>
                    <th>Su (m³)</th>
                    <th>Verimlilik (kWh/m³)</th>
                    <th>Hedef (kWh/m³)</th>
                    <th>Durum</th>
                    <th></th>
                </tr>
                <?php foreach ($ozet as $s):
                    $kwh = (float)$s['toplam_kwh'];
                    $m3  = (float)$s['toplam_m3'];
                    $verimlilik = $m3 > 0 ? $kwh / $m3 : null;
                    $hedef = $hedefMap[$s['id']] ?? null;

                    $durumSinifi = 'norm';
                    $durumMetin = '-';
                    $ledSinifi = '';
                    if ($verimlilik !== null && $hedef !== null) {
                        if ($verimlilik <= $hedef) {
                            $durumSinifi = 'ok';
                            $durumMetin = 'Hedefte';
                            $ledSinifi = 'led--ok';
                        } else {
                            $durumSinifi = 'danger';
                            $durumMetin = 'Hedef Üstü';
                            $ledSinifi = 'led--danger';
                        }
                    }
                ?>
                <tr>
                    <td><?= htmlspecialchars($s['name']) ?></td>
                    <td><?= htmlspecialchars($s['region'] ?? '-') ?></td>
                    <td class="mono"><?= number_format($kwh, 1, ',', '.') ?></td>
                    <td class="mono"><?= number_format($m3, 1, ',', '.') ?></td>
                    <td class="mono"><?= $verimlilik !== null ? number_format($verimlilik, 3, ',', '.') : '-' ?></td>
                    <td class="mono"><?= $hedef !== null ? number_format($hedef, 3, ',', '.') : '-' ?></td>
                    <td>
                        <span class="durum-etiket durum-etiket--<?= $durumSinifi ?>">
                            <?php if ($ledSinifi): ?><span class="led <?= $ledSinifi ?>"></span><?php endif; ?>
                            <?= $durumMetin ?>
                        </span>
                    </td>
                    <td><a class="detay" href="istasyon_detay.php?id=<?= $s['id'] ?>">Detay →</a></td>
                </tr>
                <?php endforeach; ?>
            </table>
            <?php endif; ?>
        </div>
    </main>
</div>
</body>
</html>