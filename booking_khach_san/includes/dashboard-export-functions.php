<?php
/**
 * [BC83.2 / BC163] Unified 6-Scope Financial Export Engine (XLSX, PDF, CSV).
 * Preserves exact SQL scope parity and transparent Commercial/Sandbox/Internal/Historical breakdown.
 */

function dashboardXml($v): string
{
    return htmlspecialchars((string)$v, ENT_XML1 | ENT_QUOTES, 'UTF-8');
}

function dashboardCol(int $n): string
{
    $s = '';
    while ($n > 0) {
        $n--;
        $s = chr(65 + ($n % 26)) . $s;
        $n = intdiv($n, 26);
    }
    return $s;
}

function dashboardSheetXml(array $rows): string
{
    $xml = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?><worksheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main"><sheetViews><sheetView workbookViewId="0"><pane ySplit="1" topLeftCell="A2" activePane="bottomLeft" state="frozen"/></sheetView></sheetViews><cols><col min="1" max="1" width="36" customWidth="1"/><col min="2" max="8" width="22" customWidth="1"/></cols><sheetData>';
    foreach ($rows as $ri => $row) {
        $r = $ri + 1;
        $xml .= '<row r="' . $r . '">';
        foreach (array_values($row) as $ci => $v) {
            $ref   = dashboardCol($ci + 1) . $r;
            $style = $r === 1 ? ' s="1"' : '';
            if (is_int($v) || is_float($v)) {
                $xml .= '<c r="' . $ref . '"' . $style . '><v>' . $v . '</v></c>';
            } else {
                $xml .= '<c r="' . $ref . '" t="inlineStr"' . $style . '><is><t>' . dashboardXml($v) . '</t></is></c>';
            }
        }
        $xml .= '</row>';
    }
    return $xml . '</sheetData><autoFilter ref="A1:H1"/></worksheet>';
}

