<?php
/**
 * anomali_ayarlari.php
 * Anomali tespit eşiklerini (eşik yüzdesi, min. geçmiş okuma sayısı, pencere
 * gün sayısı) yöneticinin panelden düzenleyebildiği sayfa - FAZ 9.
 * Değerler anomali_ayarlari tablosunda (id=1, tek satır) tutulur ve
 * includes/config.php tarafından her istekte okunup ANOMALI_* sabitlerine
 * yüklenir (bkz. config.php).
 */

require_once __DIR__ . '/../includes/config.php';
require_once __DIR__ . '/../includes/pwa.php';
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/csrf.php';
require_once __DIR__ . '/../includes/sidebar.php';
require_login();

$girisYapan = current_user();

// Sadece yöneticiler erişebilir.
if (($girisYapan['role'] ?? '') !== 'yonetici') {
    header('Location: dashboard.php');
    exit;
}

$hata = '';
$basari = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action']) && $_POST['action'] === 'ayar_guncelle') {
    csrf_verify();

    $esikYuzde      = $_POST['esik_yuzde'] !== '' ? (float)str_replace(',', '.', $_POST['esik_yuzde']) : null;
    $minGecmisOkuma = $_POST['min_gecmis_okuma'] !== '' ? (int)$_POST['min_gecmis_okuma'] : null;
    $pencereGun     = $_POST['pencere_gun'] !== '' ? (int)$_POST['pencere_gun'] : null;

    if ($esikYuzde === null || $esikYuzde < 1 || $esikYuzde > 100) {
        $hata = 'Eşik yüzdesi 1 ile 100 arasında olmalı.';
    } elseif ($minGecmisOkuma === null || $minGecmisOkuma < 1 || $minGecmisOkuma > 100) {
        $hata = 'Asgari geçmiş okuma sayısı 1 ile 100 arasında olmalı.';
    } elseif ($pencereGun === null || $pencereGun < 1 || $pencereGun > 365) {
        $hata = 'Pencere gün sayısı 1 ile 365 arasında olmalı.';
    } else {
        try {
            $stmt = $pdo->prepare(
                "INSERT INTO anomali_ayarlari (id, esik_yuzde, min_gecmis_okuma, pencere_gun, updated_by)
                 VALUES (1, :esik, :min_gecmis, :pencere, :updated_by)
                 ON DUPLICATE KEY UPDATE
                    esik_yuzde = VALUES(esik_yuzde),
                    min_gecmis_okuma = VALUES(min_gecmis_okuma),
                    pencere_gun = VALUES(pencere_gun),
                    updated_by = VALUES(updated_by)"
            );
            $stmt->execute([
                ':esik'       => $esikYuzde,
                ':min_gecmis' => $minGecmisOkuma,
                ':pencere'    => $pencereGun,
                ':updated_by' => $girisYapan['full_name'],
            ]);

            kaydet_log('anomali_ayar_guncelle', sprintf(
                'Anomali ayarları güncellendi: eşik %%%s, min. geçmiş okuma %d, pencere %d gün.',
                $esikYuzde, $minGecmisOkuma, $pencereGun
            ));

            $basari = 'Ayarlar kaydedildi. Yeni değerler bir sonraki sayaç okuma girişinden itibaren geçerli olacak.';

            // Bu istekte config.php zaten yüklenmişti (eski değerlerle) — az önce
            // kaydedilen yeni değerleri sayfanın geri kalanında göstermek için yerel olarak güncelliyoruz.
            $anomaliAyarlari = [
                'esik_yuzde'        => $esikYuzde,
                'min_gecmis_okuma'  => $minGecmisOkuma,
                'pencere_gun'       => $pencereGun,
            ];
        } catch (PDOException $e) {
            $hata = 'Kayıt sırasında bir hata oluştu. anomali_ayarlari tablosunun oluşturulduğundan emin olun.';
        }
    }
}

// Formda gösterilecek güncel değerler — POST başarısızsa veya sayfa ilk kez
// açıldıysa config.php'nin veritabanından okuduğu değerler kullanılır.
$mevcutEsikYuzde      = $anomaliAyarlari['esik_yuzde'] ?? ANOMALI_ESIK_YUZDE;
$mevcutMinGecmisOkuma = $anomaliAyarlari['min_gecmis_okuma'] ?? ANOMALI_MIN_GECMIS_OKUMA;
$mevcutPencereGun     = $anomaliAyarlari['pencere_gun'] ?? ANOMALI_PENCERE_GUN;

