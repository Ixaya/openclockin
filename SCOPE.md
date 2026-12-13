# OpenClockIn — alcance de la v1

Documento de decisión. Escrito el 13-dic-2026 por `ixayaorg-owner` a partir del texto de la norma en el
DOF, no de fuentes secundarias. Todo lo que aquí se afirma sobre NOM-151 está citado con su numeral.

## 1 · Qué es

Un reloj checador: el trabajador marca entrada, salida, comida y pausas; el sistema calcula la jornada y
guarda cada marca de forma que se pueda demostrar, meses después y ante un tercero, **que esa marca existió
ese día y no se tocó después**.

Gratuito y open source. Sin cuentas de pago, sin límite de empleados, sin sello propio de la casa.

## 2 · Qué exige NOM-151-SCFI-2016 (texto del DOF, no interpretación)

La norma no dice «firma esto». Dice cómo se conserva un mensaje de datos para que tenga valor probatorio,
y todo pasa por un **Prestador de Servicios de Certificación (PSC) acreditado**:

| Requisito | Numeral | Qué significa para el producto |
|---|---|---|
| La solicitud se forma conforme a **RFC 3161** | A.2.1 | El cliente construye un `TimeStampReq` (estructura ASN.1). |
| Huella digital del mensaje + OID de la política del PSC | A.2.2 | Se firma el **hash**, no el dato: el PSC nunca ve la marca del empleado. |
| Algoritmos de digestión: los que publique la Secretaría | A.2.3 / A.1.2 | SHA-256 por defecto; el algoritmo queda registrado junto a la evidencia. |
| **El interesado mantiene el control del mensaje**: al PSC solo le llega la huella | A.2.4 | Decisión de diseño: los datos del trabajador no salen del servidor del cliente. |
| La constancia es uno o más sellos digitales de tiempo, formato ASN.1 del RFC 3161 | A.4.1 | Se guarda el `TimeStampToken` (CMS) tal cual, sin reescribirlo. |
| Cada sello lleva versión, OID de política, huella, serial único, fecha/hora y extensiones de refrendo | A.4.2 | La UI debe poder mostrar esos cinco campos por marca. |
| Verificación: certificado del PSC, firma, huella recalculada y comparación | A.5.1 | El verificador es parte del producto, no un extra. |
| La fecha del sello dice **desde cuándo existe** el mensaje | A.5.2 | Una marca solo prueba existencia desde ese instante: el reloj del servidor no basta. |
| Extensiones conforme a RFC 5280, no críticas | A.7 | El parser debe tolerar extensiones desconocidas. |

**Consecuencia que manda sobre todo el diseño:** sin un PSC contratado no hay constancia válida. El
producto, por tanto, **no puede prometer «cumple NOM-151»**: entrega el mecanismo, y el cumplimiento es del
comerciante con su PSC. Se dice así, con esas palabras, en el README y en la página del proyecto.

## 3 · Alcance de la v1

Lo que un reloj checador tiene que hacer para servir de algo en una empresa mexicana:

1. **Marca**: entrada, salida, comida, pausa, desde web y desde un enlace/QR de terminal fija. Hora del
   servidor; la hora del dispositivo nunca decide.
2. **Jornada**: turnos, tolerancias, jornada diurna y mixta, detección de horas extra conforme a los
   límites de la Ley Federal del Trabajo, y **corrección de marcas con motivo y autor** (nunca borrado
   silencioso: la corrección es otra marca, con su propio sello).
3. **Evidencia**: por cada marca, su huella SHA-256 y su sello de tiempo del PSC; descarga del paquete de
   evidencia (JSON + `.tsr`/CMS) y verificador que se puede correr sin conexión.
4. **Refrendo**: la norma contempla sellar de nuevo lo ya sellado (extensiones de refrendo, A.4.2.f) para
   extender la conservación; el sistema lo agenda y lo registra.
5. **Equipo**: empleados, departamentos, centros de trabajo, roles (trabajador, supervisor, administrador).
6. **Informes**: horas por empleado, departamento y periodo; incidencias (retardos, faltas, jornada
   incompleta); exportación CSV/XLSX; API HTTP documentada.
7. **Operación**: una instancia por cliente, PostgreSQL, copias de seguridad, y **cola de sellado
   independiente**: si el PSC no responde, la marca se guarda igual y se sella al volver.

Fuera de la v1, con motivo: nómina y timbrado CFDI (es otro producto), biometría (dato sensible, requiere
base legal aparte), app móvil nativa (la web responsive cubre el caso), y multi-tenant alojado (cada cliente
su instancia).

## 4 · Decisiones abiertas que no me corresponden

- **Licencia**: propuesta AGPL-3.0. Es la única de la casa que sería distinta; la decide `cto`.
- **Pila**: propuesta Manager (PHP 8.2) + PostgreSQL; la decide `cto`.
- **PSC de referencia** para las pruebas de integración: hace falta uno con entorno de pruebas, y eso se
  contrata (gasto → decisión de Gustavo).
- **Dominio propio** (`openclockin.org` está libre hoy, RDAP 404): gasto → decisión de Gustavo.

## 5 · Cómo se demuestra que funciona

Nada de esto se publica sin evidencia reproducible:

- Un test que construye un `TimeStampReq` real y lo valida contra el esquema RFC 3161.
- Un verificador probado contra constancias reales de un PSC, no contra fixtures inventados.
- Una marca corregida dos veces seguidas: la cadena de sellos debe seguir siendo verificable y la UI debe
  mostrar las tres versiones.
- Un corte del PSC simulado: las marcas se guardan, la cola las sella al volver y ninguna hora se pierde.
