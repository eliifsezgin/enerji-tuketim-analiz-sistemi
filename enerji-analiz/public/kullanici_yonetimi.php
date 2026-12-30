<?php
/**
 * kullanici_yonetimi.php
 * Kullanıcı ekleme / düzenleme / listeleme (arama-filtre) / aktif-pasif yapma - FAZ 6
 * FAZ 7: sidebar includes/sidebar.php'ye taşındı.
 * FAZ 8: parola politikası ve benzersizlik kontrolleri includes/parola.php'ye
 * taşındı (kayit.php ile ortak kullanılıyor); kullanıcı adı ve şifre
 * benzersizliği burada ayrıca INSERT/UPDATE öncesi de kontrol ediliyor.
 * FAZ 8 (devam): kullanıcı düzenleme, arama/filtre, kayıt tarihi sütunu,
 * canlı parola göstergesi ve rastgele parola üret butonu eklendi.
 * FAZ 8 (devam 2): "son giriş tarihi" sütunu eklendi. users tablosunda bu bilgi
 * ayrıca tutulmadığı için islem_loglari tablosundaki başarılı 'login' kayıtlarının
 * en sonuncusundan türetiliyor.
 * FAZ 8 (devam 3): filtrelenmiş listeyi Excel'e aktarma eklendi.
 * kurulum_kullanici.php'nin güvenli, kalıcı yerine geçenidir. Sadece yöneticiler
 * erişebilir, CSRF korumalı ve asgari parola politikası zorunlu kılınmıştır.
 */

require_once __DIR__ . '/../includes/config.php';
require_once __DIR__ . '/../includes/pwa.php';
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/csrf.php';
require_once __DIR__ . '/../includes/sidebar.php';
require_once __DIR__ . '/../includes/parola.php';
require_once __DIR__ . '/../includes/bildirim.php';
require_role(['yonetici']);

$girisYapan = current_user();

$hata = '';
$basari = '';

const DAVET_GECERLILIK_GUN = 3;

/**
 * Sistemin kendi tabanına göre aktivasyon linkinin kök adresini oluşturur
 * (örn. http://localhost/ENERJI-ANALIZ/public/). HTTPS/host bilgisini
 * sunucudan okur, elle sabit yazmaktan kaçınmak için.
 */
function eys_taban_url(): string {
    $protokol = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') ? 'https://' : 'http://';
    $host = $_SERVER['HTTP_HOST'] ?? 'localhost';
    $dizin = rtrim(dirname($_SERVER['SCRIPT_NAME']), '/');
    return $protokol . $host . $dizin . '/';
}

