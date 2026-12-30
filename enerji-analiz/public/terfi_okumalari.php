<?php
/**
 * terfi_okumalari.php
 * Manuel sayaç (Terfi Merkezi) okuma giriş formu - FAZ 1 / FAZ 2 / FAZ 5 (sayfalama) / FAZ 6 (CSRF) / FAZ 7 (filtreleme)
 * FAZ 8: Anomali tespit edilen okumalar artık sessizce kaydedilmiyor —
 * kullanıcıdan kayıttan önce onay isteniyor (bkz. $anomaliOnayBekleniyor).
 * FAZ 9: dosya adı sayac_okuma.php'den terfi_okumalari.php'ye değiştirildi
 * (proje diliyle tutarlılık için: "Terfi Merkezi" / "Terfi Merkezleri").
 * Buraya link veren TÜM dosyalar (sidebar.php, login.php, kayit.php,
 * auth.php > require_role() 403 sayfası) buna göre güncellendi.
 */

require_once __DIR__ . '/../includes/config.php';
require_once __DIR__ . '/../includes/pwa.php';
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/csrf.php';
require_once __DIR__ . '/../includes/bildirim.php';
require_once __DIR__ . '/../includes/hesaplama.php';
require_once __DIR__ . '/../includes/sidebar.php';
require_login();

$girisYapan = current_user();

$hata = '';
$basari = '';

// Anomali tespit edildiğinde, kullanıcı "Yine de Kaydet" ile onaylayana kadar
// kayıt veritabanına yazılmaz. Onay bekleyen ekran bu değişkenlerle kurulur.
$anomaliOnayBekleniyor = false;
$onayBekleyenVeri = null;

const OKUMA_DEGERI_UST_SINIR = 1000000;
const SAYFA_BASI_KAYIT = 20;
$sayfa = max(1, (int)($_GET['sayfa'] ?? 1));
$offset = ($sayfa - 1) * SAYFA_BASI_KAYIT;

// --- Yeni okuma kaydetme ---
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action']) && $_POST['action'] === 'add_reading') {
    csrf_verify();

    $meter_id     = (int)($_POST['meter_id'] ?? 0);
    $reading_date = trim($_POST['reading_date'] ?? '');
    $value        = $_POST['value'] !== '' ? (float)$_POST['value'] : null;
    $entered_by   = $girisYapan['full_name'];
    $notes        = trim($_POST['notes'] ?? '');
    $confirmed    = isset($_POST['confirmed']) && $_POST['confirmed'] === '1';
    $anomaliMi    = false;
    $anomaliDetay = '';

    $bugun = date('Y-m-d');

    if ($meter_id <= 0) {
        $hata = 'Lütfen bir sayaç seçin.';
    } elseif ($reading_date === '' || !gecerli_tarih_mi($reading_date)) {
        $hata = 'Lütfen geçerli bir okuma tarihi girin.';
    } elseif ($reading_date > $bugun) {
        $hata = 'Okuma tarihi gelecekte olamaz.';
    } elseif ($value === null || $value < 0) {
        $hata = 'Lütfen geçerli bir okuma değeri girin (negatif olamaz).';
    } elseif ($value > OKUMA_DEGERI_UST_SINIR) {
        $hata = 'Girilen değer gerçekçi görünmüyor (' . number_format(OKUMA_DEGERI_UST_SINIR, 0, ',', '.') . ' üzerinde). Lütfen değeri kontrol edin.';
    } elseif (mb_strlen($notes) > 255) {
        $hata = 'Not alanı çok uzun (en fazla 255 karakter).';
    } else {
        $sonucAnomali = anomali_kontrolu_yap($pdo, $meter_id, $reading_date, $value);
        $anomaliMi = $sonucAnomali['anomali'];
        $anomaliDetay = $anomaliMi ? $sonucAnomali['aciklama'] : '';

        if ($anomaliMi && !$confirmed) {
            // Kaydetmeden önce kullanıcıdan onay iste — "sınır testi" gibi
            // hatalı/test amaçlı girişlerin fark edilmeden kaydedilmesini önler.
            $anomaliOnayBekleniyor = true;
            $onayBekleyenVeri = [
                'meter_id'     => $meter_id,
                'reading_date' => $reading_date,
                'value'        => $value,
                'notes'        => $notes,
                'aciklama'     => $anomaliDetay,
            ];
        } else {
            try {
                $stmt = $pdo->prepare(
                    "INSERT INTO readings (meter_id, reading_date, value, entered_by, is_anomaly, notes)
                     VALUES (:meter_id, :reading_date, :value, :entered_by, :is_anomaly, :notes)"
                );
                $stmt->execute([
                    ':meter_id'     => $meter_id,
                    ':reading_date' => $reading_date,
                    ':value'        => $value,
                    ':entered_by'   => $entered_by !== '' ? $entered_by : null,
                    ':is_anomaly'   => $anomaliMi ? 1 : 0,
                    ':notes'        => $notes !== '' ? $notes : null,
                ]);
                $basari = $anomaliMi
                    ? '⚠ Okuma onaylanarak kaydedildi — alışılmadık bir değer olarak işaretlendi. ' . $anomaliDetay
                    : 'Okuma başarıyla kaydedildi.';

                kaydet_log('reading_add', sprintf(
                    'Sayaç #%d için %s tarihli okuma: %s%s',
                    $meter_id, $reading_date, $value, $anomaliMi ? ' (anomali, kullanıcı onayladı)' : ''
                ));

                if ($anomaliMi) {
                    $stmtSayac = $pdo->prepare(
                        "SELECT m.meter_type, m.unit, s.name AS station_name
                         FROM meters m JOIN stations s ON s.id = m.station_id
                         WHERE m.id = :meter_id"
                    );
                    $stmtSayac->execute([':meter_id' => $meter_id]);
                    $sayacBilgi = $stmtSayac->fetch();
                    if ($sayacBilgi) {
                        $turEtiketYerel = ['electricity' => 'Elektrik', 'water' => 'Su'];
                        anomali_email_gonder([[
                            'istasyon' => $sayacBilgi['station_name'],
                            'tur'      => $turEtiketYerel[$sayacBilgi['meter_type']] ?? $sayacBilgi['meter_type'],
                            'tarih'    => $reading_date,
                            'deger'    => $value,
                            'birim'    => $sayacBilgi['unit'],
                            'detay'    => $anomaliDetay,
                        ]]);
                    }
                }
            } catch (PDOException $e) {
                if ($e->getCode() == 23000) {
                    $hata = 'Bu sayaç için bu tarihte zaten bir okuma kaydı var.';
                } else {
                    $hata = 'Kayıt sırasında bir hata oluştu. Lütfen tekrar deneyin.';
                }
            }
        }
    }
}

