# DIRECTRIZ OFICIAL — CONTRATO FUNCIONAL Y ARQUITECTÓNICO DE iKONTROL v1.0

**Propietario y aprobación:** Carlos, propietario de iKontrol\
**Coordinación arquitectónica:** ChatGPT\
**Versión:** 1.0\
**Fecha de aprobación:** 2026-12-29

Carlos, propietario de iKontrol, y ChatGPT, responsable de la coordinación arquitectónica, hemos definido las reglas de negocio que deberán regir el desarrollo del sistema.

Estas reglas tienen prioridad sobre las interpretaciones previas del código existente. Si el código contradice una regla aprobada, deberá considerarse una desviación que necesita evaluación.

El objetivo es evitar seguir corrigiendo individualmente errores derivados de criterios contradictorios entre servicios.

## 1. Responsabilidades

- Carlos: propietario del producto y definición de reglas de negocio.
- ChatGPT: arquitectura, especificaciones y evaluación técnica.
- Dot: coordinación de desarrollo, verificación independiente y QA.
- Codex: implementación, pruebas técnicas y documentación.
- Carlos: publicación y despliegues autorizados.

Codex no deberá tomar unilateralmente decisiones que modifiquen las reglas de negocio.

## 2. Contrato funcional obligatorio

### CF-001 — Independencia del ambiente fiscal del receptor

Los clientes y sus perfiles fiscales son independientes del ambiente fiscal de ejecución.

Un mismo perfil receptor debe funcionar tanto en DEV como en PROD.

La selección de perfiles receptores no debe depender de environment.

La separación de ambientes debe mantenerse para:

- Emisores.
- Certificados y llaves privadas.
- Configuración y credenciales PAC.
- Documentos fiscales.
- Solicitudes de timbrado.
- Cancelaciones.
- Historial fiscal.

No se debe confundir la identidad fiscal del receptor con la infraestructura utilizada para emitir documentos fiscales.

### CF-002 — Perfil fiscal único

Cada cliente tendrá como máximo un perfil fiscal receptor.

No se implementará actualmente la selección de múltiples perfiles fiscales dentro de un mismo cliente.

Un cliente administrativo puede existir sin perfil fiscal, pero no podrá recibir documentos fiscales hasta completar los datos requeridos.

La existencia de múltiples perfiles históricos deberá tratarse como una desviación de datos que requiere evaluación, sin eliminar ni modificar automáticamente registros.

### CF-003 — Identidad fiscal inmutable

Una vez establecido el perfil fiscal, los siguientes campos serán inmutables como regla de negocio de iKontrol:

- RFC.
- Razón social o nombre fiscal.

Podrán actualizarse, conforme a las validaciones aplicables:

- Nombre comercial.
- Domicilio fiscal.
- Código postal.
- Régimen fiscal.
- Correos electrónicos.
- Teléfonos.
- Contactos.
- Otros datos administrativos.

Si una empresa necesita facturar con otro RFC o identidad fiscal, deberá crearse un cliente nuevo.

El cliente anterior conservará sus ventas, ingresos, adeudos y documentos fiscales.

Administrativamente podrá modificarse su nombre comercial para identificarlo como cliente histórico.

Esta política corresponde al diseño de iKontrol y no debe interpretarse como una afirmación de que la legislación fiscal impide cualquier cambio de denominación social conservando RFC.

### CF-004 — Inmutabilidad documental

Los documentos fiscales autorizados conservarán permanentemente:

- UUID.
- XML autorizado.
- Datos históricos del emisor.
- Datos históricos del receptor.
- Conceptos.
- Impuestos.
- Importes.
- Relaciones fiscales.

Una modificación posterior del cliente no deberá alterar documentos históricos.

Las cancelaciones y sustituciones conservarán el historial correspondiente.

### CF-005 — Independencia administrativa y fiscal

Las operaciones administrativas existen independientemente de su documentación fiscal.

Entidades administrativas:

- Clientes.
- Ventas.
- Ingresos.
- Aplicaciones de ingresos.
- Saldos.
- Conciliaciones.

Entidades fiscales:

- Facturas.
- Complementos de pago.
- Notas de crédito.
- Cancelaciones.
- Documentos relacionados.

Una venta puede existir sin factura.

Un ingreso puede existir sin complemento.

La emisión fiscal no debe duplicar operaciones administrativas existentes.

### CF-006 — Relación venta-factura

Una venta podrá tener como máximo una factura vigente.

