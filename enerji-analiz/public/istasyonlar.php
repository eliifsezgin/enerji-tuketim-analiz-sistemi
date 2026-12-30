<?php
/**
 * istasyonlar.php
 * İstasyon (terfi merkezi) ekleme ve listeleme (arama-filtre) sayfası
 * FAZ 1 / FAZ 2 / FAZ 5 (loglama) / FAZ 6 (CSRF)
 * FAZ 7: sidebar includes/sidebar.php'ye taşındı.
 * FAZ 8: sorumlu atama, eksik veri hatırlatma otomasyonu.
 * FAZ 8 (devam): arama/filtre (isim, bölge, durum) ve filtrelenmiş listeyi
 * Excel'e aktarma eklendi. Filtre, sorumlu atama matrisini ETKİLEMEZ — o
 * panel bilerek her zaman TÜM istasyonları gösterir.
 * FAZ 8 (devam 6): Excel çıktısına ortak eys_excel_baslik_ekle() ile
 * logo/başlık bloğu eklendi (bkz. includes/logo.php).
 * Yeni istasyon eklenirken elektrik + su sayaçları otomatik oluşturulur.
 */

require_once __DIR__ . '/../includes/config.php';
require_once __DIR__ . '/../includes/pwa.php';
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/csrf.php';
require_once __DIR__ . '/../includes/sidebar.php';
require_once __DIR__ . '/../vendor/autoload.php';
require_once __DIR__ . '/../includes/logo.php';
require_role(['yonetici']);

use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
use PhpOffice\PhpSpreadsheet\Style\Alignment;
use PhpOffice\PhpSpreadsheet\Style\Fill;

$girisYapan = current_user();

$hata = '';
$basari = '';

// --- Yeni istasyon ekleme (form gönderildiyse) ---
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action']) && $_POST['action'] === 'add_station') {
    csrf_verify();

    $name              = trim($_POST['name'] ?? '');
    $region            = trim($_POST['region'] ?? '');
    $pump_count_raw    = trim($_POST['pump_count'] ?? '');
    $installed_power_raw = trim($_POST['installed_power_kw'] ?? '');

    $pump_count      = $pump_count_raw !== '' ? (int)$pump_count_raw : null;
    $installed_power = $installed_power_raw !== '' ? (float)$installed_power_raw : null;

    if ($name === '') {
        $hata = 'İstasyon adı boş olamaz.';
    } elseif (mb_strlen($name) > 150) {
        $hata = 'İstasyon adı çok uzun (en fazla 150 karakter).';
    } elseif (mb_strlen($region) > 100) {
        $hata = 'Bölge adı çok uzun (en fazla 100 karakter).';
    } elseif ($pump_count_raw !== '' && (!ctype_digit($pump_count_raw) || $pump_count < 0)) {
        $hata = 'Pompa sayısı negatif olmayan bir tam sayı olmalı.';
    } elseif ($pump_count !== null && $pump_count > 100) {
        $hata = 'Pompa sayısı gerçekçi görünmüyor (100 üzerinde). Lütfen değeri kontrol edin.';
    } elseif ($installed_power_raw !== '' && (!is_numeric($installed_power_raw) || $installed_power < 0)) {
        $hata = 'Kurulu güç negatif olmayan bir sayı olmalı.';
    } elseif ($installed_power !== null && $installed_power > 100000) {
        $hata = 'Kurulu güç gerçekçi görünmüyor (100.000 kW üzerinde). Lütfen değeri kontrol edin.';
    } else {
        try {
            $pdo->beginTransaction();

            $stmt = $pdo->prepare(
                "INSERT INTO stations (name, region, pump_count, installed_power_kw, is_active)
                 VALUES (:name, :region, :pump_count, :installed_power_kw, 1)"
            );
            $stmt->execute([
                ':name'               => $name,
                ':region'             => $region !== '' ? $region : null,
                ':pump_count'         => $pump_count,
                ':installed_power_kw' => $installed_power,
            ]);
            $yeniId = (int)$pdo->lastInsertId();

            $stmtMeter = $pdo->prepare(
                "INSERT INTO meters (station_id, meter_type, meter_code, unit, is_active)
                 VALUES (:station_id, :meter_type, :meter_code, :unit, 1)"
            );
            $stmtMeter->execute([
                ':station_id' => $yeniId,
                ':meter_type' => 'electricity',
                ':meter_code' => sprintf('ELK-%03d', $yeniId),
                ':unit'       => 'kWh',
            ]);
            $stmtMeter->execute([
                ':station_id' => $yeniId,
                ':meter_type' => 'water',
                ':meter_code' => sprintf('SU-%03d', $yeniId),
                ':unit'       => 'm3',
            ]);

            $pdo->commit();
            $basari = "\"$name\" ve elektrik/su sayaçları başarıyla oluşturuldu.";
            kaydet_log('station_add', sprintf('Yeni istasyon: "%s" (#%d)', $name, $yeniId));
        } catch (PDOException $e) {
            $pdo->rollBack();
            $hata = 'Ekleme sırasında bir hata oluştu. Lütfen tekrar deneyin.';
        }
    }
}

