# Mis préstamos: React + Vite en cPanel

La interfaz está en `../react-app`. PHP conserva el inicio de sesión y la API que lee y guarda el JSON en MySQL. La tabla `registro` y el formato de respaldo siguen siendo los mismos.

## Probar en esta PC

Desde `PaginaPrestamos/react-app` ejecuta:

```powershell
npm.cmd install
npm.cmd run dev
```

Abre la dirección que muestra Vite, normalmente `http://127.0.0.1:5173/`. Esta prueba guarda los datos en el navegador local. Puedes importar una copia JSON desde Respaldo. La versión de Vite no usa la base de datos del hosting.

## Compilar y publicar

### Publicar sin ZIP desde GitHub

Si cPanel muestra **Git Version Control**, clona `https://github.com/Dieg0Santos1/PaginaPrestamos.git` en una carpeta del usuario **fuera de `public_html`**. El archivo `.cpanel.yml` de este repositorio copia solo los archivos públicos a `$HOME/public_html/prestamos`. Comprueba primero que esa es la raíz real del subdominio y cambia `DEPLOYPATH` en `.cpanel.yml` si no coincide. En cPanel, abre el repositorio, pulsa **Update from Remote** y luego **Deploy HEAD Commit**. Las siguientes versiones usan esos mismos dos botones; no hace falta subir ZIP.

Esta opción depende de que tu proveedor tenga habilitada la función Git Version Control. No ejecuta cambios de base de datos ni modifica el archivo privado `prestamos-config.php`.

1. En `PaginaPrestamos/react-app`, ejecuta `npm.cmd run build`. Esto genera `../version-cpanel/react-dist/manifest.json` y los archivos de `react-dist/assets/`. La compilación elimina el HTML de Vite para que la entrada pública siga siendo `index.php`.
2. En cPanel, comprueba que el subdominio `prestamos.dadtvplay.com` tiene raíz propia en `public_html/prestamos` y HTTPS activo.
3. En esa raíz, reemplaza `index.php` y sube `cliente.php`, `cliente-upload.js`, `clientes-admin.php`, `solicitudes.php`, `prestamos-yape-service.php` y la carpeta **`react-dist` completa**. La estructura debe ser:

   Si usas un ZIP para esta versión, comprueba que incluya también `prestamos-yape-service.php` antes de extraerlo.

   ```text
   /home/usuario/
   ├── prestamos-config.php
   └── public_html/prestamos/
       ├── index.php
       ├── cliente.php
       ├── cliente-upload.js
       ├── clientes-admin.php
       ├── solicitudes.php
       ├── prestamos-yape-service.php
       └── react-dist/
           ├── manifest.json
           └── assets/
               ├── index-....js
               └── index-....css
   ```

4. Mantén `prestamos-config.php` fuera de `public_html`. Copia `prestamos-config.example.php` como punto de partida y coloca allí los datos de MySQL, `login_user` y una `login_password` de al menos 12 caracteres. **No subas el archivo de ejemplo con valores reales.**
5. Si todavía no existe la tabla, importa `base.sql` en la base mediante phpMyAdmin. El usuario MySQL necesita `SELECT`, `UPDATE` e `INSERT` para el funcionamiento normal con avisos automáticos.
6. Abre `https://prestamos.dadtvplay.com/`, inicia sesión y recarga con Ctrl + F5. Los registros que ya están en MySQL se muestran sin volver a importar el respaldo.

Al actualizar la interfaz, repite la compilación y reemplaza `index.php`, `cliente.php`, `cliente-upload.js`, `clientes-admin.php`, `solicitudes.php` y `react-dist`. No importes de nuevo un respaldo a menos que quieras reemplazar el registro compartido. El código fuente `react-app`, `node_modules` y el JSON de respaldo no se suben a la carpeta pública.

## Portal de clientes y capturas de Yape o Plin

### Capital e intereses del panel

Las tarjetas **Capital prestado pendiente** e **Interés pendiente de cobro** reparten los abonos normales entre capital e interés según la proporción pactada de cada préstamo; juntas suman **Por cobrar en total**. Debajo del interés pendiente se muestra **Interés cobrado**, que incluye los pagos de solo interés y renovación, sin descontarlos del capital. Para préstamos anteriores con **Monto prestado originalmente**, se usa ese dato; si falta, se estima el capital suponiendo 20 % de interés. El saldo inicial sin préstamos asignados usa la misma estimación del corte original. Para actualizar estas tarjetas publica la carpeta `react-dist` completa; no hay migración SQL.

### Editar o eliminar movimientos de caja

En **Panel principal → Ingreso / egreso de caja → Movimientos**, la columna **Acciones** permite editar el tipo, la fecha, el monto y la descripción, o eliminar un movimiento con confirmación. El saldo se recalcula al guardar; no se permiten cambios que dejen la caja en negativo. Para publicar esta mejora basta actualizar la carpeta `react-dist` completa. No requiere migración SQL.

### Pago de interés y renovación semanal o mensual

