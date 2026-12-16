# Registro de Progreso — Dulcería ERP

Última actualización: 2026-12-16

## Objetivo General
Sistema web moderno (**Laravel 13 + Vue 3 + Inertia.js + Tailwind CSS v4 + PWA Offline**) para reemplazar WinCaja / WinMenu / WinVenta, unificando:
- **Almacén General (Matriz):** Recepción de tráilers, lotes/caducidades, traspasos.
- **Matriz Público y Sucursales:** Punto de Venta (POS) con stock por ubicación.
- **Vendedores de Zona (Offline-First):** Levantamiento de pedidos y pagos sin internet desde celular/tablet (IndexedDB) + surtido en tiempo real en Almacén (Laravel Reverb).
- **Compras, Analítica y Tienda Online.**
- **Despliegue:** Local con Docker + exposición segura por Cloudflare Tunnel hacia dominio real, y posterior migración a servidor VPS/Cloud.

---

## Reglas Clave del Negocio Confirmadas
1. **Presentaciones (Cajas y Piezas, sin dulce suelto):**
   - Cada producto define su unidad base mínima de venta (ej. `BOLSA CON 30 PIEZA`, factor `1`) y sus presentaciones cerradas (ej. `CARTON CON 20 BOLSA`, factor `20`), cada una con código de barras propio y precios (`Público`, `Mayoreo`, `Zona`).
2. **Costos Centralizados:**
   - Un costo maestro por unidad base actualiza/recalcula precios en todas las ubicaciones con historial (`product_cost_histories`).
3. **Offline en Celular:**
   - Base local IndexedDB (`DulceriaOfflineDB` vía Dexie.js) + Service Worker PWA (`vite-plugin-pwa`) + API Sanctum.

---

## Estado por Etapas

### Etapa 0 — Base Docker, Laravel 13 y Vue 3 (COMPLETADA)
- `docker-compose.yml` con: `app` (PHP 8.3-FPM), `nginx` (puerto `8080`, proxy `/app` a Reverb), `mysql` (8.4), `redis` (7), `queue`, `reverb`, perfil `vite` (Node 22 + volumen `node_modules_data`), perfil `tunnel` (`cloudflared`).
- Paquetes backend: `inertiajs/inertia-laravel`, `laravel/sanctum`, `laravel/reverb`, `spatie/laravel-permission`.
- Paquetes frontend: `vue` 3, `@inertiajs/vue3`, `pinia`, `dexie`, `laravel-echo`, `pusher-js`, `vite-plugin-pwa`, `tailwindcss` v4.

### Etapa 1 — Catálogo, Costos Centralizados, Almacén General y Traspasos (COMPLETADA)
- **Migraciones aplicadas:**
  - `locations`, `categories`, `suppliers`, `products`, `product_presentations`, `product_cost_histories`
  - `inventory_stocks`, `inventory_batches`, `inventory_movements`
  - `purchase_receipts`, `purchase_receipt_items`, `stock_transfers`, `stock_transfer_items`
  - `catalog_references`, `pricing_rules`, `vehicles`
- **Servicios transaccionales:** `InventoryService`, `PricingService`, `PurchaseReceiptService`, `StockTransferService`, `InvoiceParserService`, `CatalogBackupParserService`, `AlertService`.
- **Seeder inicial:** `DulceriaInitialSeeder` (4 ubicaciones, admin, 3 proveedores, 2 vehículos de flotilla, 4 productos muestra).
- **Funcionalidades implementadas y probadas (8 tests / 63 assertions):**
  - [x] Submenú desplegable en **Catálogo y Costos** (`Productos y Costos`, `Nuevo Producto`, `Categorías`, `Reglas de Márgenes`, `Importar BD / Catálogo`).
  - [x] Formulario compacto en 2 columnas (`/products/create` y `/products/{id}/edit`) sin campos duplicados, selector `Solo 1 presentación` vs `Cartón/Caja + Unidad menor`, separación `Empaque` + `Piezas que trae` y calculadora rápida de costo desde caja.
  - [x] Detección automática global de lector USB (`useBarcodeScanner.js`) + cámara opcional (`html5-qrcode`).
  - [x] Estandarización de márgenes global, por categoría y aplicación masiva/selectiva (`/pricing-rules`) + edición bidireccional Precio ($) ↔ Margen (%).
  - [x] Módulo de importación multi-formato (`/catalog/import`): **CSV**, **Excel (`.xlsx`/`.xls`)**, **Access (`.mdb`/`.accdb` con `mdbtools`)**, **`.zip`** y **`.sql`**.
  - [x] Recepción de Tráilers (`/purchases`) en 2 modos (*Lista General / Escaneo* y *Por Proveedor / Factura*) con lectura de **XML CFDI, PDF, Excel/CSV e imagen OCR**, y tabla comparativa `Tenemos | Lista | Llegaron | Quedará`.
  - [x] Traspasos (`/transfers`) con pestaña de **Flotilla** integrada, alta rápida de vehículos, escáner USB, comparativa Origen vs Destino y línea de tiempo (`Solicitado → En Tránsito → Recibido`).
  - [x] Tablero Principal en vivo (`/`) con gráficas (`Chart.js`) y Campana Global de Notificaciones.

