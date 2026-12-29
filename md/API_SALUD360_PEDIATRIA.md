# API Salud 360 — Historia clínica de pediatría

API REST que consume la app **Salud 360** para leer y escribir **la misma base que la web de pediatría**.
Lo que el médico carga en la app lo ve en `pediatria.hclinicadigital.com`, y al revés. Una sola historia clínica.

- Prefijo: `/api/salud360/`
- Formato JSON. Fechas `AAAA-MM-DD`.
- Todas las respuestas traen `ok: true|false`. Los errores traen `mensaje` y `codigo`.

## Identidad: no hay login acá

**turnosonlinebb es el único proveedor de identidad.** Esta API no tiene `auth/login` ni emite tokens.
La app inicia sesión en turnosonlinebb y manda ese mismo token; acá se valida contra
`GET {tobb_url}/api/salud360/auth/perfil` y se ubica al médico local por `users.medico_id_tobb`.

Token en `Authorization: Bearer <token>` o, si el hosting descarta ese encabezado, `X-Salud360-Token`.

Para que un médico entre hacen falta **tres cosas independientes**, y cada una falla con su propio código:

| HTTP | `codigo` | Qué falta |
|---|---|---|
| 401 | `sin_token` | No mandó token |
| 401 | `token` | turnosonlinebb rechazó el token (sesión vencida) |
| 403 | `hc_no_habilitada` | El administrador no le habilitó `pediatria` en turnosonlinebb (`salud360_medico_hc`) |
| 403 | `medico_no_vinculado` | Falta cargar `users.medico_id_tobb` en pediatría. Devuelve el número esperado |
| 403 | `licencia_vencida` | Su licencia de pediatría está vencida, desactivada o no tiene ninguna (ver «Licencia del médico») |
| 403 | `sin_permiso` | No es médico ni administrador (las secretarias, en una fase posterior), o es el administrador en una ruta clínica |
| 503 | `tobb_caido` | No se pudo validar y no hay sesión en caché utilizable |

Cada rechazo por falta de vínculo deja una fila en `salud360_vinculos_pendientes`: es la lista de trabajo
del administrador, en vez de un fallo mudo.

**Si turnosonlinebb no responde**, una sesión ya validada se sigue aceptando hasta 24 horas
(`salud360.gracia_horas`). Una caída de turnos no puede dejar al pediatra sin historia clínica.

## Código

| Archivo | Qué hace |
|---|---|
| `app/Services/Salud360/TobbAuthService.php` | Valida el token contra turnosonlinebb, cachea la sesión y resuelve el médico local |
| `app/Services/Salud360/PacienteVinculoService.php` | Decide a qué paciente de pediatría corresponde el de la app |
| `app/Services/Salud360/SeccionesService.php` | Traduce el modelo genérico de la app a las tablas de pediatría |
| `app/Services/Salud360/RegistrosService.php` | Las cuatro listas: exámenes complementarios, interconsultas, screenings e internaciones |
| `app/Services/Salud360/ColumnasLegacy.php` | Relleno de altas en tablas viejas y tope de cada columna de texto |
| `app/Services/Salud360/AntecedentesReglas.php` | Reglas puras de antecedentes (spec 011): formatos, numeración, copia de fichas, topes |
| `app/Services/Salud360/AntecedentesService.php` | Lee y escribe antecedentes personales y familiares con bloqueo por paciente (spec 011) |
| `app/Services/Salud360/VersionAntecedentes.php` | Marca de versión de los antecedentes nuevos: **el último archivo que se sube** (spec 011) |
| `app/Services/Salud360/FotosService.php` | Las galerías de fotos y archivos adjuntos |
| `app/Services/Salud360/LicenciaApiReglas.php` | Licencia del médico (spec 008): la decisión de la web, el perfil, el rechazo y el panel del administrador |
| `app/Http/Middleware/Salud360Api.php` | Autenticación (alias `salud360`) |
| `app/Http/Middleware/Salud360Cors.php` | CORS global, contesta el preflight |
| `app/Http/Controllers/Api/Salud360/*` | `Auth`, `Paciente`, `Consulta`, `Foto`, `Licencia` |
| `config/salud360.php` | URL de turnos, caché, gracia, autoprovisión |

Las tablas `salud360_token_cache`, `salud360_vinculos_pendientes` y la columna `pacientes.paciente_id_tobb`
**se crean solas** si no existen, porque el hosting no corre migraciones.

> **Regla que no se toca:** la API nunca lee ni escribe `medico_infos`. Esa tabla guarda qué paciente y
> qué consulta está mirando el médico **en la web**; si la API la pisa, al pediatra se le mueve la pantalla
> mientras atiende. La API recibe siempre los identificadores de forma explícita.

## Endpoints

### Sesión

| Método | Ruta | Devuelve |
|---|---|---|
| GET | `auth/perfil` | usuario local, rol, `medico_id_tobb`, lo que informa turnosonlinebb y `licencia` (null para el administrador) |

### Licencias (solo el administrador)