// --- İstasyon sorumlusu atama (istasyon x kullanıcı matrisi) - FAZ 8 ---
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action']) && $_POST['action'] === 'update_sorumlular') {
    csrf_verify();

    $gonderilenAtamalar = $_POST['sorumlu'] ?? []; // [station_id => [user_id, user_id, ...]]

    try {
        $pdo->beginTransaction();
        $pdo->exec("DELETE FROM istasyon_sorumlulari");

        $stmtEkle = $pdo->prepare(
            "INSERT INTO istasyon_sorumlulari (station_id, user_id) VALUES (:station_id, :user_id)"
        );
        $toplamAtama = 0;
        foreach ($gonderilenAtamalar as $stationId => $kullaniciIdleri) {
            foreach ((array)$kullaniciIdleri as $userId) {
                $stmtEkle->execute([':station_id' => (int)$stationId, ':user_id' => (int)$userId]);
                $toplamAtama++;
            }
        }

        $pdo->commit();
        $basari = "Sorumlu atamaları güncellendi ($toplamAtama atama).";
        kaydet_log('sorumlu_atama', sprintf('İstasyon sorumluları güncellendi (%d atama).', $toplamAtama));
    } catch (PDOException $e) {
        $pdo->rollBack();
        $hata = 'Sorumlu atamaları kaydedilirken bir hata oluştu.';
    }
}


// --- Eksik veri hatırlatma otomasyon ayarları - FAZ 8 ---
$otomasyonBasari = '';
$otomasyonHata = '';
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action']) && $_POST['action'] === 'update_eksik_veri_ayarlari') {
    csrf_verify();

    $aktif = isset($_POST['otomatik_aktif']) ? 1 : 0;
    $kontrolGunRaw = trim($_POST['kontrol_gun'] ?? '3');
    $kontrolGun = ctype_digit($kontrolGunRaw) ? (int)$kontrolGunRaw : 3;

    if ($kontrolGun < 1 || $kontrolGun > 30) {
        $otomasyonHata = 'Kontrol gün sayısı 1 ile 30 arasında olmalı.';
    } else {
        $stmt = $pdo->prepare(
            "INSERT INTO bildirim_ayarlari (id, eksik_veri_otomatik_aktif, eksik_veri_kontrol_gun)
             VALUES (1, :aktif, :gun)
             ON DUPLICATE KEY UPDATE
                eksik_veri_otomatik_aktif = :aktif2,
                eksik_veri_kontrol_gun = :gun2"
        );
        $stmt->execute([':aktif' => $aktif, ':gun' => $kontrolGun, ':aktif2' => $aktif, ':gun2' => $kontrolGun]);
        $otomasyonBasari = 'Eksik veri hatırlatma ayarları kaydedildi.';
        kaydet_log('bildirim_ayarlari_guncelle', sprintf(
            'Eksik veri hatırlatma otomasyonu: %s, kontrol gün: %d', $aktif ? 'aktif' : 'pasif', $kontrolGun
        ));
    }
}

$eksikVeriAyarlari = $pdo->query("SELECT eksik_veri_otomatik_aktif, eksik_veri_kontrol_gun FROM bildirim_ayarlari WHERE id = 1")->fetch();
if (!$eksikVeriAyarlari) {
    $eksikVeriAyarlari = ['eksik_veri_otomatik_aktif' => 1, 'eksik_veri_kontrol_gun' => 3];
}


