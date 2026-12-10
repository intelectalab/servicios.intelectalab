#!/usr/bin/env bash
# Vuelve los datos de UNA empresa a como estaban en un respaldo del servidor (backup.sh),
# sin tocar a las demás. Es lo que hace soporte cuando una empresa usa «Pedir una restauración».
#
# Procedimiento completo (cuándo, qué respaldo elegir, qué vuelve y qué no): docs/restaurar-una-empresa.md
#
# Uso (como root, en la carpeta del sitio):
#   bash infrastructure/deploy/restaurar_empresa.sh <carpeta_del_respaldo> <código_de_la_empresa>            # solo revisa
#   bash infrastructure/deploy/restaurar_empresa.sh <carpeta_del_respaldo> <código_de_la_empresa> --aplicar  # restaura
#
# Sin --aplicar no cambia nada: monta el respaldo en una base aparte y muestra, tabla por tabla,
# cuántas filas tiene la empresa hoy y cuántas tenía en el respaldo.
# Con --aplicar, primero hace un respaldo completo (backup.sh antes_restaurar_<código>) y después,
# en UNA sola transacción, borra las filas de la empresa y carga las del respaldo; antes de confirmar
# comprueba que ninguna relación quede rota y, si algo falla, no queda nada a medias. Al final repone
# los archivos adjuntos que falten (nunca sobrescribe uno que exista).
#
# No se restaura (queda como está hoy): la auditoría, el historial de copias y de pedidos de
# restauración, la suscripción, los módulos y pagos del plan, los contadores de uso y las tablas
# técnicas. Las cuentas de usuario son globales y no se tocan; sí vuelve quién pertenece a la empresa.
set -euo pipefail

APP_DIR="${APP_DIR:-$(cd "$(dirname "${BASH_SOURCE[0]}")/../.." && pwd)}"
LIVE_DB="${DB_NAME:-erp_saas}"
TMP_DB="${TMP_DB:-erp_restaurar_tmp}"
# Cómo se llama a psql y pg_restore como superusuario. En el servidor: sudo -u postgres.
PSQL="${PSQL:-sudo -u postgres psql}"
PG_RESTORE="${PG_RESTORE:-sudo -u postgres pg_restore}"
# Respaldo previo a restaurar (solo se cambia en pruebas locales).
RESPALDO_PREVIO="${RESPALDO_PREVIO:-bash $APP_DIR/infrastructure/deploy/backup.sh}"
DOCS_DIR="${DOCS_DIR:-$APP_DIR/apps/api/storage/app/private/documents}"

# Tablas con tenant_id que NO se restauran: historial que no se reescribe, datos del plan que
# maneja la plataforma y tablas técnicas.
KEEP_TABLES="audit_logs tenant_backups tenant_restore_requests tenant_modules tenant_status_log tenant_subscriptions tenant_subscription_payments tenant_usage_counters idempotency_keys outbox_events assistant_questions"

BACKUP="${1:-}"; CODE="${2:-}"; MODE="${3:-}"
if [ -z "$BACKUP" ] || [ -z "$CODE" ]; then
  echo "Uso: bash $0 <carpeta_del_respaldo> <código_de_la_empresa> [--aplicar]" >&2; exit 1
fi
[ -z "$MODE" ] || [ "$MODE" = "--aplicar" ] || { echo "El tercer parámetro solo puede ser --aplicar." >&2; exit 1; }
DUMP="$(ls "$BACKUP"/base_*.dump 2>/dev/null | head -n1 || true)"
[ -n "$DUMP" ] && [ -f "$DUMP" ] || { echo "No hay base_*.dump en $BACKUP." >&2; exit 1; }
[[ "$CODE" =~ ^[A-Za-z0-9_-]{2,40}$ ]] || { echo "Código de empresa no válido." >&2; exit 1; }
[[ "$TMP_DB" =~ ^erp_restaurar_[a-z0-9_]+$ ]] || { echo "TMP_DB debe empezar por erp_restaurar_." >&2; exit 1; }

q() { $PSQL -X -v ON_ERROR_STOP=1 -qtA -d "$1" -c "$2"; }

TENANT_ID="$(q "$LIVE_DB" "SELECT id FROM tenants WHERE upper(code) = upper('$CODE')")"
[ -n "$TENANT_ID" ] || { echo "No existe una empresa con el código $CODE." >&2; exit 1; }
TENANT_NAME="$(q "$LIVE_DB" "SELECT name FROM tenants WHERE id = '$TENANT_ID'")"
WORK="$(mktemp -d /tmp/restaurar_empresa.XXXXXX)"
chmod 700 "$WORK"
cleanup() { rm -rf -- "$WORK"; q postgres "DROP DATABASE IF EXISTS $TMP_DB" >/dev/null 2>&1 || true; }
trap cleanup EXIT

