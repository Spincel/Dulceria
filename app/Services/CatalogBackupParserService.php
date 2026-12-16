<?php

namespace App\Services;

use Illuminate\Support\Facades\Process;
use Illuminate\Support\Str;
use PhpOffice\PhpSpreadsheet\IOFactory;
use RuntimeException;
use ZipArchive;

class CatalogBackupParserService
{
    /**
     * Inspecciona un archivo subido (CSV, Excel, Access MDB/ACCDB, ZIP o SQL)
     * y extrae las tablas disponibles más la vista previa de la tabla principal.
     *
     * @return array<string, mixed>
     */
    public function inspectFile(string $fullPath, string $originalName, ?string $requestedTable = null): array
    {
        $ext = strtolower(pathinfo($originalName, PATHINFO_EXTENSION));

        if ($ext === 'zip') {
            return $this->inspectZip($fullPath, $requestedTable);
        }

        if (in_array($ext, ['mdb', 'accdb'], true)) {
            return $this->inspectAccess($fullPath, $requestedTable);
        }

        if (in_array($ext, ['xlsx', 'xls'], true)) {
            return $this->inspectExcel($fullPath, $requestedTable);
        }

        if ($ext === 'sql') {
            return $this->inspectSql($fullPath, $requestedTable);
        }

        $parsed = $this->parseCsvFile($fullPath, 8);

        return [
            'format' => 'csv',
            'delimiter' => $parsed['delimiter'],
            'tables' => [],
            'selected_table' => '',
            'headers' => $parsed['headers'],
            'sample_rows' => $parsed['rows'],
            'suggested_mapping' => $this->guessMapping($parsed['headers']),
        ];
    }

    /**
     * Extrae todas las filas de la tabla seleccionada para ejecutar la importación definitiva.
     *
     * @return array{headers: array<int, string>, rows: array<int, array<int, string>>}
     */
    public function extractAllRows(string $fullPath, string $originalName, ?string $selectedTable = null): array
    {
        $ext = strtolower(pathinfo($originalName, PATHINFO_EXTENSION));

        if ($ext === 'zip') {
            return $this->extractZipRows($fullPath, $selectedTable);
        }

        if (in_array($ext, ['mdb', 'accdb'], true)) {
            return $this->extractAccessTableRows($fullPath, (string) $selectedTable);
        }

        if (in_array($ext, ['xlsx', 'xls'], true)) {
            return $this->extractExcelRows($fullPath, $selectedTable);
        }

        if ($ext === 'sql') {
            return $this->extractSqlRows($fullPath, $selectedTable);
        }

        $parsed = $this->parseCsvFile($fullPath);

        return [
            'headers' => $parsed['headers'],
            'rows' => $parsed['rows'],
        ];
    }

    private function inspectAccess(string $fullPath, ?string $requestedTable = null): array
    {
        $tables = $this->listAccessTables($fullPath);
        if (empty($tables)) {
            throw new RuntimeException('No se encontraron tablas legibles dentro del archivo Access (.mdb/.accdb).');
        }

        $selected = ($requestedTable && in_array($requestedTable, $tables, true))
            ? $requestedTable
            : $this->pickBestProductTable($tables);

        $data = $this->extractAccessTableRows($fullPath, $selected, 8);

        return [
            'format' => 'access',
            'delimiter' => 'MDB',
            'tables' => $tables,
            'selected_table' => $selected,
            'headers' => $data['headers'],
            'sample_rows' => $data['rows'],
            'suggested_mapping' => $this->guessMapping($data['headers']),
        ];
    }

    /**
     * @return array<int, string>
     */
    private function listAccessTables(string $fullPath): array
    {
        $res = Process::run(['mdb-tables', '-1', $fullPath]);
        if (! $res->successful()) {
            throw new RuntimeException('Error leyendo archivo Access: '.$res->errorOutput());
        }

        $lines = preg_split("/\r\n|\n|\r/", trim($res->output())) ?: [];
        $tables = array_values(array_filter(array_map('trim', $lines), fn ($t) => $t !== '' && ! str_starts_with($t, 'MSys')));

        usort($tables, fn ($a, $b) => $this->tablePriorityScore($b) <=> $this->tablePriorityScore($a));

        return $tables;
    }

    /**
     * @return array{headers: array<int, string>, rows: array<int, array<int, string>>}
     */
    private function extractAccessTableRows(string $fullPath, string $tableName, ?int $limit = null): array
    {
        $res = Process::run(['mdb-export', $fullPath, $tableName]);
        if (! $res->successful()) {
            throw new RuntimeException("No se pudo exportar la tabla {$tableName}: ".$res->errorOutput());
        }

        return $this->parseCsvString($res->output(), ',', $limit);
    }

