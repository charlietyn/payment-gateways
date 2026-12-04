# Orquestación de pagos (`Ronu\PaymentGateways\Orchestration`)

Coordinación financiera duradera sobre PostgreSQL, encima del contrato de pasarelas. Antes era el
paquete `ronu/payment-orchestration` (último candidato `0.1.0-alpha.8`); desde `0.3.0` vive en esta
biblioteca. Es PHP puro con puertos explícitos para el sujeto, la cuenta, el actor, el almacenamiento y
la entrega. No necesita ninguna entidad del producto ni una fachada de Laravel.

> **Estado:** candidato de integración sin publicar. Sólo está acreditado para Laravel 12 +
> PostgreSQL + Mercado Pago Orders. Stripe, PayPal y el refund operativo siguen deshabilitados hasta
> que tengan su gate completo.
>
> **Cuentas reales:** con `environment` `sandbox` o `live`, una cuenta Mercado Pago Checkout Pro cobra
> contra la API real. Ver [cuenta-real-mercadopago.md](cuenta-real-mercadopago.md).

## Migrar desde `ronu/payment-orchestration`

| Antes                                         | Ahora                                                   |
| --------------------------------------------- | ------------------------------------------------------- |
| `composer require ronu/payment-orchestration` | `composer require ronu/payment-gateways` (ya la incluye) |
| `Ronu\PaymentOrchestration\…`                 | `Ronu\PaymentGateways\Orchestration\…`                  |
| `Ronu\PaymentOrchestration\Laravel\…`         | `Ronu\PaymentGateways\Orchestration\Laravel\…`          |

El esquema de las tablas, los eventos y el protocolo de los workers no cambian: sólo cambian el nombre
del paquete y el namespace.

## Almacenamiento

El consumidor aporta siete tablas PostgreSQL versionadas y las mapea en su configuración. El paquete
no ejecuta migraciones al arrancar. La tabla de auditoría de reprocesos (`replays`) es opcional; sin
ella, el reproceso manual falla cerrado con `replay_audit_unavailable`.

## Checkout

- `PREPARED` y `SENDING` se persisten **antes** de la E/S remota. Un resultado ambiguo queda como
  `UNKNOWN`.
- Un reintento con la misma identidad comercial no repite un comando ya enviado.
- Captura, ledger, outbox y confirmación de la operación se confirman juntos. La entrega al producto es
  una decisión duradera aparte.
- El adaptador del producto debe deduplicar la entrega y la compensación por ID de evento.

## Refunds

- `RefundCoordinator` está **deshabilitado por defecto** y no registra ningún endpoint HTTP.
- Reserva el saldo reembolsable y confirma `SENDING` antes del transporte. Las reservas `UNKNOWN` y
  `PENDING` se conservan.
- La recuperación usa el puerto de sólo lectura `RefundEvidenceReader` con evidencia individual del
  proveedor (identidad, importe, moneda). Nunca repite un POST ni construye un movimiento a partir de
  totales agregados.
- `GatewayRefundEvidenceReader` usa el contrato opcional `Contracts\RefundLookup` para un ID de
  refund conocido. Sin ID devuelve "sin resolver" y no hace E/S: no se correlaciona por importe.
- Los permisos de lectura, los de refund y la propiedad de la cuenta se comprueban por separado.
- `ExternalRefundCoordinator` registra refunds hechos fuera de la aplicación a partir de evidencia
  individual, con comprobación de versión local. Una reserva `UNKNOWN` sin correlacionar sigue
  retenida aunque el importe coincida. PostgreSQL suma el ledger en numérico antes de convertirlo a
  entero de PHP.

## Compensación

Si el producto no está disponible, se confirma `compensation_required` antes de llamar a su
adaptador. Esa decisión es irreversible y sobrevive a los fallos del callback. El estado financiero
(`compensationState`) y el acuse del producto (`fulfillmentState`) son independientes.

## Disputas

