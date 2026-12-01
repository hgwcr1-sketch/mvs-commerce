# MVS Commerce — Decisiones del proyecto

Este documento registra decisiones importantes que no deben ser revertidas por un agente sin revisar primero el contexto y obtener autorización cuando corresponda.

## POS — impresión silenciosa usa el diseño moderno único (2026-10-09)

La impresión automática MVS Print y la reimpresión manual deben mostrar el MISMO recibo: `resources/views/pos/receipt.blade.php` es la fuente visual única. `MvsPrintTicketController` ahora expone, junto al `payload` ESC/POS legacy (reservado como compatibilidad), el campo `html` con ese diseño renderizado en modo silencioso (`embed=true`, `autoPrint=false`, `pdfMode=false`), más `format` (`58mm`/`80mm`), `paper_width`, `open_drawer`, `auto_cut` y `drawer_command`. El QR fiscal y de fidelidad ya viajan como SVG data-URI embebido, por lo que el HTML es autocontenido.

`qz.js` imprime ese `html` vía QZ Tray con `type:'html'` + `rasterize:true`; el ancho 58/80 mm lo gobierna el CSS del recibo y la altura se mide del HTML renderizado (`measureHtmlHeight`). La apertura de cajón se emite como ESC/POS crudo ANTES y el corte (GS V B 0) DESPUÉS del recibo, preservando cajón, QR, estado fiscal accepted/pending y fidelización sin depender del layout antiguo. Si QZ no devuelve `html`, se conserva el transporte ESC/POS previo como fallback.

NO crear un tercer diseño de ticket ni duplicar la plantilla. Riesgo conocido: requiere QZ Tray con soporte de impresión HTML y validación física en impresoras 58/80 mm (ancho, corte y cajón) antes de producir. Alcance: solo la venta POS; los comprobantes de apartado/abono mantienen su transporte ESC/POS actual.

## MVS Print — producción desplegada (2026-09-16)

Deploy a producción `192.81.208.39` (`/var/www/mvscommerce`) via fast-forward SSH (`mvsadmin`). Commits desplegados: `4d3ab7b` (PurchaseExcelImport), `05e228b` (QZ 2.2.6 fix), `c05c444` (merge). Servidor: Ubuntu 24.04 LTS / DigitalOcean. Instalador `MVS-Print-Setup.exe` (102,632,513 bytes, SHA256 `57E2644F...`) subido a `storage/app/mvs-print/` con symlink público. Variables de entorno `MVS_PRINT_DOWNLOAD_URL`, `MVS_PRINT_VERSION`, `MVS_PRINT_SHA256` configuradas. Config cache regenerada. QZ 2.2.6 embebido en wrapper NSIS. Prueba física pendiente en Liberia. NO revertir este deploy sin autorización explícita.

## POS — el canje no genera nueva acumulación (2026-09-15)

Regla definitiva corregida por el usuario: el canje se aplica al total con impuestos; solo su proporción de base elegible reduce la acumulación. Porción elegible financiada con puntos = base elegible antes de impuestos × redeemed_amount / Sale.total. Base de acumulación = base elegible menos esa porción. Ejemplo: base 10000 + IVA 1300, canje 2260 → porción de base 2000 → earning sobre 8000. Pago total con puntos genera cero acumulación, incluso con redondeo del total. Sin canje se conserva exactamente la base anterior.

La base normal procede de `LoyaltyOfferEligibilityService`: suma de subtotales de líneas después de descuentos y sin impuestos, excluyendo ofertas cuando `earn_on_offers` es falso. El earning aplica un único multiplicador empresarial/de sucursal sobre esa suma, no multiplicadores por producto. Una proporción común de financiación de factura equivale a distribuirla entre todas las líneas y sumar solo la base elegible; agregar primero evita redondeos por línea. Se usan Sale.total realmente cobrado y el redeemed_amount real devuelto por LoyaltyRedemptionService, nunca datos monetarios del navegador ni una tasa fiscal fija. BCMath: producto y división con escala 8, redondeo half-up de la porción una sola vez a escala 4 y resta a escala 4; no truncar el ratio previamente. Metadata: elegibilidad original, canje, total utilizado, porción elegible financiada y base reducida. Multiplicador aplicado después. No cambia líneas, descuentos ni impuestos.

Alcance de esta corrección: POS. No cambia canje, bonos independientes, multiplicadores, premios, devoluciones/anulaciones ni canales online; no modifica movimientos históricos ni requiere migración.

## USD en POS — decisión de arquitectura (2026-09-09)