    private function inspectExcel(string $fullPath, ?string $requestedSheet = null): array
    {
        $spreadsheet = IOFactory::load($fullPath);
        $sheets = $spreadsheet->getSheetNames();
        $selected = ($requestedSheet && in_array($requestedSheet, $sheets, true))
            ? $requestedSheet
            : $this->pickBestProductTable($sheets);

        $data = $this->sheetToRows($spreadsheet->getSheetByName($selected), 8);

        return [
            'format' => 'excel',
            'delimiter' => 'EXCEL',
            'tables' => count($sheets) > 1 ? $sheets : [],
            'selected_table' => $selected,
            'headers' => $data['headers'],
            'sample_rows' => $data['rows'],
            'suggested_mapping' => $this->guessMapping($data['headers']),
        ];
    }

    private function extractExcelRows(string $fullPath, ?string $selectedSheet = null): array
    {
        $spreadsheet = IOFactory::load($fullPath);
        $sheets = $spreadsheet->getSheetNames();
        $sheetName = ($selectedSheet && in_array($selectedSheet, $sheets, true))
            ? $selectedSheet
            : $this->pickBestProductTable($sheets);

        return $this->sheetToRows($spreadsheet->getSheetByName($sheetName));
    }

    /**
     * @return array{headers: array<int, string>, rows: array<int, array<int, string>>}
     */
    private function sheetToRows($sheet, ?int $limit = null): array
    {
        if (! $sheet) {
            return ['headers' => [], 'rows' => []];
        }

        $raw = $sheet->toArray('', true, true, false);
        $headers = [];
        $rows = [];

        foreach ($raw as $idx => $row) {
            $cleaned = array_map(fn ($v) => trim((string) $v), $row);
            if ($idx === 0) {
                $headers = $cleaned;
                continue;
            }
            if (count(array_filter($cleaned, fn ($v) => $v !== '')) === 0) {
                continue;
            }
            $rows[] = $cleaned;
            if ($limit !== null && count($rows) >= $limit) {
                break;
            }
        }

        return ['headers' => $headers, 'rows' => $rows];
    }

    private function inspectZip(string $fullPath, ?string $requestedKey = null): array
    {
        $zip = new ZipArchive();
        if ($zip->open($fullPath) !== true) {
            throw new RuntimeException('No se pudo abrir el respaldo .zip.');
        }

        $candidates = [];
        $tempDir = sys_get_temp_dir().'/dulceria_zip_'.md5($fullPath);
        if (! is_dir($tempDir)) {
            mkdir($tempDir, 0777, true);
        }

        for ($i = 0; $i < $zip->numFiles; $i++) {
            $entry = $zip->getNameIndex($i);
            if (! $entry || str_ends_with($entry, '/')) {
                continue;
            }
            $ext = strtolower(pathinfo($entry, PATHINFO_EXTENSION));
            if (! in_array($ext, ['mdb', 'accdb', 'xlsx', 'xls', 'csv', 'txt', 'sql'], true)) {
                continue;
            }

            $extractedPath = $tempDir.'/'.basename($entry);
            copy("zip://{$fullPath}#{$entry}", $extractedPath);

            if (in_array($ext, ['mdb', 'accdb'], true)) {
                foreach ($this->listAccessTables($extractedPath) as $tbl) {
                    $candidates[] = basename($entry).'::'.$tbl;
                }
            } else {
                $candidates[] = basename($entry);
            }
        }
        $zip->close();

        if (empty($candidates)) {
            throw new RuntimeException('El archivo .zip no contiene archivos .mdb, .accdb, .xlsx, .xls, .csv o .sql compatibles.');
        }

        usort($candidates, fn ($a, $b) => $this->tablePriorityScore($b) <=> $this->tablePriorityScore($a));
        $selected = ($requestedKey && in_array($requestedKey, $candidates, true)) ? $requestedKey : $candidates[0];
        $data = $this->extractZipSelection($tempDir, $selected, 8);

        return [
            'format' => 'zip',
            'delimiter' => 'ZIP',
            'tables' => $candidates,
            'selected_table' => $selected,
            'headers' => $data['headers'],
            'sample_rows' => $data['rows'],
            'suggested_mapping' => $this->guessMapping($data['headers']),
        ];
    }

