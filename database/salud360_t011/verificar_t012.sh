#!/bin/sh
# Spec 012 de Salud 360, T1: comprueba que el catálogo copiado en `hc_pediatrica_t011` coincide con el de la app
# (`especialidades/pediatria/.../HitosDesarrolloCatalogo.kt` del repo de Salud 360):
#   1. los `mes` de los hitos activos (sin la observación) son exactamente los tramos de la web y de la app:
#      0, 1, 2, 3, 4, 5, 6, 7, 9, 12, 15, 18 y 24;
#   2. la lista `tramos` de la app es esa misma;
#   3. cada hito activo tiene el mismo id, `mes` y área (`tipo`) en los dos lados, y no sobra ni falta ninguno.
# Solo lee. Sale con 1 si algo no coincide.
#
# Uso:  sh database/salud360_t011/verificar_t012.sh <archivo de opciones mysql> <ruta a HitosDesarrolloCatalogo.kt>
set -eu

CNF="${1:?Falta el archivo de opciones del cliente mysql}"
KT="${2:?Falta la ruta a HitosDesarrolloCatalogo.kt}"
BIN="${MYSQL_BIN:-/Applications/MAMP/Library/bin}"
BASE="hc_pediatrica_t011"
TRAMOS="0,1,2,3,4,5,6,7,9,12,15,18,24"
TMP="$(mktemp -d)"
trap 'rm -rf "$TMP"' EXIT
fallas=0

# 1. Meses del catálogo copiado.
MESES=$("$BIN/mysql" --defaults-extra-file="$CNF" -N "$BASE" -e "
  SELECT GROUP_CONCAT(DISTINCT mes ORDER BY mes) FROM desarrollo_madurativos WHERE activo = 1 AND tipo <> 'Observacion'")
if [ "$MESES" = "$TRAMOS" ]; then echo "OK    meses del catálogo: $MESES"; else echo "FALLA meses del catálogo: $MESES (se esperaba $TRAMOS)"; fallas=1; fi

# 2. Tramos de la app.
APP_TRAMOS=$(grep -o 'val tramos: List<Int> = listOf([0-9, ]*)' "$KT" | sed -E 's/.*listOf\(([0-9, ]*)\)/\1/' | tr -d ' ')
if [ "$APP_TRAMOS" = "$TRAMOS" ]; then echo "OK    tramos de la app: $APP_TRAMOS"; else echo "FALLA tramos de la app: '$APP_TRAMOS' (se esperaba $TRAMOS)"; fallas=1; fi

# 3. Hito por hito: id, mes y área.
"$BIN/mysql" --defaults-extra-file="$CNF" -N "$BASE" -e "
  SELECT id, mes, tipo FROM desarrollo_madurativos WHERE activo = 1 AND tipo <> 'Observacion' ORDER BY id" \
  | awk -F'\t' '{print $1" "$2" "$3}' > "$TMP/web"
grep -o 'h([0-9]*, [0-9]*, [A-Z_]*' "$KT" \
  | sed -E 's/h\(([0-9]+), ([0-9]+), (.*)/\1 \2 \3/; s/MOTOR_GRUESO/Motor Grueso/; s/MOTOR_FINO/Motor Fino/; s/PSICOSOCIAL/Psicosocial/; s/LENGUAJE/Lenguaje/' \
  | sort -n > "$TMP/app"
sort -n "$TMP/web" -o "$TMP/web"
if diff "$TMP/web" "$TMP/app" > "$TMP/diff"; then
  echo "OK    hitos: $(wc -l < "$TMP/web" | tr -d ' ') en los dos lados, mismos id, mes y área"
else
  echo "FALLA hitos distintos (< web, > app):"; cat "$TMP/diff"; fallas=1
fi

# La observación existe una sola vez (la API la busca por tipo).
OBS=$("$BIN/mysql" --defaults-extra-file="$CNF" -N "$BASE" -e "SELECT COUNT(*) FROM desarrollo_madurativos WHERE tipo = 'Observacion' AND activo = 1")
if [ "$OBS" = "1" ]; then echo "OK    un solo hito «Observacion» activo"; else echo "FALLA hitos «Observacion» activos: $OBS"; fallas=1; fi

exit $fallas
