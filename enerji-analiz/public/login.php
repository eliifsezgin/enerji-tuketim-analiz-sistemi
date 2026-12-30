<?php
/**
 * login.php
 * Kullanıcı giriş sayfası - FAZ 2 / FAZ 5 (loglama) / FAZ 6 (CSRF + hız sınırlama)
 * FAZ 6 (devam): hız sınırlama artık sadece IP değil, kullanıcı adı bazlı da
 * çalışıyor. Önceden aynı IP'den bağlanan herkes (örn. aynı ofis/ev ağı) tek
 * bir kişinin yanlış şifre girmesi yüzünden kilitleniyordu. Artık:
 *   - Bir kullanıcı adı için 5 başarısız deneme -> sadece o kullanıcı kilitlenir.
 *   - Aynı IP'den (farklı kullanıcı adlarıyla) toplam 20 başarısız deneme ->
 *     o IP kilitlenir (klasik brute-force / kullanıcı adı taraması belirtisi).
 */

require_once __DIR__ . '/../includes/config.php';
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/csrf.php';

// Zaten giriş yapmışsa uygun sayfaya yönlendir
if (current_user()) {
    $rol = current_user()['role'];
    header('Location: ' . ($rol === 'yonetici' ? 'dashboard.php' : 'terfi_okumalari.php'));
    exit;
}

$hata = '';
$ip = $_SERVER['REMOTE_ADDR'] ?? 'bilinmiyor';

// Giriş ekranındaki illüstrasyon altyazısı için gerçek aktif istasyon sayısı
$aktifIstasyonSayisi = (int)$pdo->query("SELECT COUNT(*) FROM stations WHERE is_active = 1")->fetchColumn();

/**
 * Belirli bir kullanıcı adı için, IP'den bağımsız olarak son GIRIS_KILIT_DAKIKA
 * içinde kaç başarısız giriş denemesi yapılmış. Kullanıcı adı boşsa 0 döner
 * (henüz kimin denendiği belli değil, form ilk açılışta kilitli gösterilmemeli).
 */
function basarisiz_deneme_sayisi_kullanici(PDO $pdo, string $kullaniciAdi): int {
    if ($kullaniciAdi === '') {
        return 0;
    }
    $stmt = $pdo->prepare(
        "SELECT COUNT(*) FROM giris_denemeleri
         WHERE denenen_kullanici = :kullanici AND basarili = 0
           AND created_at >= DATE_SUB(NOW(), INTERVAL " . GIRIS_KILIT_DAKIKA . " MINUTE)"
    );
    $stmt->execute([':kullanici' => $kullaniciAdi]);
    return (int)$stmt->fetchColumn();
}

/**
 * Bu IP'den (kullanıcı adından bağımsız, toplam) son GIRIS_KILIT_DAKIKA
 * içinde kaç başarısız giriş denemesi yapılmış - farklı kullanıcı adları
 * denenerek yapılan taramalara (brute-force) karşı geniş çaplı koruma.
 */
function basarisiz_deneme_sayisi_ip(PDO $pdo, string $ip): int {
    $stmt = $pdo->prepare(
        "SELECT COUNT(*) FROM giris_denemeleri
         WHERE ip_adresi = :ip AND basarili = 0
           AND created_at >= DATE_SUB(NOW(), INTERVAL " . GIRIS_KILIT_DAKIKA . " MINUTE)"
    );
    $stmt->execute([':ip' => $ip]);
    return (int)$stmt->fetchColumn();
}

/**
 * Bir giriş denemesini (başarılı/başarısız) kaydeder.
 */
function giris_denemesi_kaydet(PDO $pdo, string $ip, string $kullaniciAdi, bool $basarili): void {
    try {
        $stmt = $pdo->prepare(
            "INSERT INTO giris_denemeleri (ip_adresi, denenen_kullanici, basarili)
             VALUES (:ip, :kullanici, :basarili)"
        );
        $stmt->execute([
            ':ip'        => $ip,
            ':kullanici' => $kullaniciAdi !== '' ? $kullaniciAdi : null,
            ':basarili'  => $basarili ? 1 : 0,
        ]);
    } catch (PDOException $e) {
        // Deneme kaydı başarısız olsa bile giriş akışı bozulmamalı.
    }
}