    private function extractZipRows(string $fullPath, ?string $selectedKey = null): array
    {
        $tempDir = sys_get_temp_dir().'/dulceria_zip_'.md5($fullPath);
        if (! is_dir($tempDir)) {
            $this->inspectZip($fullPath, $selectedKey);
        }

        if (! $selectedKey) {
            $files = glob($tempDir.'/*') ?: [];
            $selectedKey = $files ? basename($files[0]) : '';
        }

        return $this->extractZipSelection($tempDir, (string) $selectedKey);
    }

    private function extractZipSelection(string $tempDir, string $selection, ?int $limit = null): array
    {
        if (str_contains($selection, '::')) {
            [$file, $table] = explode('::', $selection, 2);

            return $this->extractAccessTableRows($tempDir.'/'.$file, $table, $limit);
        }

        $targetFile = $tempDir.'/'.$selection;
        $ext = strtolower(pathinfo($targetFile, PATHINFO_EXTENSION));

        if (in_array($ext, ['xlsx', 'xls'], true)) {
            $spreadsheet = IOFactory::load($targetFile);

            return $this->sheetToRows($spreadsheet->getActiveSheet(), $limit);
        }

        if ($ext === 'sql') {
            return $this->extractSqlRows($targetFile, null, $limit);
        }

        $parsed = $this->parseCsvFile($targetFile, $limit);

        return ['headers' => $parsed['headers'], 'rows' => $parsed['rows']];
    }

    private function inspectSql(string $fullPath, ?string $requestedTable = null): array
    {
        $tablesData = $this->parseSqlInserts($fullPath);
        $tables = array_keys($tablesData);
        if (empty($tables)) {
            throw new RuntimeException('No se encontraron sentencias INSERT INTO con datos en el archivo .sql.');
        }

        usort($tables, fn ($a, $b) => $this->tablePriorityScore($b) <=> $this->tablePriorityScore($a));
        $selected = ($requestedTable && isset($tablesData[$requestedTable])) ? $requestedTable : $tables[0];
        $tableData = $tablesData[$selected];

        return [
            'format' => 'sql',
            'delimiter' => 'SQL',
            'tables' => $tables,
            'selected_table' => $selected,
            'headers' => $tableData['headers'],
            'sample_rows' => array_slice($tableData['rows'], 0, 8),
            'suggested_mapping' => $this->guessMapping($tableData['headers']),
        ];
    }

    private function extractSqlRows(string $fullPath, ?string $selectedTable = null, ?int $limit = null): array
    {
        $tablesData = $this->parseSqlInserts($fullPath);
        $tables = array_keys($tablesData);
        if (empty($tables)) {
            return ['headers' => [], 'rows' => []];
        }

        $target = ($selectedTable && isset($tablesData[$selectedTable])) ? $selectedTable : $tables[0];
        $data = $tablesData[$target];

        return [
            'headers' => $data['headers'],
            'rows' => $limit !== null ? array_slice($data['rows'], 0, $limit) : $data['rows'],
        ];
    }

    /**
     * @return array<string, array{headers: array<int, string>, rows: array<int, array<int, string>>}>
     */
    private function parseSqlInserts(string $fullPath): array
    {
        $sql = file_get_contents($fullPath) ?: '';
        $result = [];

        preg_match_all(
            '/INSERT\s+INTO\s+[`\["]?([A-Za-z0-9_.\-]+)[`\]"]?\s*\(([^)]+)\)\s*VALUES\s*(.+?);/is',
            $sql,
            $matches,
            PREG_SET_ORDER
        );

        foreach ($matches as $m) {
            $table = trim($m[1]);
            $headers = array_map(
                fn ($col) => trim($col, " \t\n\r`[]\""),
                explode(',', $m[2])
            );

            if (! isset($result[$table])) {
                $result[$table] = ['headers' => $headers, 'rows' => []];
            }

            // Separar tuplas (...), (...)
            preg_match_all('/\(([^()]+)\)/', $m[3], $tupleMatches);
            foreach ($tupleMatches[1] as $tupleStr) {
                $values = str_getcsv($tupleStr, ',', "'");
                $result[$table]['rows'][] = array_map(fn ($v) => trim((string) $v, " '\" \t\n\r"), $values);
            }
        }

        return $result;
    }

