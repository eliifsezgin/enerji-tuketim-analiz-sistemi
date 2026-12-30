<?php
/**
 * istasyon_detay.php
 * İstasyon detay sayfası - tüketim/verimlilik trend grafikleri (Chart.js)
 * + verimlilik hedefi belirleme/güncelleme paneli - FAZ 1 / FAZ 2 / FAZ 6 (CSRF)
 * FAZ 7: sidebar includes/sidebar.php'ye taşındı.
 * FAZ 7 (devam): elektrik tüketimi için basit doğrusal trend tahmini eklendi
 * (includes/hesaplama.php > trend_projeksiyonu_olustur()).
 * FAZ 8: "Geçmiş Anomaliler" paneli eklendi (readings.is_anomaly=1 kayıtları).
 * FAZ 9: $hedef ve $anomaliler sorguları, kendilerini kullanan "grafik yorumu"
 * bloğundan ÖNCEye taşındı — önceki sürümde tanımlanmadan önce kullanılıyorlardı
 * ("Undefined variable $hedef" hatası ve $anomaliler için sessiz bir mantık
 * hatası: anomali sayısı yorum metnine hiç yazılmıyordu).
 * NOT: "Pompa kırılımı" bilerek eklenmedi — mevcut şemada (stations.pump_count
 * tek bir sayı) pompa bazlı ayrı okuma/sayaç verisi tutulmuyor, bu yüzden
 * gerçek bir kırılım göstermek şu an mümkün değil. Bunun için önce bir
 * "pumps" tablosu ve pompa bazlı okuma akışı tasarlanması gerekir.
 */

require_once __DIR__ . '/../includes/config.php';
require_once __DIR__ . '/../includes/pwa.php';
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/csrf.php';
require_once __DIR__ . '/../includes/hesaplama.php';
require_once __DIR__ . '/../includes/sidebar.php';
require_role(['yonetici']);
require_once __DIR__ . '/../includes/tarih_filtre.php';
$araligi = tarih_araligi_al();

$girisYapan = current_user();

$stationId = (int)($_GET['id'] ?? 0);

if ($stationId <= 0) {
    die('Geçersiz istasyon.');
}

// --- İstasyon bilgisi ---
$stmt = $pdo->prepare("SELECT * FROM stations WHERE id = :id");
$stmt->execute([':id' => $stationId]);
$istasyon = $stmt->fetch();

if (!$istasyon) {
    die('İstasyon bulunamadı.');
}

$hata = '';
$basari = '';

// --- Yeni verimlilik hedefi belirleme ---
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action']) && $_POST['action'] === 'set_target') {
    csrf_verify();

    $hedefRaw   = trim($_POST['target_kwh_per_m3'] ?? '');
    $gecerliden = trim($_POST['valid_from'] ?? '');
    $bugun      = date('Y-m-d');

    if ($hedefRaw === '' || !is_numeric($hedefRaw) || (float)$hedefRaw <= 0) {
        $hata = 'Lütfen sıfırdan büyük geçerli bir hedef değeri girin.';
    } elseif ((float)$hedefRaw > 100) {
        $hata = 'Girilen hedef gerçekçi görünmüyor (100 kWh/m³ üzerinde). Lütfen değeri kontrol edin.';
    } elseif ($gecerliden === '' || !gecerli_tarih_mi($gecerliden)) {
        $hata = 'Lütfen geçerli bir başlangıç tarihi girin.';
    } else {
        try {
            $pdo->beginTransaction();

            gecerlilik_kaydi_ekle($pdo, 'efficiency_targets', (float)$hedefRaw, $gecerliden, $stationId);

            $pdo->commit();
            $basari = 'Yeni verimlilik hedefi kaydedildi.';
            kaydet_log('target_set', sprintf('İstasyon #%d için yeni hedef: %.3f kWh/m³ (geçerli: %s)', $stationId, (float)$hedefRaw, $gecerliden));
        } catch (PDOException $e) {
            $pdo->rollBack();
            $hata = 'Hedef kaydedilirken bir hata oluştu. Lütfen tekrar deneyin.';
        }
    }
}

