# Registro de Progreso — Dulcería ERP

Última actualización: 2026-12-19
Commit base estable (pre-Etapa 4): `c370c08` (`Etapa 3: Punto de Venta POS multi-sucursal, cobros mixtos, tickets termicos y Cortes X/Z`)

## Objetivo General
Sistema web moderno (**Laravel 13 + Vue 3 + Inertia.js + Tailwind CSS v4 + PWA Offline**) para reemplazar WinCaja / WinMenu / WinVenta, unificando:
- **Almacén General (Matriz):** Recepción de tráilers, lotes/caducidades, traspasos y vista consolidada de todas las sucursales.
- **Matriz Público y Sucursales:** Punto de Venta (POS) multi-terminal con stock por ubicación, soporte offline-first en PCs Windows y **Plan B en tablet/celular con chip de datos**.
- **Vendedores de Zona (Offline-First):** Levantamiento de pedidos y pagos sin internet desde celular/tablet (IndexedDB) + surtido en tiempo real en Almacén (Laravel Reverb).
- **Compras, Analítica y Tienda Online.**
- **Despliegue:** Actualmente local con Docker (`localhost:8080`, opcional Cloudflare Tunnel) y posterior migración a **servidor en la nube** como fuente única de verdad (el cliente no requiere servidor local propio).

---

## Reglas Clave del Negocio Confirmadas
1. **Presentaciones (Cajas y Piezas, sin dulce suelto):**
   - Cada producto define su unidad base mínima de venta (ej. `BOLSA CON 30 PIEZA`, factor `1`) y sus presentaciones cerradas (ej. `CARTON CON 20 BOLSA`, factor `20`), cada una con código de barras propio y precios (`Público`, `Mayoreo`, `Zona`).
2. **Costos Centralizados:**
   - Un costo maestro por unidad base actualiza/recalcula precios en todas las ubicaciones con historial (`product_cost_histories`).
3. **Almacén por Sucursal y Resurtido a Matriz:**
   - Cada sucursal tiene su propio inventario (`location_id`) y la Matriz su propio almacén (`is_central_warehouse`).
   - Matriz ve existencias de todas las sucursales y surte pedidos de resurtido (`requested → in_transit → received`, incluyendo surtido parcial).
   - Gerente/Encargado de sucursal recibe alertas y recomendaciones de producto por agotarse/agotado (alertas específicas de cajeros se dejan para etapa posterior).
4. **Arquitectura Cloud + Offline-First en Windows y Plan B Móvil:**
   - **Fuente única de verdad en la nube** (Laravel 13 + MySQL + Redis + Reverb).
   - **PCs de cajeros en Windows:** App instalable (PWA hoy; empaquetable en Tauri/Electron si se requiere `.exe` + impresión silenciosa) con catálogo completo en IndexedDB (`Dexie.js`) para operar **aun si al iniciar el día no hay internet**.
   - **Regla de sincronización:** Nunca sobrescribir el saldo total de stock desde el cliente (`stock = X`). Sincronizar siempre **eventos idempotentes** con `client_uuid` (aperturas de caja, ventas, cortes, solicitudes de resurtido). Si al conciliar un stock queda negativo (`allowNegative: true` ya soportado), se acepta la venta y se levanta **alerta de conciliación**.
   - **Plan B sin luz o sin internet:** Cajero puede cobrar desde **tablet o celular con chip de datos (4G/5G)** usando el POS responsivo + cámara (`html5-qrcode`) en una **terminal propia** (ej. *Caja Móvil Respaldo*) para no mezclar cortes con la PC apagada. Si el cajero entra desde un móvil y el sistema detecta que **ya tiene un turno abierto en su PC**, le ofrece automáticamente: **(a) Iniciar turno móvil de respaldo vinculado** (`parent_session_id` / estatus *contingencia activa*, visible para el Gerente, con su propio fondo inicial y corte separado o consolidado por cajero al volver la luz), o **(b) Solo consultar**. Así nunca se pierden ni mezclan posibles ventas offline pendientes en la PC apagada. Ticket digital (WhatsApp/correo/PDF) y apertura manual del cajón con llave física.
   - **Gerente de Sucursal / Matriz:** Monitor de cajeros/terminales con estatus 🟢 *En línea*, 🟡 *Sincronizando / Pendientes*, 🔴 *Sin conexión* (heartbeat periódico + última vez vista). Cuando el gerente no tiene internet, ve su último resumen cacheado con aviso persistente *"Datos NO en vivo"*.
