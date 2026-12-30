<?php
/**
 * yillik_karsilastirma.php
 * İki yılın aylık elektrik/su tüketimini karşılaştıran görünüm - FAZ 7 (gelişmiş raporlama).
 * Varsayılan: geçen yıl vs bu yıl. Hesaplama.php'deki yillik_aylik_ozet() ve
 * yillik_karsilastirma_olustur() fonksiyonlarını kullanır.
 */

require_once __DIR__ . '/../includes/config.php';
require_once __DIR__ . '/../includes/pwa.php';
require_once __DIR__ . '/../includes/auth.php';
require_role(['yonetici']);
require_once __DIR__ . '/../includes/hesaplama.php';
require_once __DIR__ . '/../includes/sidebar.php';

$girisYapan = current_user();

$buYil = (int)date('Y');
$yil1 = (int)($_GET['yil1'] ?? ($buYil - 1));
$yil2 = (int)($_GET['yil2'] ?? $buYil);

// Basit sınır kontrolü - mantıksız/çok eski yıl seçimini engelle
if ($yil1 < 2020 || $yil1 > $buYil + 1) {
    $yil1 = $buYil - 1;
}
if ($yil2 < 2020 || $yil2 > $buYil + 1) {
    $yil2 = $buYil;
}

$ozetYil1 = yillik_aylik_ozet($pdo, $yil1);
$ozetYil2 = yillik_aylik_ozet($pdo, $yil2);
$karsilastirma = yillik_karsilastirma_olustur($ozetYil1, $ozetYil2);

$genelKwh1 = array_sum(array_column($ozetYil1, 'kwh'));
$genelKwh2 = array_sum(array_column($ozetYil2, 'kwh'));
$genelM3_1 = array_sum(array_column($ozetYil1, 'm3'));
$genelM3_2 = array_sum(array_column($ozetYil2, 'm3'));

$genelKwhFark = ($genelKwh1 > 0) ? (($genelKwh2 - $genelKwh1) / $genelKwh1) * 100 : null;
$genelM3Fark  = ($genelM3_1 > 0) ? (($genelM3_2 - $genelM3_1) / $genelM3_1) * 100 : null;

$ayAdlari = [
    1 => 'Ocak', 2 => 'Şubat', 3 => 'Mart', 4 => 'Nisan', 5 => 'Mayıs', 6 => 'Haziran',
    7 => 'Temmuz', 8 => 'Ağustos', 9 => 'Eylül', 10 => 'Ekim', 11 => 'Kasım', 12 => 'Aralık',
];

// --- Grafik yorumu (otomatik, verilerden türetilmiş özet) ---
$grafikYorumu = '';
if ($genelKwhFark !== null) {
    $yonMetin = $genelKwhFark > 0 ? 'artış' : ($genelKwhFark < 0 ? 'azalış' : 'değişmedi');
    $grafikYorumu = sprintf(
        '%d yılından %d yılına elektrik tüketiminde %%%s %s var.',
        $yil1, $yil2, number_format(abs($genelKwhFark), 1, ',', '.'), $yonMetin
    );

    // En büyük farkın olduğu ayı bul (mutlak yüzde farkına göre, veri olan aylar arasından)
    $enBuyukFarkAy = null;
    $enBuyukFarkYuzde = 0;
    foreach ($karsilastirma as $ay => $s) {
        if ($s['kwh_fark_yuzde'] !== null && abs($s['kwh_fark_yuzde']) > abs($enBuyukFarkYuzde)) {
            $enBuyukFarkYuzde = $s['kwh_fark_yuzde'];
            $enBuyukFarkAy = $ay;
        }
    }
    if ($enBuyukFarkAy !== null) {
        $grafikYorumu .= sprintf(
            ' En büyük fark %s ayında görülüyor (%s%%%s).',
            $ayAdlari[$enBuyukFarkAy],
            $enBuyukFarkYuzde > 0 ? '+' : '',
            number_format($enBuyukFarkYuzde, 1, ',', '.')
        );
    }
} elseif ($genelKwh2 > 0) {
    $grafikYorumu = sprintf('%d yılı için henüz karşılaştırılacak veri yok, sadece %d yılı verisi mevcut.', $yil1, $yil2);
}

$yilListesi = range($buYil + 1, 2020);
?>
<!DOCTYPE html>
<html lang="tr">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <?= pwa_head_html() ?>
    <title>Yıllık Karşılaştırma - Enerji Tüketim Analiz Sistemi</title>
    <script src="https://cdnjs.cloudflare.com/ajax/libs/Chart.js/4.4.0/chart.umd.min.js"></script>
    <link rel="stylesheet" href="../assets/style.css">