// Form ilk açıldığında (henüz kullanıcı adı bilinmiyor) sadece IP genelindeki
// aşırı yüksek eşiğe bakılır - bu, tek bir kullanıcının hatası yüzünden formun
// başkalarına kilitli görünmesini önler.
$kilitliMi = basarisiz_deneme_sayisi_ip($pdo, $ip) >= GIRIS_MAX_DENEME_IP;

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_verify();

    $username = trim($_POST['username'] ?? '');
    $password = $_POST['password'] ?? '';

    // Kullanıcı adı bilindiğinde hem kendi kilidi hem IP geneli kontrol edilir.
    $kullaniciKilitliMi = basarisiz_deneme_sayisi_kullanici($pdo, $username) >= GIRIS_MAX_DENEME;
    $ipKilitliMi = basarisiz_deneme_sayisi_ip($pdo, $ip) >= GIRIS_MAX_DENEME_IP;
    $kilitliMi = $kullaniciKilitliMi || $ipKilitliMi;

    if ($kilitliMi) {
        $hata = $kullaniciKilitliMi
            ? 'Bu kullanıcı için çok fazla başarısız giriş denemesi yapıldı. Lütfen ' . GIRIS_KILIT_DAKIKA . ' dakika sonra tekrar deneyin.'
            : 'Bu adresten çok fazla başarısız giriş denemesi yapıldı. Lütfen ' . GIRIS_KILIT_DAKIKA . ' dakika sonra tekrar deneyin.';
    } elseif ($username === '' || $password === '') {
        $hata = 'Kullanıcı adı ve şifre gerekli.';
    } else {
        $stmt = $pdo->prepare("SELECT * FROM users WHERE username = :username AND is_active = 1");
        $stmt->execute([':username' => $username]);
        $kullanici = $stmt->fetch();

        if ($kullanici && password_verify($password, $kullanici['password_hash'])) {
            giris_denemesi_kaydet($pdo, $ip, $username, true);

            $_SESSION['user'] = [
                'id'        => $kullanici['id'],
                'username'  => $kullanici['username'],
                'full_name' => $kullanici['full_name'],
                'role'      => $kullanici['role'],
            ];
            session_regenerate_id(true);

            kaydet_log('login', 'Giriş başarılı.');
            header('Location: ' . ($kullanici['role'] === 'yonetici' ? 'dashboard.php' : 'terfi_okumalari.php'));
            exit;
        } else {
            giris_denemesi_kaydet($pdo, $ip, $username, false);
            kaydet_log('login_failed', 'Başarısız giriş denemesi: "' . $username . '"', $username);

            $kullaniciKilitliMi = basarisiz_deneme_sayisi_kullanici($pdo, $username) >= GIRIS_MAX_DENEME;
            $ipKilitliMi = basarisiz_deneme_sayisi_ip($pdo, $ip) >= GIRIS_MAX_DENEME_IP;
            $kilitliMi = $kullaniciKilitliMi || $ipKilitliMi;

            $hata = $kilitliMi
                ? ($kullaniciKilitliMi
                    ? 'Bu kullanıcı için çok fazla başarısız giriş denemesi yapıldı. Lütfen ' . GIRIS_KILIT_DAKIKA . ' dakika sonra tekrar deneyin.'
                    : 'Bu adresten çok fazla başarısız giriş denemesi yapıldı. Lütfen ' . GIRIS_KILIT_DAKIKA . ' dakika sonra tekrar deneyin.')
                : 'Kullanıcı adı veya şifre hatalı.';
        }
    }
}
?>
<!DOCTYPE html>
<html lang="tr">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Giriş Yap - Enerji Tüketim Analiz Sistemi</title>
    <link rel="stylesheet" href="../assets/style.css">