5. **Pagos (Efectivo / Tarjeta / Transferencia / Mixto) y Cajón de Dinero:**
   - El sistema **no procesa tarjetas ni guarda datos bancarios completos**; cobra la terminal bancaria física (BBVA, Banorte, Clip, MercadoPago Point, etc.) y el POS registra `auth_code` / `card_last4` / `payment_reference`.
   - **Efectivo o Mixto con efectivo (`cash_amount > 0`):** imprime ticket + ordena apertura del cajón (RJ11 vía ESC/POS).
   - **100% Tarjeta o 100% Transferencia:** imprime ticket **sin abrir el cajón**.
   - **Transferencias:** soportan estatus `verified` / `pending_verification` (*Por verificar en banco*) con banco emisor y folio/clave de rastreo; en Corte Z solo el efectivo neto suma al cajón.
6. **Offline en Celular (Vendedores de Zona):**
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

### Etapa 4 (4A → 4E) — Auth/Roles, Terminales, Offline POS, Resurtido Matriz y Pagos/Cajón (COMPLETADA)
> Verificado: **22 tests, 216 assertions** (`php vendor/bin/phpunit` OK) + **Vite/PWA build verde** (`16.72s`, `sw.js` generado).

- **Etapa 4A — Autenticación, Roles, Sucursal Asignada y PIN Offline (COMPLETADA):**
  - [x] Migración `2026_12_19_100001_add_auth_and_offline_pin_to_users_table` (`offline_pin_hash`, `offline_pin_salt`, `offline_pin_verifier` SHA-256, `is_active`, `last_login_at`).
  - [x] Login web (`/login`, `AuthController`, `Pages/Auth/Login.vue`), API Sanctum (`/api/auth/login`, `/api/auth/me`, `/api/auth/verify-pin`, `/api/auth/logout`) y protección de todas las rutas (`auth` / `auth:sanctum` / `role:admin`).
  - [x] Gestión de usuarios, roles (incl. `gerente_sucursal`), sucursal, zona y PIN offline (`/users`, `UserController`, `Pages/Users/Index.vue`).
  - [x] Menú lateral filtrado por rol + usuario actual + botón cerrar sesión en `AppLayout.vue` y alertas filtradas por sucursal/rol en `AlertService` (cajeros quedan en 0 alertas por ahora).
  - [x] **Jerarquía de roles actualizada:**
    - `admin` (**Admin del Sistema / IT**): control total absoluto y cuentas protegidas.
    - `gerente_general` (**Gerente General / Matriz**): ve todas las sucursales, crea sucursales y usuarios operativos (gerentes de sucursal, cajeros, vendedores de zona, estadísticas/pedidos, almacén), pero **no** puede crear ni editar cuentas `admin`.
    - `estadisticas_pedidos` (**Estadísticas y Pedidos — Matriz**): rotación ABC, utilidades estimadas, demanda multi-sucursal, surtido de pedidos de sucursales y sugerencia/recepción de compras a proveedores.
    - `gerente_sucursal` (**Gerente / Encargado Sucursal**): supervisa su sucursal, sus cajeras/cajeros, transferencias por verificar y resurtido a Matriz.
    - Operativos: `almacen_jefe`, `surtidor`, `cajero`, `vendedor_zona`, `repartidor` (y `compras` legado).
  - [x] **Panel Supervisor (`/supervisor`, `SupervisorController`, `Pages/Supervisor/Index.vue`):** tarjetas por sucursal con ventas hoy (efectivo/tarjeta/transf.), alertas, **lista en vivo de cajeras/cajeros y terminales (🟢/🟡/🔴/Contingencia)**, pestaña de **Rotación ABC (30d)** y pestaña de **Sugerido de Compra a Proveedores**.
  - [x] Cuentas demo sembradas (contraseña `dulceria123`, PIN offline `1234`): `admin@dulceria.local`, `gerente.general@dulceria.local`, `estadisticas@dulceria.local`, `gerente.centro@dulceria.local`, `cajero.centro@dulceria.local`, `zona.norte@dulceria.local`.
