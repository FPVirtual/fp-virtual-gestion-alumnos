# Changelog

## [Unreleased]

### Changed

- **CSV de bajas para Google: solo alumnado ya suspendido** (plugin 0.2.4). Incluye únicamente a quien no figura en SIGAD y ya estaba suspendido en Moodle al empezar la ejecución. Quien se suspende en una ejecución aparece en el CSV de la siguiente, una vez ya suspendido en Moodle.

### Added

- **Pestaña Google: CSV de altas y bajas para Google Workspace** (plugin 0.2.3). Dos colas de cuentas pendientes de cargar en la consola de Google, en formato de carga masiva de usuarios, actualizadas en cada ejecución en modo apply:
  - **Altas y reactivaciones** (`Active`): las cuentas creadas, con su contraseña inicial, se acumulan entre ejecuciones; también el alumnado reactivado cuya baja ya se había procesado en Google.
  - **Bajas** (`Suspended`): alumnado que no figura en SIGAD y está suspendido en Moodle, con cuenta del dominio corporativo, menos el ya procesado (desde 0.2.4, solo el ya suspendido al empezar la ejecución).
  - Botón **Marcar como procesado**: vacía la cola; las bajas procesadas se registran para no repetirlas. Solo se puede marcar lo descargado: si la cola cambia tras la descarga, hay que descargarla de nuevo.
  - Colas en `{dataroot}/fpvirtual_gestion_alumnado/google/` (0600), con el mismo bloqueo que la sincronización. Pestaña solo con la capacidad `:launch`.
  - Cada ejecución deja además `bajas_google.csv` (lista completa) en su historial, y el informe indica cuántas cuentas incluye.
  - `analyzer::google_suspensions()`: usuarios del ámbito no emparejados con SIGAD (mismo criterio que las bajas R10). `moodle_state` carga también el email del usuario.

### Changed

- **Panel del plugin en una sola entrada** (plugin 0.2.2). En *Plugins locales* había cuatro entradas: los ajustes y tres páginas («Gestión alumnado: estado», «historial» y «ejecutar ahora»). Ahora hay una, **FP Virtual: gestión de alumnado**, con las pestañas **Estado**, **Historial**, **Ejecutar ahora** y **Configuración**.
  - La página de ajustes sigue existiendo (`admin/settings.php?section=local_fpvirtual_gestion_alumnado`), pero oculta en el menú: se llega desde la pestaña Configuración.
  - Las pestañas respetan las capacidades: *Ejecutar ahora* solo con `:launch`, *Configuración* solo con `moodle/site:config`.
  - Las URL de las páginas (`admin/status.php`, `admin/logs.php`, `admin/launch.php`) no cambian.

### Fixed

- **Nombres de los campos de perfil de Moodle** (plugin 0.2.1 y paquete Python). Se usaban `IdSIGAD`, `emailsigad`, `tipoDocumento` y `consentimientoCDD`, que nunca han existido en producción. Los reales, los mismos que usa el legacy de `curso2627`, son `id_sigad`, `email_sigad`, `tipo_documento` y `consentimiento_cdd`. Con los nombres erróneos el IdSIGAD y el email personal se leían vacíos: un dry-run en pre proponía actualizar el perfil de los 3790 alumnos emparejados, sin detectar ningún cambio de documento, y en `apply` las escrituras se habrían ignorado sin avisar.
  - **Plugin:** los shortnames son ahora ajustes (sección «Reglas»: `field_idsigad`, `field_emailsigad`, `field_tipodocumento`, `field_consentimiento`), con esos valores por defecto. `db/upgrade.php` los inicializa.
  - **Plugin:** al arrancar, cada ejecución comprueba que los campos configurados existen en `mdl_user_info_field`. Si falta alguno, o si `field_idsigad`/`field_emailsigad` están vacíos, aborta antes de consultar SIGAD con «Detenida por seguridad» (código de salida 2).
  - **Plugin:** el plan (`plan.json`) usa claves lógicas (`idsigad`, `emailsigad`) en lugar de shortnames.
  - **Plugin:** `get_snapshot` devuelve los campos configurados.
  - **Python:** usa los mismos shortnames en snake_case.

### Added

- **Portación de mejoras desde `curso2627`** (línea legacy), ver `docus/roadmap-portacion-curso2627.md`:
  - **SMTP con timeout** configurable (`SMTP_TIMEOUT`, por defecto 30s) para evitar que el proceso se quede colgado.
  - **Texto plano real** en los correos: se genera a partir del HTML (portado de `enviar_correos.py`) con `set_content` + `add_alternative`.
  - **Pausa entre envíos** configurable (`EMAIL_PAUSA_SEGUNDOS`, por defecto 2s).
  - **Reintentos de envío**: `EmailJob.intentos` y `EMAIL_MAX_INTENTOS` (por defecto 3); un email fallido queda `pending` hasta agotar los intentos.
  - **Prioridad de informes**: `EmailJob.tipo` (`aviso`/`informe`); los informes se procesan antes que los avisos.
  - **`process-emails --solo-informes`** y **`process-emails --dry-run`**; el comando sale con código 1 si hay fallos.
  - **Bloqueo de ejecución concurrente** (`flock`) en `process-emails`.
  - **`BIENVENIDA_TO` configurable** como destinatario de bienvenidas fuera de `www`.
  - **Reactivación de suspendidos**: nuevo `ReactivationDelta` (usuario Moodle `suspended=1` presente en SIGAD) que reactiva la cuenta y la devuelve a la cohorte `alumnado`.
  - **Parada forzosa si SIGAD devuelve 0 alumnos**: se aborta la sincronización antes de tocar Moodle (evita suspensiones masivas).
  - **Aviso de cambio de usuario mejorado**: plantilla con saludo personalizado, párrafo "su correo no cambia este curso" y enlace a soporte.