function dashboardBuildExportRows(array $metrics, array $filters): array
{
    $k          = $metrics['kpis'];
    $scopeKey   = (string)($metrics['scope'] ?? ($metrics['mode'] ?? ($filters['scope'] ?? ($filters['mode'] ?? 'operational'))));
    $scopeLabel = (string)($metrics['scope_meta']['label'] ?? ($metrics['mode_meta']['label'] ?? $scopeKey));
    $scopeNote  = (string)($metrics['scope_meta']['note'] ?? ($metrics['mode_meta']['note'] ?? ''));
    $sb         = (array)($metrics['scope_breakdown'] ?? []);

    $rows = [
        ['BÁO CÁO DOANH THU BOOKINGONE — PHÂN TÁCH 6 PHẠM VI DỮ LIỆU'],
        ['Phạm vi dữ liệu', $scopeLabel],
        ['Mô tả phạm vi', $scopeNote],
        ['Từ ngày', !empty($filters['from_date']) ? (string)$filters['from_date'] : 'Tất cả'],
        ['Đến ngày', !empty($filters['to_date']) ? (string)$filters['to_date'] : 'Tất cả'],
        ['Khách sạn lọc', !empty($filters['hotel_id']) ? ('#' . (int)$filters['hotel_id']) : 'Toàn phạm vi'],
        ['Thời điểm xuất', date('d/m/Y H:i:s')],
        [],
        ['Chỉ tiêu', 'Giá trị'],
        ['Tổng đơn đặt phòng', (int)$k['bookings']],
        ['Đơn hợp lệ (không hủy)', (int)($k['valid_bookings'] ?? 0)],
        ['Đơn đã hủy', (int)$k['cancelled_count']],
        ['Tổng giá trị đơn hợp lệ (GMV - VNĐ)', (float)($k['valid_booking_value'] ?? 0)],
        ['Tổng giá trị toàn bộ đơn (VNĐ)', (float)$k['booking_value']],
        ['Giá trị đơn hủy (VNĐ)', (float)$k['cancelled_value']],
        ['Thanh toán thành công (số giao dịch)', (int)$k['paid_count']],
        ['Tiền thu thực tế (VNĐ)', (float)$k['collected']],
        ['Hoàn tiền có chứng từ hoàn tất (số khoản)', (int)$k['refunded_count']],
        ['Tiền đã hoàn có chứng từ (VNĐ)', (float)$k['refunded']],
        ['Tiền thu thuần (VNĐ)', (float)$k['net_collected']],
        ['Công nợ còn phải thu trên đơn hợp lệ (VNĐ)', (float)($k['pending_receivable'] ?? 0)],
        ['Giao dịch hoàn tiền lịch sử chưa có chứng từ (số GD)', (int)($k['unverified_refund_count'] ?? 0)],
        ['Giá trị hoàn tiền lịch sử chưa có chứng từ (VNĐ)', (float)($k['unverified_refund_value'] ?? 0)],
        ['Hoa hồng dự kiến (VNĐ)', (float)$k['expected_commission']],
        ['Hoa hồng ghi nhận (VNĐ)', (float)$k['recognized_commission']],
    ];

    if (!empty($sb)) {
        $rows[] = [];
        $rows[] = ['Phân tách nguồn thực thu trong phạm vi', 'Số đơn', 'GMV hợp lệ (VNĐ)', 'Số GD thành công', 'Thực thu (VNĐ)'];
        foreach (['commercial_verified', 'sandbox', 'internal_thesis', 'historical_demo'] as $sk) {
            if (!isset($sb[$sk])) {
                continue;
            }
            $it = $sb[$sk];
            $rows[] = [
                (string)$it['label'],
                (int)$it['bookings'],
                (float)$it['valid_gmv'],
                (int)$it['paid_count'],
                (float)$it['collected'],
            ];
        }
    }

    $rows[] = [];
    $rows[] = ['Kỳ', 'Số đơn', 'GMV hợp lệ (VNĐ)', 'Tổng giá trị đơn (VNĐ)', 'Tiền thu (VNĐ)', 'Tiền hoàn (VNĐ)', 'Tiền thu thuần (VNĐ)'];
    foreach (($metrics['series'] ?? []) as $r) {
        $rows[] = [
            (string)$r['period'],
            (int)$r['bookings'],
            (float)($r['valid_booking_value'] ?? $r['booking_value']),
            (float)$r['booking_value'],
            (float)$r['collected'],
            (float)$r['refunded'],
            (float)$r['net_collected'],
        ];
    }

    $rows[] = [];
    $rows[] = ['Khách sạn', 'Số đơn', 'GMV hợp lệ (VNĐ)', 'Tổng giá trị đơn (VNĐ)'];
    foreach (($metrics['top_hotels'] ?? []) as $h) {
        $rows[] = [
            '#' . (int)$h['Ma_Khach_San'] . ' ' . (string)$h['Ten_Khach_San'],
            (int)$h['bookings'],
            (float)($h['valid_booking_value'] ?? $h['booking_value']),
            (float)$h['booking_value'],
        ];
    }

    return $rows;
}

function dashboardExportXlsx(array $metrics, array $filters): string
{
    $rows = dashboardBuildExportRows($metrics, $filters);
    $tmp  = tempnam(sys_get_temp_dir(), 'xlsx_bc163_');
    @unlink($tmp);
    $tmp .= '.xlsx';
    $zip = new ZipArchive();
    if ($zip->open($tmp, ZipArchive::CREATE) !== true) {
        throw new RuntimeException('Không tạo được tệp XLSX.');
    }
    $zip->addFromString('[Content_Types].xml', '<?xml version="1.0" encoding="UTF-8"?><Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types"><Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/><Default Extension="xml" ContentType="application/xml"/><Override PartName="/xl/workbook.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.sheet.main+xml"/><Override PartName="/xl/worksheets/sheet1.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.worksheet+xml"/><Override PartName="/xl/styles.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.styles+xml"/></Types>');
    $zip->addFromString('_rels/.rels', '<?xml version="1.0" encoding="UTF-8"?><Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships"><Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/officeDocument" Target="xl/workbook.xml"/></Relationships>');
    $zip->addFromString('xl/workbook.xml', '<?xml version="1.0" encoding="UTF-8"?><workbook xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main" xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships"><sheets><sheet name="Doanh thu" sheetId="1" r:id="rId1"/></sheets></workbook>');
    $zip->addFromString('xl/_rels/workbook.xml.rels', '<?xml version="1.0" encoding="UTF-8"?><Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships"><Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/worksheet" Target="worksheets/sheet1.xml"/><Relationship Id="rId2" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/styles" Target="styles.xml"/></Relationships>');
    $zip->addFromString('xl/styles.xml', '<?xml version="1.0" encoding="UTF-8"?><styleSheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main"><fonts count="2"><font><sz val="10"/><name val="Arial"/></font><font><b/><color rgb="FFFFFFFF"/><sz val="10"/><name val="Arial"/></font></fonts><fills count="3"><fill><patternFill patternType="none"/></fill><fill><patternFill patternType="gray125"/></fill><fill><patternFill patternType="solid"><fgColor rgb="FF0369A1"/></patternFill></fill></fills><borders count="1"><border/></borders><cellStyleXfs count="1"><xf/></cellStyleXfs><cellXfs count="2"><xf fontId="0" fillId="0" borderId="0" xfId="0"/><xf fontId="1" fillId="2" borderId="0" xfId="0" applyFill="1" applyFont="1"/></cellXfs></styleSheet>');
    $zip->addFromString('xl/worksheets/sheet1.xml', dashboardSheetXml($rows));
    $zip->close();
    return $tmp;
}

