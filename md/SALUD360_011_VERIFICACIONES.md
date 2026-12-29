# Spec 011 de Salud 360 — verificaciones y entorno de prueba (T1)

Antecedentes de pediatría como en la web (spec y plan en el repo de Salud 360,
`specs/011-pediatria-antecedentes-como-la-web/`). Esta nota deja lo que T1 confirmó en la **copia local** y cómo se
arma la base descartable. Nada de esto se corrió contra producción.

## 1. Lo que dice la copia local (2026-12-28)

Servidor MySQL 5.7.39 (MAMP), base `hc_pediatrica`. Leído por `information_schema`, solo lectura.

### Motor

Las 55 tablas de la base son **InnoDB**, incluidas `antecedentes_personales`, `antecedentes_familiares`,
`internaciones`, `consultas` y `pacientes` (todas `utf8mb4_unicode_ci`). Las transacciones y las claves foráneas
funcionan; el bloqueo con nombre por paciente del plan (`GET_LOCK`) igual hace falta para numerar sin carreras.

### Largo real de las columnas de texto: **no son `varchar(191)`**

El plan (§1.8) suponía `varchar(191)` por las migraciones de 2020 (`$table->string(...)` con
`Schema::defaultStringLength(191)`). En la base local **todas son `text`**, `NOT NULL` y sin valor por defecto:

| Tabla | Columnas | Tipo | `CHARACTER_MAXIMUM_LENGTH` | `CHARACTER_OCTET_LENGTH` |
|---|---|---|---|---|
| `antecedentes_personales` | `enfermedad_actual`, `alergia_detalle`, `qx_detalle`, `traumatismos_detalle`, `transfusiones_detalle`, `otro_detalle` | `text` | 65535 | 65535 |
| `antecedentes_familiares` | los 14 `*_detalle` y `nota` | `text` | 65535 | 65535 |
| `internaciones` | `motivo`, `lugar`, `duracion`, `indicacion_alta` | `text` | 65535 | 65535 |

Las migraciones del repo no explican el cambio: la base se modificó fuera de ellas (lo más probable, al importar un
volcado). **Hay que confirmarlo en producción** con la consulta de la §2.

Ojo con `text`: el tope es de **65535 bytes**, no de caracteres. Con `utf8mb4` un carácter ocupa de 1 a 4 bytes, así
que el tope seguro en caracteres es **16383** (65535 / 4, redondeado para abajo). `CHARACTER_MAXIMUM_LENGTH` informa
65535 también para `text`, así que **no sirve como tope en caracteres tal cual**.

Otros datos que importan para la escritura:
- `sql_mode` del servidor (global y de sesión) incluye `STRICT_TRANS_TABLES`: un texto que no entra **da error** en
  vez de recortarse, y en una transacción la frena entera.
- Las columnas de opciones (`hta`, `alergias`, `internaciones`, ...) son `int(11) NOT NULL` sin valor por defecto;
  `numero` también. Un alta tiene que llenar todo (lo que ya hace `ColumnasLegacy::vacias`).
- Claves foráneas: `antecedentes_personales` y `antecedentes_familiares` → `consultas` y `pacientes`;
  `internaciones` → `antecedentes_personales`, `consultas` y `pacientes`. Sin triggers ni rutinas en la base.
- Las líneas de `guardarAntecedentesPersonales` de la web que escribían `internacion_motivo` y compañía están
  comentadas: esas columnas no existen en la tabla y no hacen falta.

## 2. Consulta para producción (solo lectura)

La corre el usuario en la base de producción de pediatría (phpMyAdmin o `mysql`), cambiando `hc_pediatrica` por el
nombre real de la base si es otro. No escribe nada.