No se implementará actualmente:

- Agrupación de varias ventas en una sola factura.
- División de una venta entre varias facturas vigentes.

La relación funcional será 1:1 para documentos vigentes.

Se conservará el historial de facturas canceladas y sustituidas.

Una venta sin factura podrá facturarse desde iKontrol o vincularse a un CFDI externo válido.

### CF-007 — Relación entre ventas e ingresos

La relación será muchos a muchos, N:M.

Un ingreso administrativo podrá aplicarse a una o varias ventas.

Una venta podrá recibir uno o varios ingresos.

Cada aplicación deberá conservar su importe individual.

Ejemplo:

Ingreso: $1,000,000.

Aplicaciones:

- Venta A: $250,000.
- Venta B: $350,000.
- Venta C: $400,000.

Debe existir un único ingreso administrativo con tres aplicaciones.

No se deben crear tres ingresos independientes para representar una sola transferencia.

### CF-008 — Complementos de pago

Para generar un complemento deberá existir previamente el ingreso administrativo correspondiente.

El complemento utilizará ese ingreso y sus aplicaciones a ventas.

La regla funcional actual de iKontrol será un complemento vigente por ingreso elegible, por el importe total recibido, siempre que fiscalmente proceda.

Un complemento podrá relacionar una o varias facturas PPD del mismo receptor.

La generación del complemento no deberá crear nuevamente los ingresos ni sus aplicaciones.

No se permitirá emitir complementos parciales de un mismo ingreso como mecanismo para omitir ventas o documentación fiscal faltante.

Si las aplicaciones no permiten documentar fiscalmente el importe completo, se bloqueará la emisión y se explicará al usuario qué necesita resolver.

Los escenarios excepcionales, como anticipos, ingresos sin aplicación, operaciones mixtas PUE/PPD o aplicaciones incompatibles, deberán identificarse expresamente y no resolverse mediante datos fiscales inventados.

### CF-009 — Facturas externas

Un complemento requiere documentos fiscales válidos y previamente autorizados.

Si una venta fue facturada fuera de iKontrol, deberá permitirse relacionar el CFDI externo correspondiente.

Preferentemente mediante importación de su XML original.

Podrá considerarse captura manual, siempre que existan todos los datos necesarios y se valide la información fiscal.

Deberán verificarse, según corresponda:

- UUID.
- Identidad del emisor.
- Identidad del receptor.
- Moneda.
- Método de pago.
- Importe.
- Impuestos.
- Saldo fiscal.
- Historial de parcialidades.
- Estado del documento.

No se deben inventar impuestos, UUID ni saldos para completar información faltante.

Si una venta todavía no ha sido facturada, sugerir generar su factura.

Si falta información fiscal obligatoria, bloquear el complemento.

### CF-010 — Parcialidades fiscales

Una factura PPD podrá recibir múltiples pagos y relacionarse con múltiples complementos.

El número de parcialidad corresponde a cada documento fiscal relacionado, no al cliente ni al complemento completo.

Cada aplicación fiscal deberá conservar:

- IdDocumento.
- NumParcialidad.
- ImpSaldoAnt.
- ImpPagado.
- ImpSaldoInsoluto.
- Moneda y equivalencias correspondientes.
- Impuestos DR aplicables.

Ejemplo:

Factura PPD de $100,000.

Primer ingreso: $20,000.\
Parcialidad 1.\
Saldo anterior: $100,000.\
Saldo insoluto: $80,000.

Segundo ingreso: $30,000.\
Parcialidad 2.\
Saldo anterior: $80,000.\
Saldo insoluto: $50,000.

Tercer ingreso: $50,000.\
Parcialidad 3.\
Saldo anterior: $50,000.\
Saldo insoluto: $0.

Un complemento que relacione varias facturas podrá contener números de parcialidad diferentes para cada UUID.

Los cálculos deberán considerar correctamente documentos fiscales previamente autorizados, notas de crédito y demás operaciones fiscales aplicables.

No confundir saldo administrativo con saldo fiscal.

### CF-011 — Notas de crédito

Una factura podrá tener una o varias notas de crédito.

Las notas de crédito deberán conservar sus relaciones fiscales y producir los efectos administrativos correspondientes conforme al tipo de operación.

Una nota de crédito no deberá inventar un ingreso administrativo.

Los importes de las notas de crédito deberán reflejarse correctamente en los saldos, conciliaciones y resúmenes financieros.

### CF-012 — Cancelaciones independientes

