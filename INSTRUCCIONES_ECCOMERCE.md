# INSTRUCCIONES E-COMMERCE — Laravel 12 + Inertia + Shopify + Dropi

Documento de referencia del proyecto. Mantener actualizado conforme evolucione la arquitectura.

---

## 1. Resumen del proyecto

E-commerce propio multi-nicho (inicialmente mono-producto por landing) con backend Laravel y front en React vía Inertia. Las órdenes se generan en mi sistema y se envían a Shopify, que a su vez las propaga a Dropi mediante su integración nativa de socios. Objetivos: control total de diseño, SEO y dominio; evitar plantillas lentas de Shopify; landings personalizadas por producto activadas desde panel admin.

**Flujo de orden:** Cliente → Landing (Inertia/React) → Form → Controller Laravel → Shopify Admin API → Dropi (vía integración Shopify).
**Por que este flujo con Shopify:** Debido a prohibiciones del sistema Dropi. Todos sus endpoints no son posibles consumirlos ni interactuar con ellos si no tienes convenio comercial.

---

## 2. Stack tecnológico

- **Backend:** Laravel 12 + PHP 8.2+
- **Frontend:** Inertia.js + React + TypeScript + TailwindCSS
- **DB:** MySQL (nativo Hostinger)
- **Hosting:** Hostinger Premium (shared)
- **CDN/Proxy:** Cloudflare gratuito al frente del dominio (obligatorio desde día 1)
- **Errores:** Sentry (tier gratuito)
- **Versionado/Deploy:** Git + `git pull` desde SSH del hosting
- **Build front:** `npm run build` en local → commit assets compilados → pull en servidor

**Por qué Inertia y no SPA puro:** mejor SEO, sin auth por tokens, mismo deploy que Laravel, build estático compatible con Hostinger (que no permite Node persistente).

---

## 3. Arquitectura: monolito modular

Un solo proyecto Laravel organizado en módulos por dominio (no microservicios). Estructura sugerida:

```
app/
├── Modules/
│   ├── Catalog/        # Productos, categorías, importación Shopify
│   ├── Landing/        # Configuración de landings activas por producto
│   ├── Orders/         # Creación, estado, conciliación
│   ├── Shopify/        # Cliente API, webhooks, mapeo
│   ├── Dropi/          # Solo lectura/conciliación (vía Shopify)
│   ├── Client/         # Reseñas verificadas, magic links, futura cuenta shadow y tracking
│   └── Admin/          # Panel administrativo
```

Cada módulo expone servicios; los controllers HTTP/Inertia los consumen. Nunca llamar APIs externas directamente desde un controller.

---

## 4. Limitaciones reales de Hostinger Premium

| Recurso              | Límite           | Implicación práctica                          |
|----------------------|------------------|------------------------------------------------|
| PHP workers          | 40               | ~40 peticiones HTTP concurrentes uncached     |
| RAM                  | 2 GB             | Cuello de botella en picos                    |
| CPU                  | 1 core           | Mantener uso bajo 80% en horas pico           |
| Conexiones MySQL     | 50 max           | Apretará antes que los PHP workers            |
| Visitas mensuales    | ~25.000          | Techo declarado del plan                      |
| Inodos               | 400.000          | Suficiente; vigilar logs y caché              |
| Cronjobs             | Ilimitados       | Habilita la estrategia de colas               |
| Procesos persistentes| **No permitidos**| No hay queue:work 24/7 ni Reverb              |
| WebSockets entrantes | **No permitidos**| Solo salientes; Reverb queda en opcion.       |

**Cuándo migrar a VPS:** cuando se vean 503/504 sostenidos, CPU >80% recurrente, o se requieran WebSockets entrantes. Hostinger VPS desde ~$6 USD/mes; migración sin cambios de código.

---

## 5. Base de datos (MySQL)

### Reglas obligatorias

- **Pool de conexiones controlado.** Cerrar conexiones rápido. Evitar `persistent => true` en `config/database.php` (consume slots del límite de 50).
- **Idempotencia en órdenes.** Tabla `orders` con columna `idempotency_key UNIQUE` generada antes de llamar a Shopify. Si el cliente reintenta, se devuelve la orden existente.
- **Snapshot local de cada orden.** No depender de Shopify como única fuente de verdad. Guardar `shopify_order_id`, `dropi_order_id`, `status_local`, `status_shopify`, `status_dropi`, `last_synced_at`.
- **Snapshot de productos importados.** Al importar de Shopify guardar `shopify_updated_at` y un `content_hash` para detectar cambios sin pisar customizaciones de landing.
- **Índices.** En `idempotency_key`, `shopify_order_id`, `status_local`, `created_at`. Sin esto, conciliación se vuelve lenta rápido.
- **Migrations versionadas.** Nunca tocar la DB manualmente desde phpMyAdmin en producción.

### Tablas mínimas iniciales

`users`, `products`, `product_variants`, `landings`, `orders`, `order_items`, `reviews`, `review_invitations`, `webhook_events`, `jobs`, `failed_jobs`, `cache`.

> `products` usa **soft-delete obligatorio** (`deleted_at`). Garantiza que `products.id` sea estable de por vida y que `reviews.product_id` no quede huérfano si re-importas un producto desde Shopify.

### Schema crítico de `orders` (campos extendidos)

La tabla `orders` no es solo un snapshot — es el centro operativo del negocio. Campos obligatorios desde día 1:

**Identidad y trazabilidad**

| Columna | Tipo | Notas |
|---|---|---|
| `id` | bigint PK | |
| `idempotency_key` | string UNIQUE | Generado en cliente o en controller antes de llamar Shopify. En pedidos externos (§8.3) vale `shopify:{id del pedido en Shopify}` |
| `shopify_order_id` | string nullable indexed | Llega tras llamada exitosa a Shopify. En pedidos externos (§8.3) se guarda al importar |
| `dropi_order_id` | string nullable indexed | Si se logra extraer del payload |
| `shopify_fulfillment_id` | string nullable | ID del fulfillment de Shopify — llega vía webhook `fulfillments/create` |
| `source` | enum (`web_form`, `whatsapp_bot`, `admin_panel`, `shopify`) | KPI de canal de captura — todo canal externo entra siempre por `OrderService`. `shopify` = pedido creado fuera del backend que no se identifica como del bot (§8.3) |

**Datos del destinatario (ya no caben en un único `address` libre)**

| Columna | Tipo | Notas |
|---|---|---|
| `recipient_full_name` | string | Aparece en guía del courier |
| `recipient_id_number` | string nullable indexed | **Cédula obligatoria en el formulario web** — anti-fraude COD y exigencia de algunas transportadoras. La columna admite `NULL` solo para pedidos externos (§8.3): Shopify no tiene ese campo |
| `recipient_phone` | string | Celular para que el courier llame antes de visitar |
| `recipient_email` | string nullable indexed | Magic link de reseña + comprobantes. Obligatorio en el formulario web; `NULL` posible en pedidos externos (§8.3) |
| `recipient_department` | string | Departamento (Antioquia, Cundinamarca, Valle, etc.) |
| `recipient_city` | string indexed | Ciudad/municipio — define qué courier puede entregar |
| `recipient_neighborhood` | string nullable | Barrio — algunos couriers lo piden para zonificación |
| `recipient_address_line` | string | Calle, número, complemento (apto, casa, ref) |
| `recipient_notes` | text nullable | "Tocar timbre 3 veces", referencia de fachada |

**Estado y conciliación**