```sql
SELECT @@version AS version, @@GLOBAL.sql_mode AS sql_mode;

SELECT TABLE_NAME, ENGINE, TABLE_COLLATION
FROM information_schema.TABLES
WHERE TABLE_SCHEMA = 'hc_pediatrica'
  AND TABLE_NAME IN ('antecedentes_personales', 'antecedentes_familiares', 'internaciones', 'consultas', 'pacientes');

SELECT TABLE_NAME, COLUMN_NAME, COLUMN_TYPE, CHARACTER_MAXIMUM_LENGTH, CHARACTER_OCTET_LENGTH,
       CHARACTER_SET_NAME, IS_NULLABLE, COLUMN_DEFAULT
FROM information_schema.COLUMNS
WHERE TABLE_SCHEMA = 'hc_pediatrica'
  AND TABLE_NAME IN ('antecedentes_personales', 'antecedentes_familiares', 'internaciones')
ORDER BY TABLE_NAME, ORDINAL_POSITION;
```

Qué mirar: el motor (InnoDB o MyISAM), si las columnas de texto son `text` o `varchar(191)` y el `sql_mode`. Si
producción difiere de la copia local, avisar antes de T2: cambia cómo se calculan los `topes`.

### Resultado en producción (2026-12-28, lo corrió el usuario; solo lectura)

| | Copia local | Producción |
|---|---|---|
| Servidor | MySQL 5.7.39 | **MariaDB 12.3.4** (`12.3.4-MariaDB-log`), base `u895805914_hcpediatrica` |
| `sql_mode` | estricto (`STRICT_TRANS_TABLES`, ...) | **sin modo estricto**: `NO_AUTO_CREATE_USER,NO_ENGINE_SUBSTITUTION` |
| Motor de las 5 tablas | InnoDB `utf8mb4_unicode_ci` | InnoDB `utf8mb4_unicode_ci` |
| Columnas de texto de la §1 | `text NOT NULL` utf8mb4, 65535 | `text NOT NULL` utf8mb4, 65535 (las mismas: 14 `*_detalle` y `nota` de familiares, `enfermedad_actual` y 5 `*_detalle` de personales, 4 de internaciones) |

Consecuencias (decididas por el usuario):
- **Tope:** para `text` se calcula como bytes / 4 = **16383 caracteres** (`AntecedentesReglas::topeEnCaracteres`). El
  191 que figuraba en la spec, el plan y la app queda reemplazado por el tope que informa la lectura.
- **La validación de largo en la API es obligatoria.** En producción, sin modo estricto, un texto que no entra se
  **recortaría sin error** (en la copia local daría error). La API nunca escribe un texto sobre el tope: no lo
  escribe, lo informa en `no_guardados` y nunca recorta (`AntecedentesReglas::traducir`).
- Las pruebas contra la copia local no alcanzan para ver un recorte: si algo llegara a la base sin pasar por la
  validación, en local fallaría y en producción se recortaría. Cualquier escritura de textos de antecedentes tiene que
  pasar por las reglas.
- MariaDB 12 y MySQL 5.7 difieren en detalles; lo que se use de SQL en T3 a T7 (por ejemplo `GET_LOCK`, que existe en
  los dos) tiene que funcionar en ambos.

## 3. Base descartable `hc_pediatrica_t011`

Archivos en `database/salud360_t011/`:

| Archivo | Qué hace |
|---|---|
| `armar.sh` | Borra y crea `hc_pediatrica_t011` con **solo el esquema** de `hc_pediatrica` (`mysqldump --no-data`, sin bloquear tablas, sin el `AUTO_INCREMENT` de origen). No copia ninguna fila. |
| `cargar.sql` | Datos **inventados** en el rango de ids 900000–900999 (3 pacientes, 15 consultas, 14 ítems de personales, 3 fichas de familiares, 2 internaciones). Los casos están descritos en su encabezado. |
| `limpiar.sql` | Borra exactamente ese rango, en el orden de las claves foráneas. Fija `USE hc_pediatrica_t011`. |
| `limpiar.sh` | **La limpieza que hay que usar desde T6**: además de `limpiar.sql`, borra de cualquier tabla de la base descartable las filas con `consulta_id` o `paciente_id` en el rango (la API escribe en tablas que la carga no toca, como `motivo_consultas`, y sus claves foráneas frenaban `limpiar.sql`). |
| `conteos.sql` | Solo lectura: filas y `CHECKSUM TABLE` de las cinco tablas, para comparar antes y después. |