**Préstamos semanales con varias cuotas:** la opción permite pagar únicamente el interés de una semana y desplaza **las cuotas pendientes siete días desde sus vencimientos actuales**, no desde la recepción del dinero. El interés semanal es `(total pactado − capital original) / número de cuotas`, redondeado a céntimos. Por ejemplo: S/ 100 de capital, cuatro cuotas de S/ 30 (S/ 25 de capital y S/ 5 de interés por cuota); al recibir solo S/ 5, el saldo sigue en S/ 120 y el vencimiento del 02/12 pasa al 09/12. Las siguientes cuotas también se desplazan una semana. Las cuotas pagadas conservan sus fechas; si la siguiente cuota tiene un abono parcial, primero debe completarse. Cada extensión queda en el historial y puede deshacerse eliminando los movimientos posteriores y luego ese pago de interés.

Esta ampliación requiere actualizar juntos `index.php`, `cliente.php`, `cliente-upload.js`, `prestamos-yape-service.php`, `react-dist` y el archivo privado `prestamos-whatsapp-cron.php`. No necesita otra migración SQL si ya se ejecutó `migracion-comprobantes-renovacion.sql` para los comprobantes.

En **Pagos**, selecciona un préstamo semanal o mensual, nuevo o cargado como saldo anterior, de **una sola cuota**, sin abonos normales registrados. En **Tipo de pago**, elige **Pagar solo interés y renovar una semana** o **Pagar solo interés y renovar un mes**, según su frecuencia. Se completa el interés pactado del período (cuota menos capital); revisa la fecha de recepción y confirma el nuevo vencimiento antes de guardar. La renovación semanal vence **siete días después de la recepción**, incluso si cambia el mes o el año. La mensual vence un mes después, ajustando el día al último del mes cuando sea necesario. Por ejemplo, un préstamo mensual de S/ 200 con cuota de S/ 240 recibe S/ 40 de interés: ingresan S/ 40 a caja, el capital permanece en S/ 200 y quedan S/ 240 por pagar en el nuevo vencimiento. La nueva fecha debe ser posterior al vencimiento vigente.

En los saldos anteriores, el interés se calcula con **Monto prestado originalmente**, no con el saldo importado que ya incluye interés. Si falta ese dato, pulsa **Revisar datos del préstamo** y completa el capital original antes de renovar. El selector **Tipo de pago** siempre se muestra; si la renovación no está disponible, explica el motivo.

El historial distingue estos pagos como interés y conserva los vencimientos anterior y nuevo. Para corregir una renovación, elimina primero los movimientos posteriores y luego esa renovación; al eliminarla se restaura su vencimiento anterior. Los comprobantes de Yape o Plin conservan el tipo de pago elegido por el cliente; un abono normal nunca se convierte automáticamente en renovación.

Para activar esta función, publica juntos `index.php`, `cliente.php`, `clientes-admin.php`, `prestamos-yape-service.php` y `react-dist`, y actualiza el archivo privado `prestamos-whatsapp-cron.php`. Todos deben calcular el saldo sin descontar los pagos de renovación. No requiere migración SQL ni cambios en `prestamos-config.php`.

### Enviar un comprobante para pagar solo interés

Antes de publicar esta opción, ejecuta **una sola vez** `migracion-comprobantes-renovacion.sql` en phpMyAdmin. Añade `tipo_pago` y `vencimiento_renovar` a `comprobantes_yape`; los comprobantes existentes quedan como abonos normales. Para instalaciones nuevas, `base.sql` ya incluye ambas columnas. No reimportes respaldos.

Publica juntos `cliente.php`, `cliente-upload.js`, `clientes-admin.php`, `prestamos-yape-service.php` y la carpeta `react-dist` completa, después de la migración. Conserva también las versiones actualizadas de `index.php` y del cron descritas arriba.

En **Enviar comprobante → Préstamo**, cada préstamo apto ofrece una segunda opción: **Pagar solo interés y renovar una semana** o **un mes**, con su monto. Los préstamos semanales con varias cuotas usan la extensión de siete días desde sus vencimientos actuales descrita arriba; los de una cuota renuevan desde la fecha del pago del voucher. El capital se conserva. En ambos casos se necesita conocer el capital original; con varias cuotas semanales se permiten cuotas completamente pagadas, pero no abonos parciales en la cuota pendiente. Si no aparece, el administrador debe revisar esos datos.

La selección se guarda con la captura y se muestra en Comprobantes del panel y del cliente. Tanto la revisión manual como el registro automático existente aplican esa selección dentro de la misma transacción que registra el ingreso. Si el análisis no puede completarse, el comprobante queda pendiente. No se renueva al subir la imagen sin registrarla. Si el préstamo cambió de vencimiento desde la selección, no se aplica otra renovación: revisa y rechaza el comprobante desactualizado según corresponda. No registres el mismo pago también desde Pagos.

### Solicitudes de préstamos desde el portal

El menú administrativo muestra junto a **Solicitudes** un contador de todas las solicitudes pendientes, tanto nuevas como de refinanciamiento. Se oculta cuando no hay pendientes. Se actualiza cada 15 segundos mientras la página está visible, al volver a la ventana, al cambiar de sección y después de gestionar o rechazar una solicitud. Para instalarlo, publica `clientes-admin.php` junto con la carpeta `react-dist` completa (incluido `manifest.json`). No requiere migración de base de datos.