| Método | Ruta | Devuelve |
|---|---|---|
| GET | `licencias` | `licencias`, `medicos_sin_licencia` y `medicos_duplicados` |
| PUT | `licencias/{medicoIdTobb}` | `{ vence, aviso_desde, importe, activo }` → `licencia` como quedó |

### Pacientes

| Método | Ruta | Cuerpo |
|---|---|---|
| POST | `pacientes/resolver` | ficha completa del paciente |
| GET | `pacientes/{id}` | |

`pacientes/resolver` decide a qué paciente de pediatría corresponde, creándolo si no existe, y lo suma a la
cartera del médico. Orden: por `paciente_id_tobb`, por elección explícita (`pediatria_paciente_id`), o por
documento. Con varios candidatos desempata por fecha de nacimiento y apellido.

Respuesta: `{ok, paciente, creado, vinculado_por}` con `vinculado_por` en `tobb_id | elegido | dni | nuevo`.

| HTTP | `codigo` | Cuándo |
|---|---|---|
| 409 | `paciente_ambiguo` | Varios pacientes con ese documento y no se pudo desempatar. Devuelve `candidatos` |
| 409 | `paciente_ya_vinculado` | Ese paciente ya está vinculado a otro paciente de turnos |
| 422 | `dni_invalido` | Documento vacío, no numérico o fuera de rango |

**Nunca adivina**: ante la duda devuelve los candidatos para que elija el médico. Vincular al hermano
equivocado cruzaría dos historias clínicas.

**Nunca pisa datos con vacíos**: solo completa campos que estén vacíos en pediatría. La ficha de acá tiene
padre, madre, sexo y hermanos que turnos no conoce.

### Consultas

| Método | Ruta | Cuerpo / Query |
|---|---|---|
| GET | `consultas` | `paciente_id`, `[limite=50]` |
| POST | `consultas/abrir` | `paciente_id`, `tipo`, `[fecha]`, `[edad_mostrar]` |
| GET | `consultas/{id}` | |
| PUT | `consultas/{id}/secciones` | `secciones: { "<id>": {"<campo>": "<valor>"} }` |
| PUT | `consultas/{id}/examen` | `examen_fisico: {...}` |
| PUT | `consultas/{id}/registros` | `registros: [ {ref, tipo, [id], [fecha], campos, [borrado], [item_id]} ]` |
| PUT | `consultas/{id}/antecedentes` | formato nuevo de antecedentes (spec 011, ver «Antecedentes») |
| POST | `consultas/{id}/cerrar` | `[fecha]`, `[edad_mostrar]` |
| POST | `consultas/{id}/reabrir` | |
| DELETE | `consultas/{id}` | baja lógica |

**Permisos:** se escribe solo sobre consultas propias (`403 consulta_ajena`); se lee cualquier consulta de un
paciente de la cartera del médico, igual que hace la web.

`consultas/abrir` **reutiliza** la consulta abierta del mismo médico, paciente y tipo si ya existe. Así un
reintento de la app tras quedarse sin señal no genera duplicados.

Una sección ausente en el cuerpo **no se toca**, para que la app mande solo lo que cambió. Las desconocidas
se ignoran y se informan en `desconocidas`, para que la app no las dé por guardadas.

### Fotos y archivos adjuntos

| Método | Ruta | Cuerpo / Query |
|---|---|---|
| GET | `consultas/{id}/fotos` | |
| POST | `consultas/{id}/fotos` | **multiparte**: `tipo`, `ref`, `[padre_id]`, `archivo` |
| GET | `fotos/{tipo}/{id}/archivo` | `consulta_id` |
| DELETE | `fotos/{tipo}/{id}` | `consulta_id` |

`tipo` dice a qué galería va, y cada una es una tabla distinta de pediatría:

| `tipo` | Tabla | Cuelga de |
|---|---|---|
| `consulta` | `consulta_fotos` | la consulta |
| `neonatales` | `antecedentes_neonatales_fotos` | la ficha de antecedentes neonatales del paciente |
| `examen_complementario` | `examenes_complementarios_fotos` | la fila de la lista, que va en `padre_id` |
| `internacion` | `internaciones_fotos` | la fila de la lista, que va en `padre_id` |
| `familigrama` | `familigramas` | el paciente |

Cinco cosas para entenderlas:

- **Un archivo por pedido.** El médico saca la foto en el consultorio, donde la señal es mala; si se
  corta a la mitad se reintenta esa sola y no las diez de la consulta. La respuesta trae
  `{ok, id, ids: {ref => id}, url}`: `ref` es el id que el archivo tiene en el dispositivo, e `id` con
  el que quedó acá. **Sin ese par, el segundo envío sube la misma foto de nuevo.**
- **Los dos que cuelgan de una lista necesitan `padre_id`**, que es el id de la fila en pediatría, el
  que devolvió `consultas/{id}/registros`. Si falta o no es de ese paciente: `422 padre_no_encontrado`.
- **Se aceptan imágenes y PDF**, hasta 12 MB (`422 tipo_de_archivo`, `422 archivo_grande`). Las
  imágenes se achican a 1980×1920 **conservando la proporción**, y nunca se agrandan. La web llama a
  `resize(1980, 1920)` a secas, que deforma; acá no. Los PDF se guardan tal cual: la app los deja
  adjuntar y la web todavía no los muestra.