Las credenciales van en un archivo de opciones del cliente `mysql` **fuera del repo** (permisos 600):

```
[client]
host=127.0.0.1
port=8889
user=root
password=...
```

Uso, desde la raíz del repo, con `B=/Applications/MAMP/Library/bin` y `CNF=<ruta del archivo de opciones>`:

```
sh database/salud360_t011/armar.sh "$CNF"
$B/mysql --defaults-extra-file="$CNF" hc_pediatrica_t011 < database/salud360_t011/conteos.sql   # antes
$B/mysql --defaults-extra-file="$CNF" < database/salud360_t011/cargar.sql
$B/mysql --defaults-extra-file="$CNF" hc_pediatrica_t011 < database/salud360_t011/conteos.sql   # cargada
$B/mysql --defaults-extra-file="$CNF" < database/salud360_t011/limpiar.sql
$B/mysql --defaults-extra-file="$CNF" hc_pediatrica_t011 < database/salud360_t011/conteos.sql   # igual que antes
```

Para tirarla del todo: `DROP DATABASE hc_pediatrica_t011;` (solo esa).

Resultado del 2026-12-28: 55 tablas, todas InnoDB, 0 filas. Antes: 0 filas y checksum 0 en las cinco tablas. Cargada:
pacientes 3, consultas 15, antecedentes_personales 14, antecedentes_familiares 3, internaciones 2; el paciente 900001
tiene 8 ítems con la cuenta de la web (ítem `activo = 1` con consulta `activo = 1`) y el 900002, 4. Después de
`limpiar.sql`: 0 filas y checksum 0 otra vez. La base queda creada y vacía.

## 4. Tests

Suite Unit con PHPUnit 7.5.20 (`php vendor/phpunit/phpunit/phpunit --testsuite Unit`):
- T1: solo `tests/Unit/ExampleTest.php` → `OK (1 test, 1 assertion)`.
- T2: más `tests/Unit/AntecedentesReglasTest.php` (reglas puras de `app/Services/Salud360/AntecedentesReglas.php`)
  → `OK (24 tests, 87 assertions)`.
- T3: más `tests/Unit/AntecedentesNumeracionTest.php` y `tests/Unit/FamiliaresParcialesTest.php` (numeración como el
  «Nuevo» de la web, plan de renumeración, fichas parciales y sentencias de reversión) → `OK (52 tests, 152 assertions)`.
  Criterios fijados en T3 (los usan los comandos de T7):
  - Renumeración: solo el conjunto que cuenta la web (ítem `activo = 1` con consulta `activo = 1`); el ítem de una
    consulta abierta no se toca (lo numera la escritura de T4). Se repara un paciente si sus números no son
    exactamente 1..N; el repetido que conserva el número es el de menor id. `internaciones = 1` solo en pacientes que
    se reparan (D6).
  - Fichas parciales: solo fichas `activo = 1`; la anterior es la activa de mayor id menor; las parciales seguidas se
    encadenan dentro del mismo plan. Sin `created_at` no se toca.
  - Reversión: la de numeración vuelve cada valor solo si nadie lo cambió después (`AND numero = <nuevo>`); la de
    fichas vuelve cada columna a lo que tenía, sin condición. Los textos van escapados en una sola línea, válidos en
    MySQL 5.7 y MariaDB mientras ninguno tenga `NO_BACKSLASH_ESCAPES` (hoy ninguno lo tiene).

Notas para las tareas siguientes:
- `vendor/bin/phpunit` no tiene permiso de ejecución en esta copia: se corre con `php vendor/phpunit/phpunit/phpunit`
  (o `sh vendor/bin/phpunit`).