if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'toggle_station') {
    csrf_verify();
    $id = (int)($_POST['toggle_id'] ?? 0);
    $stmt = $pdo->prepare("UPDATE stations SET is_active = 1 - is_active WHERE id = :id");
    $stmt->execute([':id' => $id]);
    kaydet_log('station_toggle', sprintf('İstasyon #%d aktif/pasif durumu değiştirildi.', $id));
    // Listedeki arama/filtre korunur.
    header('Location: istasyonlar.php' . (!empty($_GET) ? '?' . http_build_query($_GET) : ''));
    exit;
}

// --- Listeleme (TÜM istasyonlar — sorumlu atama matrisi bunu kullanır, filtreden etkilenmez) ---
$istasyonlar = $pdo->query(
    "SELECT id, name, region, pump_count, installed_power_kw, is_active
     FROM stations
     ORDER BY name ASC"
)->fetchAll();

// --- Arama / filtreleme - FAZ 8 (devam) ---
$aramaMetni  = trim($_GET['ara'] ?? '');
$filtreBolge = trim($_GET['bolge'] ?? '');
$filtreDurum = trim($_GET['durum'] ?? '');

$istasyonlarFiltreli = array_values(array_filter($istasyonlar, function ($row) use ($aramaMetni, $filtreBolge, $filtreDurum) {
    if ($aramaMetni !== '' && stripos($row['name'], $aramaMetni) === false) {
        return false;
    }
    if ($filtreBolge !== '' && $row['region'] !== $filtreBolge) {
        return false;
    }
    if ($filtreDurum === 'aktif' && !$row['is_active']) {
        return false;
    }
    if ($filtreDurum === 'pasif' && $row['is_active']) {
        return false;
    }
    return true;
}));

$bolgeListesi = array_values(array_unique(array_filter(array_column($istasyonlar, 'region'))));
sort($bolgeListesi, SORT_STRING | SORT_FLAG_CASE);

$filtreQuery = http_build_query(array_filter([
    'ara'   => $aramaMetni,
    'bolge' => $filtreBolge,
    'durum' => $filtreDurum,
]));
$filtreQueryEk = $filtreQuery !== '' ? '&' . $filtreQuery : '';

// --- Excel'e aktar (?excel=1) - FAZ 8 (devam) — filtrelenmiş listeyi indirir,
// herhangi bir HTML çıktısından önce olmalı ---
if (isset($_GET['excel'])) {
    $spreadsheet = new Spreadsheet();
    $sheet = $spreadsheet->getActiveSheet();
    $sheet->setTitle('İstasyonlar');

    $filtreNotu = [];
    if ($aramaMetni !== '')  $filtreNotu[] = 'Arama: "' . $aramaMetni . '"';
    if ($filtreBolge !== '') $filtreNotu[] = 'Bölge: ' . $filtreBolge;
    if ($filtreDurum !== '') $filtreNotu[] = 'Durum: ' . ($filtreDurum === 'aktif' ? 'Aktif' : 'Pasif');
    $altBaslikMetni = !empty($filtreNotu) ? implode(' | ', $filtreNotu) : ('Oluşturulma: ' . date('d.m.Y'));

    // --- Logo/başlık bloğu - diğer Excel raporlarıyla ortak (includes/logo.php) ---
    $headerRow = eys_excel_baslik_ekle($sheet, 'İstasyonlar (Terfi Merkezleri)', $altBaslikMetni, 'F');

    $basliklar = ['ID', 'Ad', 'Bölge', 'Pompa Sayısı', 'Kurulu Güç (kW)', 'Durum'];
    $sheet->fromArray($basliklar, null, "A{$headerRow}");

    $sheet->getStyle("A{$headerRow}:F{$headerRow}")->getFont()->setBold(true);
    $sheet->getStyle("A{$headerRow}:F{$headerRow}")->getFill()
        ->setFillType(Fill::FILL_SOLID)
        ->getStartColor()->setRGB('0D2E7A');
    $sheet->getStyle("A{$headerRow}:F{$headerRow}")->getFont()->getColor()->setRGB('FFFFFF');
    $sheet->getStyle("A{$headerRow}:F{$headerRow}")->getAlignment()->setHorizontal(Alignment::HORIZONTAL_CENTER);

    $satir = $headerRow + 1;
    foreach ($istasyonlarFiltreli as $row) {
        $sheet->setCellValue("A{$satir}", $row['id']);
        $sheet->setCellValue("B{$satir}", $row['name']);
        $sheet->setCellValue("C{$satir}", $row['region'] ?? '-');
        $sheet->setCellValue("D{$satir}", $row['pump_count'] ?? '-');
        $sheet->setCellValue("E{$satir}", $row['installed_power_kw'] ?? '-');
        $sheet->setCellValue("F{$satir}", $row['is_active'] ? 'Aktif' : 'Pasif');
        $satir++;
    }

    foreach (range('A', 'F') as $kolon) {
        $sheet->getColumnDimension($kolon)->setAutoSize(true);
    }

    $dosyaAdi = 'istasyonlar_' . date('Y-m-d') . '.xlsx';

    header('Content-Type: application/vnd.openxmlformats-officedocument.spreadsheetml.sheet');
    header('Content-Disposition: attachment;filename="' . $dosyaAdi . '"');
    header('Cache-Control: max-age=0');

    $writer = new Xlsx($spreadsheet);
    $writer->save('php://output');
    exit;
}

