#!/usr/bin/env bash
# =====================================================================
# Pruebas de regresión de los controles de seguridad (revisión 2026-11).
#
#   BASE=http://127.0.0.1:8090 \
#   ADMIN_EMAIL=duenio@prueba.test ADMIN_CLAVE='...' \
#   EMPLEADO_EMAIL=empleado@prueba.test EMPLEADO_CLAVE='...' \
#   bash tests/seguridad.sh
#
# SOLO contra una base de PRUEBAS: crea pedidos, cambia una contraseña (y la devuelve) y
# limpia intentos. Se niega a correr si la base del .env no se llama *prueba*, *seguridad* o *test*,
# o si APP_ENV=produccion. El sitio de BASE debe usar ese mismo .env (ej. php -S local).
# Requiere: curl, php, un producto activo con stock (PRODUCTO_ID, por defecto 1).
# =====================================================================

set -u
cd "$(dirname "$0")/.." || exit 1
BASE="${BASE:-http://127.0.0.1:8090}"
PRODUCTO_ID="${PRODUCTO_ID:-1}"
: "${ADMIN_EMAIL:?Falta ADMIN_EMAIL (dueño)}"
: "${ADMIN_CLAVE:?Falta ADMIN_CLAVE}"
: "${EMPLEADO_EMAIL:?Falta EMPLEADO_EMAIL (empleado)}"
: "${EMPLEADO_CLAVE:?Falta EMPLEADO_CLAVE}"

TMP="$(mktemp -d)"; trap 'rm -rf "$TMP"' EXIT
OK=0; FALLOS=0
bien()  { OK=$((OK + 1));         printf '  \033[32m✔\033[0m %s\n' "$1"; }
mal()   { FALLOS=$((FALLOS + 1)); printf '  \033[31m✘ %s\033[0m\n' "$1"; }
igual() { [ "$2" = "$3" ] && bien "$1" || mal "$1 (esperado: $3, obtenido: $2)"; }

# Consulta SQL contra la base del .env (con la protección de "solo base de pruebas")
sql() {
    php -r '
        define("PUBLICO", getcwd() . "/public");
        require "app/config/config.php";
        if (config("app.entorno") === "produccion" || !preg_match("/(prueba|seguridad|test)/i", (string) config("db.nombre"))) {
            fwrite(STDERR, "Base no permitida para pruebas: " . config("db.nombre") . "\n"); exit(9);
        }
        $s = db()->prepare($argv[1]); $s->execute(array_slice($argv, 2));
        if ($s->columnCount()) { foreach ($s->fetchAll(PDO::FETCH_NUM) as $f) echo implode("\t", $f), "\n"; }
    ' "$@"
}
sql 'SELECT 1' >/dev/null || { echo "Abortado: la base del .env no es de pruebas."; exit 1; }

codigo() { curl -s -o "$TMP/r.html" -w '%{http_code}' "$@"; }
token()  { curl -s -c "$1" -b "$1" "$BASE/$2" | grep -o 'name="csrf_token" value="[^"]*' | head -1 | cut -d'"' -f4; }
login()  { # jar correo clave
    local t; t="$(token "$1" admin/login)"
    curl -s -o /dev/null -b "$1" -c "$1" -X POST "$BASE/admin/login" -d "csrf_token=$t" --data-urlencode "email=$2" --data-urlencode "clave=$3"
}
telefono_azar() { echo "8$(printf '%03d' $((RANDOM % 1000)))-$(printf '%04d' $((RANDOM % 10000)))"; }
# Crea un pedido con una sesión de cliente nueva. Imprime "jar numero"
crear_pedido() { # sufijo [producto] [cantidad]
    local jar="$TMP/cliente-$1.txt" tel t numero
    tel="$(telefono_azar)"; t="$(token "$jar" checkout)"
    curl -s -o /dev/null -b "$jar" -c "$jar" -X POST "$BASE/checkout" -d "csrf_token=$t" \
        -d 'nombre_cliente=Prueba Seguridad' -d "telefono=$tel" -d 'tipo_entrega=retiro' -d 'acepto=on' \
        --data-urlencode "carrito=[{\"id\":${2:-$PRODUCTO_ID},\"cantidad\":${3:-1}}]"
    numero="$(curl -s -b "$jar" "$BASE/pedido-confirmado" | grep -o '[A-Z0-9]\{2,5\}-20[0-9][0-9]-[0-9]\{4,\}' | head -1)"
    sql "UPDATE orders SET ip = 'prueba' WHERE numero_pedido = ?" "$numero"   # no gastar el límite por IP
    echo "$jar $numero $tel"
}
subir_comprobante() { # jar numero archivo
    local ruta t; ruta="mi-pedido/$(echo "$2" | tr 'A-Z' 'a-z')"; t="$(token "$1" "$ruta")"
    curl -s -o /dev/null -w '%{http_code}' -b "$1" -c "$1" -X POST "$BASE/$ruta" -F "csrf_token=$t" -F "comprobante=@$3;type=image/png"
}
echo 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mP8z8BQDwAEhQGAhKmMIQAAAABJRU5ErkJggg==' | base64 -d > "$TMP/comprobante.png"
sql "DELETE FROM intentos WHERE ip IN ('127.0.0.1', '::1')"
STOCK_ORIGINAL="$(sql 'SELECT stock FROM products WHERE id = ?' "$PRODUCTO_ID")"
sql "UPDATE products SET stock = GREATEST(stock, 20) WHERE id = ?" "$PRODUCTO_ID"

