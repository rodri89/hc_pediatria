#!/bin/sh
# Base descartable de la spec 011 de Salud 360 (antecedentes de pediatría): `hc_pediatrica_t011`.
#
# Copia SOLO EL ESQUEMA de la base local `hc_pediatrica` (mysqldump --no-data: ninguna fila) y crea con él
# `hc_pediatrica_t011`, vacía. Los datos de prueba se cargan después con `cargar.sql`, que son todos inventados.
# Nunca apuntarlo a producción.
#
# Uso:  sh database/salud360_t011/armar.sh <archivo de opciones del cliente mysql>
#
# El archivo de opciones lleva las credenciales de la base LOCAL, fuera del repo y con permisos 600:
#   [client]
#   host=127.0.0.1
#   port=8889
#   user=root
#   password=...
#
# Variable opcional: MYSQL_BIN (por defecto, los binarios de MAMP).
set -eu

CNF="${1:?Falta el archivo de opciones del cliente mysql (ver el encabezado)}"
BIN="${MYSQL_BIN:-/Applications/MAMP/Library/bin}"
ORIGEN="hc_pediatrica"
DESTINO="hc_pediatrica_t011"

# Solo se borra y se vuelve a crear la base descartable: el nombre está fijo a propósito.
"$BIN/mysql" --defaults-extra-file="$CNF" -e "DROP DATABASE IF EXISTS \`$DESTINO\`; CREATE DATABASE \`$DESTINO\` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;"

# Solo lectura del esquema: sin filas, sin bloquear tablas. Se quita el AUTO_INCREMENT=N para que la copia no
# arrastre ni siquiera cuántas filas tiene la base de origen.
"$BIN/mysqldump" --defaults-extra-file="$CNF" --no-data --skip-lock-tables --skip-add-locks --skip-comments \
    --skip-routines --skip-triggers "$ORIGEN" \
  | sed -E 's/ AUTO_INCREMENT=[0-9]+//' \
  | "$BIN/mysql" --defaults-extra-file="$CNF" "$DESTINO"

echo "Listo: $DESTINO creada con el esquema de $ORIGEN y sin filas."