`DisputeCoordinator` lee una `DisputeEvidence` de la cuenta histórica. El ciclo permite
`opened → won/lost` y rechaza regresiones o resultados finales contradictorios. Una disputa activa o
perdida bloquea nuevos refunds y la entrega. Los ajustes de comisión, las apelaciones y la evidencia
sin principal conocido no están soportados en v1.

## Eventos financieros

Requieren un `FinancialEventConsumer`. Sin él, el outbox los retiene con reintentos acotados. El
consumidor debe deduplicar por ID de evento estable y usar `observationVersion`, porque la entrega
concurrente puede reordenarlos. Los payloads no llevan IDs del proveedor ni cuerpos crudos.

### `payment.failed` (0.12.0)

Cuando un pago **sin cobrar** pasa a `failed` o `canceled`, el coordinador emite una vez `payment.failed`
(`{version, reference, subject, minor, currency, state}`). Es **opcional para el producto**: el worker solo
se lo entrega a un adaptador que implemente `Contracts\ReleasesUnpaidSubjects::release()`; para el resto se
da por entregado sin hacer nada (no hay alerta ni reintento). Sirve para soltar en el acto lo que el
producto retiene mientras el pago está abierto (stock, una plaza, el cupo de un local), en vez de esperar a
que caduque.

No garantiza que no llegue dinero después: con un checkout alojado (Mercado Pago Checkout Pro) el comprador
puede reintentar en la misma página tras un rechazo. Ese cobro tardío se entrega igual; el producto que ya
soltó lo retenido responde `deliver() → false` y el pago se compensa por el camino de siempre.

## Workers y cola de recuperación

- `RecoveryWorker` reconcilia los pagos y refunds pendientes. Cada observación se hace fuera de
  transacción; `PREPARED` nunca se envía desde el worker.
- Un elemento se agota tras **ocho** intentos fallidos y se queda donde está: no se mueve ni se borra.
- **Pagos que siguen pendientes (0.12.0).** Si el proveedor contesta «sigue pendiente» (checkout
  abandonado, ticket sin pagar), la siguiente observación llega tras **una décima parte de la edad del
  pago**, entre 30 s y 1 h. Pasado el horizonte (`payments.pending_horizon_seconds`, por defecto 604800 s = 7 días, admite de 3600 a 31536000;
  `PostgresStore::PENDING_HORIZON_SECONDS`) el pago queda **aparcado** (`reconcile_due =
  PostgresStore::PARKED_DUE`): no se vuelve a consultar, no cuenta como pendiente en `metrics()`,
  `queueStatus()` ni en la salud del back office, y no es una alerta. Si el dinero llega tarde, el webhook
  lo procesa igual (el inbox no depende de la reconciliación); «Reconciliar» desde el back office
  (`requestReconciliation`) lo observa una vez más. Antes de 0.12.0 cada pago pendiente se consultaba cada
  30 s para siempre.
- **El worker tiene que correr siempre.** El webhook solo se guarda (inbox); procesarlo, entregar el pago al
  producto y conciliar lo hace `payments:run work`, que el `PaymentServiceProvider` programa cada minuto.
  En local, `schedule:work`; en un servidor, el cron `* * * * * php artisan schedule:run`. Tras cambiar el
  código o el `.env`, reinicia los procesos de larga vida (`schedule:work`, `queue:work`): cargan la
  aplicación una vez y no ven los cambios.

## Fallos que no se lanzan

La orquestación nunca deja escapar un fallo del proveedor: reintentar un cobro incierto es peor que
esperar. El precio es que el manejador de excepciones de la aplicación no se entera. Desde
`0.9.0-alpha.2` cada uno deja rastro:

| Etapa      | Qué pasó                                                             | Qué recibe quien llama                   |
| ---------- | -------------------------------------------------------------------- | ---------------------------------------- |
| `checkout` | El checkout se envió y el resultado es incierto                      | `202`, `operationState: UNKNOWN`         |
| `refund`   | El refund se envió y el resultado es incierto                        | `202`, `operationState: UNKNOWN`         |
| `request`  | Una acción HTTP falló de forma inesperada (base, adaptador, proveedor) | `503`, `error: payment_unavailable`    |
| `inbox`    | El worker no pudo procesar un webhook recibido (0.12.0)               | nadie: se reintenta                      |
| `outbox`   | El worker no pudo entregar un evento al producto (0.12.0)             | nadie: se reintenta                      |
| `reconcile`| Una reconciliación no pudo observar o aplicar el estado (0.12.0)      | nadie: se reintenta con espera           |

