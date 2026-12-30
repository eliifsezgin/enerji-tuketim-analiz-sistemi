<?php
/**
 * csrf.php
 * CSRF (Cross-Site Request Forgery) koruması - FAZ 6
 * Her POST formunda kullanılır: form açılırken csrf_field() ile gizli alan basılır,
 * POST işlenirken csrf_verify() ile doğrulanır.
 */

if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

/**
 * Mevcut oturum için CSRF token üretir (yoksa oluşturur) ve döner.
 */
function csrf_token(): string {
    if (empty($_SESSION['csrf_token'])) {
        $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
    }
    return $_SESSION['csrf_token'];
}

/**
 * Formun içine basılacak gizli CSRF input alanı.
 * Kullanımı: <form ...> <?= csrf_field() ?> ... </form>
 */
function csrf_field(): string {
    return '<input type="hidden" name="csrf_token" value="' . htmlspecialchars(csrf_token()) . '">';
}

/**
 * POST isteğindeki csrf_token alanını session'daki değerle karşılaştırır.
 * Eşleşmezse veya eksikse isteği 403 ile durdurur.
 */
function csrf_verify(): void {
    $gelen    = $_POST['csrf_token'] ?? '';
    $beklenen = $_SESSION['csrf_token'] ?? '';

    if ($gelen === '' || $beklenen === '' || !hash_equals($beklenen, $gelen)) {
        http_response_code(403);
        echo '<!DOCTYPE html><html lang="tr"><head><meta charset="UTF-8"><title>Geçersiz İstek</title></head><body style="font-family:Arial;padding:40px;">';
        echo '<h2>⛔ Geçersiz veya Süresi Dolmuş İstek</h2>';
        echo '<p>Form oturumu geçersiz görünüyor. Lütfen sayfayı yenileyip tekrar deneyin.</p>';
        echo '<p><a href="javascript:history.back()">Geri dön</a></p>';
        echo '</body></html>';
        exit;
    }
}