Cancelar un ingreso administrativo, cancelar un complemento y cancelar una nota de crédito son operaciones independientes.

Cancelar un complemento:

- No cancela el ingreso administrativo.
- No elimina sus aplicaciones.
- No reactiva automáticamente el adeudo administrativo.
- Conserva la evidencia histórica.
- Permite emitir un sustituto cuando fiscalmente corresponda.

Cancelar un ingreso administrativo:

- Revierte las aplicaciones correspondientes.
- Recalcula los saldos administrativos.
- Debe respetar las dependencias fiscales existentes.
- No cancela silenciosamente documentos fiscales.

Cancelar una nota de crédito:

- Revierte los efectos que correspondan una vez confirmado su estado fiscal.
- No crea ni elimina ingresos automáticamente.

Cancelar una factura:

- No elimina automáticamente la venta administrativa.
- Conserva el historial fiscal.
- Debe respetar documentos fiscales relacionados.

Las solicitudes con estado de cancelación desconocido no deberán reenviarse automáticamente.

### CF-013 — Idempotencia e integridad

Ninguna operación fiscal deberá provocar:

- Duplicación de ingresos.
- Duplicación de aplicaciones.
- Duplicación de complementos vigentes para el mismo ingreso.
- Retimbrado de documentos ya autorizados.
- Alteración de XML históricos.
- Pérdida de UUID.
- Modificación silenciosa de datos fiscales autorizados.

Las respuestas ambiguas del PAC deberán conciliarse antes de realizar nuevos intentos.

## 3. Cardinalidad oficial

| Relación | Cardinalidad | Regla |
|---|---:|---|
| Cliente → Perfil fiscal | 1:0..1 | Un cliente tiene cero o un perfil receptor. |
| Cliente → Ventas | 1:N | Un cliente puede tener varias ventas. |
| Venta ↔ Ingresos | N:M | La relación se representa mediante aplicaciones con importe individual. |
| Venta → Factura vigente | 1:0..1 | Máximo una factura vigente por venta. |
| Ingreso elegible → Complemento vigente | 1:0..1 | Un complemento vigente por ingreso elegible. |
| Complemento → Documentos fiscales relacionados | 1:N | Puede relacionar una o varias facturas PPD del mismo receptor. |
| Factura PPD → Aplicaciones fiscales de complementos | 1:N | Cada parcialidad conserva sus saldos e impuestos. |
| Factura → Notas de crédito | 1:N | Conserva relaciones y efectos fiscales/administrativos. |

Las cardinalidades de documentos vigentes no eliminan la necesidad de conservar documentos cancelados y sustituidos.

## 4. Desviaciones y excepciones pendientes

### CF-001-D01 — Separación de documentos relacionados por ambiente

**Prioridad:** P0.\
**Estado:** pendiente de corrección y verificación en RC8.\
**Regla afectada:** CF-001 y CF-009.

Dot verificó con fixture SQLite sintético que `PaymentComplementDraftService::eligibleForPayment()` devuelve documentos fiscales de DEV y PROD conjuntamente. En DEV devolvió `[100,101]` y en PROD también `[100,101]`. El resultado esperado es `[100]` en DEV y `[101]` en PROD.

Esta evidencia describe el método local con datos sintéticos. No demuestra que el resultado llegue al PAC ni representa una prueba contra la base comercial de SmartFree TEST. Hasta resolver la desviación, la publicación de RC7 no está autorizada.

La corrección deberá mantener la identidad receptora compartida conforme a CF-001 y aplicar la separación de ambiente al seleccionar documentos fiscales relacionados. No deberá modificar documentos históricos ni ejecutar timbrados.

### Excepciones de negocio por definir

Los casos de anticipos, ingresos sin aplicación, pagos mixtos PUE/PPD, aplicaciones incompatibles y posibles escenarios fiscales excepcionales requieren definición explícita del propietario antes de ampliar su tratamiento funcional.

## 5. Aceptación y gobierno de cambios

Una implementación cumple este contrato cuando sus servicios y consultas aplican las reglas de identidad, cardinalidad, ambiente e inmutabilidad correspondientes, y las pruebas de comportamiento cubren sus casos y desviaciones documentadas.

Los cambios a este contrato requieren aprobación del propietario Carlos y evaluación arquitectónica de ChatGPT. Codex y Dot implementan y verifican las decisiones aprobadas. Una desviación de código se documenta y se corrige por separado, sin cambiar unilateralmente este contrato.
