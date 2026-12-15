<?php
/**
 * Servicio de generación y lectura de archivos Excel (.xlsx y .csv)
 * Implementado en PHP nativo usando ZipArchive y SimpleXML sin dependencias externas.
 */

/**
 * Neutraliza prefijos de fórmula en exportaciones Excel/CSV para prevenir Formula Injection.
 */
function excel_safe_cell(mixed $value): string
{
    $text = (string) ($value ?? '');
    if ($text === '') {
        return '';
    }
    if (preg_match('/^[=+\-@\t\r]/', $text) === 1 && !is_numeric($text)) {
        return "'" . $text;
    }
    return $text;
}

/**
 * Limpia caracteres de control inválidos en XML 1.0 y escapa entidades XML.
 */
function excel_xml_escape(string $value): string
{
    $clean = preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/u', '', $value);
    if ($clean === null) {
        $clean = '';
    }
    return htmlspecialchars($clean, ENT_XML1 | ENT_QUOTES, 'UTF-8');
}

/**
 * Convierte un índice de columna base 0 (0 -> A, 25 -> Z, 26 -> AA) a letra de Excel.
 */
function excel_col_letter(int $index): string
{
    $letter = '';
    $index++;
    while ($index > 0) {
        $mod = ($index - 1) % 26;
        $letter = chr(65 + $mod) . $letter;
        $index = intdiv($index - 1, 26);
    }
    return $letter;
}

/**
 * Convierte una referencia de celda de Excel (ej. "AB12") a índice de columna base 0.
 */
function excel_col_index_from_ref(string $cellRef): int
{
    if (!preg_match('/^([A-Z]+)/i', $cellRef, $matches)) {
        return 0;
    }
    $letters = strtoupper($matches[1]);
    $index = 0;
    $len = strlen($letters);
    for ($i = 0; $i < $len; $i++) {
        $index = $index * 26 + (ord($letters[$i]) - 64);
    }
    return max(0, $index - 1);
}

/**
 * Normaliza encabezados para comparación flexible (minúsculas, sin tildes ni caracteres especiales).
 */
function excel_normalizar_cabecera(string $header): string
{
    $text = trim($header);
    $text = preg_replace('/^\xEF\xBB\xBF/', '', $text) ?? $text;
    $text = mb_strtolower($text, 'UTF-8');
    $replacements = [
        'á' => 'a', 'é' => 'e', 'í' => 'i', 'ó' => 'o', 'ú' => 'u', 'ü' => 'u', 'ñ' => 'n',
        'à' => 'a', 'è' => 'e', 'ì' => 'i', 'ò' => 'o', 'ù' => 'u',
    ];
    $text = strtr($text, $replacements);
    $text = preg_replace('/\([^)]*\)/', '', $text) ?? $text;
    $text = preg_replace('/[^a-z0-9]+/', '_', $text) ?? $text;
    return trim($text, '_');
}

/**
 * Normaliza una fecha desde string (YYYY-MM-DD, DD/MM/YYYY, DD-MM-YYYY) o serial numérico de Excel.
 */
function excel_normalizar_fecha(string $raw): ?string
{
    $val = trim($raw);
    if ($val === '') {
        return null;
    }

    if (is_numeric($val)) {
        $serial = (float) $val;
        if ($serial >= 25569 && $serial <= 80000) {
            $unixDays = (int) floor($serial - 25569);
            $dt = (new DateTimeImmutable('1970-01-01', new DateTimeZone('UTC')))->modify('+' . $unixDays . ' days');
            return $dt->format('Y-m-d');
        }
    }

    foreach (['Y-m-d', 'd/m/Y', 'd-m-Y', 'Y/m/d', 'd/m/y'] as $format) {
        $dt = DateTimeImmutable::createFromFormat('!' . $format, $val);
        if ($dt !== false && $dt->format($format) === $val) {
            return $dt->format('Y-m-d');
        }
    }

    return null;
}

/**
 * Genera un archivo .xlsx multi-hoja en disco temporal y retorna su ruta.
 *
 * Cada elemento de $sheets acepta:
 * - name: string (máx. 31 chars)
 * - headers: string[]
 * - rows: array<int, array<int, string|int|float|null>>
 * - text_columns: int[] (opcional, índices base 0 para formato texto @)
 * - freeze_header: bool (opcional, default true)
 * - auto_filter: bool (opcional, default true)
 * - validations: array<int, array{sqref: string, formula1: string, prompt_title?: string, prompt?: string}> (opcional)
 */