### Etapa 2 — Vendedores de Zona Offline, Surtido en Vivo, Mapas, Pagos y Entregas (COMPLETADA)
- [x] Tablas y modelos: `zones`, `customers` (con `rfc`, `latitude`, `longitude`), `locations` (coordenadas Matriz/Almacén), `users.assigned_zone_id`, `zone_orders` (con `seller_assigned_zone_id`, `is_cross_zone`, `cross_zone_reason`), `zone_order_items`, `order_payments`.
- [x] Sync API idempotente (`client_uuid` en `/api/zona/bootstrap` y `/api/zona/sync`) + WebSockets en tiempo real (`ZoneOrderUpdated` sobre Laravel Reverb canal `warehouse.fulfillment`, con notificaciones en vivo tanto para Almacén como para el Vendedor de Zona cuando se inicia surtido o sale a ruta).
- [x] PWA Offline-First en IndexedDB (`Dexie.js`, `/zona`, `Zona/App.vue`) sin cliente preseleccionado por defecto, con **buscador autocompletable único** (al escribir salen coincidencias al instante sin selects duplicados), visibilidad abierta de todos los clientes de cualquier zona y alerta automática `"Otra Zona"` + motivo (vacaciones/apoyo).
- [x] Registro/edición de clientes con **autocompletado de direcciones tipo Google Maps** (`LocationPickerMap.vue`): sugerencias automáticas al escribir la calle, pin arrastrable, GPS, responsable, teléfono, RFC opcional y crédito en bloque administrativo reservado para gerencia (`/customers`).
- [x] **Mapa Comercial de Cobertura y Calor de Ventas (`/coverage-map`, `CoverageMapController`, `CoverageHeatmap.vue`)**: visualización de todas las tiendas, capas intercambiables de *Calor de Ventas ($)*, *Cobertura de Clientes* y *Demanda por Producto*, más ranking automático por zona y productos más vendidos en cada lugar.
- [x] Filtros reactivos automáticos sin botones redundantes de *Buscar* / *Filtrar* / *Refrescar* en `Productos`, `Clientes`, `Existencias`, `Surtido` y `App Vendedor`.
- [x] Mapa de ubicación y trazado de ruta (`OrderRouteMapModal.vue`) en Almacén (`/warehouse/fulfillment`), Vendedor (`/zona`) y Pedidos (`/orders`) con origen Almacén o GPS actual, distancia/ruta por calles (OSRM) y apertura directa en Google Maps / Waze.
- [x] Separación de módulos operativos: **Pedidos y Entregas (`/orders`)** enfocado en logística/firma digital/rutas, **Modo Tablet con auto-impresión de comandas** y checklist físico de carga a unidad, y **Cobranza y Saldos (`/collections`)** con indicador de entrega, cobro en efectivo/tarjeta/transferencia e impresión de recibos térmicos (`ThermalTicketModal.vue`, 58mm/80mm/Carta).

### Etapa 3 — Punto de Venta (POS) Matriz y Sucursales (COMPLETADA)
- [x] Tablas y modelos: `pos_sessions`, `pos_sales`, `pos_sale_items` (`PosService`, `PosController`).
- [x] Caja multi-sucursal (`/pos`) para `Matriz (Venta al Público)`, `Sucursal Centro` y `Sucursal Norte` con descuento automático de inventario por sucursal en Kardex.
- [x] Venta por caja/pieza con lector USB automático y cámara, tarifa por cliente (`Público / Mayoreo / Zona`), cobro en **Efectivo (con cálculo de cambio), Tarjeta, Transferencia o Mixto**, impresión de ticket térmico (`58mm/80mm`), apertura de caja, **Corte X** en vivo y cierre **Corte Z** con diferencia.

### Pendiente (Siguientes Etapas)
- **Etapa 4:** Usuarios, Roles/Permisos (Spatie), autorización de crédito, asignación oficial de zona y Dashboard de rotación ABC/utilidades.
- **Etapa 5:** Tienda en línea y despliegue final en servidor cloud.

---

## Comandos para retomar el proyecto después de una pausa
```powershell
# Levantar todos los servicios en Docker
docker compose up -d app nginx mysql redis queue reverb

# Ver estado de contenedores
docker compose ps

# Entrar a la app en navegador
# http://localhost:8080

# Correr pruebas automatizadas
docker exec dulceria_app php artisan test

# Compilar frontend (Vue + PWA)
docker compose run --rm --no-deps vite npm run build
```