- `Contracts\FailureReporter::report($stage, $error, $context)` es el puerto. `$context` lleva sólo
  identificadores: `operation`, `intent`, `account`, `route`; en el worker, `inbox`, `resource`, `event`,
  `type`. Antes de 0.12.0 los fallos del worker no dejaban rastro: un webhook quedaba `FAILED` sin motivo.
- Se llama después de confirmar el estado en la base y una sola vez por envío: repetir la petición con
  la misma clave responde desde el almacenamiento y no vuelve a reportar.
- Un reporter que lanza se ignora.

En Laravel no hay que configurar nada. `PaymentRuntime` usa `Laravel\FailureReporting`, que:

1. escribe `payments: {stage} failed ({exception})` en el log de la aplicación (canal
   `payment-gateways.log_channel` si está definido), con la clase de la excepción, archivo y línea, y
   los campos de `GatewayException` (`retryable`, `status`, `provider_code`) y, si es un `PaymentError`,
   su código público (`reason`, p. ej. `remote_resource_missing`). Nunca el mensaje de una excepción
   ajena;
2. despacha `Laravel\Events\PaymentFailureReported`.

Para que el fallo llegue al manejador de excepciones de la aplicación (Sentry, tabla de errores…):

```php
use Ronu\PaymentGateways\Orchestration\Laravel\Events\PaymentFailureReported;

Event::listen(PaymentFailureReported::class, fn (PaymentFailureReported $event) => report($event->error));
```

Además, las llamadas al proveedor se registran una por línea (`payment-gateways: {gateway} {method}
{path} …`), sin cabeceras ni cuerpos.

Fuera de Laravel, pasa tu propio `FailureReporter` como último argumento de `Coordinator`,
`RefundCoordinator` y `RecoveryWorker` (`failures:`).

## Operación (Laravel)

`Orchestration\Laravel\PaymentServiceProvider` se registra **explícitamente**; no se autodescubre. Comandos
`php artisan payments:run <acción>`:

| Acción                                                                                                                 | Qué hace                                                                                                                                      |
| ---------------------------------------------------------------------------------------------------------------------- | --------------------------------------------------------------------------------------------------------------------------------------------- |
| `exhausted --queue=inbox\|outbox\|intents [--reference=<item>]`                                                         | Lista los elementos agotados sólo por identificador, o busca uno concreto.                                                                    |
| `replay-exhausted --queue=<q> --reference=<item> --actor=<id> --evidence=<ref> --key=<clave>`                          | Devuelve UN elemento agotado a su presupuesto de reintentos y registra quién, por qué y cuándo, en la misma transacción. Idempotente por clave. |
| `metrics`                                                                                                              | Pendientes, agotados y estancados, y la antigüedad del más viejo.                                                                             |
| `alerts --stale=<segundos>`                                                                                            | Condiciones accionables; sale con código 2 si hay alguna.                                                                                     |
| `observe-refund`, `compensation-status`, `acknowledge-compensation`, `recover-refund`                                  | Operaciones de consola revisadas: exigen actor, referencia de evidencia y, en su caso, clave de idempotencia.                                 |

Ninguna salida lleva payloads, cuerpos del proveedor, credenciales ni datos personales. No escribas
datos de clientes ni secretos en las referencias.

## Back office (0.10.0)

`Orchestration\Laravel\AdminController` es la API de operador. Se monta en el canal autenticado del
backoffice del proyecto (`index`, `show`, `refund`, `refundShow`, `reconcile`) y exige
`config('payments.admin.operator')`: una clase del proyecto que implementa `OperatorAdapter` y
devuelve un `Operator` (proyecto, tenant, id, cuentas, capacidades `read|refund|recover`,
`legacyHistory`). Sin ella la API responde `admin_unavailable` (503). El adaptador decide en CADA
petición; no depende de ningún middleware que pueda estar apagado.