</head>
<body>
<div class="grid-overlay"></div>
<div class="app-shell">

<?= eys_sidebar('yillik_karsilastirma', $girisYapan) ?>

    <main class="main">
        <div class="page-eyebrow">Raporlama</div>
        <h1 class="page-title">Yıllık Karşılaştırma</h1>

        <div class="panel">
            <h2>Karşılaştırılacak Yıllar</h2>
            <form method="GET" action="yillik_karsilastirma.php" style="display:flex; flex-wrap:wrap; gap:12px; align-items:flex-end;">
                <div>
                    <label for="yil1">1. Yıl (temel)</label>
                    <select id="yil1" name="yil1">
                        <?php foreach ($yilListesi as $y): ?>
                            <option value="<?= $y ?>" <?= $yil1 === $y ? 'selected' : '' ?>><?= $y ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div>
                    <label for="yil2">2. Yıl (karşılaştırılan)</label>
                    <select id="yil2" name="yil2">
                        <?php foreach ($yilListesi as $y): ?>
                            <option value="<?= $y ?>" <?= $yil2 === $y ? 'selected' : '' ?>><?= $y ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div>
                    <button type="submit">Göster</button>
                </div>
            </form>
            <a href="export_yillik_karsilastirma.php?yil1=<?= $yil1 ?>&yil2=<?= $yil2 ?>"
               class="detay" style="display:inline-block; margin-top:10px;">
                ⬇ Excel'e Aktar
            </a>
        </div>

        <div class="meter-grid">
            <div class="meter-card meter-card--elektrik">
                <div class="meter-card__label"><?= $yil1 ?> Toplam Elektrik</div>
                <div class="meter-card__value"><?= number_format($genelKwh1, 0, ',', '.') ?><span class="unit">kWh</span></div>
            </div>
            <div class="meter-card meter-card--elektrik">
                <div class="meter-card__label"><?= $yil2 ?> Toplam Elektrik</div>
                <div class="meter-card__value"><?= number_format($genelKwh2, 0, ',', '.') ?><span class="unit">kWh</span></div>
            </div>
            <div class="meter-card meter-card--su">
                <div class="meter-card__label"><?= $yil1 ?> Toplam Su</div>
                <div class="meter-card__value"><?= number_format($genelM3_1, 0, ',', '.') ?><span class="unit">m³</span></div>
            </div>
            <div class="meter-card meter-card--su">
                <div class="meter-card__label"><?= $yil2 ?> Toplam Su</div>
                <div class="meter-card__value"><?= number_format($genelM3_2, 0, ',', '.') ?><span class="unit">m³</span></div>
            </div>
        </div>

        <div class="panel">
            <h2>Genel Değişim (<?= $yil1 ?> → <?= $yil2 ?>)</h2>
            <p>
                Elektrik:
                <?php if ($genelKwhFark !== null): ?>
                    <span class="durum-etiket durum-etiket--<?= $genelKwhFark > 0 ? 'danger' : 'ok' ?>">
                        <span class="led <?= $genelKwhFark > 0 ? 'led--danger' : 'led--ok' ?>"></span>
                        <?= $genelKwhFark > 0 ? '+' : '' ?><?= number_format($genelKwhFark, 1, ',', '.') ?>%
                    </span>
                <?php else: ?>
                    <span style="color:var(--text-muted);">- (<?= $yil1 ?> için veri yok)</span>
                <?php endif; ?>
                &nbsp;&nbsp;|&nbsp;&nbsp;
                Su:
                <?php if ($genelM3Fark !== null): ?>
                    <span class="durum-etiket durum-etiket--<?= $genelM3Fark > 0 ? 'danger' : 'ok' ?>">
                        <span class="led <?= $genelM3Fark > 0 ? 'led--danger' : 'led--ok' ?>"></span>
                        <?= $genelM3Fark > 0 ? '+' : '' ?><?= number_format($genelM3Fark, 1, ',', '.') ?>%
                    </span>
                <?php else: ?>
                    <span style="color:var(--text-muted);">- (<?= $yil1 ?> için veri yok)</span>
                <?php endif; ?>
            </p>
        </div>

        <div class="panel">
            <h2>Aylık Elektrik Tüketimi Karşılaştırması</h2>
            <canvas id="yillikGrafik"></canvas>
            <?php if ($grafikYorumu !== ''): ?>
                <div class="uyari" style="background:rgba(10,168,255,0.08); border-color:rgba(10,168,255,0.25); color:var(--text-primary); margin-top:14px;">
                    📊 <?= htmlspecialchars($grafikYorumu) ?>
                </div>
            <?php endif; ?>
        </div>

        <div class="panel">
            <h2>Ay Bazlı Detay</h2>
            <table>
                <tr>
                    <th>Ay</th>
                    <th><?= $yil1 ?> (kWh)</th>
                    <th><?= $yil2 ?> (kWh)</th>
                    <th>Elektrik Fark</th>
                    <th><?= $yil1 ?> (m³)</th>
                    <th><?= $yil2 ?> (m³)</th>
                    <th>Su Fark</th>
                </tr>
                <?php foreach ($karsilastirma as $ay => $s): ?>
                <tr>
                    <td><?= $ayAdlari[$ay] ?></td>
                    <td class="mono"><?= number_format($s['kwh1'], 0, ',', '.') ?></td>
                    <td class="mono"><?= number_format($s['kwh2'], 0, ',', '.') ?></td>
                    <td>
                        <?php if ($s['kwh_fark_yuzde'] !== null): ?>
                            <span class="durum-etiket durum-etiket--<?= $s['kwh_fark_yuzde'] > 0 ? 'danger' : 'ok' ?>">
                                <span class="led <?= $s['kwh_fark_yuzde'] > 0 ? 'led--danger' : 'led--ok' ?>"></span>
                                <?= $s['kwh_fark_yuzde'] > 0 ? '+' : '' ?><?= number_format($s['kwh_fark_yuzde'], 1, ',', '.') ?>%
                            </span>
                        <?php else: ?>
                            -
                        <?php endif; ?>
                    </td>
                    <td class="mono"><?= number_format($s['m3_1'], 0, ',', '.') ?></td>
                    <td class="mono"><?= number_format($s['m3_2'], 0, ',', '.') ?></td>
                    <td>
                        <?php if ($s['m3_fark_yuzde'] !== null): ?>
                            <span class="durum-etiket durum-etiket--<?= $s['m3_fark_yuzde'] > 0 ? 'danger' : 'ok' ?>">
                                <span class="led <?= $s['m3_fark_yuzde'] > 0 ? 'led--danger' : 'led--ok' ?>"></span>
                                <?= $s['m3_fark_yuzde'] > 0 ? '+' : '' ?><?= number_format($s['m3_fark_yuzde'], 1, ',', '.') ?>%
                            </span>
                        <?php else: ?>
                            -
                        <?php endif; ?>
                    </td>
                </tr>
                <?php endforeach; ?>
            </table>
        </div>
    </main>