// --- Yeni personel davet etme - FAZ 9 (davet sistemi, self-registration'ın yerine) ---
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action']) && $_POST['action'] === 'invite_user') {
    csrf_verify();

    $username  = trim($_POST['username'] ?? '');
    $full_name = trim($_POST['full_name'] ?? '');
    $email     = trim($_POST['email'] ?? '');
    $role      = $_POST['role'] ?? 'personel';

    if ($username === '' || $full_name === '' || $email === '') {
        $hata = 'Kullanıcı adı, ad soyad ve e-posta zorunludur.';
    } elseif (mb_strlen($username) > 50) {
        $hata = 'Kullanıcı adı çok uzun (en fazla 50 karakter).';
    } elseif (!filter_var($email, FILTER_VALIDATE_EMAIL) || mb_strlen($email) > 150) {
        $hata = 'Geçerli bir e-posta adresi girin (en fazla 150 karakter).';
    } elseif (!in_array($role, ['personel', 'yonetici'], true)) {
        $hata = 'Geçersiz rol.';
    } elseif (kullanici_adi_alinmis_mi($pdo, $username)) {
        $hata = 'Bu kullanıcı adı zaten kullanılıyor.';
    } elseif ((function () use ($pdo, $email) {
        $s = $pdo->prepare("SELECT id FROM users WHERE email = :email");
        $s->execute([':email' => $email]);
        return (bool)$s->fetch();
    })()) {
        $hata = 'Bu e-posta adresi başka bir kullanıcı tarafından kullanılıyor.';
    } else {
        try {
            // Aktivasyon tamamlanana kadar hiçbir şifreyle eşleşmeyecek geçersiz
            // bir placeholder hash - password_hash() asla bu formatı üretmez
            // (geçerli bir bcrypt hash değil), bu yüzden password_verify() her
            // zaman false döner.
            $placeholderHash = 'DAVET_BEKLENIYOR_' . bin2hex(random_bytes(16));
            $token = bin2hex(random_bytes(32));
            $sonGecerlilik = date('Y-m-d H:i:s', strtotime('+' . DAVET_GECERLILIK_GUN . ' days'));

            $stmt = $pdo->prepare(
                "INSERT INTO users (username, password_hash, full_name, email, role, is_active, invitation_token, invitation_expires_at)
                 VALUES (:u, :p, :f, :e, :r, 0, :t, :exp)"
            );
            $stmt->execute([
                ':u' => $username, ':p' => $placeholderHash, ':f' => $full_name,
                ':e' => $email, ':r' => $role, ':t' => $token, ':exp' => $sonGecerlilik,
            ]);

            $aktivasyonLinki = eys_taban_url() . 'aktivasyon.php?token=' . $token;
            $gonderildiMi = davet_email_gonder($email, $full_name, $aktivasyonLinki, $girisYapan['full_name']);

            $basari = $gonderildiMi
                ? "\"$full_name\" davet edildi, aktivasyon e-postası gönderildi."
                : "\"$full_name\" davet edildi, ANCAK e-posta gönderilemedi (SMTP ayarlarını kontrol edin). Aktivasyon linkini elle iletebilirsiniz: $aktivasyonLinki";
            kaydet_log('user_invite', sprintf('Yeni davet: "%s" <%s> (%s)', $full_name, $email, $role));
        } catch (PDOException $e) {
            $hata = ($e->getCode() == 23000)
                ? 'Bu kullanıcı adı veya e-posta zaten kullanılıyor.'
                : 'Davet gönderilirken bir hata oluştu.';
        }
    }
}

// --- Daveti yeniden gönder (süresi dolmuş veya kaybolmuş davetler için) ---
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action']) && $_POST['action'] === 'resend_invite') {
    csrf_verify();
    $userId = (int)($_POST['user_id'] ?? 0);

    $stmt = $pdo->prepare("SELECT full_name, email, is_active, invitation_token FROM users WHERE id = :id");
    $stmt->execute([':id' => $userId]);
    $kullanici = $stmt->fetch();

    if (!$kullanici || $kullanici['is_active'] || !$kullanici['invitation_token'] || !$kullanici['email']) {
        $hata = 'Bu kullanıcıya davet yeniden gönderilemez (zaten aktif veya e-postası yok).';
    } else {
        $yeniToken = bin2hex(random_bytes(32));
        $sonGecerlilik = date('Y-m-d H:i:s', strtotime('+' . DAVET_GECERLILIK_GUN . ' days'));
        $pdo->prepare("UPDATE users SET invitation_token = :t, invitation_expires_at = :exp WHERE id = :id")
            ->execute([':t' => $yeniToken, ':exp' => $sonGecerlilik, ':id' => $userId]);

        $aktivasyonLinki = eys_taban_url() . 'aktivasyon.php?token=' . $yeniToken;
        $gonderildiMi = davet_email_gonder($kullanici['email'], $kullanici['full_name'], $aktivasyonLinki, $girisYapan['full_name']);

        $basari = $gonderildiMi
            ? 'Davet yeniden gönderildi.'
            : "Davet linki yenilendi ANCAK e-posta gönderilemedi. Link: $aktivasyonLinki";
        kaydet_log('user_invite_resend', sprintf('Kullanıcı #%d için davet yenilendi.', $userId));
    }
}