echo "Probando $BASE"

echo "1. Sesiones: cambiar la contraseña cierra las demás sesiones"
A="$TMP/duenio-a.txt"; B="$TMP/duenio-b.txt"
login "$A" "$ADMIN_EMAIL" "$ADMIN_CLAVE"; login "$B" "$ADMIN_EMAIL" "$ADMIN_CLAVE"
igual "sesión A entra al panel" "$(codigo -b "$A" "$BASE/admin")" 200
igual "sesión B entra al panel" "$(codigo -b "$B" "$BASE/admin")" 200
NUEVA="Temporal-$RANDOM-Clave"
t="$(token "$A" admin/cuenta)"
codigo -b "$A" -c "$A" -X POST "$BASE/admin/cuenta" -d "csrf_token=$t" --data-urlencode "actual=$ADMIN_CLAVE" \
    --data-urlencode "nueva=$NUEVA" --data-urlencode "confirmar=$NUEVA" >/dev/null
igual "sesión A (la que cambió la clave) sigue adentro" "$(codigo -b "$A" -c "$A" "$BASE/admin")" 200
igual "sesión B (otro navegador) quedó cerrada" "$(codigo -b "$B" -c "$B" "$BASE/admin")" 302
t="$(token "$A" admin/cuenta)"
codigo -b "$A" -c "$A" -X POST "$BASE/admin/cuenta" -d "csrf_token=$t" --data-urlencode "actual=$NUEVA" \
    --data-urlencode "nueva=$ADMIN_CLAVE" --data-urlencode "confirmar=$ADMIN_CLAVE" >/dev/null
login "$B" "$ADMIN_EMAIL" "$ADMIN_CLAVE"
igual "la contraseña original quedó restaurada" "$(codigo -b "$B" "$BASE/admin")" 200
igual "auditoría registró el cambio de contraseña" "$(sql "SELECT COUNT(*) > 0 FROM auditoria WHERE accion = 'cuenta.clave' AND fecha > NOW() - INTERVAL 5 MINUTE")" 1

echo "2. Permisos del empleado (servidor, no solo botones)"
read -r JAR1 NUM1 TEL1 <<< "$(crear_pedido uno)"
[ -n "$NUM1" ] && bien "pedido de prueba $NUM1" || mal "no se creó el pedido de prueba"
igual "comprobante subido" "$(subir_comprobante "$JAR1" "$NUM1" "$TMP/comprobante.png")" 302
E="$TMP/empleado.txt"; login "$E" "$EMPLEADO_EMAIL" "$EMPLEADO_CLAVE"
ruta="admin/pedidos/$(echo "$NUM1" | tr 'A-Z' 'a-z')"; t="$(token "$E" "$ruta")"
codigo -b "$E" -c "$E" -X POST "$BASE/$ruta" -d "csrf_token=$t" -d accion=aprobar -d verifique=on >/dev/null
igual "empleado NO puede aprobar el pago" "$(sql 'SELECT estado FROM orders WHERE numero_pedido = ?' "$NUM1")" comprobante_enviado
codigo -b "$E" -c "$E" -X POST "$BASE/$ruta" -d "csrf_token=$t" -d accion=cancelar -d 'motivo=prueba de permisos' >/dev/null
igual "empleado NO puede cancelar" "$(sql 'SELECT estado FROM orders WHERE numero_pedido = ?' "$NUM1")" comprobante_enviado
igual "empleado NO entra a Configuración (datos de pago)" "$(codigo -b "$E" "$BASE/admin/configuracion")" 403
igual "empleado NO entra a Usuarios" "$(codigo -b "$E" "$BASE/admin/usuarios")" 403
igual "empleado NO entra a Productos (precios)" "$(codigo -b "$E" "$BASE/admin/productos")" 403

