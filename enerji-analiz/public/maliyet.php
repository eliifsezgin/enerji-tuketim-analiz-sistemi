<?php
/**
 * maliyet.php
 * Mali Analiz - kWh birim fiyatı, istasyon bazlı maliyet ve tasarruf tahmini
 * FAZ 4 / FAZ 5 (loglama) / FAZ 6 (CSRF) / FAZ 7 (kod sadeleştirme + çoklu hedef senaryosu + ortak sidebar)
 */

require_once __DIR__ . '/../includes/config.php';
require_once __DIR__ . '/../includes/pwa.php';
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/csrf.php';
require_role(['yonetici']);
require_once __DIR__ . '/../includes/tarih_filtre.php';
require_once __DIR__ . '/../includes/hesaplama.php';
require_once __DIR__ . '/../includes/sidebar.php';
$araligi = tarih_araligi_al();

$girisYapan = current_user();

$hata = '';
$basari = '';

// --- Yeni birim fiyat belirleme ---
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action']) && $_POST['action'] === 'set_price') {
    csrf_verify();

    $fiyatRaw   = trim($_POST['price_tl_per_kwh'] ?? '');
    $gecerliden = trim($_POST['valid_from'] ?? '');

    if ($fiyatRaw === '' || !is_numeric($fiyatRaw) || (float)$fiyatRaw <= 0) {
        $hata = 'Lütfen sıfırdan büyük geçerli bir birim fiyat girin.';
    } elseif ((float)$fiyatRaw > 100) {
        $hata = 'Girilen fiyat gerçekçi görünmüyor (100 TL/kWh üzerinde). Lütfen değeri kontrol edin.';
    } elseif ($gecerliden === '' || !gecerli_tarih_mi($gecerliden)) {
        $hata = 'Lütfen geçerli bir başlangıç tarihi girin.';
    } else {
        try {
            $pdo->beginTransaction();

            gecerlilik_kaydi_ekle($pdo, 'energy_prices', (float)$fiyatRaw, $gecerliden);

            $pdo->commit();
            $basari = 'Yeni birim fiyat kaydedildi.';
            kaydet_log('price_set', sprintf('Yeni birim fiyat: %.4f TL/kWh (geçerli: %s)', (float)$fiyatRaw, $gecerliden));
        } catch (PDOException $e) {
            $pdo->rollBack();
            $hata = 'Fiyat kaydedilirken bir hata oluştu. Lütfen tekrar deneyin.';
        }
    }
}

// --- Güncel birim fiyat ---
$guncelFiyat = guncel_birim_fiyat($pdo);

// --- Fiyat geçmişi ---
$fiyatGecmisi = $pdo->query(
    "SELECT price_tl_per_kwh, valid_from, valid_to
     FROM energy_prices
     ORDER BY valid_from DESC"
)->fetchAll();

// --- İstasyon bazlı tüketim ---
$ozet = istasyon_tuketim_ozeti($pdo, $araligi['baslangic'], $araligi['bitis'], true);
$ozet = donem_fiyati_ekle($pdo, $ozet, $araligi['baslangic'], $araligi['bitis']);

// --- Seçilen dönemde geçerli verimlilik hedefleri ---
$hedefMap = donem_hedef_map($pdo, $araligi['baslangic'], $araligi['bitis']);

// --- Maliyet ve tasarruf hesabı (mevcut hedeflere göre - ana tablo) ---
$maliyetSonuc = maliyet_satirlari_olustur($ozet, $hedefMap, $guncelFiyat);
$satirlar      = $maliyetSonuc['satirlar'];
$genelMaliyet  = $maliyetSonuc['genel_maliyet'];
$genelTasarruf = $maliyetSonuc['genel_tasarruf'];

// --- Senaryo karşılaştırması - FAZ 7 (çoklu hedef senaryosu) ---
$senaryoSonuclari = senaryo_karsilastirmasi_olustur($ozet, $hedefMap, $guncelFiyat);
?>
<!DOCTYPE html>
<html lang="tr">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <?= pwa_head_html() ?>
    <title>Mali Analiz - Enerji Tüketim Analiz Sistemi</title>
    <link rel="stylesheet" href="../assets/style.css">
</head>
<body>
<div class="grid-overlay"></div>
<div class="app-shell">

