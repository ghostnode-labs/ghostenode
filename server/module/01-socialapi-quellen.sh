# shellcheck shell=bash
# SPDX-License-Identifier: AGPL-3.0-only
# GhostNode – Modul gn-socialapi-quellen: geladen von server/ghostnode-root.sh an fester Stelle (Reihenfolge = Dateiname).

# >>> gn-socialapi-quellen (Tabelle der schaltbaren GhostSocial-API-Quellen – steuert Hilfe, Tab-Vervollständigung und Prüfung von
#     „ghostnode socialapi <quelle> an|aus|besitzerin|alle|status“; eine neue Quelle = eine Zeile hier, sonst nichts.)
# Spalten: Name | Variable in socialapi.env | Wert ohne Eintrag | Wert für „an“ | höchste Freigabe | Beschreibung
#   besitzerin = nur der Besitzerin-Schlüssel (Recht grauzone); alle = jeder Schlüssel der GhostSocial API (18+ nur mit Recht adult + Tor des Aufrufers)
SA_SOURCES=(
    "arcticshift|SOCIALAPI_ARCTICSHIFT|besitzerin|besitzerin|alle|Reddit über Arctic Shift (Archiv eines Dritten, Grauzone)"
    "fxtwitter|SOCIALAPI_FXTWITTER|besitzerin|besitzerin|alle|X über FxTwitter (Dritter, Grauzone)"
    "x|SOCIALAPI_X|besitzerin|besitzerin|alle|X offizielle API v2 (kostenpflichtig je Beitrag, Tagesbudget; Token + Budget: zugang)"
    "redgifs|SOCIALAPI_REDGIFS|alle|alle|alle|RedGIFs (offizielle API, nur 18+)"
    "pixiv|SOCIALAPI_PIXIV|aus|besitzerin|besitzerin|Pixiv mit deinem Pixiv-Login (Grauzone, nur du; Login: pixiv zugang)"
    "nitter|SOCIALAPI_NITTER|aus|besitzerin|besitzerin|X über Nitter-RSS: eigene Instanz (ghostnode nitter) + fremde Instanzen (Grauzone, nur du; Instanzen: nitter instanzen)"
    "openrss|SOCIALAPI_REDDIT_OPENRSS|besitzerin|besitzerin|besitzerin|Reddit über Open RSS (Grauzone)"
    "reddit-direkt|SOCIALAPI_REDDIT_DIREKT|aus|besitzerin|besitzerin|Reddit direkt (Grauzone)"
    "reddit-app|SOCIALAPI_REDDIT_APP|aus|besitzerin|besitzerin|Reddit über eine App-Kennung (Grauzone)"
    "redditapis|SOCIALAPI_REDDITAPIS||besitzerin|besitzerin|RedditAPIs (Dritter, bezahlt, Grauzone)"
)
sa_source_ids() { local r; for r in "${SA_SOURCES[@]}"; do printf '%s ' "${r%%|*}"; done; }
sa_source_row() {   # sa_source_row NAME → setzt SA_Q_VAR SA_Q_UNSET SA_Q_AN SA_Q_MAX SA_Q_LABEL; 1 = unbekannt
    local r n
    for r in "${SA_SOURCES[@]}"; do
        n=${r%%|*}; [ "$n" = "$1" ] || continue
        IFS='|' read -r _ SA_Q_VAR SA_Q_UNSET SA_Q_AN SA_Q_MAX SA_Q_LABEL <<<"$r"; return 0
    done
    return 1
}
sa_sources_help() { local r n v u a m l; for r in "${SA_SOURCES[@]}"; do IFS='|' read -r n v u a m l <<<"$r"; printf '                    %-14s %s – an = %s%s\n' "$n" "$l" "$a" "$([ "$m" = alle ] || echo ", kein „alle“")"; done; }
# <<< gn-socialapi-quellen