- `Tests\TestCase` levanta Laravel con el `.env` de la copia, que apunta a la base local `hc_pediatrica`. Las reglas
  puras de T2 tienen que extender `PHPUnit\Framework\TestCase` y no tocar la base. Lo que necesite base va contra
  `hc_pediatrica_t011`, nunca contra `hc_pediatrica`.
- El PHP de la línea de comandos es 7.4; el código tiene que seguir siendo compatible con PHP 7.1 (sin propiedades
  tipadas, funciones flecha ni `??=`).

## 5. T4: `PUT consultas/{id}/antecedentes` por HTTP (2026-12-28)

Código: `app/Services/Salud360/AntecedentesService.php` (nuevo), `ConsultaController::guardarAntecedentes`, la ruta en
`routes/api.php` y `ColumnasLegacy::topes` (tope en caracteres de cada columna de texto, desde `information_schema`).
El controlador lee el **cuerpo crudo** (`$request->getContent()`): los middleware globales `TrimStrings` y
`ConvertEmptyStringsToNull` recortaban la nota y convertían el vaciado explícito (`""`) en `null` (lo encontraron
estas pruebas).

### Cómo se corren (siempre contra `hc_pediatrica_t011`)

1. Archivo de opciones del cliente `mysql` fuera del repo (§3) y una foto de la base real: `CHECKSUM TABLE` de sus 55
   tablas y `conteos.sql`.
2. `sh database/salud360_t011/armar.sh "$CNF"`, `cargar.sql` y `cargar_http.sql` con un token de prueba generado en el
   momento (`openssl rand -hex 24`), que solo queda como hash en la base descartable:
   `mysql --defaults-extra-file="$CNF" -e "SET @token='<token>'; SOURCE database/salud360_t011/cargar_http.sql;"`.
3. La API local apuntando a la base descartable **solo por variable de entorno**, sin tocar `.env` (no hay
   configuración cacheada en `bootstrap/cache`):
   `DB_DATABASE=hc_pediatrica_t011 php artisan serve --host=127.0.0.1 --port=8765`.
   Se comprueba con `GET pacientes/900001`, que solo existe en la base descartable.
4. `T011_URL=http://127.0.0.1:8765 T011_TOKEN=<token> T011_CNF="$CNF" php database/salud360_t011/probar_t4.php sin_version`
   (sin `VersionAntecedentes.php`: el 503). Después, con un `app/Services/Salud360/VersionAntecedentes.php`
   **temporal** (`const VERSION = 2`; el real es de T7), el mismo comando con `con_version`.
5. Concurrencia real: `php artisan serve` (el servidor embebido de PHP) atiende **de a un pedido** en esta máquina,
   incluso con `PHP_CLI_SERVER_WORKERS` (comprobado con un script que duerme), así que dos PUT simultáneos por HTTP no
   prueban la carrera. `concurrencia_t4.php` levanta Laravel en dos procesos que escriben a la vez el primer dato del
   ítem de la misma consulta (`DB_DATABASE=hc_pediatrica_t011`, se niega a correr con otra base).
6. Limpieza: borrar el `VersionAntecedentes.php` temporal, cortar el servidor, `limpiar.sql` (conteos y checksum en 0),
   borrar el token y el archivo de opciones, y comparar la base real con la foto del paso 1.

### Resultado