// --- Bekleyen daveti iptal et (kullanıcıyı tamamen siler - henüz hiçbir
// veriye bağlı değil çünkü daha giriş yapmamış) ---
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action']) && $_POST['action'] === 'cancel_invite') {
    csrf_verify();
    $userId = (int)($_POST['user_id'] ?? 0);

    $stmt = $pdo->prepare("SELECT full_name, is_active, invitation_token FROM users WHERE id = :id");
    $stmt->execute([':id' => $userId]);
    $kullanici = $stmt->fetch();

    if (!$kullanici || $kullanici['is_active'] || !$kullanici['invitation_token']) {
        $hata = 'Sadece bekleyen (henüz aktive edilmemiş) davetler iptal edilebilir.';
    } else {
        $pdo->prepare("DELETE FROM users WHERE id = :id")->execute([':id' => $userId]);
        $basari = "\"{$kullanici['full_name']}\" daveti iptal edildi.";
        kaydet_log('user_invite_cancel', sprintf('Kullanıcı #%d daveti iptal edildi.', $userId));
    }
}


// --- Kullanıcı düzenleme ---
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action']) && $_POST['action'] === 'edit_user') {
    csrf_verify();

    $duzenlenenId = (int)($_POST['id'] ?? 0);
    $username     = trim($_POST['username'] ?? '');
    $password     = $_POST['password'] ?? '';
    $full_name    = trim($_POST['full_name'] ?? '');
    $email        = trim($_POST['email'] ?? '');
    $role         = $_POST['role'] ?? 'personel';
    $kendiHesabiMi = ($duzenlenenId === (int)$girisYapan['id']);

    if ($kendiHesabiMi) {
        $stmtMevcutRol = $pdo->prepare("SELECT role FROM users WHERE id = :id");
        $stmtMevcutRol->execute([':id' => $duzenlenenId]);
        $role = $stmtMevcutRol->fetchColumn() ?: $role;
    }

    if ($duzenlenenId <= 0) {
        $hata = 'Geçersiz kullanıcı.';
    } elseif ($username === '' || $full_name === '') {
        $hata = 'Kullanıcı adı ve ad soyad zorunludur.';
    } elseif (mb_strlen($username) > 50) {
        $hata = 'Kullanıcı adı çok uzun (en fazla 50 karakter).';
    } elseif ($email !== '' && (!filter_var($email, FILTER_VALIDATE_EMAIL) || mb_strlen($email) > 150)) {
        $hata = 'Geçerli bir e-posta adresi girin (en fazla 150 karakter).';
    } elseif (!in_array($role, ['personel', 'yonetici'], true)) {
        $hata = 'Geçersiz rol.';
    } elseif ($password !== '' && !parola_gecerli_mi($password)) {
        $hata = 'Yeni parola en az 8 karakter olmalı, en az bir harf ile bir rakam içermeli ve boşluk içermemelidir.';
    } elseif (kullanici_adi_alinmis_mi($pdo, $username, $duzenlenenId)) {
        $hata = 'Bu kullanıcı adı başka bir kullanıcı tarafından kullanılıyor.';
    } elseif ($email !== '' && (function () use ($pdo, $email, $duzenlenenId) {
        $s = $pdo->prepare("SELECT id FROM users WHERE email = :email AND id != :id");
        $s->execute([':email' => $email, ':id' => $duzenlenenId]);
        return (bool)$s->fetch();
    })()) {
        $hata = 'Bu e-posta adresi başka bir kullanıcı tarafından kullanılıyor.';
    } elseif ($password !== '' && sifre_baskasi_tarafindan_kullaniliyor_mu($pdo, $password, $duzenlenenId)) {
        $hata = 'Bu parola kullanılamıyor. Lütfen farklı bir parola deneyin.';
    } else {
        try {
            if ($password !== '') {
                $hash = password_hash($password, PASSWORD_DEFAULT);
                $stmt = $pdo->prepare(
                    "UPDATE users SET username = :u, full_name = :f, email = :e, role = :r, password_hash = :p WHERE id = :id"
                );
                $stmt->execute([':u' => $username, ':f' => $full_name, ':e' => $email !== '' ? $email : null, ':r' => $role, ':p' => $hash, ':id' => $duzenlenenId]);
                $parolaDegistiMi = true;
            } else {
                $stmt = $pdo->prepare(
                    "UPDATE users SET username = :u, full_name = :f, email = :e, role = :r WHERE id = :id"
                );
                $stmt->execute([':u' => $username, ':f' => $full_name, ':e' => $email !== '' ? $email : null, ':r' => $role, ':id' => $duzenlenenId]);
                $parolaDegistiMi = false;
            }
            $basari = "\"$username\" kullanıcısı güncellendi" . ($parolaDegistiMi ? ' (parola dahil).' : '.');
            kaydet_log('user_edit', sprintf(
                'Kullanıcı #%d güncellendi: "%s" (%s)%s',
                $duzenlenenId, $username, $role, $parolaDegistiMi ? ' - parola değiştirildi' : ''
            ));
        } catch (PDOException $e) {
            $hata = ($e->getCode() == 23000)
                ? 'Bu kullanıcı adı veya e-posta zaten kullanılıyor.'
                : 'Kullanıcı güncellenirken bir hata oluştu.';
        }
    }
}

