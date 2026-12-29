#!/bin/sh
# Borra los datos de prueba de la spec 011 de la base descartable `hc_pediatrica_t011` (el nombre está fijo).
# También los de la spec 012 (`cargar_t012.sql`: `desarrollo_madurativo_pacientes`, también la fila con `consulta_id = 0`,
# que cae por `paciente_id`). El catálogo `desarrollo_madurativos` (de `catalogo_t012.sh`) no se borra: no es de pacientes.
#
# Además de `limpiar.sql` (las tablas que carga `cargar.sql` y `cargar_http.sql`), borra de CUALQUIER tabla de la base
# descartable las filas con `consulta_id` o `paciente_id` en el rango de prueba (900000 a 900999): la API escribe en
# tablas que los scripts de carga no tocan (por ejemplo `motivo_consultas` al guardar secciones) y sus claves foráneas
# impedirían borrar las consultas. Las columnas se buscan en `information_schema`, solo de `hc_pediatrica_t011`.
#
# Uso:  sh database/salud360_t011/limpiar.sh <archivo de opciones del cliente mysql>
set -eu

CNF="${1:?Falta el archivo de opciones del cliente mysql}"
BIN="${MYSQL_BIN:-/Applications/MAMP/Library/bin}"
BASE="hc_pediatrica_t011"
DIR="$(cd "$(dirname "$0")" && pwd)"

BORRADOS=$("$BIN/mysql" --defaults-extra-file="$CNF" -N -e "
  SELECT CONCAT('DELETE FROM \`', TABLE_NAME, '\` WHERE \`', COLUMN_NAME, '\` BETWEEN 900000 AND 900999;')
    FROM information_schema.COLUMNS
   WHERE TABLE_SCHEMA = '$BASE' AND COLUMN_NAME IN ('consulta_id', 'paciente_id')
   ORDER BY TABLE_NAME, COLUMN_NAME")

{
  echo "USE \`$BASE\`;"
  echo "SET FOREIGN_KEY_CHECKS = 0;"
  echo "$BORRADOS"
  echo "SET FOREIGN_KEY_CHECKS = 1;"
  cat "$DIR/limpiar.sql"
} | "$BIN/mysql" --defaults-extra-file="$CNF"

echo "Listo: datos de prueba borrados de $BASE."
