# 🍬 Dulcería ERP — Plataforma Integral de Distribución, Almacén, Sucursales y Ventas de Zona

> **Sistema web moderno y PWA Offline-First** diseñado para unificar en tiempo real la operación completa de una distribuidora y dulcería multi-sucursal, reemplazando sistemas locales aislados (*WinCaja / WinMenu / WinVenta*) por una arquitectura conectada desde computadoras de caja, almacén central, tablets y celulares en ruta.

---

## 🎯 Propósito del Sistema

En una operación donde **toda la mercancía llega por tráiler al Almacén General (Matriz)** y desde ahí abastece a **venta al público en Matriz, Sucursales y Vendedores de Zona**, depender de sistemas de escritorio desconectados genera quiebres de stock, pedidos capturados por mensaje y falta de visibilidad comercial.

**Dulcería ERP** resuelve esto centralizando en un solo lugar:

- **Inventario en tiempo real** por ubicación (Almacén General, Matriz Público y Sucursales), con reservas automáticas al levantar pedidos.
- **Catálogo único y costos centralizados:** actualizar el costo maestro en un solo punto recalcula márgenes y listas de precios (*Público, Mayoreo y Zona*) al instante.
- **Operación por empaques reales:** manejo estricto de **Unidad Base Mínima** (bolsa/caja con piezas, factor `1`) y **Presentaciones Cerradas** (cartón con cajas/bolsas, factor `N`), cada una con código de barras propio.
- **App móvil Offline-First para Vendedores de Zona:** permite consultar existencias, levantar pedidos y registrar abonos **sin señal de internet**, sincronizando automáticamente al recuperar conexión.
- **Surtido en vivo en Almacén:** los pedidos llegan al instante mediante WebSockets al tablero de Almacén para surtido, asignación de vehículo/chofer y notificación inmediata al vendedor.
- **Inteligencia geográfica y rutas:** registro de clientes con autocompletado de direcciones tipo Google Maps, trazado de rutas de entrega y **Mapa Comercial de Cobertura y Calor de Ventas**.

---

## 🧱 Arquitectura Tecnológica

| Capa | Tecnología | Función principal |
| :--- | :--- | :--- |
| **Backend** | Laravel 13 (PHP 8.3) | Reglas de negocio, Kardex transaccional, API de sincronización idempotente y WebSockets |
| **Frontend & UI** | Vue 3 + Inertia.js v3 + Tailwind CSS v4 | Interfaz reactiva, filtros automáticos sin recargas ni botones redundantes |
| **Offline-First PWA** | Dexie.js (IndexedDB) + `vite-plugin-pwa` | Base local `DulceriaOfflineDB`, Workbox Service Worker y cola de sincronización offline |
| **Tiempo Real** | Laravel Reverb + Laravel Echo + Redis | Alertas instantáneas bidireccionales entre Vendedores en campo y Almacén General |
| **Mapas y Rutas** | Leaflet + OpenStreetMap + Nominatim + OSRM | Pines arrastrables, autocompletado de direcciones, rutas en calle y mapas de calor |
| **Escaneo y OCR** | `useBarcodeScanner` (lector USB) + `html5-qrcode` + `tesseract.js` | Escaneo automático con pistola USB, cámara móvil y lectura de facturas XML/PDF/Imagen |
| **Base de Datos** | MySQL 8.4 | Integridad transaccional de lotes, caducidades, movimientos de inventario y saldos |
| **Infraestructura** | Docker Compose + Nginx + Cloudflare Tunnel (`cloudflared`) | Operación local en contenedores y publicación segura a dominio propio sin abrir puertos |

---

## 📐 Reglas Clave del Negocio

1. **Sin venta a granel / empaques definidos:** cada producto define su unidad mínima de venta (`factor = 1`) y presentaciones cerradas de compra/venta (`factor = N`). Todo movimiento en Kardex se convierte internamente a unidades base para garantizar exactitud entre cajas recibidas y bolsas/cajas vendidas.
2. **Apartado vs. Descuento Físico:** al levantarse un pedido de zona, el stock disponible en Almacén General queda **apartado (`quantity_reserved`)**; al completarse el surtido físico, se libera el apartado y se ejecuta el descuento definitivo en Kardex (`quantity_on_hand`).
3. **Zonas abiertas con trazabilidad ("Otra Zona"):** las zonas (*Norte, Centro, Sur, Zona 1, 2...*) clasifican la cartera y rutas, pero cualquier vendedor puede consultar y atender establecimientos de otra zona (por vacaciones o apoyo), quedando marcada automáticamente la bandera `Otra Zona` y su motivo.
4. **Control futuro de crédito por rol:** el alta de establecimientos en campo permite fijar ubicación y datos fiscales opcionales, manteniendo el límite de crédito en un bloque administrativo reservado para gerencia en la etapa de usuarios y permisos.