`probar_t4.php sin_version`: 1 caso, 0 con fallas. `probar_t4.php con_version`: **21 casos, 0 con fallas**:
401 sin token; 404 consulta inexistente y borrada; 403 `sin_permiso` (paciente fuera de la cartera) y `consulta_ajena`;
422 `datos` (personales sin `ref`, estado inválido, texto `null`, parte que no es objeto); ítem en 0 de la consulta
abierta numerado con la cuenta de la web + 1 sin contarse (9) y sin pisar lo no recibido; alta en una consulta nueva con
número 5 aunque el 5 exista (D10) y el resto «sin cargar»; reenvío sin duplicar ni renumerar; alta de ítem y ficha en
una consulta propia **ya cerrada** (RF-46); vaciado explícito y `sin_cargar` que vacía el detalle; ficha copiada de la
vigente sin pisar lo no tocado y sin tocar la vigente; ficha propia vigente con solo lo recibido; ficha propia no
vigente escrita ahí con `vigente: false`; `no_guardados` (parte desconocida, casilla desconocida, detalle y nota sobre
16383, sin escribirlos ni recortarlos, con el estado igual guardado); 16383 «ñ» entra entero; nota con espacios al
principio y al final llega exacta; nota vaciada; cuerpo sin cambios no crea nada; con el bloqueo del paciente tomado
espera 10 s y responde `503 antecedentes_ocupados` sin escribir; dos envíos seguidos crean un solo ítem.

Concurrencia real: 5 rondas de dos procesos simultáneos sobre una consulta nueva cada una; en las 5, **una sola
fila**, el número esperado (cuenta de la web + 1) en las dos respuestas y los dos cambios guardados.

Base real `hc_pediatrica`: los 55 `CHECKSUM TABLE` y los conteos de `conteos.sql` iguales antes y después.
Base descartable: después de `limpiar.sql`, todo en 0 (incluido el catálogo `usuario_tipo`, que `cargar_http.sql`
completa porque `users.usuario_tipo` tiene clave foránea).

## 6. T5: bloque `antecedentes` en `GET consultas/{id}` (2026-12-28)

Código: `AntecedentesService::leer`, reglas puras `itemsALeer`, `camposDeFila` y `topesDeLectura` en
`AntecedentesReglas` (tests en `tests/Unit/AntecedentesLecturaTest.php`), `RegistrosService::leer($c, $p, $conItem)` y
`ConsultaController::show`. Con `VersionAntecedentes` la respuesta suma `version_antecedentes`, `antecedentes` (forma de
§1.3 del plan) e `item_id` en las internaciones de `registros`; **sin el archivo, la respuesta es la de siempre, byte a
byte**. Las secciones viejas `antecedentes_personales` y `antecedentes_familiares` siguen saliendo en `secciones`.

- Ítems: el ítem `activo = 1` con consulta `activo = 1` más el ítem `activo = 1` de la consulta pedida (aunque esté
  abierta), como `cargarAntPersonalesAntSig`; orden por número y, a igual número, por id; `fecha` = `created_at` de su
  consulta; `de_esta_consulta`. Cada ítem con todos sus campos en el formato de la escritura (también los «sin
  cargar»); un valor de opción fuera de 0/1/2 se lee «sin cargar».
- Familiares: `vigente` (activa de mayor id, sin mirar la consulta) y `propia` (la de la consulta, `activo IN (1,2)`),
  cada una con sus 14 casillas y `nota: {texto}`; `null` si no hay.
- `topes`: 25 claves (6 de personales, 14 detalles y la nota de familiares, 4 de internaciones) desde
  `ColumnasLegacy::topes`; hoy todas 16383.

Prueba: `probar_t5.php` (mismos pasos que §5; solo lee). Antes de tocar `show` se guardaron las respuestas de
`GET consultas/<id>` de 8 consultas con el código anterior (`T011_ANTES`).
- `sin_version`: 9 casos, 0 con fallas (las 8 respuestas idénticas byte a byte a las de antes; leer no escribe).
- `con_version`: 19 casos, 0 con fallas (lo que ya estaba sigue igual y solo se suma; conjunto y orden en una consulta
  abierta con ítem en 0, en una cerrada, con numeración rota, sin antecedentes y de otro médico; campos exactos con «|» y
  salto de línea; vigente y propia; topes; `item_id` solo en internaciones; 404 en una borrada; leer no escribe).
- `probar_t4.php con_version` otra vez: 21 casos, 0 con fallas (los ayudantes pasaron a `comun.php`).
- Base real: 55 `CHECKSUM TABLE` y conteos iguales antes y después; base descartable en 0 después de `limpiar.sql`.

