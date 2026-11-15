# Fiscal: límites y puntos de entrada

Lee [Pagos](PAYMENTS.md) para la separación administrativa y [estado actual](CURRENT_STATE.md) antes de asumir que las mejoras de Navika ya están integradas.

## Dónde seguir una operación

| Operación | Punto de entrada |
| --- | --- |
| Preparación de CFDI de venta | [FiscalInvoiceFlowService](../app/Services/Fiscal/FiscalInvoiceFlowService.php) |
| Documento preparado e invalidación | [FiscalPreparedDocumentLifecycleService](../app/Services/Fiscal/FiscalPreparedDocumentLifecycleService.php) |
| Intento de timbrado | [FiscalStampingService](../app/Services/Fiscal/Pac/FiscalStampingService.php) |
| Resultado incierto | [FiscalStampReconciliationService](../app/Services/Fiscal/Pac/FiscalStampReconciliationService.php) |
| Cancelación | [FiscalCancellationService](../app/Services/Fiscal/Cancellation/FiscalCancellationService.php) |
| Cuenta de timbres | [FiscalStampAccountService](../app/Services/Fiscal/Stamps/FiscalStampAccountService.php) |
| Complemento de pago | [PaymentComplementFiscalDocumentService](../app/FiscalServices/PaymentComplementFiscalDocumentService.php) |

## Invariantes para cambios

Un borrador mutable, su snapshot fiscal, un intento PAC y el XML timbrado son estados/evidencias diferentes. No regeneres documentos históricos a partir de series, folios, impuestos o catálogos actuales. Preserva UUID, XML y trazabilidad de cada respuesta.

Si existe posibilidad de que una solicitud haya salido al PAC, no autorices reintento automático: primero debe resolverse el resultado incierto. Reserva, liberación y consumo de timbres deben conservar correspondencia con el intento; esta cuenta no es una cuenta bancaria.

Una falla al cifrar o escribir la copia local de contingencia no es una falla de transporte. El adaptador conserva por separado si hubo respuesta HTTP, si pudo interpretarse y si la evidencia cifrada quedó disponible. Si el XML timbrado fue validado, su UUID se congela antes del almacenamiento opcional de contingencia y el flujo continúa hacia el artefacto canónico. La conciliación sin UUID sólo puede usar evidencia local válida; nunca invoca `consultarEstadoSAT` ni reenvía el CFDI. El diagnóstico no secreto se obtiene con `php spark ikontrol:fiscal-stamp-attempt-diagnose <attempt-id>`.

Los guards no deben deshabilitarse para hacer pasar pruebas. No se realizan operaciones PAC reales durante desarrollo automatizado de este repositorio.

La combinación receptor/UsoCFDI se valida antes de materializar o reservar un timbre. La autoridad compartida comprueba actividad, vigencia y aplicabilidad de los catálogos SAT instalados; para `XAXX010101000` y `XEXX010101000` exige régimen `616`, UsoCFDI `S01` y domicilio igual al lugar de expedición. En CFDI de ingreso, `XAXX010101000` exige además el nombre `PUBLICO EN GENERAL` y las reglas de `InformacionGlobal`. Un rechazo PAC definitivo conserva código y mensaje sanitizados y sólo se sustituye mediante un documento y snapshot nuevos; nunca se reutiliza el XML rechazado.

Un documento `superseded` o con rechazo PAC definitivo es historia, no el principal activo del borrador. El mismo borrador puede materializar una preparación nueva conservando el documento, intento y folio anteriores; un intento incierto o un UUID siguen bloqueando cualquier sustitución. El folio se asigna bajo bloqueo de serie al confirmar el timbrado, no al guardar el borrador, y no se recicla automáticamente después de haber creado evidencia de preparación o transporte.

La revisión fiscal normal carga sólo la venta seleccionada y no materializa en HTML los catálogos completos de `ClaveProdServ` o `ClaveUnidad`. La ruta registra `FISCAL_REVIEW_TIMING` con identificadores internos y milisegundos por etapa; no incluye RFC, XML ni secretos. El objetivo de menos de dos segundos debe comprobarse en cada instancia con esa medición antes de considerarlo cumplido.

## Ambientes: implementación frente a objetivo

[Fiscal.php](../app/Config/Fiscal.php), [TimbradorXpress.php](../app/Config/TimbradorXpress.php) y el [adaptador](../app/Services/Fiscal/Pac/TimbradorXpressRestAdapter.php) son las fuentes de comportamiento actual. Entorno de CodeIgniter, modo de ejecución fiscal y destino PAC son conceptos distintos; actualmente todavía existen dependencias y guardas específicas de entorno. El adaptador Base bloquea producción.

Unificar sandbox/production bajo el mismo pipeline y una sola selección fiscal es trabajo pendiente de conciliación, no una capacidad certificada por este documento. No copies la configuración operativa de Navika para habilitarlo.

Para contexto de diseño consulta [control comercial de timbres](fiscal/stamp-commercial-control.md) y [vault CSD](INCREMENTO_A2_VAULT_CSD.md). Son antecedentes: verifica sus afirmaciones contra el código al modificar esos flujos; no contienen autorización para operar credenciales o servicios reales.
# Preparaciones históricas por borrador (hotfix 1.1.6)

El índice legado `uq_fiscal_document_source_draft` impedía reemplazar una preparación definitivamente rechazada o `superseded`. El contrato vigente conserva `source_draft_id` como relación histórica no única y usa `active_source_draft_id` (nullable) con `uq_fiscal_document_active_source_draft` para garantizar como máximo un documento principal activo por borrador. Un CFDI timbrado o un intento incierto permanece activo/protegido; sólo una preparación definitivamente histórica libera esa identidad.

La comprobación es de sólo lectura:

`php spark ikontrol:fiscal-draft-documents-schema`

La aplicación dirigida, idempotente y exclusiva para MySQL/MariaDB es:

`php spark ikontrol:fiscal-draft-documents-schema --apply --yes`

Debe ejecutarse en mantenimiento y después de un respaldo consistente. No usa `spark migrate`, no reenumera documentos o folios y no modifica intentos, UUID, snapshots ni reservas. La revisión fiscal bloquea antes de materializar si el contrato de índices todavía no está instalado.

## PDF de CFDI timbrado

El proveedor de timbrado y el proveedor de representación PDF son capacidades independientes. La plantilla `fiscal_issuer_pdf_templates` no activa por sí sola WSTools33: el proveedor efectivo se selecciona explícitamente mediante `fiscal.pdf.provider`. La configuración queda fail-closed si esa variable no existe; `fake` sólo se admite cuando el guard de laboratorio está activo.

Para WSTools33 se requiere `fiscal.pdf.provider=timbradorxpress-tools`, ambos opt-in `fiscal.allowExternalPdf` y `fiscal.pdf.allowExternalPdf`, `MULTIPAC_TOOLS_ENABLED`, WSDL/host permitido y credenciales externas. El adaptador existente invoca exclusivamente `generarPDF(usuario, claveAcceso, xmlB64, plantilla, jsonB64, logoB64)` y acepta código `210` con Base64 PDF válido. La plantilla numérica `1` se envía como entero y es compatible con ese contrato.

Generar y regenerar leen el artefacto XML timbrado, verifican su UUID y su identidad contra el documento persistido, y no llaman al endpoint de timbrado. La regeneración versiona el PDF anterior y conserva UUID, XML, folio, venta y consumo de timbres. Los aliases `I`, `Ingreso` e `income` comparten la misma resolución documental.