// --- Güncel hedef ---
// FAZ 9: bu sorgu, aşağıdaki "grafik yorumu" bloğundan ÖNCE olacak şekilde
// buraya taşındı (o blok $hedef'i kullanıyor, önceden burada tanımlı değildi).
$hedef = guncel_hedef_map($pdo)[$stationId] ?? false;

// --- Hedef geçmişi ---
$stmt = $pdo->prepare(
    "SELECT target_kwh_per_m3, valid_from, valid_to
     FROM efficiency_targets
     WHERE station_id = :station_id
     ORDER BY valid_from DESC"
);
$stmt->execute([':station_id' => $stationId]);
$hedefGecmisi = $stmt->fetchAll();

// --- Geçmiş Anomaliler - FAZ 8 ---
// FAZ 9: bu sorgu da aynı sebeple ("grafik yorumu" bloğu $anomaliler'i
// kullanıyor) yukarı taşındı.
// Tarih filtresine bağlı DEĞİL (bilerek): kullanıcı "Son 30 Gün" seçse bile
// geçmişteki bir anomaliyi kaçırmasın diye tüm zamanlar taranır, son 50
// kayıtla sınırlanır. Sayfa çok büyürse ileride ayrı bir "Anomaliler" sekmesi/
// sayfalama eklenebilir.
$stmtAnomali = $pdo->prepare(
    "SELECT r.reading_date, m.meter_type, m.unit, r.value, r.entered_by, r.notes
     FROM readings r
     JOIN meters m ON m.id = r.meter_id
     WHERE m.station_id = :station_id AND r.is_anomaly = 1
     ORDER BY r.reading_date DESC, r.id DESC
     LIMIT 50"
);
$stmtAnomali->execute([':station_id' => $stationId]);
$anomaliler = $stmtAnomali->fetchAll();

// --- Sayaçlar ---
$stmt = $pdo->prepare("SELECT * FROM meters WHERE station_id = :station_id ORDER BY meter_type");
$stmt->execute([':station_id' => $stationId]);
$sayaclar = $stmt->fetchAll();

$turEtiket = ['electricity' => 'Elektrik', 'water' => 'Su'];

// --- Son 60 günlük günlük okumalar ---
$stmt = $pdo->prepare(
    "SELECT r.reading_date, m.meter_type, m.is_active, r.value
     FROM readings r
     JOIN meters m ON m.id = r.meter_id
     WHERE m.station_id = :station_id
       AND r.reading_date BETWEEN :baslangic AND :bitis
     ORDER BY r.reading_date ASC"
);
$stmt->execute([
    ':station_id' => $stationId,
    ':baslangic'  => $araligi['baslangic'],
    ':bitis'      => $araligi['bitis'],
]);
$okumalar = $stmt->fetchAll();

$gunlukVeri = [];
foreach ($okumalar as $r) {
    $tarih = $r['reading_date'];
    if (!isset($gunlukVeri[$tarih])) {
        $gunlukVeri[$tarih] = ['electricity' => null, 'water' => null];
    }
    $gunlukVeri[$tarih][$r['meter_type']] = (float)$r['value'];
}
ksort($gunlukVeri);

$tarihler   = array_keys($gunlukVeri);
$kwhDizisi  = array_map(fn($d) => $d['electricity'], $gunlukVeri);

// --- Elektrik trend tahmini - FAZ 7 (devam) ---
// Sadece gerçek (null olmayan) elektrik okumaları üzerinden regresyon kurulur.
$elektrikSerisi = [];
foreach ($gunlukVeri as $tarih => $d) {
    if ($d['electricity'] !== null) {
        $elektrikSerisi[$tarih] = $d['electricity'];
    }
}
const TREND_ILERI_GUN_SAYISI = 14;
$trendProjeksiyon = !empty($elektrikSerisi)
    ? trend_projeksiyonu_olustur($elektrikSerisi, TREND_ILERI_GUN_SAYISI)
    : null;