| Columna | Tipo | Notas |
|---|---|---|
| `status_local` | enum | `pending_confirmation`, `confirmed`, `sent_to_shopify`, `fulfilled`, `cancelled` |
| `status_shopify` | string nullable | Espejo del estado real en Shopify (lo actualiza el listener de webhooks) |
| `status_dropi` | string nullable | Estado canónico de Dropi (`ENTREGADO`, `RECHAZADO`, etc.) — fuente para KPI de tasa COD |
| `last_synced_at` | timestamp nullable | Última vez que la conciliación nocturna validó esta orden |
| `cancellation_reason` | enum nullable | `no_coverage`, `no_contact`, `customer_canceled`, `fraud_suspect`, `out_of_stock`, `cod_rejected`, `returned`, `other` — sin esto no hay análisis de pérdidas |
| `tracking_number` | string nullable | Número de guía del courier — capturado por webhook `fulfillments/create` y `fulfillments/update` |
| `tracking_url` | string nullable | URL de rastreo del courier — capturada junto con `tracking_number` |

**Pago y costos**

| Columna | Tipo | Notas |
|---|---|---|
| `total_amount` | numeric | Precio que ve el cliente (envío embebido) |
| `shipping_cost_internal` | numeric nullable | **Costo interno de flete estimado** para reporte de margen real. Nunca se muestra al cliente |

> **Nota sobre método de pago:** todo es COD/recaudo en MVP y fase de validación. No se modela `payment_method` como columna porque siempre valdría `cod` (YAGNI). Si en el futuro se agrega transferencia bancaria, PSE u otro método, se agrega la columna con migration cuando llegue ese requerimiento.

**Índices obligatorios:** `idempotency_key`, `shopify_order_id`, `status_local`, `created_at`, `recipient_id_number`, `recipient_city`, `(status_local, created_at)` compuesto para listados del admin.

---

## 6. Front-end (Inertia.js + React)

### Principios

- **Landing pages:** preferir Blade puro + Tailwind para SEO máximo y carga ultrarrápida. Usar React solo en componentes interactivos (formulario de pedido, galería, contador de stock, countdown).
- **Panel admin:** Inertia + React full. Aquí sí justifica SPA.
- **TypeScript estricto.** `strict: true` en `tsconfig.json`. Tipar props de Inertia con interfaces compartidas.
- **Sin localStorage/sessionStorage** para datos sensibles. Sesión vía Laravel.

### Build y deploy del front

1. `npm run build` en local
2. Commit de los assets compilados a la rama `main` (en `public/build/`)
3. SSH al hosting → `git pull origin main`
4. `php artisan migrate --force`
5. `php artisan optimize:clear && php artisan optimize`

### SEO obligatorio

- Meta tags dinámicos por producto (title, description, OG, Twitter Card).
- `sitemap.xml` generado por comando artisan, regenerado en cada importación/activación.
- URLs limpias con slug del producto. **Decidir hoy** si será `dominio.com/producto/{slug}` o subdominio por nicho — cambiarlo después destroza SEO.
- Schema.org `Product` y `Offer` en JSON-LD.

---

## 7. Manejo de colas y jobs (sin queue:work persistente)

### Estrategia: cron + `--stop-when-empty`

Crons activos en hPanel (Avanzado → Cron Jobs), ambos cada minuto (`* * * * *`):

```cron
# Scheduler de Laravel
/usr/bin/php /home/u352117811/domains/glowya.com.co/public_html/artisan schedule:run >> /dev/null 2>&1

# Worker de colas (corre cada minuto, sale cuando vacía)
/usr/bin/php /home/u352117811/domains/glowya.com.co/public_html/artisan queue:work --stop-when-empty --max-time=55 --tries=3 --backoff=10 >> /dev/null 2>&1
```

- **La cola se despacha con el segundo cron**, no desde el scheduler. No duplicar esa tarea en `routes/console.php`.
- **`schedule:run` hoy no ejecuta nada**: `routes/console.php` no tiene tareas programadas. Queda listo para cuando se agreguen (stock automático, `orders:reconcile`, sitemap).
- **`--tries=3 --backoff=10` no aplican a `SendOrderToShopifyJob`**: mandan los valores del propio job (`tries = 5`, `backoff = [10, 30, 60, 300, 900]`).

**Cómo verificar en producción (SSH):**

```bash
php artisan queue:failed    # envíos que agotaron reintentos, con su fecha de fallo
php artisan queue:retry ID  # reenviar uno concreto
```

Si un pedido queda en "Pendiente" más de unos minutos: revisar `queue:failed` (Shopify rechazó el envío) y que los dos crons sigan activos en hPanel.

### Qué va a colas (asíncrono)

- Envío de orden a Shopify (`SendOrderToShopifyJob`)
- Sincronización de estado de orden desde webhooks
- Importación de productos desde Shopify
- Envío de emails transaccionales
- **Solicitud de reseña post-entrega** (`SendReviewRequestEmailJob`, encolado +N días desde `orders/fulfilled`)
- Generación de reportes
- Reintentos de operaciones fallidas

### Qué va inline (síncrono en request)

- Validación de formulario y creación local de la orden con `idempotency_key`
- Respuesta inmediata al cliente con número de orden local

**Latencia máxima esperada:** ~1 minuto desde orden creada hasta enviada a Shopify. Aceptable para e-commerce dropshipping.

### Driver de cola

`QUEUE_CONNECTION=database` en `.env`. Redis no disponible en shared. Tabla `jobs` con índice en `queue` y `available_at`.

### Reintentos y backoff

Todos los Jobs que llamen a APIs externas implementan `tries = 5`, `backoff = [10, 30, 60, 300, 900]` segundos. Job que falle tras todos los reintentos cae a `failed_jobs` y dispara alerta a Sentry.

---

## 8. Flujo de pedidos: Laravel → Shopify → Dropi

```
┌─────────┐    ┌──────────┐    ┌───────────┐    ┌─────────┐    ┌───────┐
│ Cliente │───>│ Landing  │───>│ Laravel   │───>│ Shopify │───>│ Dropi │
└─────────┘    │ (Inertia)│    │ (orden    │    │ (Admin  │    │       │
               └──────────┘    │  local +  │    │  API)   │    └───────┘
                               │  job)     │    └─────────┘
                               └───────────┘         │
                                     ▲               │ webhook (Reverb se ira implementando despues.)
                                     └───────────────┘
```

### Reglas críticas

- **Laravel NUNCA llama a Dropi directamente.** Dropi solo acepta integraciones autorizadas; Shopify ya es el partner autorizado. Mantener este flujo resuelve el problema de IPs.
- **Shopify rate limits:** REST 40 req/s, GraphQL cost-based. Por eso todo va a colas.
- **Webhooks de Shopify** hacia un único endpoint `POST /api/webhooks/shopify` (registrado en `routes/api.php`, ruteado internamente por header `X-Shopify-Topic`). Verificación HMAC-SHA256 obligatoria vía middleware `VerifyShopifyWebhook`. Webhooks activos en producción: `orders/create`, `orders/cancelled`, `orders/updated`, `fulfillments/create`, `fulfillments/update`.
- **Modelo de pago:** 100% COD/recaudo en validación. Sin pasarela online, sin PSE, sin tarjeta. El cliente paga al courier al recibir. El form se envía al controller, controller crea orden local, encola job de envío a Shopify, redirige a página de confirmación.
- **Conciliación nocturna:** comando artisan `orders:reconcile` que compara estado local vs Shopify y marca inconsistencias para revisión manual.

### 8.1 Mapping de estados Dropi → Shopify → local

Dropi expone ~60 estados (incluye duplicados de courier). Solo mapeamos los **canónicos finales** que disparan webhooks útiles a Laravel. Los estados intermedios (`PENDIENTE`, `EN BODEGA`, `EN REPARTO`, etc.) se ignoran a propósito — no aportan info accionable y solo generan ruido de webhooks.

