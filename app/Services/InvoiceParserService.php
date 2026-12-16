<?php

namespace App\Services;

use App\Models\Product;
use App\Models\Supplier;
use Illuminate\Support\Str;
use PhpOffice\PhpSpreadsheet\IOFactory;
use SimpleXMLElement;
use Smalot\PdfParser\Parser as PdfParser;

class InvoiceParserService
{
    /**
     * Procesa un archivo XML CFDI, PDF, Excel/CSV o texto OCR y empareja cada partida contra el catálogo.
     *
     * @return array<string, mixed>
     */
    public function parseAndMatch(?string $filePath, ?string $extension, ?string $rawOcrText = null): array
    {
        $ext = strtolower((string) $extension);

        if ($filePath && $ext === 'xml') {
            $parsed = $this->parseXml(file_get_contents($filePath) ?: '');
        } elseif ($filePath && $ext === 'pdf') {
            $parser = new PdfParser();
            $pdf = $parser->parseFile($filePath);
            $text = $pdf->getText();
            $parsed = $this->parseRawText($text, 'pdf');
        } elseif ($filePath && in_array($ext, ['csv', 'txt', 'xlsx', 'xls'], true)) {
            $parsed = $this->parseSpreadsheetList($filePath, $ext);
        } else {
            $parsed = $this->parseRawText((string) $rawOcrText, 'ocr');
        }

        return $this->matchAgainstCatalog($parsed);
    }

    /**
     * Lee listas de mercancía en Excel (.xlsx/.xls) o CSV.
     *
     * @return array<string, mixed>
     */
    public function parseSpreadsheetList(string $filePath, string $ext): array
    {
        $rows = [];
        $headers = [];

        if (in_array($ext, ['xlsx', 'xls'], true)) {
            $spreadsheet = IOFactory::load($filePath);
            $raw = $spreadsheet->getActiveSheet()->toArray('', true, true, false);
            foreach ($raw as $idx => $row) {
                $cleaned = array_map(fn ($v) => trim((string) $v), $row);
                if ($idx === 0) {
                    $headers = $cleaned;
                } elseif (count(array_filter($cleaned, fn ($v) => $v !== '')) > 0) {
                    $rows[] = $cleaned;
                }
            }
        } else {
            $rawText = file_get_contents($filePath) ?: '';
            $rawText = preg_replace('/^\xEF\xBB\xBF/', '', $rawText) ?? $rawText;
            if (! mb_check_encoding($rawText, 'UTF-8')) {
                $rawText = mb_convert_encoding($rawText, 'UTF-8', 'Windows-1252');
            }
            $lines = preg_split("/\r\n|\n|\r/", $rawText) ?: [];
            $first = $lines[0] ?? '';
            $delim = substr_count($first, ';') > substr_count($first, ',') ? ';' : ',';
            $handle = fopen('php://temp', 'r+');
            fwrite($handle, $rawText);
            rewind($handle);
            $i = 0;
            while (($data = fgetcsv($handle, 0, $delim)) !== false) {
                if ($i === 0) {
                    $headers = array_map(fn ($h) => trim((string) $h), $data);
                } elseif (count(array_filter($data, fn ($v) => trim((string) $v) !== '')) > 0) {
                    $rows[] = $data;
                }
                $i++;
            }
            fclose($handle);
        }

        $mapping = app(CatalogBackupParserService::class)->guessMapping($headers);
        $colIndex = [];
        foreach ($mapping as $field => $hName) {
            if ($hName !== '') {
                $idx = array_search($hName, $headers, true);
                if ($idx !== false) {
                    $colIndex[$field] = $idx;
                }
            }
        }

        $qtyIdx = $colIndex['initial_stock'] ?? null;
        if ($qtyIdx === null) {
            foreach ($headers as $idx => $h) {
                if (preg_match('/cant|qty|piezas|cajas|recib/i', $h)) {
                    $qtyIdx = $idx;
                    break;
                }
            }
        }

        $items = [];
        foreach ($rows as $row) {
            $code = '';
            if (isset($colIndex['barcode']) && ! empty($row[$colIndex['barcode']])) {
                $code = trim((string) $row[$colIndex['barcode']]);
            } elseif (isset($colIndex['sku']) && ! empty($row[$colIndex['sku']])) {
                $code = trim((string) $row[$colIndex['sku']]);
            }

            $desc = isset($colIndex['name']) ? trim((string) ($row[$colIndex['name']] ?? '')) : '';
            if ($desc === '' && $code === '') {
                continue;
            }

            $qtyRaw = $qtyIdx !== null ? ($row[$qtyIdx] ?? '1') : '1';
            $qty = max(1, (int) round((float) preg_replace('/[^0-9.\-]/', '', str_replace(',', '', (string) $qtyRaw))));
            $costIdx = $colIndex['base_cost'] ?? null;
            $unitCost = $costIdx !== null
                ? (float) preg_replace('/[^0-9.\-]/', '', str_replace(',', '', (string) ($row[$costIdx] ?? '0')))
                : 0.0;

            $items[] = [
                'code' => $code,
                'description' => $desc ?: $code,
                'unit' => isset($colIndex['base_unit']) ? trim((string) ($row[$colIndex['base_unit']] ?? '')) : '',
                'quantity' => $qty,
                'unit_cost' => round($unitCost, 2),
                'subtotal' => round($qty * $unitCost, 2),
            ];
        }

        return [
            'source_format' => $ext,
            'folio' => 'LISTA-'.now()->format('Ymd'),
            'date' => now()->toDateString(),
            'supplier_name' => '',
            'supplier_rfc' => '',
            'items' => $items,
            'raw_text_preview' => '',
        ];
    }

