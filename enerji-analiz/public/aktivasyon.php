<?php
/**
 * aktivasyon.php
 * Davet edilen kullanıcının aktivasyon linkine tıklayıp kendi şifresini
 * belirlediği herkese açık sayfa - FAZ 9 (davet sistemi).
 * Giriş yapılmış olmasını GEREKTİRMEZ (herkese açık, ama sadece geçerli
 * token ile işe yarar).
 * FAZ 10: marka bloğu login.php'deki görsel logoyla (buski-icon-teal.png)
 * tutarlı hale getirildi - önceden eski metin+emoji ("⚡ EYS") kullanılıyordu.
 */

require_once __DIR__ . '/../includes/config.php';
require_once __DIR__ . '/../includes/pwa.php';
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/csrf.php';
require_once __DIR__ . '/../includes/parola.php';

$hata = '';
$basari = false;

$token = trim($_GET['token'] ?? $_POST['token'] ?? '');

$kullanici = null;
if ($token !== '') {
    $stmt = $pdo->prepare(
        "SELECT id, username, full_name, invitation_expires_at
         FROM users
         WHERE invitation_token = :token AND is_active = 0"
    );
    $stmt->execute([':token' => $token]);
    $kullanici = $stmt->fetch();
}

$tokenGecerliMi = $kullanici && $kullanici['invitation_expires_at'] >= date('Y-m-d H:i:s');

if ($_SERVER['REQUEST_METHOD'] === 'POST' && $tokenGecerliMi) {
    csrf_verify();

    $password = $_POST['password'] ?? '';
    $passwordTekrar = $_POST['password_tekrar'] ?? '';

    if ($password === '' || $passwordTekrar === '') {
        $hata = 'Lütfen şifrenizi iki kez girin.';
    } elseif ($password !== $passwordTekrar) {
        $hata = 'Girdiğiniz şifreler eşleşmiyor.';
    } elseif (!parola_gecerli_mi($password)) {
        $hata = 'Şifre en az 8 karakter olmalı, en az bir harf ile bir rakam içermeli ve boşluk içermemelidir.';
    } elseif (sifre_baskasi_tarafindan_kullaniliyor_mu($pdo, $password, $kullanici['id'])) {
        $hata = 'Bu şifre kullanılamıyor. Lütfen farklı bir şifre deneyin.';
    } else {
        $hash = password_hash($password, PASSWORD_DEFAULT);
        $stmt = $pdo->prepare(
            "UPDATE users
             SET password_hash = :p, is_active = 1, invitation_token = NULL, invitation_expires_at = NULL
             WHERE id = :id"
        );
        $stmt->execute([':p' => $hash, ':id' => $kullanici['id']]);
        kaydet_log('user_activate', sprintf('Kullanıcı #%d hesabını aktive etti.', $kullanici['id']), $kullanici['username']);
        $basari = true;
    }
}
?>
<!DOCTYPE html>
<html lang="tr">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <?= pwa_head_html() ?>
    <title>Hesap Aktivasyonu - Enerji Tüketim Analiz Sistemi</title>
    <link rel="stylesheet" href="../assets/style.css">
</head>
<body>
<div class="grid-overlay"></div>
<div class="login-wrap">
    <div class="login-form-side" style="margin:0 auto;">
        <div class="login-card">
            <div class="login-card__brand">
                <img src="../assets/img/buski-icon-teal.png" alt="BUSKI" class="login-card__logo">
                <div style="text-align:center; font-size:1.15rem; font-weight:700;">EYS</div>
            </div>
            <div class="login-card__sub">
                <?= $basari ? 'Hesabınız Etkinleştirildi' : 'Hesap Aktivasyonu' ?>
            </div>

            <?php if (!$kullanici): ?>
                <div class="hata">✘ Bu aktivasyon bağlantısı geçersiz. Yöneticinizden yeni bir davet göndermesini isteyin.</div>
                <p style="text-align:center; margin-top:16px;"><a href="login.php">Giriş sayfasına dön</a></p>

            <?php elseif (!$tokenGecerliMi): ?>
                <div class="hata">✘ Bu aktivasyon bağlantısının süresi dolmuş. Yöneticinizden daveti yeniden göndermesini isteyin.</div>
                <p style="text-align:center; margin-top:16px;"><a href="login.php">Giriş sayfasına dön</a></p>

            <?php elseif ($basari): ?>
                <div class="basari">✔ Hesabınız etkinleştirildi. Artık kullanıcı adınız ve belirlediğiniz şifreyle giriş yapabilirsiniz.</div>
                <p style="text-align:center; margin-top:16px;"><a href="login.php">Giriş Yap →</a></p>

            <?php else: ?>
                <p style="color:var(--text-muted); margin-top:0;">
                    Merhaba <strong><?= htmlspecialchars($kullanici['full_name']) ?></strong>, hesabınızı etkinleştirmek için bir şifre belirleyin.
                    Kullanıcı adınız: <strong><?= htmlspecialchars($kullanici['username']) ?></strong>
                </p>

                <?php if ($hata): ?>
                    <div class="hata">✘ <?= htmlspecialchars($hata) ?></div>
                <?php endif; ?>

                <form method="POST" action="aktivasyon.php">
                    <?= csrf_field() ?>
                    <input type="hidden" name="token" value="<?= htmlspecialchars($token) ?>">

                    <label for="password">Şifre</label>
                    <input type="password" id="password" name="password" minlength="8" required autocomplete="new-password">

                    <label for="password_tekrar">Şifre (Tekrar)</label>
                    <input type="password" id="password_tekrar" name="password_tekrar" minlength="8" required autocomplete="new-password">
                    <p style="font-size:0.8rem; color:var(--text-muted); margin-top:6px;">
                        En az 8 karakter olmalı, en az bir harf ve bir rakam içermeli, boşluk içermemelidir.
                    </p>

                    <button type="submit" style="width:100%;">Hesabımı Etkinleştir</button>
                </form>
            <?php endif; ?>
        </div>
    </div>
</div>
</body>
</html>