- **El archivo va a `public/img/<usuario>/<carpeta>/`**, donde `<usuario>` es lo que va antes de la
  arroba del mail del médico, igual que en la web, y la columna `foto` guarda
  `<usuario>/<carpeta>/<nombre>`, sin el `img/` de adelante. El nombre se sortea: dos madres que
  mandan `ecografia.jpg` no se pisan. A diferencia de la web, **no** se escribe además una copia en
  `storage/app` que nadie lee.
- **Borrar es `activo = 0` y el archivo queda en el disco.** Una foto de una historia clínica no se
  tira porque alguien tocó el botón equivocado en el teléfono. Es lo que hace hoy la web, que
  directamente no tiene borrado.

`fotos/{tipo}/{id}/archivo` devuelve el archivo, no JSON, y comprueba que el paciente sea de la cartera
del médico. Se expone porque `public/img/` lo abre cualquiera que tenga el enlace, y la app ya manda el
token en cada pedido. La URL pública igual viene en `url`, porque es la que usa la web. Si la fila está
pero el archivo no —pasa con fotos viejas subidas a otro hosting—: `404 archivo_ausente`, con la `url`
para que la app no lo confunda con un error de red.

### Mapeo

**Consulta**: el estado va a `consultas.activo` (`2` abierta, `1` cerrada, `0` borrada) y el tipo al número de
la web (`control` 1, `enfermedad` 2, `foto` 3, `telemedicina` 4, `prenatal` 5, `lactancia` 6). **La fecha
clínica es `created_at`**: no hay columna de fecha, igual que en `establecerActivo` de la web. La edad en
meses la calcula la API.

**Secciones de texto**: quince secciones de la app contra quince tablas con la forma
`{consulta_id, paciente_id, descripcion, activo}`, con la misma regla de escritura que
`MedicoController::guardarMotivoConsulta`.

| App | Pediatría | App | Pediatría |
|---|---|---|---|
| `motivo_consulta` | `motivo_consultas` | `pantallas` | `pantallas` |
| `observaciones` | `observaciones` | `habitos` | `habitos` |
| `nota` | `notas` | `menarca` | `menarcas` |
| `conductas` | `conductas` | `somnia` | `somnias` |
| `datos_subjetivos` | `datos_subjetivos` | `diuresis_catarsis` | `catarses` |
| `datos_objetivos` | `datos_objetivos` | `actividades` | `actividades_extra_escolares` |
| `escolaridad` | `escolaridads` | `vacunas` | `vacunas_dos` |
| `lactancia_previa` | `lactancia_embarazo_previos` | | |

**Secciones con tabla propia**: cada una tiene sus columnas, así que el mapeo es campo a campo y está
declarado en `SeccionesService::FORMULARIOS`. Agregar una sección es agregar una entrada ahí.

| App | Pediatría | Fila |
|---|---|---|
| `alimentacion` | `alimentacions` | una por consulta |
| `perinatales` | `antecedentes_perinatales` | una por paciente |
| `neonatales` | `antecedentes_neonatales` | una por paciente |
| `desarrollo` | `desarrollo_madurativo_pacientes` | una por hito y consulta |

Tres cosas para entenderlas:

- **Las columnas de opciones tienen tres estados**: `1` y `0` son las dos respuestas y **`2` es "sin
  cargar"**, que es con lo que nacen. Un campo que la app no manda queda en 2: devolver 0 sería
  inventar una respuesta ("no", "-", "anormal") que el médico nunca dio. Al leer, el 2 vuelve vacío.
- **El detalle solo se escribe si viene con algo**, así una casilla sin detalle no le borra al
  pediatra el que escribió en la web. `vdrl_detalle` y `chagas_detalle` ni se mapean: la app no tiene
  dónde cargarlos.
- **Las de paciente se escriben en la fila que la web lee** (por paciente, la primera activa), no en
  una nueva por consulta. Es lo que hace `existeAntecedentePerinatal`: los antecedentes son una ficha
  sola que se arrastra entre consultas.

**Desarrollo madurativo**: no son columnas sino una fila por hito. La app manda la sección `desarrollo`
con un campo `dm_<id>` por hito (`1` logrado / `0` no logrado), donde `<id>` es el mismo
`desarrollo_madurativos.id` de la web, más un campo `observacion`. La observación viaja del otro lado
como un hito más, el único de tipo `Observacion`, con `checked = 2` y el texto en su columna.
La sección `desarrollo` trae solo lo de esa consulta; lo de todo el paciente, como lo junta la web, viene
aparte en el bloque `desarrollo_paciente` (ver «Desarrollo madurativo del paciente»).

**Listas** (`RegistrosService`): las secciones con varias filas. En la app son `registro_clinico`, con
id propio; acá cada una tiene su tabla.

| App | Pediatría | Lista de | |
|---|---|---|---|
| `examen_complementario` | `examenes_complementarios` | la consulta | se confirma al cerrar |
| `interconsulta` | `interconsultas` | la consulta | se confirma al cerrar |
| `screening` | `screenings` | el paciente | sin `consulta_id` |
| `internacion` | `internaciones` | el paciente | cuelga de `antecedentes_personales` |