echo "→ Empresa: $TENANT_NAME ($CODE)"
echo "→ Respaldo: $(basename "$BACKUP")"

# 1. Montar el respaldo en una base aparte (la de producción no se toca en este paso).
q postgres "DROP DATABASE IF EXISTS $TMP_DB" >/dev/null 2>&1
q postgres "CREATE DATABASE $TMP_DB" >/dev/null
$PG_RESTORE --no-owner --no-privileges -d "$TMP_DB" < "$DUMP" 2>"$WORK/pg_restore.log" || true
q "$TMP_DB" "SELECT 1 FROM tenants WHERE id = '$TENANT_ID'" | grep -q 1 \
  || { echo "La empresa no existía en ese respaldo: no hay nada que restaurar." >&2; exit 1; }

# 2. Tablas de la empresa y cómo se filtra cada una. Solo las que existen en las dos bases;
#    de cada una, solo las columnas que tienen las dos (si después se agregó una, toma su valor por defecto).
tables_of() {
  q "$1" "SELECT table_name FROM information_schema.columns WHERE table_schema = 'public' AND column_name = 'tenant_id'
          AND table_name IN (SELECT tablename FROM pg_tables WHERE schemaname = 'public')" | LC_ALL=C sort
}
LC_ALL=C comm -12 <(tables_of "$LIVE_DB") <(tables_of "$TMP_DB") > "$WORK/tables"
only_live="$(LC_ALL=C comm -23 <(tables_of "$LIVE_DB") <(tables_of "$TMP_DB") | tr '\n' ' ')"
for t in $KEEP_TABLES; do sed -i "/^${t}\$/d" "$WORK/tables"; done

# Las que no tienen tenant_id se filtran por su tabla madre (y van primero: el filtro la usa).
declare -A COND
for special in "persons:party_id IN (SELECT id FROM parties WHERE tenant_id = '$TENANT_ID')" \
               "organizations:party_id IN (SELECT id FROM parties WHERE tenant_id = '$TENANT_ID')" \
               "role_permissions:role_id IN (SELECT id FROM roles WHERE tenant_id = '$TENANT_ID')"; do
  COND[${special%%:*}]="${special#*:}"
done
ORDER=(persons organizations role_permissions)
while read -r t; do COND[$t]="tenant_id = '$TENANT_ID'"; ORDER+=("$t"); done < "$WORK/tables"

columns_of() {
  q "$1" "SELECT column_name FROM information_schema.columns WHERE table_schema = 'public' AND table_name = '$2'
          AND is_generated = 'NEVER'" | LC_ALL=C sort
}

printf '\n%-36s %12s %12s\n' "Tabla" "Hoy" "Respaldo"
changed=0
for t in "${ORDER[@]}"; do
  now="$(q "$LIVE_DB" "SELECT count(*) FROM $t WHERE ${COND[$t]}")"
  then_="$(q "$TMP_DB" "SELECT count(*) FROM $t WHERE ${COND[$t]}")"
  if [ "$now" != "$then_" ]; then printf '%-36s %12s %12s\n' "$t" "$now" "$then_"; changed=$((changed + 1)); fi
done
echo "($changed tablas con distinta cantidad de filas; las demás tienen la misma cantidad, aunque su contenido puede haber cambiado)"
[ -z "$only_live" ] || echo "Tablas que no existían en el respaldo (no se tocan): $only_live"

if [ "$MODE" != "--aplicar" ]; then
  echo; echo "Solo revisión: no se cambió nada. Para restaurar, repite el comando con --aplicar."; exit 0
fi

# 3. Respaldo completo antes de cambiar nada.
echo; echo "→ Respaldo previo"
$RESPALDO_PREVIO "antes_restaurar_$(echo "$CODE" | tr '[:upper:]' '[:lower:]')"

# 4. Una transacción: borrar lo de hoy, cargar lo del respaldo, comprobar relaciones, confirmar.
echo "→ Preparando la carga"
LOAD="$WORK/carga.sql"
{
  echo "\\set ON_ERROR_STOP on"
  echo "BEGIN;"
  echo "SET LOCAL session_replication_role = replica;"   # sin disparadores ni claves foráneas mientras se carga
  for t in "${ORDER[@]}"; do echo "DELETE FROM $t WHERE ${COND[$t]};"; done
} > "$LOAD"
for t in "${ORDER[@]}"; do
  cols="$(LC_ALL=C comm -12 <(columns_of "$LIVE_DB" "$t") <(columns_of "$TMP_DB" "$t") | sed 's/.*/"&"/' | paste -sd, -)"
  [ -n "$cols" ] || continue
  echo "COPY $t ($cols) FROM STDIN;" >> "$LOAD"
  q "$TMP_DB" "COPY (SELECT $cols FROM $t WHERE ${COND[$t]}) TO STDOUT" >> "$LOAD"
  printf '\\.\n' >> "$LOAD"
