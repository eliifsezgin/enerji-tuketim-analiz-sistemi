<?php
/**
 * api/okumalar.php
 * GET  /api/okumalar.php?istasyon_id=&baslangic=&bitis=&sayfa=
 *      -> sayaç okumalarını listeler (varsayılan aralık: son 30 gün)
 * POST /api/okumalar.php  (JSON gövde: meter_code, reading_date, value, notes)
 *      -> yeni bir sayaç okuması ekler — YAZMA İZİNLİ anahtar gerektirir.
 *      Ekleme, anomali tespitini de mevcut sistemle aynı mantıkla
 *      (includes/hesaplama.php > anomali_tespit_et) çalıştırır ve
 *      anomali işaretlenirse aynı e-posta bildirimini tetikler.
 *
 * Başlık: X-API-Key: <anahtarınız>
 */

require_once __DIR__ . '/../../includes/config.php';
require_once __DIR__ . '/../../includes/hesaplama.php';
require_once __DIR__ . '/../../includes/bildirim.php';
require_once __DIR__ . '/../../includes/api_yardimci.php';
api_baslat();

$anahtarKaydi = api_anahtari_dogrula($pdo);
$yontem = $_SERVER['REQUEST_METHOD'];

// ============================================================
// GET — okuma listesi
// ============================================================
if ($yontem === 'GET') {
    $istasyonId = isset($_GET['istasyon_id']) ? (int)$_GET['istasyon_id'] : null;
    $baslangic  = $_GET['baslangic'] ?? date('Y-m-d', strtotime('-30 days'));
    $bitis      = $_GET['bitis'] ?? date('Y-m-d');
    $sayfa      = max(1, (int)($_GET['sayfa'] ?? 1));
    $sayfaBasi  = 100;
    $offset     = ($sayfa - 1) * $sayfaBasi;

    if (!gecerli_tarih_mi($baslangic) || !gecerli_tarih_mi($bitis)) {
        api_hata_gonder('baslangic ve bitis "YYYY-MM-DD" formatında olmalı.', 422);
    }

    $kosullar = ['r.reading_date BETWEEN :baslangic AND :bitis'];
    $params = [':baslangic' => $baslangic, ':bitis' => $bitis];
    if ($istasyonId) {
        $kosullar[] = 's.id = :istasyon_id';
        $params[':istasyon_id'] = $istasyonId;
    }
    $whereSql = 'WHERE ' . implode(' AND ', $kosullar);

    $stmtSayim = $pdo->prepare(
        "SELECT COUNT(*) FROM readings r
         JOIN meters m ON m.id = r.meter_id
         JOIN stations s ON s.id = m.station_id
         $whereSql"
    );
    $stmtSayim->execute($params);
    $toplam = (int)$stmtSayim->fetchColumn();

    $stmt = $pdo->prepare(
        "SELECT r.id, s.id AS istasyon_id, s.name AS istasyon, m.meter_code, m.meter_type, m.unit,
                r.reading_date, r.value, r.is_anomaly, r.notes
         FROM readings r
         JOIN meters m ON m.id = r.meter_id
         JOIN stations s ON s.id = m.station_id
         $whereSql
         ORDER BY r.reading_date DESC, r.id DESC
         LIMIT :limit OFFSET :offset"
    );
    foreach ($params as $k => $v) {
        $stmt->bindValue($k, $v);
    }
    $stmt->bindValue(':limit', $sayfaBasi, PDO::PARAM_INT);
    $stmt->bindValue(':offset', $offset, PDO::PARAM_INT);
    $stmt->execute();
    $okumalar = $stmt->fetchAll();

    api_json_gonder([
        'veri'      => $okumalar,
        'toplam'    => $toplam,
        'sayfa'     => $sayfa,
        'sayfa_basi'=> $sayfaBasi,
    ]);
}