Cuatro cosas para entenderlas:

- **Cada fila viaja con su `ref`**, que es el id que tiene en el dispositivo, y la respuesta devuelve
  `ids: {ref => id de pediatría}`. La app guarda ese id y lo manda como `id` a partir de la segunda
  vez. Sin ese par, cada envío duplicaría la fila.
- **"Se confirma al cerrar"**: exámenes complementarios e interconsultas nacen con `activo = 2`
  ("cargado en la consulta abierta") y pasan a `1` cuando se cierra la consulta, igual que hace
  `establecerActivo` de la web. Sin esa vuelta la web no los vuelve a mostrar nunca.
- **`numero`** es la posición dentro del paciente, la que mueven los botones "anterior" y "siguiente"
  de la web. La asigna la API al crear y no se toca más.
- **La internación cuelga del ítem de antecedentes personales** por clave foránea, porque en la web se la
  carga desde ahí (spec 011): con `item_id`, de ese ítem si es de esa consulta y ese paciente (si no, la fila
  sale en `no_guardados`); sin `item_id` (la app instalada), del ítem de la consulta, y si no tiene, se crea con
  número (nunca en 0). Se numera dentro del ítem y lo marca «Internaciones: Sí». Un texto que no entra en su
  columna deja la fila sin guardar (`no_guardados`).

**Examen físico**: `peso`, `talla`, `imc` y sus percentilos, `perimetro_cefalico` → `pc`,
`tension_arterial` → `ta`, `ipd` y `nota`. Frecuencia cardíaca, temperatura, saturación y circunferencia
abdominal no existen en pediatría y se ignoran sin pérdida: la app no los muestra para esta especialidad.

## Antecedentes personales y familiares (spec 011)

Spec y plan en el repo de Salud 360 (`specs/011-pediatria-antecedentes-como-la-web/`); verificaciones y pruebas en
`md/SALUD360_011_VERIFICACIONES.md`. En la web, los **personales** son una lista de ítems por paciente (una fila de
`antecedentes_personales` por consulta, numerada, con anterior/siguiente) y los **familiares** muestran la ficha
vigente (`activo = 1`, mayor id, sin mirar la consulta). La app nueva los trata igual.

### Marca de versión

`version_antecedentes: 2` sale en `GET consultas/{id}`, `PUT consultas/{id}/secciones` y
`PUT consultas/{id}/antecedentes` **solo si** existe `VersionAntecedentes.php` y están todas las piezas de las que
depende (`VersionAntecedentes::faltantes()`: servicios, controlador y la ruta nueva). Sin eso el servidor es «viejo»:
sin marca, sin bloque `antecedentes`, sin `item_id` en las internaciones, y el endpoint nuevo responde
`503 antecedentes_no_disponibles` (o 404 si todavía no se subió la ruta) **sin escribir nada**. La app nueva deja los
antecedentes de pediatría solo para leer con un servidor viejo (RF-56).

### Escritura: `PUT consultas/{id}/antecedentes`

```json
{
  "personales": { "ref": "<id local del ítem>",
                  "campos": { "alergias": {"estado": "si", "detalle": "texto"},
                              "internaciones": {"estado": "no"},
                              "enfermedad_actual": {"texto": "texto"} } },
  "familiares": { "campos": { "hta": {"estado": "sin_cargar"} },
                  "nota": {"texto": "texto"} }
}
```

- Las dos partes son opcionales. Una clave presente es algo que el médico tocó; ausente, no se toca.
- `estado`: `si` (1), `no` (0) o `sin_cargar` (2). `no` y `sin_cargar` **vacían el detalle** de esa casilla.
- `detalle` o `texto` presente con `""` es un vaciado a propósito.
- Casillas de personales: `alergias`, `qx`, `traumatismos`, `transfusiones`, `otro` (con detalle), `internaciones`
  (sin detalle) y `enfermedad_actual` (texto). De familiares: `hta`, `dbt`, `asma`, `alergia`, `enf_cv`,
  `muerte_subita`, `enf_celiaca`, `enf_tiroideas`, `enf_neurologicas`, `convulsion_febril`, `enf_psiquiatrica`, `enf_oh`,
  `tabaquismo`, `otro` (con detalle) y la `nota`.
- **Ítem de personales:** cada consulta tiene como máximo uno. Si ya existe se actualiza (y si estaba en 0 se le pone
  número); si no, se crea con el número del «Nuevo» de la web (ítems `activo = 1` con consulta `activo = 1`, más 1) y
  lo no recibido «sin cargar». Un cuerpo sin datos no crea un ítem vacío.
- **Ficha de familiares:** sin ficha propia, se crea como **copia de la vigente** con lo recibido encima (sin vigente,
  lo recibido y el resto «sin cargar»); con ficha propia vigente, solo lo recibido; con ficha propia **no vigente**, solo
  lo recibido ahí, sin tocar la vigente, y responde `vigente: false`.