| Estado Dropi | Shopify Status | Por qué |
|---|---|---|
| `ENTREGADO` | `FULFILLED` | 🔴 Disparador del webhook `orders/fulfilled`. Encola `SendReviewRequestEmailJob` con timing correcto (post-entrega real, no post-generación de guía) |
| `CANCELADO` | `CANCELED` | Cancelación pre-envío. Cierre limpio sin pérdida logística. `cancellation_reason = 'customer_canceled'` |
| `RECHAZADO` | `CANCELED` | Cliente rechazó al entregar (pérdida COD). Laravel preserva el matiz en `status_dropi='RECHAZADO'` y `cancellation_reason='cod_rejected'` para KPI |
| `DEVOLUCION` | `CANCELED` | Cliente devolvió producto entregado. `cancellation_reason='returned'` |
| `INDEMNIZADA POR DROPI` | `ARCHIVED` | Caso especial: no se entregó pero Dropi te paga. No es venta ni cancelación pura — archivado. Dispara webhook `orders/closed`, no `orders/cancelled` |

**Estados Dropi explícitamente NO mapeados:** `PENDIENTE_CONFIRMACION`, `PENDIENTE`, `GUIA_GENERADA`, `GUIA_ANULADA`, `PREPARADO PARA TRANSPORTADORA`, `RECOGIDO POR DROPI`, `EN PROCESAMIENTO`, todos los `EN TRANSITO/REPARTO/BODEGA`, `NOVEDAD SOLUCIONADA`, `EN ESPERA DE RX`, `EN CONFIRMACIÓN TELEFÓNICA`, y todos los duplicados de courier (`ENTREGADA`, `ENTREGA EXITOSA`, `REPORTADO ENTREGADO`, `ENTREGA VERIFICADA`, etc. — Dropi normalmente los consolida en `ENTREGADO`).

**Validación empírica obligatoria:** este mapping es teoría hasta que el primer pedido real recorra el flujo completo. En el MVP, loguear **todos los webhooks** de Shopify con payload completo a un archivo durante el ciclo de vida de los primeros 5-10 pedidos. Si un estado importante no dispara webhook, agregar excepción al mapping. Si un webhook se dispara por algo no querido, quitar mapping.

### 8.2 Flujo de confirmación y captura multi-canal

```
┌─────────────┐
│ Form web    │──┐
├─────────────┤  │
│ Bot WhatsApp│──┼──> POST /api/orders ──> OrderService::createFromPayload($payload, $source)
├─────────────┤  │           ↓
│ Admin manual│──┘    Orden local + idempotency_key + status_local='pending_confirmation'
└─────────────┘            ↓
                      SendOrderToShopifyJob (cola, financial_status='paid' incluso COD)
                           ↓
                      Shopify Admin API
                           ↓
                      Dropi (vía app oficial) — orden cae en PENDIENTE_CONFIRMACION
                           ↓
                      Confirmación manual (MVP) o bot WhatsApp (post-MVP)
                           ↓
                      Selección de courier: Dropi auto-filtra los disponibles por ciudad;
                      operador elige entre los habilitados
                           ↓
                      Dropi: GUIA_GENERADA → ... → ENTREGADO
                           ↓
                      Webhook orders/fulfilled → Laravel
                           ↓
                      SendReviewRequestEmailJob encolado +N días
```

**Reglas de captura:**

- **Toda orden que nace en GlowYa pasa por `OrderService::createFromPayload($payload, $source)`.** Único punto de entrada para form web, admin manual y cualquier canal que llame al backend. La única excepción son los pedidos que nacen en Shopify, que entran por `OrderService::importFromShopify()` (§8.3).
- **`source` se persiste en `orders.source`** para atribución por canal (KPI de ROAS por origen).
- **No se valida cobertura en el formulario.** El cliente puede pedir desde cualquier ciudad; el operador valida cobertura al confirmar en Dropi. Si la ciudad no tiene courier disponible, se cancela con `cancellation_reason='no_coverage'`. Esta decisión privilegia conversión sobre filtrado preventivo.
- **No hay tabla `coverage_cities`.** Dropi mismo expone los couriers disponibles por ciudad al momento de generar guía — esa es la fuente de verdad, no una réplica nuestra.
- **Confirmación telefónica:**
  - **MVP:** manual desde panel Dropi (operador llama, valida intención y dirección, asigna courier).
  - **Post-MVP:** WhatsApp Business API + agente IA (Lucidbot, Chatea Pro u otro). Decisión de proveedor diferida — ver futura sección dedicada.
- **`financial_status` no se setea desde Laravel** — se deja en el default de Shopify (`pending`), porque refleja la realidad: el cliente todavía no pagó (lo hará al courier).
- **Checkbox "Sincronizar órdenes pagadas automáticamente" en Dropi: DESMARCADO.** Como no habrá nunca un `financial_status='paid'` real (es todo COD), si quedara marcado Dropi no recogería ninguna orden. Desmarcarlo permite que Dropi se traiga todas las órdenes nuevas y caigan en `PENDIENTE_CONFIRMACION` para confirmación manual.

**Regla de adopción de canales externos (actualizada 14 nov 2026):** una integración de captura (bot WhatsApp, call center, marketplace) se acepta si el pedido queda registrado en GlowYa por una de estas dos vías:

1. Llama a `POST /api/orders` de GlowYa (endpoint todavía pendiente, ver §13), o
2. Crea el pedido en Shopify, de donde el backend lo captura por el webhook `orders/create` (§8.3). Es la vía elegida para el bot de Chatea Pro.

Si un proveedor solo permite push directo a Dropi, sin pasar por Shopify ni por el backend, se descarta por la pérdida de propiedad de cliente.

### 8.3 Pedidos creados fuera del backend (webhook `orders/create`)

Desde el 14 nov 2026 el backend registra también los pedidos que nacen directamente en Shopify: los que cree el bot de WhatsApp con su propia app de Shopify y los que se creen a mano en el panel de la tienda.

```
Bot WhatsApp / pedido manual ──> Shopify crea el pedido ──> Dropi (PENDIENTE_CONFIRMACION)
                                       │
                                       └─ webhook orders/create
                                              ↓
                                  POST /api/webhooks/shopify (HMAC verificado)
                                              ↓
                                  ShopifyWebhookController::handleOrderCreated()
                                              ↓
                                  OrderService::importFromShopify($payload)
                                              ↓
                                  Orden local con status_local='sent_to_shopify'
                                  (NO se encola SendOrderToShopifyJob)
```

**Reglas de la importación:**

- **Nunca se reenvía a Shopify.** El pedido ya existe allí; encolar `SendOrderToShopifyJob` lo duplicaría en Shopify y en Dropi.
- **Los pedidos propios se ignoran.** `SendOrderToShopifyJob` etiqueta todo lo que envía con `glowya`; si el webhook trae esa etiqueta, responde `{"status":"ignored"}` porque la orden ya está en la DB.
- **Una entrega repetida no duplica.** La orden se guarda con `idempotency_key = shopify:{id}`; si Shopify reintenta el webhook, responde `{"status":"already_exists"}`.
- **Origen (`orders.source`):** `whatsapp_bot` si el `app_id` del pedido coincide con `SHOPIFY_BOT_APP_ID`, o si el pedido trae la etiqueta `SHOPIFY_BOT_TAG` (por defecto `whatsapp`). Cualquier otro pedido externo queda como `shopify`.
- **Datos del destinatario:** se toman de `shipping_address`; si falta, de `billing_address`; si falta, de la dirección por defecto del cliente. `province` → departamento, `address2` → barrio, `address1` → dirección. El celular se guarda en 10 dígitos (se quita el indicativo 57). La cédula queda en `NULL`.
- **Productos:** cada línea se enlaza con `products` por `shopify_variant_id`. Si el producto no está importado, la línea se guarda igual con `product_id = NULL` y el título que envía Shopify.
- **Seguimiento posterior:** los webhooks de guía, actualización y cancelación actualizan estas órdenes igual que las demás, porque las buscan por `shopify_order_id`.