- **Emails conectados al flujo de sincronización**: `SyncApplier` recibe un `EmailRepository` (según `EMAIL_MODE`) y notifica altas (bienvenida), cambios de username y nuevas matrículas; los errores de email nunca bloquean la sync.
- **Migración de plantillas de email a Jinja2** (lote 3, cierra la portación de `curso2627`):
  - **Herencia de `base.html`**: las 5 plantillas usan bloques (`titulo`/`preheader`/`contenido`/`pie`) y `_aviso_automatico.html` como include; se elimina el layout duplicado.
  - **Preheader oculto** en todos los correos (texto de previsualización de la bandeja de entrada); no aparece en la parte text/plain.
  - **Logo incrustado** (`cid:logo`) con `add_related` en los emails; `base.html` muestra el logo o un texto de marca si no está disponible.
  - **Render con autoescape de Jinja2** vía `DictLoader` cargado con `importlib.resources` (compatible con el zipapp); se eliminan `HTMLSeguro` y `matriculas_a_html`.
  - Nueva dependencia: `jinja2>=3.1.0`. Nuevos tests en `tests/test_plantillas.py`.
- **Custom fields en alta de usuarios**: al crear un usuario en Moodle se rellenan automáticamente los campos personalizados:
  - `IdSIGAD` → `idAlumno` de SIGAD.
  - `tipoDocumento` → `idTipoDocumento` de SIGAD.
  - `emailsigad` → email personal del JSON de SIGAD.
  - `consentimientoCDD` → `0` por defecto.
- **Soporte de custom fields en `MoodleSink.create_user`** y en `MoodleRepository.crear_usuario` para drivers API REST y moosh.
- **Soporte de custom fields en `update_user`/`actualizar_usuario`** para permitir actualizar `emailsigad` y otros campos personalizados.
- **Campo `id_sigad` en `MoodleUserRecord`** para extraer el custom field `IdSIGAD` del snapshot de Moodle.
- **Campo `email_sigad` en `MoodleUserRecord`** para extraer el custom field `emailsigad` del snapshot de Moodle.
- **Nuevos tests** (21): reintentos de cola, prioridad de informes, escape HTML, dry-run, reactivaciones, guard de colisión en renombres, guarda de SIGAD vacío, notificaciones del applier, fallback de desmatriculación y apellido con nombre incluido.

### Changed

- **Límite de emails consolidado**: `Settings.email_limit` es la única fuente (usa `MAX_EMAILS_DIARIOS` en `www`, 10 en otros entornos); eliminada la lógica duplicada en los repositorios.
- **Delta 5 (cambio de username/DNI/NIE)**: ahora se detecta cruzando por `IdSIGAD` y se omite si el username nuevo ya existe en Moodle (evita colisiones).
- **Delta 3 (cambio de email)**: ahora compara el email personal de SIGAD con el custom field `emailsigad` de Moodle. El email institucional (`documento@fpvirtualaragon.es`) del campo principal de Moodle no se sincroniza ni compara.
- **`SyncApplier._apply_email_changes`**: actualiza el custom field `emailsigad` mediante `update_user(customfields={...})` en lugar de modificar el `email` principal de Moodle.
- **`MoodleSink`**: nuevo método `unenrol_user_from_course` y aliases `suspend_user`/`reactivate_user`/`enrol_user_to_cohort` en los drivers API y moosh (antes el applier los llamaba y habrían fallado en ejecución real).
- **`SyncReport.to_markdown`**: incluye la sección de reactivaciones.
- **MoodleSource**: `BaseMoodleSource`, `APICourseBasedMoodleSource` y `APISnapshotMoodleSource` extraen `IdSIGAD` y `emailsigad` de los custom fields de Moodle.
- **Documentación actualizada**:
  - `docus/sync_analyzer.md`
  - `docus/AGENTS.md`
  - `docus/flujos.md`
  - `docus/tareas-y-roadmap.md`
  - `docus/sistema_testing.md`

### Fixed

- **Fallback de desmatriculación**: cuando `suspend_enrolment` no está disponible se usa `unenrol_user_from_course` (antes llamaba a `enrol_user_to_course`, rematriculando al alumno).
- **Apellido en el alta**: se construye desde `apellido1`/`apellido2` (antes con `replace` del nombre, que corrompía apellidos como "Marín" para "María").
- **Enlace al curso de ayuda** corregido a `id=654` (antes `id=2`) y etiqueta `<b>` sin cerrar en `nuevoUsuario.html`.
- **SQL interpolado** en `_find_removed_users`: los IDs protegidos pasan a consultarse desde una tabla DuckDB en lugar de un f-string.
- Robustez en `SyncAnalyzer` al cargar DataFrames con columnas totalmente nulas en DuckDB, asegurando tipos de columna (`string` para nombre/apellidos/email).