    /**
     * Lee XML CFDI 3.3 / 4.0 de proveedor mexicano.
     *
     * @return array<string, mixed>
     */
    public function parseXml(string $xmlContent): array
    {
        libxml_use_internal_errors(true);
        $xml = simplexml_load_string($xmlContent);
        if (! $xml instanceof SimpleXMLElement) {
            return [
                'source_format' => 'xml',
                'folio' => '',
                'date' => now()->toDateString(),
                'supplier_name' => '',
                'supplier_rfc' => '',
                'items' => [],
                'raw_text_preview' => 'XML inválido o no legible.',
            ];
        }

        $namespaces = $xml->getNamespaces(true);
        $cfdiNs = $namespaces['cfdi'] ?? 'http://www.sat.gob.mx/cfd/4';
        $xml->registerXPathNamespace('cfdi', $cfdiNs);

        $attrs = $xml->attributes();
        $serie = (string) ($attrs['Serie'] ?? '');
        $folio = (string) ($attrs['Folio'] ?? '');
        $fecha = substr((string) ($attrs['Fecha'] ?? ''), 0, 10) ?: now()->toDateString();

        $emisorNodes = $xml->xpath('//cfdi:Emisor');
        $emisorAttrs = $emisorNodes && isset($emisorNodes[0]) ? $emisorNodes[0]->attributes() : null;

        $conceptos = $xml->xpath('//cfdi:Concepto') ?: [];
        $items = [];

        foreach ($conceptos as $node) {
            $c = $node->attributes();
            $qty = max(1, (int) round((float) ($c['Cantidad'] ?? 1)));
            $unitCost = (float) ($c['ValorUnitario'] ?? 0);
            $importe = (float) ($c['Importe'] ?? ($qty * $unitCost));

            $items[] = [
                'code' => trim((string) ($c['NoIdentificacion'] ?? '')),
                'description' => trim((string) ($c['Descripcion'] ?? '')),
                'unit' => trim((string) ($c['Unidad'] ?? '')),
                'quantity' => $qty,
                'unit_cost' => round($unitCost, 2),
                'subtotal' => round($importe, 2),
            ];
        }

        return [
            'source_format' => 'xml',
            'folio' => trim($serie.$folio) ?: 'CFDI-'.now()->format('Ymd'),
            'date' => $fecha,
            'supplier_name' => trim((string) ($emisorAttrs['Nombre'] ?? '')),
            'supplier_rfc' => strtoupper(trim((string) ($emisorAttrs['Rfc'] ?? ''))),
            'items' => $items,
            'raw_text_preview' => '',
        ];
    }

