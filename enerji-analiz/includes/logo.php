<?php
/**
 * logo.php
 * BUSKİ kurum kimliği - PDF (Dompdf) ve Excel (PhpSpreadsheet) raporlarında
 * ortak kullanılan logo/başlık yardımcıları. Tüm export dosyaları bu dosyayı
 * include eder. Yerleşim tek yerden yönetilir: değişiklik burada yapılır,
 * tüm raporlara aynı anda yansır.
 *
 * FAZ 8 (devam 6): Artık ikon+ayrı "BUSKİ" yazısı YOK — tam logo görseli
 * (buski-logo-teal.png: ikon + gömülü "BUSKİ" yazısı, dikey) tek parça
 * olarak, orantılı (sıkışmadan) büyütülmüş şekilde kullanılıyor. Bu, ikon
 * ile ayrı yazının hizalanma sorununu tamamen ortadan kaldırır.
 */

define('EYS_LOGO_PATH', __DIR__ . '/../assets/img/buski-logo-teal.png');

/**
 * Dompdf HTML raporlarında kullanılmak üzere logoyu base64 gömülü <img>
 * etiketi olarak döner. Dosya bulunamazsa boş string döner - rapor logosuz
 * ama hatasız üretilir.
 */
function eys_logo_img_tag(string $style = 'height:70px;'): string {
    if (!file_exists(EYS_LOGO_PATH)) {
        return '';
    }
    $veri = base64_encode(file_get_contents(EYS_LOGO_PATH));
    return '<img src="data:image/png;base64,' . $veri . '" style="' . htmlspecialchars($style) . '" alt="BUSKİ">';
}

/**
 * PDF raporlarının üst başlık bloğunu üretir: tam logo (ikon+yazı tek görsel)
 * solda, yanında rapor başlığı + alt bilgi.
 */
function eys_pdf_header_html(string $baslik, string $altBilgi): string {
    $logo = eys_logo_img_tag('height:70px; display:block;');
    return '<table class="rapor-header"><tr>
        <td class="logo-hucre" style="width:60px; padding:2px 14px 0 4px; vertical-align:middle;">
            ' . $logo . '
        </td>
        <td class="baslik-hucre">
            <h1>' . htmlspecialchars($baslik) . '</h1>
            <div class="alt-bilgi">' . htmlspecialchars($altBilgi) . '</div>
        </td>
    </tr></table>';
}

/**
 * Excel'e yazılan "=" ile başlayan metinlerin (ör. okuma notları) formül olarak
 * yorumlanmasını engeller; metin olduğu gibi yazılır. Raporlarda formül kullanılmaz.
 */
function eys_excel_formul_korumasi(): void {
    \PhpOffice\PhpSpreadsheet\Cell\Cell::setValueBinder(
        new class extends \PhpOffice\PhpSpreadsheet\Cell\DefaultValueBinder {
            public function bindValue(\PhpOffice\PhpSpreadsheet\Cell\Cell $cell, mixed $value): bool {
                if (is_string($value) && str_starts_with($value, '=')) {
                    $cell->setValueExplicit($value, \PhpOffice\PhpSpreadsheet\Cell\DataType::TYPE_STRING);
                    return true;
                }
                return parent::bindValue($cell, $value);
            }
        }
    );
}

/**
 * Excel raporlarının üst başlık bloğunu oluşturur.
 *
 * Sütun düzeni:
 *   A = tam logo görseli (ikon + "BUSKİ" yazısı zaten görselin içinde) - orantılı, sıkışmadan
 *   C = rapor başlığı (C1) + alt bilgi (C2)
 *
 * Görsel tek parça olduğu için ayrı bir metin hizalaması gerekmez.
 *
 * @return int Tablo başlık satırının başlaması gereken satır numarası (4).
 */
function eys_excel_baslik_ekle(
    \PhpOffice\PhpSpreadsheet\Worksheet\Worksheet $sheet,
    string $baslik,
    string $altBaslik = '',
    string $sonKolon = 'H'
): int {
    eys_excel_formul_korumasi();

    if (file_exists(EYS_LOGO_PATH)) {
        $drawing = new \PhpOffice\PhpSpreadsheet\Worksheet\Drawing();
        $drawing->setName('Logo');
        $drawing->setDescription('BUSKİ');
        $drawing->setPath(EYS_LOGO_PATH);
               $drawing->setHeight(85); // genişlik otomatik orantılı hesaplanır, sıkışma olmaz
        $drawing->setCoordinates('A1');
        $drawing->setOffsetX(8);
        $drawing->setOffsetY(6);
        $drawing->setWorksheet($sheet);
    }

        // Başlık + alt bilgi tek birleştirilmiş hücrede, logo bloğuyla aynı
    // yükseklikte (satır 1-3) dikey ortalanmış, iki satırlı zengin metin.
    $sheet->mergeCells("C1:D3");
    $cell = $sheet->getCell('C1');
    $richText = new \PhpOffice\PhpSpreadsheet\RichText\RichText();

    $baslikRun = $richText->createTextRun($baslik);
    $baslikRun->getFont()->setBold(true)->setSize(13)->getColor()->setRGB('0D2E7A');

    if ($altBaslik !== '') {
        $richText->createText("\n");
        $altRun = $richText->createTextRun($altBaslik);
        $altRun->getFont()->setItalic(true)->setSize(9)->getColor()->setRGB('7F8FAA');
    }

    $cell->setValue($richText);
    $sheet->getStyle('C1')->getAlignment()
        ->setVertical(\PhpOffice\PhpSpreadsheet\Style\Alignment::VERTICAL_CENTER)
        ->setWrapText(true);

    // Satır yükseklikleri: row1-3 logoyu kapsar (130px + boşluklar için ~140px
    // toplam), row4'te tablo başlığı doğrudan başlar - referans görseldeki
    // gibi araya ekstra boş satır konmuyor.
    $sheet->getRowDimension(1)->setRowHeight(32);
    $sheet->getRowDimension(2)->setRowHeight(32);
    $sheet->getRowDimension(3)->setRowHeight(30);

    // A = logo sütunu (görselin sıkışmaması için yeterli genişlik), B = ayırıcı boşluk.
    $sheet->getColumnDimension('A')->setWidth(13);
    $sheet->getColumnDimension('B')->setWidth(2.5);

    return 4; // tablo başlık satırı buradan başlar - referans görseldeki gibi
}