- Escribe también en una consulta propia **ya cerrada** (los antecedentes pueden llegar después del cierre).
- Todo en una transacción con un bloqueo por paciente (`GET_LOCK('salud360_ant_<paciente>', 10)`); si no se obtiene en
  10 s, `503 antecedentes_ocupados` sin escribir (la app reintenta).
- **Textos:** nunca se recortan. Lo que no entra en su columna (`text` utf8mb4: 16383 caracteres) no se escribe y sale
  en `no_guardados`. Producción no tiene modo estricto: sin esta validación MySQL/MariaDB recortaría sin avisar.
- El cuerpo se lee crudo: los middleware globales de Laravel convertirían `""` en null y recortarían espacios.

Respuesta `200`:

```json
{ "ok": true, "version_antecedentes": 2,
  "no_guardados": ["familiares.nota", "familiares.vapeo"],
  "personales": {"ref": "...", "id": "123", "numero": 9},
  "familiares": {"id": "456", "vigente": true} }
```

Errores: `403 sin_permiso` / `consulta_ajena`, `404 no_encontrado`, `422 datos` (forma inválida), `503
antecedentes_no_disponibles`, `503 antecedentes_ocupados`.

### Lectura: bloque `antecedentes` de `GET consultas/{id}`

```json
"antecedentes": {
  "version": 2,
  "personales": [ {"id": "123", "numero": 3, "consulta_id": "88", "fecha": "2026-05-02",
                   "de_esta_consulta": false, "campos": { ...mismo formato que la escritura, todos los campos... }} ],
  "familiares": { "vigente": {"id": "456", "consulta_id": "90", "campos": {...}, "nota": {"texto": "..."}},
                  "propia": null },
  "topes": { "personales.enfermedad_actual": 16383, "personales.alergias.detalle": 16383, "familiares.nota": 16383,
             "familiares.hta.detalle": 16383, "internacion.motivo": 16383 }
}
```

- Ítems: los `activo = 1` con consulta `activo = 1` más el `activo = 1` de la consulta pedida (aunque esté abierta);
  orden por número y, a igual número, por id. `fecha` es el `created_at` de su consulta.
- `topes`: 25 claves, leídas de `information_schema` (`varchar`: el largo; `*text`: bytes / 4).
- En `registros`, cada internación suma `item_id` (el ítem del que cuelga).

### Compatibilidad con la app instalada (formato viejo)

`PUT consultas/{id}/secciones` con `antecedentes_personales` / `antecedentes_familiares` en "<tilde>|<detalle>" conserva
su significado: "1" Sí, "0" No, otra tilde «sin cargar», y **el detalle se escribe solo si trae texto** ("1|" no borra
nada; "0|texto" guarda el No y el texto). **Nuevo:** la `nota` de familiares ("1|texto"), que se escribe solo si no está
vacía y se lee igual en `secciones.antecedentes_familiares`. La enfermedad actual vacía tampoco se borra. Las altas usan
las mismas reglas que el formato nuevo (número de la web, copia de la vigente, bloqueo). Lo que no entra en su columna
no se escribe y sale en `no_guardados` (clave que aparece solo si hay algo). La app instalada ignora las claves que no
conoce (`version_antecedentes`, `antecedentes`, `item_id`, `no_guardados`): para ella nada cambia de forma.

### Subida a producción por FTP (orden obligatorio)

Antes de subir: pushear la rama `salud360-api` y **comparar cada archivo con el que está en el servidor** (ya pasó que
producción tuviera código sin commitear). Fuera del horario de atención o con aviso a los médicos. No se sube nada de
`database/salud360_t011/`, `tests/` ni `md/` (son de prueba y documentación).

1. **Servicios** (no cambian nada visible hasta el paso 4, salvo la compatibilidad de la app instalada, que empieza acá):
   - `app/Services/Salud360/ColumnasLegacy.php`
   - `app/Services/Salud360/AntecedentesReglas.php` (nuevo)
   - `app/Services/Salud360/AntecedentesService.php` (nuevo)
   - `app/Services/Salud360/SeccionesService.php`
   - `app/Services/Salud360/RegistrosService.php`
2. **Controlador y rutas:**
   - `app/Http/Controllers/Api/Salud360/ConsultaController.php`
   - `routes/api.php`
   - Si las rutas están cacheadas (`bootstrap/cache/routes.php` existe): `php artisan route:clear` por SSH y después
     revisar los dueños de `bootstrap/cache` (trampa conocida).
3. **Comandos de los scripts (T8):**
   - `app/Console/Commands/RepararNumeracionAntecedentes.php` (nuevo; crea la carpeta `app/Console/Commands/`)
   - `app/Console/Commands/CompletarFamiliaresParciales.php` (nuevo)
   - `app/Console/Kernel.php` ya carga esa carpeta con `$this->load(__DIR__.'/Commands')`: no hace falta tocarlo. Subirlos
     no corre nada; los scripts se corren aparte y **solo con aprobación** (ver «Scripts de reparación»).
4. **Último:** `app/Services/Salud360/VersionAntecedentes.php` (nuevo). Recién acá la app nueva ve el servidor
   actualizado.