    /**
     * Extrae partidas desde texto de PDF o texto leído por OCR de una factura escaneada.
     *
     * @return array<string, mixed>
     */
    public function parseRawText(string $text, string $format = 'pdf'): array
    {
        $lines = preg_split("/\r\n|\n|\r/", $text) ?: [];
        $folio = '';
        $date = now()->toDateString();
        $supplierRfc = '';
        $items = [];

        foreach ($lines as $line) {
            $clean = trim(preg_replace('/\s+/', ' ', $line) ?? '');
            if ($clean === '') {
                continue;
            }

            if ($folio === '' && preg_match('/(?:FACTURA|FOLIO|REMISION|REMISI[ÓO]N)[\s:#\-]*([A-Z0-9\-]{3,20})/iu', $clean, $m)) {
                $folio = strtoupper($m[1]);
            }

            if (preg_match('/\b(\d{4}-\d{2}-\d{2})\b/', $clean, $dm)) {
                $date = $dm[1];
            } elseif (preg_match('/\b(\d{2})\/(\d{2})\/(\d{4})\b/', $clean, $dm)) {
                $date = "{$dm[3]}-{$dm[2]}-{$dm[1]}";
            }

            if ($supplierRfc === '' && preg_match('/\b([A-Z&Ñ]{3,4}\d{6}[A-Z0-9]{3})\b/', strtoupper($clean), $rm)) {
                $supplierRfc = $rm[1];
            }

            // Patrón 1: [SKU/BarCode] <CANT> [UNIDAD] <DESCRIPCION> <COSTO_UNIT> <IMPORTE>
            if (preg_match('/^(?:([A-Z0-9\-]{4,20})\s+)?(\d+(?:\.\d{1,2})?)\s+(?:([A-Z]{2,12})\s+)?(.{4,90}?)\s+\$?([\d,]+\.\d{2})\s+\$?([\d,]+\.\d{2})$/iu', $clean, $im)) {
                $desc = trim($im[4]);
                // Ignorar líneas de totales/impuestos
                if (preg_match('/^(SUBTOTAL|IVA|IEPS|TOTAL|DESCUENTO|IMPUESTO)/iu', $desc)) {
                    continue;
                }

                $qty = max(1, (int) round((float) $im[2]));
                $unitCost = (float) str_replace(',', '', $im[5]);
                $subtotal = (float) str_replace(',', '', $im[6]);

                $items[] = [
                    'code' => trim((string) $im[1]),
                    'description' => $desc,
                    'unit' => trim((string) $im[3]),
                    'quantity' => $qty,
                    'unit_cost' => round($unitCost, 2),
                    'subtotal' => round($subtotal, 2),
                ];
            }
        }

        return [
            'source_format' => $format,
            'folio' => $folio,
            'date' => $date,
            'supplier_name' => '',
            'supplier_rfc' => $supplierRfc,
            'items' => $items,
            'raw_text_preview' => Str::limit($text, 1500),
        ];
    }

