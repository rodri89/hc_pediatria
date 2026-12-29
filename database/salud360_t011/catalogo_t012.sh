#!/bin/sh
# Spec 012 de Salud 360 (desarrollo madurativo como en la web), T1: copia a la base descartable `hc_pediatrica_t011`
# SOLO la tabla de catálogo `desarrollo_madurativos` (estructura y filas: los hitos y el hito «Observacion») desde la
# base local `hc_pediatrica`. Es el catálogo de la web, no tiene datos de pacientes; la tabla de lo cargado por paciente
# (`desarrollo_madurativo_pacientes`) NO se copia. Después verifica los `mes` del catálogo (ver `verificar_t012.sh`).
#
# `armar.sh` deja la descartable con el esquema y sin filas: este script va después de `armar.sh` y antes de
# `cargar_t012.sql`. Se puede correr las veces que haga falta (reemplaza la tabla). `limpiar.sh` no la borra: es catálogo.
#
# Uso:  sh database/salud360_t011/catalogo_t012.sh <archivo de opciones del cliente mysql>
# Variable opcional: MYSQL_BIN (por defecto, los binarios de MAMP). Nunca apuntarlo a producción.
set -eu

CNF="${1:?Falta el archivo de opciones del cliente mysql (ver armar.sh)}"
BIN="${MYSQL_BIN:-/Applications/MAMP/Library/bin}"
ORIGEN="hc_pediatrica"
DESTINO="hc_pediatrica_t011"
TABLA="desarrollo_madurativos"

# Solo lectura del origen: una tabla, sin bloquear. Las claves foráneas se apagan solo para reemplazar la tabla en la
# descartable (`desarrollo_madurativo_pacientes` la referencia).
{
  echo "SET FOREIGN_KEY_CHECKS = 0;"
  "$BIN/mysqldump" --defaults-extra-file="$CNF" --skip-lock-tables --skip-add-locks --skip-comments \
      --skip-triggers "$ORIGEN" "$TABLA"
  echo "SET FOREIGN_KEY_CHECKS = 1;"
} | "$BIN/mysql" --defaults-extra-file="$CNF" "$DESTINO"

"$BIN/mysql" --defaults-extra-file="$CNF" -N "$DESTINO" -e "
  SELECT CONCAT('Copiado: ', COUNT(*), ' filas (', SUM(activo = 1 AND tipo <> 'Observacion'), ' hitos activos, ',
                SUM(tipo = 'Observacion'), ' observación, ', SUM(activo <> 1), ' inactivos)')
  FROM $TABLA;"
