<?php
/**
 * api_anahtarlari.php
 * API anahtarı oluşturma / listeleme / iptal etme - FAZ 8 (API katmanı).
 * Sadece yöneticiler erişebilir. Ham anahtar yalnızca oluşturma anında
 * bir kez gösterilir, veritabanında sadece SHA-256 hash'i tutulur.
 */

require_once __DIR__ . '/../includes/config.php';
require_once __DIR__ . '/../includes/pwa.php';
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/csrf.php';
require_once __DIR__ . '/../includes/sidebar.php';
require_role(['yonetici']);

$girisYapan = current_user();

$hata = '';
$basari = '';
$yeniAnahtarGosterimi = null; // sadece oluşturma anında bir kez gösterilir

// Bir anahtar bu kadar gündür kullanılmadıysa (veya hiç kullanılmadıysa
// oluşturulalı bu kadar gün geçtiyse) "uzun süredir kullanılmadı" uyarısı gösterilir.
const API_ANAHTAR_UYARI_GUN = 30;

if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action']) && $_POST['action'] === 'create_key') {
    csrf_verify();

    $aciklama = trim($_POST['aciklama'] ?? '');
    $yazmaIzni = isset($_POST['yazma_izni']) ? 1 : 0;

    if ($aciklama === '') {
        $hata = 'Açıklama zorunludur (örn. "Mobil uygulama pilotu", "SCADA test").';
    } elseif (mb_strlen($aciklama) > 150) {
        $hata = 'Açıklama çok uzun (en fazla 150 karakter).';
    } else {
        $hamAnahtar = 'eys_' . bin2hex(random_bytes(24)); // eys_ + 48 hex karakter
        $hash = hash('sha256', $hamAnahtar);
        $onizleme = substr($hamAnahtar, 0, 10) . '…';

        try {
            $stmt = $pdo->prepare(
                "INSERT INTO api_anahtarlari (anahtar_hash, anahtar_onizleme, aciklama, yazma_izni, olusturan_user_id)
                 VALUES (:hash, :onizleme, :aciklama, :yazma, :user_id)"
            );
            $stmt->execute([
                ':hash'      => $hash,
                ':onizleme'  => $onizleme,
                ':aciklama'  => $aciklama,
                ':yazma'     => $yazmaIzni,
                ':user_id'   => $girisYapan['id'],
            ]);
            $yeniAnahtarGosterimi = $hamAnahtar;
            $basari = 'Yeni API anahtarı oluşturuldu. Bu anahtarı ŞİMDİ kopyalayın — bir daha gösterilmeyecek.';
            kaydet_log('api_anahtar_olustur', sprintf('Yeni API anahtarı: "%s" (yazma izni: %s)', $aciklama, $yazmaIzni ? 'evet' : 'hayır'));
        } catch (PDOException $e) {
            $hata = 'Anahtar oluşturulurken bir hata oluştu.';
        }
    }
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'revoke_key') {
    csrf_verify();
    $iptalId = (int)($_POST['iptal_id'] ?? 0);
    $stmt = $pdo->prepare("UPDATE api_anahtarlari SET is_active = 0 WHERE id = :id");
    $stmt->execute([':id' => $iptalId]);
    kaydet_log('api_anahtar_iptal', sprintf('API anahtarı #%d iptal edildi.', $iptalId));
    header('Location: api_anahtarlari.php');
    exit;
}

$anahtarlar = $pdo->query(
    "SELECT a.id, a.anahtar_onizleme, a.aciklama, a.yazma_izni, a.is_active, a.son_kullanim_at, a.created_at, u.full_name AS olusturan
     FROM api_anahtarlari a
     LEFT JOIN users u ON u.id = a.olusturan_user_id
     ORDER BY a.created_at DESC"
)->fetchAll();

// Her anahtar için "uzun süredir kullanılmadı" durumunu önceden hesapla.
$simdi = new DateTime();
foreach ($anahtarlar as &$a) {
    $a['uzun_suredir_kullanilmadi'] = false;
    if ($a['is_active']) {
        $referansTarih = $a['son_kullanim_at'] ?: $a['created_at'];
        if ($referansTarih) {
            $referansDt = new DateTime($referansTarih);
            $farkGun = $simdi->diff($referansDt)->days;
            $a['uzun_suredir_kullanilmadi'] = $farkGun >= API_ANAHTAR_UYARI_GUN;
        }
    }
}
unset($a);
?>
<!DOCTYPE html>
<html lang="tr">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <?= pwa_head_html() ?>
    <title>API Anahtarları - Enerji Tüketim Analiz Sistemi</title>
    <link rel="stylesheet" href="../assets/style.css">
</head>
<body>
<div class="grid-overlay"></div>
<div class="app-shell">