// Grafik için: geçmiş tarihler + varsa tahmin tarihleri birleşik etiket dizisi.
// Tüm seriler bu etiketlerle aynı sırada düz liste olmalı: tarih anahtarlı dizi
// JSON'da nesneye dönüşür ve Chart.js eksene fazladan etiketler ekler.
$trendNoktalari = [];
if ($trendProjeksiyon !== null) {
    // Trend çizgisi son gerçek elektrik okumasından başlar, tahminlerle devam eder.
    $trendNoktalari[array_key_last($elektrikSerisi)] = end($elektrikSerisi);
    foreach ($trendProjeksiyon['tahmin_tarihleri'] as $i => $tarih) {
        $trendNoktalari[$tarih] = round($trendProjeksiyon['tahmin_degerleri'][$i], 1);
    }
}
$tumTarihler = array_values(array_unique(array_merge($tarihler, array_keys($trendNoktalari))));
sort($tumTarihler);
$grafikKwh   = array_map(fn($t) => $gunlukVeri[$t]['electricity'] ?? null, $tumTarihler);
$grafikM3    = array_map(fn($t) => $gunlukVeri[$t]['water'] ?? null, $tumTarihler);
$trendVerisi = $trendProjeksiyon !== null
    ? array_map(fn($t) => $trendNoktalari[$t] ?? null, $tumTarihler)
    : null;

// --- Grafik yorumu (otomatik, verilerden türetilmiş özet) ---
$grafikYorumu = '';
if (!empty($tarihler)) {
    $gecerliKwh = array_filter($kwhDizisi, fn($v) => $v !== null);
    $ortalamaKwh = !empty($gecerliKwh) ? array_sum($gecerliKwh) / count($gecerliKwh) : null;

    if ($trendProjeksiyon !== null) {
        $yonMetin = $trendProjeksiyon['egim_gunluk'] > 0 ? 'artış' : ($trendProjeksiyon['egim_gunluk'] < 0 ? 'azalış' : 'sabit seyir');
        $grafikYorumu = sprintf(
            'Seçilen aralıkta elektrik tüketimi günde ortalama %s%.2f kWh %s gösteriyor.',
            $trendProjeksiyon['egim_gunluk'] > 0 ? '+' : '',
            $trendProjeksiyon['egim_gunluk'],
            $yonMetin
        );
    } elseif ($ortalamaKwh !== null) {
        $grafikYorumu = sprintf('Seçilen aralıkta günlük ortalama elektrik tüketimi %s kWh.', number_format($ortalamaKwh, 1, ',', '.'));
    }

    // Karşılaştırma ve raporlarla aynı hesap: aktif sayaçların toplam elektriği /
    // toplam suyu, dönemde geçerli olan hedefle karşılaştırılır.
    $donemHedefi = donem_hedef_map($pdo, $araligi['baslangic'], $araligi['bitis'])[$stationId] ?? null;
    $toplam = ['electricity' => 0.0, 'water' => 0.0];
    foreach ($okumalar as $r) {
        if ((int)$r['is_active'] === 1) {
            $toplam[$r['meter_type']] += (float)$r['value'];
        }
    }
    if ($donemHedefi !== null && $ortalamaKwh !== null && $toplam['water'] > 0) {
        $ortalamaVerimlilik = $toplam['electricity'] / $toplam['water'];
        $grafikYorumu .= sprintf(' Ortalama verimlilik (%s kWh/m³), hedefin (%s kWh/m³) %s.',
            number_format($ortalamaVerimlilik, 3, ',', '.'),
            number_format($donemHedefi, 3, ',', '.'),
            $ortalamaVerimlilik <= $donemHedefi ? 'içinde' : 'üzerinde'
        );
    }

    if (!empty($anomaliler)) {
        $sonAralikAnomaliSayisi = count(array_filter($anomaliler, function ($a) use ($araligi) {
            return $a['reading_date'] >= $araligi['baslangic'] && $a['reading_date'] <= $araligi['bitis'];
        }));
        if ($sonAralikAnomaliSayisi > 0) {
            $grafikYorumu .= sprintf(' Bu aralıkta %d anomali kaydı işaretlendi.', $sonAralikAnomaliSayisi);
        }
    }
}
?>
<!DOCTYPE html>
<html lang="tr">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <?= pwa_head_html() ?>
    <title><?= htmlspecialchars($istasyon['name']) ?> - Detay</title>
    <script src="https://cdnjs.cloudflare.com/ajax/libs/Chart.js/4.4.0/chart.umd.min.js"></script>
    <link rel="stylesheet" href="../assets/style.css">