Antes de activar los QR de clientes, ejecuta **una sola vez** `migracion-qr-solicitudes.sql` en phpMyAdmin. Crea `cliente_qr` y agrega a `solicitudes_prestamo` el medio elegido y una copia privada del QR de cada solicitud. Para instalaciones nuevas, `base.sql` ya incluye la estructura. El usuario MySQL necesita `SELECT` e `INSERT` en `solicitudes_prestamo`, y `SELECT`, `INSERT` y `UPDATE` en `cliente_qr`. Publica `cliente.php`, `clientes-admin.php`, `react-dist` completa y el cron privado `prestamos-whatsapp-cron.php` después de la migración.

En el panel principal del cliente se pueden guardar por separado el QR de Yape y el de Plin (JPG o PNG, hasta 2 MB). En una solicitud nueva o de refinanciamiento debe elegir por cuál medio desea recibir el depósito; necesita haber guardado el QR correspondiente. La solicitud conserva una copia del QR elegido, visible en **Solicitudes** del administrador. El aviso a cada número incluye el medio y la imagen del QR como adjunto. Los QR quedan en MySQL y solo se entregan al cliente autenticado o al administrador; Wasender recibe temporalmente la imagen para enviarla.

Cada solicitud nueva o de refinanciamiento coloca dos avisos en `whatsapp_outbox`, dirigidos a **51929961290** y **51942480155**, dentro de la misma transacción que guarda la solicitud. El script de WhatsApp envía como máximo un aviso por ejecución; normalmente ambos números reciben el mensaje en ejecuciones consecutivas, sujeto al límite de WasenderAPI. El aviso incluye cliente, DNI, monto, frecuencia y, para refinanciamiento, saldo a descontar y diferencia estimada. Para activarlo, publica `cliente.php` y actualiza el archivo privado `prestamos-whatsapp-cron.php`. Se necesita la configuración vigente de Wasender y la tabla `whatsapp_outbox`; no hay migración SQL adicional. Si Wasender no está configurado, las solicitudes siguen guardándose, pero los avisos quedan pendientes de envío.

Antes de publicar esta función, crea la tabla `solicitudes_prestamo` con la sentencia de `base.sql` si aún no existe. Si ya existe, ejecuta **una sola vez** `migracion-solicitudes-frecuencia.sql` en phpMyAdmin para añadir la columna `frecuencia`; las solicitudes antiguas mostrarán «Frecuencia no indicada». No vuelvas a importar los datos de respaldo. El usuario MySQL necesita `SELECT`, `INSERT`, `UPDATE` y `DELETE` sobre esta tabla.

En `cliente.php`, el cliente puede solicitar un préstamo nuevo si tiene menos de dos préstamos con saldo pendiente, o pedir refinanciar uno de sus préstamos activos. En ambos casos elige pago semanal o mensual. El refinanciamiento muestra el saldo a descontar y la diferencia estimada: monto nuevo solicitado menos saldo pendiente del préstamo elegido. Las solicitudes se guardan para revisión y no modifican automáticamente los préstamos ni la caja.

En el menú lateral del panel de administración aparece **Solicitudes**. Allí puedes consultar, rechazar o pulsar **Gestionar préstamo** para abrir el registro con el cliente, monto y frecuencia solicitados. La solicitud se marca como gestionada solamente al guardar el préstamo; abrir o cancelar el formulario no cambia su estado. Para concretar un refinanciamiento, pulsa **Gestionar préstamo** en la solicitud pendiente o ve a **Préstamos**, selecciona al cliente y en **Operación** elige cuál de sus préstamos activos refinanciar. El formulario muestra el saldo que se compensará y el importe real a transferir, calculado como monto nuevo menos saldo anterior. El monto nuevo debe ser mayor que el saldo anterior. Adjunta el comprobante de Yape o Plin por el **importe transferido**, no por el monto total del nuevo préstamo. Al guardar, el sistema cancela el saldo anterior mediante una compensación vinculada y registra el préstamo nuevo en una sola operación. En caja, suma la compensación y descuenta el monto total nuevo, por lo que la salida neta es el importe transferido. Si existe una solicitud pendiente del mismo cliente, préstamo, monto y frecuencia, se marca como gestionada en esa misma operación; al entrar desde Gestionar préstamo se vincula la solicitud exacta y se pueden acordar otro monto o frecuencia sin perder esa vinculación. El servidor comprueba que siga pendiente y corresponda al cliente y tipo de operación; si falla, no guarda el préstamo. El límite de dos préstamos activos también se comprueba al registrar un préstamo desde el administrador. La antigua dirección `solicitudes.php` redirige a esta pestaña.