**Solo llegan pedidos reales, no borradores.** Shopify no dispara `orders/create` por un borrador sin completar. La integración de Chatea Pro pide permisos de borradores (`write_draft_orders`), así que el bot debe completar el borrador para que el pedido exista y llegue al backend.

**Cómo identificar los pedidos del bot.** Cada importación deja en `storage/logs/laravel.log` la línea `[Webhook] External order imported` con `shopify_source_name`, `shopify_app_id` y `shopify_tags`. Con el primer pedido real del bot se decide qué variable configurar:

| Lo que trae el pedido del bot | Qué configurar en `.env` |
|---|---|
| Un `shopify_app_id` propio de la app de Chatea Pro | `SHOPIFY_BOT_APP_ID=<ese id>` |
| `shopify_app_id = 1354745` (app de borradores de Shopify, la misma de un pedido manual) | No sirve para distinguirlo: el bot debe añadir una etiqueta al pedido y esa etiqueta va en `SHOPIFY_BOT_TAG` |

Referencia: un pedido creado a mano en el panel llega con `source_name = shopify_draft_order`, `app_id = 1354745` y sin etiquetas.

**Credenciales del bot:** Chatea Pro se conecta con una app de Shopify propia, creada solo para él. No se le entregan el Client ID ni el Client Secret de la app del backend: ese secret es además el respaldo de la verificación de webhooks (§15).

**Estado al 14 nov 2026:**