done
# Comprobación: ninguna clave foránea que toque estas tablas puede quedar apuntando a una fila que no existe.
TABLE_LIST="$(printf "'%s'," "${ORDER[@]}" | sed 's/,$//')"
cat >> "$LOAD" <<SQL
SET LOCAL session_replication_role = origin;
DO \$\$
DECLARE fk record; broken bigint;
BEGIN
  FOR fk IN
    SELECT c.conname, c.conrelid::regclass AS child, c.confrelid::regclass AS parent,
           (SELECT string_agg(format('ch.%I', a.attname), ',' ORDER BY k.ord) FROM unnest(c.conkey) WITH ORDINALITY k(att, ord) JOIN pg_attribute a ON a.attrelid = c.conrelid AND a.attnum = k.att) AS child_cols,
           (SELECT string_agg(format('pa.%I', a.attname), ',' ORDER BY k.ord) FROM unnest(c.confkey) WITH ORDINALITY k(att, ord) JOIN pg_attribute a ON a.attrelid = c.confrelid AND a.attnum = k.att) AS parent_cols,
           (SELECT string_agg(format('ch.%I IS NOT NULL', a.attname), ' AND ') FROM unnest(c.conkey) k(att) JOIN pg_attribute a ON a.attrelid = c.conrelid AND a.attnum = k.att) AS not_null
    FROM pg_constraint c
    WHERE c.contype = 'f' AND (c.conrelid::regclass::text IN ($TABLE_LIST) OR c.confrelid::regclass::text IN ($TABLE_LIST))
  LOOP
    EXECUTE format('SELECT count(*) FROM %s ch WHERE %s AND NOT EXISTS (SELECT 1 FROM %s pa WHERE (%s) = (%s))',
                   fk.child, fk.not_null, fk.parent, fk.parent_cols, fk.child_cols) INTO broken;
    IF broken > 0 THEN
      RAISE EXCEPTION 'Relación rota (%): % filas de % sin su fila en %. No se restauró nada.', fk.conname, broken, fk.child, fk.parent;
    END IF;
  END LOOP;
END \$\$;
COMMIT;
SQL

echo "→ Restaurando los datos (una sola transacción)"
$PSQL -X -q -d "$LIVE_DB" < "$LOAD" > "$WORK/carga.log" 2>&1 || { cat "$WORK/carga.log" >&2; echo "✗ No se restauró nada." >&2; exit 1; }

# 5. Archivos adjuntos: se reponen los que falten en el disco (nunca se sobrescribe uno que exista).
restored_files=0
if [ -f "$BACKUP/archivos_subidos.tar.gz" ]; then
  q "$LIVE_DB" "SELECT object_key FROM file_objects WHERE tenant_id = '$TENANT_ID' AND storage_provider = 'local'" > "$WORK/keys"
  : > "$WORK/missing"
  while read -r key; do
    [ -n "$key" ] && [[ "$key" != *..* ]] && [ ! -e "$DOCS_DIR/$key" ] && echo "app/private/documents/$key" >> "$WORK/missing"
  done < "$WORK/keys"
  if [ -s "$WORK/missing" ]; then
    mkdir -p "$WORK/files"
    tar -xzf "$BACKUP/archivos_subidos.tar.gz" -C "$WORK/files" --files-from="$WORK/missing" 2>/dev/null || true
    owner="$(stat -c %U:%G "$DOCS_DIR" 2>/dev/null || echo root:root)"
    while read -r path; do
      src="$WORK/files/$path"; dst="$DOCS_DIR/${path#app/private/documents/}"
      if [ -f "$src" ] && [ ! -e "$dst" ]; then
        mkdir -p "$(dirname "$dst")"; cp -n "$src" "$dst"; chown "$owner" "$dst" 2>/dev/null || true
        restored_files=$((restored_files + 1))
      fi
    done < "$WORK/missing"
  fi
fi

echo "✓ Restaurada $TENANT_NAME ($CODE) al respaldo $(basename "$BACKUP"). Archivos repuestos: $restored_files."
echo "  Cierra el pedido en la consola (Respaldo y mantenimiento → Pedidos de restauración) con la respuesta para la empresa."