<?= eys_sidebar('maliyet', $girisYapan) ?>

    <main class="main">
        <div class="page-eyebrow">Analiz</div>
        <h1 class="page-title">Mali Analiz</h1>

        <?php if ($hata): ?>
            <div class="hata">✘ <?= htmlspecialchars($hata) ?></div>
        <?php endif; ?>
        <?php if ($basari): ?>
            <div class="basari">✔ <?= htmlspecialchars($basari) ?></div>
        <?php endif; ?>

        <div class="panel">
            <h2>Birim Fiyat Belirle / Güncelle</h2>
            <p style="color:var(--text-muted); margin-top:-6px; font-size:0.9rem;">
                Güncel Birim Fiyat:
                <b><?= $guncelFiyat !== null ? number_format($guncelFiyat, 4, ',', '.') . ' TL/kWh' : 'Henüz tanımlanmadı' ?></b>
            </p>
            <form method="POST" action="maliyet.php">
                <?= csrf_field() ?>
                <input type="hidden" name="action" value="set_price">

                <label for="price_tl_per_kwh">Birim Fiyat (TL/kWh) *</label>
                <input type="number" id="price_tl_per_kwh" name="price_tl_per_kwh" step="0.0001" min="0.0001" max="100" required>

                <label for="valid_from">Geçerlilik Başlangıcı *</label>
                <input type="date" id="valid_from" name="valid_from" value="<?= date('Y-m-d') ?>" required>

                <button type="submit">Kaydet</button>
            </form>

            <?php if (!empty($fiyatGecmisi)): ?>
            <h3 style="margin-top:22px; font-size:0.95rem;">Fiyat Geçmişi</h3>
            <table>
                <tr><th>Birim Fiyat (TL/kWh)</th><th>Başlangıç</th><th>Bitiş</th></tr>
                <?php foreach ($fiyatGecmisi as $f): ?>
                <tr>
                    <td class="mono"><?= number_format((float)$f['price_tl_per_kwh'], 4, ',', '.') ?></td>
                    <td class="mono"><?= htmlspecialchars($f['valid_from']) ?></td>
                    <td class="mono"><?= $f['valid_to'] ? htmlspecialchars($f['valid_to']) : 'Devam ediyor' ?></td>
                </tr>
                <?php endforeach; ?>
            </table>
            <?php endif; ?>
        </div>

        <?= tarih_filtre_form_html($araligi, 'maliyet.php') ?>
<?php if ($guncelFiyat !== null): ?>
<a href="export_maliyet.php?aralik=<?= urlencode($araligi['secim']) ?>&baslangic=<?= urlencode($araligi['baslangic']) ?>&bitis=<?= urlencode($araligi['bitis']) ?>"
   class="detay" style="display:inline-block; margin-top:10px;">
    ⬇ Excel'e Aktar
</a>
<?php endif; ?>
<p style="color:var(--text-muted); margin-top:8px; font-size:0.9rem;">
    <?= htmlspecialchars($araligi['baslangic']) ?> – <?= htmlspecialchars($araligi['bitis']) ?> arası