    /**
     * @return array{delimiter: string, headers: array<int, string>, rows: array<int, array<int, string>>}
     */
    private function parseCsvFile(string $path, ?int $limitRows = null): array
    {
        $raw = file_get_contents($path) ?: '';
        $raw = preg_replace('/^\xEF\xBB\xBF/', '', $raw) ?? $raw;
        if (! mb_check_encoding($raw, 'UTF-8')) {
            $raw = mb_convert_encoding($raw, 'UTF-8', 'Windows-1252');
        }

        $lines = preg_split("/\r\n|\n|\r/", $raw) ?: [];
        $firstLine = $lines[0] ?? '';

        $delimiters = [',', ';', "\t"];
        $bestDelimiter = ',';
        $bestCount = -1;
        foreach ($delimiters as $d) {
            $count = substr_count($firstLine, $d);
            if ($count > $bestCount) {
                $bestCount = $count;
                $bestDelimiter = $d;
            }
        }

        $parsed = $this->parseCsvString($raw, $bestDelimiter, $limitRows);

        return [
            'delimiter' => $bestDelimiter === "\t" ? 'TAB' : $bestDelimiter,
            'headers' => $parsed['headers'],
            'rows' => $parsed['rows'],
        ];
    }

    /**
     * @return array{headers: array<int, string>, rows: array<int, array<int, string>>}
     */
    private function parseCsvString(string $raw, string $delimiter = ',', ?int $limitRows = null): array
    {
        $handle = fopen('php://temp', 'r+');
        fwrite($handle, $raw);
        rewind($handle);

        $headers = [];
        $rows = [];
        $rowNum = 0;

        while (($data = fgetcsv($handle, 0, $delimiter)) !== false) {
            if ($rowNum === 0) {
                $headers = array_map(fn ($h) => trim((string) $h), $data);
            } else {
                if (count(array_filter($data, fn ($v) => trim((string) $v) !== '')) === 0) {
                    continue;
                }
                $rows[] = $data;
                if ($limitRows !== null && count($rows) >= $limitRows) {
                    break;
                }
            }
            $rowNum++;
        }
        fclose($handle);

        return ['headers' => $headers, 'rows' => $rows];
    }

    private function pickBestProductTable(array $tables): string
    {
        $sorted = $tables;
        usort($sorted, fn ($a, $b) => $this->tablePriorityScore($b) <=> $this->tablePriorityScore($a));

        return $sorted[0] ?? '';
    }

    private function tablePriorityScore(string $name): int
    {
        $n = strtolower($name);
        $score = 0;
        foreach (['articulo', 'producto', 'inventario', 'catalogo', 'mercancia', 'item'] as $kw) {
            if (str_contains($n, $kw)) {
                $score += 10;
            }
        }

        return $score;
    }

    /**
     * @param  array<int, string>  $headers
     * @return array<string, string>
     */
    public function guessMapping(array $headers): array
    {
        $patterns = [
            'sku' => ['sku', 'clave', 'codigo_interno', 'cve', 'id_articulo', 'cve_art', 'clave_articulo'],
            'barcode' => ['codigo_barras', 'barras', 'barcode', 'ean', 'upc', 'codbar', 'codigo'],
            'name' => ['nombre', 'descripcion', 'producto', 'articulo', 'name', 'descr'],
            'brand' => ['marca', 'brand', 'fabricante'],
            'category' => ['categoria', 'departamento', 'linea', 'familia', 'category', 'depto'],
            'base_unit' => ['unidad_base', 'unidad', 'presentacion', 'empaque', 'medida', 'uni_med'],
            'base_cost' => ['costo_base', 'costo', 'cost', 'ultimo_costo', 'p_compra', 'ult_costo'],
            'price_public' => ['precio_publico', 'precio1', 'precio', 'p_publico', 'menudeo', 'precio_1'],
            'price_wholesale' => ['precio_mayoreo', 'precio2', 'mayoreo', 'p_mayoreo', 'precio_2'],
            'price_zone' => ['precio_zona', 'precio3', 'zona', 'ruta', 'precio_3'],
            'box_name' => ['presentacion_caja', 'caja', 'carton'],
            'box_factor' => ['factor_caja', 'factor', 'piezas_caja', 'contenido'],
            'box_barcode' => ['codigo_barras_caja', 'barras_caja'],
            'box_price_public' => ['precio_caja_publico', 'precio_caja'],
            'box_price_wholesale' => ['precio_caja_mayoreo'],
            'box_price_zone' => ['precio_caja_zona'],
            'initial_stock' => ['existencia_inicial', 'existencia', 'stock', 'inventario', 'cantidad', 'exist'],
        ];

        $result = [];
        foreach ($patterns as $field => $candidates) {
            $result[$field] = '';
            foreach ($headers as $header) {
                $norm = Str::slug($header, '_');
                if (in_array($norm, $candidates, true)) {
                    $result[$field] = $header;
                    break;
                }
            }
        }

        return $result;
    }
}