    /**
     * Empareja renglones extraídos contra proveedores, productos y presentaciones del sistema.
     *
     * @param  array<string, mixed>  $parsed
     * @return array<string, mixed>
     */
    private function matchAgainstCatalog(array $parsed): array
    {
        $suppliers = Supplier::query()->where('is_active', true)->get();
        $matchedSupplier = null;

        if (! empty($parsed['supplier_rfc'])) {
            $matchedSupplier = $suppliers->first(
                fn (Supplier $s) => strtoupper((string) $s->rfc) === strtoupper((string) $parsed['supplier_rfc'])
            );
        }

        if (! $matchedSupplier && ! empty($parsed['supplier_name'])) {
            $needle = $this->normalize((string) $parsed['supplier_name']);
            $matchedSupplier = $suppliers->first(function (Supplier $s) use ($needle) {
                $supNorm = $this->normalize($s->name);

                return $supNorm !== '' && (str_contains($needle, $supNorm) || str_contains($supNorm, $needle));
            });
        }

        $products = Product::query()->with('presentations')->where('is_active', true)->get();
        $matchedItems = [];

        foreach ($parsed['items'] as $idx => $item) {
            $code = trim((string) ($item['code'] ?? ''));
            $desc = (string) ($item['description'] ?? '');
            $unit = (string) ($item['unit'] ?? '');
            $unitCost = (float) ($item['unit_cost'] ?? 0);

            $product = null;
            $presentation = null;
            $status = 'unmatched';
            $confidence = 0;

            // 1. Coincidencia exacta por código de barras o SKU
            if ($code !== '') {
                foreach ($products as $p) {
                    $presByBarcode = $p->presentations->first(fn ($pr) => $pr->barcode === $code);
                    if ($presByBarcode) {
                        $product = $p;
                        $presentation = $presByBarcode;
                        $status = 'matched';
                        $confidence = 100;
                        break;
                    }
                    if (strtoupper($p->sku) === strtoupper($code)) {
                        $product = $p;
                        $status = 'matched';
                        $confidence = 95;
                        break;
                    }
                }
            }

            // 2. Coincidencia por palabras clave en descripción
            if (! $product && $desc !== '') {
                $descTokens = $this->tokens($desc);
                $bestScore = 0;
                $bestProduct = null;

                foreach ($products as $p) {
                    $productText = trim($p->name.' '.$p->brand.' '.$p->sku);
                    $prodTokens = $this->tokens($productText);
                    if (empty($prodTokens) || empty($descTokens)) {
                        continue;
                    }

                    $common = count(array_intersect($descTokens, $prodTokens));
                    $score = $common / max(count($prodTokens), 1);

                    if ($score > $bestScore) {
                        $bestScore = $score;
                        $bestProduct = $p;
                    }
                }

                if ($bestProduct && $bestScore >= 0.35) {
                    $product = $bestProduct;
                    $confidence = (int) round($bestScore * 100);
                    $status = $bestScore >= 0.6 ? 'matched' : 'review';
                }
            }

            // 3. Determinar presentación (Caja/Cartón vs Base) según texto o cercanía de costo
            if ($product && ! $presentation) {
                $presentation = $this->guessPresentation($product, $desc.' '.$unit, $unitCost);
            }

            $matchedItems[] = [
                'line_index' => $idx,
                'invoice_code' => $code,
                'invoice_description' => $desc,
                'invoice_unit' => $unit,
                'quantity' => (int) ($item['quantity'] ?? 1),
                'unit_cost' => $unitCost,
                'subtotal' => (float) ($item['subtotal'] ?? 0),
                'product_id' => $product?->id,
                'presentation_id' => $presentation?->id,
                'match_status' => $status,
                'confidence' => $confidence,
                'verified_qty' => 0,
            ];
        }

        return [
            'source_format' => $parsed['source_format'],
            'folio' => $parsed['folio'],
            'date' => $parsed['date'],
            'supplier_id' => $matchedSupplier?->id,
            'supplier_name' => $parsed['supplier_name'],
            'supplier_rfc' => $parsed['supplier_rfc'],
            'items' => $matchedItems,
            'raw_text_preview' => $parsed['raw_text_preview'],
        ];
    }

    private function guessPresentation(Product $product, string $hintText, float $unitCost)
    {
        $active = $product->presentations->where('is_active', true);
        if ($active->isEmpty()) {
            return null;
        }

        $normHint = $this->normalize($hintText);
        $looksLikeBox = preg_match('/\b(CARTON|CAJA|CTO|CJ|BULTO|CORRUGADO|PAQ|DISPLAY)\b/', $normHint) === 1;

        if ($unitCost > 0 && (float) $product->base_cost > 0) {
            $bestByCost = $active->sortBy(function ($pres) use ($product, $unitCost) {
                $expected = (float) $product->base_cost * $pres->conversion_factor;

                return abs($expected - $unitCost);
            })->first();

            if ($bestByCost) {
                return $bestByCost;
            }
        }

        if ($looksLikeBox) {
            return $active->where('conversion_factor', '>', 1)->sortByDesc('conversion_factor')->first() ?? $active->first();
        }

        return $active->where('is_default_purchase', true)->first() ?? $active->first();
    }

    /**
     * @return array<int, string>
     */
    private function tokens(string $text): array
    {
        $norm = $this->normalize($text);
        $parts = preg_split('/\s+/', $norm) ?: [];

        return array_values(array_unique(array_filter($parts, fn ($w) => strlen($w) >= 3)));
    }

    private function normalize(string $text): string
    {
        return strtoupper(Str::ascii(preg_replace('/[^A-Za-z0-9\s]/', ' ', $text) ?? $text));
    }
}