// ============================================================
// POST — yeni okuma ekleme
// ============================================================
if ($yontem === 'POST') {
    api_yazma_izni_gerekli($anahtarKaydi);

    $girdi = json_decode(file_get_contents('php://input'), true);
    if (!is_array($girdi)) {
        api_hata_gonder('Geçersiz veya eksik JSON gövdesi. Content-Type: application/json ile gönderin.', 400);
    }

    $meterKod = strtoupper(trim($girdi['meter_code'] ?? ''));
    $tarih    = trim($girdi['reading_date'] ?? '');
    $deger    = $girdi['value'] ?? null;
    $not      = trim($girdi['notes'] ?? '');

    if ($meterKod === '' || $tarih === '' || $deger === null) {
        api_hata_gonder('meter_code, reading_date ve value alanları zorunludur.', 422);
    }
    if (!gecerli_tarih_mi($tarih)) {
        api_hata_gonder('reading_date "YYYY-MM-DD" formatında olmalı.', 422);
    }
    if ($tarih > date('Y-m-d')) {
        api_hata_gonder('reading_date gelecekte olamaz.', 422);
    }
    if (!is_numeric($deger) || (float)$deger < 0) {
        api_hata_gonder('value negatif olmayan bir sayı olmalı.', 422);
    }
    if ((float)$deger > 1000000) {
        api_hata_gonder('value gerçekçi görünmüyor (1.000.000 üzerinde).', 422);
    }
    if (mb_strlen($not) > 255) {
        api_hata_gonder('notes çok uzun (en fazla 255 karakter).', 422);
    }

    $stmtMeter = $pdo->prepare(
        "SELECT id, station_id, meter_type, unit FROM meters WHERE meter_code = :kod AND is_active = 1"
    );
    $stmtMeter->execute([':kod' => $meterKod]);
    $meter = $stmtMeter->fetch();
    if (!$meter) {
        api_hata_gonder('Sayaç kodu bulunamadı veya pasif: "' . $meterKod . '"', 404);
    }

    // --- Anomali tespiti: sayac_okuma.php / toplu_yukleme.php ile aynı ortak fonksiyon ---
    $sonuc = anomali_kontrolu_yap($pdo, $meter['id'], $tarih, (float)$deger);
    $anomaliMi = $sonuc['anomali'];
    $anomaliDetay = $anomaliMi ? $sonuc['aciklama'] : '';

    try {
        $stmt = $pdo->prepare(
            "INSERT INTO readings (meter_id, reading_date, value, entered_by, is_anomaly, notes)
             VALUES (:meter_id, :tarih, :deger, :giren, :anomali, :not)"
        );
        $stmt->execute([
            ':meter_id' => $meter['id'],
            ':tarih'    => $tarih,
            ':deger'    => $deger,
            ':giren'    => 'API: ' . $anahtarKaydi['aciklama'],
            ':anomali'  => $anomaliMi ? 1 : 0,
            ':not'      => $not !== '' ? $not : null,
        ]);
    } catch (PDOException $e) {
        if ($e->getCode() == 23000) {
            api_hata_gonder('Bu sayaç için bu tarihte zaten bir kayıt var.', 409);
        }
        api_hata_gonder('Kayıt sırasında bir veritabanı hatası oluştu.', 500);
    }

    $yeniId = (int)$pdo->lastInsertId();

    // İşlem logu — mevcut sistemle tutarlı, ama kaydet_log() session
    // gerektirdiği için (auth.php) burada doğrudan basit bir insert yapılır.
    try {
        // FAZ 6 - işlem loglarının değiştirilemezliği: kısıtlı log kullanıcısı
        // varsa onunla yaz, yoksa normal bağlantıya geri düş.
        ($pdoLog ?? $pdo)->prepare(
            "INSERT INTO islem_loglari (user_id, kullanici_adi, islem_turu, detay, ip_adresi)
             VALUES (NULL, :ka, 'reading_add', :detay, :ip)"
        )->execute([
            ':ka'     => 'api: ' . $anahtarKaydi['aciklama'],
            ':detay'  => sprintf(
                'API üzerinden sayaç #%d (%s) için %s tarihli okuma: %s%s',
                $meter['id'], $meterKod, $tarih, $deger, $anomaliMi ? ' (anomali)' : ''
            ),
            ':ip'     => $_SERVER['REMOTE_ADDR'] ?? null,
        ]);
    } catch (PDOException $e) {
        // Loglama başarısız olsa bile kayıt zaten yapıldı — sessizce geç.
    }

    if ($anomaliMi) {
        $turEtiket = ['electricity' => 'Elektrik', 'water' => 'Su'];
        $istasyonAdi = $pdo->prepare("SELECT name FROM stations WHERE id = :id");
        $istasyonAdi->execute([':id' => $meter['station_id']]);
        $adi = $istasyonAdi->fetchColumn();

        anomali_email_gonder([[
            'istasyon' => $adi ?: '-',
            'tur'      => $turEtiket[$meter['meter_type']] ?? $meter['meter_type'],
            'tarih'    => $tarih,
            'deger'    => $deger,
            'birim'    => $meter['unit'],
            'detay'    => $anomaliDetay,
        ]]);
    }

    api_json_gonder([
        'veri' => [
            'id'            => $yeniId,
            'meter_code'    => $meterKod,
            'reading_date'  => $tarih,
            'value'         => (float)$deger,
            'is_anomaly'    => $anomaliMi,
        ],
    ], 201);
}

api_hata_gonder('Desteklenmeyen HTTP yöntemi: ' . $yontem . ' (yalnızca GET ve POST destekleniyor)', 405);