## 7. T6: compatibilidad con la app instalada e internaciones (2026-12-28)

**Formato viejo** (`PUT consultas/{id}/secciones`, `secciones.antecedentes_*` con "<tilde>|<detalle>"):
`AntecedentesReglas::convertirFormatoViejo` + `filtrarPorTope` y la escritura de `AntecedentesService::escribirColumnas`
(bloqueo, número de la web, copia de la ficha vigente). Conserva el significado de siempre: "1" Sí, "0" No, otra tilde
«sin cargar»; el detalle se escribe solo si trae texto ("1|" no borra; "0|texto" guarda el No y el texto, como hoy).
**Nuevo:** la nota de familiares (A1), que se escribe solo si no está vacía y se lee como "1|texto" en
`secciones.antecedentes_familiares`. Lo que no entra en su columna no se escribe y sale en `no_guardados` (clave que
solo aparece si hay algo). Con el bloqueo del paciente tomado, `503 antecedentes_ocupados` sin escribir ninguna sección.

**Internaciones** (`PUT consultas/{id}/registros`): con `item_id`, se cuelgan de ese ítem solo si es de esa consulta y
ese paciente (si no, la fila va a `no_guardados` por su `ref`); sin `item_id` (app instalada), del ítem de la consulta y,
si no tiene, se crea con número (nunca 0). Se numeran dentro del ítem (activas del ítem + 1, como la web) y marcan
`internaciones = 1` (y numeran el ítem si estaba en 0). Un texto que no entra en su columna deja la fila sin guardar
(`no_guardados`). Editar una internación ya enviada no la mueve de ítem.

Pruebas: `probar_t6.php` con cuerpos de la forma exacta que arma hoy la app (`HcSeccionesRequest`,
`HcRegistrosRequest` con `encodeDefaults = true`). Resultado: **16 casos, 0 con fallas**. Regresión con la base
recargada: T4 `sin_version` 1/1 y `con_version` 21/21; T5 `con_version` 19/19 y `sin_version` 9/9 (sin la comparación
contra la foto de T5: la lectura vieja ahora suma la nota).

Lectura vieja sin la marca: se compararon las respuestas de 7 consultas con la línea de la nota desactivada (lo de antes)
y con T6 completo: **iguales salvo la nota de familiares**, que aparece solo donde la ficha de la consulta la tiene.

Base real: 55 `CHECKSUM TABLE` y conteos iguales antes y después; base descartable en 0 filas después de `limpiar.sh`.

Trampas encontradas al probar:
- El servidor de `php artisan serve` (SAPI `cli-server`) **usa OPcache** con `revalidate_freq = 2`: después de cambiar un
  archivo hay que esperar unos segundos antes de pedir, o responde con el código viejo.
- La API tiene `throttle:60,1` (60 pedidos por minuto por usuario, ya existía): varias corridas seguidas de las pruebas
  lo pasan y responden 429. Esperar un minuto entre tandas.

## 8. T7: marca de versión y documentación (2026-12-28)

`app/Services/Salud360/VersionAntecedentes.php` queda **en el repo** (`VERSION = 2`, `disponible()`, `faltantes()`,
tests en `tests/Unit/VersionAntecedentesTest.php`). `ConsultaController::versionAntecedentes()` da la versión solo si el
archivo existe y no falta ninguna pieza (servicios, controlador y la ruta `PUT consultas/{id}/antecedentes`); la usan
`show`, `guardarSecciones` (nuevo: suma `version_antecedentes`) y el endpoint nuevo. Contrato, compatibilidad, orden de
subida por FTP con la lista de archivos y verificación de solo lectura en producción: `md/API_SALUD360_PEDIATRIA.md`,
sección «Antecedentes personales y familiares (spec 011)».