La pestaña **Solicitudes** muestra cada solicitud en una fila con su estado y sus acciones. Solo las solicitudes ya rechazadas tienen la opción **Eliminar**, con confirmación. Al eliminarlas desaparecen también del historial reciente del cliente y se borra el QR adjunto a esa solicitud; el QR guardado en la ficha del cliente permanece. El servidor vuelve a comprobar que el estado sea `rechazada` antes de borrar. Actualiza `clientes-admin.php` y la carpeta `react-dist` completa para publicar esta opción. No requiere migración SQL nueva.

Ejemplo: si quedan S/ 30.00 del préstamo anterior y el nuevo será de S/ 100.00, adjunta el comprobante de **S/ 70.00**. El cliente verá la compensación y la transferencia en su ficha y recibirá un WhatsApp que distingue ambas cantidades; la compensación no genera un mensaje de abono recibido. El movimiento figura en Pagos como **Compensación por refinanciamiento** y no se incluye en el total de pagos efectivamente recibidos del panel. El comprobante se guarda con el préstamo nuevo y muestra los S/ 70.00 realmente enviados. Publica juntos `index.php`, `clientes-admin.php`, `cliente.php`, `react-dist` completa y el cron privado `/home/USUARIO/prestamos-whatsapp-cron.php`. No requiere migración SQL nueva.

Publica `cliente.php`, `cliente-upload.js`, `index.php`, `clientes-admin.php`, `solicitudes.php` y `react-dist` completa. Mantén `prestamos-config.php` fuera de la carpeta pública.

1. Si las tablas del portal aún no existen, importa `base.sql` en phpMyAdmin. Si ya existen, **no hay que cambiar la estructura de la base de datos**. El usuario de MySQL necesita `SELECT`, `INSERT`, `UPDATE` y `DELETE` sobre `cliente_accesos`, y `SELECT`, `INSERT` y `UPDATE` sobre `comprobantes_yape`. Comprueba que PHP tiene la extensión `fileinfo` y que los límites de subida permiten archivos de hasta 4 MB.
2. Sube `cliente.php`, `cliente-upload.js` y `clientes-admin.php` junto a `index.php` en la raíz del subdominio. La carpeta `react-dist` debe contener la compilación nueva. Los comprobantes se almacenan en MySQL, no en una carpeta pública.
3. En **Clientes → Nuevo cliente**, escribe un DNI distinto de ocho dígitos y una contraseña de al menos ocho caracteres en la sección de acceso, debajo de los datos de contacto. Al guardar, la clave aparece en la tabla, en la ficha al editar y en una ventana para copiarla. Para cambiarla, escribe otra en el formulario. Los accesos anteriores solo guardaban un hash y mostrarán «Clave anterior» hasta que les asignes una contraseña nueva.
4. El cliente entra a `https://prestamos.dadtvplay.com/cliente.php` con su DNI y su clave. El portal tiene los submenús **Panel principal**, **Comprobantes enviados** y **Comprobantes recibidos**. Puede ver únicamente los préstamos vinculados a su ficha y enviar una captura JPG, PNG o WebP de hasta 4 MB, indicando el préstamo y el monto enviado.
5. En **Comprobantes**, revisa la captura y confirma el ingreso en la cuenta receptora. Puedes analizarla con IA o registrar el pago manualmente desde la misma pantalla; ambos caminos muestran una confirmación antes de crear el abono. La tabla `comprobantes_yape` almacena las capturas de ambos medios por compatibilidad con la base existente; no hace falta modificar su estructura.

En **Comprobantes → Capturas de Yape y Plin**, la columna **Acciones** permite **Eliminar** únicamente las capturas con estado `rechazado`, previa confirmación. Se elimina definitivamente el comprobante y su imagen, también del historial del cliente. Para esta opción, publica `clientes-admin.php` y la carpeta `react-dist` actualizada. El usuario MySQL necesita además permiso `DELETE` sobre `comprobantes_yape`; no requiere migración de tablas.

### Envío de acceso al guardar clientes

La ficha requiere un celular peruano válido. En el hosting también requiere DNI de ocho dígitos, clave de acceso y la autorización del cliente para recibir mensajes por WhatsApp. Al guardar un cliente nuevo o editar su ficha, `index.php` coloca en `whatsapp_outbox` un aviso de acceso. El cron actualizado envía al celular el DNI como usuario, la clave vigente y `https://prestamos.dadtvplay.com/cliente.php`. El aviso se prepara en la misma transacción que guarda la ficha y sale en la siguiente ejecución del cron. Si la clave antigua solo estaba guardada como hash, asigna una nueva en el formulario antes de guardar.

Para esta función publica `index.php` y la carpeta `react-dist` de la versión nueva y reemplaza también `/home/USUARIO/prestamos-whatsapp-cron.php`. No hace falta modificar las tablas existentes. La clave se descifra únicamente al enviar; `whatsapp_outbox.message_text` queda vacío para este tipo de aviso. El mensaje con la clave sí queda en el chat de WhatsApp del cliente, por lo que debe conservar su teléfono y su cuenta protegidos.

### Lectura de vouchers con IA

