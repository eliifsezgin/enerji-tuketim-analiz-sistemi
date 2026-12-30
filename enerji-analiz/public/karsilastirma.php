<?php
/**
 * karsilastirma.php
 * İstasyonlar arası verimlilik karşılaştırma görünümü - FAZ 3
 * FAZ 7: tekrarlayan sorgu/hesaplama mantığı includes/hesaplama.php'ye, sidebar includes/sidebar.php'ye taşındı.
 */

require_once __DIR__ . '/../includes/config.php';
require_once __DIR__ . '/../includes/pwa.php';
require_once __DIR__ . '/../includes/auth.php';
require_role(['yonetici']);
require_once __DIR__ . '/../includes/tarih_filtre.php';
require_once __DIR__ . '/../includes/hesaplama.php';
require_once __DIR__ . '/../includes/sidebar.php';
$araligi = tarih_araligi_al();

$girisYapan = current_user();

// --- İstasyon bazlı tüketim + verimlilik (seçilen aralık) ---
$ozet = istasyon_tuketim_ozeti($pdo, $araligi['baslangic'], $araligi['bitis']);

// --- Güncel verimlilik hedefleri ---
$hedefMap = donem_hedef_map($pdo, $araligi['baslangic'], $araligi['bitis']);

// --- Verimlilik hesapla ve sırala (en verimsizden en verimliye) ---
$siraliListe = verimlilige_gore_sirala(verimlilik_ekle($ozet, $hedefMap));

// Bar chart için en kötü 10 istasyon (verisi olanlar arasından)
$grafikVerisi = array_slice(array_filter($siraliListe, fn($s) => $s['verimlilik'] !== null), 0, 10);
// --- Grafik yorumu (otomatik, verilerden türetilmiş özet) ---
$grafikYorumu = '';
if (!empty($grafikVerisi)) {
    $enVerimsiz = $grafikVerisi[0];
    $hedefUstuSayisi = count(array_filter($siraliListe, fn($s) => $s['sapma'] !== null && $s['sapma'] > 0));
    $verisiOlanSayisi = count(array_filter($siraliListe, fn($s) => $s['verimlilik'] !== null));

    $grafikYorumu = sprintf(
        'En verimsiz istasyon %s — %s kWh/m³ ile listenin başında.',
        $enVerimsiz['name'],
        number_format($enVerimsiz['verimlilik'], 3, ',', '.')
    );

    if ($enVerimsiz['sapma'] !== null) {
        $grafikYorumu .= sprintf(' Bu, hedefin %%%s üzerinde.', number_format($enVerimsiz['sapma'], 1, ',', '.'));
    }

    if ($hedefUstuSayisi > 0 && $verisiOlanSayisi > 0) {
        $grafikYorumu .= sprintf(
            ' Veri bulunan %d istasyondan %d tanesi şu an hedefin üzerinde.',
            $verisiOlanSayisi, $hedefUstuSayisi
        );
    }
}
?>
<!DOCTYPE html>
<html lang="tr">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <?= pwa_head_html() ?>
    <title>Karşılaştırma - Enerji Tüketim Analiz Sistemi</title>
    <script src="https://cdnjs.cloudflare.com/ajax/libs/Chart.js/4.4.0/chart.umd.min.js"></script>
    <link rel="stylesheet" href="../assets/style.css">
</head>
<body>
<div class="grid-overlay"></div>
<div class="app-shell">

<?= eys_sidebar('karsilastirma', $girisYapan) ?>

    <main class="main">
        <div class="page-eyebrow">Analiz</div>
        <h1 class="page-title">İstasyonlar Arası Karşılaştırma</h1>
        <?= tarih_filtre_form_html($araligi, 'karsilastirma.php') ?>
        <a href="export_karsilastirma.php?aralik=<?= urlencode($araligi['secim']) ?>&baslangic=<?= urlencode($araligi['baslangic']) ?>&bitis=<?= urlencode($araligi['bitis']) ?>"
   class="detay" style="display:inline-block; margin-top:10px;">
    ⬇ Excel'e Aktar
</a>
<a href="export_karsilastirma_pdf.php?aralik=<?= urlencode($araligi['secim']) ?>&baslangic=<?= urlencode($araligi['baslangic']) ?>&bitis=<?= urlencode($araligi['bitis']) ?>"
   class="detay" style="display:inline-block; margin-top:10px; margin-left:12px;">
    ⬇ PDF'e Aktar