</head>
<body>
<div class="grid-overlay"></div>
<div class="app-shell">

<?= eys_sidebar('istasyonlar', $girisYapan) ?>

    <main class="main">
        <div class="page-eyebrow"><a href="dashboard.php" style="color:var(--text-muted); text-decoration:none;">← Panel</a></div>
        <h1 class="page-title"><?= htmlspecialchars($istasyon['name']) ?></h1>

        <?php if ($hata): ?>
            <div class="hata">✘ <?= htmlspecialchars($hata) ?></div>
        <?php endif; ?>
        <?php if ($basari): ?>
            <div class="basari">✔ <?= htmlspecialchars($basari) ?></div>
        <?php endif; ?>

        <div class="bilgi-kartlar">
            <div class="kart">
                <div class="etiket">Bölge</div>
                <div class="deger"><?= htmlspecialchars($istasyon['region'] ?? '-') ?></div>
            </div>
            <div class="kart">
                <div class="etiket">Pompa Sayısı</div>
                <div class="deger"><?= $istasyon['pump_count'] ?? '-' ?></div>
            </div>
            <div class="kart">
                <div class="etiket">Kurulu Güç</div>
                <div class="deger"><?= $istasyon['installed_power_kw'] ?? '-' ?> kW</div>
            </div>
            <div class="kart">
                <div class="etiket">Verimlilik Hedefi</div>
                <div class="deger"><?= $hedef !== false ? number_format((float)$hedef, 3, ',', '.') . ' kWh/m³' : '-' ?></div>
            </div>
        </div>

        <div class="panel">
            <h2>Verimlilik Hedefi Belirle / Güncelle</h2>
            <form method="POST" action="istasyon_detay.php?id=<?= $stationId ?>">
                <?= csrf_field() ?>
                <input type="hidden" name="action" value="set_target">

                <label for="target_kwh_per_m3">Hedef (kWh/m³) *</label>
                <input type="number" id="target_kwh_per_m3" name="target_kwh_per_m3" step="0.001" min="0.001" max="100" required>

                <label for="valid_from">Geçerlilik Başlangıcı *</label>
                <input type="date" id="valid_from" name="valid_from" value="<?= date('Y-m-d') ?>" required>

                <button type="submit">Kaydet</button>
            </form>

            <?php if (!empty($hedefGecmisi)): ?>
            <h3 style="margin-top:22px; font-size:0.95rem;">Hedef Geçmişi</h3>
            <table>
                <tr><th>Hedef (kWh/m³)</th><th>Başlangıç</th><th>Bitiş</th></tr>
                <?php foreach ($hedefGecmisi as $h): ?>
                <tr>
                    <td class="mono"><?= number_format((float)$h['target_kwh_per_m3'], 3, ',', '.') ?></td>
                    <td class="mono"><?= htmlspecialchars($h['valid_from']) ?></td>
                    <td class="mono"><?= $h['valid_to'] ? htmlspecialchars($h['valid_to']) : 'Devam ediyor' ?></td>
                </tr>
                <?php endforeach; ?>
            </table>
            <?php endif; ?>
        </div>

        <div class="panel">
            <h2>Tüketim Trendi</h2>