function dashboardExportCsv(array $metrics, array $filters): string
{
    $rows = dashboardBuildExportRows($metrics, $filters);
    $tmp  = tempnam(sys_get_temp_dir(), 'csv_bc163_');
    @unlink($tmp);
    $tmp .= '.csv';
    $fp = fopen($tmp, 'wb');
    if (!$fp) {
        throw new RuntimeException('Không tạo được tệp CSV.');
    }
    fwrite($fp, "\xEF\xBB\xBF");
    foreach ($rows as $row) {
        fputcsv($fp, $row, ',', '"', '\\');
    }
    fclose($fp);
    return $tmp;
}

function dashboardPdfAscii(string $s): string
{
    $map = [
        'à'=>'a','á'=>'a','ạ'=>'a','ả'=>'a','ã'=>'a','â'=>'a','ầ'=>'a','ấ'=>'a','ậ'=>'a','ẩ'=>'a','ẫ'=>'a','ă'=>'a','ằ'=>'a','ắ'=>'a','ặ'=>'a','ẳ'=>'a','ẵ'=>'a',
        'À'=>'A','Á'=>'A','Ạ'=>'A','Ả'=>'A','Ã'=>'A','Â'=>'A','Ầ'=>'A','Ấ'=>'A','Ậ'=>'A','Ẩ'=>'A','Ẫ'=>'A','Ă'=>'A','Ằ'=>'A','Ắ'=>'A','Ặ'=>'A','Ẳ'=>'A','Ẵ'=>'A',
        'è'=>'e','é'=>'e','ẹ'=>'e','ẻ'=>'e','ẽ'=>'e','ê'=>'e','ề'=>'e','ế'=>'e','ệ'=>'e','ể'=>'e','ễ'=>'e',
        'È'=>'E','É'=>'E','Ẹ'=>'E','Ẻ'=>'E','Ẽ'=>'E','Ê'=>'E','Ề'=>'E','Ế'=>'E','Ệ'=>'E','Ể'=>'E','Ễ'=>'E',
        'ì'=>'i','í'=>'i','ị'=>'i','ỉ'=>'i','ĩ'=>'i','Ì'=>'I','Í'=>'I','Ị'=>'I','Ỉ'=>'I','Ĩ'=>'I',
        'ò'=>'o','ó'=>'o','ọ'=>'o','ỏ'=>'o','õ'=>'o','ô'=>'o','ồ'=>'o','ố'=>'o','ộ'=>'o','ổ'=>'o','ỗ'=>'o','ơ'=>'o','ờ'=>'o','ớ'=>'o','ợ'=>'o','ở'=>'o','ỡ'=>'o',
        'Ò'=>'O','Ó'=>'O','Ọ'=>'O','Ỏ'=>'O','Õ'=>'O','Ô'=>'O','Ồ'=>'O','Ố'=>'O','Ộ'=>'O','Ổ'=>'O','Ỗ'=>'O','Ơ'=>'O','Ờ'=>'O','Ớ'=>'O','Ợ'=>'O','Ở'=>'O','Ỡ'=>'O',
        'ù'=>'u','ú'=>'u','ụ'=>'u','ủ'=>'u','ũ'=>'u','ư'=>'u','ừ'=>'u','ứ'=>'u','ự'=>'u','ử'=>'u','ữ'=>'u',
        'Ù'=>'U','Ú'=>'U','Ụ'=>'U','Ủ'=>'U','Ũ'=>'U','Ư'=>'U','Ừ'=>'U','Ứ'=>'U','Ự'=>'U','Ử'=>'U','Ữ'=>'U',
        'ỳ'=>'y','ý'=>'y','ỵ'=>'y','ỷ'=>'y','ỹ'=>'y','Ỳ'=>'Y','Ý'=>'Y','Ỵ'=>'Y','Ỷ'=>'Y','Ỹ'=>'Y',
        'đ'=>'d','Đ'=>'D','₫'=>'VND','–'=>'-','—'=>'-','→'=>'->','·'=>'|',
    ];
    $s = strtr($s, $map);
    $s = preg_replace('/[^\x20-\x7E]/', ' ', $s);
    return str_replace(['\\', '(', ')'], ['\\\\', '\\(', '\\)'], (string)$s);
}