---

## 📖 Manual Operativo por Módulos

### 1. Panel Principal (`/`)
- KPIs en vivo de valor en Almacén General, productos activos, ubicaciones y traspasos en tránsito.
- Gráficas interactivas (`Chart.js`), alertas de caducidad próxima (60 días), stock bajo mínimo y campana global de notificaciones.

### 2. Catálogo Único, Costos y Migración (`/products`, `/categories`, `/pricing-rules`, `/catalog/import`)
- **Productos y Costos:** alta y edición en 2 columnas con soporte de 1 sola presentación o empaque compuesto (*Empaque + Piezas que trae*), lector USB automático global y calculadora rápida de costo desde cartón.
- **Reglas de Márgenes:** estandarización global o por categoría (*Público, Mayoreo, Zona*) con redondeo configurable y edición bidireccional `Precio ($) ↔ Margen (%)`.
- **Importar BD / Catálogo:** migración desde archivos **CSV, Excel (`.xlsx`/`.xls`), Access (`.mdb`/`.accdb`), `.zip` y `.sql`**, además de catálogo de referencia rápida.

### 3. Recepción de Tráilers, Almacén y Flotilla (`/purchases`, `/transfers`, `/inventory`, `/locations`)
- **Recepción de Tráilers (`/purchases`):** entrada masiva en 2 modos (*Lista General / Escaneo* y *Por Proveedor / Factura*), lectura automática de **XML CFDI, PDF, Excel/CSV o imagen OCR**, tabla comparativa `Tenemos | Lista | Llegaron | Quedará`, registro de lotes/caducidades y opción de actualizar el costo maestro global al recibir mercancía.
- **Traspasos y Flotilla (`/transfers`):** envío controlado desde Almacén General hacia Matriz Público o Sucursales (`Solicitado → En Tránsito → Recibido`), con alta rápida de vehículos, placas, chofer asignado y hora de salida.
- **Existencias y Kardex (`/inventory`):** consulta automática en tiempo real por ubicación, producto o SKU, historial de movimientos, lotes próximos a caducar y ajustes justificados.

### 4. App Vendedor de Zona Offline-First (`/zona`)
- **Buscador único autocompletable de clientes:** sin clientes preseleccionados por error; al escribir nombre, responsable o calle aparecen de inmediato las coincidencias de toda la cartera.
- **Operación Offline-First (`DulceriaOfflineDB`):** descarga catálogo, existencias de Almacén y cartera de clientes al dispositivo; permite levantar pedidos y anticipos sin internet y sincroniza idempotentemente (`client_uuid`) en `/api/zona/sync` al volver la señal.
- **Avisos en vivo desde Almacén:** cuando Almacén inicia surtido, deja listo el pedido o lo despacha a ruta, el vendedor recibe alerta visual y sonora en tiempo real con acceso directo al mapa de entrega.

### 5. Tablero de Surtido en Tiempo Real, Pedidos y Cobranza Separada (`/warehouse/fulfillment`, `/orders`, `/collections`)
- **Surtido en Almacén (`/warehouse/fulfillment`):** recepción instantánea vía Reverb WebSockets, verificación con pistola USB, ajuste de cantidades surtidas, etiqueta `Otra Zona` cuando aplica y asignación de unidad de flotilla/chofer.
- **Pedidos y Entregas (`/orders`):** seguimiento exclusivamente logístico del ciclo (`Confirmado → En Surtido → Listo para Ruta → En Entrega → Entregado`), mapa de ruta por pedido o multi-parada (Google Maps / Waze) y confirmación de entrega con firma digital en pantalla.
- **Cobranza y Saldos (`/collections`):** módulo independiente de cuentas por cobrar con cartera de clientes con adeudo, saldos pendientes por pedido, registro de abonos (`Efectivo, Transferencia, Tarjeta`) y bitácora diaria de cobros recibidos.