Si algo sale mal antes del paso 4, la app nueva sigue viendo un servidor viejo. Para volver atrás después del paso 4,
alcanza con borrar `VersionAntecedentes.php`: el servidor vuelve a ser «viejo» para la app nueva (la compatibilidad del
formato viejo sigue).

Lista completa, en orden: `ColumnasLegacy.php`, `AntecedentesReglas.php`, `AntecedentesService.php`,
`SeccionesService.php`, `RegistrosService.php` (los cinco en `app/Services/Salud360/`) → `ConsultaController.php`
(`app/Http/Controllers/Api/Salud360/`), `routes/api.php` → `RepararNumeracionAntecedentes.php`,
`CompletarFamiliaresParciales.php` (`app/Console/Commands/`) → `VersionAntecedentes.php` (`app/Services/Salud360/`).

### Cómo verificar en producción (solo lectura)

Ninguna de estas comprobaciones escribe datos clínicos.

1. **Después del paso 2**, la ruta existe: sin token, el middleware la rechaza antes de tocar nada.
   ```
   curl -s -X PUT https://pediatria.hclinicadigital.com/api/salud360/consultas/1/antecedentes
   ```
   `{"ok":false,...,"codigo":"sin_token"}` (401) = la ruta está; un 404 = no se subió `routes/api.php` o faltó el
   `route:clear`.
2. **Por SSH** (solo lectura): `php -l` de cada archivo subido y
   `php artisan route:list --path=salud360/consultas | grep antecedentes`.
3. **Después del paso 4**, desde la app nueva con un médico de prueba: abrir una consulta de pediatría con conexión. Si
   el servidor está actualizado, «Antecedentes personales» muestra la lista de ítems y no el aviso de servidor viejo.
   Equivalente por HTTP, con el token de esa sesión: `GET /api/salud360/consultas/<id de una consulta suya>` tiene que
   traer `"version_antecedentes": 2` y el bloque `antecedentes` (es una lectura; lo único que escribe la API es la caché
   de la sesión en `salud360_token_cache`, como en cualquier pedido).
4. Si después del paso 4 la consulta no trae la marca, falta alguna pieza: `VersionAntecedentes::faltantes()` dice cuál
   (por SSH: `php artisan tinker` y `App\Services\Salud360\VersionAntecedentes::faltantes()`; solo lee).

### Scripts de reparación (T8)

Dos comandos `artisan` para los datos que dejó la app vieja. **Simulan por defecto** (no escriben nada) e imprimen la
reversión; escriben solo con `--aplicar`, paciente por paciente, con el mismo bloqueo por paciente que la escritura de
la app (`salud360_ant_<paciente>`) y en una transacción, recalculando lo que hay que cambiar adentro del bloqueo. No
tocan `updated_at`. Si un paciente está ocupado por un envío, lo saltean, lo dicen y el comando sale con código 1
(volver a correrlo). No escriben archivos: la reversión sale por pantalla.

| Comando | Qué toca |
|---|---|
| `php artisan salud360:reparar-numeracion-antecedentes [--aplicar] [--paciente=ID]` | `antecedentes_personales.numero` e `internaciones` de los pacientes cuyos ítems (ítem `activo = 1` con consulta `activo = 1`) no están numerados exactamente 1..N: en 0, repetidos o con huecos. Conserva los números buenos y da los libres por orden de creación; en esos pacientes marca «Internaciones: Sí» donde hay internaciones activas. Los ítems de consultas abiertas no se tocan (los numera la escritura de la app). |
| `php artisan salud360:completar-familiares-parciales --hasta=AAAA-MM-DD [--aplicar] [--paciente=ID]` | Columnas de `antecedentes_familiares` de las fichas activas con alguna casilla en 2 creadas **antes** de `--hasta` (el día del despliegue en ese servidor): cada casilla «sin cargar» toma la de la ficha activa anterior del paciente (con su detalle si el de la parcial está vacío) y la nota vacía toma la anterior. Nunca pisa un dato. |

Cómo verificar: correr de nuevo con `--aplicar` tiene que decir `Pacientes reparados: 0` / `Fichas completadas: 0`.
Cómo volver atrás: correr las sentencias `UPDATE` de la reversión impresa al aplicar (primero la de fichas, después la
de numeración). Las de numeración solo vuelven un valor si nadie lo cambió después (`AND numero = <nuevo>`).

**En producción, por SSH y solo con aprobación del usuario:**

1. Fuera del horario de atención o con aviso previo a los médicos. Después de la subida completa (los cuatro pasos).
2. Una copia de las dos tablas antes de empezar (no en `storage/`, por los dueños de archivos):
   `mysqldump ... <la base de producción> antecedentes_personales antecedentes_familiares internaciones > ~/antes_011.sql`
   y las sumas: `CHECKSUM TABLE antecedentes_personales, antecedentes_familiares, internaciones;`.
3. **Simular** y revisar la lista con el usuario:
   `php artisan salud360:reparar-numeracion-antecedentes` y
   `php artisan salud360:completar-familiares-parciales --hasta=<día del despliegue>`.