</head>
<body>
<div class="grid-overlay"></div>
<div class="login-wrap">

    <div class="login-illustration">
            <svg viewBox="0 0 420 460" xmlns="http://www.w3.org/2000/svg">
              <g stroke="#ffffff" stroke-width="2" opacity="0.5" fill="none">
                <path d="M14,34 V14 H34" />
                <path d="M406,14 H386 M406,14 V34" />
                <path d="M14,426 V446 H34" />
                <path d="M406,446 H386 M406,446 V426" />
              </g>
              <text x="210" y="30" text-anchor="middle" font-family="JetBrains Mono, monospace" font-size="11"
                    letter-spacing="2" fill="#ffffff" opacity="0.75">TERFİ MERKEZİ ŞEMASI</text>
              <g transform="translate(352,54)">
                <circle r="4" fill="#7CF29C" class="canli-nokta"/>
                <text x="10" y="4" font-family="JetBrains Mono, monospace" font-size="9"
                      letter-spacing="1.5" fill="#7CF29C" opacity="0.85">CANLI</text>
              </g>
              <g class="sema-nabiz" style="animation-delay:0.6s;">
                <text x="410" y="72" text-anchor="end" font-family="JetBrains Mono, monospace" font-size="9"
                      fill="#ffffff" opacity="0.55">3.8 kW · 0.6 m³/dk</text>
              </g>
              <rect x="40" y="66" width="62" height="50" rx="8" fill="#ffffff" opacity="0.08"
                    stroke="#00d4ff" stroke-width="2.5"/>
              <g class="sema-nabiz" stroke="#00d4ff" stroke-width="2" fill="none">
                <path d="M71 78 c 6 7, 6 13, 0 18 c -6 -5, -6 -11, 0 -18 Z" fill="#00d4ff" opacity="0.85" stroke="none"/>
              </g>
              <text x="71" y="132" text-anchor="middle" font-family="JetBrains Mono, monospace" font-size="10"
                    fill="#ffffff" opacity="0.6">SU SAYACI</text>
              <path d="M105 270 C 90 200, 90 200, 71 116" stroke="#ffffff" stroke-width="5"
                    fill="none" stroke-linecap="round" opacity="0.9"/>
              <path class="sema-akis" d="M105 270 C 90 200, 90 200, 71 116" stroke="#00d4ff"
                    stroke-width="2.5" fill="none" stroke-linecap="round"/>
              <circle r="3.4" fill="#ffffff" class="sema-akis-noktasi"
                      style="offset-path: path('M105 270 C 90 200, 90 200, 71 116'); animation-duration: 1.9s; animation-delay: 0.4s;"/>
              <rect x="46" y="270" width="118" height="140" rx="16" fill="#ffffff" opacity="0.06"
                    stroke="#ffffff" stroke-width="2"/>
              <g stroke="#00d4ff" stroke-width="2" fill="none" opacity="0.8">
                <path d="M58 350 q15 -8 30 0 t30 0 t30 0" />
                <path d="M58 372 q15 -8 30 0 t30 0 t30 0" />
              </g>
              <g stroke="#ffffff" stroke-width="1.2" fill="none" opacity="0.5">
                <ellipse cx="105" cy="358" rx="11" ry="3" class="sema-dalga"/>
                <ellipse cx="78" cy="367" rx="8" ry="2.4" class="sema-dalga" style="animation-delay:0.9s;"/>
                <ellipse cx="132" cy="352" rx="8" ry="2.4" class="sema-dalga" style="animation-delay:1.7s;"/>
              </g>
              <text x="105" y="400" text-anchor="middle" font-family="JetBrains Mono, monospace" font-size="10"
                    fill="#ffffff" opacity="0.6">ISLAK KUYU</text>
              <path d="M138 275 C 175 240, 175 240, 214 214" stroke="#ffffff" stroke-width="5"
                    fill="none" stroke-linecap="round" opacity="0.9"/>
              <path class="sema-akis" d="M138 275 C 175 240, 175 240, 214 214" stroke="#00d4ff"
                    stroke-width="2.5" fill="none" stroke-linecap="round"/>
              <circle r="3.4" fill="#ffffff" class="sema-akis-noktasi"
                      style="offset-path: path('M138 275 C 175 240, 175 240, 214 214');"/>
              <circle r="3.4" fill="#ffffff" class="sema-akis-noktasi"
                      style="offset-path: path('M138 275 C 175 240, 175 240, 214 214'); animation-delay: 0.85s;"/>
              <circle cx="238" cy="196" r="36" fill="#0d2e7a" stroke="#ffffff" stroke-width="2.5"/>
              <g class="sema-nabiz" stroke="#ffffff" stroke-width="2.5" fill="none">
                <path d="M238 196 L238 172" />
                <path d="M238 196 L258 208" />
                <path d="M238 196 L218 208" />
              </g>
              <circle cx="238" cy="196" r="4" fill="#ffd166"/>
              <text x="238" y="246" text-anchor="middle" font-family="JetBrains Mono, monospace" font-size="10"
                    fill="#ffffff" opacity="0.6">POMPA</text>
              <path d="M238 160 L238 118" stroke="#ffffff" stroke-width="5" stroke-linecap="round" opacity="0.9"/>
              <path class="sema-akis" d="M238 160 L238 118" stroke="#00d4ff" stroke-width="2.5" stroke-linecap="round"/>
              <circle r="3.4" fill="#ffd166" class="sema-akis-noktasi"
                      style="offset-path: path('M238 160 L238 118'); animation-duration: 1.1s;"/>
              <rect x="207" y="66" width="62" height="50" rx="8" fill="#ffffff" opacity="0.08"
                    stroke="#ffb347" stroke-width="2.5"/>
              <path class="sema-nabiz" d="M244 76 L232 94 L241 94 L235 108 L250 88 L241 88 Z" fill="#ffb347"/>
              <text x="238" y="132" text-anchor="middle" font-family="JetBrains Mono, monospace" font-size="10"
                    fill="#ffffff" opacity="0.6">ELEKTRİK SAYACI</text>
              <path d="M269 90 C 296 90, 296 108, 296 136" stroke="#ffb347" stroke-width="2"
                    fill="none" stroke-linecap="round" opacity="0.5" stroke-dasharray="1 6"/>
              <rect x="278" y="136" width="52" height="32" rx="6" fill="#0d2e7a" opacity="0.92"
                    stroke="#ffffff" stroke-width="1.5"/>
              <circle cx="290" cy="146" r="2.6" fill="#7CF29C" class="sema-led-yanip"/>
              <circle cx="301" cy="146" r="2.6" fill="#ffd166" class="sema-led-yanip" style="animation-delay:0.5s;"/>
              <circle cx="312" cy="146" r="2.6" fill="#ffffff" opacity="0.28"/>
              <text x="304" y="159" text-anchor="middle" font-family="JetBrains Mono, monospace" font-size="6.5"
                    letter-spacing="0.5" fill="#ffffff" opacity="0.65">PANO</text>
              <path d="M292 168 C 278 184, 262 195, 249 202" stroke="#ffffff" stroke-width="1.5"
                    fill="none" stroke-linecap="round" stroke-dasharray="2 5" opacity="0.4"/>
              <g transform="translate(320,240)">
                <circle r="52" fill="#ffffff" opacity="0.06" stroke="#ffffff" stroke-width="2"/>
                <g stroke="#ffffff" stroke-width="1.5">
                  <line class="gosterge-isareti" x1="0" y1="-49" x2="0" y2="-45" transform="rotate(0)"/>
                  <line class="gosterge-isareti" x1="0" y1="-49" x2="0" y2="-45" transform="rotate(30)"/>
                  <line class="gosterge-isareti" x1="0" y1="-49" x2="0" y2="-45" transform="rotate(60)"/>
                  <line class="gosterge-isareti" x1="0" y1="-49" x2="0" y2="-45" transform="rotate(90)"/>
                  <line class="gosterge-isareti" x1="0" y1="-49" x2="0" y2="-45" transform="rotate(120)"/>
                  <line class="gosterge-isareti" x1="0" y1="-49" x2="0" y2="-45" transform="rotate(150)"/>
                  <line class="gosterge-isareti" x1="0" y1="-49" x2="0" y2="-45" transform="rotate(180)"/>
                  <line class="gosterge-isareti" x1="0" y1="-49" x2="0" y2="-45" transform="rotate(210)"/>
                  <line class="gosterge-isareti" x1="0" y1="-49" x2="0" y2="-45" transform="rotate(240)"/>
                  <line class="gosterge-isareti" x1="0" y1="-49" x2="0" y2="-45" transform="rotate(270)"/>
                  <line class="gosterge-isareti" x1="0" y1="-49" x2="0" y2="-45" transform="rotate(300)"/>
                  <line class="gosterge-isareti" x1="0" y1="-49" x2="0" y2="-45" transform="rotate(330)"/>
                </g>
                <circle r="42" fill="none" stroke="#ffffff" stroke-width="7" opacity="0.18"/>
                <circle r="42" fill="none" stroke="#7CF29C" stroke-width="7" stroke-linecap="round"
                        stroke-dasharray="185 264" transform="rotate(-90)"/>
                <text y="-2" text-anchor="middle" font-family="JetBrains Mono, monospace" font-size="17"
                      font-weight="700" fill="#ffffff">0.44</text>
                <text y="16" text-anchor="middle" font-family="Inter, sans-serif" font-size="9"
                      letter-spacing="1" fill="#ffffff" opacity="0.7">KWH/M³</text>
              </g>
              <text x="320" y="312" text-anchor="middle" font-family="JetBrains Mono, monospace" font-size="10"
                    fill="#ffffff" opacity="0.6">VERİMLİLİK</text>
              <path d="M272 196 L282 196 L282 240 L272 240" fill="none" stroke="#ffffff"
                    stroke-width="1.5" stroke-dasharray="3 4" opacity="0.5"/>
              <path d="M318 288 C 340 316, 352 344, 352 400" stroke="#ffffff" stroke-width="5"
                    fill="none" stroke-linecap="round" opacity="0.85"/>
              <path class="sema-akis" d="M318 288 C 340 316, 352 344, 352 400" stroke="#00d4ff"
                    stroke-width="2.5" fill="none" stroke-linecap="round" style="animation-delay:0.6s;"/>
              <circle r="3.2" fill="#ffffff" class="sema-akis-noktasi"
                      style="offset-path: path('M318 288 C 340 316, 352 344, 352 400'); animation-duration: 2.3s;"/>
              <circle r="3.2" fill="#ffffff" class="sema-akis-noktasi"
                      style="offset-path: path('M318 288 C 340 316, 352 344, 352 400'); animation-duration: 2.3s; animation-delay: 1.15s;"/>
              <path d="M345 393 L352 402 L359 393" stroke="#ffffff" stroke-width="2.5"
                    stroke-linecap="round" stroke-linejoin="round" fill="none" opacity="0.85"/>
              <text x="352" y="416" text-anchor="middle" font-family="JetBrains Mono, monospace" font-size="8"
                    letter-spacing="0.5" fill="#ffffff" opacity="0.55">ŞEBEKEYE</text>
              <line x1="46" y1="432" x2="374" y2="432" stroke="#ffffff" stroke-width="1.5" opacity="0.45"/>
              <line x1="46" y1="426" x2="46" y2="438" stroke="#ffffff" stroke-width="1.5" opacity="0.45"/>
              <line x1="374" y1="426" x2="374" y2="438" stroke="#ffffff" stroke-width="1.5" opacity="0.45"/>
              <text x="210" y="424" text-anchor="middle" font-family="JetBrains Mono, monospace" font-size="10"
                    fill="#ffffff" opacity="0.55">TM-01 · MERKEZ</text>
            </svg>
        <div class="login-illustration__caption"><strong><?= $aktifIstasyonSayisi ?></strong> aktif istasyon izleniyor</div>
    </div>

    <div class="login-form-side">
        <div class="login-card">
            <div class="login-card__brand">
                <img src="../assets/img/buski-icon-teal.png" alt="BUSKI" class="login-card__logo">
                <div style="text-align:center; font-size:1.15rem; font-weight:700;">EYS</div>
            </div>
            <div class="login-card__sub">Enerji Tüketim Analiz Sistemi</div>

            <?php if ($hata): ?>
                <div class="hata">✘ <?= htmlspecialchars($hata) ?></div>
            <?php endif; ?>

            <form method="POST" action="login.php">
                <?= csrf_field() ?>

                <label for="username">Kullanıcı Adı</label>
                <input type="text" id="username" name="username" required autofocus>

<label for="password">Şifre</label>
<input type="password" id="password" name="password" required>

<button type="submit" style="width:100%;">Giriş Yap</button>
            </form>
        </div>
    </div>

</div>
</body>
</html>