<?php

declare(strict_types=1);

namespace WorkBC\AdminV2\Support;

use ZipArchive;

/**
 * Small single-sheet .xlsx writer (inline strings, numbers, bold rows, column widths).
 * Rows are streamed to a temp file so a million-row export does not have to fit in memory.
 */
final class XlsxWriter
{
    /** @var resource */
    private $sheet;
    private string $sheetPath;
    private int $row = 0;

    /** @param list<float|int> $columnWidths in characters */
    public function __construct(private readonly string $sheetName = 'Sheet1', array $columnWidths = [])
    {
        $this->sheetPath = (string) tempnam(sys_get_temp_dir(), 'xlsx');
        $handle = fopen($this->sheetPath, 'wb');
        if ($handle === false) {
            throw new \RuntimeException('Could not create a temporary file for the spreadsheet');
        }
        $this->sheet = $handle;
        fwrite($this->sheet, '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            . '<worksheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main">');
        if ($columnWidths !== []) {
            fwrite($this->sheet, '<cols>');
            foreach ($columnWidths as $index => $width) {
                $n = $index + 1;
                fwrite($this->sheet, "<col min=\"{$n}\" max=\"{$n}\" width=\"{$width}\" customWidth=\"1\"/>");
            }
            fwrite($this->sheet, '</cols>');
        }
        fwrite($this->sheet, '<sheetData>');
    }

    /** @param list<mixed> $cells ints/floats become numeric cells, everything else text */
    public function addRow(array $cells, bool $bold = false): void
    {
        $this->row++;
        $xml = "<row r=\"{$this->row}\">";
        $style = $bold ? ' s="1"' : '';
        foreach (array_values($cells) as $index => $value) {
            if ($value === null || $value === '') {
                continue;
            }
            $ref = self::columnLetters($index) . $this->row;
            if (is_int($value) || is_float($value)) {
                $xml .= "<c r=\"{$ref}\"{$style}><v>{$value}</v></c>";
            } else {
                $text = htmlspecialchars(self::stripControlChars((string) $value), ENT_XML1 | ENT_QUOTES, 'UTF-8');
                $xml .= "<c r=\"{$ref}\"{$style} t=\"inlineStr\"><is><t xml:space=\"preserve\">{$text}</t></is></c>";
            }
        }
        fwrite($this->sheet, $xml . '</row>');
    }

    /** Finishes the workbook and returns the path of the .xlsx file (caller deletes it). */
    public function save(): string
    {
        fwrite($this->sheet, '</sheetData></worksheet>');
        fclose($this->sheet);

        $path = (string) tempnam(sys_get_temp_dir(), 'xlsx');
        $zip = new ZipArchive();
        if ($zip->open($path, ZipArchive::OVERWRITE) !== true) {
            throw new \RuntimeException('Could not create the spreadsheet archive');
        }
        $name = htmlspecialchars(mb_substr(preg_replace('#[\[\]:*?/\\\\]#', ' ', $this->sheetName) ?? 'Sheet1', 0, 31), ENT_XML1 | ENT_QUOTES);
        $zip->addFromString('[Content_Types].xml', '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            . '<Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types">'
            . '<Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/>'
            . '<Default Extension="xml" ContentType="application/xml"/>'
            . '<Override PartName="/xl/workbook.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.sheet.main+xml"/>'
            . '<Override PartName="/xl/worksheets/sheet1.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.worksheet+xml"/>'
            . '<Override PartName="/xl/styles.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.styles+xml"/>'
            . '</Types>');
        $zip->addFromString('_rels/.rels', '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            . '<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">'
            . '<Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/officeDocument" Target="xl/workbook.xml"/>'
            . '</Relationships>');
        $zip->addFromString('xl/workbook.xml', '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            . '<workbook xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main" xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships">'
            . "<sheets><sheet name=\"{$name}\" sheetId=\"1\" r:id=\"rId1\"/></sheets></workbook>");
        $zip->addFromString('xl/_rels/workbook.xml.rels', '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            . '<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">'
            . '<Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/worksheet" Target="worksheets/sheet1.xml"/>'
            . '<Relationship Id="rId2" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/styles" Target="styles.xml"/>'
            . '</Relationships>');
        $zip->addFromString('xl/styles.xml', '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            . '<styleSheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main">'
            . '<fonts count="2"><font><sz val="11"/><name val="Calibri"/></font><font><b/><sz val="11"/><name val="Calibri"/></font></fonts>'
            . '<fills count="2"><fill><patternFill patternType="none"/></fill><fill><patternFill patternType="gray125"/></fill></fills>'
            . '<borders count="1"><border><left/><right/><top/><bottom/><diagonal/></border></borders>'
            . '<cellStyleXfs count="1"><xf numFmtId="0" fontId="0" fillId="0" borderId="0"/></cellStyleXfs>'
            . '<cellXfs count="2"><xf numFmtId="0" fontId="0" fillId="0" borderId="0" xfId="0"/>'
            . '<xf numFmtId="0" fontId="1" fillId="0" borderId="0" xfId="0" applyFont="1"/></cellXfs>'
            . '</styleSheet>');
        $zip->addFile($this->sheetPath, 'xl/worksheets/sheet1.xml');
        $zip->close();
        @unlink($this->sheetPath);

        return $path;
    }

    public static function columnLetters(int $index): string
    {
        $letters = '';
        for ($n = $index + 1; $n > 0; $n = intdiv($n - 1, 26)) {
            $letters = chr(65 + ($n - 1) % 26) . $letters;
        }

        return $letters;
    }

    private static function stripControlChars(string $text): string
    {
        return preg_replace('/[^\x{9}\x{A}\x{D}\x{20}-\x{D7FF}\x{E000}-\x{FFFD}\x{10000}-\x{10FFFF}]/u', '', $text) ?? '';
    }
}