<?= eys_sidebar('api_anahtarlari', $girisYapan) ?>

    <main class="main">
        <div class="page-eyebrow">Entegrasyon</div>
        <h1 class="page-title">API Anahtarları</h1>

        <?php if ($hata): ?>
            <div class="hata">✘ <?= htmlspecialchars($hata) ?></div>
        <?php endif; ?>
        <?php if ($basari): ?>
            <div class="basari">✔ <?= htmlspecialchars($basari) ?></div>
        <?php endif; ?>

        <?php if ($yeniAnahtarGosterimi): ?>
        <div class="panel" style="border-color:#ffd166;">
            <h2>⚠ Yeni Anahtarınız (bir kez gösteriliyor)</h2>
            <p style="color:var(--text-muted); font-size:0.88rem;">
                Bu anahtarı şimdi kopyalayıp güvenli bir yere kaydedin. Sayfayı yeniledikten sonra
                bir daha görüntülenemez — kaybederseniz yeni bir anahtar oluşturmanız gerekir.
            </p>
            <div style="background:var(--bg-input); border:1px solid var(--border-line); border-radius:8px; padding:14px; font-family:var(--font-mono); font-size:0.95rem; word-break:break-all; user-select:all;">
                <?= htmlspecialchars($yeniAnahtarGosterimi) ?>
            </div>
        </div>
        <?php endif; ?>

        <div class="panel">
            <h2>Yeni API Anahtarı Oluştur</h2>
            <form method="POST" action="api_anahtarlari.php">
                <?= csrf_field() ?>
                <input type="hidden" name="action" value="create_key">

                <label for="aciklama">Açıklama *</label>
                <input type="text" id="aciklama" name="aciklama" maxlength="150" required
                       placeholder="örn. Mobil uygulama pilotu, SCADA entegrasyon testi">

                <label style="display:flex; align-items:center; gap:8px; margin-top:16px; cursor:pointer;">
                    <input type="checkbox" name="yazma_izni" value="1" style="width:auto;">
                    Yazma izni ver (bu anahtarla yeni sayaç okuması eklenebilir — vermezsen anahtar salt-okunur olur)
                </label>

                <button type="submit">Anahtar Oluştur</button>
            </form>
        </div>

        <div class="panel">
            <h2>Mevcut Anahtarlar (<?= count($anahtarlar) ?>)</h2>
            <?php if (empty($anahtarlar)): ?>
                <p style="color:var(--text-muted);">Henüz bir API anahtarı oluşturulmamış.</p>
            <?php else: ?>
            <table>
                <tr>
                    <th>Anahtar</th>
                    <th>Açıklama</th>
                    <th>İzin</th>
                    <th>Oluşturan</th>
                    <th>Son Kullanım</th>
                    <th>Durum</th>
                    <th>İşlem</th>
                </tr>
                <?php foreach ($anahtarlar as $a): ?>
                <tr>
                    <td class="mono"><?= htmlspecialchars($a['anahtar_onizleme']) ?></td>
                    <td><?= htmlspecialchars($a['aciklama']) ?></td>
                    <td><?= $a['yazma_izni'] ? 'Okuma + Yazma' : 'Sadece Okuma' ?></td>
                    <td><?= htmlspecialchars($a['olusturan'] ?? '-') ?></td>
                    <td class="mono" style="font-size:0.82rem;">
                        <?= $a['son_kullanim_at'] ? htmlspecialchars($a['son_kullanim_at']) : 'Hiç kullanılmadı' ?>
                        <?php if ($a['uzun_suredir_kullanilmadi']): ?>
                            <br>
                            <span class="durum-etiket" style="color:var(--accent-warn); font-size:0.76rem; margin-top:2px;" title="<?= API_ANAHTAR_UYARI_GUN ?> günden uzun süredir kullanılmadı">
                                <span class="led led--warn"></span> Uzun süredir kullanılmadı
                            </span>
                        <?php endif; ?>
                    </td>
                    <td>
                        <span class="<?= $a['is_active'] ? 'aktif' : 'pasif' ?>">
                            <span class="led <?= $a['is_active'] ? 'led--ok' : 'led--danger' ?>"></span>
                            <?= $a['is_active'] ? 'Aktif' : 'İptal Edildi' ?>
                        </span>
                    </td>
                    <td>
                        <?php if ($a['is_active']): ?>
                            <form method="POST" action="api_anahtarlari.php" style="display:inline;"
                                  onsubmit="return confirm('Bu API anahtarını iptal etmek istediğinize emin misiniz? Bu anahtarı kullanan tüm entegrasyonlar çalışmayı durduracak.');">
                                <?= csrf_field() ?>
                                <input type="hidden" name="action" value="revoke_key">
                                <input type="hidden" name="iptal_id" value="<?= $a['id'] ?>">
                                <button type="submit" style="background:none; border:none; padding:0; margin:0; box-shadow:none; min-height:0; width:auto; color:#e5484d; text-decoration:none; font-weight:700; cursor:pointer; font-size:0.85rem; font-family:inherit;">İptal Et</button>
                            </form>
                        <?php else: ?>
                            <span style="color:var(--text-muted); font-size:0.85rem;">-</span>
                        <?php endif; ?>
                    </td>
                </tr>
                <?php endforeach; ?>
            </table>
            <?php endif; ?>
        </div>

        <div class="panel">
            <h2>API Kullanımı</h2>
            <p style="color:var(--text-muted); font-size:0.88rem;">
                Uç noktalar ve örnek istekler için <code>README_API.md</code> dosyasına bakın.
                Her istek, HTTP başlığında <code>X-API-Key: &lt;anahtarınız&gt;</code> göndermelidir.
            </p>
        </div>
    </main>
</div>
</body>
</html>