echo "3. Cliente limitado a sus pedidos"
OTRO="$TMP/otro.txt"
igual "otra sesión no ve el pedido ajeno (redirige a pedir datos)" "$(codigo -b "$OTRO" -c "$OTRO" "$BASE/mi-pedido/$(echo "$NUM1" | tr 'A-Z' 'a-z')")" 302
igual "sin sesión del panel no se ve el comprobante" "$(codigo -b "$OTRO" "$BASE/admin/comprobantes/1")" 302

echo "4. Mi pedido: bloqueo por número de pedido (adivinar teléfonos desde varias IPs)"
sql "DELETE FROM intentos WHERE tipo = 'seguimiento'"
for i in 1 2 3 4 5; do
    t="$(token "$OTRO" mi-pedido)"
    codigo -b "$OTRO" -c "$OTRO" -X POST "$BASE/mi-pedido" -d "csrf_token=$t" -d "numero=$NUM1" -d "telefono=8$(printf '%07d' $i)" >/dev/null
done
t="$(token "$OTRO" mi-pedido)"
codigo -b "$OTRO" -c "$OTRO" -X POST "$BASE/mi-pedido" -d "csrf_token=$t" -d "numero=$NUM1" -d "telefono=$TEL1" >/dev/null
grep -q 'demasiados intentos' "$TMP/r.html" && bien "tras 5 teléfonos equivocados, ese pedido queda bloqueado aunque el teléfono sea correcto" || mal "el pedido no se bloqueó tras 5 fallos"
read -r JAR2 NUM2 TEL2 <<< "$(crear_pedido dos)"
t="$(token "$OTRO" mi-pedido)"
resultado="$(curl -s -o /dev/null -w '%{redirect_url}' -b "$OTRO" -c "$OTRO" -X POST "$BASE/mi-pedido" -d "csrf_token=$t" -d "numero=$NUM2" -d "telefono=$TEL2")"
case "$resultado" in */mi-pedido/*) bien "otro pedido con sus datos correctos sí se consulta (el bloqueo es solo de ese número)";; *) mal "el bloqueo afectó a otro pedido ($resultado)";; esac
sql "DELETE FROM intentos WHERE tipo = 'seguimiento'"

echo "5. Comprobante repetido en otro pedido"
igual "mismo archivo subido en el segundo pedido" "$(subir_comprobante "$JAR2" "$NUM2" "$TMP/comprobante.png")" 302
D="$TMP/duenio-c.txt"; login "$D" "$ADMIN_EMAIL" "$ADMIN_CLAVE"
codigo -b "$D" "$BASE/admin/pedidos/$(echo "$NUM2" | tr 'A-Z' 'a-z')" >/dev/null
grep -q "este MISMO archivo ya se subió como comprobante en $NUM1" "$TMP/r.html" && bien "el panel avisa que el comprobante ya se usó en $NUM1" || mal "no aparece el aviso de comprobante repetido"
grep -q 'name="verifique"' "$TMP/r.html" && bien "el aviso no bloquea: el dueño sigue decidiendo (casilla visible)" || mal "falta la casilla de aprobación"

echo "6. Auditoría y datos de pago"
t="$(token "$D" admin/configuracion)"
TITULAR_ANTES="$(sql "SELECT valor FROM settings WHERE clave = 'sinpe_titular'")"
# Reenviar la configuración actual cambiando solo el titular del SINPE
php -r '
    define("PUBLICO", getcwd() . "/public"); require "app/config/config.php"; require "app/modelos/configuracion.php";
    $d = ["accion" => "ajustes"];
    foreach (CONFIGURACION_CAMPOS as $c) foreach ($c as $k => $x) { $v = (string) ajuste($k); $d[$k] = strtoupper($v) === "PENDIENTE" ? "" : $v; if ($x[1] === "secreto") $d[$k] = ""; }
    if (str_starts_with($d["whatsapp"], "506")) $d["whatsapp"] = substr($d["whatsapp"], 3);
    $d["sinpe_titular"] = "Titular Prueba Auditoria";
    echo http_build_query($d);
' > "$TMP/config.txt"
igual "guardar configuración" "$(codigo -b "$D" -c "$D" -X POST "$BASE/admin/configuracion" -d "csrf_token=$t" --data-binary "@$TMP/config.txt")" 302
igual "auditoría: cambio de datos de pago con usuario" "$(sql "SELECT usuario_email FROM auditoria WHERE accion = 'config.pagos' ORDER BY id DESC LIMIT 1")" "$ADMIN_EMAIL"
sql "SELECT detalle FROM auditoria WHERE accion = 'config.pagos' ORDER BY id DESC LIMIT 1" | grep -q 'Titular Prueba Auditoria' && bien "auditoría guarda qué cambió" || mal "auditoría sin detalle"
sql "UPDATE settings SET valor = ? WHERE clave = 'sinpe_titular'" "$TITULAR_ANTES"
VISTOS="$(sql "SELECT COUNT(*) FROM auditoria WHERE accion = 'comprobante.ver'")"
codigo -b "$D" "$BASE/admin/comprobantes/$(sql 'SELECT MAX(id) FROM payment_proofs')" >/dev/null
igual "abrir un comprobante en el panel queda registrado (quién y cuándo)" "$(( $(sql "SELECT COUNT(*) FROM auditoria WHERE accion = 'comprobante.ver'") - VISTOS ))" 1
sql "SELECT detalle FROM auditoria" | grep -qi -E 'clave_app|password|"clave":"[^c]' && mal "la auditoría contiene algo parecido a una contraseña" || bien "la auditoría no guarda contraseñas"

echo "7. Pedidos: doble envío e inventario concurrente"
sql "UPDATE products SET stock = 1 WHERE id = ?" "$PRODUCTO_ID"
J="$TMP/doble.txt"
curl -s -c "$J" -b "$J" "$BASE/checkout" > "$TMP/co.html"; INT="$(grep -o 'name="intento" value="[^"]*' "$TMP/co.html" | cut -d'"' -f4)"; t="$(grep -o 'name="csrf_token" value="[^"]*' "$TMP/co.html" | head -1 | cut -d'"' -f4)"
TEL="$(telefono_azar)"; ANTES="$(sql 'SELECT COUNT(*) FROM orders')"
for i in 1 2; do
    curl -s -o /dev/null -b "$J" -c "$J" -X POST "$BASE/checkout" -d "csrf_token=$t" -d "intento=$INT" \
        -d 'nombre_cliente=Prueba Doble' -d "telefono=$TEL" -d 'tipo_entrega=retiro' -d 'acepto=on' \
        --data-urlencode "carrito=[{\"id\":$PRODUCTO_ID,\"cantidad\":1}]" &
done; wait
igual "dos envíos simultáneos del mismo formulario crean UN pedido" "$(( $(sql 'SELECT COUNT(*) FROM orders') - ANTES ))" 1
sql "UPDATE orders SET ip = 'prueba' WHERE telefono = ?" "$TEL"
sql "UPDATE products SET stock = 1 WHERE id = ?" "$PRODUCTO_ID"; ANTES="$(sql 'SELECT COUNT(*) FROM orders')"
for i in 1 2 3 4; do
    ( jar="$TMP/carrera-$i.txt"; tk="$(token "$jar" checkout)"
      curl -s -o /dev/null -b "$jar" -c "$jar" -X POST "$BASE/checkout" -d "csrf_token=$tk" \
        -d "nombre_cliente=Carrera $i" -d "telefono=$(telefono_azar)" -d 'tipo_entrega=retiro' -d 'acepto=on' \
        --data-urlencode "carrito=[{\"id\":$PRODUCTO_ID,\"cantidad\":1}]" ) &
done; wait
igual "4 clientes a la vez por la última unidad: solo 1 pedido" "$(( $(sql 'SELECT COUNT(*) FROM orders') - ANTES ))" 1
igual "stock no queda negativo" "$(sql 'SELECT stock FROM products WHERE id = ?' "$PRODUCTO_ID")" 0
sql "UPDATE orders SET ip = 'prueba' WHERE nombre_cliente LIKE 'Carrera %'"
sql "UPDATE products SET stock = ? WHERE id = ?" "$STOCK_ORIGINAL" "$PRODUCTO_ID"

echo "8. Encabezados y caché de páginas privadas"
h="$(curl -s -D - -o /dev/null -b "$JAR1" "$BASE/mi-pedido/$(echo "$NUM1" | tr 'A-Z' 'a-z')")"
echo "$h" | grep -qi '^cache-control:.*no-store' && bien "detalle de pedido del cliente: no-store" || mal "detalle de pedido sin no-store"
h="$(curl -s -D - -o /dev/null -b "$D" "$BASE/admin")"
echo "$h" | grep -qi '^cache-control:.*no-store' && bien "panel: no-store" || mal "panel sin no-store"
h="$(curl -s -D - -o /dev/null "$BASE/")"
for enc in content-security-policy x-content-type-options x-frame-options referrer-policy permissions-policy; do
    echo "$h" | grep -qi "^$enc:" && bien "encabezado $enc" || mal "falta $enc"
done

echo
echo "Resultado: $OK correctas, $FALLOS fallidas"
[ "$FALLOS" -eq 0 ]