// --- Kullanıcı aktif/pasif durumu değiştirme ---
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'toggle_user') {
    csrf_verify();
    $toggleId = (int)($_POST['toggle_id'] ?? 0);
    // Kendi hesabını pasife alamaz — sistemden kilitlenip kalmasın diye.
    // Bekleyen bir davet henüz aktive edilmediği için toggle edilemez —
    // "Daveti Yeniden Gönder" / "Daveti İptal Et" kullanılmalı.
    $stmt = $pdo->prepare("SELECT is_active, invitation_token FROM users WHERE id = :id");
    $stmt->execute([':id' => $toggleId]);
    $hedef = $stmt->fetch();

    if ($toggleId !== (int)$girisYapan['id'] && $hedef && !($hedef['invitation_token'] && !$hedef['is_active'])) {
        $stmt = $pdo->prepare("UPDATE users SET is_active = 1 - is_active WHERE id = :id");
        $stmt->execute([':id' => $toggleId]);
        kaydet_log('user_toggle', sprintf('Kullanıcı #%d aktif/pasif durumu değiştirildi.', $toggleId));
    }
    // Listedeki arama/filtre korunur.
    header('Location: kullanici_yonetimi.php' . (!empty($_GET) ? '?' . http_build_query($_GET) : ''));
    exit;
}

// --- Arama / filtreleme ---
$aramaMetni  = trim($_GET['ara'] ?? '');
$filtreRol   = trim($_GET['rol'] ?? '');
$filtreDurum = trim($_GET['durum'] ?? '');

$kosullar = [];
$parametreler = [];

if ($aramaMetni !== '') {
    $kosullar[] = '(username LIKE :arama OR full_name LIKE :arama2)';
    $parametreler[':arama']  = '%' . $aramaMetni . '%';
    $parametreler[':arama2'] = '%' . $aramaMetni . '%';
}
if (in_array($filtreRol, ['personel', 'yonetici'], true)) {
    $kosullar[] = 'role = :rol';
    $parametreler[':rol'] = $filtreRol;
}
if ($filtreDurum === 'aktif') {
    $kosullar[] = 'is_active = 1';
} elseif ($filtreDurum === 'pasif') {
    $kosullar[] = 'is_active = 0';
}

$whereSql = !empty($kosullar) ? ('WHERE ' . implode(' AND ', $kosullar)) : '';

$filtreQuery = http_build_query(array_filter([
    'ara'   => $aramaMetni,
    'rol'   => $filtreRol,
    'durum' => $filtreDurum,
]));
$filtreQueryEk = $filtreQuery !== '' ? '&' . $filtreQuery : '';

// --- Listeleme ---
$stmt = $pdo->prepare(
    "SELECT id, username, full_name, email, role, is_active, created_at, invitation_token, invitation_expires_at, sg.son_giris
     FROM users
     LEFT JOIN (
         SELECT user_id, MAX(created_at) AS son_giris
         FROM islem_loglari
         WHERE islem_turu = 'login' AND user_id IS NOT NULL
         GROUP BY user_id
     ) sg ON sg.user_id = users.id
     $whereSql
     ORDER BY id"
);
$stmt->execute($parametreler);
$kullanicilar = $stmt->fetchAll();