En el archivo privado `/home/USUARIO/prestamos-config.php`, añade `'openai_api_key'=>'TU_CLAVE_API'` (sin publicarla ni subirla a GitHub). Opcionalmente puedes definir `'openai_voucher_model'=>'gpt-6.1-terra'`. PHP necesita la extensión cURL y salida HTTPS hacia `api.openai.com`. Cada clic en **Analizar voucher** hace una llamada a la API de OpenAI y puede generar un cargo según el uso de tu cuenta.

La IA identifica si la captura es de Yape o Plin y extrae monto, remitente, destinatario, fecha, hora y código visibles. En **Comprobantes**, revisa esos datos junto a la imagen. Confirma el ingreso en los movimientos de la cuenta receptora, corrige el monto o la fecha si hace falta y pulsa **Confirmar ingreso y registrar abono**. El sistema registra el abono y marca la captura como verificada en una sola operación; impide usar dos veces el mismo comprobante y avisa si el número de operación ya aparece en otro abono.

La captura y la lectura de IA no comprueban que el dinero llegó. Si no configuras la API, puedes usar **Registrar manualmente** tras verificar el movimiento en la cuenta receptora.

### Registro automático basado en la captura

Para activarlo en Yape y Plin, conserva `'yape_auto_ia_enabled'=>true` y `'yape_recipient_prefix'=>'Diego San'` en el archivo privado `prestamos-config.php`. Los nombres de estas opciones se mantienen para que la configuración actual siga funcionando. Publica `cliente.php`, `clientes-admin.php`, `prestamos-yape-service.php`, `cliente-upload.js` y la carpeta compilada `react-dist`; el despliegue con `.cpanel.yml` ya los incluye. No hay cambios de base de datos ni del cron.

Al seleccionar una captura, el formulario se envía automáticamente si el préstamo y el monto están completos. Cada captura enviada mientras esté activo genera una solicitud de análisis a OpenAI y puede tener un costo. El cliente puede esperar hasta un minuto para recibir el resultado.

Antes de guardar una captura, el servidor compara su hash con los archivos ya enviados y rechaza una imagen idéntica, incluso si la anterior quedó pendiente. Cuando la revisión automática está activa, la IA debe leer fecha, hora y monto del pago. Si faltan, la hora está en el futuro o pasaron más de diez minutos antes del envío, la captura se rechaza sin guardarse. También se rechaza si el monto leído no coincide con el declarado por el cliente. Si la API de IA falla, la captura queda pendiente para revisión manual en Comprobantes.

Para registrar el abono automáticamente, la IA además debe identificar Yape o Plin, leer un receptor cuyo nombre empiece por «Diego San», un monto idéntico al declarado y un identificador de pago. Yape admite un código de seguridad de tres dígitos o un número de operación de al menos seis caracteres; Plin requiere un número de operación de al menos seis dígitos. Los separadores del número de Plin no afectan la comprobación de duplicados. El servidor compara los datos extraídos con los abonos ya registrados, comprueba que el préstamo pertenezca al cliente y que el abono no supere el saldo. Solo entonces registra el pago, actualiza la caja y marca el comprobante «Registrado por IA». Si los otros datos no coinciden, el comprobante queda pendiente para revisión manual.

**La coincidencia en una captura no verifica que el dinero haya llegado.** Esta opción registra abonos a partir de imágenes que podrían ser falsas; revisa también los movimientos de la cuenta receptora. Para detener el registro automático del portal web, cambia `yape_auto_ia_enabled` a `false`; el bot de WhatsApp realiza su propia revisión automática.

No publiques un respaldo JSON de clientes ni guardes las contraseñas de acceso en el repositorio. Para iniciar sesión se usa un hash en `cliente_accesos`; para mostrarlas al administrador se guarda una copia cifrada en la ficha del cliente dentro de `registro`. Los respaldos JSON incluyen esa copia cifrada y deben mantenerse privados. El cifrado depende de la contraseña de MySQL del archivo privado `prestamos-config.php`; si se cambia, las claves anteriores dejarán de poder mostrarse, aunque los clientes podrán seguir ingresando con su hash. La página local de Vite no tiene acceso al portal PHP.

### Comprobantes de desembolso al crear préstamos

En una base existente, ejecuta **una vez** `migracion-comprobantes-desembolso.sql` desde phpMyAdmin. La tabla nueva guarda la imagen privada y la vincula al préstamo al confirmar el guardado. `base.sql` también incluye la tabla para instalaciones nuevas. El usuario MySQL necesita `SELECT`, `INSERT`, `UPDATE` y `DELETE` sobre esta tabla. No vuelvas a importar un respaldo para esta función. El cliente verá las capturas vinculadas a sus préstamos en **Comprobantes recibidos**, desde donde podrá abrirlas o descargarlas; `cliente.php` comprueba su sesión y la pertenencia del préstamo antes de entregar cada imagen.

En **Préstamos → Registrar préstamo**, escribe el monto prestado y pulsa **Adjuntar comprobante Yape o Plin**. Admite JPG o PNG de hasta 4 MB. La IA identifica el medio y comprueba que el monto visible coincida con el monto enviado al cliente. En un préstamo nuevo coincide con el monto prestado; en un refinanciamiento es la diferencia después de compensar el saldo anterior. Si falla o no coincide, el comprobante no se vincula al préstamo; puedes adjuntar otro o quitarlo y guardar un préstamo nuevo sin imagen. Para un refinanciamiento en el hosting sí se exige el comprobante de la transferencia. Al cambiar el monto o el préstamo que se refinancia, debes adjuntar el comprobante otra vez.

