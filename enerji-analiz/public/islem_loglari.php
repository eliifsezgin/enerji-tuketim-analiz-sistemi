<?php
/**
 * islem_loglari.php
 * İşlem logları görüntüleme + arama/filtreleme - FAZ 7
 * auth.php > kaydet_log() ile islem_loglari tablosuna yazılan kayıtları listeler.
 * FAZ 7: sidebar includes/sidebar.php'ye taşındı.
 * FAZ 8: api_anahtar_olustur / api_anahtar_iptal işlem türü etiketleri eklendi.
 */

require_once __DIR__ . '/../includes/config.php';
require_once __DIR__ . '/../includes/pwa.php';
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/sidebar.php';
require_role(['yonetici']);

$girisYapan = current_user();

const SAYFA_BASI_KAYIT = 30;
$sayfa = max(1, (int)($_GET['sayfa'] ?? 1));

// --- Filtreler ---
$filtreKullanici = trim($_GET['kullanici'] ?? '');
$filtreTur       = trim($_GET['tur'] ?? '');
$filtreBaslangic = trim($_GET['baslangic'] ?? '');
$filtreBitis     = trim($_GET['bitis'] ?? '');

$kosullar = [];
$parametreler = [];

if ($filtreKullanici !== '') {
    $kosullar[] = 'kullanici_adi LIKE :kullanici';
    $parametreler[':kullanici'] = '%' . $filtreKullanici . '%';
}
if ($filtreTur !== '') {
    $kosullar[] = 'islem_turu = :tur';
    $parametreler[':tur'] = $filtreTur;
}
if ($filtreBaslangic !== '' && gecerli_tarih_mi($filtreBaslangic)) {
    $kosullar[] = 'created_at >= :baslangic';
    $parametreler[':baslangic'] = $filtreBaslangic . ' 00:00:00';
}
if ($filtreBitis !== '' && gecerli_tarih_mi($filtreBitis)) {
    $kosullar[] = 'created_at <= :bitis';
    $parametreler[':bitis'] = $filtreBitis . ' 23:59:59';
}

$whereSql = !empty($kosullar) ? ('WHERE ' . implode(' AND ', $kosullar)) : '';

// --- İşlem türü seçenekleri (dropdown - tablodaki mevcut benzersiz değerler) ---
$turSecenekleri = $pdo->query("SELECT DISTINCT islem_turu FROM islem_loglari ORDER BY islem_turu ASC")
    ->fetchAll(PDO::FETCH_COLUMN);

// --- Toplam kayıt ve sayfalama ---
$stmtSayim = $pdo->prepare("SELECT COUNT(*) FROM islem_loglari $whereSql");
$stmtSayim->execute($parametreler);
$toplamKayit = (int)$stmtSayim->fetchColumn();
$toplamSayfa = (int)max(1, ceil($toplamKayit / SAYFA_BASI_KAYIT));
if ($sayfa > $toplamSayfa) {
    $sayfa = $toplamSayfa;
}
$offset = ($sayfa - 1) * SAYFA_BASI_KAYIT;

$stmt = $pdo->prepare(
    "SELECT id, kullanici_adi, islem_turu, detay, ip_adresi, created_at
     FROM islem_loglari
     $whereSql
     ORDER BY created_at DESC, id DESC
     LIMIT :limit OFFSET :offset"
);
foreach ($parametreler as $k => $v) {
    $stmt->bindValue($k, $v);
}
$stmt->bindValue(':limit', SAYFA_BASI_KAYIT, PDO::PARAM_INT);
$stmt->bindValue(':offset', $offset, PDO::PARAM_INT);
$stmt->execute();
$loglar = $stmt->fetchAll();

// Sayfalama linklerinde filtreleri korumak için
$filtreQuery = http_build_query(array_filter([
    'kullanici' => $filtreKullanici,
    'tur'       => $filtreTur,
    'baslangic' => $filtreBaslangic,
    'bitis'     => $filtreBitis,
]));
$filtreQueryEk = $filtreQuery !== '' ? '&' . $filtreQuery : '';

$islemTuruEtiket = [
    'login'               => 'Giriş',
    'login_failed'        => 'Başarısız Giriş',
    'reading_add'         => 'Okuma Eklendi',
    'target_set'          => 'Hedef Belirlendi',
    'price_set'           => 'Fiyat Belirlendi',
    'station_add'         => 'İstasyon Eklendi',
    'station_toggle'      => 'İstasyon Durumu Değişti',
    'user_add'            => 'Kullanıcı Eklendi',
    'user_toggle'         => 'Kullanıcı Durumu Değişti',
    'toplu_yukleme'       => 'Toplu Yükleme',
    'aylik_rapor_gonder'  => 'Aylık Rapor Gönderildi',
    'api_anahtar_olustur' => 'API Anahtarı Oluşturuldu',
    'api_anahtar_iptal'   => 'API Anahtarı İptal Edildi',
];
?>
<!DOCTYPE html>
<html lang="tr">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <?= pwa_head_html() ?>
    <title>İşlem Logları - Enerji Tüketim Analiz Sistemi</title>
    <link rel="stylesheet" href="../assets/style.css">