// --- Excel'e Aktar (filtrelenmiş listeyle birebir aynı) - FAZ 8 ---
if (isset($_GET['excel'])) {
    require_once __DIR__ . '/../includes/excel_export.php';
    $rolEtiketleri = ['yonetici' => 'Yönetici', 'personel' => 'Personel'];
    $excelSatirlari = array_map(function ($k) use ($rolEtiketleri) {
        return [
            $k['id'],
            $k['username'],
            $k['full_name'],
            $k['email'] ?? '',
            $rolEtiketleri[$k['role']] ?? $k['role'],
            $k['created_at'],
            $k['son_giris'] ?? 'Hiç giriş yapmadı',
            $k['is_active'] ? 'Aktif' : 'Pasif',
        ];
    }, $kullanicilar);
    excel_disa_aktar(
        'kullanicilar',
        ['ID', 'Kullanıcı Adı', 'Ad Soyad', 'E-posta', 'Rol', 'Kayıt Tarihi', 'Son Giriş', 'Durum'],
        $excelSatirlari,
        'Kullanıcılar'
    );
}

// --- Düzenlenecek kullanıcıyı yükle (varsa) ---
$editId = isset($_GET['edit_id']) ? (int)$_GET['edit_id'] : null;
$duzenlenenKullanici = null;
if ($editId) {
    $stmt = $pdo->prepare("SELECT id, username, full_name, email, role FROM users WHERE id = :id");
    $stmt->execute([':id' => $editId]);
    $duzenlenenKullanici = $stmt->fetch();
    if (!$duzenlenenKullanici) {
        $editId = null;
    }
}
?>
<!DOCTYPE html>
<html lang="tr">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <?= pwa_head_html() ?>
    <title>Kullanıcı Yönetimi - Enerji Tüketim Analiz Sistemi</title>
    <link rel="stylesheet" href="../assets/style.css">
    <style>
        .parola-kontrol {
            list-style: none;
            padding: 0;
            margin: 8px 0 0;
            display: flex;
            flex-wrap: wrap;
            gap: 10px 16px;
            font-size: 0.8rem;
            color: var(--text-muted);
        }
        .parola-kontrol li { display: flex; align-items: center; gap: 5px; }
        .parola-kontrol li::before {
            content: '○';
            font-size: 0.75rem;
            color: var(--text-faint);
        }
        .parola-kontrol li.ok { color: #0f9d68; font-weight: 600; }
        .parola-kontrol li.ok::before { content: '●'; color: var(--accent-ok); }
        .parola-satir { display: flex; gap: 8px; align-items: flex-start; }
        .parola-satir input { flex: 1; }
        .btn-kucuk {
            margin-top: 0;
            padding: 9px 14px;
            font-size: 0.78rem;
            white-space: nowrap;
            align-self: flex-start;
        }
        .btn-kucuk.ikincil {
            background: var(--bg-input);
            color: var(--brand-1);
            box-shadow: none;
            border: 1px solid var(--border-line);
        }
        .btn-kucuk.ikincil:hover { background: var(--bg-panel-raised); box-shadow: none; }
        .filtre-satir {
            display: flex;
            flex-wrap: wrap;
            gap: 12px;
            align-items: flex-end;
        }
    </style>
</head>
<body>
<div class="grid-overlay"></div>
<div class="app-shell">

<?= eys_sidebar('kullanici_yonetimi', $girisYapan) ?>

    <main class="main">
        <div class="page-eyebrow">Yönetim</div>
        <h1 class="page-title">Kullanıcı Yönetimi</h1>

        <?php if ($hata): ?>
            <div class="hata">✘ <?= htmlspecialchars($hata) ?></div>
        <?php endif; ?>
        <?php if ($basari): ?>
            <div class="basari">✔ <?= htmlspecialchars($basari) ?></div>
        <?php endif; ?>

        <?php if ($duzenlenenKullanici): ?>
        <div class="panel" style="border-color:#7fa8ff;">
            <h2>✎ Kullanıcı Düzenle — <?= htmlspecialchars($duzenlenenKullanici['full_name']) ?></h2>
            <?php $kendiHesabiMi = ((int)$duzenlenenKullanici['id'] === (int)$girisYapan['id']); ?>
            <form method="POST" action="kullanici_yonetimi.php">
                <?= csrf_field() ?>
                <input type="hidden" name="action" value="edit_user">
                <input type="hidden" name="id" value="<?= $duzenlenenKullanici['id'] ?>">

                <label for="edit_username">Kullanıcı Adı *</label>
                <input type="text" id="edit_username" name="username" maxlength="50" required
                       value="<?= htmlspecialchars($duzenlenenKullanici['username']) ?>">

                <label for="edit_password">Yeni Parola <span style="font-weight:400; color:var(--text-muted);">(değiştirmek istemiyorsanız boş bırakın)</span></label>
                <div class="parola-satir">
                    <input type="password" id="edit_password" name="password" minlength="8" autocomplete="new-password">
                    <button type="button" class="btn-kucuk ikincil" onclick="eysRastgeleParolaUret('edit_password')">🎲 Üret</button>
                    <button type="button" class="btn-kucuk ikincil" onclick="eysParolaGosterGizle('edit_password', this)">👁 Göster</button>
                </div>
                <ul class="parola-kontrol" id="edit_password_kontrol">
                    <li data-kural="uzunluk">En az 8 karakter</li>
                    <li data-kural="harf">En az bir harf</li>
                    <li data-kural="rakam">En az bir rakam</li>
                    <li data-kural="bosluk">Boşluk içermiyor</li>
                </ul>

                <label for="edit_full_name">Ad Soyad *</label>
                <input type="text" id="edit_full_name" name="full_name" maxlength="100" required
                       value="<?= htmlspecialchars($duzenlenenKullanici['full_name']) ?>">

                <label for="edit_email">E-posta <span style="font-weight:400; color:var(--text-muted);">(hatırlatma bildirimleri için, opsiyonel)</span></label>
                <input type="text" id="edit_email" name="email" maxlength="150" placeholder="ornek@eposta.com"
                       value="<?= htmlspecialchars($duzenlenenKullanici['email'] ?? '') ?>">

                <label for="edit_role">Rol</label>
                <?php if ($kendiHesabiMi): ?>
                    <input type="text" value="<?= $duzenlenenKullanici['role'] === 'yonetici' ? 'Yönetici' : 'Personel' ?> (kendi rolünüzü değiştiremezsiniz)" disabled>
                <?php else: ?>
                    <select id="edit_role" name="role">
                        <option value="personel" <?= $duzenlenenKullanici['role'] === 'personel' ? 'selected' : '' ?>>Personel</option>
                        <option value="yonetici" <?= $duzenlenenKullanici['role'] === 'yonetici' ? 'selected' : '' ?>>Yönetici</option>
                    </select>
                <?php endif; ?>

                <div style="display:flex; gap:12px; align-items:center;">
                    <button type="submit">Kaydet</button>
                    <a class="detay" href="kullanici_yonetimi.php<?= $filtreQueryEk !== '' ? '?' . ltrim($filtreQueryEk, '&') : '' ?>">İptal</a>
                </div>
            </form>
        </div>
        <?php else: ?>
        <div class="panel">
            <h2>Yeni Personel Davet Et</h2>
            <p style="color:var(--text-muted); margin-top:-6px; font-size:0.9rem;">
                Şifreyi siz belirlemiyorsunuz — kişiye e-posta ile bir aktivasyon bağlantısı
                gönderilir, kendi şifresini kendisi oluşturur. Bağlantı <?= DAVET_GECERLILIK_GUN ?> gün geçerlidir.
            </p>
            <form method="POST" action="kullanici_yonetimi.php">
                <?= csrf_field() ?>
                <input type="hidden" name="action" value="invite_user">

                <label for="full_name">Ad Soyad *</label>
                <input type="text" id="full_name" name="full_name" maxlength="100" required>

                <label for="email">Kurumsal E-posta *</label>
                <input type="text" id="email" name="email" maxlength="150" placeholder="ornek@eposta.com" required>

                <label for="username">Kullanıcı Adı *</label>
                <input type="text" id="username" name="username" maxlength="50" required>

                <label for="role">Rol</label>
                <select id="role" name="role">
                    <option value="personel">Personel</option>
                    <option value="yonetici">Yönetici</option>
                </select>

                <button type="submit">Davet Gönder</button>
            </form>
        </div>
        <?php endif; ?>

        <div class="panel">
            <h2>Kullanıcıları Ara / Filtrele</h2>
            <form method="GET" action="kullanici_yonetimi.php" class="filtre-satir">
                <div>
                    <label for="ara">Kullanıcı Adı / Ad Soyad</label>
                    <input type="text" id="ara" name="ara" value="<?= htmlspecialchars($aramaMetni) ?>" placeholder="örn. elif">
                </div>
                <div>
                    <label for="rol">Rol</label>
                    <select id="rol" name="rol">
                        <option value="">Tümü</option>
                        <option value="personel" <?= $filtreRol === 'personel' ? 'selected' : '' ?>>Personel</option>
                        <option value="yonetici" <?= $filtreRol === 'yonetici' ? 'selected' : '' ?>>Yönetici</option>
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
                <?php if ($aramaMetni !== '' || $filtreRol !== '' || $filtreDurum !== ''): ?>
                <div>
                    <a class="detay" href="kullanici_yonetimi.php">Filtreleri Temizle</a>
                </div>
                <?php endif; ?>
            </form>
        </div>

        <div class="panel">
            <h2>Mevcut Kullanıcılar (<?= count($kullanicilar) ?>)</h2>
            <p style="margin-top:-6px;">
                <a href="kullanici_yonetimi.php?excel=1<?= $filtreQueryEk ?>" class="detay">⬇ Excel'e Aktar</a>
            </p>
            <?php if (empty($kullanicilar)): ?>
                <p style="color:var(--text-muted);">Filtrelerinize uyan kullanıcı bulunamadı.</p>
            <?php else: ?>
            <table>
                <tr>
                    <th>ID</th><th>Kullanıcı Adı</th><th>Ad Soyad</th><th>E-posta</th><th>Rol</th>
                    <th>Kayıt Tarihi</th><th>Son Giriş</th><th>Durum</th><th>İşlem</th>
                </tr>
                <?php foreach ($kullanicilar as $k):
                    $davetBekliyorMu = !$k['is_active'] && !empty($k['invitation_token']);
                    $davetSuresiDolduMu = $davetBekliyorMu && $k['invitation_expires_at'] !== null && $k['invitation_expires_at'] < date('Y-m-d H:i:s');
                ?>
                <tr>
                    <td class="mono">#<?= $k['id'] ?></td>
                    <td><?= htmlspecialchars($k['username']) ?></td>
                    <td><?= htmlspecialchars($k['full_name']) ?></td>
                    <td><?= $k['email'] ? htmlspecialchars($k['email']) : '<span style="color:var(--text-muted);">-</span>' ?></td>
                    <td><?= $k['role'] === 'yonetici' ? 'Yönetici' : 'Personel' ?></td>
                    <td class="mono" style="font-size:0.82rem;"><?= htmlspecialchars($k['created_at']) ?></td>
                    <td class="mono" style="font-size:0.82rem;">
                        <?= $k['son_giris'] ? htmlspecialchars($k['son_giris']) : '<span style="color:var(--text-muted); font-family:var(--font-body);">Hiç giriş yapmadı</span>' ?>
                    </td>
                    <td>
                        <?php if ($davetSuresiDolduMu): ?>
                            <span class="pasif"><span class="led led--danger"></span> Davet Süresi Doldu</span>
                        <?php elseif ($davetBekliyorMu): ?>
                            <span class="durum-etiket durum-etiket--norm"><span class="led" style="background:#ffb347;"></span> Davet Gönderildi</span>
                        <?php else: ?>
                            <span class="<?= $k['is_active'] ? 'aktif' : 'pasif' ?>">
                                <span class="led <?= $k['is_active'] ? 'led--ok' : 'led--danger' ?>"></span>
                                <?= $k['is_active'] ? 'Aktif' : 'Pasif' ?>
                            </span>
                        <?php endif; ?>
                    </td>
                    <td style="display:flex; gap:10px; flex-wrap:wrap;">
                        <?php if ($davetBekliyorMu): ?>
                            <form method="POST" action="kullanici_yonetimi.php" style="display:inline;">
                                <?= csrf_field() ?>
                                <input type="hidden" name="action" value="resend_invite">
                                <input type="hidden" name="user_id" value="<?= $k['id'] ?>">
                                <button type="submit" style="background:none; border:none; padding:0; margin:0; color:var(--brand-1, #0d2e7a); text-decoration:underline; cursor:pointer; font-size:0.85rem; font-family:inherit;">Daveti Yeniden Gönder</button>
                            </form>
                            <form method="POST" action="kullanici_yonetimi.php" style="display:inline;"
                                  onsubmit="return confirm('Bu daveti iptal etmek istediğinize emin misiniz?');">
                                <?= csrf_field() ?>
                                <input type="hidden" name="action" value="cancel_invite">
                                <input type="hidden" name="user_id" value="<?= $k['id'] ?>">
                                <button type="submit" style="background:none; border:none; padding:0; margin:0; color:#e5484d; text-decoration:underline; cursor:pointer; font-size:0.85rem; font-family:inherit;">Daveti İptal Et</button>
                            </form>
                        <?php else: ?>
                            <a class="detay" href="kullanici_yonetimi.php?edit_id=<?= $k['id'] ?><?= $filtreQueryEk ?>">Düzenle</a>
                            <?php if ((int)$k['id'] === (int)$girisYapan['id']): ?>
                                <span style="color:var(--text-muted); font-size:0.85rem;">(sizin hesabınız)</span>
                            <?php else: ?>
                                <form method="POST" action="kullanici_yonetimi.php<?= $filtreQuery !== '' ? '?' . htmlspecialchars($filtreQuery) : '' ?>" style="display:inline;">
                                    <?= csrf_field() ?>
                                    <input type="hidden" name="action" value="toggle_user">
                                    <input type="hidden" name="toggle_id" value="<?= $k['id'] ?>">
                                    <button type="submit" style="background:none; border:none; padding:0; margin:0; box-shadow:none; min-height:0; width:auto; color:var(--brand-1); text-decoration:none; font-weight:700; cursor:pointer; font-size:0.85rem; font-family:inherit;"><?= $k['is_active'] ? 'Pasife al' : 'Aktife al' ?></button>
                                </form>
                            <?php endif; ?>
                        <?php endif; ?>
                    </td>
                </tr>
                <?php endforeach; ?>
            </table>
            <?php endif; ?>
        </div>
    </main>
</div>

<script>
    function eysParolaKontrolBagla(girdiId, listeId) {
        const girdi = document.getElementById(girdiId);
        const liste = document.getElementById(listeId);
        if (!girdi || !liste) return;

        girdi.addEventListener('input', () => {
            const deger = girdi.value;
            const kurallar = {
                uzunluk: deger.length >= 8,
                harf:    /[A-Za-z]/.test(deger),
                rakam:   /\d/.test(deger),
                bosluk:  deger.length > 0 && !/\s/.test(deger),
            };
            liste.querySelectorAll('li').forEach((li) => {
                const kural = li.getAttribute('data-kural');
                li.classList.toggle('ok', !!kurallar[kural]);
            });
        });
    }
    eysParolaKontrolBagla('password', 'password_kontrol');
    eysParolaKontrolBagla('edit_password', 'edit_password_kontrol');

    function eysRastgeleParolaUret(girdiId) {
        const harfler = 'ABCDEFGHJKLMNPQRSTUVWXYZabcdefghijkmnpqrstuvwxyz';
        const rakamlar = '23456789';
        const tumKarakterler = harfler + rakamlar;
        const uzunluk = 12;

        let parola = '';
        parola += harfler[Math.floor(Math.random() * harfler.length)];
        parola += rakamlar[Math.floor(Math.random() * rakamlar.length)];
        for (let i = parola.length; i < uzunluk; i++) {
            parola += tumKarakterler[Math.floor(Math.random() * tumKarakterler.length)];
        }
        parola = parola.split('').sort(() => Math.random() - 0.5).join('');

        const girdi = document.getElementById(girdiId);
        if (!girdi) return;
        girdi.value = parola;
        girdi.type = 'text';
        girdi.dispatchEvent(new Event('input'));
        girdi.focus();
        girdi.select();
    }

    function eysParolaGosterGizle(girdiId, buton) {
        const girdi = document.getElementById(girdiId);
        if (!girdi) return;
        if (girdi.type === 'password') {
            girdi.type = 'text';
            buton.textContent = '🙈 Gizle';
        } else {
            girdi.type = 'password';
            buton.textContent = '👁 Göster';
        }
    }
</script>

</body>
</html>