4. Con la aprobación, aplicar **guardando la salida** (ahí está la reversión):
   `php artisan salud360:reparar-numeracion-antecedentes --aplicar | tee ~/reparar_numeracion_011.txt` y lo mismo con
   `completar-familiares-parciales ... --aplicar | tee ~/completar_familiares_011.txt`.
5. Verificar: una segunda corrida con `--aplicar` no cambia nada (0), y la web muestra los ítems «1/N» bien.
6. Revisar los dueños de archivos después de usar `artisan` por SSH (trampa conocida del hosting).

En la base descartable (`hc_pediatrica_t011`) se prueban con `DB_DATABASE=hc_pediatrica_t011` en la línea de comandos
(`database/salud360_t011/probar_t8.php`); nunca contra la base real de la copia local.

## Desarrollo madurativo del paciente (spec 012)

La web muestra en cada consulta los hitos del tramo de **todas** las consultas del paciente (gana la última cargada); la
sección `desarrollo` de `GET consultas/{id}` trae solo los de esa consulta, así que la app veía menos. `GET
consultas/{id}` suma el bloque `desarrollo_paciente`, el mismo para cualquier consulta del paciente (incluye la pedida):

```
"desarrollo_paciente": {
  "version": 1,
  "valores": { "dm_93": {"valor": "1", "consulta_id": "88", "fecha": "2026-03-20"} },
  "tramos":  { "88": 9, "90": 12 }
}
```

- `valores`: por hito, el valor (`"1"` logrado, `"0"` no logrado) de la consulta **más reciente** que lo tiene: por día
  de la consulta (`created_at`) y, a igual día, la de id mayor. Un «no logrado» más reciente tapa a un logrado más viejo.
- `tramos`: por consulta con hitos, el `mes` del catálogo (`desarrollo_madurativos.mes`: 0, 1, 2, 3, 4, 5, 6, 7, 9, 12, 15,
  18 o 24) del hito de su fila de menor id, contando los «no logrado», como `getDesarrolloMadurativoEdadConsulta` de la
  web. La app abre la tabla en ese tramo.
- Cuentan las filas activas con `checked` 0 o 1 de consultas que existen, son del paciente y no están dadas de baja
  (abiertas o cerradas, de cualquier médico). No cuentan la observación, `checked` 2, `consulta_id = 0` ni las filas de
  consultas inexistentes o dadas de baja.
- `valores` y `tramos` son **objetos** aunque estén vacíos (`{}`): paciente sin hitos =
  `{"version":1,"valores":{},"tramos":{}}`. La edad no se repite: `consulta.edad_meses` ya la trae.
- Solo lectura, con una sola consulta a la base para todas las filas del paciente (más la del id de la observación, que
  queda en memoria). Si esa lectura falla, la consulta se devuelve igual **sin** el bloque (y queda en el log
  `salud360: no se pudo leer el desarrollo madurativo del paciente`). No depende de la marca de la spec 011. La app
  instalada ignora la clave nueva. Lo demás de la respuesta no cambia.

Código: `app/Services/Salud360/DesarrolloReglas.php` (nuevo; reglas puras, `tests/Unit/DesarrolloReglasTest.php`),
`SeccionesService::leerDesarrolloPaciente` y `ConsultaController::show`. Pruebas por HTTP contra la base descartable:
`database/salud360_t011/catalogo_t012.sh` (copia solo el catálogo), `cargar_t012.sql` (datos inventados, con el
resultado esperado en su encabezado) y `probar_t012.php` (también compara la respuesta con la de antes del cambio).

### Despliegue y cómo verificar en producción (solo lectura)

Se despliega con el push de `main` (GitHub Actions copia los archivos con rsync y limpia las cachés). **Nada por FTP**:
lo que no está en git lo pisa el deploy siguiente. Va **antes** que la versión de la app que lo usa (la app sin el
bloque sigue como hoy). Los tres archivos: `DesarrolloReglas.php` (nuevo), `SeccionesService.php` y
`ConsultaController.php`.

1. Sin credenciales, la API sigue en pie: `curl -s https://pediatria.hclinicadigital.com/api/salud360/consultas/1`
   tiene que dar `{"ok":false,...,"codigo":"sin_token"}` (401), no un 500. Ojo: un 401 no prueba que el código nuevo
   esté (el rechazo por token ocurre antes).
2. Por SSH (solo lectura): `php -l` de los tres archivos y
   `php -r 'require "vendor/autoload.php"; var_dump(class_exists("App\\Services\\Salud360\\DesarrolloReglas"));'`
   (desde la carpeta de Laravel) → `bool(true)`. No arranca Laravel ni toca la base.
3. Con el token de una sesión de la app de un médico de prueba: `GET /api/salud360/consultas/<id de una consulta de un
   paciente suyo>` trae `desarrollo_paciente` con `version: 1`; si el paciente tiene hitos en la web, sus `valores`
   coinciden con lo que la web muestra tildado en el tramo de esa consulta. Es una lectura: lo único que escribe la API
   es la caché de la sesión en `salud360_token_cache`, como en cualquier pedido.
