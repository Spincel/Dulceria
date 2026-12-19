<?php

namespace App\Services;

use App\Models\InventoryBatch;
use App\Models\InventoryStock;
use App\Models\Location;
use App\Models\StockTransfer;
use App\Models\User;

class AlertService
{
    /**
     * Genera alertas y notificaciones reales del sistema en tiempo real.
     * Filtra automáticamente según el rol y sucursal del usuario.
     *
     * @return array{count: int, items: array<int, array<string, mixed>>}
     */
    public function getSummary(int $limit = 12, ?User $user = null): array
    {
        if ($user && $user->hasRole('cajero') && ! $user->hasAnyRole(['admin', 'gerente_sucursal'])) {
            // Las alertas específicas de cajeros se implementarán en una etapa posterior.
            return ['count' => 0, 'items' => []];
        }

        $scopedLocationId = null;
        if ($user && ! $user->canViewAllLocations() && $user->location_id) {
            $scopedLocationId = (int) $user->location_id;
        }

        $items = [];

        $inTransit = StockTransfer::query()
            ->with(['fromLocation', 'toLocation'])
            ->where('status', 'in_transit')
            ->when($scopedLocationId, fn ($q) => $q->where(function ($sub) use ($scopedLocationId) {
                $sub->where('to_location_id', $scopedLocationId)
                    ->orWhere('from_location_id', $scopedLocationId);
            }))
            ->latest('id')
            ->limit(5)
            ->get();

        foreach ($inTransit as $t) {
            $items[] = [
                'id' => "transfer-{$t->id}",
                'type' => 'transfer',
                'severity' => 'info',
                'title' => "Traspaso {$t->folio} en camino",
                'subtitle' => "{$t->fromLocation->name} → {$t->toLocation->name}",
                'badge' => 'En Tránsito',
                'href' => '/transfers',
                'action_label' => 'Recibir',
            ];
        }

        $expiring = InventoryBatch::query()
            ->with(['product', 'location'])
            ->when($scopedLocationId, fn ($q) => $q->where('location_id', $scopedLocationId))
            ->whereNotNull('expires_at')
            ->where('quantity_remaining', '>', 0)
            ->whereDate('expires_at', '<=', now()->addDays(60))
            ->orderBy('expires_at')
            ->limit(5)
            ->get();

        foreach ($expiring as $b) {
            $days = now()->startOfDay()->diffInDays($b->expires_at->startOfDay(), false);
            $items[] = [
                'id' => "batch-{$b->id}",
                'type' => 'expiry',
                'severity' => $days <= 15 ? 'critical' : 'warning',
                'title' => "{$b->product->name} por caducar",
                'subtitle' => "{$b->location->name} • Lote {$b->batch_code} • {$b->expires_at->format('d/m/Y')}",
                'badge' => $days <= 0 ? 'Caducado' : "{$days}d restantes",
                'href' => '/inventory',
                'action_label' => 'Revisar',
            ];
        }

        $lowStocks = InventoryStock::query()
            ->with(['product.presentations', 'location'])
            ->when($scopedLocationId, fn ($q) => $q->where('location_id', $scopedLocationId))
            ->whereHas('product', fn ($q) => $q->where('is_active', true))
            ->where('min_stock', '>', 0)
            ->whereColumn('quantity_on_hand', '<=', 'min_stock')
            ->orderByRaw('quantity_on_hand / NULLIF(min_stock, 0) ASC')
            ->limit(8)
            ->get();

        foreach ($lowStocks as $s) {
            $pct = $s->min_stock > 0 ? min(100, (int) round(($s->quantity_on_hand / $s->min_stock) * 100)) : 0;
            $items[] = [
                'id' => "stock-{$s->id}",
                'type' => 'low_stock',
                'severity' => $s->quantity_on_hand <= 0 ? 'critical' : 'warning',
                'title' => $s->product->name,
                'subtitle' => $s->location->name,
                'breakdown' => $s->product->formatBreakdown($s->quantity_on_hand),
                'current' => $s->quantity_on_hand,
                'min' => $s->min_stock,
                'progress' => $pct,
                'badge' => $s->quantity_on_hand <= 0 ? 'Agotado' : 'Stock Bajo',
                'href' => '/transfers',
                'action_label' => 'Resurtir',
            ];
        }

        $emptyBranches = Location::query()
            ->where('is_active', true)
            ->where('allows_pos', true)
            ->when($scopedLocationId, fn ($q) => $q->where('id', $scopedLocationId))
            ->withSum('stocks as total_units', 'quantity_on_hand')
            ->get()
            ->filter(fn (Location $l) => (int) ($l->total_units ?? 0) === 0);

        foreach ($emptyBranches as $loc) {
            $items[] = [
                'id' => "empty-loc-{$loc->id}",
                'type' => 'empty_branch',
                'severity' => 'warning',
                'title' => "{$loc->name} sin inventario",
                'subtitle' => 'Sucursal habilitada para venta al público sin existencias cargadas',
                'badge' => 'Sin Stock',
                'href' => '/transfers',
                'action_label' => 'Enviar mercancía',
            ];
        }

        return [
            'count' => count($items),
            'items' => array_slice($items, 0, $limit),
        ];
    }
}