// --- Yeni istasyon ekleme, istasyonlar.php sayfasından yapılır (tek kaynak,
// Bölge/Pompa Sayısı/Kurulu Güç alanlarıyla tam şema orada tanımlı).


$sayaclar = $pdo->query(
    "SELECT m.id, m.meter_code, m.meter_type, m.unit, s.name AS station_name
     FROM meters m
     JOIN stations s ON s.id = m.station_id
     WHERE m.is_active = 1
     ORDER BY s.name ASC, m.meter_type ASC"
)->fetchAll();

// --- İstasyon listesi (filtre dropdown'ı için) ---
$istasyonListesi = $pdo->query("SELECT id, name FROM stations ORDER BY name ASC")->fetchAll();

// --- Giren listesi (filtre dropdown'ı için) - manuel kullanıcılar + API anahtarları ---
$girenListesi = $pdo->query(
    "SELECT DISTINCT entered_by FROM readings WHERE entered_by IS NOT NULL AND entered_by <> '' ORDER BY entered_by ASC"
)->fetchAll(PDO::FETCH_COLUMN);

// --- Filtreler (Son Okumalar listesi için) ---
$filtreIstasyon  = (int)($_GET['filtre_istasyon'] ?? 0);
$filtreBaslangic = trim($_GET['filtre_baslangic'] ?? '');
$filtreBitis     = trim($_GET['filtre_bitis'] ?? '');
$filtreGiren     = trim($_GET['filtre_giren'] ?? '');
$filtreNot       = trim($_GET['filtre_not'] ?? '');

$kosullar = [];
$parametreler = [];

if ($filtreIstasyon > 0) {
    $kosullar[] = 's.id = :filtre_istasyon';
    $parametreler[':filtre_istasyon'] = $filtreIstasyon;
}
if ($filtreBaslangic !== '' && gecerli_tarih_mi($filtreBaslangic)) {
    $kosullar[] = 'r.reading_date >= :filtre_baslangic';
    $parametreler[':filtre_baslangic'] = $filtreBaslangic;
}
if ($filtreBitis !== '' && gecerli_tarih_mi($filtreBitis)) {
    $kosullar[] = 'r.reading_date <= :filtre_bitis';
    $parametreler[':filtre_bitis'] = $filtreBitis;
}
if ($filtreGiren !== '') {
    // Tam eşleşme: Giren sınırlı/sabit değerler alır (kişi adı, API anahtarı adı)
    $kosullar[] = 'r.entered_by = :filtre_giren';
    $parametreler[':filtre_giren'] = $filtreGiren;
}
if ($filtreNot !== '') {
    // İçinde geçen arama: Not serbest metin olduğu için tam eşleşme anlamsız
    $kosullar[] = 'r.notes LIKE :filtre_not';
    $parametreler[':filtre_not'] = '%' . $filtreNot . '%';
}

