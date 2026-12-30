<?php
/**
 * tarih_filtre.php
 * Sayfalarda kullanılacak ortak tarih aralığı seçimi - FAZ 3
 * GET parametreleri: aralik (son_7 | son_30 | son_60 | bu_ay | gecen_ay | ozel),
 *                     baslangic, bitis (sadece aralik=ozel iken kullanılır)
 */

function tarih_araligi_al(): array {
    $secim = $_GET['aralik'] ?? 'son_30';
    $bugun = date('Y-m-d');

    switch ($secim) {
        case 'son_7':
            $baslangic = date('Y-m-d', strtotime('-7 days'));
            $bitis = $bugun;
            break;
        case 'son_60':
            $baslangic = date('Y-m-d', strtotime('-60 days'));
            $bitis = $bugun;
            break;
        case 'bu_ay':
            $baslangic = date('Y-m-01');
            $bitis = $bugun;
            break;
        case 'gecen_ay':
            $baslangic = date('Y-m-01', strtotime('first day of last month'));
            $bitis = date('Y-m-t', strtotime('last day of last month'));
            break;
        case 'ozel':
            $baslangic = trim($_GET['baslangic'] ?? '');
            $bitis = trim($_GET['bitis'] ?? '');
            if (!gecerli_tarih_mi($baslangic)) {
                $baslangic = date('Y-m-d', strtotime('-30 days'));
            }
            if (!gecerli_tarih_mi($bitis)) {
                $bitis = $bugun;
            }
            if ($baslangic > $bitis) {
                [$baslangic, $bitis] = [$bitis, $baslangic];
            }
            if ($bitis > $bugun) {
                $bitis = $bugun;
            }
            break;
        case 'son_30':
        default:
            $secim = 'son_30';
            $baslangic = date('Y-m-d', strtotime('-30 days'));
            $bitis = $bugun;
    }

    return ['secim' => $secim, 'baslangic' => $baslangic, 'bitis' => $bitis];
}

/**
 * Filtre formunu HTML olarak döner. $aksiyonUrl mevcut sayfanın kendisi olmalı
 * (örn. 'dashboard.php' ya da 'istasyon_detay.php?id=5').
 */
function tarih_filtre_form_html(array $araligi, string $aksiyonUrl, array $ekGizliAlanlar = []): string {
    $secenekler = [
        'son_7'    => 'Son 7 Gün',
        'son_30'   => 'Son 30 Gün',
        'son_60'   => 'Son 60 Gün',
        'bu_ay'    => 'Bu Ay',
        'gecen_ay' => 'Geçen Ay',
        'ozel'     => 'Özel Aralık',
    ];

    // aksiyonUrl içinde ?id=5 gibi bir query varsa, gizli alan olarak ekleyelim
    $parcalar = parse_url($aksiyonUrl);
    $temizUrl = $parcalar['path'] ?? $aksiyonUrl;
    parse_str($parcalar['query'] ?? '', $mevcutParams);
    $gizliAlanlar = array_merge($mevcutParams, $ekGizliAlanlar);

    ob_start();
    ?>
    <form method="GET" action="<?= htmlspecialchars($temizUrl) ?>" class="tarih-filtre" id="tarihFiltreForm">
        <?php foreach ($gizliAlanlar as $ad => $deger): ?>
            <input type="hidden" name="<?= htmlspecialchars($ad) ?>" value="<?= htmlspecialchars($deger) ?>">
        <?php endforeach; ?>

        <select name="aralik" onchange="document.getElementById('ozelTarihAlanlari').style.display = (this.value === 'ozel') ? 'inline-flex' : 'none'; if (this.value !== 'ozel') this.form.submit();">
            <?php foreach ($secenekler as $deger => $etiket): ?>
                <option value="<?= $deger ?>" <?= $araligi['secim'] === $deger ? 'selected' : '' ?>><?= $etiket ?></option>
            <?php endforeach; ?>
        </select>

        <span id="ozelTarihAlanlari" style="display:<?= $araligi['secim'] === 'ozel' ? 'inline-flex' : 'none' ?>; gap:8px; align-items:center;">
            <input type="date" name="baslangic" value="<?= htmlspecialchars($araligi['baslangic']) ?>" max="<?= date('Y-m-d') ?>">
            <span style="color:var(--text-muted);">–</span>
            <input type="date" name="bitis" value="<?= htmlspecialchars($araligi['bitis']) ?>" max="<?= date('Y-m-d') ?>">
            <button type="submit">Uygula</button>
        </span>
    </form>
    <?php
    return ob_get_clean();
}