- Verificado en producción con un pedido manual (orden local #12, `source = shopify`).
- Pendiente: conectar Chatea Pro, comprobar que completa los borradores y definir cómo se identifican sus pedidos.
- Tests: `tests/Feature/Shopify/ShopifyOrderCreatedWebhookTest.php`.

---

## 9. WebSockets / tiempo real

**No disponible en Hostinger Premium para conexiones entrantes.** Alternativas para el panel admin:

- **MVP:** polling cada 10-15s con `setInterval` en React (suficiente).
- **Crecimiento:** Pusher tier gratuito (100 conexiones concurrentes, 200k mensajes/día).
- **Largo plazo:** VPS + Laravel Reverb cuando el volumen lo justifique.

No invertir tiempo en Reverb hasta migrar a VPS.

---

## 10. Deployment

### Local → GitHub → Hostinger

1. Desarrollo local con `php artisan serve` + `npm run dev`
2. Build front: `npm run build`
3. Commit (incluyendo `public/build/`)
4. Push a `main`
5. SSH al hosting:
   ```bash
   cd ~/htdocs/dominio
   git pull origin main
   composer install --no-dev --optimize-autoloader
   php artisan migrate --force
   php artisan config:cache
   php artisan route:cache
   php artisan view:cache
   php artisan event:cache
   ```

### Variables de entorno

`.env` nunca en git. Configurar manualmente la primera vez en el hosting. Mínimo requerido: `APP_KEY`, `DB_*`, `SHOPIFY_STORE`, `SHOPIFY_API_VERSION`, `SHOPIFY_ACCESS_TOKEN`, `SHOPIFY_API_KEY`, `SHOPIFY_API_SECRET`, `SHOPIFY_WEBHOOK_SECRET`, `SENTRY_LARAVEL_DSN`. Opcionales, para reconocer los pedidos del bot de WhatsApp (§8.3): `SHOPIFY_BOT_APP_ID`, `SHOPIFY_BOT_TAG`. Las credenciales Shopify cambian según entorno: local apunta a la dev store (Glofit CO — `glofit-shop.myshopify.com`), producción apunta a la tienda real (`glowya-8.myshopify.com`).

### Caché de Laravel

En producción siempre `config:cache`, `route:cache`, `view:cache`. Limpiar (`optimize:clear`) tras cada deploy y volver a cachear.

---

## 11. Mitigación de riesgos prioritarios

| Riesgo                                | Mitigación                                              |
|---------------------------------------|----------------------------------------------------------|
| Doble click en pagar genera 2 órdenes | La landing envía `idempotency_key` (UUID oculto, partial `landings/partials/order-form-protection`) + botón bloqueado al enviar; `OrderService` devuelve la orden existente si la clave se repite |
| Bots envían pedidos basura por el formulario | Validación estricta en `StorePublicOrderRequest` (departamento de lista, celular y cédula con formato) + honeypot + `throttle:5,1` |
| Tienda Shopify congelada por plan vencido (pasó may–nov 2026: API devuelve `402 Unavailable Shop`) | Alertas de fallos (Sentry, pendiente) + revisar `queue:failed` |
| Shopify caído → orden perdida         | Job con reintentos + tabla `failed_jobs` + alerta       |
| Webhook de Shopify se pierde          | Comando `orders:reconcile` nocturno                      |
| Pico de tráfico tumba PHP workers     | Cloudflare + caché de landings públicas                  |
| MySQL connections agotadas            | Sin `persistent`, queries cortas, índices                |
| Cambio de producto en Shopify pisa landing | `content_hash` + flag manual de "permitir overwrite" |
| Dropi rechaza IP                      | Nunca llamar Dropi directo; siempre vía Shopify          |
| Reseñas falsas / spam de competencia  | Magic link firmado vinculado a `order_item_id` + moderación admin obligatoria (`status = pending` por defecto) |
| Re-importar producto deja reseñas huérfanas | Soft-delete + upsert por `shopify_product_id` mantiene `products.id` estable |
| Pérdida COD sin métrica (no se distingue rechazo vs no-cobertura vs fraude) | Columna `orders.cancellation_reason` con enum cargado manual o por webhook |
| Lógica de creación duplicada en form web vs bot WhatsApp vs admin | Todo pasa por `OrderService`: `createFromPayload()` para lo que nace en GlowYa, `importFromShopify()` para lo que nace en Shopify (§8.3) |
| Webhook rechazado por firma sin dejar rastro (pasó el 14 nov 2026: el secreto de producción no coincidía con el de Shopify) | `VerifyShopifyWebhook` registra `[Shopify Webhook] Firma inválida` antes del 401; diagnóstico en §15 |
| Pedido externo importado dos veces o reenviado a Shopify | `idempotency_key = shopify:{id}` + etiqueta `glowya` en los pedidos propios + `importFromShopify()` no encola el job (§8.3) |
| Estado Dropi no mapeado pasa silencioso (orden colgada) | Mapping mínimo §8.1 + logging empírico de webhooks en primeros 5-10 pedidos reales |
| Bot externo crea órdenes directo en Dropi (regalando cliente al canal) | Regla de adopción §8.2: el canal debe llamar a `/api/orders` o crear el pedido en Shopify, donde lo captura `orders/create` (§8.3); los que no, se descartan |

---

## 12. Roadmap de escalabilidad

**Fase 1 — Validación (0-6 meses):** Hostinger Premium, mono-producto, polling para admin, sin Pusher. Foco en SEO y conversión.

**Fase 2 — Crecimiento (6-12 meses):** Multi-producto activo, Pusher para admin si se justifica, primer audit de performance. Posible migración a Hostinger Business si se acerca al techo de visitas.

**Fase 3 — Escala (12+ meses):** Migrar a VPS Hostinger ($6-10/mes) o DigitalOcean. Habilitar Redis, queue workers persistentes con Supervisor, Reverb para tiempo real. Considerar separar admin en subdominio con su propio recurso.

**Reglas para que la migración a VPS no duela:**

- Todo en variables de entorno desde el día 1.
- Nada hardcoded a paths de Hostinger.
- Storage en `storage/app/public` con symlink, nunca en rutas absolutas.
- Logs vía Sentry, no dependiendo del sistema de archivos del shared.
- Código sin asumir extensiones específicas de Hostinger.

---

## 13. Checklist de inicio del proyecto

> Estados contrastados contra el código y contra producción el **12 nov 2026**. Varios ítems que figuraban como hechos no existían en el repositorio y pasaron a `[PENDING]`.

- [X] Crear repo Git, estructura modular base
- [PENDING] Configurar Cloudflare frente al dominio
- [X] Crear app en Shopify Partners y obtener credenciales
- [PENDING] Crear cuenta Sentry y configurar `sentry/sentry-laravel`
- [X] Implementar tabla `orders` con `idempotency_key`
- [X] Implementar `SendOrderToShopifyJob` con reintentos
- [X] Configurar crontab con `schedule:run` + `queue:work --stop-when-empty` — ambos activos en hPanel cada minuto (confirmado 12 nov 2026, comandos en §7)
- [X] Implementar verificación HMAC de webhooks Shopify (`VerifyShopifyWebhook` middleware — HMAC-SHA256 con `SHOPIFY_WEBHOOK_SECRET`)
- [PENDING] Implementar comando `orders:reconcile`
- [PENDING] SEO base: las landings ya tienen meta tags, Open Graph y canonical; faltan `sitemap.xml` (hoy 404), JSON-LD `Product`/`Offer` y meta completos en el home
- [X] Definir estructura de URLs — decidido: subcarpeta plana `glowya.com.co/{slug}` (§17)
- [PENDING] Tablas `reviews` y `review_invitations` con FK a `order_items` y `products` — no existe la migración ni el módulo `Client`
- [PENDING] `SendReviewRequestEmailJob` con magic link (`URL::temporarySignedRoute`, 30 días)
- [PENDING] Vista pública de formulario de reseña (sin auth, validada por firma)
- [PENDING] Cola de moderación de reseñas en panel admin (aprobar / rechazar / spam)
- [PENDING] Decidir storage de fotos de reseña (Cloudflare R2 / Bunny vs `storage/app/public`) — variable `REVIEWS_DISK`
- [PENDING] Sección "Confía en nosotros" en home con reseñas globales aprobadas (cacheada)
- [X] Tabla `orders` con todos los campos extendidos del §5 (recipient_*, source, cancellation_reason, shipping_cost_internal)
- [X] `OrderService::createFromPayload($payload, $source)` como único punto de creación de órdenes
- [PENDING] Endpoint `POST /api/orders` autenticado por API key (placeholder para bot WhatsApp post-MVP) — en espera: no se construye hasta tener las APIs de Chatea Pro y haber definido el token que usarán
- [X] Captura de pedidos creados fuera del backend por webhook `orders/create` (§8.3) — verificado en producción el 14 nov 2026 con un pedido manual
- [PENDING] Conectar Chatea Pro con una app de Shopify propia y comprobar que completa los borradores (si no, sus pedidos no llegan al backend)
- [PENDING] Definir cómo se reconocen los pedidos del bot: `SHOPIFY_BOT_APP_ID` o etiqueta `SHOPIFY_BOT_TAG` (§8.3)
- [PENDING] Validar con un pedido real los webhooks de guía y cancelación — hasta el 14 nov 2026 producción no había aceptado ningún webhook, así que esos handlers solo están probados con tests
- [PENDING] Configurar mapping Dropi↔Shopify según §8.1 (5 estados canónicos)
- [X] **Desmarcar** "Sincronizar órdenes pagadas automáticamente" en panel Dropi (todo es COD)
- [PENDING] Logger temporal de payloads **completos** de webhooks Shopify — `ShopifyWebhookController::handle()` hoy solo logea topic + `shopify_order_id`; §8.1 pide el payload entero durante los primeros 5-10 pedidos
- [PENDING] Política de envío gratis embebido (§16) reflejada en la tabla `products` o configuración de catálogo
- [x] Módulo `Landing` con tabla `landings` (slug, blade_view, product_id, is_active) — §17
- [x] Convención `resources/views/landings/{slug}.blade.php` ↔ `landings.blade_view`
- [x] Catch-all dinámico `/{slug}` al final de `web.php` con regex `[a-z0-9-]+`
- [x] Admin UI Inertia (`/admin/landings`) para toggle activo/inactivo
- [PENDING] `view()->exists()` defensivo en `PublicLandingController` antes de renderizar — no está implementado; una blade borrada daría 500 al público
- [PENDING] Reserved-slugs list validada en `LandingService::create/update` — no existe la lista ni los métodos `create`/`update` (las landings se insertan por migración)
- [PENDING] Comando `php artisan landing:make {slug} --product={id}` — no existe; crearlo cuando llegue la landing #3
**Agregado en la revisión del 12 nov 2026** (no estaba en el checklist original):

- [X] Validación estricta del formulario público en `StorePublicOrderRequest` (departamento de lista cerrada, celular colombiano, cédula numérica) + honeypot + `throttle:5,1` — tras el spam de bots de jul–oct 2026
- [X] Protección de doble envío: la landing manda `idempotency_key` y bloquea el botón (partial `landings/partials/order-form-protection`, incluirlo en toda landing nueva)
- [X] `SendOrderToShopifyJob` no envía órdenes con `status_local = 'cancelled'` (permite cancelar spam antes de que salga a Shopify/Dropi)
- [X] Tests del flujo de pedido público (`tests/Feature/Orders/PublicOrderTest.php`)
- [PENDING] Alerta cuando un envío a Shopify agota reintentos (hoy solo queda en el log; la tienda estuvo congelada may–nov 2026 sin que nadie se enterara)
- [PENDING] Sincronización automática de stock: programar `shopify:import-products` en `routes/console.php` (hoy solo se actualiza con "Sincronizar todo")
- [PENDING] Píxel de medición en las landings (Meta / TikTok / Google Analytics) — sin esto no se puede medir qué anuncio vende
- [PENDING] Política de privacidad / aviso de tratamiento de datos (se pide cédula, celular y correo) y enlace real de WhatsApp (los mensajes de error lo mencionan pero no existe)
- [PENDING] Quitar el fallback `Product::first()` en `PublicLandingController` y `PublicOrderController`: una landing sin `product_id` vende el primer producto de la tabla sin avisar
- [PENDING] Acciones en el panel de órdenes (cancelar, reenviar a Shopify); hoy es solo lectura
- [PENDING] Pedido real de prueba en producción seguido hasta "entregado" para validar el mapping de §8.1
- [PENDING] Arreglar o eliminar los 3 tests heredados que fallan (`RegistrationTest` ×2 — el registro está desactivado — y `ExampleTest`)

---

## 14. Módulo Client / Reseñas

Módulo dedicado al ciclo de vida de reseñas verificadas y futuras funcionalidades orientadas al cliente final (cuenta shadow, tracking de pedido en mi dominio, repeat purchase). Foco actual: capturar reseñas reales post-entrega sin obligar al cliente a registrarse.

### Decisiones cerradas

- **Reseña por producto, no por orden.** Si una orden incluye combo (varios productos), el cliente califica cada producto por separado. Esto mantiene el rating de cada producto limpio y permite reusar reseñas pasadas cuando el producto vuelve a importarse en una nueva landing.
- **Sin registro obligatorio.** Compra como invitado. La identidad se valida con un magic link firmado enviado al email del pedido.
- **Moderación obligatoria.** Toda reseña entra como `pending`. Solo se vuelve pública cuando admin la aprueba (`approved`).
- **Almacenamiento en mi sistema, no en Shopify.** Independiente del proveedor; sigue funcionando si en el futuro migro fuera de Shopify.

### Flujo end-to-end

```
1. Cliente compra (form guest) → orden creada con email + idempotency_key
2. Webhook orders/fulfilled de Shopify → snapshot status_shopify = fulfilled
3. Job programado a +N días desde fulfilled → SendReviewRequestEmailJob por cada order_item
4. Email lleva URL firmada (URL::temporarySignedRoute) válida 30 días
5. Cliente abre link → formulario público (rating, comentario, foto opcional)
6. Submit → reviews.status = 'pending', verified_purchase = true
7. Admin revisa en panel → approved | rejected
8. approved → visible en ficha de producto y en sección "Confía en nosotros" del home
```

### Schema de `reviews`

| Columna | Tipo | Notas |
|---|---|---|
| `id` | bigint PK auto | |
| `order_item_id` | bigint FK → `order_items.id` | UNIQUE — una reseña por línea de orden |
| `product_id` | bigint FK → `products.id` | Denormalizado para queries rápidas en landing/home |
| `email_user` | string indexed | Email del comprador |
| `name_user` | string | Nombre mostrado en la reseña |
| `rating` | tinyint 1-5 | Sin esto no hay promedio ni filtro por estrellas |
| `comment` | text | |
| `photo_path` | string nullable | Path/URL al storage definido por `REVIEWS_DISK` |
| `status` | enum('pending','approved','rejected') | Default `pending` |
| `verified_purchase` | bool default true | Garantizado por la firma del magic link |
| `ip_address` | string nullable | Detección de abuso |
| `user_agent` | string nullable | Detección de abuso |
| `created_at` / `updated_at` | timestamps | |

**Índices:** compuesto (`product_id`, `status`) para "reseñas aprobadas por producto", `email_user`, `created_at`.

### Schema de `review_invitations` (medición de funnel)

No guarda el token — la firma es la verdad. Solo registra eventos para medir conversión del email de reseña.

| Columna | Tipo | Notas |
|---|---|---|
| `id` | bigint PK | |
| `order_item_id` | bigint FK UNIQUE | Una invitación por línea |
| `sent_at` | timestamp | |
| `opened_at` | timestamp nullable | |
| `submitted_at` | timestamp nullable | |
| `created_at` / `updated_at` | timestamps | |

### Magic link

- Generado con `URL::temporarySignedRoute('reviews.create', ['order_item' => $id, 'email' => sha1($email)], now()->addDays(30))`.
- Validación automática por Laravel; sin tabla de tokens ni gestión manual.
- Al abrir, validar que **no exista ya** un `review` para ese `order_item_id`. Si existe, mostrar pantalla de "ya calificaste este producto".

### Storage de fotos

- Resize obligatorio en upload: max 1200px lado mayor, peso <500 KB.
- Variable de entorno `REVIEWS_DISK` para no acoplar código a la decisión.
- **Decisión pendiente:** Cloudflare R2 / Bunny CDN (recomendado, encaja con Cloudflare ya en uso) vs `storage/app/public/reviews/{year}/{month}/` (MVP barato, pero come inodos del shared).

### Reusabilidad entre re-importaciones

`products` aplica **soft-delete obligatorio** + upsert por `shopify_product_id` al importar. Esto garantiza que `products.id` sea estable de por vida → `reviews.product_id` nunca queda huérfano. Si re-activo un producto que ya tuvo reseñas, aparecen automáticamente en la nueva landing sin código adicional.

### Sección "Confía en nosotros" del home

Query global con reseñas aprobadas de distintos productos:

```sql
SELECT r.*, p.name, p.slug
FROM reviews r
JOIN products p ON p.id = r.product_id
WHERE r.status = 'approved' AND r.rating >= 4
ORDER BY r.created_at DESC
LIMIT 12
```

Cacheable 10-15 min en driver `cache` (database) para no pegarle al MySQL en cada visita al home.

### Panel admin (cola de moderación)

`Modules/Admin` consume `ReviewService` de `Modules/Client`. Vistas mínimas:

- Lista de pendientes con badge de conteo en sidebar.
- Detalle: rating, comentario, foto, datos del cliente, link a la orden original.
- Acciones: **aprobar** / **rechazar** / **marcar spam**.

### Frontera entre módulos

- `Modules/Client` es **dueño** del modelo `Review`, migrations, jobs, controllers de magic link y formulario público.
- `Modules/Catalog` y `Modules/Landing` consumen vía `ReviewService::getApprovedForProduct($productId)`.
- `Modules/Admin` consume vía `ReviewService::pending()`, `approve($id)`, `reject($id)`.
- **Ningún módulo accede al modelo `Review` directamente** — siempre vía servicio. Esto deja libertad de cambiar el almacenamiento (cache, externo) sin tocar fuera de `Client`.

### Roadmap del módulo (no implementar ahora)

- Cuenta "shadow" auto-creada al comprar, activable por el cliente desde el mismo magic link para ver historial.
- Tracking del pedido en mi dominio (proxy de info de Shopify/Dropi) detrás del mismo magic link → razón fuerte para que abran el email.
- Cupón de descuento en email post-reseña para fomentar repeat purchase.
- Migrar `reviews` a `order_item_id` siempre se mantiene; ya está así desde día 1, así que combos no requieren migración futura.

---

## 15. Setup de Shopify Partners y conexión — COMPLETADO

### Tiendas y entornos

| Entorno | Tienda | Dominio Shopify | Notas |
|---|---|---|---|
| **Producción** | GlowYa | `glowya-8.myshopify.com` | Tienda real con Dropi conectado + webhooks activos hacia `glowya.com.co` |
| **Desarrollo** | Glofit CO (Dev Store) | `glofit-shop.myshopify.com` | Dev store para pruebas locales. Mismo flujo, distinta app y tokens |

Cada entorno tiene su propia app custom instalada con tokens independientes. El `.env` local apunta a la dev store; el `.env` en Hostinger apunta a la tienda real. Las credenciales **nunca se mezclan** — el switch se hace cambiando las 6 variables `SHOPIFY_*` en `.env`.

### App custom y OAuth

- La app **GlowYa** (producción) se creó en Shopify Partners y se instaló en `glowya-8.myshopify.com`.
- El `ACCESS_TOKEN` se obtuvo mediante una ruta OAuth temporal en `routes/web.php` durante la instalación (endpoint de redirect que captura el token y lo muestra). Esa ruta se eliminó post-instalación.
- **Scopes concedidos:** `read_fulfillments`, `read_inventory`, `read_orders`, `write_orders`, `read_products`. Sin `write_products` (Shopify es source-of-truth del catálogo, Laravel solo lee/only-read).
- **API version:** `2026-04`.
- **Dev store:** configurado con país Colombia (no US) para que Dropi funcione correctamente en moneda, dirección y validación de envío.

### Variables de entorno (`.env`)

```
SHOPIFY_STORE=glowya-8.myshopify.com       # (o glofit-shop.myshopify.com en dev)
SHOPIFY_API_VERSION=2026-04
SHOPIFY_ACCESS_TOKEN=shpat_xxxxx            # Token de la app instalada
SHOPIFY_API_KEY=xxxxx                       # Client ID de la app
SHOPIFY_API_SECRET=shpss_xxxxx              # Client Secret de la app
SHOPIFY_WEBHOOK_SECRET=xxxxx                # Clave de firma de webhooks (Settings → Webhooks)
SHOPIFY_BOT_APP_ID=                         # Opcional: app_id de la app de Shopify del bot (§8.3)
SHOPIFY_BOT_TAG=whatsapp                    # Opcional: etiqueta que marca un pedido como del bot (§8.3)
```

Todas mapeadas en `config/services.php` → `services.shopify.*`.

### Webhooks — configuración y verificación

Los webhooks se registraron **manualmente desde Shopify Admin → Settings → Notifications → Webhooks** (no vía API programática). Todos apuntan al mismo endpoint y envían JSON:

| Evento en Shopify | Topic (`X-Shopify-Topic`) | Handler en `ShopifyWebhookController` | Acción en `orders` |
|---|---|---|---|
| Creación de pedido | `orders/create` | `handleOrderCreated()` | Importa el pedido si nació fuera del backend (§8.3); ignora los propios |
| Cancelación de pedido | `orders/cancelled` | `handleCancelled()` | `status_local` → `cancelled` + `cancellation_reason` |
| Creación de preparación de pedido | `fulfillments/create` | `handleFulfillmentCreated()` | `status_local` → `fulfilled` + captura `tracking_number`, `tracking_url`, `shopify_fulfillment_id` |
| Actualización de pedido | `orders/updated` | `handleUpdated()` | Sincroniza `status_shopify` sin pisar `status_local` |
| Actualización de preparación de pedido | `fulfillments/update` | `handleFulfillmentUpdated()` | Actualiza tracking + marca `fulfilled` si `status = success` |

**Endpoint:** `POST https://glowya.com.co/api/webhooks/shopify`
**Ruta:** `routes/api.php` → `ShopifyWebhookController::handle()`
**Middleware:** `VerifyShopifyWebhook` — valida HMAC-SHA256 con `SHOPIFY_WEBHOOK_SECRET` (la clave de firma visible al pie de la sección Webhooks en Shopify admin).
**Routing interno:** el controller lee `X-Shopify-Topic` del header y rutea con `match` expression al handler correspondiente. Topics no reconocidos responden `200 OK` con `{"ignored": true}`.

> **Nota sobre `orders/fulfilled`:** el controller también maneja este topic como fallback, pero el evento principal para marcar fulfillment es `fulfillments/create` (disparado directamente por Dropi). `orders/fulfilled` rara vez llega como topic separado en este flujo.

> **Webhooks solo funcionan en producción** con URL pública (`glowya.com.co`). En desarrollo local no se reciben webhooks de Shopify — las pruebas de flujo completo se hacen directamente en producción contra la tienda GlowYa.

### Secreto de firma y diagnóstico de webhooks

**El secreto no es la suscripción.** `SHOPIFY_WEBHOOK_SECRET` solo sirve para comprobar la firma. Para que Shopify envíe un evento tiene que existir además su webhook en Settings → Notifications → Webhooks.

**Qué secreto firma.** Los webhooks creados en el panel se firman con la clave que aparece al pie de esa pantalla, que es de la tienda y no de la app. El middleware compara contra un único valor: `SHOPIFY_WEBHOOK_SECRET`, y si está vacío, `SHOPIFY_API_SECRET`. La app del backend no tiene webhooks registrados por API (comprobado el 14 nov 2026), así que todos se firman con la clave de la tienda.

**Si se rota la clave en Shopify,** hay que copiarla en el `.env` de producción y regenerar la caché; sin eso el backend sigue comparando contra la anterior y rechaza todo con 401:

```bash
php artisan optimize:clear && php artisan optimize
```

**Si un webhook "no llega",** revisar en este orden desde `public_html`:

```bash
# 1. ¿Qué pasó con los últimos webhooks?
grep "Shopify Webhook" storage/logs/laravel.log | tail -5

# 2. ¿Qué secreto está usando el backend? (solo los 6 primeros caracteres)
php artisan tinker --execute="echo substr((string) config('services.shopify.webhook_secret'), 0, 6);"
```

| Lo que muestra el log | Significado | Solución |
|---|---|---|
| `[Shopify Webhook] {"topic":...}` | El webhook entró y se procesó | Ninguna |
| `[Shopify Webhook] Firma inválida` con `"signature_present":true` | Shopify llega, pero el secreto no coincide | Comparar el resultado del paso 2 con la clave del panel de Shopify, corregir `.env` y regenerar la caché |
| `Firma inválida` con `"signature_present":false` | La petición no viene de Shopify (prueba manual o tráfico ajeno) | Ninguna |
| Ninguna línea nueva | Shopify no está enviando | Revisar que el webhook exista en el panel y que la URL sea exactamente `https://glowya.com.co/api/webhooks/shopify` |

No usar "Enviar notificación de prueba" de Shopify en producción con `orders/create`: el pedido de ejemplo quedaría guardado como si fuera real.

### Flujo Dropi → Shopify → Laravel (webhooks)

```
Dropi marca orden como ENTREGADO
    → Shopify recibe fulfillment
    → Shopify dispara webhook fulfillments/create
    → POST /api/webhooks/shopify (HMAC verificado por middleware)
    → ShopifyWebhookController::handleFulfillmentCreated()
    → orders.status_local = 'fulfilled'
    → orders.tracking_number + tracking_url capturados
```

### Archivos clave del sistema de webhooks

| Archivo | Rol |
|---|---|
| `routes/api.php` | Registro de ruta `POST /webhooks/shopify` con middleware HMAC |
| `Modules/Shopify/Http/Middleware/VerifyShopifyWebhook.php` | Verificación HMAC-SHA256 — prioriza `SHOPIFY_WEBHOOK_SECRET`, fallback a `SHOPIFY_API_SECRET`. Registra `Firma inválida` en el log antes de responder 401 |
| `Modules/Shopify/Http/Controllers/ShopifyWebhookController.php` | Router + handlers por topic (6 topics: orders/create, fulfilled, fulfillments/create, fulfillments/update, cancelled, updated) |
| `Modules/Orders/Services/OrderService.php` | `importFromShopify()` — convierte el pedido de Shopify en una orden local (§8.3) |
| `Modules/Orders/Database/Migrations/2026_05_10_200000_add_tracking_to_orders_table.php` | Migración que agrega `shopify_fulfillment_id`, `tracking_number`, `tracking_url` a `orders` |
| `Modules/Orders/Database/Migrations/2026_11_14_100000_allow_external_shopify_orders.php` | Migración que añade `shopify` al enum `source` y vuelve opcionales cédula y correo |
| `tests/Feature/Shopify/ShopifyOrderCreatedWebhookTest.php` | Tests del webhook `orders/create` (importación, duplicados, origen del bot, firma inválida) |
| `config/services.php` | Mapeo de variables `.env` → `config('services.shopify.*')` |


## 16. Política de envío y precios

**Modelo: envío gratis embebido en el precio del producto.**

- El cliente ve un único precio que incluye producto + flete + margen. Sin costo extra al checkout.
- Cálculo manual offline por producto+ciudad (operador estima el flete promedio para las ciudades de mayor venta y carga el precio final en `products.price`).
- **Sin lógica de cálculo de envío en código.** El campo `shipping_cost_internal` en `orders` es solo para reporte interno de margen real, no para mostrar al cliente.

**Por qué este modelo en COD Colombia:**

- Es el estándar del nicho: el cliente no espera ver flete separado, y agregarlo destruye conversión.
- Simplifica el formulario: solo cantidad, no cotizador dinámico.
- Margen sobreestimado cubre el flete promedio; las ciudades caras drenan margen pero el grueso de pedidos compensa.

**Cuándo revisar precios:**

- Reporte mensual de margen real por ciudad (`shipping_cost_internal` vs precio cobrado).
- Si una ciudad sangra margen recurrentemente → marginar esa ciudad como "cobertura limitada" o subir precio del producto en una landing dedicada.
- Si Dropi sube tarifas de courier → recalcular precios de todos los productos activos.

**Lo que NO hacemos (decisiones explícitamente descartadas):**

- ❌ Tarifa plana nacional al checkout — perdemos conversión y honestidad de precio único se rompe.
- ❌ Calculadora dinámica por ciudad/courier — agrega fricción y requiere mantener tabla de tarifas, complejidad innecesaria para el MVP.
- ❌ Tabla `coverage_cities` en DB — Dropi ya filtra couriers por ciudad disponible al confirmar; replicar es deuda de mantenimiento.

---

## 17. Módulo Landing — Convención y registry

Módulo dedicado al ciclo de vida de las landing pages públicas. El objetivo: que activar, desactivar o crear una landing no requiera tocar `web.php` ni redeploy. Toda landing existe como "pieza de marketing" con creatividad propia (HTML/CSS hardcoded en blade) + datos vivos del producto (precio, título, imagen vía DB).

### Decisiones cerradas

- **1 landing : 1 producto** (mono-producto). Combos y variants se modelarán cuando aparezcan, **sin pisar el modelo actual** (los dos casos serán ortogonales — ver Roadmap).
- **Convención de archivos:** cada landing vive en `resources/views/landings/{slug}.blade.php`. La columna `landings.blade_view` guarda la notación Laravel (ej. `landings.noil`). Pueden divergir si admin renombra el slug pero conserva la blade — flexibilidad sin acoplamiento.
- **El slug es la URL pública.** `/{slug}` se resuelve dinámicamente vía DB. La ruta es **catch-all al final de `web.php`** con regex `[a-z0-9-]+` para no pisar rutas estáticas.
- **El admin nunca toca código** para activar/desactivar. Solo toggle desde panel `/admin/landings`.
- **`is_active=false` ⇒ 404 público.** No mostrar versión "pausada" porque indexar zombies daña SEO.
- **El blade no hardcodea precio/título/imagen.** Esos vienen de `$product->*` inyectado por el controller. Solo el creativo (hero, copy del nicho, testimonios, layout) va hardcoded.

### Schema de `landings`

| Columna | Tipo | Notas |
|---|---|---|
| `id` | bigint PK | |
| `slug` | string UNIQUE | URL pública. Validar contra reserved-words list al crear/editar |
| `title` | string | Texto descriptivo para el admin (no se muestra en pública) |
| `blade_view` | string | Notación Laravel (`landings.{slug}`). Puede divergir del slug si admin renombra |
| `product_id` | bigint nullable FK → `products.id` | 1:1 mono-producto. Nullable transitorio MVP — endurecer a NOT NULL cuando admin UI fuerce asignación |
| `is_active` | bool default false | Toggle público. `false` ⇒ 404 |
| `description` | text nullable | Solo admin |
| `timestamps` | | |

**Índices obligatorios:** UNIQUE en `slug`, compuesto en `(is_active, slug)` para queries del controller público.

### Flujo end-to-end

```
1. Importar producto desde Shopify       → products table (vía ProductImporter)
2. Crear blade del landing                → resources/views/landings/{slug}.blade.php
3. Insertar row en landings               → seed/migration o admin UI futuro
                                            (slug, blade_view='landings.{slug}', product_id, is_active=false)
4. Admin activa la landing                → POST /admin/landings/{slug}/toggle → is_active=true
5. Pública sirve /{slug}                  → PublicLandingController resuelve landing + product
                                            → render blade con $landing y $product
6. Form POST /{slug}/order                → PublicOrderController → OrderService::createFromPayload
                                            → SendOrderToShopifyJob (cola) → Shopify → Dropi
```

### Datos disponibles en el blade

El controller inyecta dos variables al render:

- **`$landing`** — modelo `Landing` completo (slug, blade_view, is_active, etc.). Útil para `route('landing.order', ['slug' => $landing->slug])` en el form.
- **`$product`** — el producto asociado vía FK. Si `landing->product_id` es null, fallback a `Product::first()` (transitorio MVP). Si no hay productos en absoluto, 404.

**Regla de oro:**
- Creatividad (HTML, copy, imágenes hero del nicho) ⇒ **hardcoded en blade**.
- Datos volátiles (precio, título, imagen del producto, `shopify_variant_id` para el form) ⇒ **`$product->*`**.

Esto permite cambiar precio en Shopify y que el landing refleje el cambio sin redeploy. Y rediseñar el creativo sin afectar los datos.

### Reglas defensivas

- **`view()->exists($landing->blade_view)` antes de renderizar.** Si la blade fue borrada y la row quedó huérfana, devolver 404 + log a Sentry. **Nunca 500 al usuario público.**
- **Reserved slugs.** Lista negra centralizada en `LandingService` y validada al crear/editar:
  ```
  login, register, dashboard, admin, api, profile, webhooks, storage, up,
  password, email, verify-email, reset-password, forgot-password, logout,
  catalog, orders, products, sales, analytics
  ```
  El catch-all regex `[a-z0-9-]+` ya bloquea uppercase y barras, pero esto previene colisiones accidentales con rutas Laravel.
- **Catch-all al final de `web.php`.** Las rutas dinámicas `/{slug}` y `/{slug}/order` se declaran **después de todas las estáticas y de `auth.php`**. Nunca insertar rutas estáticas debajo del catch-all.
- **CSRF obligatorio en form POST.** El blade usa `@csrf`. El POST `/{slug}/order` está dentro del middleware web por defecto.

### Roadmap evolutivo (no implementar todavía)

**Cuando llegue el primer combo (landing con N productos):**

Agregar tabla pivote `landing_products`:

| Columna | Tipo |
|---|---|
| `landing_id` | FK → `landings` cascadeOnDelete |
| `product_id` | FK → `products` |
| `quantity` | unsigned int default 1 |
| `display_order` | unsigned int |
| `unit_price_override` | decimal(12,2) nullable |

**`landings.product_id` no se deprecia.** Las dos formas conviven y son ortogonales: si el pivote tiene rows ⇒ combo; si solo `product_id` está seteado ⇒ mono-producto. La lógica de resolución vive en `LandingService::resolveProductsFor($landing)`.

**Cuando un producto tenga variants relevantes (jabón con 3 fragancias, talla, color):**

Agregar columna `landings.product_variant_id` nullable FK. Si está seteada, **prevalece sobre `product_id`** al construir el `line_items` para Shopify (Shopify requiere `variant_id`, no `product_id`, en órdenes).

**Cuando crees la landing #3 manualmente y te canse copiar/pegar:**

Comando `php artisan landing:make {slug} --product={id} [--stub=default]`:
- Copia stub blade a `resources/views/landings/{slug}.blade.php`
- Inserta row en `landings` (slug, blade_view, product_id, is_active=false)
- Output: URL preview (`/{slug}`) + URL admin (`/admin/landings`)

**Cuando admin UI lo necesite:**

Endpoints adicionales en `Modules/Landing/Http/Controllers/Admin/LandingController`:
- `update(Landing $landing)` — editar título, descripción, asignar/cambiar `product_id`
- `destroy(Landing $landing)` — soft-delete (no perder URLs por accidente)
- `duplicate(Landing $landing)` — clonar fila + blade con nuevo slug, para A/B testing

### Lo que explícitamente NO modelamos (decisiones descartadas)

- ❌ **Editor visual de landings.** Costo de implementación inflado para 5-10 landings + 1 dev. Si el equipo crece y necesitás eso, migrá a Shogun/PageFly/GemPages — no lo construyas in-house.
- ❌ **CMS dedicado (Strapi, Sanity, Statamic).** Over-engineering para el caso. Blade + tabla `landings` cubren multi-año.
- ❌ **A/B testing automatizado por landing.** Validá manual con dos slugs (`noil` vs `noil-v2`) y comparalo en analytics. Cuando sea repetitivo, automatizá; antes, no.
- ❌ **Editor de copy desde admin (CMS-lite).** Si necesitás cambiar copy seguido, refactorizás el creativo a `$copy->*` desde DB. Pero no antes — reduce libertad creativa por una funcionalidad que probablemente nunca uses.
- ❌ **Subdominio por landing (`noil.glofit.co`).** SEO equivalente a subcarpeta en este volumen, complica DNS y Cloudflare. Mantener `glofit.co/{slug}` plano.

---

**Última revisión:** 12 noviembre 2026 — checklist §13 contrastado con el código, §7 documenta los crons reales de hPanel, §11 suma riesgos de bots, doble envío y tienda congelada  
**Stack confirmado:** Laravel 12 + Inertia.js + React + TypeScript + Tailwind + MySQL + Hostinger Premium