$whereSql = !empty($kosullar) ? ('WHERE ' . implode(' AND ', $kosullar)) : '';

// Sayfalama linklerinde filtreleri korumak için
$filtreQuery = http_build_query(array_filter([
    'filtre_istasyon'  => $filtreIstasyon ?: null,
    'filtre_baslangic' => $filtreBaslangic,
    'filtre_bitis'     => $filtreBitis,
    'filtre_giren'     => $filtreGiren,
    'filtre_not'       => $filtreNot,
]));
$filtreQueryEk = $filtreQuery !== '' ? '&' . $filtreQuery : '';


// --- Sayfalama (filtrelere göre toplam kayıt) ---
$stmtSayim = $pdo->prepare(
    "SELECT COUNT(*)
     FROM readings r
     JOIN meters m ON m.id = r.meter_id
     JOIN stations s ON s.id = m.station_id
     $whereSql"
);
$stmtSayim->execute($parametreler);
$toplamKayit = (int)$stmtSayim->fetchColumn();
$toplamSayfa = (int)max(1, ceil($toplamKayit / SAYFA_BASI_KAYIT));
if ($sayfa > $toplamSayfa) {
    $sayfa = $toplamSayfa;
    $offset = ($sayfa - 1) * SAYFA_BASI_KAYIT;
}

$stmt = $pdo->prepare(
    "SELECT r.id, r.reading_date, r.value, r.entered_by, r.notes, r.is_anomaly,
            m.meter_code, m.meter_type, m.unit, s.name AS station_name
     FROM readings r
     JOIN meters m ON m.id = r.meter_id
     JOIN stations s ON s.id = m.station_id
     $whereSql
     ORDER BY r.reading_date DESC, r.id DESC
     LIMIT :limit OFFSET :offset"
);
foreach ($parametreler as $k => $v) {
    $stmt->bindValue($k, $v);
}
$stmt->bindValue(':limit', SAYFA_BASI_KAYIT, PDO::PARAM_INT);
$stmt->bindValue(':offset', $offset, PDO::PARAM_INT);
$stmt->execute();
$sonOkumalar = $stmt->fetchAll();

$turEtiket = ['electricity' => 'Elektrik', 'water' => 'Su'];
?>
<!DOCTYPE html>
<html lang="tr">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <?= pwa_head_html() ?>
    <title>Terfi Okumaları - Enerji Tüketim Analiz Sistemi</title>
    <link rel="stylesheet" href="../assets/style.css">