- **Visibilidad**: proyecto + tenant + cuenta accesible; fuera de ella, 404 como una referencia
  desconocida. Los intents nuevos guardan `project` y `tenant`; los anteriores a 0.10 solo los ve un
  operador con `legacyHistory`.
- **`OperatorConsole`**: listado y detalle con estado financiero, de entrega y de compensación por
  separado, incidencias y acciones efectivas con su motivo (`refunds_disabled`, `not_captured`,
  `nothing_refundable`, `forbidden`, `recovery_disabled`, `not_pending`, `account_identity_changed`).
- **Reembolso de operador** (`RefundCoordinator::requestAsOperator`): mismo motor, misma reserva y
  recuperación que un reembolso del cliente; el pago conserva su scope y la clave queda atribuida
  (`operator:<auditId>:<clave>`). Nunca se reintenta: un resultado incierto es 202 y lo recupera el
  worker.
- **Reconciliar** adelanta una reconciliación pendiente; un elemento agotado sigue exigiendo
  `payments:run replay-exhausted` con actor y evidencia.
- No hay CRUD sobre inbox/outbox, edición del estado financiero ni comandos de consola por HTTP.
- `Events\OperatorActionRecorded` se despacha tras el commit para la auditoría.

### Back office 0.11

- `GET health`: salud de las colas **acotada al operador** (capacidad `monitor`). Las entregas al
  producto y la reconciliación se cuentan por pago visible; los webhooks, que aún no tienen pago, por
  las cuentas del operador. Devuelve condiciones (`exhausted`, `stalled`), no comandos.
- Listado y exportación: `createdFrom`/`createdTo` (epoch, ≤ 366 días) y `attention=1`, que es el
  mismo conjunto de condiciones que las incidencias del detalle.
- `GET payments/export`: CSV (capacidad `export`), hasta 10 000 filas, BOM, ISO-8601 UTC y
  protección contra fórmulas.
- `POST payments/{reference}/compensation` `{evidence}` + `Idempotency-Key` (capacidad
  `compensate`): registra la resolución de una compensación **solicitada**. No mueve dinero; la
  misma clave devuelve el mismo recibo y otra clave responde 409.
- El detalle trae `disputes[]`, `disputedAmount`, `chargedBackAmount` y `actions.compensate`.

`payments:setup` (0.10) se detiene con `account_api_env_conflict:<cuenta>` /
`account_environment_env_conflict:<cuenta>` si una variable `PAYMENTS_<CUENTA>_API|ENVIRONMENT`
contradice la identidad configurada, y con `frontend_env_conflict:<canónica>/<mapeada>` si el
frontend tiene ambos nombres con valores distintos. `payments.setup.partner` fija el código del
cliente partner (por defecto `<proyecto>-payments`).

`payments.setup.frontend` renombra las variables para el front PROPIO del proyecto. Desde
0.10.0-alpha.2 el `.env` que recibe `--frontend-env` decide: si declara los nombres canónicos
(`NUXT_PAYMENTS_API_BASE_URL`, `_CLIENT_ID`, `_API_KEY`, aunque estén vacíos) y ninguno de los
mapeados, se escriben los canónicos y el informe dice `front_declares_canonical_names`; en cualquier
otro caso (declara los mapeados, o aún no declara nada) se usa el mapeo (`project_mapping_in_use`).
Así un mismo backend configura su front propio y uno generado con el `.env.example` estándar sin
escribir el secreto dos veces.

## Tests

```bash
composer test                       # incluye los tests de orquestación que no necesitan base de datos
composer test:orchestration-postgres
```

La suite de PostgreSQL se niega a arrancar fuera de un entorno aislado: base marcada, rol sin
privilegios de superusuario y bloqueo consultivo tomado por el runner. Hoy la lanza el generador con
`scripts/payment-feature/run-orchestration.mjs`. Ningún test usa un proveedor real.