</div>

<script>
    const ayEtiketleri = <?= json_encode(array_values($ayAdlari)) ?>;
    const yil1Kwh = <?= json_encode(array_values(array_map(fn($s) => round($s['kwh1'], 1), $karsilastirma))) ?>;
    const yil2Kwh = <?= json_encode(array_values(array_map(fn($s) => round($s['kwh2'], 1), $karsilastirma))) ?>;

    Chart.defaults.color = '#7f8faa';
    Chart.defaults.font.family = "'Inter', sans-serif";
    Chart.defaults.borderColor = 'rgba(12,30,61,0.08)';

    new Chart(document.getElementById('yillikGrafik'), {
        type: 'bar',
        data: {
            labels: ayEtiketleri,
            datasets: [
                {
                    label: '<?= $yil1 ?> (kWh)',
                    data: yil1Kwh,
                    backgroundColor: 'rgba(127,143,170,0.5)',
                    borderColor: '#7f8faa',
                    borderWidth: 1.5,
                    borderRadius: 4
                },
                {
                    label: '<?= $yil2 ?> (kWh)',
                    data: yil2Kwh,
                    backgroundColor: 'rgba(245,166,35,0.5)',
                    borderColor: '#f5a623',
                    borderWidth: 1.5,
                    borderRadius: 4
                }
            ]
        },
        options: {
            responsive: true,
            plugins: {
                legend: { labels: { color: '#0c1e3d', usePointStyle: true } }
            },
            scales: {
                x: { grid: { display: false } },
                y: { grid: { color: 'rgba(12,30,61,0.08)' } }
            }
        }
    });
</script>

</body>
</html>