function dashboardExportPdf(array $metrics, array $filters): string
{
    $k          = $metrics['kpis'];
    $scopeLabel = (string)($metrics['scope_meta']['label'] ?? ($metrics['mode_meta']['label'] ?? ($filters['scope'] ?? ($filters['mode'] ?? 'operational'))));
    $fmt        = static fn($v): string => is_int($v) ? (string)$v : number_format((float)$v, 0, ',', '.') . ' VND';
    $sb         = (array)($metrics['scope_breakdown'] ?? []);

    $lines = [
        ['B', 14, 'BAO CAO DOANH THU BOOKINGONE - 6 PHAM VI DU LIEU'],
        ['N', 9,  'Pham vi: ' . $scopeLabel . ' | Tu ngay: ' . (($filters['from_date'] ?? '') ?: 'Tat ca') . ' | Den ngay: ' . (($filters['to_date'] ?? '') ?: 'Tat ca')],
        ['N', 9,  'Ngay xuat: ' . date('d/m/Y H:i:s')],
        ['N', 9,  '--------------------------------------------------------------------------------'],
        ['B', 10, '1. CHI TIEU TONG QUAN (KPI)'],
        ['N', 9,  sprintf('  %-38s %s (Hop le: %d | Huy: %d)', 'Tong don dat phong:', (string)(int)$k['bookings'], (int)($k['valid_bookings'] ?? 0), (int)$k['cancelled_count'])],
        ['N', 9,  sprintf('  %-38s %s', 'Gia tri don hop le (GMV):', $fmt($k['valid_booking_value'] ?? 0))],
        ['N', 9,  sprintf('  %-38s %s', 'Tong gia tri toan bo don:', $fmt($k['booking_value']))],
        ['N', 9,  sprintf('  %-38s %s (%d GD)', 'Tien thu thuc te:', $fmt($k['collected']), (int)$k['paid_count'])],
        ['N', 9,  sprintf('  %-38s %s (%d khoan)', 'Tien da hoan (co chung tu):', $fmt($k['refunded']), (int)$k['refunded_count'])],
        ['N', 9,  sprintf('  %-38s %s', 'Tien thu thuan:', $fmt($k['net_collected']))],
        ['N', 9,  sprintf('  %-38s %s', 'Cong no con phai thu:', $fmt($k['pending_receivable'] ?? 0))],
        ['N', 9,  sprintf('  %-38s %s (%d GD)', 'Hoan tien lich su chua chung tu:', $fmt($k['unverified_refund_value'] ?? 0), (int)($k['unverified_refund_count'] ?? 0))],
        ['N', 9,  sprintf('  %-38s %s / %s', 'Hoa hong du kien / ghi nhan:', $fmt($k['expected_commission']), $fmt($k['recognized_commission']))],
    ];

    if (!empty($sb)) {
        $lines[] = ['N', 9, '--------------------------------------------------------------------------------'];
        $lines[] = ['B', 10, '2. PHAN TACH NGUON THUC THU TRONG PHAM VI'];
        foreach (['commercial_verified', 'sandbox', 'internal_thesis', 'historical_demo'] as $sk) {
            if (!isset($sb[$sk])) {
                continue;
            }
            $it = $sb[$sk];
            $lines[] = ['N', 9, sprintf('  %-26s | %4d don | GMV: %15s | Thu: %15s', (string)$it['short'], (int)$it['bookings'], $fmt($it['valid_gmv']), $fmt($it['collected']))];
        }
    }

    $lines[] = ['N', 9, '--------------------------------------------------------------------------------'];
    $lines[] = ['B', 10, '3. THONG KE THEO KY'];
    $lines[] = ['B', 8, sprintf('  %-12s | %6s | %16s | %16s | %15s', 'Ky', 'So don', 'GMV hop le', 'Tien thu', 'Thu thuan')];
    foreach (array_slice($metrics['series'] ?? [], 0, 12) as $r) {
        $lines[] = ['N', 8, sprintf('  %-12s | %6d | %16s | %16s | %15s', (string)$r['period'], (int)$r['bookings'], $fmt($r['valid_booking_value'] ?? $r['booking_value']), $fmt($r['collected']), $fmt($r['net_collected']))];
    }

    $lines[] = ['N', 9, '--------------------------------------------------------------------------------'];
    $lines[] = ['B', 10, '4. TOP KHACH SAN THEO SO DON'];
    foreach (array_slice($metrics['top_hotels'] ?? [], 0, 10) as $h) {
        $lines[] = ['N', 8, sprintf('  #%-3d %-36s | %4d don | %s', (int)$h['Ma_Khach_San'], mb_strimwidth((string)$h['Ten_Khach_San'], 0, 36, '...', 'UTF-8'), (int)$h['bookings'], $fmt($h['valid_booking_value'] ?? $h['booking_value']))];
    }

    $stream = "BT\n";
    $y      = 806;
    foreach ($lines as [$style, $size, $txt]) {
        if ($y < 36) {
            break;
        }
        $font    = ($style === 'B') ? '/F2' : '/F1';
        $stream .= "{$font} {$size} Tf 1 0 0 1 36 {$y} Tm (" . dashboardPdfAscii($txt) . ") Tj\n";
        $y      -= ($size >= 13 ? 18 : 13);
    }
    $stream .= "ET\n";

    $objs    = [];
    $objs[1] = "1 0 obj\n<< /Type /Catalog /Pages 2 0 R >>\nendobj\n";
    $objs[2] = "2 0 obj\n<< /Type /Pages /Kids [3 0 R] /Count 1 >>\nendobj\n";
    $objs[3] = "3 0 obj\n<< /Type /Page /Parent 2 0 R /MediaBox [0 0 595 842] /Resources << /Font << /F1 4 0 R /F2 5 0 R >> >> /Contents 6 0 R >>\nendobj\n";
    $objs[4] = "4 0 obj\n<< /Type /Font /Subtype /Type1 /BaseFont /Courier >>\nendobj\n";
    $objs[5] = "5 0 obj\n<< /Type /Font /Subtype /Type1 /BaseFont /Courier-Bold >>\nendobj\n";
    $objs[6] = "6 0 obj\n<< /Length " . strlen($stream) . " >>\nstream\n" . $stream . "endstream\nendobj\n";

    $pdf     = "%PDF-1.4\n";
    $offsets = [0];
    foreach ($objs as $i => $obj) {
        $offsets[$i] = strlen($pdf);
        $pdf        .= $obj;
    }
    $xrefOffset = strlen($pdf);
    $pdf       .= "xref\n0 " . (count($objs) + 1) . "\n0000000000 65535 f \n";
    for ($i = 1; $i <= count($objs); $i++) {
        $pdf .= sprintf("%010d 00000 n \n", $offsets[$i]);
    }
    $pdf .= "trailer\n<< /Size " . (count($objs) + 1) . " /Root 1 0 R >>\nstartxref\n{$xrefOffset}\n%%EOF\n";

    $tmp = tempnam(sys_get_temp_dir(), 'pdf_bc163_');
    @unlink($tmp);
    $tmp .= '.pdf';
    file_put_contents($tmp, $pdf);
    return $tmp;
}