USD es una moneda de Efectivo, no una forma de pago que el administrador deba crear. La disponibilidad automática dentro de Efectivo requiere `company_cash_settings.accepts_usd = true`, una sesión de caja aplicable con `accepts_usd_snapshot = true` y `usd_exchange_rate` válido y mayor que cero. Con configuración deshabilitada no se ofrece USD. El tipo de cambio utilizado pertenece a la sesión seleccionada; no se toma de un método llamado USD/Dólares ni del cliente sin validación de servidor.

Esta decisión no habilita aún el cobro USD. La implementación debe conservar aislamiento empresa/sucursal, validar nuevamente la sesión al cobrar, usar precisión decimal y registrar moneda, importe original, conversión y vuelto para que Caja pueda conciliar ambas monedas. Debe respetar la política existente `usd_change_policy_snapshot`; no basta convertir visualmente dólares y registrarlos como efectivo CRC.

Los métodos manuales USD/Dólares no son requisito del nuevo flujo y no se eliminan ni modifican automáticamente. Antes de retirarlos se revisan referencias históricas y operaciones pendientes; un método utilizado debe conservar su historial y evaluarse para desactivación, no eliminación.

Auditoría local al registrar la decisión: no se encontraron métodos cuyo nombre/código contenga USD, dólar o dólares; MYM (`company_id=1`) tiene `accepts_usd=false` y no hay sesiones abiertas/en cierre. `sale_payments` aún no tiene campos de moneda/importe original USD; el checkout actual opera en CRC. Sin cambios de datos ni acceso a producción. La disponibilidad automática y el cobro USD completo quedan pendientes de implementación.

## Vencimiento P37 — referencia inicial aprobada (2026-09-07)

La referencia de vencimiento tiene precedencia estricta: `last_qualifying_purchase_at` > `effective_at` de un único movimiento positivo P37 `legacy_initial_balance` válido. La migración no es una compra: nunca completar artificialmente `last_qualifying_purchase_at`, usar `last_activity_at` ni hacer backfill. Sin compra ni referencia P37 válida, no existe fecha calculable. Referencias legadas múltiples son ambiguas y se omiten, sin elegir fechas arbitrarias.

`LoyaltyExpirationPolicyService` centraliza referencia, origen, ID del movimiento legado, fecha límite y días restantes para portal y proceso automático. La fecha usa el día local empresarial y meses naturales sin overflow; saldo cero y vencimiento deshabilitado no producen fecha. El vencimiento consume el saldo completo, no lotes separados. La consulta del legado valida empresa, cuenta, cliente, tipo ajuste, puntos positivos, origen `LoyaltyMigration` y metadata `migration=P37`, `kind=legacy_initial_balance`.

Una compra calificadora tiene prioridad incluso si se registra después del límite anterior; no restaura puntos cuyo vencimiento ya fue ejecutado. El proceso resuelve nuevamente la política bajo bloqueo de cuenta antes de descontar, conserva `expiration:{account_id}:{due_date}` y audita el origen real sin llamar compra al legado. No se modifica el importador, el historial ni el esquema de base de datos.

Esta política cambia el tratamiento de saldos antes excluidos por falta de compra. Antes de desplegar, repetir el impacto mediante SELECT y obtener aprobación de producción. La auditoría del 07/09/2026 encontró 4.045 cuentas / 5.213.770 puntos con referencia 02/09/2026 y límite 02/10/2026; es una fotografía, no una garantía para una fecha futura de despliegue.

## D001 — Plataforma modular

MVS Commerce no se diseña únicamente como POS.

Debe evolucionar como plataforma empresarial modular capaz de integrar ventas, inventario, compras, clientes, proveedores, caja, fidelización, comercio electrónico, administración, IA y otros módulos.

---

## D002 — Multiempresa

Los datos empresariales deben mantenerse correctamente aislados por empresa.

No eliminar ni debilitar el uso de `company_id`, empresa activa o mecanismos equivalentes para simplificar implementaciones.

---

## D003 — Multisucursal

El sistema debe soportar múltiples sucursales.

El inventario pertenece a la sucursal cuando corresponda.

No convertir inventario por sucursal en inventario global para simplificar una funcionalidad.

---

## D004 — Fidelización empresarial

Los puntos de fidelización pertenecen al cliente dentro de una empresa.

Los puntos son globales entre sucursales de la misma empresa.

`branch_id` identifica el origen del movimiento, pero no crea saldos independientes por sucursal.

---

## D005 — Precisión monetaria