</a>
        <p style="color:var(--text-muted); margin-top:8px; font-size:0.9rem;">
            <?= htmlspecialchars($araligi['baslangic']) ?> – <?= htmlspecialchars($araligi['bitis']) ?> arası
        </p>

       <?php if (!empty($grafikVerisi)): ?>
<div class="panel">
    <h2>En Verimsiz İstasyonlar (kWh/m³)</h2>
    <canvas id="karsilastirmaGrafik"></canvas>
    <?php if ($grafikYorumu !== ''): ?>
        <div class="uyari" style="background:rgba(10,168,255,0.08); border-color:rgba(10,168,255,0.25); color:var(--text-primary); margin-top:14px;">
            📊 <?= htmlspecialchars($grafikYorumu) ?>
        </div>
    <?php endif; ?>
</div>
<?php endif; ?>

        <div class="panel">
            <h2>Tüm İstasyonlar — Verimliliğe Göre Sıralı</h2>
            <?php if (empty($siraliListe)): ?>
                <p style="color:var(--text-muted);">Aktif istasyon bulunmuyor.</p>
            <?php else: ?>
            <table>
                <tr>
                    <th>#</th>
                    <th>İstasyon</th>
                    <th>Bölge</th>
                    <th>Elektrik (kWh)</th>
                    <th>Su (m³)</th>
                    <th>Verimlilik (kWh/m³)</th>
                    <th>Hedef (kWh/m³)</th>
                    <th>Hedeften Sapma</th>
                    <th></th>
                </tr>
                <?php foreach ($siraliListe as $i => $s): ?>
                <tr>
                    <td class="mono">#<?= $i + 1 ?></td>
                    <td><?= htmlspecialchars($s['name']) ?></td>
                    <td><?= htmlspecialchars($s['region'] ?? '-') ?></td>
                    <td class="mono"><?= number_format($s['kwh'], 1, ',', '.') ?></td>
                    <td class="mono"><?= number_format($s['m3'], 1, ',', '.') ?></td>
                    <td class="mono"><?= $s['verimlilik'] !== null ? number_format($s['verimlilik'], 3, ',', '.') : '-' ?></td>
                    <td class="mono"><?= $s['hedef'] !== null ? number_format($s['hedef'], 3, ',', '.') : '-' ?></td>
                    <td>
                        <?php if ($s['sapma'] !== null): ?>
                            <span class="durum-etiket durum-etiket--<?= $s['sapma'] > 0 ? 'danger' : 'ok' ?>">
                                <span class="led <?= $s['sapma'] > 0 ? 'led--danger' : 'led--ok' ?>"></span>
                                <?= $s['sapma'] > 0 ? '+' : '' ?><?= number_format($s['sapma'], 1, ',', '.') ?>%
                            </span>
                        <?php else: ?>
                            -
                        <?php endif; ?>
                    </td>
                    <td><a class="detay" href="istasyon_detay.php?id=<?= $s['id'] ?>">Detay →</a></td>
                </tr>
                <?php endforeach; ?>
            </table>
            <?php endif; ?>
        </div>
    </main>
</div>

<?php if (!empty($grafikVerisi)): ?>
<script>
    const etiketler = <?= json_encode(array_column($grafikVerisi, 'name')) ?>;
    const verimlilikler = <?= json_encode(array_map(fn($s) => round($s['verimlilik'], 3), $grafikVerisi)) ?>;

    Chart.defaults.color = '#7f8faa';
    Chart.defaults.font.family = "'Inter', sans-serif";
    Chart.defaults.borderColor = 'rgba(12,30,61,0.08)';

    new Chart(document.getElementById('karsilastirmaGrafik'), {
        type: 'bar',
        data: {
            labels: etiketler,
            datasets: [{
                label: 'Verimlilik (kWh/m³)',
                data: verimlilikler,
                backgroundColor: 'rgba(245,166,35,0.5)',
                borderColor: '#f5a623',
                borderWidth: 1.5,
                borderRadius: 4
            }]
        },
        options: {
            responsive: true,
            indexAxis: 'y',
            plugins: { legend: { display: false } },
            scales: {
                x: { grid: { color: 'rgba(12,30,61,0.08)' } },
                y: { grid: { display: false } }
            }
        }
    });
</script>
<?php endif; ?>

</body>
</html>