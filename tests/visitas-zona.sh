#!/usr/bin/env bash
# Prueba local de «De dónde te visitan»: simula las cabeceras de Cloudflare en el beacon de visitas.
# Uso (SOLO local, con APP_DEBUG=true para ver X-Visita): BASE=http://localhost:8032 bash tests/visitas-zona.sh
# Crea visitas de prueba en la base local (con agentes distintos = visitantes distintos).
set -euo pipefail
BASE="${BASE:-http://localhost:8032}"

visita() {   # visita <n> <país> [region] [codigo] [ciudad]
    local ua="Mozilla/5.0 (Macintosh; Intel Mac OS X 10_15_7) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/131.0.$1.0 Safari/537.36"
    local token
    token=$(curl -s -A "$ua" -H 'Accept-Language: es-CR' "$BASE/servicios" | sed -n 's/.*<meta name="visita" content="\([^"]*\)".*/\1/p')
    local cabeceras=(-H "Origin: $BASE" -H "Referer: $BASE/servicios" -H 'Accept-Language: es-CR' -A "$ua")
    [ -n "$2" ] && cabeceras+=(-H "CF-IPCountry: $2")
    [ -n "${3:-}" ] && cabeceras+=(-H "cf-region: $3")
    [ -n "${4:-}" ] && cabeceras+=(-H "cf-region-code: $4")
    [ -n "${5:-}" ] && cabeceras+=(-H "cf-ipcity: $5")
    printf '%-4s %-3s %-22s → ' "$1" "$2" "${5:-}"
    curl -s -o /dev/null -D - -X POST "${cabeceras[@]}" --data "$token" "$BASE/api/visita" | grep -i '^x-visita' || echo '(sin X-Visita)'
}

visita 1 CR "Heredia" H "San Pablo"
visita 2 CR "Heredia" H "Heredia"
visita 3 CR "San Jose" SJ "San José"
visita 4 CR "Provincia de Alajuela" "" "Alajuela"
visita 5 CR "Cartago" C "Cartago"
visita 6 CR "Limon" "" "Limón"
visita 7 US "Florida" FL "Miami"
visita 8 CR "" "" ""            # solo país (opción de Cloudflare apagada)
visita 9 XX "" "" ""            # Cloudflare no sabe el país
visita 10 "" "" "" ""           # sin Cloudflare