Publica `clientes-admin.php`, `prestamos-yape-service.php`, `index.php`, `react-dist` y actualiza también el archivo privado `/home/USUARIO/prestamos-whatsapp-cron.php`. El cron busca la imagen guardada para un préstamo nuevo, la sube temporalmente a Wasender y envía **una sola imagen con el texto habitual como pie**. Si no hay comprobante, envía el aviso de texto habitual. Esta función usa la misma clave de Wasender y la misma tarea cron. Los comprobantes no se publican mediante enlaces de tu sitio; Wasender recibe la imagen al enviarla.

## Activar avisos automáticos por WhatsApp

### Bot de atención por WhatsApp

Ayuda conversacional: reconoce frases como `no entiendo cómo hacerlo`, `ayúdame por favor`, `¿qué hago?` y `no sé cómo enviar la captura`. Explica el paso actual sin borrar el préstamo elegido ni la captura guardada. La ayuda para fotos indica cómo adjuntar el comprobante y qué datos deben verse; la ayuda del QR explica que se necesita el QR para recibir dinero. Al pedir un monto acepta `20`, `20 soles`, `pagué 20 soles-`, `S/. 20.00` y `20,50 soles`, con o sin tildes. Si aparecen varias cantidades o un importe ambiguo, pide un solo monto y conserva el paso actual.

Actualización del menú: el cliente registrado puede escribir `prestamo`, `prestamos`, `préstamo` o `préstamos` para iniciar o reiniciar su atención, incluso si el interruptor general está apagado. Los saludos como HOLA se ignoran. MENÚ, INICIO y AYUDA solo funcionan dentro de una conversación ya iniciada; no la activan, incluso con bot on. El menú actual es **1. Ver préstamos, 2. Enviar comprobante de Yape o Plin, 3. Solicitar préstamo, 4. Refinanciar préstamo, 5. Cancelar**. `CANCELAR` cierra la atención y elimina la captura temporal; para iniciar otra operación escribe `PRÉSTAMOS`. El número 5 solo cancela desde el menú; en otros pasos sigue siendo un número de préstamo o monto.

Una imagen enviada sin iniciar el menú se descarga y se identifica con la lectura de OpenAI existente. Solo si se reconoce como pago de Yape o Plin se conserva temporalmente y se pregunta qué préstamo desea cancelar o abonar; luego se solicita el monto y se usa la revisión de comprobantes existente. Esta identificación necesita `openai_api_key`, aunque `yape_auto_ia_enabled` esté apagado; el abono se registra después de elegir el préstamo y declarar el monto, solo si supera todas las validaciones. Si la lectura falla o no reconoce Yape/Plin, la imagen se ignora sin responder ni iniciar ese flujo; se conserva el paso actual. Las imágenes solicitadas como QR mantienen su flujo propio.

`bot on` sigue reservado al administrador y activa el interruptor general; su confirmación incluye el menú. `bot off` no impide que un cliente inicie explícitamente la atención ni interrumpe una conversación ya iniciada. Publica juntos `prestamos-whatsapp-bot.php` y `prestamos-whatsapp-webhook.php`. Conserva la configuración privada y el cron; esta actualización no requiere una migración adicional si las tablas del bot ya existen. Prueba local de transiciones: `php tests/whatsapp-bot.php`.

El bot responde a mensajes iniciados por clientes cuyo número y DNI aparecen de forma única en el registro de préstamos. Las opciones 2, 3 y 4 permiten enviar un comprobante, solicitar un préstamo o pedir un refinanciamiento dentro del chat. El bot siempre analiza el comprobante con OpenAI, independientemente de `yape_auto_ia_enabled`. Usa el mismo destinatario `yape_recipient_prefix` que el portal; debe estar configurado explícitamente. Verifica el prefijo del nombre, Yape/Plin, monto, fecha y hora (hasta diez minutos antes del envío), identificador de operación, duplicados, pertenencia del préstamo y saldo disponible. Una lectura con datos que no coinciden se rechaza sin abonar. Si coincide con el pago declarado y supera las validaciones, se registra el abono y se envía el aviso habitual con el saldo actualizado. Si la revisión automática no puede completarse, el comprobante queda pendiente de revisión manual. La solicitud se guarda pendiente y avisa a los administradores. El bot nunca aprueba préstamos por sí solo. Si falta el QR de Yape o Plin, lo pide como imagen y lo guarda antes de crear la solicitud. El consentimiento de avisos automáticos sigue aplicándose a los recordatorios y mensajes iniciados por el sistema.