### 6. Cartera Geolocalizada y Mapa de Calor Comercial (`/customers`, `/coverage-map`)
- **Clientes y Zonas (`/customers`):** registro y edición con establecimiento, responsable, teléfono, RFC opcional, autocompletado de direcciones tipo Google Maps (Nominatim), botón **Mi GPS** y pin arrastrable en mapa Leaflet.
- **Mapa de Cobertura y Calor (`/coverage-map`):** tablero geográfico con 3 capas intercambiables:
  1. **Calor de Ventas ($):** concentra zonas y establecimientos de mayor facturación.
  2. **Cobertura de Clientes:** distribución de tiendas por zona y detección de zonas sin cobertura o clientes sin geolocalizar.
  3. **Demanda por Producto:** ilumina en qué puntos y zonas se vende más cada dulce específico, acompañado de ranking por zona y productos estrella.

### 7. Punto de Venta (POS) Matriz y Sucursales (`/pos`)
- **Apertura y Cortes X / Z:** apertura con fondo inicial por sucursal (`Matriz Público`, `Sucursal Centro`, `Sucursal Norte`), resumen en vivo (**Corte X**) y cierre con conteo físico y diferencia (**Corte Z**).
- **Cobro ágil por caja y pieza:** lectura automática con pistola USB o cámara, cálculo de cambio en efectivo, cobro con tarjeta, transferencia o pago mixto, descuento instantáneo en el inventario de la sucursal y ticket térmico imprimible (`58mm/80mm`).

---

## 🗺️ Etapas del Proyecto

- [x] **Etapa 0 — Base Docker, Laravel 13, Vue 3, Reverb y PWA:** entorno contenedorizado listo para operar local y publicar por Cloudflare Tunnel.
- [x] **Etapa 1 — Catálogo Único, Costos Centralizados, Almacén, Tráilers, Traspasos y Flotilla:** completada y probada.
- [x] **Etapa 2 — Vendedores de Zona Offline, Surtido en Vivo, Mapas, Calor de Ventas, Pedidos y Cobranza Separada:** completada y probada.
- [x] **Etapa 3 — Punto de Venta (POS) Matriz y Sucursales:** cobro por caja/pieza con lector USB, efectivo/tarjeta/transferencia/mixto, tickets térmicos y apertura/cortes X y Z.
- [ ] **Etapa 4 — Usuarios, Roles/Permisos y Analítica Avanzada:** perfiles operativos (`admin`, `compras`, `almacen_jefe`, `surtidor`, `cajero`, `vendedor_zona`, `repartidor`), autorización de crédito, asignación formal de rutas y tablero ABC de rotación/utilidades.
- [ ] **Etapa 5 — Tienda en Línea y Despliegue Cloud:** catálogo B2B/B2C conectado al stock central y despliegue productivo final.

---

## 🚀 Puesta en Marcha Local (Docker)

### Servicios incluidos en `docker-compose.yml`
- `app` (`dulceria_app` — PHP 8.3-FPM)
- `nginx` (`dulceria_nginx` — puerto HTTP `8080`, proxy WebSocket `/app`)
- `mysql` (`dulceria_mysql` — MySQL 8.4)
- `redis` (`dulceria_redis` — Redis 7)
- `queue` (`dulceria_queue` — Worker Laravel)
- `reverb` (`dulceria_reverb` — Servidor WebSockets)
- `vite` (perfil `dev` — Node 22 para compilación/HMR)
- `cloudflared` (perfil `tunnel` — Cloudflare Tunnel con `CLOUDFLARE_TUNNEL_TOKEN`)

### Comandos principales

```powershell
# 1. Levantar servicios principales
docker compose up -d app nginx mysql redis queue reverb

# 2. Ejecutar migraciones y datos iniciales (solo la primera vez o tras actualizar)
docker exec dulceria_app php artisan migrate
docker exec dulceria_app php artisan db:seed --class=DulceriaInitialSeeder

# 3. Compilar frontend Vue + PWA
docker compose run --rm --no-deps vite npm run build

# 4. Ejecutar suite completa de pruebas automatizadas
docker exec dulceria_app php artisan test
```

Acceso local en navegador: **`http://localhost:8080`**

### Exposición segura con Cloudflare Tunnel (opcional)

```powershell
# Configurar CLOUDFLARE_TUNNEL_TOKEN en .env y activar perfil tunnel:
docker compose --profile tunnel up -d
```

---

## 📄 Documentación Complementaria

- Consulta [PROGRESO.md](PROGRESO.md) para ver la bitácora detallada de entregas y verificación técnica por etapa.