// --- Sorumlu atama matrisi için: aktif kullanıcılar + mevcut atamalar ---
$aktifKullanicilar = $pdo->query(
    "SELECT id, full_name, role FROM users WHERE is_active = 1 ORDER BY full_name ASC"
)->fetchAll();

$mevcutAtamalar = []; // [station_id][user_id] = true
foreach ($pdo->query("SELECT station_id, user_id FROM istasyon_sorumlulari") as $r) {
    $mevcutAtamalar[(int)$r['station_id']][(int)$r['user_id']] = true;
}
?>
<!DOCTYPE html>
<html lang="tr">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <?= pwa_head_html() ?>
    <title>İstasyonlar - Enerji Tüketim Analiz Sistemi</title>
    <link rel="stylesheet" href="../assets/style.css">
</head>
<body>
<div class="grid-overlay"></div>
<div class="app-shell">

<?= eys_sidebar('istasyonlar', $girisYapan) ?>

    <main class="main">
        <div class="page-eyebrow">Yönetim</div>
        <h1 class="page-title">İstasyonlar (Terfi Merkezleri)</h1>

        <?php if ($hata): ?>
            <div class="hata">✘ <?= htmlspecialchars($hata) ?></div>
        <?php endif; ?>
        <?php if ($basari): ?>
            <div class="basari">✔ <?= htmlspecialchars($basari) ?></div>
        <?php endif; ?>

        <div class="panel">
            <h2>Yeni İstasyon Ekle</h2>
            <p style="color:var(--text-muted); margin-top:-6px; font-size:0.9rem;">
                Kaydettiğinde elektrik ve su sayaçları otomatik oluşturulur — ayrıca sayaç tanımlamana gerek yok.
            </p>
            <form method="POST" action="istasyonlar.php">
                <?= csrf_field() ?>
                <input type="hidden" name="action" value="add_station">

                <label for="name">İstasyon Adı *</label>
                <input type="text" id="name" name="name" maxlength="150" required>

                <label for="region">Bölge</label>
                <input type="text" id="region" name="region" maxlength="100">

                <label for="pump_count">Pompa Sayısı</label>
                <input type="number" id="pump_count" name="pump_count" min="0" max="100" step="1">

                <label for="installed_power_kw">Kurulu Güç (kW)</label>
                <input type="number" id="installed_power_kw" name="installed_power_kw" step="0.01" min="0" max="100000">

                <button type="submit">Ekle</button>
            </form>
        </div>

        <div class="panel">
            <h2>İstasyonları Ara / Filtrele</h2>
            <form method="GET" action="istasyonlar.php" style="display:flex; flex-wrap:wrap; gap:12px; align-items:flex-end;">
                <div>
                    <label for="ara">İstasyon Adı</label>
                    <input type="text" id="ara" name="ara" value="<?= htmlspecialchars($aramaMetni) ?>" placeholder="örn. Terfi Merkezi 1">
                </div>
                <div>
                    <label for="bolge">Bölge</label>
                    <select id="bolge" name="bolge">
                        <option value="">Tümü</option>
                        <?php foreach ($bolgeListesi as $b): ?>
                            <option value="<?= htmlspecialchars($b) ?>" <?= $filtreBolge === $b ? 'selected' : '' ?>><?= htmlspecialchars($b) ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div>
                    <label for="durum">Durum</label>
                    <select id="durum" name="durum">
                        <option value="">Tümü</option>
                        <option value="aktif" <?= $filtreDurum === 'aktif' ? 'selected' : '' ?>>Aktif</option>
                        <option value="pasif" <?= $filtreDurum === 'pasif' ? 'selected' : '' ?>>Pasif</option>
                    </select>
                </div>
                <div>
                    <button type="submit">Filtrele</button>
                </div>
                <?php if ($aramaMetni !== '' || $filtreBolge !== '' || $filtreDurum !== ''): ?>
                <div>
                    <a class="detay" href="istasyonlar.php">Filtreleri Temizle</a>
                </div>
                <?php endif; ?>
            </form>
        </div>

        <div class="panel">
            <h2>
                Mevcut İstasyonlar (<?= count($istasyonlarFiltreli) ?><?= count($istasyonlarFiltreli) !== count($istasyonlar) ? ' / ' . count($istasyonlar) : '' ?>)
            </h2>
            <p style="margin-top:-6px;">
                <a href="istasyonlar.php?excel=1<?= $filtreQueryEk ?>" class="detay">⬇ Excel'e Aktar</a>
                <?php if (count($istasyonlarFiltreli) !== count($istasyonlar)): ?>
                    <span style="color:var(--text-muted); font-size:0.82rem;"> (yalnızca filtrelenmiş <?= count($istasyonlarFiltreli) ?> istasyon indirilir)</span>
                <?php endif; ?>
            </p>
            <?php if (empty($istasyonlarFiltreli)): ?>
                <p style="color:var(--text-muted);">Filtrelerinize uyan istasyon bulunamadı.</p>
            <?php else: ?>
            <table>
                <tr>
                    <th>ID</th>
                    <th>Ad</th>
                    <th>Bölge</th>
                    <th>Pompa Sayısı</th>
                    <th>Kurulu Güç (kW)</th>
                    <th>Durum</th>
                    <th>İşlem</th>
                </tr>
                <?php foreach ($istasyonlarFiltreli as $row): ?>
                <tr>
                    <td class="mono">#<?= $row['id'] ?></td>
                    <td><a class="detay" href="istasyon_detay.php?id=<?= $row['id'] ?>"><?= htmlspecialchars($row['name']) ?></a></td>
                    <td><?= htmlspecialchars($row['region'] ?? '-') ?></td>
                    <td class="mono"><?= $row['pump_count'] ?? '-' ?></td>
                    <td class="mono"><?= $row['installed_power_kw'] ?? '-' ?></td>
                    <td>
                        <span class="<?= $row['is_active'] ? 'aktif' : 'pasif' ?>">
                            <span class="led <?= $row['is_active'] ? 'led--ok' : 'led--danger' ?>"></span>
                            <?= $row['is_active'] ? 'Aktif' : 'Pasif' ?>
                        </span>
                    </td>
                    <td>
                        <form method="POST" action="istasyonlar.php<?= $filtreQuery !== '' ? '?' . htmlspecialchars($filtreQuery) : '' ?>" style="display:inline;">
                            <?= csrf_field() ?>
                            <input type="hidden" name="action" value="toggle_station">
                            <input type="hidden" name="toggle_id" value="<?= $row['id'] ?>">
                            <button type="submit" style="background:none; border:none; padding:0; margin:0; box-shadow:none; min-height:0; width:auto; color:var(--brand-1); text-decoration:none; font-weight:700; cursor:pointer; font-size:0.85rem; font-family:inherit;"><?= $row['is_active'] ? 'Pasife al' : 'Aktife al' ?></button>
                        </form>
                    </td>
                </tr>
                <?php endforeach; ?>
            </table>
            <?php endif; ?>
        </div>
        <div class="panel">
            <h2>Eksik Veri Hatırlatma Otomasyonu</h2>
            <p style="color:var(--text-muted); margin-top:-6px; font-size:0.9rem;">
                Aşağıdaki sorumlu ataması yapılmış istasyonlarda, belirttiğiniz gün sayısı kadar veri
                girişi yapılmazsa sistem otomatik olarak hatırlatma e-postası gönderir. Sunucuda
                <code>eksik_veri_hatirlatici_cron.php</code>'nin Görev Zamanlayıcı ile <b>her gün</b>
                çalışacak şekilde kurulu olması gerekir; bu panel sadece açık/kapalı ve kaç gün
                kontrolü yapılacağını belirler.
            </p>
            <?php if ($otomasyonHata): ?>
                <div class="hata">✘ <?= htmlspecialchars($otomasyonHata) ?></div>
            <?php endif; ?>
            <?php if ($otomasyonBasari): ?>
                <div class="basari">✔ <?= htmlspecialchars($otomasyonBasari) ?></div>
            <?php endif; ?>
            <form method="POST" action="istasyonlar.php">
                <?= csrf_field() ?>
                <input type="hidden" name="action" value="update_eksik_veri_ayarlari">

                <label style="display:flex; align-items:center; gap:8px; font-weight:400;">
                    <input type="checkbox" name="otomatik_aktif" value="1" style="width:auto;"
                           <?= $eksikVeriAyarlari['eksik_veri_otomatik_aktif'] ? 'checked' : '' ?>>
                    Otomatik eksik veri hatırlatması aktif
                </label>

                <label for="kontrol_gun">Kaç Gün Veri Girilmezse Hatırlatma Gönderilsin</label>
                <input type="number" id="kontrol_gun" name="kontrol_gun" min="1" max="30"
                       value="<?= (int)$eksikVeriAyarlari['eksik_veri_kontrol_gun'] ?>">

                <button type="submit">Ayarları Kaydet</button>
            </form>
        </div>

        <div class="panel">
            <h2>İstasyon Sorumluları Ata</h2>
            <p style="color:var(--text-muted); margin-top:-6px; font-size:0.9rem;">
                Bir istasyonda seçilen aralıkta veri girişi yapılmazsa, hatırlatma e-postası burada
                işaretlenen sorumlulara gider. Sorumlusu olmayan istasyonlar için genel bildirim
                adresine gönderilir. (E-postası kayıtlı olmayan kullanıcılara gönderim yapılamaz —
                Kullanıcı Yönetimi'nden e-posta ekleyin.) Bu liste her zaman <b>tüm</b> istasyonları
                gösterir, yukarıdaki arama/filtreden etkilenmez.
            </p>
            <?php if (empty($aktifKullanicilar)): ?>
                <p style="color:var(--text-muted);">Aktif kullanıcı bulunmuyor.</p>
            <?php else: ?>
            <form method="POST" action="istasyonlar.php" style="overflow-x:auto;">
                <?= csrf_field() ?>
                <input type="hidden" name="action" value="update_sorumlular">
                <table>
                    <tr>
                        <th>İstasyon</th>
                        <?php foreach ($aktifKullanicilar as $k): ?>
                            <th><?= htmlspecialchars($k['full_name']) ?><br>
                                <span style="font-weight:400; color:var(--text-muted); font-size:0.8rem;">
                                    (<?= $k['role'] === 'yonetici' ? 'Yönetici' : 'Personel' ?>)
                                </span>
                            </th>
                        <?php endforeach; ?>
                    </tr>
                    <?php foreach ($istasyonlar as $ist): ?>
                    <tr>
                        <td><?= htmlspecialchars($ist['name']) ?></td>
                        <?php foreach ($aktifKullanicilar as $k): ?>
                            <td style="text-align:center;">
                                <input type="checkbox"
                                       name="sorumlu[<?= $ist['id'] ?>][]"
                                       value="<?= $k['id'] ?>"
                                       <?= isset($mevcutAtamalar[$ist['id']][$k['id']]) ? 'checked' : '' ?>>
                            </td>
                        <?php endforeach; ?>
                    </tr>
                    <?php endforeach; ?>
                </table>
                <button type="submit" style="margin-top:12px;">Atamaları Kaydet</button>
            </form>
            <?php endif; ?>
        </div>

    </main>
</div>
</body>
</html>