El bot acepta montos como `20`, `20 soles`, `S/ 20` o `pagué 20 soles` cuando pide el importe de un pago; para una solicitud también entiende `solicito 100 soles`. Si un mensaje contiene varios montos o no se entiende, pide aclaración sin registrar nada. En cualquier paso el cliente puede escribir `AYUDA` para ver qué debe enviar, `SALDO` para consultar sus préstamos pendientes o `CANCELAR` para volver al menú. También entiende `semanal`/`mensual`, `Yape`/`Plin` y respuestas como `préstamo 1`. La ayuda de saldo incluye un enlace al portal para consultar fechas y cuotas. Esta mejora solo requiere publicar `prestamos-whatsapp-bot.php`; conserva el webhook, el cron y la base actuales.

Después de recibir una solicitud o comprobante, el bot cierra esa conversación y deja de responder a mensajes como «gracias». El cliente puede escribir PRÉSTAMOS para iniciar otra operación. Si un cliente registrado envía primero una imagen reconocida como comprobante de Yape o Plin, el bot la conserva temporalmente, le pide elegir el préstamo y luego el monto. Al terminar, procesa el comprobante mediante la revisión existente y elimina la copia temporal.

El número indicado en `whatsapp_bot_admin_phone` puede escribir `bot on` o `bot off` desde el WhatsApp conectado a WasenderAPI para activar o desactivar el menú. El webhook procesa estos comandos mediante los eventos salientes `messages.upsert` y `message.sent`. Mantén suscritos `messages.received`, `messages.upsert` y `message.sent`. Cuando está apagado, el cliente puede escribir PRÉSTAMOS o enviar un comprobante reconocido como Yape o Plin para iniciar la atención. Los avisos automáticos del cron siguen funcionando.

1. Ejecuta `migracion-whatsapp-bot.sql` en la base existente. Si ya ejecutaste una versión anterior de esta migración, vuelve a importar este archivo actualizado; usa `CREATE TABLE IF NOT EXISTS` e `INSERT IGNORE`, por lo que conserva los datos. No reimportes `base.sql` para esta actualización.
2. Publica `prestamos-whatsapp-webhook.php` y `prestamos-whatsapp-bot.php` junto a `cliente.php` y actualiza el archivo privado `prestamos-whatsapp-cron.php`. El despliegue de `.cpanel.yml` publica los dos archivos del bot; el cron privado se actualiza por separado.
3. En `/home/USUARIO/prestamos-config.php`, configura `wasender_webhook_secret` con un secreto de al menos 16 caracteres y `whatsapp_bot_admin_phone` con `+51929961290`. Conserva el archivo fuera de `public_html`.
4. En la configuración de la sesión de WasenderAPI, establece la URL HTTPS `https://prestamos.dadtvplay.com/prestamos-whatsapp-webhook.php`, el mismo secreto y activa los eventos `messages.received`, `messages.upsert` y `message.sent`.
5. Conserva la tarea cron de WhatsApp actual. El webhook coloca cada respuesta en `whatsapp_outbox` y el cron la envía con los mismos límites y reintentos de los avisos existentes. La clave única del mensaje recibido evita respuestas duplicadas cuando el proveedor reintenta una entrega.

El webhook necesita que `registro`, `whatsapp_outbox`, `whatsapp_bot_sessions`, `whatsapp_bot_media`, `whatsapp_bot_control`, `cliente_qr`, `solicitudes_prestamo` y `comprobantes_yape` existan. El usuario MySQL necesita `SELECT` en `registro`, `SELECT`, `INSERT`, `UPDATE` y `DELETE` en las tablas del bot, `SELECT` e `INSERT` en `solicitudes_prestamo` y `comprobantes_yape`, y `SELECT`, `INSERT` y `UPDATE` en `cliente_qr`. PHP necesita cURL, OpenSSL y fileinfo. Prueba desde el número de un cliente registrado enviando PRÉSTAMOS y después una captura de prueba. El comprobante queda visible en el panel después de la revisión automática.

Esta aplicación puede usar **la misma sesión conectada** de WasenderAPI que otra página. No crea, reinicia ni desconecta sesiones. Mantiene su propia cola en la tabla `whatsapp_outbox` y envía como máximo un mensaje por ejecución del script. Ambas páginas comparten el límite de envíos de esa sesión; una respuesta HTTP 429 se vuelve a intentar más tarde.

1. Importa de nuevo `base.sql` con phpMyAdmin para crear **solo la tabla nueva `whatsapp_outbox`**. `CREATE TABLE IF NOT EXISTS` y `INSERT IGNORE` conservan los datos existentes de `registro`. Comprueba que el usuario MySQL tiene permiso `INSERT` además de `SELECT` y `UPDATE`.
2. Edita el archivo privado `/home/USUARIO/prestamos-config.php`: agrega `wasender_api_key` con la **clave API de la sesión existente** de WasenderAPI y cambia `whatsapp_auto_enabled` a `true`. No uses el token de otra plataforma ni coloques la clave en React o en `public_html`.
3. Sube `prestamos-whatsapp-cron.php` a `/home/USUARIO/`, junto a `prestamos-config.php`, **fuera de `public_html`**.
4. En cPanel → **Cron Jobs**, crea una sola tarea cada minuto (`* * * * *`) con este comando, ajustando el usuario y la ruta de PHP 8.2 o posterior de tu hosting:

   ```text
   for i in 1 2 3 4 5 6; do /usr/local/bin/php -q /home/USUARIO/prestamos-whatsapp-cron.php; if [ "$i" -lt 6 ]; then sleep 10; fi; done
   ```

   Si ya existe la tarea anterior, **reemplaza su comando**; no crees otra tarea paralela. Así se revisa la cola aproximadamente cada diez segundos y, si el plan de WasenderAPI lo permite, se pueden enviar varios avisos durante el minuto. El script conserva su bloqueo de MySQL para evitar que dos ejecuciones procesen el mismo aviso. La espera real también depende de WasenderAPI y WhatsApp. En una cuenta de prueba WasenderAPI permite solo un envío por minuto; ese límite no se puede acortar con el cron. Si el proveedor responde HTTP 429, el aviso se reprograma con al menos 60 segundos de espera.