</head>
<body>
<div class="grid-overlay"></div>
<div class="app-shell">

    <?= eys_sidebar('terfi_okumalari', $girisYapan) ?>

    <main class="main">
        <div class="page-eyebrow">Veri Girişi</div>
        <h1 class="page-title">Terfi Okumaları Girişi</h1>

        <?php if ($hata): ?>
            <div class="hata">✘ <?= htmlspecialchars($hata) ?></div>
        <?php endif; ?>
        <?php if ($basari): ?>
            <div class="basari">✔ <?= htmlspecialchars($basari) ?></div>
        <?php endif; ?>

        <?php if ($anomaliOnayBekleniyor): ?>
        <div class="panel" style="border-color:var(--accent-warn, #ff8a00);">
            <h2>⚠ Bu okuma alışılmadık görünüyor</h2>
            <p style="margin:0 0 16px; color:var(--text-muted);">
                <?= htmlspecialchars($onayBekleyenVeri['aciklama']) ?>
                Girdiğiniz değer:
                <strong><?= number_format((float)$onayBekleyenVeri['value'], 3, ',', '.') ?></strong>.
                Bir yazım hatası veya test amaçlı bir giriş değilse, aşağıdan yine de kaydedebilirsiniz.
            </p>
            <form method="POST" action="terfi_okumalari.php" style="display:inline-block; margin-right:10px;">
                <?= csrf_field() ?>
                <input type="hidden" name="action" value="add_reading">
                <input type="hidden" name="confirmed" value="1">
                <input type="hidden" name="meter_id" value="<?= (int)$onayBekleyenVeri['meter_id'] ?>">
                <input type="hidden" name="reading_date" value="<?= htmlspecialchars($onayBekleyenVeri['reading_date']) ?>">
                <input type="hidden" name="value" value="<?= htmlspecialchars((string)$onayBekleyenVeri['value']) ?>">
                <input type="hidden" name="notes" value="<?= htmlspecialchars($onayBekleyenVeri['notes']) ?>">
                <button type="submit" style="margin-top:0;">Yine de Kaydet</button>
            </form>
            <a class="detay" href="terfi_okumalari.php">Vazgeç, değeri düzelt</a>
        </div>
        <?php endif; ?>

        <p style="margin-top:-8px; margin-bottom:16px;">
            <a href="istasyonlar.php" class="detay">+ Yeni İstasyon (Terfi Merkezi) Ekle / Yönet →</a>
        </p>

        <div class="panel">
            <h2>Yeni Okuma Ekle</h2>
            <?php if (empty($sayaclar)): ?>
                <p style="color:var(--text-muted);">Henüz aktif bir sayaç bulunmuyor. Önce sayaç tanımlanmalı.</p>
            <?php else: ?>
            <form method="POST" action="terfi_okumalari.php">
                <?= csrf_field() ?>
                <input type="hidden" name="action" value="add_reading">

                <label for="meter_id">Sayaç *</label>
                <select id="meter_id" name="meter_id" required>
                    <option value="">-- Seçiniz --</option>
                    <?php foreach ($sayaclar as $m): ?>
                        <option value="<?= $m['id'] ?>">
                            <?= htmlspecialchars($m['station_name']) ?> —
                            <?= $turEtiket[$m['meter_type']] ?? $m['meter_type'] ?>
                            (<?= htmlspecialchars($m['meter_code']) ?>, <?= htmlspecialchars($m['unit']) ?>)
                        </option>
                    <?php endforeach; ?>
                </select>

                <label for="reading_date">Okuma Tarihi *</label>
                <input type="date" id="reading_date" name="reading_date"
                       value="<?= date('Y-m-d') ?>" max="<?= date('Y-m-d') ?>" required>

                <label for="value">Okuma Değeri *</label>
                <input type="number" id="value" name="value" step="0.001" min="0"
                       max="<?= OKUMA_DEGERI_UST_SINIR ?>" required>

                <label>Giren Kişi</label>
                <input type="text" value="<?= htmlspecialchars($girisYapan['full_name']) ?>" disabled>

                <label for="notes">Not</label>
                <textarea id="notes" name="notes" rows="2" maxlength="255"></textarea>

                <button type="submit">Kaydet</button>
            </form>
            <?php endif; ?>
        </div>

        <div class="panel">
            <h2>Son Okumaları Filtrele</h2>
            <form method="GET" action="terfi_okumalari.php" style="display:flex; flex-wrap:wrap; gap:12px; align-items:flex-end;">
                <div>
                    <label for="filtre_istasyon">İstasyon</label>
                    <select id="filtre_istasyon" name="filtre_istasyon">
                        <option value="0">Tümü</option>
                        <?php foreach ($istasyonListesi as $ist): ?>
                            <option value="<?= $ist['id'] ?>" <?= $filtreIstasyon === (int)$ist['id'] ? 'selected' : '' ?>>
                                <?= htmlspecialchars($ist['name']) ?>
                            </option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div>
                    <label for="filtre_baslangic">Başlangıç</label>
                    <input type="date" id="filtre_baslangic" name="filtre_baslangic" value="<?= htmlspecialchars($filtreBaslangic) ?>" max="<?= date('Y-m-d') ?>">
                </div>
                <div>
                    <label for="filtre_bitis">Bitiş</label>
                    <input type="date" id="filtre_bitis" name="filtre_bitis" value="<?= htmlspecialchars($filtreBitis) ?>" max="<?= date('Y-m-d') ?>">
                </div>
                <div>
                    <label for="filtre_giren">Giren</label>
                    <input type="text" id="filtre_giren" name="filtre_giren" list="giren_listesi"
                           value="<?= htmlspecialchars($filtreGiren) ?>" placeholder="Yazmaya başlayın..." autocomplete="off">
                    <datalist id="giren_listesi">
                        <?php foreach ($girenListesi as $giren): ?>
                            <option value="<?= htmlspecialchars($giren) ?>"></option>
                        <?php endforeach; ?>
                    </datalist>
                </div>
                <div style="border-left:1px solid var(--border, #ddd); padding-left:12px; margin-left:2px;">
                    <label for="filtre_not">Notlarda Ara</label>
                    <input type="text" id="filtre_not" name="filtre_not"
                           value="<?= htmlspecialchars($filtreNot) ?>" placeholder="örn. sınır testi" autocomplete="off">
                </div>
                <div>
                    <button type="submit">Filtrele</button>
                </div>
                <?php if ($filtreIstasyon > 0 || $filtreBaslangic !== '' || $filtreBitis !== '' || $filtreGiren !== '' || $filtreNot !== ''): ?>
                <div>
                    <a class="detay" href="terfi_okumalari.php">Filtreleri Temizle</a>
                </div>
                <?php endif; ?>
            </form>
            <a href="export_terfi_okumalari.php<?= $filtreQuery !== '' ? '?' . $filtreQuery : '' ?>"
               class="detay" style="display:inline-block; margin-top:10px;">
                ⬇ Excel'e Aktar<?= !empty($kosullar) ? ' (filtrelenmiş)' : '' ?>
            </a>
        </div>

        <div class="panel">
            <h2>Son Okumalar <span style="color:var(--text-muted); font-weight:400; font-size:0.85rem;">(<?= number_format($toplamKayit, 0, ',', '.') ?> kayıt, sayfa <?= $sayfa ?>/<?= $toplamSayfa ?>)</span></h2>
            <?php if (empty($sonOkumalar)): ?>
                <p style="color:var(--text-muted);">Filtrelerinize uyan kayıt bulunamadı.</p>
            <?php else: ?>
            <table>
                <tr>
                    <th>Tarih</th>
                    <th>İstasyon</th>
                    <th>Sayaç Türü</th>
                    <th>Değer</th>
                    <th>Giren</th>
                    <th>Not</th>
                    <th></th>
                </tr>
                <?php foreach ($sonOkumalar as $r): ?>
                <tr>
                    <td class="mono"><?= htmlspecialchars($r['reading_date']) ?></td>
                    <td><?= htmlspecialchars($r['station_name']) ?></td>
                    <td>
                        <span class="rozet <?= $r['meter_type'] === 'electricity' ? 'rozet-elektrik' : 'rozet-su' ?>">
                            <?= $turEtiket[$r['meter_type']] ?? $r['meter_type'] ?>
                        </span>
                    </td>
                    <td class="mono"><?= number_format((float)$r['value'], 3, ',', '.') ?> <?= htmlspecialchars($r['unit'] ?? '') ?></td>
                    <td>
    <?php if ($r['entered_by'] !== null && str_starts_with($r['entered_by'], 'API:')): ?>
        <span class="rozet" title="API üzerinden otomatik girildi" style="background:rgba(10,168,255,0.12); border-color:rgba(10,168,255,0.35); color:#0aa8ff;">
            ⚙ <?= htmlspecialchars(trim(substr($r['entered_by'], 4))) ?>
        </span>
    <?php else: ?>
        <?= htmlspecialchars($r['entered_by'] ?? '-') ?>
    <?php endif; ?>
