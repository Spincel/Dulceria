<?php

namespace App\Http\Controllers;

use App\Models\InventoryStock;
use App\Models\Location;
use App\Models\Product;
use App\Models\PurchaseReceipt;
use App\Models\Supplier;
use App\Models\User;
use App\Services\InvoiceParserService;
use App\Services\PurchaseReceiptService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

class PurchaseReceiptController extends Controller
{
    public function index(): Response
    {
        $receipts = PurchaseReceipt::query()
            ->with(['supplier', 'location', 'items.product', 'items.presentation'])
            ->latest('id')
            ->limit(30)
            ->get()
            ->map(fn (PurchaseReceipt $r) => [
                'id' => $r->id,
                'folio' => $r->folio,
                'supplier_name' => $r->supplier?->name ?? 'Sin proveedor',
                'location_name' => $r->location->name,
                'reference_document' => $r->reference_document,
                'received_date' => $r->received_date?->format('d/m/Y'),
                'status' => $r->status,
                'update_master_cost' => $r->update_master_cost,
                'total_amount' => (float) $r->total_amount,
                'items' => $r->items->map(fn ($i) => [
                    'id' => $i->id,
                    'product_name' => $i->product->name,
                    'presentation_name' => $i->presentation->name,
                    'quantity' => $i->quantity,
                    'base_quantity' => $i->base_quantity,
                    'base_unit_name' => $i->product->base_unit_name,
                    'presentation_cost' => (float) $i->presentation_cost,
                    'subtotal' => (float) $i->subtotal,
                    'batch_code' => $i->batch_code,
                    'expires_at' => $i->expires_at?->format('Y-m-d'),
                ])->values(),
            ]);

        $products = Product::query()
            ->with('presentations')
            ->where('is_active', true)
            ->orderBy('name')
            ->get()
            ->map(fn (Product $p) => [
                'id' => $p->id,
                'sku' => $p->sku,
                'name' => $p->name,
                'base_unit_name' => $p->base_unit_name,
                'base_cost' => (float) $p->base_cost,
                'presentations' => $p->presentations->where('is_active', true)->map(fn ($pr) => [
                    'id' => $pr->id,
                    'name' => $pr->name,
                    'barcode' => $pr->barcode,
                    'conversion_factor' => $pr->conversion_factor,
                    'is_default_purchase' => $pr->is_default_purchase,
                    'suggested_cost' => round((float) $p->base_cost * $pr->conversion_factor, 2),
                ])->values(),
            ]);

        $stocksByLocation = InventoryStock::query()
            ->get()
            ->groupBy('location_id')
            ->map(fn ($rows) => $rows->pluck('quantity_on_hand', 'product_id'));

        return Inertia::render('Purchases/Index', [
            'receipts' => $receipts,
            'suppliers' => Supplier::query()->where('is_active', true)->orderBy('name')->get(),
            'warehouses' => Location::query()->where('is_active', true)->orderByDesc('is_central_warehouse')->get(),
            'products' => $products,
            'stocksByLocation' => $stocksByLocation,
        ]);
    }

    public function store(Request $request, PurchaseReceiptService $service): RedirectResponse
    {
        $validated = $request->validate([
            'supplier_id' => ['nullable', 'exists:suppliers,id'],
            'location_id' => ['required', 'exists:locations,id'],
            'reference_document' => ['nullable', 'string', 'max:100'],
            'received_date' => ['required', 'date'],
            'update_master_cost' => ['boolean'],
            'auto_scale_prices' => ['boolean'],
            'notes' => ['nullable', 'string'],
            'items' => ['required', 'array', 'min:1'],
            'items.*.product_id' => ['required', 'exists:products,id'],
            'items.*.presentation_id' => ['required', 'exists:product_presentations,id'],
            'items.*.quantity' => ['required', 'integer', 'min:1'],
            'items.*.presentation_cost' => ['required', 'numeric', 'min:0'],
            'items.*.batch_code' => ['nullable', 'string', 'max:80'],
            'items.*.expires_at' => ['nullable', 'date'],
        ]);

        $userId = $request->user()?->id ?? User::query()->value('id');
        $receipt = $service->createAndConfirm($validated, $userId);

        return back()->with('success', "Recepción {$receipt->folio} confirmada. Inventario sumado en tiempo real.");
    }

    public function parseInvoice(Request $request, InvoiceParserService $parser): JsonResponse
    {
        $request->validate([
            'file' => ['nullable', 'file', 'mimes:xml,pdf,txt,csv,xlsx,xls', 'max:15360'],
            'ocr_text' => ['nullable', 'string'],
        ]);

        if (! $request->hasFile('file') && ! $request->filled('ocr_text')) {
            return response()->json(['message' => 'Envía un archivo XML, PDF o texto escaneado.'], 422);
        }

        $file = $request->file('file');
        $result = $parser->parseAndMatch(
            filePath: $file?->getRealPath(),
            extension: $file?->getClientOriginalExtension(),
            rawOcrText: $request->input('ocr_text'),
        );

        return response()->json($result);
    }
}