5. En la ficha de cada cliente que aceptó avisos, registra su celular peruano y marca **«El cliente autorizó recibir avisos…»**. Los clientes existentes empiezan sin esta marca. El sistema no manda mensajes automáticos a clientes sin teléfono válido o sin autorización.

Al crear un préstamo, se prepara un aviso y el cron lo envía en su siguiente ejecución. Al guardar un abono nuevo desde **Pagos** o al confirmar un comprobante de Yape, se prepara un mensaje con el monto y la fecha recibidos, cada cuota que falta por pagar con su saldo y el saldo total del préstamo. Para activar estos avisos, actualiza `index.php`, `clientes-admin.php` y el archivo privado `/home/USUARIO/prestamos-whatsapp-cron.php`. La tarea programada y la tabla `whatsapp_outbox` existentes siguen sirviendo. Si editas o eliminas un abono antes de que salga el comprobante, el aviso pendiente se cancela. El día de vencimiento, el cron prepara un recordatorio de cada cuota aún pendiente a partir de las **9:00 a. m., hora de Lima**. No se repiten avisos para la misma cuota. Restaurar un respaldo no vuelve a generar mensajes de creación ni de abonos.

Cuando el saldo total de un cliente con préstamos pasa a S/ 0.00, aparece en **Clientes con saldo 0**, con las cancelaciones más recientes arriba. Si tiene autorización y celular válido, se coloca una invitación de renovación en la cola una sola vez por ese pago final. El cron comprueba otra vez que el saldo siga en cero antes de enviarla. Esta función también se activa cuando se confirma un comprobante de Yape. No requiere cambios en la base de datos.

Si el cron antiguo dejó avisos de pago con estado `failed` y error `Tipo de aviso inválido`, reemplaza primero el archivo del cron. Después puedes reactivar solo el aviso más reciente desde phpMyAdmin, dentro de la base de préstamos: `UPDATE whatsapp_outbox SET status='pending', next_attempt_at=NOW(), last_error=NULL, claimed_at=NULL WHERE kind='payment' AND status='failed' AND last_error='Tipo de aviso inválido' ORDER BY id DESC LIMIT 1;`. El aviso falló antes de llegar a WasenderAPI y el cron actualizado lo procesará en su siguiente ejecución. Revisa los abonos anteriores antes de reactivar avisos más antiguos.

Puedes comprobar los resultados en `whatsapp_outbox` mediante phpMyAdmin: `accepted` significa que WasenderAPI aceptó la solicitud, no que WhatsApp confirmó la entrega. `failed`, `skipped` y `unknown` requieren revisión. El cron no reenvía automáticamente los casos `unknown` porque podrían haber salido aunque se perdiera la respuesta.

Para diagnosticar una demora, compara `created_at` con `accepted_at` en los avisos recientes: `SELECT id, kind, status, created_at, accepted_at, attempts, last_error FROM whatsapp_outbox ORDER BY id DESC LIMIT 20;`. Si esos tiempos están separados por casi un minuto, revisa el cron y los avisos anteriores en la cola. Si `accepted_at` es inmediato pero el mensaje llega tarde al teléfono, la espera ocurre después de que WasenderAPI acepta el envío.

### Marcar en bloque a clientes que ya autorizaron los avisos

Si todos los clientes existentes ya aceptaron recibir mensajes, sube `prestamos-autorizar-clientes.php` a `/home/USUARIO/`, junto a la configuración privada. Desde **Terminal** de cPanel, revisa primero cuántas fichas cambiaría:

```sh
/usr/local/bin/php -q /home/USUARIO/prestamos-autorizar-clientes.php
```

Para aplicar el cambio una sola vez:

```sh
/usr/local/bin/php -q /home/USUARIO/prestamos-autorizar-clientes.php --apply
```

El script crea antes un respaldo privado `prestamos-antes-autorizacion-*.json`, actualiza el registro y aumenta su revisión para que las pestañas abiertas pidan recargar antes de guardar. No envía de nuevo avisos de creación de préstamos antiguos. Recarga la página después. Si algunos clientes no dieron permiso, márcalos individualmente desde **Clientes → Editar** en vez de ejecutar el cambio en bloque.