</p>

        <?php if ($guncelFiyat === null): ?>
        <div class="panel">
            <p style="color:var(--text-muted);">Maliyet hesaplaması için önce yukarıdan bir birim fiyat (TL/kWh) tanımlamalısınız.</p>
        </div>
        <?php else: ?>

        <div class="meter-grid">
            <div class="meter-card meter-card--elektrik">
                <div class="meter-card__label">Seçilen Aralık Toplam Maliyet</div>
                <div class="meter-card__value"><?= number_format($genelMaliyet, 0, ',', '.') ?><span class="unit">TL</span></div>
            </div>
            <div class="meter-card meter-card--ok">
                <div class="meter-card__label">Hedefe Ulaşılsa Potansiyel Tasarruf</div>
                <div class="meter-card__value"><?= number_format($genelTasarruf, 0, ',', '.') ?><span class="unit">TL</span></div>
            </div>
        </div>

        <?php if (!empty($senaryoSonuclari)): ?>
        <div class="panel">
            <h2>Senaryo Karşılaştırması</h2>
            <p style="color:var(--text-muted); margin-top:-6px; font-size:0.85rem;">
                Aynı tüketim verisi ve okuma tarihlerinde geçerli birim fiyatlar üzerinden, verimlilik hedefinin farklı seviyelerde
                tutturulması durumunda elde edilecek toplam potansiyel tasarrufu karşılaştırır. Gerçek maliyet
                (<?= number_format($genelMaliyet, 0, ',', '.') ?> TL) senaryodan bağımsızdır — değişen yalnızca
                "hedefte olsaydık ne kadar tasarruf ederdik" varsayımıdır.
            </p>
            <table>
                <tr>
                    <th>Senaryo</th>
                    <th>Varsayım</th>
                    <th>Potansiyel Tasarruf (TL)</th>
                </tr>
                <?php foreach ($senaryoSonuclari as $anahtar => $sen): ?>
                <tr>
                    <td>
                        <span class="durum-etiket durum-etiket--<?= $anahtar === 'iyimser' ? 'ok' : ($anahtar === 'kotumser' ? 'danger' : 'norm') ?>">
                            <?php if ($anahtar !== 'mevcut'): ?><span class="led <?= $anahtar === 'iyimser' ? 'led--ok' : 'led--danger' ?>"></span><?php endif; ?>
                            <?= htmlspecialchars($sen['etiket']) ?>
                        </span>
                    </td>
                    <td style="color:var(--text-muted); font-size:0.88rem;"><?= htmlspecialchars($sen['aciklama']) ?></td>
                    <td class="mono"><b><?= number_format($sen['tasarruf'], 0, ',', '.') ?> TL</b></td>
                </tr>
                <?php endforeach; ?>
            </table>
        </div>
        <?php endif; ?>

        <div class="panel">
            <h2>İstasyon Bazlı Maliyet ve Tasarruf Tahmini <span style="color:var(--text-muted); font-weight:400; font-size:0.85rem;">(Mevcut Hedef senaryosu)</span></h2>
            <p style="color:var(--text-muted); margin-top:-6px; font-size:0.85rem;">
                Tasarruf tahmini, istasyonun seçilen aralıktaki su hacmini (m³) kendi hedef verimliliğiyle (kWh/m³)
                çarparak "hedefte olsaydı" tüketeceği elektriği hesaplar; gerçek tüketimle farkı güncel birim
                fiyatla çarpar. Hedefi olmayan veya hedefin altında kalan istasyonlarda tasarruf 0 gösterilir.
            </p>
            <?php if (empty($satirlar)): ?>
                <p style="color:var(--text-muted);">Aktif istasyon bulunmuyor.</p>
            <?php else: ?>
            <table>
                <tr>
                    <th>İstasyon</th>
                    <th>Bölge</th>
                    <th>Elektrik (kWh)</th>
                    <th>Maliyet (TL)</th>
                    <th>Hedef (kWh/m³)</th>
                    <th>Potansiyel Tasarruf (kWh)</th>
                    <th>Potansiyel Tasarruf (TL)</th>
                </tr>
                <?php foreach ($satirlar as $r): ?>
                <tr>
                    <td><?= htmlspecialchars($r['name']) ?></td>
                    <td><?= htmlspecialchars($r['region'] ?? '-') ?></td>
                    <td class="mono"><?= number_format($r['kwh'], 1, ',', '.') ?></td>
                    <td class="mono"><?= $r['maliyet'] !== null ? number_format($r['maliyet'], 0, ',', '.') . ' TL' : '-' ?></td>
                    <td class="mono"><?= $r['hedef'] !== null ? number_format($r['hedef'], 3, ',', '.') : '-' ?></td>
                    <td class="mono"><?= number_format($r['tasarruf_kwh'], 1, ',', '.') ?></td>
                    <td class="mono">
                        <?php if ($r['tasarruf_tl'] !== null && $r['tasarruf_tl'] > 0): ?>
                            <span class="durum-etiket durum-etiket--danger"><span class="led led--danger"></span> <?= number_format($r['tasarruf_tl'], 0, ',', '.') ?> TL</span>
                        <?php else: ?>
                            -
                        <?php endif; ?>
                    </td>
                </tr>
                <?php endforeach; ?>
            </table>
            <?php endif; ?>
        </div>
        <?php endif; ?>
    </main>
</div>
</body>
</html>