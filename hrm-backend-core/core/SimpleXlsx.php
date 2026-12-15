<?php

class SimpleXlsx {
    /**
     * Converts 0-based column index to Excel column letters (0 -> A, 25 -> Z, 26 -> AA).
     */
    public static function colLetter(int $index): string {
        $letter = '';
        $num = $index + 1;
        while ($num > 0) {
            $mod = ($num - 1) % 26;
            $letter = chr(65 + $mod) . $letter;
            $num = intdiv($num - 1, 26);
        }
        return $letter;
    }

    /**
     * Converts Excel column letters (e.g. "AA") to 0-based index (26).
     */
    public static function colIndexFromLetter(string $letters): int {
        $letters = strtoupper($letters);
        $index = 0;
        $len = strlen($letters);
        for ($i = 0; $i < $len; $i++) {
            $index = $index * 26 + (ord($letters[$i]) - 64);
        }
        return $index - 1;
    }

    /**
     * Parses a cell reference like "AB12" and returns 0-based column index.
     */
    private static function colIndexFromRef(string $ref): int {
        if (preg_match('/^([A-Z]+)[0-9]+$/i', $ref, $m)) {
            return self::colIndexFromLetter($m[1]);
        }
        return -1;
    }

    /**
     * Converts Excel serial date number (1900 date system) to Y-m-d.
     */
    public static function excelSerialToDate(float $serial): ?string {
        if ($serial < 1 || $serial > 2958465) {
            return null;
        }
        $days = (int)floor($serial);
        // Excel 1900 leap year bug: serial 60 is 1900-02-29 (non-existent)
        if ($days > 59) {
            $days -= 1;
        }
        $unix = ($days - 25568) * 86400;
        return gmdate('Y-m-d', $unix);
    }