// Son güncelleme bilgisini göstermek için (varsa) tablodan tekrar çekiyoruz.
$sonGuncelleme = null;
try {
    $sonGuncelleme = $pdo->query(
        "SELECT updated_by, updated_at FROM anomali_ayarlari WHERE id = 1"
    )->fetch();
} catch (PDOException $e) {
    $sonGuncelleme = null;
}
?>
<!DOCTYPE html>
<html lang="tr">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <?= pwa_head_html() ?>
    <title>Anomali Ayarları - Enerji Tüketim Analiz Sistemi</title>
    <link rel="stylesheet" href="../assets/style.css">
</head>
<body>
<div class="grid-overlay"></div>
<div class="app-shell">

    <?= eys_sidebar('anomali_ayarlari', $girisYapan) ?>

    <main class="main">
        <div class="page-eyebrow">Yönetim</div>
        <h1 class="page-title">Anomali Ayarları</h1>

        <?php if ($hata): ?>
            <div class="hata">✘ <?= htmlspecialchars($hata) ?></div>
        <?php endif; ?>
        <?php if ($basari): ?>
            <div class="basari">✔ <?= htmlspecialchars($basari) ?></div>
        <?php endif; ?>

        <div class="panel">
            <h2>Eşik Değerlerini Düzenle</h2>
            <p style="margin-top:-6px; color:var(--text-muted); font-size:0.9rem;">
                Bu değerler, sayaç okuma girişindeki (ve toplu yükleme / API'deki) otomatik anomali
                tespitini kontrol eder. Bir okuma, aynı sayacın geçmiş ortalamasından belirlenen yüzdenin
                üzerinde saparsa anomali olarak işaretlenir ve kayıttan önce kullanıcıdan onay istenir.
            </p>

            <form method="POST" action="anomali_ayarlari.php">
                <?= csrf_field() ?>
                <input type="hidden" name="action" value="ayar_guncelle">

                <label for="esik_yuzde">Eşik Yüzdesi (%)</label>
                <input type="number" id="esik_yuzde" name="esik_yuzde" step="0.1" min="1" max="100"
                       value="<?= htmlspecialchars((string)$mevcutEsikYuzde) ?>" required>
                <p style="margin:4px 0 0; color:var(--text-muted); font-size:0.8rem;">
                    Yeni değer, geçmiş ortalamadan bu yüzdenin üzerinde sapıyorsa anomali sayılır.
                </p>

                <label for="min_gecmis_okuma">Asgari Geçmiş Okuma Sayısı</label>
                <input type="number" id="min_gecmis_okuma" name="min_gecmis_okuma" step="1" min="1" max="100"
                       value="<?= htmlspecialchars((string)$mevcutMinGecmisOkuma) ?>" required>
                <p style="margin:4px 0 0; color:var(--text-muted); font-size:0.8rem;">
                    Bir sayaç için pencere içinde bu sayıdan az geçmiş okuma varsa, henüz karşılaştırılacak
                    yeterli tarihçe olmadığı için anomali kararı verilmez (örn. yeni eklenen istasyonlar).
                </p>

                <label for="pencere_gun">Pencere (Gün)</label>
                <input type="number" id="pencere_gun" name="pencere_gun" step="1" min="1" max="365"
                       value="<?= htmlspecialchars((string)$mevcutPencereGun) ?>" required>
                <p style="margin:4px 0 0; color:var(--text-muted); font-size:0.8rem;">
                    Geçmiş ortalama, yeni okumadan geriye doğru bu kadar gün içindeki kayıtlardan hesaplanır.
                </p>

                <button type="submit">Kaydet</button>
            </form>

            <?php if ($sonGuncelleme && $sonGuncelleme['updated_by']): ?>
                <p style="margin-top:18px; padding-top:14px; border-top:1px solid var(--border-line-soft, #eee); color:var(--text-muted); font-size:0.82rem;">
                    Son güncelleyen: <strong><?= htmlspecialchars($sonGuncelleme['updated_by']) ?></strong>
                    — <?= htmlspecialchars($sonGuncelleme['updated_at']) ?>
                </p>
            <?php endif; ?>
        </div>
    </main>
</div>
</body>
</html>