<?= tarih_filtre_form_html($araligi, 'istasyon_detay.php', ['id' => $stationId]) ?>
<p style="color:var(--text-muted); margin:8px 0 14px; font-size:0.9rem;">
    <?= htmlspecialchars($araligi['baslangic']) ?> – <?= htmlspecialchars($araligi['bitis']) ?> arası
</p>
            <?php if (empty($tarihler)): ?>
                <p style="color:var(--text-muted);">Bu istasyon için henüz okuma verisi bulunmuyor.</p>
            <?php else: ?>
                <canvas id="tuketimGrafik"></canvas>
                <?php if ($grafikYorumu !== ''): ?>
    <div class="uyari" style="background:rgba(10,168,255,0.08); border-color:rgba(10,168,255,0.25); color:var(--text-primary); margin-top:14px;">
        📊 <?= htmlspecialchars($grafikYorumu) ?>
    </div>
<?php endif; ?>
                <?php if ($trendProjeksiyon !== null): ?>
                    <p style="color:var(--text-muted); margin-top:12px; font-size:0.85rem;">
                        Seçilen aralıktaki elektrik verisine göre günlük ortalama değişim:
                        <b style="color:<?= $trendProjeksiyon['egim_gunluk'] > 0 ? '#c0392b' : '#1e8449' ?>;">
                            <?= $trendProjeksiyon['egim_gunluk'] > 0 ? '+' : '' ?><?= number_format($trendProjeksiyon['egim_gunluk'], 2, ',', '.') ?> kWh/gün
                        </b>
                        — bu eğilim devam ederse önümüzdeki <?= TREND_ILERI_GUN_SAYISI ?> gün için basit bir projeksiyon
                        (kesikli turuncu çizgi) grafikte gösteriliyor. Bu istatistiksel bir tahmindir, kesin sonuç değildir.
                    </p>
                <?php else: ?>
                    <p style="color:var(--text-muted); margin-top:12px; font-size:0.85rem;">
                        Trend tahmini için seçilen aralıkta yeterli elektrik okuması yok (en az 2 farklı tarihte veri gerekir).
                    </p>
                <?php endif; ?>
            <?php endif; ?>
        </div>

        <div class="panel">
            <h2>Geçmiş Anomaliler<?= !empty($anomaliler) ? ' (' . count($anomaliler) . ')' : '' ?></h2>
            <?php if (empty($anomaliler)): ?>
                <p style="color:var(--text-muted);">Bu istasyon için işaretlenmiş bir anomali kaydı yok.</p>
            <?php else: ?>
            <table>
                <tr><th>Tarih</th><th>Sayaç Türü</th><th>Değer</th><th>Giren</th><th>Not</th></tr>
                <?php foreach ($anomaliler as $a): ?>
                <tr>
                    <td class="mono"><?= htmlspecialchars($a['reading_date']) ?></td>
                    <td>
                        <span class="rozet <?= $a['meter_type'] === 'electricity' ? 'rozet-elektrik' : 'rozet-su' ?>">
                            <?= $turEtiket[$a['meter_type']] ?? $a['meter_type'] ?>
                        </span>
                    </td>
                    <td class="mono"><?= number_format((float)$a['value'], 3, ',', '.') ?> <?= htmlspecialchars($a['unit']) ?></td>
                    <td><?= htmlspecialchars($a['entered_by'] ?? '-') ?></td>
                    <td><?= $a['notes'] ? htmlspecialchars($a['notes']) : '-' ?></td>
                </tr>
                <?php endforeach; ?>
            </table>
            <?php if (count($anomaliler) === 50): ?>
                <p style="color:var(--text-muted); margin-top:10px; font-size:0.8rem;">Son 50 kayıt gösteriliyor, daha eskileri İşlem Logları'ndan takip edilebilir.</p>
            <?php endif; ?>
            <?php endif; ?>
        </div>

        <div class="panel">
            <h2>Sayaçlar</h2>
            <table>
                <tr><th>Tür</th><th>Kod</th><th>Birim</th><th>Durum</th></tr>
                <?php foreach ($sayaclar as $m): ?>
                <tr>
                    <td>
                        <span class="rozet <?= $m['meter_type'] === 'electricity' ? 'rozet-elektrik' : 'rozet-su' ?>">
                            <?= $turEtiket[$m['meter_type']] ?? $m['meter_type'] ?>
                        </span>
                    </td>
                    <td class="mono"><?= htmlspecialchars($m['meter_code']) ?></td>
                    <td><?= htmlspecialchars($m['unit']) ?></td>
                    <td>
                        <span class="<?= $m['is_active'] ? 'aktif' : 'pasif' ?>">
                            <span class="led <?= $m['is_active'] ? 'led--ok' : 'led--danger' ?>"></span>
                            <?= $m['is_active'] ? 'Aktif' : 'Pasif' ?>
                        </span>
                    </td>
                </tr>
                <?php endforeach; ?>
            </table>
        </div>
    </main>