- **Etapa 4B — Terminales de Caja (`pos_terminals`) y Monitor Gerencial Online/Offline (COMPLETADA):**
  - [x] Migración `2026_12_19_100002_create_pos_terminals_and_session_links` (`pos_terminals`, `parent_session_id`, `session_mode`, `is_contingency`, `client_uuid`, `sync_source`, campos de pago/verificación/cajón).
  - [x] 7 terminales base sembradas (`MTZ-C1`, `MTZ-MOV`, `CTR-C1`, `CTR-C2`, `CTR-MOV`, `NTE-C1`, `NTE-MOV`).
  - [x] Múltiples cajas abiertas simultáneas por sucursal en `PosService::openSession()`.
  - [x] Detección automática en `/pos`: si un cajero entra desde móvil/tablet con un turno abierto en otra terminal, ofrece **Iniciar Turno Móvil de Respaldo (vinculado)** o **Solo consultar**, marcando la PC en contingencia.
  - [x] Heartbeat periódico (`/api/pos/heartbeat`) y monitor `/pos/terminals` (`PosTerminalController`, `Pages/PosTerminals/Index.vue`) con estados 🟢 *En línea*, 🟡 *Sincronizando*, 🔴 *Sin conexión* y *Contingencia Móvil*.
- **Etapa 4C — Offline-First en POS (`/pos`) y Vista Cacheada para Gerente/Matriz (COMPLETADA):**
  - [x] API idempotente `/api/branch/bootstrap` y `/api/branch/sync` (`BranchSyncController`) para sesiones, ventas (marcando `has_stock_discrepancy` si el stock queda negativo), cierres Corte Z y solicitudes de resurtido.
  - [x] IndexedDB v3 (`resources/js/offline/db.js`) con catálogo completo, stock local calculado (`stock_descargado - ventas_pendientes`), verificador SHA-256 de PIN offline y colas separadas para Zona + Sucursal.
  - [x] Banner global persistente en `AppLayout.vue` cuando no hay conexión (*"Mostrando datos guardados... pueden NO ser reales"*).
- **Etapa 4D — Resurtido Sucursal ↔ Matriz y Alertas Gerenciales (COMPLETADA):**
  - [x] Migración `2026_12_19_100003_add_offline_and_partial_fields_to_stock_transfers` (`client_uuid`, `is_partial`, `request_source`, `quantity_requested`, `quantity_dispatched`).
  - [x] Pantalla `/restock` (`RestockController`, `Pages/Restock/Index.vue`): `min_stock`/`max_stock` editables por sucursal, cálculo de rotación 30d y días restantes, botón *"Pedir a Matriz"* (también encolable offline), **surtido parcial** y **Matriz Multi-Sucursal** para Admin.
- **Etapa 4E — Pagos (Tarjeta/Transferencia/Mixto) y Adaptador de Cajón de Dinero (COMPLETADA):**
  - [x] Captura de `auth_code`, `card_last4`, `bank_name`, `transfer_reference`, confirmación de transferencia (`verified` / `pending_verification`) y bandeja de verificación + discrepancias en `/pos/terminals`.
  - [x] Regla `should_open_drawer` (`cash_amount > 0`) reflejada en UI y adaptador desacoplado `resources/js/utils/printerAdapter.js` (listo para puente local ESC/POS en Windows).
  - [x] Compartir ticket digital por WhatsApp desde `/pos` (Plan B móvil/tablet sin luz).