</td>
                    <td><?= htmlspecialchars($r['notes'] ?? '-') ?></td>
                    <td>
                        <?php if ($r['is_anomaly']): ?>
                            <span class="durum-etiket durum-etiket--danger" title="Geçmiş ortalamadan belirgin sapma">
                                <span class="led led--danger"></span> Anomali
                            </span>
                        <?php endif; ?>
                    </td>
                </tr>
                <?php endforeach; ?>
            </table>

            <?php if ($toplamSayfa > 1): ?>
            <div class="sayfalama" style="display:flex; gap:8px; align-items:center; margin-top:14px;">
                <?php if ($sayfa > 1): ?>
                    <a class="detay" href="terfi_okumalari.php?sayfa=<?= $sayfa - 1 ?><?= $filtreQueryEk ?>">← Önceki</a>
                <?php endif; ?>
                <span style="color:var(--text-muted); font-size:0.85rem;">Sayfa <?= $sayfa ?> / <?= $toplamSayfa ?></span>
                <?php if ($sayfa < $toplamSayfa): ?>
                    <a class="detay" href="terfi_okumalari.php?sayfa=<?= $sayfa + 1 ?><?= $filtreQueryEk ?>">Sonraki →</a>
                <?php endif; ?>
            </div>
            <?php endif; ?>

            <?php endif; ?>
        </div>
    </main>
</div>
</body>
</html>