function excel_construir_xlsx(array $sheets): string
{
    if (!class_exists('ZipArchive')) {
        throw new RuntimeException('La extensión ZipArchive de PHP no está disponible para generar archivos .xlsx.');
    }

    $tmpBase = tempnam(sys_get_temp_dir(), 'xlsx_');
    if ($tmpBase === false) {
        throw new RuntimeException('No se pudo crear el archivo temporal para Excel.');
    }
    $xlsxPath = $tmpBase . '.xlsx';
    @unlink($tmpBase);

    $zip = new ZipArchive();
    if ($zip->open($xlsxPath, ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) {
        throw new RuntimeException('No se pudo inicializar el paquete Excel.');
    }

    $sharedStrings = [];
    $sharedIndexMap = [];
    $addSharedString = static function (string $value) use (&$sharedStrings, &$sharedIndexMap): int {
        if (!isset($sharedIndexMap[$value])) {
            $sharedIndexMap[$value] = count($sharedStrings);
            $sharedStrings[] = $value;
        }
        return $sharedIndexMap[$value];
    };

    $normalizedSheets = [];
    $usedNames = [];
    foreach ($sheets as $idx => $sheet) {
        $rawName = (string) ($sheet['name'] ?? ('Hoja' . ($idx + 1)));
        $cleanName = preg_replace('/[\\\\\/\?\*\[\]:]/', '', $rawName) ?? ('Hoja' . ($idx + 1));
        $cleanName = mb_substr(trim($cleanName) ?: ('Hoja' . ($idx + 1)), 0, 31, 'UTF-8');
        while (in_array(mb_strtolower($cleanName, 'UTF-8'), $usedNames, true)) {
            $cleanName = mb_substr($cleanName, 0, 28, 'UTF-8') . '_' . ($idx + 1);
        }
        $usedNames[] = mb_strtolower($cleanName, 'UTF-8');

        $normalizedSheets[] = [
            'name' => $cleanName,
            'headers' => array_values($sheet['headers'] ?? []),
            'rows' => array_values($sheet['rows'] ?? []),
            'text_columns' => array_flip(array_map('intval', $sheet['text_columns'] ?? [])),
            'freeze_header' => $sheet['freeze_header'] ?? true,
            'auto_filter' => $sheet['auto_filter'] ?? true,
            'validations' => array_values($sheet['validations'] ?? []),
        ];
    }

    // Construir cada hoja XML
    $sheetFiles = [];
    foreach ($normalizedSheets as $sheetIndex => $sheet) {
        $headers = $sheet['headers'];
        $rows = $sheet['rows'];
        $textCols = $sheet['text_columns'];
        $colCount = count($headers);
        foreach ($rows as $r) {
            $colCount = max($colCount, count($r));
        }
        $colCount = max(1, $colCount);

        // Calcular anchos de columna
        $colWidths = array_fill(0, $colCount, 14);
        foreach ($headers as $cIdx => $h) {
            $len = mb_strlen((string) $h, 'UTF-8');
            $colWidths[$cIdx] = max($colWidths[$cIdx], min(42, $len + 5));
        }
        foreach ($rows as $r) {
            foreach ($r as $cIdx => $val) {
                $len = mb_strlen((string) ($val ?? ''), 'UTF-8');
                $colWidths[$cIdx] = max($colWidths[$cIdx] ?? 14, min(48, $len + 4));
            }
        }

        $xml = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>' . "\n";
        $xml .= '<worksheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main" xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships">';

        if ($sheet['freeze_header'] && !empty($headers)) {
            $xml .= '<sheetViews><sheetView workbookViewId="0"><pane ySplit="1" topLeftCell="A2" activePane="bottomLeft" state="frozen"/></sheetView></sheetViews>';
        } else {
            $xml .= '<sheetViews><sheetView workbookViewId="0"/></sheetViews>';
        }

        $xml .= '<sheetFormatPr defaultRowHeight="20"/>';
        $xml .= '<cols>';
        for ($c = 0; $c < $colCount; $c++) {
            $w = $colWidths[$c] ?? 16;
            $colNum = $c + 1;
            $xml .= '<col min="' . $colNum . '" max="' . $colNum . '" width="' . $w . '" customWidth="1"/>';
        }
        $xml .= '</cols>';

        $xml .= '<sheetData>';
        $rowNum = 1;

        if (!empty($headers)) {
            $xml .= '<row r="' . $rowNum . '" ht="24" customHeight="1">';
            foreach ($headers as $cIdx => $headerText) {
                $ref = excel_col_letter($cIdx) . $rowNum;
                $sIdx = $addSharedString((string) $headerText);
                $xml .= '<c r="' . $ref . '" t="s" s="1"><v>' . $sIdx . '</v></c>';
            }
            $xml .= '</row>';
            $rowNum++;
        }

        foreach ($rows as $row) {
            $xml .= '<row r="' . $rowNum . '">';
            for ($cIdx = 0; $cIdx < $colCount; $cIdx++) {
                $val = $row[$cIdx] ?? '';
                if ($val === null) {
                    $val = '';
                }
                $ref = excel_col_letter($cIdx) . $rowNum;
                $isTextCol = isset($textCols[$cIdx]);
                $style = $isTextCol ? '3' : '2';

                if (!$isTextCol && (is_int($val) || is_float($val))) {
                    $xml .= '<c r="' . $ref . '" s="' . $style . '"><v>' . $val . '</v></c>';
                } else {
                    $sIdx = $addSharedString(excel_safe_cell($val));
                    $xml .= '<c r="' . $ref . '" t="s" s="' . $style . '"><v>' . $sIdx . '</v></c>';
                }
            }
            $xml .= '</row>';
            $rowNum++;
        }

        // Agregar filas vacías con formato de texto en columnas clave (DNI/Celular) para facilitar llenado offline
        $extraBlankRows = ($sheetIndex === 0 && !empty($textCols)) ? 40 : 0;
        for ($b = 0; $b < $extraBlankRows; $b++) {
            $xml .= '<row r="' . $rowNum . '">';
            foreach (array_keys($textCols) as $cIdx) {
                $ref = excel_col_letter((int) $cIdx) . $rowNum;
                $xml .= '<c r="' . $ref . '" s="3"/>';
            }
            $xml .= '</row>';
            $rowNum++;
        }

        $xml .= '</sheetData>';

        if ($sheet['auto_filter'] && !empty($headers)) {
            $lastCol = excel_col_letter(count($headers) - 1);
            $lastRow = max(1, count($rows) + 1);
            $xml .= '<autoFilter ref="A1:' . $lastCol . $lastRow . '"/>';
        }

        if (!empty($sheet['validations'])) {
            $xml .= '<dataValidations count="' . count($sheet['validations']) . '">';
            foreach ($sheet['validations'] as $dv) {
                $sqref = (string) ($dv['sqref'] ?? '');
                $formula1 = (string) ($dv['formula1'] ?? '');
                if ($sqref === '' || $formula1 === '') {
                    continue;
                }
                $attrs = 'type="list" allowBlank="1" showInputMessage="1" showErrorMessage="0" sqref="' . excel_xml_escape($sqref) . '"';
                if (!empty($dv['prompt_title'])) {
                    $attrs .= ' promptTitle="' . excel_xml_escape((string) $dv['prompt_title']) . '"';
                }
                if (!empty($dv['prompt'])) {
                    $attrs .= ' prompt="' . excel_xml_escape((string) $dv['prompt']) . '"';
                }
                $cleanFormula = preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/u', '', $formula1) ?? '';
                $xml .= '<dataValidation ' . $attrs . '><formula1>' . htmlspecialchars($cleanFormula, ENT_XML1 | ENT_NOQUOTES, 'UTF-8') . '</formula1></dataValidation>';
            }
            $xml .= '</dataValidations>';
        }

        $xml .= '</worksheet>';

        $sheetPath = 'xl/worksheets/sheet' . ($sheetIndex + 1) . '.xml';
        $zip->addFromString($sheetPath, $xml);
        $sheetFiles[] = [
            'id' => $sheetIndex + 1,
            'name' => $sheet['name'],
            'path' => $sheetPath,
            'relTarget' => 'worksheets/sheet' . ($sheetIndex + 1) . '.xml',
        ];
    }

    // [Content_Types].xml
    $contentTypes = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>' . "\n";
    $contentTypes .= '<Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types">';
    $contentTypes .= '<Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/>';
    $contentTypes .= '<Default Extension="xml" ContentType="application/xml"/>';
    $contentTypes .= '<Override PartName="/xl/workbook.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.sheet.main+xml"/>';
    $contentTypes .= '<Override PartName="/xl/styles.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.styles+xml"/>';
    $contentTypes .= '<Override PartName="/xl/sharedStrings.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.sharedStrings+xml"/>';
    foreach ($sheetFiles as $sf) {
        $contentTypes .= '<Override PartName="/' . $sf['path'] . '" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.worksheet+xml"/>';
    }
    $contentTypes .= '</Types>';
    $zip->addFromString('[Content_Types].xml', $contentTypes);

    // _rels/.rels
    $rootRels = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>' . "\n";
    $rootRels .= '<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">';
    $rootRels .= '<Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/officeDocument" Target="xl/workbook.xml"/>';
    $rootRels .= '</Relationships>';
    $zip->addFromString('_rels/.rels', $rootRels);

    // xl/workbook.xml
    $workbook = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>' . "\n";
    $workbook .= '<workbook xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main" xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships"><sheets>';
    foreach ($sheetFiles as $sf) {
        $workbook .= '<sheet name="' . excel_xml_escape($sf['name']) . '" sheetId="' . $sf['id'] . '" r:id="rId' . $sf['id'] . '"/>';
    }
    $workbook .= '</sheets></workbook>';
    $zip->addFromString('xl/workbook.xml', $workbook);

    // xl/_rels/workbook.xml.rels
    $wbRels = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>' . "\n";
    $wbRels .= '<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">';
    foreach ($sheetFiles as $sf) {
        $wbRels .= '<Relationship Id="rId' . $sf['id'] . '" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/worksheet" Target="' . $sf['relTarget'] . '"/>';
    }
    $stylesRid = count($sheetFiles) + 1;
    $stringsRid = count($sheetFiles) + 2;
    $wbRels .= '<Relationship Id="rId' . $stylesRid . '" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/styles" Target="styles.xml"/>';
    $wbRels .= '<Relationship Id="rId' . $stringsRid . '" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/sharedStrings" Target="sharedStrings.xml"/>';
    $wbRels .= '</Relationships>';
    $zip->addFromString('xl/_rels/workbook.xml.rels', $wbRels);

    // xl/styles.xml (0: default, 1: header azul institucional, 2: celda normal con borde, 3: celda texto @ con borde)
    $styles = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>' . "\n";
    $styles .= '<styleSheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main">';
    $styles .= '<fonts count="2">';
    $styles .= '<font><sz val="11"/><name val="Calibri"/></font>';
    $styles .= '<font><b/><sz val="11"/><color rgb="FFFFFFFF"/><name val="Calibri"/></font>';
    $styles .= '</fonts>';
    $styles .= '<fills count="3">';
    $styles .= '<fill><patternFill patternType="none"/></fill>';
    $styles .= '<fill><patternFill patternType="gray125"/></fill>';
    $styles .= '<fill><patternFill patternType="solid"><fgColor rgb="FF1E3A8A"/><bgColor indexed="64"/></patternFill></fill>';
    $styles .= '</fills>';
    $styles .= '<borders count="2">';
    $styles .= '<border><left/><right/><top/><bottom/><diagonal/></border>';
    $styles .= '<border><left style="thin"><color rgb="FFCBD5E1"/></left><right style="thin"><color rgb="FFCBD5E1"/></right><top style="thin"><color rgb="FFCBD5E1"/></top><bottom style="thin"><color rgb="FFCBD5E1"/></bottom><diagonal/></border>';
    $styles .= '</borders>';
    $styles .= '<cellStyleXfs count="1"><xf numFmtId="0" fontId="0" fillId="0" borderId="0"/></cellStyleXfs>';
    $styles .= '<cellXfs count="4">';
    $styles .= '<xf numFmtId="0" fontId="0" fillId="0" borderId="0" xfId="0"/>';
    $styles .= '<xf numFmtId="0" fontId="1" fillId="2" borderId="1" xfId="0" applyFont="1" applyFill="1" applyBorder="1" applyAlignment="1"><alignment vertical="center" wrapText="1"/></xf>';
    $styles .= '<xf numFmtId="0" fontId="0" fillId="0" borderId="1" xfId="0" applyBorder="1" applyAlignment="1"><alignment vertical="center"/></xf>';
    $styles .= '<xf numFmtId="49" fontId="0" fillId="0" borderId="1" xfId="0" applyNumberFormat="1" applyBorder="1" applyAlignment="1"><alignment vertical="center"/></xf>';
    $styles .= '</cellXfs>';
    $styles .= '<cellStyles count="1"><cellStyle name="Normal" xfId="0" builtinId="0"/></cellStyles>';
    $styles .= '</styleSheet>';
    $zip->addFromString('xl/styles.xml', $styles);

    // xl/sharedStrings.xml
    $ssXml = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>' . "\n";
    $ssXml .= '<sst xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main" count="' . count($sharedStrings) . '" uniqueCount="' . count($sharedStrings) . '">';
    foreach ($sharedStrings as $str) {
        $ssXml .= '<si><t xml:space="preserve">' . excel_xml_escape($str) . '</t></si>';
    }
    $ssXml .= '</sst>';
    $zip->addFromString('xl/sharedStrings.xml', $ssXml);

    $zip->close();
    return $xlsxPath;
}

/**
 * Envía un archivo .xlsx (o .csv de respaldo si no hay ZipArchive) para descarga directa.
 */
function excel_descargar_libro(array $sheets, string $filenameBase): void
{
    $safeName = preg_replace('/[^a-zA-Z0-9_-]/', '_', $filenameBase) ?: 'plantilla';

    if (class_exists('ZipArchive')) {
        $xlsxPath = excel_construir_xlsx($sheets);
        header('Content-Type: application/vnd.openxmlformats-officedocument.spreadsheetml.sheet');
        header('Content-Disposition: attachment; filename="' . $safeName . '.xlsx"');
        header('Content-Length: ' . filesize($xlsxPath));
        header('Cache-Control: no-store, no-cache, must-revalidate');
        readfile($xlsxPath);
        @unlink($xlsxPath);
        exit;
    }

    // Fallback a CSV UTF-8 con BOM si ZipArchive no estuviese disponible
    $firstSheet = $sheets[0] ?? ['headers' => [], 'rows' => []];
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="' . $safeName . '.csv"');
    header('Cache-Control: no-store, no-cache, must-revalidate');
    $out = fopen('php://output', 'wb');
    fwrite($out, "\xEF\xBB\xBF");
    if (!empty($firstSheet['headers'])) {
        fputcsv($out, array_map('excel_safe_cell', $firstSheet['headers']), ';');
    }
    foreach ($firstSheet['rows'] ?? [] as $row) {
        fputcsv($out, array_map('excel_safe_cell', $row), ';');
    }
    fclose($out);
    exit;
}

/**
 * Lee las filas de la primera hoja de un archivo .xlsx o .csv.
 *
 * @return array{headers: string[], normalized_headers: string[], rows: array<int, array<int, string>>}
 */
function excel_leer_archivo(string $filePath, string $extension): array
{
    $ext = strtolower(trim($extension));
    if ($ext === 'csv' || $ext === 'txt') {
        $rawContent = file_get_contents($filePath);
        if ($rawContent === false) {
            throw new RuntimeException('No se pudo leer el archivo CSV.');
        }
        $rawContent = preg_replace('/^\xEF\xBB\xBF/', '', $rawContent) ?? $rawContent;
        if (!mb_check_encoding($rawContent, 'UTF-8')) {
            $rawContent = mb_convert_encoding($rawContent, 'UTF-8', 'Windows-1252');
        }

        $lines = preg_split("/\r\n|\n|\r/", $rawContent);
        $firstNonEmpty = '';
        foreach ($lines as $line) {
            if (trim($line) !== '') {
                $firstNonEmpty = $line;
                break;
            }
        }
        $delimiter = (substr_count($firstNonEmpty, ';') >= substr_count($firstNonEmpty, ',')) ? ';' : ',';

        $handle = fopen('php://memory', 'r+b');
        fwrite($handle, $rawContent);
        rewind($handle);

        $allRows = [];
        while (($data = fgetcsv($handle, 0, $delimiter)) !== false) {
            if ($data === [null] || count(array_filter($data, static fn ($v): bool => trim((string) $v) !== '')) === 0) {
                continue;
            }
            $allRows[] = array_map(static fn ($v): string => trim((string) $v), $data);
        }
        fclose($handle);
    } elseif ($ext === 'xlsx') {
        if (!class_exists('ZipArchive')) {
            throw new RuntimeException('El servidor no tiene habilitado ZipArchive para leer archivos .xlsx. Puedes guardar el archivo como CSV (UTF-8) desde Excel y subirlo.');
        }
        $zip = new ZipArchive();
        if ($zip->open($filePath) !== true) {
            throw new RuntimeException('El archivo .xlsx no es válido o está dañado.');
        }

        // 1. Leer sharedStrings.xml si existe
        $sharedStrings = [];
        $ssContent = $zip->getFromName('xl/sharedStrings.xml');
        if ($ssContent !== false) {
            $ssXml = @simplexml_load_string($ssContent);
            if ($ssXml !== false) {
                foreach ($ssXml->si as $si) {
                    if (isset($si->t)) {
                        $sharedStrings[] = trim((string) $si->t);
                    } elseif (isset($si->r)) {
                        $text = '';
                        foreach ($si->r as $run) {
                            $text .= (string) $run->t;
                        }
                        $sharedStrings[] = trim($text);
                    } else {
                        $sharedStrings[] = '';
                    }
                }
            }
        }

        // 2. Localizar la primera hoja
        $sheetXmlPath = 'xl/worksheets/sheet1.xml';
        $wbContent = $zip->getFromName('xl/workbook.xml');
        $wbRelsContent = $zip->getFromName('xl/_rels/workbook.xml.rels');
        if ($wbContent !== false && $wbRelsContent !== false) {
            $wbXml = @simplexml_load_string($wbContent);
            $relsXml = @simplexml_load_string($wbRelsContent);
            if ($wbXml !== false && $relsXml !== false && isset($wbXml->sheets->sheet[0])) {
                $firstSheet = $wbXml->sheets->sheet[0];
                $attrs = $firstSheet->attributes('http://schemas.openxmlformats.org/officeDocument/2006/relationships');
                $rId = (string) ($attrs['id'] ?? '');
                foreach ($relsXml->Relationship as $rel) {
                    if ((string) $rel['Id'] === $rId) {
                        $target = ltrim((string) $rel['Target'], '/');
                        if (!str_starts_with($target, 'xl/')) {
                            $target = 'xl/' . $target;
                        }
                        $sheetXmlPath = $target;
                        break;
                    }
                }
            }
        }

        $sheetContent = $zip->getFromName($sheetXmlPath);
        if ($sheetContent === false) {
            $sheetContent = $zip->getFromName('xl/worksheets/sheet1.xml');
        }
        $zip->close();

        if ($sheetContent === false) {
            throw new RuntimeException('No se pudo localizar la hoja de datos dentro del archivo .xlsx.');
        }

        $sheetXml = @simplexml_load_string($sheetContent);
        if ($sheetXml === false || !isset($sheetXml->sheetData)) {
            throw new RuntimeException('La estructura XML de la hoja de Excel no es válida.');
        }

        $allRows = [];
        foreach ($sheetXml->sheetData->row as $rowNode) {
            $rowValues = [];
            $maxCol = -1;
            foreach ($rowNode->c as $cell) {
                $ref = (string) ($cell['r'] ?? '');
                $colIdx = $ref !== '' ? excel_col_index_from_ref($ref) : ($maxCol + 1);
                $maxCol = max($maxCol, $colIdx);
                $type = (string) ($cell['t'] ?? '');

                $value = '';
                if ($type === 's') {
                    $idx = (int) ((string) $cell->v);
                    $value = $sharedStrings[$idx] ?? '';
                } elseif ($type === 'inlineStr') {
                    if (isset($cell->is->t)) {
                        $value = (string) $cell->is->t;
                    } elseif (isset($cell->is->r)) {
                        foreach ($cell->is->r as $run) {
                            $value .= (string) $run->t;
                        }
                    }
                } elseif ($type === 'b') {
                    $value = ((string) $cell->v) === '1' ? 'SI' : 'NO';
                } else {
                    $value = isset($cell->v) ? (string) $cell->v : '';
                }

                $rowValues[$colIdx] = trim($value);
            }

            if ($maxCol < 0) {
                continue;
            }
            $denseRow = [];
            $hasNonEmpty = false;
            for ($i = 0; $i <= $maxCol; $i++) {
                $v = $rowValues[$i] ?? '';
                if ($v !== '') {
                    $hasNonEmpty = true;
                }
                $denseRow[] = $v;
            }
            if ($hasNonEmpty) {
                $allRows[] = $denseRow;
            }
        }
    } else {
        throw new InvalidArgumentException('Formato de archivo no compatible. Sube un archivo .xlsx (Excel) o .csv.');
    }

    if (empty($allRows)) {
        throw new RuntimeException('El archivo está vacío o no contiene filas con datos.');
    }

    $headers = array_shift($allRows);
    $normalizedHeaders = array_map('excel_normalizar_cabecera', $headers);

    return [
        'headers' => $headers,
        'normalized_headers' => $normalizedHeaders,
        'rows' => $allRows,
    ];
}