- **Etapa 4F — Rediseño POS Pantalla Completa (estilo OXXO / Farmacias Guadalajara) y Seguridad Cajero (COMPLETADA):**
  - [x] Redirección de `/` según rol en `DashboardController` (`cajero` → `/pos`, `gerente_sucursal` → `/supervisor`, `vendedor_zona` → `/zona`, `surtidor`/`repartidor` → `/warehouse/fulfillment`).
  - [x] Vinculación persistente de equipo a caja (`POST /pos/terminals/{terminal}/bind-device` + cookie `dulceria_device_uuid`) y desvinculación solo para Admin/Gerente.
  - [x] Migración `2026_12_19_100004_add_aisle_location_to_inventory_stocks` (`aisle_location` por sucursal) y endpoint `GET /pos/product-lookup` (pasillo + existencias en todas las sucursales/Matriz).
  - [x] `resources/js/Pages/Pos/Index.vue` en **pantalla completa sin menú lateral**: pantalla dedicada de *Inicio de Turno* (logo, saludo, reloj en vivo, caja vinculada, botones de fondo inicial y botón grande `INICIAR TURNO`), tabla de ticket enfocada a escáner/teclado, cuentas en espera (`F6` persistidas en `localStorage`), barra inferior de teclas `F1`–`F12` (menú `F1`, escáner `F2`, verificador de precio `F3`, ubicación/otras sucursales `F4`, espera `F6`, tickets `F8`, catálogo visual `F9`, Corte X/Z `F10`, cobrar `F12`) y billetes rápidos.
  - [x] **Promociones, presentaciones fijas y tiempo real (Reverb):** migración `2026_12_19_100005_add_promo_fields_to_product_presentations` (`promo_active`, `promo_badge`, `promo_message`), cada presentación como artículo distinto sin `<select>` editable en el ticket, modal bloqueante de aviso de promoción (solo cierra con `Enter`, `Escape` o `X`), fix reset `RECIBIDO`/`CAMBIO` a `$0.00`, evento `PosTerminalUpdated` por Reverb (canal `pos.monitor`) en `/pos/terminals` y `/supervisor`, resguardos de cierre (`beforeunload`, modal al cerrar sesión con turno abierto, `sendBeacon` con `closing: true` y botón Pantalla completa).
  - [x] **Flujo de cobro refinado:** panel derecho limpio (Total gigante + botón `COBRAR (F12)`), **Modal de Cobro** predeterminado en Efectivo (input autoenfocado, billetes rápidos, cambio en vivo, validación de faltante), **tarjeta discreta `Última venta`** (folio, total, cambio **+ alertas de stock bajo/sin stock en sistema** y botón `Avisar a supervisor (físico ≠ sistema)` que marca `has_stock_discrepancy` y notifica por Reverb; se oculta sola en **40s** o con `X`), y `ThermalTicketModal` con auto-cierre tras imprimir (`afterprint`), aviso si no detecta impresora y atajos `Enter`/`P` (imprimir) y `Esc` (cerrar sin imprimir).

### Pendiente — Etapa 5 (Empaquetado Windows, Analítica ABC/Utilidades, Tienda en Línea y Cloud)
- [ ] Dashboard de rotación ABC y utilidades por sucursal/producto/zona.
- [ ] Empaquetado opcional Windows (Tauri/Electron o agente local ESC/POS para impresión silenciosa y pulso físico al cajón RJ11).
- [ ] Alertas y controles específicos para cajeros (cuando se requiera).
- [ ] Tienda en línea y despliegue final en servidor cloud (con respaldos automáticos).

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