    /**
     * Generates an .xlsx file at $outputPath.
     * $sheets = [
     *   [
     *     'name' => 'Employee_Master',
     *     'rows' => [[...], ...],
     *     'headerRowIndex' => 0, // 0-based index of header row for styling
     *     'freezeRow' => 1,      // 1-based row count to freeze (e.g. 1 freezes row 1)
     *     'freezeCol' => 0,      // 1-based col count to freeze
     *     'colWidths' => [18, 20, ...],
     *     'hidden' => false,
     *     'validations' => [
     *        ['sqref' => 'E2:E1000', 'formula1' => '"Male,Female,Other"'],
     *     ]
     *   ]
     * ]
     */
    public static function writeFile(string $outputPath, array $sheets): void {
        if (!class_exists('ZipArchive')) {
            throw new RuntimeException('PHP ZipArchive extension is required to generate Excel files.');
        }

        $zip = new ZipArchive();
        if ($zip->open($outputPath, ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) {
            throw new RuntimeException('Unable to create temporary XLSX file.');
        }

        // [Content_Types].xml
        $ct = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>' . "\n";
        $ct .= '<Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types">';
        $ct .= '<Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/>';
        $ct .= '<Default Extension="xml" ContentType="application/xml"/>';
        $ct .= '<Override PartName="/xl/workbook.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.sheet.main+xml"/>';
        $ct .= '<Override PartName="/xl/styles.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.styles+xml"/>';
        foreach ($sheets as $idx => $_sheet) {
            $n = $idx + 1;
            $ct .= "<Override PartName=\"/xl/worksheets/sheet{$n}.xml\" ContentType=\"application/vnd.openxmlformats-officedocument.spreadsheetml.worksheet+xml\"/>";
        }
        $ct .= '</Types>';
        $zip->addFromString('[Content_Types].xml', $ct);

        // _rels/.rels
        $rels = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>' . "\n";
        $rels .= '<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">';
        $rels .= '<Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/officeDocument" Target="xl/workbook.xml"/>';
        $rels .= '</Relationships>';
        $zip->addFromString('_rels/.rels', $rels);

        // xl/_rels/workbook.xml.rels
        $wbRels = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>' . "\n";
        $wbRels .= '<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">';
        foreach ($sheets as $idx => $_sheet) {
            $n = $idx + 1;
            $wbRels .= "<Relationship Id=\"rId{$n}\" Type=\"http://schemas.openxmlformats.org/officeDocument/2006/relationships/worksheet\" Target=\"worksheets/sheet{$n}.xml\"/>";
        }
        $styleRId = count($sheets) + 1;
        $wbRels .= "<Relationship Id=\"rId{$styleRId}\" Type=\"http://schemas.openxmlformats.org/officeDocument/2006/relationships/styles\" Target=\"styles.xml\"/>";
        $wbRels .= '</Relationships>';
        $zip->addFromString('xl/_rels/workbook.xml.rels', $wbRels);

        // xl/workbook.xml
        $wb = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>' . "\n";
        $wb .= '<workbook xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main" xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships">';
        $wb .= '<sheets>';
        foreach ($sheets as $idx => $sheet) {
            $n = $idx + 1;
            $name = htmlspecialchars((string)$sheet['name'], ENT_XML1, 'UTF-8');
            $state = !empty($sheet['hidden']) ? ' state="hidden"' : '';
            $wb .= "<sheet name=\"{$name}\" sheetId=\"{$n}\"{$state} r:id=\"rId{$n}\"/>";
        }
        $wb .= '</sheets></workbook>';
        $zip->addFromString('xl/workbook.xml', $wb);

        // xl/styles.xml
        // Styles:
        // 0: default
        // 1: Navy Header (#12345A fill, white bold text, border)
        // 2: Subheader / Section title (#E6F6F5 fill, #12345A bold text)
        // 3: Normal cell with wrapText + top align (for Instructions)
        // 4: Sample data cell with thin border
        // 5: Required Header (#0F2B4B fill, white bold text)
        $styles = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>' . "\n";
        $styles .= '<styleSheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main">';
        $styles .= '<fonts count="4">';
        $styles .= '<font><sz val="10"/><name val="Calibri"/><color rgb="FF18324B"/></font>';
        $styles .= '<font><b/><sz val="10"/><name val="Calibri"/><color rgb="FFFFFFFF"/></font>';
        $styles .= '<font><b/><sz val="11"/><name val="Calibri"/><color rgb="FF12345A"/></font>';
        $styles .= '<font><b/><sz val="10"/><name val="Calibri"/><color rgb="FF12345A"/></font>';
        $styles .= '</fonts>';
        $styles .= '<fills count="5">';
        $styles .= '<fill><patternFill patternType="none"/></fill>';
        $styles .= '<fill><patternFill patternType="gray125"/></fill>';
        $styles .= '<fill><patternFill patternType="solid"><fgColor rgb="FF12345A"/></patternFill></fill>';
        $styles .= '<fill><patternFill patternType="solid"><fgColor rgb="FFE6F6F5"/></patternFill></fill>';
        $styles .= '<fill><patternFill patternType="solid"><fgColor rgb="FF0FA6A6"/></patternFill></fill>';
        $styles .= '</fills>';
        $styles .= '<borders count="2">';
        $styles .= '<border><left/><right/><top/><bottom/><diagonal/></border>';
        $styles .= '<border><left style="thin"><color rgb="FFDCE6EC"/></left><right style="thin"><color rgb="FFDCE6EC"/></right><top style="thin"><color rgb="FFDCE6EC"/></top><bottom style="thin"><color rgb="FFDCE6EC"/></bottom><diagonal/></border>';
        $styles .= '</borders>';
        $styles .= '<cellStyleXfs count="1"><xf numFmtId="0" fontId="0" fillId="0" borderId="0"/></cellStyleXfs>';
        $styles .= '<cellXfs count="6">';
        $styles .= '<xf numFmtId="0" fontId="0" fillId="0" borderId="0" xfId="0"/>'; // 0: default
        $styles .= '<xf numFmtId="0" fontId="1" fillId="2" borderId="1" xfId="0" applyFont="1" applyFill="1" applyBorder="1" applyAlignment="1"><alignment horizontal="left" vertical="center" wrapText="1"/></xf>'; // 1: Navy header
        $styles .= '<xf numFmtId="0" fontId="2" fillId="3" borderId="1" xfId="0" applyFont="1" applyFill="1" applyBorder="1" applyAlignment="1"><alignment horizontal="left" vertical="center" wrapText="1"/></xf>'; // 2: Light teal subheader
        $styles .= '<xf numFmtId="0" fontId="0" fillId="0" borderId="1" xfId="0" applyBorder="1" applyAlignment="1"><alignment horizontal="left" vertical="top" wrapText="1"/></xf>'; // 3: Wrap text
        $styles .= '<xf numFmtId="0" fontId="0" fillId="0" borderId="1" xfId="0" applyBorder="1" applyAlignment="1"><alignment horizontal="left" vertical="center"/></xf>'; // 4: Bordered cell
        $styles .= '<xf numFmtId="0" fontId="1" fillId="4" borderId="1" xfId="0" applyFont="1" applyFill="1" applyBorder="1" applyAlignment="1"><alignment horizontal="left" vertical="center" wrapText="1"/></xf>'; // 5: Teal header
        $styles .= '</cellXfs>';
        $styles .= '</styleSheet>';
        $zip->addFromString('xl/styles.xml', $styles);

        // Worksheets
        foreach ($sheets as $idx => $sheet) {
            $n = $idx + 1;
            $xml = self::buildWorksheetXml($sheet);
            $zip->addFromString("xl/worksheets/sheet{$n}.xml", $xml);
        }

        $zip->close();
    }

    private static function buildWorksheetXml(array $sheet): string {
        $rows = $sheet['rows'] ?? [];
        $headerRowIndex = $sheet['headerRowIndex'] ?? 0;
        $freezeRow = (int)($sheet['freezeRow'] ?? 0);
        $freezeCol = (int)($sheet['freezeCol'] ?? 0);
        $colWidths = $sheet['colWidths'] ?? [];
        $validations = $sheet['validations'] ?? [];
        $rowStyles = $sheet['rowStyles'] ?? [];

        $w = new XMLWriter();
        $w->openMemory();
        $w->startDocument('1.0', 'UTF-8', 'yes');
        $w->startElement('worksheet');
        $w->writeAttribute('xmlns', 'http://schemas.openxmlformats.org/spreadsheetml/2006/main');

        // Sheet views (freeze panes)
        $w->startElement('sheetViews');
        $w->startElement('sheetView');
        $w->writeAttribute('workbookViewId', '0');
        if ($freezeRow > 0 || $freezeCol > 0) {
            $w->startElement('pane');
            if ($freezeCol > 0) {
                $w->writeAttribute('xSplit', (string)$freezeCol);
            }
            if ($freezeRow > 0) {
                $w->writeAttribute('ySplit', (string)$freezeRow);
            }
            $topLeft = self::colLetter($freezeCol) . ($freezeRow + 1);
            $w->writeAttribute('topLeftCell', $topLeft);
            $w->writeAttribute('activePane', ($freezeRow > 0 && $freezeCol > 0) ? 'bottomRight' : ($freezeRow > 0 ? 'bottomLeft' : 'topRight'));
            $w->writeAttribute('state', 'frozen');
            $w->endElement();
        }
        $w->endElement();
        $w->endElement();

        // Column widths
        if (!empty($colWidths)) {
            $w->startElement('cols');
            foreach ($colWidths as $cIdx => $width) {
                $colNum = $cIdx + 1;
                $w->startElement('col');
                $w->writeAttribute('min', (string)$colNum);
                $w->writeAttribute('max', (string)$colNum);
                $w->writeAttribute('width', (string)$width);
                $w->writeAttribute('customWidth', '1');
                $w->endElement();
            }
            $w->endElement();
        }

        // Sheet data
        $w->startElement('sheetData');
        foreach ($rows as $rIdx => $row) {
            $rowNum = $rIdx + 1;
            $w->startElement('row');
            $w->writeAttribute('r', (string)$rowNum);
            if ($rIdx === $headerRowIndex) {
                $w->writeAttribute('ht', '26');
                $w->writeAttribute('customHeight', '1');
            }
            foreach ($row as $cIdx => $val) {
                $ref = self::colLetter((int)$cIdx) . $rowNum;
                $styleIdx = $rowStyles[$rIdx] ?? ($rIdx === $headerRowIndex ? 1 : 4);
                if (is_array($val) && array_key_exists('v', $val)) {
                    $cellVal = (string)$val['v'];
                    if (isset($val['s'])) {
                        $styleIdx = (int)$val['s'];
                    }
                } else {
                    $cellVal = $val === null ? '' : (string)$val;
                }

                $w->startElement('c');
                $w->writeAttribute('r', $ref);
                $w->writeAttribute('s', (string)$styleIdx);
                $w->writeAttribute('t', 'inlineStr');
                $w->startElement('is');
                $w->startElement('t');
                if ($cellVal !== '' && ($cellVal[0] === ' ' || $cellVal[strlen($cellVal) - 1] === ' ' || strpos($cellVal, "\n") !== false)) {
                    $w->writeAttribute('xml:space', 'preserve');
                }
                $w->text($cellVal);
                $w->endElement(); // t
                $w->endElement(); // is
                $w->endElement(); // c
            }
            $w->endElement(); // row
        }
        $w->endElement(); // sheetData

        // Data validations (Excel dropdowns)
        if (!empty($validations)) {
            $w->startElement('dataValidations');
            $w->writeAttribute('count', (string)count($validations));
            foreach ($validations as $v) {
                $w->startElement('dataValidation');
                $w->writeAttribute('type', 'list');
                $w->writeAttribute('allowBlank', '1');
                $w->writeAttribute('showInputMessage', '1');
                $w->writeAttribute('showErrorMessage', '1');
                $w->writeAttribute('errorStyle', 'warning');
                $w->writeAttribute('sqref', $v['sqref']);
                $w->startElement('formula1');
                $w->text($v['formula1']);
                $w->endElement();
                $w->endElement();
            }
            $w->endElement();
        }

        $w->endElement(); // worksheet
        $w->endDocument();
        return $w->outputMemory();
    }

    /**
     * Parses an .xlsx file safely and returns rows from the preferred sheet.
     * Returns ['sheetName' => string, 'rows' => array<int, array<int, string>>].
     */
    public static function readFile(string $filePath, array $preferredSheets = ['Employee_Master', 'Employee Master']): array {
        if (!file_exists($filePath)) {
            throw new RuntimeException('Uploaded Excel file not found.');
        }

        $fh = @fopen($filePath, 'rb');
        $magic = $fh ? fread($fh, 4) : '';
        if ($fh) {
            fclose($fh);
        }
        if ($magic !== "PK\x03\x04") {
            throw new RuntimeException('Invalid Excel file format. Please upload a valid .xlsx workbook.');
        }

        $zip = new ZipArchive();
        if ($zip->open($filePath) !== true) {
            throw new RuntimeException('Unable to open .xlsx archive. File may be corrupted.');
        }

        try {
            $workbookXmlStr = $zip->getFromName('xl/workbook.xml');
            $relsXmlStr = $zip->getFromName('xl/_rels/workbook.xml.rels');
            if ($workbookXmlStr === false || $relsXmlStr === false) {
                throw new RuntimeException('Invalid .xlsx structure: missing workbook metadata.');
            }

            $wbXml = self::parseXmlSafely($workbookXmlStr);
            $relsXml = self::parseXmlSafely($relsXmlStr);

            $relMap = [];
            foreach ($relsXml->Relationship as $rel) {
                $relMap[(string)$rel['Id']] = (string)$rel['Target'];
            }

            $sheets = [];
            $nsR = 'http://schemas.openxmlformats.org/officeDocument/2006/relationships';
            foreach ($wbXml->sheets->sheet as $sheetNode) {
                $name = (string)$sheetNode['name'];
                $rAttrs = $sheetNode->attributes($nsR);
                $rId = (string)$rAttrs['id'];
                $target = $relMap[$rId] ?? '';
                $target = ltrim($target, '/');
                if (strpos($target, 'xl/') !== 0) {
                    $target = 'xl/' . $target;
                }
                $sheets[] = ['name' => $name, 'path' => $target];
            }

            if (empty($sheets)) {
                throw new RuntimeException('Excel workbook contains no worksheets.');
            }

            $selectedSheet = $sheets[0];
            foreach ($preferredSheets as $pref) {
                foreach ($sheets as $s) {
                    if (strcasecmp(trim($s['name']), $pref) === 0) {
                        $selectedSheet = $s;
                        break 2;
                    }
                }
            }

            // Shared strings
            $sharedStrings = [];
            $ssXmlStr = $zip->getFromName('xl/sharedStrings.xml');
            if ($ssXmlStr !== false) {
                $ssXml = self::parseXmlSafely($ssXmlStr);
                foreach ($ssXml->si as $si) {
                    if (isset($si->t)) {
                        $sharedStrings[] = (string)$si->t;
                    } elseif (isset($si->r)) {
                        $text = '';
                        foreach ($si->r as $run) {
                            $text .= (string)$run->t;
                        }
                        $sharedStrings[] = $text;
                    } else {
                        $sharedStrings[] = '';
                    }
                }
            }

            // Date style detection from styles.xml
            $dateNumFmtIds = [14, 15, 16, 17, 22, 45, 46, 47];
            $customDateFmtIds = [];
            $dateStyleIndexes = [];
            $stylesXmlStr = $zip->getFromName('xl/styles.xml');
            if ($stylesXmlStr !== false) {
                $stylesXml = self::parseXmlSafely($stylesXmlStr);
                if (isset($stylesXml->numFmts->numFmt)) {
                    foreach ($stylesXml->numFmts->numFmt as $nf) {
                        $id = (int)$nf['numFmtId'];
                        $code = strtolower((string)$nf['formatCode']);
                        if (preg_match('/[ymd]/', str_replace(['"','\\'], '', $code))) {
                            $customDateFmtIds[] = $id;
                        }
                    }
                }
                if (isset($stylesXml->cellXfs->xf)) {
                    $xfIdx = 0;
                    foreach ($stylesXml->cellXfs->xf as $xf) {
                        $nfId = (int)$xf['numFmtId'];
                        if (in_array($nfId, $dateNumFmtIds, true) || in_array($nfId, $customDateFmtIds, true)) {
                            $dateStyleIndexes[$xfIdx] = true;
                        }
                        $xfIdx++;
                    }
                }
            }

            $sheetXmlStr = $zip->getFromName($selectedSheet['path']);
            if ($sheetXmlStr === false) {
                throw new RuntimeException('Unable to read worksheet XML from workbook.');
            }
            $sheetXml = self::parseXmlSafely($sheetXmlStr);

            $rows = [];
            if (isset($sheetXml->sheetData->row)) {
                foreach ($sheetXml->sheetData->row as $rowNode) {
                    $rowNum = (int)$rowNode['r'];
                    $rowCells = [];
                    $fallbackCol = 0;
                    foreach ($rowNode->c as $c) {
                        $ref = (string)$c['r'];
                        $colIdx = $ref !== '' ? self::colIndexFromRef($ref) : $fallbackCol;
                        if ($colIdx < 0) {
                            $colIdx = $fallbackCol;
                        }
                        $fallbackCol = $colIdx + 1;

                        $type = (string)$c['t'];
                        $styleIdx = isset($c['s']) ? (int)$c['s'] : 0;
                        $value = '';

                        if ($type === 's') {
                            $ssIdx = (int)$c->v;
                            $value = $sharedStrings[$ssIdx] ?? '';
                        } elseif ($type === 'inlineStr') {
                            if (isset($c->is->t)) {
                                $value = (string)$c->is->t;
                            } elseif (isset($c->is->r)) {
                                foreach ($c->is->r as $run) {
                                    $value .= (string)$run->t;
                                }
                            }
                        } elseif ($type === 'b') {
                            $value = ((string)$c->v === '1') ? 'TRUE' : 'FALSE';
                        } elseif ($type === 'str' || $type === 'e') {
                            $value = (string)$c->v;
                        } else {
                            // Numeric or date
                            $raw = (string)$c->v;
                            if ($raw !== '' && isset($dateStyleIndexes[$styleIdx]) && is_numeric($raw)) {
                                $converted = self::excelSerialToDate((float)$raw);
                                $value = $converted ?? $raw;
                            } else {
                                $value = $raw;
                            }
                        }

                        $rowCells[$colIdx] = trim($value);
                    }
                    if (!empty($rowCells)) {
                        $maxCol = max(array_keys($rowCells));
                        $dense = [];
                        for ($i = 0; $i <= $maxCol; $i++) {
                            $dense[$i] = $rowCells[$i] ?? '';
                        }
                        $rows[$rowNum] = $dense;
                    }
                }
            }

            return [
                'sheetName' => $selectedSheet['name'],
                'rows' => $rows, // 1-based Excel row numbers as keys!
            ];
        } finally {
            $zip->close();
        }
    }

    private static function parseXmlSafely(string $xmlString): SimpleXMLElement {
        // Reject DOCTYPE / ENTITY declarations to prevent XXE
        if (stripos($xmlString, '<!DOCTYPE') !== false || stripos($xmlString, '<!ENTITY') !== false) {
            throw new RuntimeException('Unsafe XML content detected in Excel file.');
        }
        $prev = libxml_use_internal_errors(true);
        $xml = simplexml_load_string($xmlString, 'SimpleXMLElement', LIBXML_NONET | LIBXML_NOCDATA);
        libxml_clear_errors();
        libxml_use_internal_errors($prev);
        if ($xml === false) {
            throw new RuntimeException('Malformed XML inside Excel file.');
        }
        return $xml;
    }
}