4. Si la consulta responde sin el bloque, buscar en `storage/logs/laravel.log` el renglón
   `salud360: no se pudo leer el desarrollo madurativo del paciente`.

## Licencia del médico (spec 004 y 008 de Salud 360)

La API decide con la **misma regla que la web** (`LicenciaApiReglas` delega en `App\Services\Licencia\LicenciaWebReglas`, y
el acceso pasa por `LicenciaDelMedico::revisar`), así la web y la app nunca deciden distinto:

- manda la fila de `medico_licencias` de **menor id**; «hoy» es la fecha de Argentina;
- **sin fila** o **inactiva** (`activo = 0`) = vencida, también dentro de la ventana de aviso (RF-15);
- vence antes de hoy = vencida, y la fila queda marcada inactiva (como hace la web al ingresar);
- entre `fecha_aviso_expiracion` y el vencimiento = por vencer (entra, con aviso); si no, vigente.

Se mira en los tres caminos de `TobbAuthService`: al validar contra turnos, con la sesión en caché (si la licencia vence con
la sesión abierta, deja de entrar) y en la ventana de gracia con turnos caído.

**Rechazo**: `403 licencia_vencida` con `licencia: {vence, vencida: true}`, o `licencia: null` si no tiene ninguna fila (la
app lo distingue).

**`auth/perfil`** suma `licencia` (spec 004): `{vence, aviso_desde, por_vencer}` para el médico que entró; `null` para el
administrador.

**El administrador** de turnos entra siempre (no tiene licencia) y se resuelve al primer usuario administrador activo de
pediatría, pero **solo** para `auth/perfil` y `licencias`: en las rutas clínicas recibe `403 sin_permiso` (crearía pacientes
y consultas a su nombre).

**`GET licencias`**: una por médico vinculado (usuario médico activo con `medico_id_tobb > 0`), con la forma que lee la app
(`HcLicenciaRemota`: `medico_id_tobb`, `vence`, `aviso_desde`, `importe`, `activo`, `vencida`, `por_vencer`) más `filas`.
Aparte, `medicos_sin_licencia` y `medicos_duplicados` (número de turnos en más de un usuario: ni se informa ni se guarda).
Leer no escribe nada.

**`PUT licencias/{medicoIdTobb}`**: edita la fila que manda o crea una si no tiene, **nunca una segunda** (con bloqueo de las
filas del médico). Renovar —vencimiento posterior a hoy y distinto del anterior— **la deja activa** aunque llegue
`activo: 0` (RF-30), salvo que estuviera activa y llegue `activo: 0` (desactivar a mano). Errores: `403 sin_permiso` (no es el
administrador), `422 datos_invalidos`, `404 medico_no_vinculado`, `409 medico_duplicado`.

Pruebas: `tests/Unit/LicenciaApiReglasTest.php` y, por HTTP contra la base descartable,
`database/salud360_t011/probar_licencias.php cache|gracia` (crea y borra sus médicos, licencias y sesiones; entre corridas
esperar un minuto por el límite de 60 pedidos por minuto). Desde este cambio `cargar_http.sql` le da licencia vigente a los
médicos de prueba.

**Cuántos quedan afuera**: `database/salud360/conteo_licencias.sql` (solo lectura, solo conteos, sin datos personales) se
puede correr en producción antes de publicar.

### Despliegue y cómo verificar en producción (solo lectura)

Push de `main` (GitHub Actions). Archivos: `LicenciaApiReglas.php` y `LicenciaController.php` (nuevos), `TobbAuthService.php`,
`Salud360Api.php`, `AuthController.php` y `routes/api.php`. Al publicar, **los médicos con la licencia vencida o sin fila dejan
de entrar desde la app** (como ya pasa en la web): correr antes el conteo y avisar.

1. Sin token: `GET /api/salud360/licencias` → `401 sin_token` (antes daba 404: la ruta ya existe).
2. Con la sesión de la app de un médico vigente: `auth/perfil` trae `licencia` con su fecha; `GET licencias` → `403 sin_permiso`.
3. Con la del administrador: el panel de licencias de la app lista los médicos de pediatría.

## Configuración

En `.env`:

```
SALUD360_TOBB_URL=https://turnosonlinebb.com    # en desarrollo, el MAMP local
SALUD360_CACHE_MINUTOS=10
SALUD360_GRACIA_HORAS=24
SALUD360_AUTOPROVISION=false
```

Al agregar o cambiar estas claves hay que correr `php artisan config:clear`, porque la configuración
cacheada no incluye archivos nuevos.

## Pendiente

- **Fase 2: terminada.** Andan las secciones de texto, el examen físico, los formularios
  (alimentación, antecedentes perinatales y neonatales, antecedentes personales y familiares y las
  tres de la consulta prenatal), el desarrollo madurativo y las cuatro listas.
- **Fase 3: terminada.** Andan las fotos y los archivos adjuntos de las cinco galerías.
- **Falta de la fase 3:** las vacunas en grilla siguen como texto libre, y los PDF se guardan pero la
  web todavía no los muestra.
- **Fase 4:** pendientes, secretarias y aviso de edición simultánea.