</head>
<body>
<div class="grid-overlay"></div>
<div class="app-shell">

<?= eys_sidebar('islem_loglari', $girisYapan) ?>

    <main class="main">
        <div class="page-eyebrow">Yönetim</div>
        <h1 class="page-title">İşlem Logları</h1>

        <div class="panel">
            <h2>Filtrele</h2>
            <form method="GET" action="islem_loglari.php" style="display:flex; flex-wrap:wrap; gap:12px; align-items:flex-end;">
                <div>
                    <label for="kullanici">Kullanıcı Adı</label>
                    <input type="text" id="kullanici" name="kullanici" value="<?= htmlspecialchars($filtreKullanici) ?>" placeholder="örn. elif.sezgin">
                </div>
                <div>
                    <label for="tur">İşlem Türü</label>
                    <select id="tur" name="tur">
                        <option value="">Tümü</option>
                        <?php foreach ($turSecenekleri as $tur): ?>
                            <option value="<?= htmlspecialchars($tur) ?>" <?= $filtreTur === $tur ? 'selected' : '' ?>>
                                <?= htmlspecialchars($islemTuruEtiket[$tur] ?? $tur) ?>
                            </option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div>
                    <label for="baslangic">Başlangıç</label>
                    <input type="date" id="baslangic" name="baslangic" value="<?= htmlspecialchars($filtreBaslangic) ?>" max="<?= date('Y-m-d') ?>">
                </div>
                <div>
                    <label for="bitis">Bitiş</label>
                    <input type="date" id="bitis" name="bitis" value="<?= htmlspecialchars($filtreBitis) ?>" max="<?= date('Y-m-d') ?>">
                </div>
                <div>
                    <button type="submit">Filtrele</button>
                </div>
                <?php if ($filtreKullanici !== '' || $filtreTur !== '' || $filtreBaslangic !== '' || $filtreBitis !== ''): ?>
                <div>
                    <a class="detay" href="islem_loglari.php">Filtreleri Temizle</a>
                </div>
                <?php endif; ?>
            </form>
        </div>

        <div class="panel">
            <h2>Kayıtlar <span style="color:var(--text-muted); font-weight:400; font-size:0.85rem;">(<?= number_format($toplamKayit, 0, ',', '.') ?> kayıt, sayfa <?= $sayfa ?>/<?= $toplamSayfa ?>)</span></h2>
            <p style="margin-top:-6px; margin-bottom:14px;">
    <a href="export_islem_loglari.php<?= $filtreQueryEk !== '' ? '?' . ltrim($filtreQueryEk, '&') : '' ?>" class="detay">⬇ Excel'e Aktar</a>
</p>
            <?php if (empty($loglar)): ?>
                <p style="color:var(--text-muted);">Filtrelerinize uyan kayıt bulunamadı.</p>
            <?php else: ?>
            <table>
                <tr>
                    <th>Tarih</th>
                    <th>Kullanıcı</th>
                    <th>İşlem Türü</th>
                    <th>Detay</th>
                    <th>IP</th>
                </tr>
                <?php foreach ($loglar as $l): ?>
                <tr>
                    <td class="mono"><?= htmlspecialchars($l['created_at']) ?></td>
                    <td><?= htmlspecialchars($l['kullanici_adi'] ?? '-') ?></td>
                    <td>
                        <span class="rozet"><?= htmlspecialchars($islemTuruEtiket[$l['islem_turu']] ?? $l['islem_turu']) ?></span>
                    </td>
                    <td><?= htmlspecialchars($l['detay'] ?? '-') ?></td>
                    <td class="mono" style="color:var(--text-muted); font-size:0.85rem;"><?= htmlspecialchars($l['ip_adresi'] ?? '-') ?></td>
                </tr>
                <?php endforeach; ?>
            </table>

            <?php if ($toplamSayfa > 1): ?>
            <div class="sayfalama" style="display:flex; gap:8px; align-items:center; margin-top:14px;">
                <?php if ($sayfa > 1): ?>
                    <a class="detay" href="islem_loglari.php?sayfa=<?= $sayfa - 1 ?><?= $filtreQueryEk ?>">← Önceki</a>
                <?php endif; ?>
                <span style="color:var(--text-muted); font-size:0.85rem;">Sayfa <?= $sayfa ?> / <?= $toplamSayfa ?></span>
                <?php if ($sayfa < $toplamSayfa): ?>
                    <a class="detay" href="islem_loglari.php?sayfa=<?= $sayfa + 1 ?><?= $filtreQueryEk ?>">Sonraki →</a>
                <?php endif; ?>
            </div>
            <?php endif; ?>
            <?php endif; ?>
        </div>
    </main>
</div>
</body>
</html>