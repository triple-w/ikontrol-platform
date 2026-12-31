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

Los guards no deben deshabilitarse para hacer pasar pruebas. No se realizan operaciones PAC reales durante desarrollo automatizado de este repositorio.

## Notas de crédito relacionadas a CFDI externos

El flujo manual externo se implementa en `Credit_notes` y `CreditNoteService`. El upgrade dirigido `1.1.7 → 1.1.8` de `InstanceUpgradeService` comprueba, antes de registrar versión, el esquema de origen externo, la evidencia de transporte PAC y la infraestructura del catálogo SAT; no debe ejecutarse el runner global de migraciones para estos cambios. Los servicios de esquema son reutilizados por las migraciones de nuevas instalaciones. Se revisa el plan con `php spark ikontrol:upgrade:plan --target=1.1.8`; la ejecución explícita es `php spark ikontrol:upgrade --target=1.1.8 --yes`, únicamente después de verificar el baseline real, destino QA local y que la conexión del proceso tenga privilegios de esquema aprobados. No se cambian `.env` ni privilegios para ejecutar el upgrade. Se guardan UUID, ambiente, clave de idempotencia, snapshot de identidad e importe disponible declarado, y conceptos separados calculados por el resolver comercial fiscal existente. Se permiten varias notas parciales por UUID y ambiente mientras su suma reservada no exceda el disponible base declarado. El total original y ese disponible base quedan congelados desde la primera nota. Los intentos inciertos y borradores también reservan importe hasta su conciliación. Una clave de solicitud repetida devuelve la misma nota. Ninguno de esos datos representa una consulta al SAT. El flujo no crea venta, ingreso, aplicación administrativa ni CFDI interno de origen. La revisión local bloquea UUID interno, RFC emisor o receptor no coincidente, ambiente distinto, concepto sin configuración fiscal y monto superior al saldo restante. La validación final con una factura externa válida, XSD y timbrado auténtico DEV corresponde a Dot y queda pendiente antes de publicar.

## Ambientes: implementación frente a objetivo

[Fiscal.php](../app/Config/Fiscal.php), [TimbradorXpress.php](../app/Config/TimbradorXpress.php) y el [adaptador](../app/Services/Fiscal/Pac/TimbradorXpressRestAdapter.php) son las fuentes de comportamiento actual. Entorno de CodeIgniter, modo de ejecución fiscal y destino PAC son conceptos distintos; actualmente todavía existen dependencias y guardas específicas de entorno. El adaptador Base bloquea producción.

Unificar sandbox/production bajo el mismo pipeline y una sola selección fiscal es trabajo pendiente de conciliación, no una capacidad certificada por este documento. No copies la configuración operativa de Navika para habilitarlo.

Para contexto de diseño consulta [control comercial de timbres](fiscal/stamp-commercial-control.md) y [vault CSD](INCREMENTO_A2_VAULT_CSD.md). Son antecedentes: verifica sus afirmaciones contra el código al modificar esos flujos; no contienen autorización para operar credenciales o servicios reales.