No utilizar `float` para cálculos monetarios o reglas sensibles de fidelización.

Utilizar mecanismos decimales y redondeo explícito según los servicios existentes.

Campos monetarios relevantes pueden utilizar `DECIMAL(19,4)`.

---

## D006 — Lógica centralizada

Las reglas de negocio importantes deben centralizarse en servicios reutilizables.

Antes de implementar una regla nueva:

1. buscar si ya existe un servicio;
2. reutilizarlo cuando sea apropiado;
3. evitar duplicar fórmulas en controladores, vistas o módulos distintos.

---

## D007 — Idempotencia

Operaciones que puedan ejecutarse más de una vez deben diseñarse para evitar duplicación cuando corresponda.

Especial atención a:

- ventas;
- inventario;
- fidelización;
- pagos;
- notificaciones;
- integraciones externas.

---

## D008 — Git como protección

Git y GitHub forman parte del sistema de protección del proyecto.

Antes de cambios importantes:

- revisar `git status`;
- preservar trabajo existente.

Después de puntos estables:

- pruebas;
- commit;
- push cuando sea autorizado.

Nunca utilizar `push --force` como solución rutinaria.

---

## D009 — Agentes intercambiables

MVS Commerce no debe depender de la memoria privada de una sola IA.

El proyecto podrá ser trabajado mediante:

- Codex / ChatGPT;
- OpenCode;
- Qwen;
- GLM;
- DeepSeek;
- otros modelos.

La memoria permanente debe residir en el repositorio.

Cada agente debe reconstruir contexto leyendo:

- `AGENTS.md`;
- documentación relevante;
- código;
- pruebas.

---

## D010 — Instalación controlada de dependencias

Ningún agente puede instalar paquetes, plugins, dependencias o herramientas dentro del proyecto sin autorización.

Antes de proponer una dependencia debe explicar:

- por qué hace falta;
- si ya existe una solución en el proyecto;
- impacto;
- mantenimiento;
- alternativa sin dependencia.

---

## D011 — Cambios mínimos

Una tarea no autoriza automáticamente un refactor general.

Preferir cambios pequeños, comprobables y reversibles.

No modificar código funcional ajeno a la tarea únicamente por preferencias de estilo.

---

## D012 — Pruebas antes de declarar terminado

Una implementación no se considera terminada solamente porque el código fue escrito.

Debe ejecutarse una combinación razonable de:

- pruebas específicas;
- regresión relacionada;
- validaciones de Blade cuando corresponda;
- frontend/Vite cuando corresponda;
- `git diff --check`.

---

## D013 — Integración de comercio electrónico

MVS Commerce deberá poder integrarse con tiendas en línea.

La arquitectura deberá contemplar sincronización de:

- productos;
- precios;
- inventario;
- imágenes;
- descripciones;
- ventas.

La fuente de inventario deberá ser explícita.

No implementar sincronización mediante actualizaciones duplicadas o sin trazabilidad.

---

## D014 — Módulos desarrollados externamente

Recursos Humanos/Planilla y Contabilidad pueden desarrollarse inicialmente fuera del repositorio principal.

Antes de crear funcionalidad equivalente dentro de MVS Commerce se debe revisar ese trabajo.

Objetivo:

> integrar, no duplicar.

---

## D015 — IA empresarial

La IA futura podrá analizar información de MVS Commerce y producir recomendaciones.

Ejemplos:

- cuánto comprar;
- productos con riesgo de agotarse;
- rotación;
- comportamiento de ventas;
- clientes que requieren seguimiento;
- oportunidades comerciales;
- preparación de mensajes;
- reportes gerenciales.

La IA debe trabajar sobre datos reales y respetar permisos.

---

## D016 — Acciones externas de IA

Analizar y recomendar no equivale automáticamente a ejecutar.

Acciones como:

- enviar mensajes;
- realizar compras;
- modificar precios;
- alterar inventario;
- generar movimientos financieros;
- comunicarse con clientes o proveedores

deberán disponer de controles y autorización apropiados.

---

## D017 — Automatización con supervisión

La plataforma podrá aumentar progresivamente el nivel de automatización.

La arquitectura debe permitir separar:

1. observar;
2. recomendar;
3. preparar una acción;
4. solicitar aprobación;
5. ejecutar;
6. registrar resultado.

Esto permitirá automatización futura sin perder control empresarial.

---

## D018 — Documentación selectiva

No registrar cada modificación pequeña en los documentos de memoria.

Actualizar documentación cuando cambie:

- arquitectura;
- estado importante de un módulo;
- decisión permanente;
- integración;
- regla empresarial relevante.

La documentación debe permanecer útil y manejable.

---

## D019 — Código sobre memoria conversacional

Si una conversación, un agente y el repositorio se contradicen:

1. detener la modificación;
2. inspeccionar código;
3. revisar pruebas;
4. revisar decisiones;
5. determinar el estado correcto.

Nunca modificar código únicamente porque una conversación antigua dice que debería funcionar de otra manera.

---

## D020 — Desarrollo paralelo seguro

Más de un desarrollador o agente puede trabajar simultáneamente.

Cada agente debe asumir que existen otros trabajos en curso.

No sobrescribir cambios ajenos.

Revisar siempre Git antes de modificar y antes de respaldar.

---

## D021 — Separación de Desarrollo y Producción

Desarrollo y Producción deben ser instalaciones independientes, con checkout, `.env`, base de datos y archivos operativos separados. Los datos productivos no se usan para desarrollo normal y una actualización nunca reemplaza la base productiva con `database.sqlite` de Desarrollo.

SQLite puede usarse provisionalmente en una sola PC y una sola instancia si la concurrencia real lo permite, con archivo local fuera del checkout y backup consistente. La elección de PostgreSQL/MySQL para VPS requiere decisión, drivers y ensayo de migración/conciliación; no se cambia automáticamente.

Los despliegues productivos requieren versión probada, backup verificado, fast-forward, migraciones no destructivas, build/caches, smoke tests y recuperación documentada. Dominio, TLS, red, secretos y servicios del sistema permanecen bajo activación humana.

---

## D022 — Producción cloud en PostgreSQL

La Producción principal de MVS Commerce se desplegará en cloud con PostgreSQL privado. SQLite permanece como motor normal de Desarrollo y solo como contingencia provisional de una única instancia; el código de negocio debe ser portable entre ambos motores.

Ninguna compatibilidad PostgreSQL se declara operativa solo por auditoría estática. Antes de datos reales se requieren migraciones/regresión, backup/restore aislado y carga controlada en staging PostgreSQL. Las herramientas de prueba rechazan bases no vacías o sin sufijos `_test`/`_restore_test` y nunca eliminan bases.

La seguridad HTTP incluye throttling por actor/IP, regeneración de sesión, cookies seguras en Producción y headers defensivos. Los límites de carga son métricas observadas, no promesas de capacidad máxima.

---

## D023 — Licencia SaaS empresarial separada de módulos y permisos

Existe una licencia única por empresa. Su estado y vigencia gobiernan el acceso operativo; `company_modules` gobierna funcionalidades contratadas y roles/permisos gobiernan acciones de usuarios. Suspender, vencer o cancelar nunca elimina datos. Solo Platform Admin cambia licencias, `branch_limit` y módulos; estas mutaciones se autorizan también en la capa de servicio y se aíslan por empresa. Ningún rol tenant puede conceder privilegios de plataforma. Toda transición de licencia queda auditada. El cobro recurrente queda fuera del MVP.

---

## D024 — Plan comercial como plantilla, licencia como contrato efectivo

`license_plans` define valores comerciales reutilizables. Aplicar una plantilla copia referencia, límites y módulos a la licencia de una empresa; desde ese momento el contrato puede tener overrides sin mutar la plantilla ni contratos de otros tenants. Solo Platform Admin administra ambos niveles. Los datos fiscales, sucursales y usuarios son operación del propietario tenant y permanecen visibles pero no editables desde el Panel Maestro.

## D025 — Ciclo contractual no destructivo y auditable

Trial, Active y Grace permiten operación; Expired, Suspended y Cancelled la bloquean sin eliminar empresas, usuarios, sucursales ni información operativa. Activación, renovación, suspensión, reactivación y cancelación pasan por `CompanyLicenseService` y registran estado anterior/nuevo, actor, fecha y cambios contractuales. La futura automatización por pago reutilizará el servicio después de verificar el cobro; M14 no acopla una pasarela.

---

## D026 — Nota de Crédito nominativa, unida a la devolución

Toda Nota de Crédito debe pertenecer a un cliente identificado. No existe NC anónima, ni al portador, ni se crea un cliente genérico "Consumidor Final".