Pruebas (`probar_t7.php`, base descartable):
- `con_version` (el repo tal cual): 3/3 — `show`, `guardarSecciones` y el endpoint nuevo informan `version_antecedentes: 2`.
- `sin_version` (subida a medio hacer: la marca apartada a mano): 3/3 — `show` sin bloque ni marca ni `item_id`,
  `guardarSecciones` con las claves de siempre, el endpoint nuevo `503 antecedentes_no_disponibles` sin escribir.
- `sin_ruta` (la marca subida antes que `routes/api.php`: la ruta comentada a mano): 3/3 — tampoco hay versión, y el
  endpoint responde 404, como un servidor viejo.
- Regresión con la base recargada: T4 21/21 y 1/1, T5 19/19 y 9/9, T6 16/16 con la marca y 16/16 sin ella
  (`probar_t6.php` ahora acepta `sin_version`: con la marca, `guardarSecciones` suma `version_antecedentes`).
- La verificación del paso 1 de producción, probada contra la copia local por MAMP: sin token, la ruta nueva da
  `401 sin_token` y una inexistente 404. `php artisan route:list --path=salud360/consultas` la lista.
- Base real: 55 `CHECKSUM TABLE` y conteos iguales; base descartable en 0 filas; la marca y `routes/api.php`
  restaurados idénticos (`cmp`) después de cada simulación.

**Ojo con la copia local:** como la marca ya está en el repo, la copia local (MAMP) es desde ahora un servidor
«actualizado»: `GET consultas/{id}` trae `version_antecedentes`, el bloque `antecedentes` y `item_id` en las
internaciones, y `guardarSecciones` suma `version_antecedentes`. La app instalada ignora esas claves (su cliente usa
`ignoreUnknownKeys`), así que contra la copia local se comporta igual. Producción no cambia hasta que se suba el archivo,
y hay que subirlo **último** a mano: subir la carpeta entera de una vez saltearía el orden.

## 9. T8: scripts de reparación (2026-12-28)

`app/Console/Commands/RepararNumeracionAntecedentes.php` y `CompletarFamiliaresParciales.php`, con las reglas puras de
T3 (`planRenumeracion`, `planFamiliaresParciales` y sus reversiones) y el bloqueo de la escritura
(`AntecedentesService::enBloqueo`, nuevo envoltorio público del mismo bloqueo). Simulan por defecto, escriben con
`--aplicar`, recalculan el plan adentro del bloqueo, no tocan `updated_at` e imprimen la reversión. Procedimiento de
producción en `md/API_SALUD360_PEDIATRIA.md`, «Scripts de reparación».

Datos: `cargar.sql` más `cargar_t8.sql` (paciente 900005 con ítems 1, 0, 1, 7 en consultas cerradas, internaciones
sin marca, uno en 0 en una consulta abierta y fichas completa, parcial anterior y parcial posterior a la fecha;
paciente 900006 bien numerado con una internación sin marca). Prueba: `T011_CNF=... php
database/salud360_t011/probar_t8.php` (cada comando corre con `DB_DATABASE=hc_pediatrica_t011` forzado).

Resultado: **9 casos, 0 con fallas**: corren contra la base descartable; las dos simulaciones listan lo esperado (2
pacientes, 7 sentencias de reversión; 2 fichas, ninguna con una fecha anterior) y no escriben; sin `--hasta` o con una
fecha mal escrita no corre (salida 2); con el bloqueo tomado saltea al paciente y sale con 1 sin escribir; la aplicación
da 1, 2, 3, 4 en los dos pacientes rotos, marca internaciones solo en el reparado (no en el 900006 ni en el ítem de la
consulta abierta) y no toca al 900001 ni `updated_at`; las fichas se completan sin pisar (detalle con comillas
incluido) y la posterior a la fecha no se toca; una segunda corrida no cambia nada; la reversión impresa (fichas y
después numeración) devuelve los `CHECKSUM TABLE` a la foto inicial. Regresión: `probar_t4.php con_version` 21/21.
Base real: 55 `CHECKSUM TABLE` y conteos iguales. Base descartable en 0 filas.
