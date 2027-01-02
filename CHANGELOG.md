# Changelog

Formato basado en [Keep a Changelog](https://keepachangelog.com/es-ES/1.1.0/) y versionado semántico.

## [0.2.0-beta.1] - En preparación

- La actualización comprueba la conexión del panel a MariaDB antes de entrar en mantenimiento; intenta iniciar el servicio si está detenido y muestra un diagnóstico si el acceso local sigue bloqueado.
- El broker admite la vista previa y la aplicación selectiva de archivos Git para cada sitio de una instancia Host, con el commit y la ruta validados antes de invocar el helper.
- El broker permite exportar únicamente bases registradas de cada instancia Host y entregar sus archivos temporales para descarga.
- Las nuevas releases de Host preparan Adminer; la reconciliación retira el proceso antiguo de DbGate de cada instancia actualizada.
- Las instancias Host pueden solicitar la instalación opcional de Codex una sola vez por nodo VPS; el broker limita la acción y permite consultar su estado sin mezclar las sesiones de los hostings.
- El broker admite el backup previo, el despliegue Git y la desconexión solo para sitios y subdominios registrados por la instancia; verifica las bases incluidas y amplía los límites HTTP y PHP para estas operaciones.

Esta es una versión de pruebas, no una promesa de cuotas totales garantizadas. Agrupa los cambios de esta entrega; publicar los tres repositorios y probar en Linux real antes de etiquetarla.

### Corregido

- El helper del broker reconoce las acciones de Codex con sus propios argumentos, evitando que el inicio de sesión se rechace como si fuese una operación de base de datos.
- El broker ejecuta el inicio de sesión y las tareas Codex de Host como usuario de la cuenta, sin pedir `sudo` al PHP-FPM aislado por `NoNewPrivileges`; valida el sitio y los identificadores antes de lanzar cada tarea.
- El broker de Host permite cambiar permisos solo en archivos de los sitios registrados por la instancia; valida el usuario, la ruta y el modo octal.
- La compresión solicitada desde una instancia Host inicia un worker transitorio con el entorno y usuario de esa instancia, sin depender del temporizador compartido.
- El broker permite que una instancia Host active únicamente su propio servicio de tareas ZIP; el cliente puede iniciar y seguir la compresión desde iKode sin acceso a comandos del VPS.
- La actualización saca el panel VPS de mantenimiento antes de reconciliar instancias Host; sus comandos de sincronización pueden llamar al broker firmado sin recibir HTTP 503 y dejar cuentas pendientes.
- Cada instancia Host conserva tres rutas de acceso: dominio propio verificado, dirección técnica estable con SSL e IP:puerto de recuperación. La dirección técnica ya no se reemplaza al configurar un dominio propio; las listas muestran la ruta disponible en ese momento.
- Nginx rechaza los nombres no registrados en los puertos web públicos para que un DNS comodín no muestre el sitio de otro cliente. Las instancias antiguas con un dominio propio como dirección principal se migran a la dirección técnica conservando ese dominio como alias.
- Al preparar una revisión de Host que cambia su agente de terminal, el VPS reconstruye y reinicia el agente compartido para que las instancias reciban las correcciones de conexión sin esperar otra actualización completa del VPS.
- Al actualizar o reparar una instancia Host, se regeneran los accesos SSH de sus sitios para que la terminal cargue el `HOME` escribible del hosting; `npm ci` y `npm run build` ya no necesitan un `export HOME` manual tras reconectar.
- Instalación y actualización completan automáticamente la configuración pendiente de `dpkg` antes de llamar a `apt`, con el panel aún disponible. Si un paquete sigue fallando, se detienen con un diagnóstico claro.
- Al eliminar una base PostgreSQL, el broker ya no reconcilia la cuota antes de que Host quite la fila del catálogo; el reconciliador periódico aplica el nuevo total. La medición también trata una base eliminada durante esa transición como cero bytes.
- La instalación de motores de bases se ejecuta en un trabajo de systemd con estado visible en Ajustes; el navegador deja de esperar a `apt`, evitando el `502` y reintentos simultáneos que interrumpían `dpkg`.
- La instalación y actualización de DbGate reparan los permisos del paquete npm global para que cada instancia Host pueda ejecutarlo con su propio usuario Linux, evitando `status=203/EXEC` y el `502` del administrador visual.

### Añadido

- Al contratar o crear un hosting, el dominio opcional corresponde al primer sitio web. Sin dominio se entrega un Host vacío; con dominio se crea el sitio PHP después de activar la instancia. Un fallo del sitio queda visible y reintentable sin desactivar el hosting.
- Administración global de MariaDB, PostgreSQL, MongoDB y DbGate para las instancias Host. Los motores se instalan una sola vez en el nodo y cada cuenta conserva catálogos, usuarios, procesos de DbGate y reglas de acceso aislados.
- DbGate se instala por defecto tanto en nodos nuevos como durante la actualización de nodos existentes; PostgreSQL y MongoDB permanecen opcionales.
- La detección de DbGate usa rutas de sistema estables y el administrador puede habilitarlo o deshabilitarlo globalmente para todas las instancias. Las instancias ya no intentan instalar su propia copia.
- Archivo integral y recuperación de bases multi-motor, incluidas identidades PostgreSQL y usuarios/roles MongoDB, con comprobación de integridad antes de depurar o restaurar.
- Inventario de cuota y métricas de bases desglosado por motor, sin atribuir a una instancia recursos registrados por otra.
- Correo administrado publica un hostname canónico compartido para todas las instancias, instala PHP IMAP y Roundcube durante la instalación o reparación, y permite emitir desde Host el certificado común de webmail, SMTP e IMAP mediante el broker firmado.

- Instalación y actualización del stack de correo compartido para Host administrado: Postfix, Dovecot, OpenDKIM, mapas globales y política de límites/salida quedan configurados antes de crear la primera instancia.
- Cuota combinada de archivos, bases MariaDB, correo y copias: `prjquota` mantiene la garantía física y el modo compatible `usrquota` reserva automáticamente el uso externo dentro del total del plan.
- Resincronización global de Postfix, Dovecot, DKIM, rutas de salida y permisos Maildir al recuperar o depurar una instancia, conservando el correo de las demás cuentas.
- Métricas anónimas configurables por categoría hacia el futuro receptor de `xpanel.sh/get`: versión, modo, salud, Linux, CPU/RAM, disco, GPU y carga agregada. Se activan inicialmente, pueden deshabilitarse sin afectar funciones y nunca incluyen IP, dominios, correos ni datos de clientes.
- Centro de notificaciones persistente para clientes, con avisos de contrataciones, pagos, cambios de plan, cancelaciones, suspensiones y restauraciones; cada aviso queda aislado por cliente y puede marcarse individualmente o en conjunto. El administrador puede replicarlos por correo y un fallo SMTP queda registrado sin bloquear la operación principal.
- Al vencer la retención, el hosting pasa a «Pendiente de depuración» y genera un aviso, pero permanece intacto y suspendido hasta una revisión administrativa explícita.
- Pago manual verificable: el administrador define método e instrucciones, el cliente registra una referencia y la boleta aparece en la cola «Por revisar» hasta su confirmación.
- Preparación administrativa de una copia integral antes de depurar una cuenta: se ejecuta en segundo plano, exige la instancia suspendida, comprueba espacio libre e incluye hogar, correo, estado privado y volcados MariaDB en un archivo root-only identificado por SHA-256. Puede verificarse nuevamente, incluyendo sumas internas y tipos de archivo; esta etapa no elimina datos.
- Depuración técnica en dos fases y con confirmación escrita: vuelve a verificar el archivo, retira los recursos en segundo plano y conserva tanto la copia como el registro comercial. Los trabajos interrumpidos quedan reintentables y el helper mantiene un marcador root-only de finalización.
- Recuperación de emergencia desde la copia integral: reconstruye hogar, correo, estado de Host, bases y credenciales MariaDB, reaplica límites y sincroniza los sitios. Finaliza suspendida para que el administrador revise antes de reactivar el servicio.
- Identidad de dos niveles: Cloud define su nombre visual y el nombre inicial de nuevas instancias Host; cada Host puede reemplazar después su propia marca sin perderla durante actualizaciones o reaplicaciones.
- Cambio real de plan desde el portal del cliente y desde la ficha administrativa. Conserva la misma instancia, valida sitios, bases, buzones y disco antes de una bajada, registra una nueva boleta y reaplica los límites del servidor con reversión si falla.
- Ciclo de cancelación configurable: conserva el servicio hasta finalizar el periodo contratado, lo suspende mediante el scheduler y retiene sus datos durante el plazo definido. Cliente y administrador pueden revertir la cancelación mientras siga retenido.
- Días de gracia para pagos vencidos. El scheduler suspende la cuenta después del plazo y la confirmación administrativa del pago restaura la misma instancia; la eliminación definitiva permanece manual y nunca se ejecuta a ciegas.
- Ficha unificada por hosting con límites y consumo en vivo, dominios registrados, historial de pagos y actividad técnica reciente.
- Inventario global de dominios y sitios que reúne recursos de todas las instancias Host, sitios nativos y dominios DNS sin duplicarlos.
- El instalador prepara cuotas de usuario en ext4, muestra y guarda las credenciales iniciales antes de ofrecer un reinicio opcional y comprueba la activación al arrancar mediante un servicio de una sola vez. El estado y las credenciales root-only se consultan con `xpanel-install-status.sh` tras reconectar.
- Inventario de espacio por cuenta (`xpanel-account-storage.sh`): distingue hogar, datos de instancia, bases MariaDB, correo y copias sin sumarlos dos veces. Es medición, no una cuota dura única.
- El broker permite medir recursos únicamente de sitios y bases registrados en la SQLite privada de su propia instancia. Cada cuenta tiene su propia configuración Nginx de velocidad; al superar el umbral mensual, Host solicita 128 KiB/s por petición para sus sitios.

### Cambiado

- Ajustes separa los motores MariaDB, PostgreSQL y MongoDB del administrador visual DbGate, evitando presentarlo como un servidor de base de datos.
- Crear un cliente desde administración genera en la misma transacción su usuario real del portal con nombre, correo y contraseña; ya no se crea un acceso ficticio pendiente del primer hosting. Los administradores de cada hosting continúan siendo independientes.
- La preparación de cuotas en un VPS vacío ya no depende de remontar `/` en solo lectura. Aplica `usrquota` en vivo cuando el kernel lo permite, pausa escritores y crea el archivo vfsv1 únicamente después de verificar que no existen cuentas; si requiere reinicio, el servicio de primer arranque completa el mismo flujo de forma idempotente.
- Las dependencias JavaScript de VPS usan ahora un lockfile versionado y `npm ci`; el instalador deja de crear archivos no rastreados que luego bloqueaban `xpanel update`.
- Los clientes comerciales ya no requieren dominio propio. Sitios se integra en Dominios, Instancias pasa a llamarse Hostings y Contrataciones se presenta como el historial financiero de Pagos.
- Se renovaron las tablas de clientes, hostings, dominios y pagos con jerarquía visual, estados y acciones coherentes con el resto del panel.
- Planes y Servidores adoptan los componentes visuales actuales; el buscador de Clientes permanece compacto a la derecha. La navegación superior queda limitada al módulo activo y Operaciones pasa a Ajustes sin romper la dirección anterior.
- La actualización puede aplicar nuevas versiones del panel aunque falten cuotas; omite la reconciliación de Host y mantiene bloqueado su aprovisionamiento hasta verificarlas.

### Corregido

- La reparación global de DbGate instala la versión estable actual en `/usr/local` y valida el estado devuelto por Host antes de anunciarla como disponible para las instancias.
- Los helpers invocados por `sudo` recuperan propietario y permiso ejecutable al comienzo de la actualización, evitando que una instancia obtenga `command not found` si Git restauró temporalmente el modo `0644`.
- Una actualización de Host que no alcanza a iniciar su unidad systemd deja de bloquear la cuenta: el fallo inmediato se devuelve al panel y una cola abandonada expira a los cinco minutos, mientras los trabajos realmente activos conservan el límite de dos horas.
- La actualización elimina phpMyAdmin solo cuando encuentra los marcadores de una instalación heredada administrada por XPanel, sin tocar las bases ni las credenciales de los clientes.

- El broker acepta durante una actualización gradual el descriptor MariaDB heredado sin motor, pero exige el formato explícito para PostgreSQL y MongoDB. La depuración retira reglas remotas obsoletas y la recuperación vuelve a publicar la lista autorizada y DbGate.
- El aprovisionamiento comprueba que el agente WebSocket de terminal esté activo y escuchando en loopback antes de declarar lista una instancia; si quedó detenido, lo reinicia y espera su disponibilidad en lugar de dejar iKode fallando hasta una reparación posterior.
- Las instancias Host aceptan cargas grandes en sus capas Nginx y PHP-FPM, evitando el 413 del gestor de archivos administrado.
- El broker permite consultar únicamente el log de acceso de sitios pertenecientes a la instancia, reparando Analytics sin ampliar el acceso al servidor.
- La configuración PHP-FPM de una instancia omite variables opcionales vacías y usa la IP detectada para la CA fallback del broker. Esto evita `empty value` en `panel.conf`; una reparación fallida vuelve ahora a la ficha con diagnóstico en vez de responder 500.
- Reaplicar una instancia repara también los permisos de recorrido de la release compartida de Host. La ficha del cliente permite desplegar el error técnico completo cuando el aprovisionamiento queda parcial.
- Los planes base pueden activarse después de definir precio y límites válidos; se retiró el bloqueo transitorio anterior a la cuota combinada. Un borrador sin precio muestra ahora «Configurar precio» y los planes nuevos nacen inactivos.
- Las releases compartidas de Host conservan permisos de recorrido para los usuarios aislados, el broker acepta el nombre visual enviado por el contrato actual y las instancias confían de forma limitada en el certificado fallback solo al comunicarse con la IP que lo emitió.
- Instalar o actualizar VPS descarta las variables Laravel, SQLite y caché heredadas si el operador había cargado el `runtime.sh` de una instancia, evitando migrar accidentalmente la base privada de Host.
- La configuración compartida de Dovecot escribe el bloque `plugin` en sintaxis multilínea compatible con Dovecot 2.3; la instalación ya no se detiene con `Garbage after '{'` después de activar las cuotas.
- Los reintentos reconocen `usrquota` ya escrito en `fstab`, crean `/aquota.user` si falta y muestran el fallo real de cuota de usuario, en vez de caer al diagnóstico engañoso de `prjquota`.
- Una ejecución desde un checkout bajo `/root` se traslada a `/opt/xpanel-vps` antes de invocar Artisan como `www-data`; `install.sh` se distribuye además con modo ejecutable.
- El instalador ya no reescribe el marcador Git rastreado para guardar el idioma ni confunde la versión del producto con `VERSION` de `/etc/os-release`.
- Las copias nuevas de Host administrado usan una ruta bajo la instancia para que el inventario pueda atribuirlas a la cuenta. Se corrige además la validación de UUID completo al reconciliar bases de una cuota por proyecto.

## [0.1.0-alpha.3] - Hito de desarrollo retrospectivo

Las secciones `alpha.2` y `alpha.3` ordenan trabajo previo por etapa; no afirman que existan etiquetas o publicaciones correspondientes en Git.

- Corregido el falso fallo al preparar una release: la limpieza temporal devolvía código 1 después de imprimir el hash. El preparador ahora emite etapas verificables y el estado de cada cuenta se consulta en vivo tanto desde VPS como desde Host, sin llenar el registro de auditoría con cada sondeo.

- La preparación de una nueva release de Host registra por separado descarga, Composer y compilación en `/var/log/xpanel-vps/host-release-prepare.log`; si falla, el panel muestra el error completo en vez de recortar la salida de progreso de Composer. Composer usa la versión PHP configurada para Host y limita descargas concurrentes.

- La actualización de Host se separa de la de VPS: una nueva release oficial se prepara bajo demanda y se aplica únicamente a la cuenta seleccionada, también a petición firmada desde ese Host. Actualizar VPS conserva la release de Host ya preparada y no cambia las versiones fijadas de las cuentas.

- Managed Host broker checks now inspect only allowlisted, read-only SQLite records through a privileged helper; the VPS web process no longer needs direct access to each customer's private database. This fixes site operations failing with an unavailable instance database while preserving account isolation.
- Instance apply now repairs the ownership of Laravel's `storage`, `storage/app`, and `storage/framework` parent directories. Earlier root-owned parents blocked PHP from staging vhosts or the OpenLiteSpeed registry with `mkdir(): Permission denied`; only those directory entries are changed, never site contents.
- Updating an instance reapplies its configuration even when it is already on the current Host release, so VPS-side helper repairs reach existing accounts.
- The Host broker now authorizes site access-identity removal only when the Unix user and document root match that instance's registered site, allowing managed Host deletion to complete without exposing other accounts.
- Managed Host instance provisioning now creates or repairs only its account home and `public_html` ownership before running the tenant panel. Reapplying an existing instance repairs root-owned account directories left by an earlier site creation without recursively changing customer files.
- The signed Host broker now permits site-scoped ownership repair and targeted subtree synchronization after iKode file operations; it verifies the site's SQLite identity and canonical path before invoking the privileged helper. This does not enable the managed terminal.
- Added brokered web-engine discovery, an isolated Apache service and loopback port per Host account, and a compact software administration view. OpenLiteSpeed stays unavailable to managed instances until its backend can be isolated.
- Custom panel certificates validate and include only the customer's selected domain; an invalid legacy panel domain no longer blocks activation. Changing the address resets its previous SSL state.

- Panel-domain requests now return success only after Nginx and SSL finish; managed Host FPM restarts are deferred until the initiating response is safe, preventing false confirmations, 404 responses and stale IP URLs.
- Added per-instance Host updates from the VPS administrator, backed by immutable commit-addressed releases and automatic rollback when applying an update fails.
- Added signed custom panel-domain requests from managed Host instances, kept the same option in the VPS client portal and propagated the public server IPv4 into each Host environment.
- Administrator SSO now uses the permanent IP-and-port recovery address, while customers use their verified custom panel domain.
- Reapplied managed instance configuration after successful SSL issuance so Laravel immediately adopts the verified custom panel URL.
- Fixed fresh MariaDB installations by preserving a normal tenant index before removing the former one-instance unique constraint.
- Installer repositories now ignore executable-bit changes applied to privileged helpers, keeping future `xpanel update` operations clean.
- Fixed strict-mode early exits when package, firewall or CLI steps are intentionally skipped during recovery and updates.
- Corrected Composer, environment and built-asset permissions so the unprivileged web process can load VPS and every shared Host release without making application code writable.
- Added secure administrator password rotation through `xpanel:admin-bootstrap --reset-password --password-stdin`.
- Replaced the obsolete local daemon dependency on port 7070 with native Linux runtime metrics and broker operation history.
- Prevented Host provisioning from reloading the control-plane PHP-FPM service, avoiding a successful creation ending in a 502 response.
- Separated commercial clients from hosting administrators: every Host account now defines its own administrator, while the first one also enables the client's central access.
- Allowed changing the Cloud base domain with existing hostings and automatically migrated generated instance domains, Nginx configuration and pending SSL state.
- Reworked the administrator client detail with compact native cards, clearer hosting actions and a responsive three-column provisioning form.
- Host access SSO now authenticates with the administrator assigned to the selected hosting instead of always using the client's first account.

- Simplified fresh installations to a single non-interactive command with automatic IP detection, generated administrator credentials and permanent `IP:8443` recovery access.
- Added control-plane domain activation from Administration, including DNS validation, Nginx configuration and automatic Let's Encrypt issuance.

## [0.1.0-alpha.2] - Hito de desarrollo retrospectivo

### Changed

- El modelo comercial separa cliente, contratación y cuenta de hosting: un cliente puede mantener varias suscripciones activas y cada una recibe su propia instancia Host, plan, versión y límites.
- Cloud utiliza una dirección técnica estable `h-<id>.<dominio-cloud>` por instancia; IP y puerto quedan únicamente como recuperación.
- El broker permite a cada instancia inspeccionar únicamente los certificados de dominios registrados en su propia SQLite, habilitando la recuperación segura del estado SSL sin acceso directo de Laravel a `/etc/letsencrypt`.
- Cada instancia Host recibe una cuenta Unix y hogar `/home/<instancia>`; sus sitios se autorizan exclusivamente bajo `public_html`, mientras los releases compartidos permanecen en `/opt/xpanel-host`.
- Las referencias al antiguo producto de MicroVMs `xpanel-core` ahora usan su identidad definitiva `xpanel-vm`; `xpanel-core` queda reservado para el futuro plano central del ecosistema.

### Added

- Acceso SSO HMAC de un solo uso desde Cloud hacia la instancia Host seleccionada, sin compartir cookies ni bases de datos entre aplicaciones.
- Dominio personalizado opcional por cuenta de hosting, con validación DNS, alias Nginx, certificado SAN y reintentos automáticos independientes del SSL técnico.
- El broker autoriza perfiles PHP por los registros reales de cada SQLite y confina sus masters PHP-FPM a la slice de la instancia; las extensiones disponibles siguen bajo control del administrador de VPS.
- Los planes incorporan límite de inodos y el entorno de cada Host recibe CPU, RAM, almacenamiento, inodos, transferencia y máximo de sitios para presentar capacidad y consumo con el alcance correcto.
- Límites por plan de RAM, swap, CPU y procesos mediante slices systemd/cgroups v2, con PHP-FPM independiente por instancia y sincronización al editar el plan.
- Contrato de runtime para que los pools PHP y servicios Node.js creados por XPanel Host pertenezcan a la slice de su instancia VPS.

- Soporte en las instancias Host para aplicaciones Node.js nativas, WebSockets y tenancy SaaS por rutas, wildcard o dominios personalizados.
- Reserva por broker de puertos y dominios wildcard, más certificados HTTP-01/DNS-01 sin registrar secretos Cloudflare.
- Aprovisionamiento de una instancia aislada de XPanel Host por cliente.
- Registro central de instancias, configuración PHP-FPM/Nginx, almacenamiento y SQLite separados.
- Instalación versionada del repositorio `xpanel-host` y suspensión desde la administración VPS.
- Portal público, dashboard, planes e información de cliente adaptados desde `Plantilla/cliente` sin CSS paralelo.
- Broker HMAC anti-replay para operaciones privilegiadas de sitios y bases de instancias Host.
- Auditoría administrativa de solicitudes autorizadas, completadas, preparadas o rechazadas.
- Activación inmediata del servicio al contratar, boletas con plazo configurable y confirmación manual de pago independiente.
- Acceso temporal cifrado por IP y puerto para instancias cuyo dominio aún no resuelve.
- Validación DNS, emisión Let’s Encrypt y reintentos SSL programados y manuales para paneles Host.
- Guía completa de instalación, DNS, firewall, acceso temporal y diagnóstico en `GUIA.md`.

### Añadido

- portal público editable y administración de contenido;
- mejoras de ikode adaptadas al aislamiento multi-tenant;
- documentación para publicación en GitHub.

## [0.1.0-alpha.1] - 2026-08-16

### Añadido

- instalador Ubuntu/Debian e integración con `xpanel-cli`;
- Nginx, Apache opcional y PHP-FPM por sitio;
- usuarios Unix y document roots aislados;
- gestión nativa de paquetes, MariaDB, suspensión y SSL;
- Docker como módulo opcional.

### Cambiado

- Docker dejó de ser el runtime principal;
- archivos y bases de datos dejaron de depender del daemon legado.

[Unreleased]: https://github.com/xpanel-sh/xpanel-vps/compare/v0.1.0-alpha.1...HEAD
[0.1.0-alpha.1]: https://github.com/xpanel-sh/xpanel-vps/releases/tag/v0.1.0-alpha.1