- Si la venta original no tiene cliente, la devolución de mercancía sigue funcionando con el comportamiento actual y NO emite NC. En una fase UI posterior, el usuario podrá seleccionar/registrar al cliente antes de generar la NC.
- Contrato 1 devolución = máximo 1 NC garantizado por `credit_notes.sale_return_id UNIQUE`. Una venta puede tener múltiples devoluciones y, por tanto, múltiples NC.
- Razón: una NC es un derecho crediticio nominativo y trazable; sin cliente no hay acreedor.
- Consecuencia: `CreditNoteService::issueFromReturn` exige `customer_id` y la emisión ocurre atómicamente dentro de la misma transacción de `SaleReturnService`, sin alterar inventario ni fidelización.

## D027 — CxC: NC con revisión pendiente, nunca doble beneficio

Mientras no exista conciliación CxC, una NC emitida sobre una venta con cuenta por cobrar:

- se marca con `requires_ar_review=true`;
- NO disminuye `balance_due`, NO crea `AccountReceivablePayment` y NO modifica `AccountReceivable`;
- `applyToSale` la rechaza a nivel dominio (bloqueo duro en Fase 1), sin importar la venta destino.

Antes de habilitar la aplicación de esa NC en POS deberá existir conciliación CxC; de lo contrario el cliente obtendría doble beneficio económico (abono implícito vía NC + pago íntegro de la CxC). Esta decisión NO es la solución definitiva de conciliación.

## D028 — NC interna separada de NC electrónica Hacienda

La Nota de Crédito interna (`credit_notes`) es la fuente financiera del negocio. NO comparte columnas ni ciclo de vida con la futura NC electrónica de Hacienda: la integración fiscal se implementará después como entidad/tabla separada 1:1, sin tocar la feature de factura electrónica actual.

---

## D029 — Conciliación NC↔CxC: offset compensatorio automático

Al emitir una Nota de Crédito sobre una venta con cuenta por cobrar activa, la conciliación es automática: se crea un `AccountReceivableAdjustment` de tipo `credit_note_offset` que reduce `AR.balance_due` y `NC.offset_amount` al mismo monto, sin crear pagos ni movimientos de caja.

- La NC se marca con `requires_ar_review=false` (conciliación inmediata).
- `CreditNote.balance` pasa a `0.0000` tras offset total.
- El AR cambia de estado `pending → partial/paid` según el saldo restante.
- `applyToSale` queda habilitado para NC con balance > 0.
- Guardas: `SaleVoidService` no permite anular venta con ajustes activos; `CreditNoteService::void()` no permite anular NC con `offset_amount > 0`.
- Invariante post-offset: `AR.issued_amount = AR.balance_due + Σ(offsets) + Σ(pagos)`.

## D030 — Reversión formal de compensación NC↔CxC

La reversión de un offset previo entre NC y CxC es un movimiento separado, no un pago, no una anulación:

- Crea un `AccountReceivableAdjustment` de tipo `credit_note_offset_reversal`; el adjustment original permanece inmutable como evidencia histórica.
- `amount` del reversal siempre positivo; el `type` determina la dirección.
- Incrementa `AR.balance_due` (sin superar `AR.original_amount`) y decrementa `NC.offset_amount`.
- NO crea `AccountReceivablePayment`, NO crea `CashMovement`, NO usa `PaymentMethod`, NO toca inventario ni fidelización.
- Relación: el adjustment original apunta al reversal más reciente vía `reversal_adjustment_id` (FK nullable). El reversal tiene `reversal_adjustment_id = NULL`. `reversed_amount` en el original acumula el monto total revertido.
- **Efecto económico activo** de un offset: `amount - reversed_amount`. Cuando `reversed_amount == amount`, el offset está completamente revertido y ya no se trata como compensación económicamente activa. La fila original NO se elimina.
- `SaleVoid` bloquea solo si existen offsets con `status = ACTIVE` y `amount - reversed_amount > 0`.
- Idempotente: llave `credit-note-ar-offset-reversal:{adjustment_id}` con `UNIQUE(company_id, idempotency_key)`.
- Lock order: AR → NC → adjustment (consistente con reconcile).
- Permiso backend: `cuentas_cobrar.revertir`; la validación es en el servicio, no solo UI.
- NC con aplicaciones parciales (`applied_amount > 0`): reversal permitido si el balance NC tras reversión no excede `issued_amount`.
- Invariante NC se preserva: `issued_amount = offset_amount + applied_amount + balance`.

---

# Regla para nuevas decisiones

Cuando aparezca una decisión arquitectónica importante, agregar una entrada:

`D0XX — Nombre`

Debe indicar:

- decisión;
- razón cuando no sea evidente;
- consecuencias relevantes.

No cambiar silenciosamente una decisión existente.
