<?php
/**
 * parola.php
 * Parola politikası ve kullanıcı adı/parola benzersizlik kontrolleri.
 * kullanici_yonetimi.php ve kayit.php tarafından ortak kullanılır - FAZ 8.
 */

/**
 * Parola politikası:
 * - en az 8, en fazla 64 karakter
 * - en az bir harf içermeli
 * - en az bir rakam içermeli
 * - boşluk karakteri (space/tab/newline) içeremez
 *
 * Not: Minimum uzunluk ihtiyaca göre 8'den değiştirilebilir (aşağıdaki {8,64}
 * kısmı), ancak 8'in altına inmek önerilmez.
 */
function parola_gecerli_mi(string $parola): bool {
    return (bool)preg_match('/^(?=.*[A-Za-z])(?=.*\d)(?!.*\s)\S{8,64}$/u', $parola);
}

/**
 * Parolanın veritabanındaki BAŞKA bir kullanıcının parolasıyla aynı olup
 * olmadığını kontrol eder.
 *
 * password_hash() her çağrıda farklı bir rastgele tuz (salt) ürettiğinden,
 * aynı düz metin şifre bile her seferinde FARKLI bir hash üretir. Bu yüzden
 * password_hash sütununa veritabanı seviyesinde UNIQUE kısıtı KONULAMAZ;
 * benzersizlik burada, mevcut her hash'e karşı password_verify() çalıştırarak
 * uygulama katmanında kontrol edilir.
 *
 * Kullanıcı sayısı çok büyürse (binlerce kullanıcı) bu kontrol yavaşlar;
 * bu projenin ölçeği için sorun teşkil etmez.
 *
 * @param int|null $haricTutulacakId kullanıcı kendi şifresini değiştirirken
 *        kendi kaydını dışlamak için (ör. ileride eklenecek "şifremi değiştir").
 */
function sifre_baskasi_tarafindan_kullaniliyor_mu(PDO $pdo, string $parola, ?int $haricTutulacakId = null): bool {
    $sql = "SELECT password_hash FROM users";
    if ($haricTutulacakId !== null) {
        $sql .= " WHERE id != :id";
    }
    $stmt = $pdo->prepare($sql);
    $stmt->execute($haricTutulacakId !== null ? [':id' => $haricTutulacakId] : []);

    foreach ($stmt->fetchAll(PDO::FETCH_COLUMN) as $hash) {
        if ($hash !== null && $hash !== '' && password_verify($parola, $hash)) {
            return true;
        }
    }
    return false;
}

/**
 * Kullanıcı adının veritabanında zaten var olup olmadığını (case-insensitive
 * olacak şekilde, MySQL'in varsayılan collation'ı zaten genelde case-insensitive'dir)
 * kontrol eder. Esas benzersizlik garantisi veritabanındaki UNIQUE kısıtından
 * gelir (bkz. migration_benzersizlik.sql); bu fonksiyon kullanıcıya INSERT
 * denemeden ÖNCE anlamlı bir hata mesajı gösterebilmek içindir.
 */
function kullanici_adi_alinmis_mi(PDO $pdo, string $username, ?int $haricTutulacakId = null): bool {
    $sql = "SELECT COUNT(*) FROM users WHERE username = :username";
    if ($haricTutulacakId !== null) {
        $sql .= " AND id != :id";
    }
    $stmt = $pdo->prepare($sql);
    $params = [':username' => $username];
    if ($haricTutulacakId !== null) {
        $params[':id'] = $haricTutulacakId;
    }
    $stmt->execute($params);
    return (int)$stmt->fetchColumn() > 0;
}