</div>

    <?php if (!empty($tarihler)): ?>
    <script>
        const tarihler = <?= json_encode($tumTarihler) ?>;
        const kwhVerisi = <?= json_encode($grafikKwh) ?>;
        const m3Verisi = <?= json_encode($grafikM3) ?>;
        const trendVerisi = <?= json_encode($trendVerisi) ?>;

        Chart.defaults.color = '#7f8faa';
        Chart.defaults.font.family = "'Inter', sans-serif";
        Chart.defaults.borderColor = 'rgba(12,30,61,0.08)';

        const datasets = [
            {
                label: 'Elektrik (kWh)',
                data: kwhVerisi,
                borderColor: '#f5a623',
                backgroundColor: 'rgba(245,166,35,0.12)',
                pointBackgroundColor: '#f5a623',
                borderWidth: 2,
                yAxisID: 'y',
                tension: 0.3,
                fill: true,
                spanGaps: true
            },
            {
                label: 'Su (m³)',
                data: m3Verisi,
                borderColor: '#29d3e8',
                backgroundColor: 'rgba(41,211,232,0.12)',
                pointBackgroundColor: '#29d3e8',
                borderWidth: 2,
                yAxisID: 'y1',
                tension: 0.3,
                fill: true,
                spanGaps: true
            }
        ];

        if (trendVerisi !== null) {
            datasets.push({
                label: 'Elektrik Trend (Tahmin)',
                data: trendVerisi,
                borderColor: '#f5a623',
                borderDash: [6, 4],
                borderWidth: 2,
                pointRadius: 0,
                yAxisID: 'y',
                tension: 0,
                fill: false,
                spanGaps: true
            });
        }

        new Chart(document.getElementById('tuketimGrafik'), {
            type: 'line',
            data: {
                labels: tarihler,
                datasets: datasets
            },
            options: {
                responsive: true,
                interaction: { mode: 'index', intersect: false },
                plugins: {
                    legend: { labels: { color: '#0c1e3d', usePointStyle: true } }
                },
                scales: {
                    x: { grid: { color: 'rgba(12,30,61,0.08)' } },
                    y: { type: 'linear', position: 'left', title: { display: true, text: 'kWh', color: '#f5a623' }, grid: { color: 'rgba(12,30,61,0.08)' } },
                    y1: { type: 'linear', position: 'right', title: { display: true, text: 'm³', color: '#29d3e8' }, grid: { drawOnChartArea: false } }
                }
            }
        });
    </script>
    <?php endif; ?>

</body>
</html>